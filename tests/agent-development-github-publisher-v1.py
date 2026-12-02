#!/usr/bin/env python3
"""Exercise publication identity and idempotency without live GitHub writes."""
import copy
import importlib.util
from pathlib import Path
import tempfile
import subprocess
import unittest

spec = importlib.util.spec_from_file_location("vp3_publisher", Path(__file__).resolve().parents[1] / "workers/agent-development-github-publisher-v1.py")
publisher = importlib.util.module_from_spec(spec)
spec.loader.exec_module(publisher)


class PublisherTest(unittest.TestCase):
    def setUp(self):
        self.job = dict(id="a" * 32, repository="davemt74-lang/software", repository_id=7, github_account_id=1234,
                        pr_number=17, head_sha="b" * 40, base_sha="c" * 40, source_base_sha="d" * 40,
                        source_branch="feature/example", bundle_path="/private/fixture/candidate.bundle")
        self.source = dict(state="open", merged=False, head=dict(sha=self.job["base_sha"], ref=self.job["source_branch"], repo=dict(id=7)),
                           base=dict(sha=self.job["source_base_sha"], repo=dict(id=7)))
        self.pr = dict(number=99, head=dict(sha=self.job["head_sha"], ref="vp3-repair/" + self.job["id"], repo=dict(id=7)),
                       base=dict(ref=self.job["source_branch"], repo=dict(id=7)), user=dict(id=1234))
        self.actor = dict(id=1234)
        self.repo = dict(id=7, full_name=publisher.REPOSITORY, permissions=dict(push=True))
        self.existing, self.ref, self.calls, self.commands = [], None, [], []

    def api(self, method, path, body=None, missing=False):
        self.calls.append((method, path, body))
        if path == "/user":
            return self.actor
        if path == "/repos/" + publisher.REPOSITORY:
            return self.repo
        if "/pulls?" in path:
            return self.existing
        if path.endswith("/pulls/17"):
            return self.source
        if "/git/ref/" in path:
            self.assertTrue(missing)
            return self.ref
        if method == "POST" and path.endswith("/pulls"):
            self.assertEqual(body["head"], "vp3-repair/" + self.job["id"])
            self.assertEqual(body["base"], self.job["source_branch"])
            self.assertIs(body["draft"], True)
            return self.pr
        self.fail("Unexpected publication API request")

    def run_publish(self, job=None):
        return publisher.publish(job or self.job, "fixture-write-token-" + "x" * 24, self.api, self.commands.append)

    def test_only_the_exact_new_repair_branch_is_written(self):
        self.assertEqual(self.run_publish(), dict(pr_number=99))
        pushes = [args for args in self.commands if "push" in args]
        self.assertEqual(len(pushes), 1)
        self.assertEqual(pushes[0][-1], self.job["head_sha"] + ":refs/heads/vp3-repair/" + self.job["id"])
        self.assertNotIn("--force", pushes[0])
        self.assertEqual([method for method, _, _ in self.calls if method != "GET"], ["POST"])
        self.assertTrue(all("/merge" not in path for _, path, _ in self.calls))

    def test_uncertain_publication_recovers_existing_pr_without_any_write(self):
        self.existing = [self.pr]
        self.source["head"]["sha"] = "e" * 40
        self.assertEqual(self.run_publish(), dict(pr_number=99))
        self.assertFalse(self.commands)
        self.assertTrue(all(method == "GET" for method, _, _ in self.calls))

    def test_existing_exact_branch_is_not_pushed_again(self):
        self.ref = dict(object=dict(sha=self.job["head_sha"]))
        self.assertEqual(self.run_publish(), dict(pr_number=99))
        self.assertFalse(self.commands)

    def test_mismatched_account_repository_and_permission_stop_before_writes(self):
        for changed in ["account", "repository", "permission"]:
            with self.subTest(changed=changed):
                self.setUp()
                if changed == "account":
                    self.actor["id"] = 4567
                elif changed == "repository":
                    self.repo["id"] = 8
                else:
                    self.repo["permissions"]["push"] = False
                with self.assertRaises(publisher.PublicationError):
                    self.run_publish()
                self.assertFalse(self.commands)
                self.assertTrue(all(method == "GET" for method, _, _ in self.calls))

    def test_changed_source_and_foreign_branch_are_never_overwritten(self):
        for changed in ["head", "base", "fork", "closed", "branch"]:
            with self.subTest(changed=changed):
                self.setUp()
                if changed == "head":
                    self.source["head"]["sha"] = "e" * 40
                elif changed == "base":
                    self.source["base"]["sha"] = "e" * 40
                elif changed == "fork":
                    self.source["head"]["repo"]["id"] = 8
                elif changed == "closed":
                    self.source["state"] = "closed"
                else:
                    self.ref = dict(object=dict(sha="e" * 40))
                with self.assertRaises(publisher.PublicationError):
                    self.run_publish()
                self.assertFalse(self.commands)
                self.assertTrue(all(method == "GET" for method, _, _ in self.calls))

    def test_different_existing_pr_is_never_treated_as_the_publication(self):
        self.existing = [copy.deepcopy(self.pr)]
        self.existing[0]["head"]["sha"] = "e" * 40
        with self.assertRaises(publisher.PublicationError):
            self.run_publish()
        self.assertFalse(self.commands)

    def test_malformed_source_cannot_retarget_the_fixed_repository_or_ref(self):
        for field, value in [("repository", "other/repo"), ("id", "main"), ("base_sha", "HEAD"),
                             ("source_branch", "../main"), ("source_branch", "feature; echo token"),
                             ("bundle_path", "relative.bundle"), ("github_account_id", True)]:
            with self.subTest(field=field, value=value):
                job = dict(self.job, **{field: value})
                with self.assertRaises(publisher.PublicationError):
                    self.run_publish(job)
        self.assertFalse(self.calls)
        self.assertFalse(self.commands)

    def test_actual_git_bundle_push_and_concurrent_branch_creation(self):
        for concurrent in (False, True):
            with self.subTest(concurrent=concurrent), tempfile.TemporaryDirectory() as folder:
                self.setUp()
                root=Path(folder);source=root/'source';remote=root/'remote.git';bundle=root/'candidate.bundle'
                def run(*args):
                    return subprocess.run(['git',*map(str,args)],check=True,capture_output=True,text=True).stdout.strip()
                run('init','--quiet',source);run('-C',source,'config','user.name','Fixture');run('-C',source,'config','user.email','fixture@example.test')
                (source/'app.php').write_text('base\n');run('-C',source,'add','.');run('-C',source,'commit','--quiet','-m','Base')
                base=run('-C',source,'rev-parse','HEAD')
                (source/'app.php').write_text('tested repair\n');run('-C',source,'commit','--quiet','-am','Repair');head=run('-C',source,'rev-parse','HEAD')
                run('-C',source,'bundle','create',bundle,'HEAD','^'+base);run('init','--quiet','--bare',remote)
                run('-C',source,'push','--quiet',remote,base+':refs/heads/feature/example')
                self.job.update(base_sha=base,head_sha=head,bundle_path=str(bundle))
                self.source['head']['sha']=base;self.pr['head']['sha']=head
                branch='refs/heads/vp3-repair/'+self.job['id'];gates=[]
                def git(args):
                    args=list(args)
                    if 'remote' in args and 'add' in args:
                        args[-1]=str(remote)
                    if 'push' in args and concurrent:
                        run('--git-dir',remote,'update-ref',branch,base)
                    publisher.git_command(args,'fixture-write-token-'+'x'*24)
                if concurrent:
                    with self.assertRaises(publisher.PublicationError):
                        publisher.publish(self.job,'fixture-write-token-'+'x'*24,self.api,git,lambda:gates.append('current'))
                    self.assertEqual(run('--git-dir',remote,'rev-parse',branch),base)
                    self.assertFalse([call for call in self.calls if call[0]=='POST'])
                else:
                    self.assertEqual(publisher.publish(self.job,'fixture-write-token-'+'x'*24,self.api,git,lambda:gates.append('current')),dict(pr_number=99))
                    self.assertEqual(run('--git-dir',remote,'rev-parse',branch),head)
                    self.assertEqual(gates,['current','current'])

    def test_permission_change_after_branch_push_prevents_pr_creation(self):
        gates=[]
        def authorize():
            gates.append('current')
            if len(gates)==2:
                raise publisher.PublicationError('Revoked fixture permission')
        with self.assertRaises(publisher.PublicationError):
            publisher.publish(self.job,'fixture-write-token-'+'x'*24,self.api,self.commands.append,authorize)
        self.assertEqual(len([args for args in self.commands if 'push' in args]),1)
        self.assertFalse([call for call in self.calls if call[0]=='POST'])


if __name__ == "__main__":
    unittest.main(verbosity=2)
