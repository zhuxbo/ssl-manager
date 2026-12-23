"""发布站验收后的 Gitea 附件发布与 GitHub 受保护分支同步。"""
from __future__ import annotations

import argparse
import hashlib
import json
from pathlib import Path
import re
import shutil
import subprocess
import sys
import tempfile
import time


def require(condition, message):
    if not condition:
        raise RuntimeError(message)


def command(*args, data=None):
    return subprocess.run(args, input=data, stdout=subprocess.PIPE, text=True,
                          check=True, timeout=300).stdout.strip()


def gitea(path="", *, method="GET", body=None, missing=False, download=None):
    # tea api 在 HTTP 4xx 时也可能退出 0。-i 把状态行写到 stderr。
    endpoint = "repos/{owner}/{repo}" + path
    args = ["tea", "api", "-R", "origin", "-i", "-X", method]
    if body is not None:
        args.extend(["-d", "@-"])
    if download:
        args.extend(["-o", str(download)])
        endpoint = path
    result = subprocess.run([*args, endpoint], capture_output=True, timeout=300,
                            input=json.dumps(body).encode() if body is not None else None)
    codes = re.findall(rb"^HTTP/\S+ (\d{3})", result.stderr, re.M)
    status = int(codes[-1]) if codes else 0
    if missing and status == 404:
        return None
    require(not result.returncode and 200 <= status < 300,
            f"Gitea {method} {path} 失败 (HTTP {status})，请检查 tea 登录和权限")
    if not download and result.stdout.strip():
        return json.loads(result.stdout)


def digest(path):
    with path.open("rb") as stream:
        sha = hashlib.sha256()
        for block in iter(lambda: stream.read(1024 * 1024), b""):
            sha.update(block)
        return sha.hexdigest()


def assets_by_name(release):
    assets = {a["name"]: a for a in release["assets"]}
    require(len(assets) == len(release["assets"]), "Gitea 存在重复附件名")
    return assets


def same_asset(base, asset, source, temp):
    if not asset or asset["size"] != source.stat().st_size:
        return False
    url = asset["browser_download_url"]
    require(url.startswith(base + "/releases/download/"), "Gitea 附件不属于 origin")
    copy = temp / f"download-{asset['id']}"
    gitea(url, download=copy)
    return digest(copy) == digest(source)


def publish_release(base, tag, title, sha, files, temp, verify_only):
    def read():
        return gitea(f"/releases/tags/{tag}", missing=True)

    release = read()
    if not release:
        require(not verify_only, f"Gitea 缺少 {tag} Release")
        args = ["tea", "release", "create", "-R", "origin", "--draft", "--target", sha,
                "--title", title]
        for source in files:
            args.extend(["--asset", str(source)])
        command(*args, tag)
        release = read()
        require(release and release["draft"], f"{tag} 草稿创建失败")
    path = f"/releases/{release['id']}"
    assets = assets_by_name(release)
    verified = {}
    for source in files:
        name = source.name
        old = assets.get(name)
        if same_asset(base, old, source, temp):
            verified[name] = old["id"]
            continue
        require(not verify_only, f"{tag}/{name} 缺失或校验失败")
        # 覆盖前先验证临时附件。中断重试时按内容复用已上传的附件。
        pending = temp / f"pending-{digest(source)}-{name}"
        staged = assets.get(pending.name)
        if staged and not same_asset(base, staged, source, temp):
            gitea(f"{path}/assets/{staged['id']}", method="DELETE")
            staged = None
        if not staged:
            shutil.copyfile(source, pending)
            command("tea", "release", "assets", "create", "-R", "origin", tag, str(pending))
            staged = assets_by_name(gitea(path)).get(pending.name)
            require(same_asset(base, staged, source, temp), f"{name} 暂存附件校验失败")
        if old:
            gitea(f"{path}/assets/{old['id']}", method="DELETE")
        gitea(f"{path}/assets/{staged['id']}", method="PATCH", body={"name": name})
        final = assets_by_name(gitea(path)).get(name)
        require(same_asset(base, final, source, temp), f"{tag}/{name} 回读校验失败")
        verified[name] = final["id"]

    if release["draft"] or release["prerelease"] or release["name"] != title:
        require(not verify_only, f"{tag} 发布状态或标题不符")
        gitea(path, method="PATCH", body={
            "name": title, "draft": False, "prerelease": False, "target_commitish": sha,
        })
    final = read()
    require(final and final["id"] == release["id"] and final["name"] == title
            and not final["draft"] and not final["prerelease"]
            and all(assets_by_name(final).get(n, {}).get("id") == i for n, i in verified.items()),
            f"{tag} 发布状态异常")
    print(f"Gitea {tag} 已校验 {len(files)} 个附件", flush=True)


def publish_assets(base, version, sha, packages, verify_only):
    with tempfile.TemporaryDirectory() as directory:
        temp = Path(directory)
        full, script, upgrade = files = [
            packages / f"ssl-manager-{kind}-{version}.zip" for kind in ("full", "script", "upgrade")
        ]
        sums = temp / "checksums.txt"
        sums.write_text("".join(f"{digest(f)}  {f.name}\n" for f in files))
        tag = f"v{version}"
        publish_release(base, tag, tag, sha, [full, script, upgrade, sums], temp, verify_only)
        latest = []
        for source in (full, script):
            dest = temp / source.name.replace(version, "latest")
            shutil.copyfile(source, dest)
            latest.append(dest)
        publish_release(base, "latest", f"Latest Stable Release ({version})", sha,
                        latest, temp, verify_only)


def review_line(sha):
    pr = gitea(f"/commits/{sha}/pull")
    require(pr["merged"] and pr["merge_commit_sha"] == sha and pr["base"]["ref"] == "main"
            and pr["head"]["ref"] == "dev", "未找到正式提交对应的 Gitea dev → main 合并记录")
    for line in (pr["body"] or "").splitlines():
        if re.fullmatch(r"REVIEW_PASS:\s*\S.*", line):
            return line
    raise RuntimeError("Gitea 合入 PR 正文缺少独立审核签字")


class GitHub:
    def __init__(self, url, sha, version):
        match = re.fullmatch(r"(?:git@github\.com:|https://github\.com/|ssh://git@github\.com/)"
                             r"([\w.-]+/[\w.-]+?)(?:\.git)?", url)
        require(match, "GITHUB_MAIN_PUSH_URL 必须指向 github.com 的 SSH 或 HTTPS 仓库")
        self.repo = match[1]
        self.url = url
        self.sha = sha
        self.tree = command("git", "rev-parse", f"{sha}^{{tree}}")
        self.title = f"release: 同步 v{version} 正式版"

    def api(self, path, method="GET", **fields):
        args = ["gh", "api", "--hostname", "github.com", "-X", method]
        if fields:
            args.extend(["--input", "-"])
        return json.loads(command(*args, f"repos/{self.repo}{path}",
                                  data=json.dumps(fields) if fields else None))

    def wait_ci(self, sha, branch, pr=None):
        event = "pull_request" if pr else "push"
        expected = {"ci.yml", "security-check.yml"}
        if pr:
            expected.add("review-pass-gate.yml")
        print(f"等待 GitHub {event} {branch} {sha[:8]} 检查", flush=True)
        deadline = time.monotonic() + 5400
        while time.monotonic() < deadline:
            runs = self.api(f"/actions/runs?head_sha={sha}&event={event}&per_page=100")
            current = {}
            for run in runs["workflow_runs"]:
                if (run["head_sha"] != sha or run["head_branch"] != branch
                        or run["event"] != event or run["head_repository"]["full_name"] != self.repo):
                    continue
                if pr and (run["created_at"] < pr["created_at"] or
                           (run["pull_requests"] and
                            not any(p["number"] == pr["number"] for p in run["pull_requests"]))):
                    continue
                path = run["path"]
                if run["id"] > current.get(path, {}).get("id", 0):
                    current[path] = run
            for run in current.values():
                if run["status"] == "completed":
                    require(run["conclusion"] == "success", f"GitHub 检查失败 {run['html_url']}")
            if all(f".github/workflows/{name}" in current for name in expected) and all(
                    run["status"] == "completed" for run in current.values()):
                return
            time.sleep(20)
        raise RuntimeError(f"GitHub {event} {sha} 检查缺失或等待超时")

    def synced(self, main):
        return (main["sha"] == self.sha or any(p["sha"] == self.sha for p in main["parents"])) \
            and main["commit"]["tree"]["sha"] == self.tree

    def check_pr(self, pr, signature, base):
        require(pr["head"]["repo"]["full_name"] == self.repo and pr["head"]["ref"] == "dev"
                and pr["head"]["sha"] == self.sha and pr["base"]["sha"] == base
                and pr["base"]["ref"] == "main" and pr["state"] == "open" and not pr["draft"]
                and pr["title"] == self.title and signature in (pr["body"] or "").splitlines(),
                "GitHub dev → main PR 与本次发布不符，停止同步")

    def sync(self, mode):
        main = self.api("/commits/main")
        if not self.synced(main):
            require(mode != "verify", "GitHub main 尚未同步")
            signature = review_line(self.sha)
            owner = self.repo.split("/")[0]
            existing = self.api(f"/pulls?state=open&head={owner}:dev&base=main")
            if existing:
                self.check_pr(existing[0], signature, main["sha"])
            command("git", "fetch", "--no-tags", self.url, "main", "dev")
            # 上次 GitHub 合并产生独有的 merge commit。先验证新合并不会混入额外改动。
            tree = command("git", "merge-tree", "--write-tree", main["sha"], self.sha)
            require(tree == self.tree, "GitHub 预合并源码与发布提交不一致")
            dev = self.api("/commits/dev")["sha"]
            command("git", "merge-base", "--is-ancestor", dev, self.sha)
            if mode == "preflight":
                return
            if dev != self.sha:
                command("git", "push", "--no-follow-tags", self.url, f"{self.sha}:refs/heads/dev")
            pr = existing[0] if existing else self.api(
                "/pulls", "POST", title=self.title, head="dev", base="main", body=signature)
            self.check_pr(pr, signature, main["sha"])
            print(pr["html_url"], flush=True)
            self.wait_ci(self.sha, "dev", pr)
            path = f"/pulls/{pr['number']}"
            self.check_pr(self.api(path), signature, main["sha"])
            result = self.api(path + "/merge", "PUT", sha=self.sha, merge_method="merge")
            require(result["merged"], "GitHub PR 未合并")
            main = self.api("/commits/main")
            require(self.synced(main), "GitHub main 合并后源码不一致")
        if mode != "preflight":
            self.wait_ci(main["sha"], "main")
            require(self.api("/commits/main")["sha"] == main["sha"], "GitHub main 已变化")
            print(f"GitHub main {main['sha'][:8]} 源码与检查均通过")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("mode", choices=["preflight", "publish", "verify"])
    parser.add_argument("version")
    parser.add_argument("sha")
    parser.add_argument("--github", default="")
    args = parser.parse_args()
    require(re.fullmatch(r"\d+\.\d+\.\d+", args.version), "仅允许正式版")
    require(command("git", "rev-parse", "HEAD") == args.sha, "发布提交已变化")
    repo = gitea()
    require(repo["permissions"]["push"], "缺少 Gitea 写权限")
    if args.mode != "preflight":
        refs = command("git", "ls-remote", "origin", "refs/heads/main",
                       f"refs/tags/v{args.version}", "refs/tags/latest").splitlines()
        require(len(refs) == 3 and all(r.split()[0] == args.sha for r in refs),
                "origin/main、版本标签或 latest 已变化")
        publish_assets(repo["html_url"], args.version, args.sha,
                       Path(__file__).resolve().parents[1] / "temp/packages", args.mode == "verify")
    if args.github:
        GitHub(args.github, args.sha, args.version).sync(args.mode)


if __name__ == "__main__":
    try:
        main()
    except (RuntimeError, OSError, ValueError, KeyError, subprocess.SubprocessError) as exc:
        sys.exit(f"发布同步失败 — {exc}")
