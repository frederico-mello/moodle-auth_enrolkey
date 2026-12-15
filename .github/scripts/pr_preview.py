"""Build a read-only PR metadata preview from GitHub's aggregate counts."""

import http.client
import json
import os
import re
import urllib.error
import urllib.request


MAX_RESPONSE_BYTES = 256 * 1024
REQUEST_TIMEOUT_SECONDS = 10
COUNT_FIELDS = ("changed_files", "additions", "deletions")


class PreviewError(Exception):
    """An error safe to display without forwarding remote content."""


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


def snapshot(request, open_url):
    try:
        with open_url(request, timeout=REQUEST_TIMEOUT_SECONDS) as response:
            raw = response.read(MAX_RESPONSE_BYTES + 1)
        if len(raw) > MAX_RESPONSE_BYTES:
            raise PreviewError("Resposta do GitHub excedeu o limite.")
        data = json.loads(raw)
    except urllib.error.HTTPError as error:
        if error.code == 429:
            raise PreviewError("Limite do GitHub atingido. Tente novamente mais tarde.") from None
        raise PreviewError("GitHub recusou a leitura. Confira o PR e o acesso.") from None
    except (OSError, http.client.HTTPException):
        raise PreviewError("Leitura do GitHub indisponível. Tente novamente.") from None
    except (ValueError, RecursionError):
        raise PreviewError("Resposta inválida do GitHub.") from None

    if not isinstance(data, dict) or data.get("state") != "open":
        raise PreviewError("Selecione um PR aberto deste repositório.")
    head = data.get("head")
    sha = head.get("sha") if isinstance(head, dict) else None
    counts = tuple(data.get(field) for field in COUNT_FIELDS)
    if not isinstance(sha, str) or not re.fullmatch(r"[0-9a-f]{40}", sha):
        raise PreviewError("Revisão do PR ausente ou inválida.")
    if any(type(count) is not int or not 0 <= count <= 2**53 - 1 for count in counts):
        raise PreviewError("Contagens ausentes ou inválidas no GitHub.")
    return sha, counts


def preview(env, open_url):
    number = env.get("PR_NUMBER", "")
    if env.get("GITHUB_EVENT_NAME") != "workflow_dispatch" or not re.fullmatch(r"[1-9][0-9]{0,9}", number):
        raise PreviewError("Selecione um PR pelo disparo manual do workflow.")

    api = env["GITHUB_API_URL"].rstrip("/")
    repo = env["GITHUB_REPOSITORY"]
    url = f"{api}/repos/{repo}/pulls/{number}"
    request = urllib.request.Request(url, headers={
        "Accept": "application/vnd.github+json",
        "Authorization": "Bearer " + env["GITHUB_TOKEN"],
        "X-GitHub-Api-Version": "2022-11-28",
    })
    sha, counts = snapshot(request, open_url)
    if snapshot(request, open_url) != (sha, counts):
        raise PreviewError("Os metadados do PR mudaram. Gere uma nova prévia.")

    files, added, removed = counts
    return (
        f"## Prévia automática de metadados do PR #{number}\n\n"
        f"Revisão consultada `{sha}`. Confira as contagens na aba de arquivos do PR.\n\n"
        f"- Arquivos alterados: {files}\n"
        f"- Linhas adicionadas: {added}\n"
        f"- Linhas removidas: {removed}\n\n"
        "Contagens informadas pelo GitHub. A prévia não avalia mudanças funcionais nem executa testes.\n"
    )


def main():
    try:
        opener = urllib.request.build_opener(NoRedirect())
        summary = preview(os.environ, opener.open)
        with open(os.environ["GITHUB_STEP_SUMMARY"], "a", encoding="utf-8") as stream:
            stream.write(summary)
    except PreviewError as error:
        print(f"::error::{error}")
        return 1
    except (KeyError, OSError, ValueError):
        print("::error::Configuração da prévia indisponível.")
        return 1
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
