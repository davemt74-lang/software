<?php
declare(strict_types=1);

$root=getenv('VP3_CANVAS_RECOVERY_SOURCE');
if (PHP_SAPI!=='cli') {
    require $root.'/tests/fixtures/coding-canvas-recovery-http-v1.php';
    function e($value): string { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }
    return;
}

ob_start();
require $root.'/tests/fixtures/coding-canvas-recovery-http-v1.php';
ob_end_clean();
require_once $root.'/includes/coding-canvas-publishing-v1.php';
vp3_coding_canvas_publishing_install_v1($pdo);

$id='81000000-0000-4000-8000-000000000020';
$initial=['items'=>array_map(static fn(int $i)=>['id'=>$i,'title'=>'Item '.$i,'done'=>$i%3===0],range(1,20))];
$checklist=['html'=>'<h2 id="first"></h2><p id="count"></p><button id="edit">Rename first</button><button id="drop">Remove last</button>',
    'css'=>'','js'=><<<'JS'
function show() {
    const rows=CanvasData.get().items;
    CanvasUI.text('#first',rows[0].title);
    CanvasUI.text('#count',String(rows.length));
}
CanvasUI.on('#edit','click',async () => {
    const copy=CanvasData.get(); copy.items[0].title='Preview edit';
    await CanvasData.save(copy); show();
});
CanvasUI.on('#drop','click',async () => {
    const copy=CanvasData.get(); copy.items.pop();
    await CanvasData.save(copy); show();
});
show();
JS];
$draft=vp3_coding_canvas_save_draft_v1($pdo,$owner,7,11,$id,'Checklist',$checklist,$initial);
vp3_coding_canvas_mark_tested_v1($pdo,$owner,7,$id,1,$draft['state']['revision']);
vp3_coding_canvas_activate_v1($pdo,$owner,7,$id,1,null);
$edit=vp3_coding_canvas_source_save_v1($pdo,$owner,7,11,$id,1,$draft['revision']['source_hash'],agent_event_uuid_v1920(),
    array_replace($checklist,['css'=>'button {font-weight:bold}']),null,1);

$pubId='82000000-0000-4000-8000-000000000020';
$code=['html'=>'<h2>Public schedule</h2>','css'=>'','js'=>''];
$public=vp3_coding_canvas_save_draft_v1($pdo,$owner,7,11,$pubId,'Schedule',$code,['private_note'=>'PRIVATE_FIXTURE']);
$publicEdit=vp3_coding_canvas_source_save_v1($pdo,$owner,7,11,$pubId,1,$public['revision']['source_hash'],agent_event_uuid_v1920(),
    array_replace($code,['css'=>'h2 {color:navy}']),1,null);
$review=vp3_coding_canvas_publication_status_v1($pdo,$owner,7,$pubId,2);
if (!$review['review']['can_preview'] || $review['eligibility']['can_publish']) throw new RuntimeException('Review draft before activation.');
vp3_coding_canvas_mark_tested_v1($pdo,$owner,7,$pubId,2,$publicEdit['state']['revision']);
vp3_coding_canvas_activate_v1($pdo,$owner,7,$pubId,2,null);
if (vp3_coding_canvas_public_release_v1($pdo,'public-schedule')!==null) throw new RuntimeException('Preview must not publish.');
$pub=vp3_coding_canvas_publish_v1($pdo,$owner,7,$pubId,2,'public-schedule',$review['publication']['version']);
if ($pub['publication']['revision']!==2 || !vp3_coding_canvas_public_release_v1($pdo,'public-schedule')) throw new RuntimeException('Verified manual edit must publish.');

$privateId='83000000-0000-4000-8000-000000000020';
$private=vp3_coding_canvas_save_draft_v1($pdo,$owner,7,11,$privateId,'Private history',$checklist,$initial);
$manual=vp3_coding_canvas_source_save_v1($pdo,$owner,7,11,$privateId,1,$private['revision']['source_hash'],agent_event_uuid_v1920(),$code,1,null);
$review=vp3_coding_canvas_publication_status_v1($pdo,$owner,7,$privateId,2);
if ($review['review']['can_preview']) throw new RuntimeException('Manual edits retain the original records restriction.');
// Simulate a pre-upgrade release record and verify the guest reader rechecks its original revision.
vp3_coding_canvas_mark_tested_v1($pdo,$owner,7,$privateId,2,$manual['state']['revision']);
vp3_coding_canvas_activate_v1($pdo,$owner,7,$privateId,2,null);
$row=vp3_coding_canvas_require_row_v1($pdo,1,7,$privateId);
vp3_coding_canvas_write_publication_v1($pdo,$row,null,2,'legacy-checklist',['artifact'=>$code,'commands'=>[]]);
if (vp3_coding_canvas_public_release_v1($pdo,'legacy-checklist')!==null) throw new RuntimeException('Withhold the legacy release.');
$status=vp3_coding_canvas_publication_status_v1($pdo,$owner,7,$privateId,2);
if (empty($status['publication']['withheld'])) throw new RuntimeException('Tell the owner about the withheld link.');
$publicDraft=vp3_coding_canvas_save_draft_v1($pdo,$owner,7,11,'84000000-0000-4000-8000-000000000020','Unpublished schedule',$code,[]);
// A repaired manual revision must retain its initiative-built private origin even with public-looking code.
$chainId='85000000-0000-4000-8000-000000000020';
$jobRow=$pdo->prepare("INSERT INTO agent_workflow_runs(owner_user_id,agent_id,source_kind,dedupe_key,title,goal,status,capability_key)
    VALUES(1,7,'coding_canvas',?,'Fixture',?,'completed',?)");
$goal=['canvas_id'=>$chainId,'conversation_id'=>11];
$jobRow->execute([hash('sha256','review-private-build'),json_encode($goal+['initiative_origin'=>['target'=>'fixture']]),'coding.build']);
$built=vp3_coding_canvas_save_draft_v1($pdo,$owner,7,11,$chainId,'Private initiative',$code,[],(int)$pdo->lastInsertId());
$manuallyEdited=vp3_coding_canvas_source_save_v1($pdo,$owner,7,11,$chainId,1,$built['revision']['source_hash'],agent_event_uuid_v1920(),
    array_replace($code,['css'=>'h2 {color:blue}']),1,null);
$jobRow->execute([hash('sha256','review-repair'),json_encode($goal+['source_revision'=>2]),'coding.repair']);
vp3_coding_canvas_save_draft_v1($pdo,$owner,7,11,$chainId,'Repair',$code,[],(int)$pdo->lastInsertId(),2,null);
foreach ([1,2,3] as $n) {
    $review=vp3_coding_canvas_publication_status_v1($pdo,$owner,7,$chainId,$n);
    if ($review['review']['can_preview']) throw new RuntimeException('Retain private initiative origin through edits and repairs.');
}
echo json_encode(['records'=>$id,'visitor'=>$pubId,'private'=>$privateId,'unpublished'=>$publicDraft['canvas']['id'],'original'=>$initial],JSON_THROW_ON_ERROR);
