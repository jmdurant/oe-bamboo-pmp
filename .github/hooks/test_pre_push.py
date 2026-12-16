"""Offline unit tests for .github/hooks/pre-push range and gate logic (temp git repos, no network)."""
import importlib.machinery
import importlib.util
import json
import os
import shutil
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

HOOKS = Path(__file__).resolve().parent
REPO_ROOT = HOOKS.parent.parent
ZERO = "0" * 40


def load_hook():
    loader = importlib.machinery.SourceFileLoader("pre_push_hook", str(HOOKS / "pre-push"))
    spec = importlib.util.spec_from_loader("pre_push_hook", loader)
    module = importlib.util.module_from_spec(spec)
    loader.exec_module(module)
    return module


hook = load_hook()


def run(repo, *args):
    return subprocess.run(["git", "-c", "user.name=t", "-c", "user.email=t@example.invalid", *args],
                          cwd=repo, check=True, capture_output=True, text=True).stdout.strip()


def commit(repo, path, message):
    target = Path(repo) / path
    target.parent.mkdir(parents=True, exist_ok=True)
    target.write_text(message + os.urandom(4).hex())
    run(repo, "add", "-A")
    run(repo, "commit", "-q", "-m", message)
    return run(repo, "rev-parse", "HEAD")


class PrePushTests(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.mkdtemp()
        self.addCleanup(shutil.rmtree, self.tmp, ignore_errors=True)
        self.repo = os.path.join(self.tmp, "repo")
        os.makedirs(os.path.join(self.repo, ".github", "scripts"))
        shutil.copy(REPO_ROOT / ".github" / "scripts" / "skip-ci-guard.py",
                    os.path.join(self.repo, ".github", "scripts", "skip-ci-guard.py"))
        run(self.repo, "init", "-q", "-b", "main")
        self.base = commit(self.repo, "README.md", "initial")

    def offenders(self, local, remote=ZERO, extra=()):
        refs = [("refs/heads/main", local, "refs/heads/main", remote)]
        return hook.find_skip_offenders(self.repo, refs, "origin", extra)

    def test_parse_push_lines_drops_deletions_and_garbage(self):
        text = f"refs/heads/a {'a' * 40} refs/heads/a {ZERO}\nrefs/heads/b {ZERO} refs/heads/b {'b' * 40}\nbad line\n"
        self.assertEqual(hook.parse_push_lines(text), [("refs/heads/a", "a" * 40, "refs/heads/a", ZERO)])

    def test_skip_ci_code_commit_in_range_is_refused(self):
        bad = commit(self.repo, "tests/test_x.py", "Add test [skip ci]")
        found = self.offenders(bad, self.base)
        self.assertEqual([o["sha"] for o in found], [bad])
        self.assertEqual(found[0]["files"], ["tests/test_x.py"])

    def test_skip_ci_docs_only_commit_is_allowed(self):
        tip = commit(self.repo, "docs/notes.md", "Notes [skip ci]")
        self.assertEqual(self.offenders(tip, self.base), [])

    def test_code_commit_without_marker_is_allowed(self):
        tip = commit(self.repo, "src/app.py", "Real change")
        self.assertEqual(self.offenders(tip, self.base), [])

    def test_marker_variants_and_trailer_are_detected(self):
        tip = commit(self.repo, "cli/run.py", "Change\n\nskip-checks: true")
        self.assertEqual(len(self.offenders(tip, self.base)), 1)

    def test_already_pushed_skip_commit_below_remote_tip_is_not_rescanned(self):
        commit(self.repo, "src/old.py", "Old [skip ci]")
        remote_tip = commit(self.repo, "src/ok.py", "Fine")
        tip = commit(self.repo, "src/new.py", "New")
        self.assertEqual(self.offenders(tip, remote_tip), [])

    def test_only_the_new_commits_are_reported(self):
        remote_tip = commit(self.repo, "src/ok.py", "Fine")
        bad = commit(self.repo, "stack/x.ps1", "Bad [ci skip]")
        tip = commit(self.repo, "docs/x.md", "Docs")
        self.assertEqual([o["sha"] for o in self.offenders(tip, remote_tip)], [bad])

    def test_new_branch_excludes_commits_the_remote_already_has(self):
        old = commit(self.repo, "src/old.py", "Old [skip ci]")
        run(self.repo, "update-ref", "refs/remotes/origin/main", old)
        tip = commit(self.repo, "src/new.py", "Fresh [skip ci]")
        self.assertEqual([o["sha"] for o in self.offenders(tip, ZERO)], [tip])

    def test_unknown_remote_sha_falls_back_to_remote_refs(self):
        old = commit(self.repo, "src/old.py", "Old [skip ci]")
        run(self.repo, "update-ref", "refs/remotes/origin/main", old)
        tip = commit(self.repo, "src/ok.py", "Fine")
        self.assertEqual(self.offenders(tip, "f" * 40), [])

    def test_extra_paths_extend_the_defaults(self):
        tip = commit(self.repo, "oe-module-x/app.php", "Module [skip ci]")
        self.assertEqual(self.offenders(tip, self.base), [])
        self.assertEqual(len(self.offenders(tip, self.base, ("oe-",))), 1)

    def test_merge_commit_files_are_inspected(self):
        run(self.repo, "checkout", "-q", "-b", "side")
        commit(self.repo, "src/side.py", "Side work")
        run(self.repo, "checkout", "-q", "main")
        commit(self.repo, "docs/main.md", "Main docs")
        run(self.repo, "merge", "--no-ff", "-q", "-m", "Merge side [skip ci]", "side")
        tip = run(self.repo, "rev-parse", "HEAD")
        self.assertIn("Merge side [skip ci]", [o["subject"] for o in self.offenders(tip, self.base)])

    def test_read_gates(self):
        path = os.path.join(self.tmp, "gates")
        Path(path).write_text("# c\n\nskip-ci-paths: a/ b/\ngate: echo one\ngate: exit 3\n")
        self.assertEqual(hook.read_gates(path), (["a/", "b/"], ["echo one", "exit 3"]))
        self.assertEqual(hook.read_gates(os.path.join(self.tmp, "absent")), ([], []))
        Path(path).write_text("bogus: x\n")
        with self.assertRaises(ValueError):
            hook.read_gates(path)

    def test_nightly_lines_are_left_out_on_push_and_follow_the_gates_at_night(self):
        path = os.path.join(self.tmp, "gates")
        Path(path).write_text("nightly: suite one\ngate: lint\nnightly: suite two\n")
        self.assertEqual(hook.read_gates(path), ([], ["lint"]))
        self.assertEqual(hook.read_gates(path, include_nightly=True), ([], ["lint", "suite one", "suite two"]))

    def test_run_gates_reports_failures_and_timeouts(self):
        os.environ["PRE_PUSH_GATE_TIMEOUT"] = "1"
        self.addCleanup(os.environ.pop, "PRE_PUSH_GATE_TIMEOUT")
        failed = hook.run_gates(self.repo, ["true", "exit 3", "sleep 5", 'test "$HOOK_BASE" = abc && test -n "$PYTHON"'], "abc")
        self.assertEqual(failed, ["exit 3", "sleep 5"])

    def test_push_runs_gates_but_never_nightly_suites(self):
        Path(self.repo, ".github", "hooks").mkdir(parents=True)
        Path(self.repo, ".github", "hooks", "pre-push.gates").write_text(
            "gate: touch gate-ran\nnightly: touch suite-ran\n")
        tip = commit(self.repo, "src/ok.py", "Fine")
        cwd = os.getcwd()
        os.chdir(self.repo)
        try:
            self.assertEqual(hook.main(["pre-push", "origin"], f"refs/heads/main {tip} refs/heads/main {self.base}\n"), 0)
        finally:
            os.chdir(cwd)
        self.assertTrue(Path(self.repo, "gate-ran").exists())
        self.assertFalse(Path(self.repo, "suite-ran").exists())

    def test_nightly_mode_runs_everything_and_reports_failures_by_command(self):
        Path(self.repo, ".github", "hooks").mkdir(parents=True)
        Path(self.repo, ".github", "hooks", "pre-push.gates").write_text(
            "gate: true\nnightly: printf RAW-%s OUTPUT; exit 3\nnightly: touch suite-ran\n")
        report = os.path.join(self.tmp, "report.json")
        cwd = os.getcwd()
        os.chdir(self.repo)
        try:
            self.assertEqual(hook.main(["pre-push", "--nightly", "--json", report], ""), 1)
            self.assertEqual(hook.main(["pre-push", "--nightly"], ""), 2)
        finally:
            os.chdir(cwd)
        data = json.loads(Path(report).read_text())
        self.assertEqual(data["mode"], "nightly")
        self.assertEqual([(g["command"], g["passed"], g["exit_code"]) for g in data["gates"]],
                         [("true", True, 0), ("printf RAW-%s OUTPUT; exit 3", False, 3), ("touch suite-ran", True, 0)])
        self.assertTrue(Path(self.repo, "suite-ran").exists())
        self.assertNotIn("RAW-OUTPUT", Path(report).read_text())

    def test_nightly_mode_with_no_gates_fails(self):
        report = os.path.join(self.tmp, "report.json")
        cwd = os.getcwd()
        os.chdir(self.repo)
        try:
            self.assertEqual(hook.main(["pre-push", "--nightly", "--json", report], ""), 1)
        finally:
            os.chdir(cwd)

    def test_main_end_to_end(self):
        good = commit(self.repo, "src/ok.py", "Fine")
        bad = commit(self.repo, "src/bad.py", "Bad [skip ci]")
        cwd, stdin_text = os.getcwd(), f"refs/heads/main {bad} refs/heads/main {self.base}\n"
        os.chdir(self.repo)
        try:
            self.assertEqual(hook.main(["pre-push", "origin"], stdin_text), 1)
            self.assertEqual(hook.main(["pre-push", "origin"], f"refs/heads/main {good} refs/heads/main {self.base}\n"), 0)
            self.assertEqual(hook.main(["pre-push", "origin"], ""), 0)
        finally:
            os.chdir(cwd)


class MissingDependencyTests(unittest.TestCase):
    """A worktree without the main checkout's ignored dependency directories is refused before any gate runs."""

    def setUp(self):
        self.tmp = Path(tempfile.mkdtemp())
        self.addCleanup(shutil.rmtree, self.tmp, True)
        self.main = self.tmp / "main"
        self.main.mkdir()
        run = lambda *a, cwd=self.main: subprocess.run(["git", *a], cwd=cwd, check=True, capture_output=True)
        run("init", "-q")
        (self.main / ".gitignore").write_text("node_modules/\n")
        (self.main / "app").mkdir()
        (self.main / "app" / "package-lock.json").write_text("{}")
        run("add", "-A")
        run("-c", "user.name=t", "-c", "user.email=t@example.invalid", "commit", "-qm", "init")
        (self.main / "app" / "node_modules").mkdir()
        (self.main / "app" / "node_modules" / "dep.js").write_text("")
        self.tree = self.tmp / "tree"
        run("worktree", "add", "-q", str(self.tree))
        self.hook = load_hook()

    def test_missing_directory_is_reported_and_main_checkout_is_exempt(self):
        self.assertEqual(self.hook.missing_dependencies(str(self.tree)), ["app/node_modules"])
        self.assertEqual(self.hook.missing_dependencies(str(self.main)), [])

    def test_linked_directory_satisfies_the_check(self):
        (self.tree / "app" / "node_modules").symlink_to(self.main / "app" / "node_modules")
        self.assertEqual(self.hook.missing_dependencies(str(self.tree)), [])


if __name__ == "__main__":
    unittest.main()
