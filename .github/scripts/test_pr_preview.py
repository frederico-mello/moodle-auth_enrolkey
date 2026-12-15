import io
import json
import unittest
from contextlib import redirect_stdout
import urllib.error
from unittest.mock import Mock, patch

from pr_preview import (
    Client, PreviewError, digest, main, outbound_material, prepare, publish, verify_run,
)


HEAD = "a" * 40
BASE = "b" * 40
PR = {"state": "open", "head": {"sha": HEAD}, "base": {"sha": BASE}, "changed_files": 1}
REVISION = {"pr": "42", "head": HEAD, "base": BASE, "total": 1}
FILE = {"filename": "classes/sample.php", "status": "modified", "additions": 1, "deletions": 1,
        "patch": "@@ -1 +1 @@\n-old_value();\n+new_value();"}
POLICY = {"approval": "fixture-approval", "provider": "meta", "paths": ["classes/sample.php"]}
BUDGET = {"data": {"limit": 1, "limit_remaining": 0.5, "limit_reset": "monthly"}}
REPLY = {"choices": [{"finish_reason": "stop", "message": {
    "content": '[{"id":1,"summary":"Atualiza o cálculo."}]'
}}]}


def result(value):
    return io.BytesIO(json.dumps(value).encode())


class PreviewTest(unittest.TestCase):
    def setUp(self):
        self.env = {"GITHUB_API_URL": "https://github.example/api", "GITHUB_REPOSITORY": "owner/repo",
                    "GITHUB_TOKEN": "github-fixture", "OPENROUTER_API_KEY": "model-fixture",
                    "PR_REVISION": HEAD, "MODEL_POLICY": json.dumps(POLICY),
                    "DEFAULT_BRANCH": "main", "APPROVED_RUN": "123"}
        self.env["APPROVED_DIGEST"] = outbound_material(REVISION, [FILE], POLICY)[0]

    def client(self, *responses):
        api = Mock(side_effect=[item if isinstance(item, (Exception, io.BytesIO)) else result(item)
                                for item in responses])
        return Client(self.env, api), api

    @staticmethod
    def requests(api):
        return [call.args[0] for call in api.call_args_list]

    def test_local_preview_preserves_concurrent_author_edits_and_unclosed_markdown(self):
        client, api = self.client(PR | {"body": "```unfinished"}, [FILE], PR | {"body": "# Author edit"})
        candidate, notice = prepare(client, "42", "local")
        self.assertIn("sample&#46;php", candidate["body"])
        self.assertIn("+1 / −1", candidate["body"])
        self.assertIn(HEAD, candidate["body"])
        self.assertIn(self.env["APPROVED_DIGEST"], notice)
        self.assertNotIn("Author edit", candidate["body"])
        self.assertNotIn("unfinished", candidate["body"])
        self.assertNotIn("new_value", candidate["body"])
        self.assertTrue(all(req.get_method() == "GET" and req.data is None for req in self.requests(api)))
        self.assertTrue(all(req.full_url.startswith("https://github.example/") for req in self.requests(api)))

    def test_manual_operations_reject_unapproved_event(self):
        for operation in ("ai", "publish", "verify-run"):
            self.assertEqual(main(operation, self.env | {"GITHUB_EVENT_NAME": "pull_request_target"}), 1)

    def test_ai_requires_exact_revision_and_digest(self):
        client, api = self.client(PR)
        self.env["PR_REVISION"] = BASE
        with self.assertRaisesRegex(PreviewError, "revisão indicada"):
            prepare(client, "42", "ai")
        self.assertEqual(api.call_count, 1)
        self.env.update(PR_REVISION=HEAD, APPROVED_DIGEST="f" * 64)
        client, api = self.client(PR, [FILE], PR, PR)
        candidate, notice = prepare(client, "42", "ai")
        self.assertIn("nova aprovação", notice)
        self.assertNotIn("gerados por IA", candidate["body"])
        self.assertTrue(all("github.example" in req.full_url for req in self.requests(api)))

    def test_missing_truncated_sensitive_or_large_diff_stays_local(self):
        for patch in (None, "@@ -1 +1 @@\n-old_value();",
                      "@@ -1 +1 @@\n-old_value();\n+password = 42;",
                      "@@ -1 +1 @@\n-old_value();\n+" + "q " * 2000):
            with self.subTest(length=len(patch or "")):
                client, api = self.client(PR, [FILE | {"patch": patch}], PR, PR)
                candidate, notice = prepare(client, "42", "ai")
                self.assertIn("Prévia local", notice)
                self.assertIn("sample&#46;php", candidate["body"])
                self.assertNotIn("password", candidate["body"])
                self.assertTrue(all("github.example" in req.full_url for req in self.requests(api)))

    def test_approved_ai_sends_only_selected_changes_with_fixed_routing_and_budget(self):
        approved_file = FILE | {"patch": "@@ -1,2 +1,2 @@\n context_private();\n-old_value();\n+new_value();"}
        revision = REVISION | {"total": 2}
        ignored = FILE | {"filename": "other.php", "patch": "private_unapproved"}
        self.env["APPROVED_DIGEST"] = outbound_material(revision, [approved_file, ignored], POLICY)[0]
        pr = PR | {"changed_files": 2}
        client, api = self.client(pr, [approved_file, ignored], pr, BUDGET, REPLY, pr)
        candidate, _ = prepare(client, "42", "ai")
        self.assertIn("Atualiza o cálculo", candidate["body"])
        calls = self.requests(api)
        self.assertEqual(calls[3].full_url, "https://openrouter.ai/api/v1/key")
        self.assertEqual(calls[4].full_url, "https://openrouter.ai/api/v1/chat/completions")
        payload = json.loads(calls[4].data)
        self.assertEqual(payload["provider"]["only"], ["meta"])
        self.assertFalse(payload["provider"]["allow_fallbacks"])
        self.assertTrue(payload["provider"]["zdr"])
        self.assertEqual(payload["provider"]["data_collection"], "deny")
        self.assertEqual(payload["max_tokens"], 400)
        sent = calls[4].data.decode()
        self.assertIn("new_value", sent)
        for private in ("github-fixture", "classes/sample.php", "context_private", "private_unapproved"):
            self.assertNotIn(private, sent)
        self.assertEqual(calls[4].get_header("Authorization"), "Bearer model-fixture")

    def test_external_disallowed_if_policy_or_monthly_key_cap_is_missing(self):
        self.env["MODEL_POLICY"] = ""
        client, api = self.client(PR, [FILE], PR, PR)
        self.assertIn("política", prepare(client, "42", "ai")[1])
        self.assertEqual(api.call_count, 4)
        self.env["MODEL_POLICY"] = json.dumps(POLICY)
        client, api = self.client(PR, [FILE], PR, {"data": {"limit": None}}, PR)
        self.assertIn("limite mensal", prepare(client, "42", "ai")[1])
        self.assertEqual(api.call_count, 5)
        self.assertFalse(any("completions" in req.full_url for req in self.requests(api)))

    def test_malformed_sensitive_rate_limit_and_timeout_fall_back_without_retry(self):
        sensitive = {"choices": [{"finish_reason": "stop", "message": {
            "content": '[{"id":1,"summary":"password 1234"}]'
        }}]}
        for failed in ({"choices": []}, io.BytesIO(b""), sensitive,
                       urllib.error.HTTPError("", 429, "private detail", {}, None),
                       TimeoutError("private detail")):
            client, api = self.client(PR, [FILE], PR, BUDGET, failed, PR)
            candidate, notice = prepare(client, "42", "ai")
            self.assertIn("Prévia local", notice)
            self.assertNotIn("private detail", notice)
            self.assertNotIn("password", candidate["body"])
            self.assertEqual(sum("completions" in req.full_url for req in self.requests(api)), 1)

    def test_revision_change_during_generation_discards_candidate(self):
        changed = PR | {"head": {"sha": BASE}}
        client, _ = self.client(PR, [FILE], PR, BUDGET, REPLY, changed)
        with self.assertRaisesRegex(PreviewError, "mudou"):
            prepare(client, "42", "ai")

    def test_publication_posts_only_exact_approved_comment_and_leaves_author_body(self):
        candidate = {"kind": "local-v2", "revision": REVISION, "body": "approved text"}
        self.env["APPROVED_DIGEST"] = digest(candidate)
        client, api = self.client(PR | {"body": "old"}, [], PR | {"body": "new"}, {"id": 12})
        publish(client, "42", candidate)
        requests = self.requests(api)
        self.assertEqual([req.get_method() for req in requests], ["GET", "GET", "GET", "POST"])
        self.assertTrue(requests[-1].full_url.endswith("/issues/42/comments"))
        self.assertIn("approved text", json.loads(requests[-1].data)["body"])
        self.assertNotIn("new", json.loads(requests[-1].data)["body"])

    def test_unapproved_stale_and_already_published_preview_do_not_post(self):
        candidate = {"kind": "local-v2", "revision": REVISION, "body": "approved text"}
        client, api = self.client()
        with self.assertRaisesRegex(PreviewError, "aprovação"):
            publish(client, "42", candidate)
        api.assert_not_called()
        self.env["APPROVED_DIGEST"] = digest(candidate)
        client, api = self.client(PR, [], PR | {"base": {"sha": HEAD}})
        with self.assertRaisesRegex(PreviewError, "mudou"):
            publish(client, "42", candidate)
        self.assertFalse(any(req.get_method() == "POST" for req in self.requests(api)))
        marker = f"<!-- pr-summary:{digest(candidate)} -->"
        client, api = self.client(PR, [{"user": {"login": "github-actions[bot]"}, "body": marker}])
        publish(client, "42", candidate)
        self.assertEqual(api.call_count, 2)

    def test_rename_copy_and_previous_path_never_enter_outbound_material(self):
        for file in (
            FILE | {"status": "renamed", "previous_filename": "private/source.php"},
            FILE | {"status": "copied", "previous_filename": "private/source.php"},
            FILE | {"previous_filename": "private/source.php"},
        ):
            with self.subTest(status=file["status"]):
                client, api = self.client(PR, [file], PR, PR)
                _, notice = prepare(client, "42", "ai")
                self.assertIn("Nenhuma mudança elegível", notice)
                self.assertTrue(all("github.example" in req.full_url for req in self.requests(api)))

    def test_actions_cannot_generate_or_expose_functional_text(self):
        env = self.env | {"GITHUB_EVENT_NAME": "workflow_dispatch", "PR_NUMBER": "42"}
        output = io.StringIO()
        with (patch("pr_preview.urllib.request.build_opener") as opener,
              patch("pr_preview.Path") as artifact, redirect_stdout(output)):
            self.assertEqual(main("ai", env), 1)
        opener.assert_not_called()
        artifact.assert_not_called()
        self.assertIn("canal restrito", output.getvalue())
        self.assertNotIn("github-fixture", output.getvalue())
        self.assertNotIn("model-fixture", output.getvalue())

    def test_previous_or_functional_artifact_cannot_be_published(self):
        for kind in ({}, {"kind": "functional"}):
            candidate = {"revision": REVISION, "body": "Texto funcional"} | kind
            self.env["APPROVED_DIGEST"] = digest(candidate)
            client, api = self.client()
            with self.assertRaisesRegex(PreviewError, "nova prévia local"):
                publish(client, "42", candidate)
            api.assert_not_called()

    def test_artifact_source_must_be_successful_and_default_for_manual_runs(self):
        metadata = {"path": ".github/workflows/pr-description.yml", "conclusion": "success",
                    "event": "workflow_dispatch", "head_branch": "main"}
        client, _ = self.client(metadata)
        verify_run(client)
        for override in ({"head_branch": "other"}, {"conclusion": "failure"}, {"path": "other.yml"}):
            client, _ = self.client(metadata | override)
            with self.assertRaises(PreviewError):
                verify_run(client)


if __name__ == "__main__":
    unittest.main()
