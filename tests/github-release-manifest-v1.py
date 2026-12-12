#!/usr/bin/env python3
import hashlib
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile
import unittest
import zipfile

ROOT=Path(__file__).resolve().parents[1]
BUILDER=ROOT/'tools/github-release-manifest-v1.py'


def run(arguments, root=None, check=True):
    return subprocess.run([str(value) for value in arguments],cwd=root,check=check,text=True,capture_output=True)


def fixture(root):
    root=Path(root);source=root/'source';package=root/'package';source.mkdir(parents=True);package.mkdir()
    files={'index.php':"<?php echo 'fixture index';\n",'chat.php':"<?php echo 'fixture Chat';\n",'upgrade.php':'<?php // additive fixture upgrade\n','includes/bootstrap.php':'<?php // fixture host\n',
           '.htaccess':'Options -Indexes\n','vendor/example/data.txt':'bounded committed deployment data\n','docs/GITHUB-RELEASE-MANAGEMENT-DEPLOY.txt':'Run normal Database Upgrade.\n',
           'config.php':'PRIVATE_CONFIG_MUST_NOT_SHIP','private/secret.txt':'PRIVATE_TOKEN_MUST_NOT_SHIP','uploads/private.dat':'PRIVATE_UPLOAD_MUST_NOT_SHIP','.env.local':'PRIVATE_ENV_MUST_NOT_SHIP','tests/private.php':'not a deployment file','README.md':'not deployment prose'}
    if (ROOT/'VP3_LINKED_RELEASE.json').is_file():files['VP3_LINKED_RELEASE.json']=(ROOT/'VP3_LINKED_RELEASE.json').read_text()
    policy=json.loads((ROOT/'VP3_RELEASE_POLICY.json').read_text())
    # The fixture follows the current committed policy, including release notes
    # added by later modules. A missing note must still fail native proof.
    for name in policy['upgrade_notes']:
        files.setdefault(name,'Run normal Database Upgrade for this fixture module.\n')
    files['VP3_RELEASE_POLICY.json']=json.dumps(policy,separators=(',',':'))+'\n'
    files['.github/workflows/homeserver-runtime-journey.yml']='name: paired runtime\\n'
    for name in set(policy['required_workflows']+[policy['packager_workflow']]):files[name]='name: fixture workflow\non: push\n'
    for name,content in files.items():
        path=source/name;path.parent.mkdir(parents=True,exist_ok=True);path.write_text(content)
    run(['git','init','-q','-b','main'],source);run(['git','add','.'],source);run(['git','-c','user.name=Release fixture','-c','user.email=fixture@example.test','commit','-qm','Exact fixture source'],source)
    commit=run(['git','rev-parse','HEAD'],source).stdout.strip();tree=run(['git','rev-parse','HEAD^{tree}'],source).stdout.strip()
    for name in files:
        if name in {'config.php','.env.local','README.md'} or name.startswith(('private/','uploads/','tests/','.github/')):continue
        target=package/name;target.parent.mkdir(parents=True,exist_ok=True);shutil.copyfile(source/name,target)
    (package/'VP3_RELEASE.json').write_text(json.dumps({'commit':commit,'release':'VP3 Cloud Production'}))
    return {'source':source,'directory':package,'repository':'fixture/private-repo','commit':commit,'tree_sha':tree,'policy':policy,'root':root}


def build(data,check=True):
    return run([sys.executable,BUILDER,'--source',data['source'],'--directory',data['directory'],'--repository',data['repository'],'--commit',data['commit'],'--run-id','501','--run-attempt','2'],check=check)


def export(root):
    data=fixture(root);build(data);archive=Path(root)/'production.zip'
    with zipfile.ZipFile(archive,'w',zipfile.ZIP_DEFLATED) as output:
        for file in sorted(data['directory'].rglob('*')):
            if file.is_file():output.write(file,file.relative_to(data['directory']).as_posix())
    raw=run(['git','ls-tree','-rz','--full-tree',data['commit']],data['source']).stdout
    rows=[];source_files={}
    for row in raw.split('\0'):
        if not row:continue
        metadata,name=row.split('\t',1);mode,kind,sha=metadata.split(' ');rows.append({'path':name,'mode':mode,'type':kind,'sha':sha});source_files[name]=sha
    result={'repository':data['repository'],'repository_id':7,'commit':data['commit'],'tree_sha':data['tree_sha'],'policy':data['policy'],'source_files':source_files,
            'tree':{'sha':data['tree_sha'],'truncated':False,'tree':rows},'package_sha256':hashlib.sha256(archive.read_bytes()).hexdigest(),'archive':str(archive),'directory':str(data['directory']),
            'policy_content':(data['source']/'VP3_RELEASE_POLICY.json').read_text(),'producer':{'id':501,'attempt':2}}
    print(json.dumps(result))


class ManifestTests(unittest.TestCase):
    def setUp(self):
        self.temp=tempfile.TemporaryDirectory(prefix='vp3-release-manifest-');self.addCleanup(self.temp.cleanup);self.data=fixture(self.temp.name)

    def test_all_policy_upgrade_notes_are_committed_and_packaged(self):
        for name in self.data['policy']['upgrade_notes']:
            self.assertTrue((self.data['source']/name).is_file())
            self.assertEqual((self.data['source']/name).read_bytes(),(self.data['directory']/name).read_bytes())
    def rejected(self):
        self.assertNotEqual(build(self.data,check=False).returncode,0)
    def test_complete_exact_source(self):
        build(self.data);manifest=json.loads((self.data['directory']/'VP3_RELEASE_MANIFEST.json').read_text())
        self.assertEqual(manifest['commit'],self.data['commit']);self.assertEqual(manifest['producer_run_id'],501);self.assertEqual(manifest['producer_run_attempt'],2)
        self.assertEqual(manifest['file_count'],len(manifest['files']));self.assertEqual(manifest['total_bytes'],sum(row['bytes'] for row in manifest['files']))
        names={row['path'] for row in manifest['files']};self.assertIn('.htaccess',names);self.assertNotIn('config.php',names);self.assertNotIn('private/secret.txt',names)
    def test_changed_payload(self):
        (self.data['directory']/'index.php').write_text('unreviewed code');self.rejected()
    def test_missing_payload(self):
        (self.data['directory']/'includes/bootstrap.php').unlink();self.rejected()
    def test_extra_payload(self):
        (self.data['directory']/'patch-only.txt').write_text('extra');self.rejected()
    def test_wrong_commit(self):
        self.data['commit']='a'*40;self.rejected()
    def test_wrong_runtime_marker(self):
        (self.data['directory']/'VP3_RELEASE.json').write_text(json.dumps({'commit':'b'*40}));self.rejected()
    def test_source_symlink(self):
        (self.data['source']/'linked.php').symlink_to('index.php');run(['git','add','.'],self.data['source']);run(['git','-c','user.name=Release fixture','-c','user.email=fixture@example.test','commit','-qm','Link fixture'],self.data['source']);self.data['commit']=run(['git','rev-parse','HEAD'],self.data['source']).stdout.strip();self.rejected()
    def test_package_symlink(self):
        (self.data['directory']/'outside').symlink_to(self.data['source'],target_is_directory=True);self.rejected()
    def test_no_secret_overlay(self):
        (self.data['directory']/'config.php').write_text('runtime configuration');self.rejected()
    def test_unresolved_lfs(self):
        name='large-asset.bin';content='version https://git-lfs.github.com/spec/v1\noid sha256:'+'a'*64+'\nsize 123\n';(self.data['source']/name).write_text(content);run(['git','add','.'],self.data['source']);run(['git','-c','user.name=Release fixture','-c','user.email=fixture@example.test','commit','-qm','LFS pointer fixture'],self.data['source']);self.data['commit']=run(['git','rev-parse','HEAD'],self.data['source']).stdout.strip();shutil.copyfile(self.data['source']/name,self.data['directory']/name);self.rejected()
    def test_rebuild_is_deterministic(self):
        build(self.data);first=(self.data['directory']/'VP3_RELEASE_MANIFEST.json').read_bytes();build(self.data);self.assertEqual(first,(self.data['directory']/'VP3_RELEASE_MANIFEST.json').read_bytes())


if __name__=='__main__':
    if len(sys.argv)==3 and sys.argv[1]=='--fixture':export(sys.argv[2])
    else:
        result=unittest.TextTestRunner(verbosity=1).run(unittest.defaultTestLoader.loadTestsFromTestCase(ManifestTests))
        if result.wasSuccessful():print('GITHUB_RELEASE_MANIFEST_V1=PASS '+str(result.testsRun)+' cases')
        sys.exit(0 if result.wasSuccessful() else 1)
