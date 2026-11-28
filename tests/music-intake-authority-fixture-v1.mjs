import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import {createHash} from 'node:crypto';
import {fileURLToPath} from 'node:url';
import {startMusicIntakeFixture} from './music-intake-fixture-v1.mjs';

const repository=path.resolve(path.dirname(fileURLToPath(import.meta.url)),'..');

/** Actual intake HTML/JSON/multipart routes with canonical role-permission SQL. */
export async function startMusicIntakeAuthorityFixture(){
  const f=await startMusicIntakeFixture();
  try{
    for(const file of ['includes/permissions.php','tests/fixtures/music-intake-authority-v1.php']){
      const destination=path.join(f.root,file);fs.mkdirSync(path.dirname(destination),{recursive:true});
      fs.copyFileSync(path.join(repository,file),destination);
    }
    fs.appendFileSync(path.join(f.root,'includes/bootstrap.php'),`
require_once STONEFELLOW_ROOT.'/tests/fixtures/music-intake-authority-v1.php';
music_intake_authority_load_permissions_v1();
db()->setAttribute(PDO::ATTR_STATEMENT_CLASS,[MusicIntakeAuthorityHttpStatementV1::class,[]]);
`);
    f.run('music_intake_authority_seed_v1(db()); db()->exec("PRAGMA journal_mode=WAL");');
    assert.equal(f.run("echo has_permission('account.access',current_user())?'yes':'no';"),'yes','Canonical seeded account grant is effective');
    assert.equal(f.run("echo has_permission('tracks.manage',current_user())?'yes':'no';"),'no','Workspace owner does not receive a global track-management shortcut');
    const grant=(role='artist')=>f.execute("INSERT INTO role_permissions(role,permission_key) VALUES(?,'account.access')",[role]);
    const revoke=(role='artist')=>f.execute("DELETE FROM role_permissions WHERE role=? AND permission_key='account.access'",[role]);
    const arm=(role='artist',boundary='before-lock')=>{
      fs.rmSync(path.join(f.root,'intake-authority-revoked.json'),{force:true});
      fs.writeFileSync(path.join(f.root,'intake-authority-revoke.json'),JSON.stringify({role,boundary}));
    };
    const fired=()=>JSON.parse(fs.readFileSync(path.join(f.root,'intake-authority-revoked.json'),'utf8'));
    const snapshot=()=>Object.fromEntries(Object.entries(f.snapshot()).filter(([name])=>!['permissions','role_permissions'].includes(name)));
    const hashes=directory=>{
      const output={};
      const walk=dir=>{
        if(!fs.existsSync(dir))return;
        for(const entry of fs.readdirSync(dir,{withFileTypes:true})){
          const filename=path.join(dir,entry.name);
          if(entry.isDirectory())walk(filename);
          else if(entry.name!=='.lock')output[path.relative(directory,filename)]=createHash('sha256').update(fs.readFileSync(filename)).digest('hex');
        }
      };
      walk(directory);return output;
    };
    return {...f,grant,revoke,arm,fired,authoritySnapshot:snapshot,hashes,get logs(){return f.logs;}};
  }catch(error){f.close();throw error;}
}
