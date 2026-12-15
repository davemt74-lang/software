<?php
declare(strict_types=1);

(static function()use($pdo,$admin,$buyer){
    $id=hs_id(89001);
    $draft=hs_draft();
    vp3_hardware_save_v1($pdo,$buyer,$id,0,$draft);
    vp3_hardware_save_v1($pdo,$buyer,$id,1,['name'=>'Newer prototype']+$draft);
    $call=static fn($action,$extra=[],$who=null)=>vp3_hardware_request_v1($pdo,$who??$buyer,
        ['action'=>$action,'id'=>$id]+$extra+['expected_revision'=>2]);
    $list=$call('versions')['versions'];
    hs_check(array_column($list,'revision')===[2,1]&&$list[1]['draft']['name']===$draft['name'],'Versions retain both snapshots');
    hs_denied(404,fn()=>$call('versions',[],$admin),'Admin cannot browse another owner’s designs');
    $copy=$call('version_copy',['new_id'=>hs_id(89002),'name'=>'Workshop copy','source'=>1])['build'];
    hs_check($copy['id']!==$id&&$copy['revision']===1&&$copy['draft']['name']==='Workshop copy','Independent copy');
    $restored=$call('version_restore',['source'=>1])['build'];
    hs_check($restored['revision']===3&&$restored['draft']===$list[1]['draft'],'Restoring creates a new revision');
    hs_denied(409,fn()=>$call('version_restore',['source'=>1]),'Stale restore blocked');
    hs_check(count($call('versions',['expected_revision'=>3])['versions'])===3,'Restoring preserves history');
})();
