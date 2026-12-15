import io
import json
import unittest
import urllib.error
from unittest.mock import Mock

from pr_preview import MAX_RESPONSE_BYTES, PreviewError, preview


SHA = "a" * 40
PR = {
    "state": "open",
    "head": {"sha": SHA},
    "changed_files": 3,
    "additions": 40,
    "deletions": 20,
}


def response(**fields):
    return io.BytesIO(json.dumps(PR | fields).encode())


class PreviewTest(unittest.TestCase):
    def setUp(self):
        self.env = {
            "GITHUB_EVENT_NAME": "workflow_dispatch",
            "PR_NUMBER": "42",
            "GITHUB_API_URL": "https://github.example/api",
            "GITHUB_REPOSITORY": "owner/repo",
            "GITHUB_TOKEN": "fixture-token",
        }

    def test_author_edit_and_malformed_markdown_never_written(self):
        api = Mock(side_effect=[response(body="```unfinished"), response(body="new author edit")])
        result = preview(self.env, api)
        self.assertIn(SHA, result)
        self.assertIn("Arquivos alterados: 3", result)
        self.assertIn("Linhas adicionadas: 40", result)
        self.assertIn("Linhas removidas: 20", result)
        self.assertNotIn("unfinished", result)
        self.assertNotIn("new author edit", result)
        self.assertEqual(api.call_count, 2)
        for call in api.call_args_list:
            req = call.args[0]
            self.assertEqual(req.get_method(), "GET")
            self.assertIsNone(req.data)
            self.assertEqual(req.full_url, "https://github.example/api/repos/owner/repo/pulls/42")
            self.assertEqual(call.kwargs["timeout"], 10)

    def test_manual_dispatch_and_valid_pr_required_before_api(self):
        for override in (
            {"GITHUB_EVENT_NAME": "pull_request_target"},
            {"PR_NUMBER": "42/files"},
            {"PR_NUMBER": "0"},
        ):
            with self.subTest(override=override):
                api = Mock()
                with self.assertRaises(PreviewError):
                    preview(self.env | override, api)
                api.assert_not_called()

    def test_inaccessible_or_closed_pr(self):
        for outcome in (
            urllib.error.HTTPError("", 403, "private detail", {}, None),
            response(state="closed"),
        ):
            with self.assertRaises(PreviewError) as error:
                preview(self.env, Mock(side_effect=[outcome]))
            self.assertNotIn("private detail", str(error.exception))

    def test_sensitive_fields_and_missing_or_truncated_diff_ignored(self):
        for fields in ({}, {
            "title": "fixture-sensitive-title",
            "body": "fixture-secret",
            "files": [{"filename": "private.txt", "patch": "fixture-truncated-diff"}],
        }):
            api = Mock(side_effect=[response(**fields), response(**fields)])
            result = preview(self.env, api)
            self.assertIn("Arquivos alterados: 3", result)
            for private in ("fixture-", "private.txt"):
                self.assertNotIn(private, result)
            self.assertEqual(api.call_count, 2)
            self.assertTrue(all(call.args[0].data is None for call in api.call_args_list))

    def test_new_revision_or_changed_counts_discards_preview(self):
        for changed in ({"head": {"sha": "b" * 40}}, {"additions": 41}):
            with self.assertRaisesRegex(PreviewError, "mudaram"):
                preview(self.env, Mock(side_effect=[response(), response(**changed)]))

    def test_invalid_and_oversized_responses(self):
        for payload in (
            b"", b"{", b"[]", b"x" * (MAX_RESPONSE_BYTES + 1),
            response(head=[]).getvalue(),
            response(changed_files=True).getvalue(),
            response(changed_files=-1).getvalue(),
        ):
            with self.subTest(length=len(payload)), self.assertRaises(PreviewError):
                preview(self.env, Mock(return_value=io.BytesIO(payload)))

    def test_rate_limit_and_timeout_do_not_retry_or_expose_remote_text(self):
        for failure, message in (
            (urllib.error.HTTPError("", 429, "private detail", {}, None), "Limite"),
            (TimeoutError("private detail"), "indisponível"),
        ):
            api = Mock(side_effect=[response(), failure])
            with self.assertRaisesRegex(PreviewError, message) as error:
                preview(self.env, api)
            self.assertNotIn("private detail", str(error.exception))
            self.assertEqual(api.call_count, 2)


if __name__ == "__main__":
    unittest.main()
