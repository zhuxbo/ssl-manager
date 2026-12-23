"""发布同步回归测试。Git 命令和两个平台的请求均在本地模拟。"""
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "scripts"))
import release_sync as sync


class GiteaTest(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.directory = Path(tmp.name)
        self.base = "https://example.test/team/repo"
        self.files = {}
        self.releases = {}
        self.writes = []
        self.interrupt = False
        for kind in ("full", "script", "upgrade"):
            (self.directory / f"ssl-manager-{kind}-1.0.0.zip").write_text(kind)
        for name, fn in (("gitea", self.api), ("command", self.command)):
            mock = patch.object(sync, name, side_effect=fn)
            mock.start()
            self.addCleanup(mock.stop)

    def upload(self, tag, path):
        i = len(self.files) + 1
        self.files[i] = path.read_bytes()
        self.releases[tag]["assets"].append(dict(
            id=i, name=path.name, size=len(self.files[i]),
            browser_download_url=f"{self.base}/releases/download/{tag}/{i}"))

    def command(self, *args):
        self.writes.append(args)
        if args[:3] == ("tea", "release", "create"):
            self.assertIn("--draft", args)
            tag = args[-1]
            self.releases[tag] = dict(id=tag, draft=True, name=args[args.index("--title")+1],
                                      prerelease=False, assets=[])
            for i, arg in enumerate(args):
                if arg == "--asset":
                    self.upload(tag, Path(args[i+1]))
        else:
            self.assertEqual(args[:6], ("tea", "release", "assets", "create", "-R", "origin"))
            self.upload(args[-2], Path(args[-1]))

    def api(self, path, method="GET", body=None, download=None, **kwargs):
        if download:
            download.write_bytes(self.files[int(path.split("/")[-1])])
            return
        tag = path.removeprefix("/releases/").removeprefix("tags/").split("/")[0]
        if method == "GET":
            return self.releases.get(tag)
        self.writes.append((method, path))
        release = self.releases[tag]
        if "/assets/" in path:
            asset = next(a for a in release["assets"] if a["id"] == int(path.split("/")[-1]))
            if method == "DELETE":
                release["assets"].remove(asset)
            else:
                if self.interrupt:
                    raise RuntimeError("模拟中断")
                asset.update(body)
        else:
            self.assertEqual(method, "PATCH")
            release.update(body)

    def publish(self, verify=False):
        sync.publish_assets(self.base, "1.0.0", "sha", self.directory, verify)

    def test_publish_resume_and_verify(self):
        self.publish()
        self.assertEqual([len(r["assets"]) for r in self.releases.values()], [4, 2])
        self.assertFalse(any(r["draft"] for r in self.releases.values()))
        self.writes.clear()
        self.publish()
        self.publish(True)
        self.assertFalse(self.writes)
        # 同大小错误内容不能通过校验。覆盖在删除旧附件后中断，下次复用已核验的临时附件。
        self.files[5] = b"oops"
        with self.assertRaisesRegex(RuntimeError, "校验失败"):
            self.publish(True)
        self.assertFalse(self.writes)
        self.interrupt = True
        with self.assertRaisesRegex(RuntimeError, "模拟中断"):
            self.publish()
        self.interrupt = False
        self.publish()
        self.publish(True)
        self.assertEqual(len(self.files), 7)
        self.assertEqual(len(self.releases["latest"]["assets"]), 2)

    def test_invalid_staged_asset_does_not_delete_old(self):
        self.publish()
        self.files[5] = b"oops"
        self.writes.clear()
        upload = self.upload

        def corrupt(tag, source):
            upload(tag, source)
            self.files[len(self.files)] = b"oops"

        with patch.object(self, "upload", corrupt), self.assertRaisesRegex(RuntimeError, "暂存"):
            self.publish()
        self.assertNotIn(("DELETE", "/releases/latest/assets/5"), self.writes)
        self.writes.clear()
        self.publish()
        self.assertEqual(self.writes[0], ("DELETE", "/releases/latest/assets/7"))
        self.assertEqual(len(self.releases["latest"]["assets"]), 2)
        self.publish(True)


class ApiTest(unittest.TestCase):
    def test_tea_zero_exit_http_errors(self):
        with patch.object(subprocess, "run") as call:
            call.return_value = subprocess.CompletedProcess([], 0, b'{}', b"HTTP/1.1 404 Not Found")
            self.assertIsNone(sync.gitea("/missing", missing=True))
            call.return_value.stderr = b"HTTP/1.1 405 Method Not Allowed"
            with self.assertRaisesRegex(RuntimeError, "405"):
                sync.gitea("/upload", missing=True)

    def test_missing_signature_is_rejected(self):
        pr = dict(merged=True, merge_commit_sha="sha", base={"ref": "main"},
                  head={"ref": "dev"}, body="REVIEW_PASS:")
        with patch.object(sync, "gitea", return_value=pr), self.assertRaisesRegex(RuntimeError, "签字"):
            sync.review_line("sha")


class GitHubTest(unittest.TestCase):
    def setUp(self):
        self.sha = "release"
        self.url = "git@github.com:team/repo.git"
        self.signature = "REVIEW_PASS: test"
        self.main = dict(sha="base", parents=[], commit={"tree": {"sha": "old"}})
        self.pr = dict(head={"repo": {"full_name": "team/repo"}, "ref": "dev", "sha": self.sha},
                       base={"ref": "main", "sha": "base"}, state="open", draft=False, number=7,
                       title="release: 同步 v1.0.0 正式版", body=self.signature,
                       created_at="2026-01-01", html_url="PR")
        self.open = []
        self.merged = False
        self.failed = False
        self.commands = []
        for target, fn in (("command", self.command), ("review_line", lambda sha: self.signature)):
            mock = patch.object(sync, target, side_effect=fn)
            mock.start()
            self.addCleanup(mock.stop)
        self.gh = sync.GitHub(self.url, self.sha, "1.0.0")
        self.gh.api = self.api

    def command(self, *args):
        self.commands.append(args)
        return "tree"

    def api(self, path, method="GET", **fields):
        if path == "/commits/main":
            return self.main
        if path == "/commits/dev":
            return {"sha": "base"}
        if path.startswith("/pulls?"):
            return self.open
        if path == "/pulls":
            self.assertFalse(self.open)
            self.assertEqual(fields["body"], self.signature)
            self.open.append(self.pr)
            return self.pr
        if path == "/pulls/7":
            return self.pr
        if path == "/pulls/7/merge":
            self.assertEqual(fields, dict(sha=self.sha, merge_method="merge"))
            self.merged = True
            self.main = dict(sha="merged", parents=[{"sha": "base"}, {"sha": self.sha}],
                             commit={"tree": {"sha": "tree"}})
            return {"merged": True}
        self.assertTrue(path.startswith("/actions/runs?"))
        event = "push" if self.merged else "pull_request"
        sha, branch = ("merged", "main") if self.merged else (self.sha, "dev")
        self.assertIn(f"head_sha={sha}&event={event}", path)
        runs = [dict(head_sha=sha, head_branch=branch, head_repository={"full_name": "team/repo"},
                     event=event, created_at="2026-01-02", pull_requests=[], id=i+1,
                     path=f".github/workflows/{name}.yml", status="completed", html_url="CI",
                     conclusion="failure" if self.failed else "success")
                for i, name in enumerate(["ci", "security-check", "review-pass-gate"])]
        return {"workflow_runs": runs}

    def test_protected_main_and_idempotent_resume(self):
        self.gh.sync("preflight")
        self.assertFalse(self.open)
        self.assertFalse(any("push" in cmd for cmd in self.commands))
        self.gh.sync("publish")
        self.assertTrue(self.merged)
        self.gh.sync("publish")
        self.assertEqual([cmd for cmd in self.commands if "push" in cmd], [
            ("git", "push", "--no-follow-tags", self.url, "release:refs/heads/dev")])
        self.main["commit"]["tree"]["sha"] = "unexpected"
        with self.assertRaisesRegex(RuntimeError, "尚未同步"):
            self.gh.sync("verify")

    def test_failed_ci_then_reuse_same_pr(self):
        self.failed = True
        with self.assertRaisesRegex(RuntimeError, "检查失败"):
            self.gh.sync("publish")
        self.assertFalse(self.merged)
        self.failed = False
        self.gh.sync("publish")
        self.assertTrue(self.merged)

    def test_stale_or_missing_checks_never_merge(self):
        self.pr["created_at"] = "2026-01-03"
        with patch.object(sync.time, "monotonic", side_effect=[0, 1, 9999]), \
                patch.object(sync.time, "sleep"), self.assertRaisesRegex(RuntimeError, "超时"):
            self.gh.sync("publish")
        self.assertFalse(self.merged)

    def test_reject_changed_head_before_merge(self):
        def move(*args):
            self.pr["head"]["sha"] = "unreviewed"

        with patch.object(self.gh, "wait_ci", side_effect=move), self.assertRaisesRegex(RuntimeError, "不符"):
            self.gh.sync("publish")
        self.assertFalse(self.merged)


if __name__ == "__main__":
    unittest.main()
