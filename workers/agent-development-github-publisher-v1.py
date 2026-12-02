#!/usr/bin/env python3
"""Publish one exact, separately approved native Development candidate as a PR."""
import base64
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import sys
import tempfile
from urllib import error, parse, request

REPOSITORY = "davemt74-lang/software"
SHA = re.compile(r"[a-f0-9]{40}")
REVISION = re.compile(r"[a-f0-9]{32}")


class PublicationError(RuntimeError):
    pass


class NoRedirect(request.HTTPRedirectHandler):
    def redirect_request(self, *_args, **_kwargs):
        return None


def github_request(method, path, token, body=None, allow_missing=False):
    if not path.startswith("/") or path.startswith("//") or re.search(r"[\s\\\x00-\x1f]", path):
        raise PublicationError("Invalid GitHub resource.")
    headers = {"Authorization": "Bearer " + token, "Accept": "application/vnd.github+json",
               "X-GitHub-Api-Version": "2022-11-28", "User-Agent": "VP3-Reviewed-Repair-Publisher/1"}
    data = None if body is None else json.dumps(body).encode("utf-8")
    if data is not None:
        headers["Content-Type"] = "application/json"
    try:
        opener = request.build_opener(NoRedirect())
        with opener.open(request.Request("https://api.github.com" + path, data=data, headers=headers, method=method), timeout=12) as response:
            if response.status not in (200, 201):
                raise PublicationError("GitHub publication did not verify.")
            raw = response.read(1048577)
        if len(raw) > 1048576:
            raise PublicationError("GitHub returned too much data.")
        return json.loads(raw.decode("utf-8"))
    except error.HTTPError as exc:
        if exc.code == 404 and allow_missing:
            return None
        raise PublicationError("GitHub access or publication is unavailable.") from exc
    except (error.URLError, OSError, ValueError) as exc:
        raise PublicationError("GitHub publication could not be confirmed.") from exc


def git_command(arguments, token):
    git = shutil.which("git")
    if not git:
        raise PublicationError("Git is required for the reviewed publisher.")
    env = {key: value for key, value in os.environ.items() if key in {"PATH", "LANG", "LC_ALL", "SYSTEMROOT", "WINDIR", "TEMP", "TMP", "TMPDIR"}}
    auth = base64.b64encode(("x-access-token:" + token).encode()).decode("ascii")
    options = [("core.hooksPath", os.devnull), ("credential.helper", ""), ("http.followRedirects", "false"),
               ("http.https://github.com/" + REPOSITORY + ".git.extraHeader", "Authorization: Basic " + auth)]
    env.update(GIT_CONFIG_GLOBAL=os.devnull, GIT_CONFIG_NOSYSTEM="1", GIT_TERMINAL_PROMPT="0", GIT_CONFIG_COUNT=str(len(options)))
    for index, (key, value) in enumerate(options):
        env["GIT_CONFIG_KEY_" + str(index)], env["GIT_CONFIG_VALUE_" + str(index)] = key, value
    try:
        subprocess.run([git, *arguments], env=env, check=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, timeout=60)
    except (OSError, subprocess.SubprocessError) as exc:
        raise PublicationError("The exact candidate branch could not be confirmed.") from exc


def publish(job, token, api=None, git=None, authorize=None):
    positive = lambda value: isinstance(value, int) and not isinstance(value, bool) and 0 < value <= 9007199254740991
    if (not isinstance(job, dict) or job.get("repository") != REPOSITORY
            or not isinstance(job.get("id"), str) or not REVISION.fullmatch(job["id"])
            or any(not isinstance(job.get(key), str) or not SHA.fullmatch(job[key]) for key in ("head_sha", "base_sha", "source_base_sha"))
            or any(not positive(job.get(key)) for key in ("pr_number", "repository_id", "github_account_id"))
            or not isinstance(job.get("source_branch"), str) or not 1 <= len(job["source_branch"]) <= 180
            or re.search(r"[\s\\~^:?*\[\]\x00-\x1f]", job["source_branch"]) or ".." in job["source_branch"]
            or "@{" in job["source_branch"] or job["source_branch"].startswith("/") or job["source_branch"].endswith(("/", ".lock"))
            or not isinstance(job.get("bundle_path"), str) or not Path(job["bundle_path"]).is_absolute()
            or not isinstance(token, str) or len(token) < 20 or re.search(r"[\s\x00-\x1f]", token)):
        raise PublicationError("The publication assignment is invalid.")
    api = api or (lambda method, path, body=None, missing=False: github_request(method, path, token, body, missing))
    git = git or (lambda args: git_command(args, token))
    authorize = authorize or (lambda: None)
    prefix, branch = "/repos/" + REPOSITORY, "vp3-repair/" + job["id"]
    actor, repository = api("GET", "/user"), api("GET", prefix)
    if (actor.get("id") != job["github_account_id"] or repository.get("id") != job["repository_id"]
            or repository.get("full_name") != REPOSITORY or repository.get("permissions", {}).get("push") is not True):
        raise PublicationError("The publishing account or repository permission changed.")

    def valid_pr(pr):
        return (isinstance(pr, dict) and positive(pr.get("number"))
                and pr.get("head", {}).get("sha") == job["head_sha"]
                and pr.get("head", {}).get("ref") == branch
                and pr.get("head", {}).get("repo", {}).get("id") == job["repository_id"]
                and pr.get("base", {}).get("ref") == job["source_branch"]
                and pr.get("base", {}).get("repo", {}).get("id") == job["repository_id"]
                and pr.get("user", {}).get("id") == job["github_account_id"])

    query = parse.urlencode(dict(state="all", head=REPOSITORY.split("/")[0] + ":" + branch,
                                 base=job["source_branch"], per_page=10, page=1))
    existing = api("GET", prefix + "/pulls?" + query)
    if not isinstance(existing, list):
        raise PublicationError("Existing publication could not be verified.")
    if existing:
        if len(existing) == 1 and valid_pr(existing[0]):
            return {"pr_number": existing[0]["number"]}
        raise PublicationError("The publication branch is already used by another PR.")

    def current_source():
        source = api("GET", prefix + "/pulls/" + str(job["pr_number"]))
        if (source.get("state") != "open" or source.get("merged")
                or source.get("head", {}).get("sha") != job["base_sha"]
                or source.get("head", {}).get("ref") != job["source_branch"]
                or source.get("head", {}).get("repo", {}).get("id") != job["repository_id"]
                or source.get("base", {}).get("sha") != job["source_base_sha"]
                or source.get("base", {}).get("repo", {}).get("id") != job["repository_id"]):
            raise PublicationError("The reviewed source PR changed before publication.")

    current_source()
    ref = api("GET", prefix + "/git/ref/heads/" + parse.quote(branch, safe=""), None, True)
    if ref is not None and ref.get("object", {}).get("sha") != job["head_sha"]:
        raise PublicationError("The dedicated repair branch has different source.")
    if ref is None:
        with tempfile.TemporaryDirectory(prefix="vp3-publish-") as folder:
            repo = str(Path(folder) / "candidate.git")
            git(["init", "--quiet", "--bare", repo])
            git(["--git-dir", repo, "remote", "add", "origin", "https://github.com/" + REPOSITORY + ".git"])
            git(["--git-dir", repo, "fetch", "--quiet", "--no-tags", "--depth=1", "origin", job["base_sha"]])
            git(["--git-dir", repo, "fetch", "--quiet", job["bundle_path"], "HEAD"])
            git(["--git-dir", repo, "merge-base", "--is-ancestor", job["base_sha"], job["head_sha"]])
            current_source()
            authorize()
            # A fixed new branch is the only ref this publisher can write.
            git(["--git-dir", repo, "push", "--quiet", "--force-with-lease=refs/heads/" + branch + ":", "origin", job["head_sha"] + ":refs/heads/" + branch])
    current_source()
    authorize()
    pr = api("POST", prefix + "/pulls", dict(title="Reviewed repair for PR #" + str(job["pr_number"]), head=branch,
             base=job["source_branch"], draft=True,
             body="Prepared and privately staged repair for PR #" + str(job["pr_number"]) + ". Exact candidate: " + job["head_sha"]
                  + ". Review the proposed change and hosted CI before any merge."))
    if not valid_pr(pr):
        raise PublicationError("The created PR did not match the approved candidate.")
    return {"pr_number": pr["number"]}


if __name__ == "__main__":
    try:
        raw = sys.stdin.buffer.readline(16001)
        if len(raw) > 16000:
            raise PublicationError("The publication assignment is too large.")
        def authorize_write():
            # Parent retains the Cloud lease token. The writer receives only a
            # fresh yes/no gate, immediately before each external write.
            print(json.dumps({"gate": "write"}), flush=True)
            if json.loads(sys.stdin.buffer.readline(201)) != {"authorized": True}:
                raise PublicationError("Publication authority changed.")
        result = publish(json.loads(raw.decode("utf-8")), os.environ.get("VP3_AGENT_DEVELOPMENT_PUBLISH_GITHUB_TOKEN", ""), authorize=authorize_write)
        print(json.dumps(result))
    except (PublicationError, OSError, ValueError, TypeError, AttributeError):
        print("GitHub publication could not be confirmed. Review the saved assignment.", file=sys.stderr)
        raise SystemExit(1)
