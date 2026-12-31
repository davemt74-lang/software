"""Compete for the same owner history lock in a different process."""
from pathlib import Path
from tempfile import TemporaryDirectory
from subprocess import Popen, PIPE
import fcntl, os, time

root = Path(__file__).resolve().parents[1]
php=os.environ.get('VP3_PHP_BINARY','php')
probe="""
define('STONEFELLOW_ROOT',$argv[1]);
require 'includes/ddd-windows-v10.php';
if($argv[3]==='active'){
    vp3_ddd_store_v10(501,static function(&$s){
        vp3_ddd_begin_v10($s,[501,17,170,'test'],'access','scope','open',45,time()-10);
    },true);
}
echo "ready\\n";fflush(STDOUT);
fgets(STDIN);
$t=hrtime(true);
vp3_ddd_observe_v10(501,$argv[2],170,17,'test');
echo round((hrtime(true)-$t)/1e6,3)."\\n";
"""
for status in ('retained','active'):
    for kind in ('beat','jobs'):
        with TemporaryDirectory() as tmp:
            folder=Path(tmp)/'private/runtime-v125/ddd-tests-v10'
            folder.mkdir(parents=True)
            base=folder/'owner-501'
            base.with_suffix('.json').write_text('{"runs":[]}')
            proc=Popen([php,'-r',probe,tmp,kind,status],cwd=root,stdout=PIPE,stdin=PIPE,text=True)
            assert proc.stdout.readline().strip()=='ready'
            with open(base.with_suffix('.lock'),'a+') as f:
                fcntl.flock(f,fcntl.LOCK_EX)
                proc.stdin.write('go\n')
                proc.stdin.flush()
                time.sleep(1.25)
                assert proc.poll()==0,'history lock blocked work'
                assert base.with_suffix('.gap').is_file(),'observation gap not recorded'
                elapsed=float(proc.stdout.readline())
                assert elapsed<=50,(status,kind,elapsed)
                print(status,kind,elapsed,'ms')
