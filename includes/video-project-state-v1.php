<?php
declare(strict_types=1);
require_once __DIR__.'/phone-transactions-v1.php';

/** Source revisions fence every editor save against server-side phone arrivals. */
final class Vp3VideoProjectConflictV1 extends RuntimeException
{
    public function __construct(public readonly array $project)
    {
        parent::__construct('This project changed elsewhere. Review the saved version or save your work as a copy.',409);
    }
}

function vp3_video_project_row_v1(PDO $pdo,int $owner,int $id,bool $lock=false): ?array
{
    $q=$pdo->prepare('SELECT * FROM video_editor_projects WHERE id=? AND user_id=?'
        .($lock&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''));
    $q->execute([$id,$owner]);$row=$q->fetch(PDO::FETCH_ASSOC);return $row?:null;
}

function vp3_video_project_revision_v1(array $row): string
{
    return hash('sha256',json_encode([(int)$row['id'],(int)$row['user_id'],(string)$row['title'],
        (string)$row['settings_json'],(string)$row['timeline_json']],JSON_THROW_ON_ERROR));
}

function vp3_video_project_snapshot_v1(array $row): array
{
    $timeline=json_decode((string)$row['timeline_json'],true,512,JSON_THROW_ON_ERROR);
    $settings=json_decode((string)$row['settings_json'],true,512,JSON_THROW_ON_ERROR);
    if(!is_array($timeline)||!array_is_list($timeline)||!is_array($settings))throw new RuntimeException('Saved project needs repair.',409);
    return ['project_id'=>(int)$row['id'],'title'=>(string)$row['title'],'settings'=>$settings,
        'timeline'=>$timeline,'revision'=>vp3_video_project_revision_v1($row)];
}

/** Upload and editor writers take the owner lock before locking the project. */
function vp3_video_project_write_v1(PDO $pdo,int $owner,int $id,string $title,array $settings,array $timeline,string $expected): array
{
    return vp3_phone_transaction_v1($pdo,static function()use($pdo,$owner,$id,$title,$settings,$timeline,$expected):array{
        $q=$pdo->prepare('SELECT id,is_active FROM users WHERE id=?'.($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''));
        $q->execute([$owner]);$user=$q->fetch(PDO::FETCH_ASSOC);
        if(!$user||empty($user['is_active']))throw new RuntimeException('Account access changed.',403);
        $timelineJson=json_encode($timeline,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        $settingsJson=json_encode($settings,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        if($id>0){
            $row=vp3_video_project_row_v1($pdo,$owner,$id,true);
            if(!$row)throw new RuntimeException('Video project not found.',404);
            if(!preg_match('/\A[a-f0-9]{64}\z/D',$expected)||!hash_equals(vp3_video_project_revision_v1($row),$expected))
                throw new Vp3VideoProjectConflictV1(vp3_video_project_snapshot_v1($row));
            $q=$pdo->prepare('UPDATE video_editor_projects SET title=?,settings_json=?,timeline_json=?,updated_at=CURRENT_TIMESTAMP WHERE id=? AND user_id=?');
            $q->execute([$title,$settingsJson,$timelineJson,$id,$owner]);
        }else{
            $q=$pdo->prepare('INSERT INTO video_editor_projects(user_id,title,settings_json,timeline_json,created_at,updated_at) VALUES(?,?,?,?,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)');
            $q->execute([$owner,$title,$settingsJson,$timelineJson]);$id=(int)$pdo->lastInsertId();
        }
        $out=vp3_video_project_snapshot_v1(vp3_video_project_row_v1($pdo,$owner,$id));
        return $out;
    });
}
