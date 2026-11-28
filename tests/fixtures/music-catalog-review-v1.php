<?php
declare(strict_types=1);

/**
 * Seed-only catalog review evidence. The caller supplies the existing metadata
 * fixture's database, authentication, legacy host schema and readable audio.
 * Real canonical writers create every recording, work and contributor below.
 */
function music_catalog_review_fixture_v1(PDO $pdo, int $owner = 11, int $workspaceId = 1): array
{
    $q = $pdo->prepare('SELECT * FROM users WHERE id=?');
    $q->execute([$owner]);
    $user = $q->fetch(PDO::FETCH_ASSOC);
    if (!$user) throw new RuntimeException('Catalog review seed owner is missing.');
    $base = array_replace(music_song_metadata_v1_defaults(['title'=>'Shared composition']), [
        'recording_version'=>'Studio mix', 'isrc'=>'USABC2600101', 'isrc_status'=>'provided',
        'language'=>'en', 'explicit_content'=>'no', 'work_title'=>'Shared composition',
        'iswc'=>'T1234567890', 'iswc_status'=>'provided',
        'writers'=>[['party_id'=>'','name'=>'Original Composer','ipi'=>'00123456789','pro'=>'BMI','role'=>'Composer']],
        'publishers'=>[['party_id'=>'','name'=>'Original Publishing','ipi'=>'00123456780','pro'=>'ASCAP','role'=>'Publisher']],
        'performers'=>[['party_id'=>'','name'=>'Original Performer','ipi'=>'','pro'=>'','role'=>'Lead vocals']],
        'label'=>['party_id'=>'','name'=>'Fixture Label'],
        'copyright_notice'=>'Copyright 2026 Original Composer',
        'phonogram_notice'=>'Recording 2026 Original Performer',
        'rights_notes'=>'CATALOG-PRIVATE-AGREEMENT-KEEP', 'contact_email'=>'catalog-private@example.test',
    ]);
    $create = static function(string $key, string $title, array $metadata, array $extra = []) use ($pdo,$workspaceId,$user): int {
        return music_catalog_write($pdo,$workspaceId,$user,'track','save',array_replace([
            'title'=>$title,'description'=>'Keep catalog description','genre'=>'Ambient',
            'visibility'=>'members','is_published'=>0,'duration_seconds'=>180,'track_number'=>0,
            'album_id'=>0,'cover_photo_id'=>0,'request_key'=>'catalog-review-fixture-'.$workspaceId.'-'.$key,
            'metadata_revision'=>0,'music_metadata'=>$metadata,
        ],$extra));
    };
    $get = static fn(int $id): array => music_song_metadata_v1_get($pdo,$workspaceId,$id,$user);
    $input = static function(int $id,array $extra=[]) use ($pdo,$workspaceId,$get): array {
        $catalog=artist_music_v185_track($pdo,$workspaceId,$id);$recording=$get($id);
        return array_replace([
            'id'=>$id,'title'=>$catalog['title'],'description'=>$catalog['description'],'genre'=>$catalog['genre'],
            'album_id'=>$catalog['album_id']??0,'cover_photo_id'=>$catalog['cover_photo_id']??0,
            'duration_seconds'=>$catalog['duration_seconds'],'track_number'=>$catalog['track_number'],
            'visibility'=>$catalog['visibility'],'is_published'=>$catalog['is_published'],
            'revision'=>music_catalog_revision($catalog),'metadata_revision'=>$recording['revision'],
            'music_metadata'=>$recording['metadata'],
        ],$extra);
    };

    $first=$create('shared-studio','Shared composition - studio recording',$base);
    $firstRecording=$get($first);
    $sharedMetadata=$firstRecording['metadata'];
    $sharedMetadata['work_id']=$firstRecording['work_id'];
    $sharedMetadata['work_revision']=$firstRecording['work_revision'];
    $second=$create('shared-live','Shared composition - live recording',$sharedMetadata);
    $third=$create('shared-acoustic','Shared composition - acoustic recording',$sharedMetadata);

    $targetMetadata=array_replace($base,[
        'work_title'=>'Separate composition','isrc'=>'USABC2600102',
        'writers'=>[['party_id'=>'','name'=>'Corrected Composer','ipi'=>'00987654321','pro'=>'SESAC','role'=>'Composer']],
        'publishers'=>[['party_id'=>'','name'=>'Corrected Publishing','ipi'=>'00987654320','pro'=>'BMI','role'=>'Publisher']],
        'performers'=>[['party_id'=>'','name'=>'Corrected Performer','ipi'=>'00987654322','pro'=>'ASCAP','role'=>'Lead vocals']],
    ]);
    $targetId=$create('replacement-source','Separate recording with replacement credits',$targetMetadata);
    $target=$get($targetId);

    $empty=music_song_metadata_v1_defaults(['title'=>'Needs metadata review']);
    $empty['rights_notes']='CATALOG-INCOMPLETE-PRIVATE-KEEP';$empty['contact_email']='incomplete-private@example.test';
    $incomplete=$create('incomplete','Needs metadata review',$empty);
    $unassigned=$create('unassigned','Identifiers explicitly unassigned',array_replace($empty,[
        'work_title'=>'Unassigned identifiers composition','isrc_status'=>'unassigned','iswc_status'=>'unassigned',
    ]));

    $photo=$pdo->prepare('SELECT id FROM artist_catalog_photos_v181 WHERE workspace_id=? ORDER BY id LIMIT 1');
    $photo->execute([$workspaceId]);$photoId=(int)$photo->fetchColumn();
    $unreadable=$create('unreadable','Assigned files need repair',array_replace($base,['work_title'=>'Repair composition']),['cover_photo_id'=>$photoId]);
    $catalog=artist_music_v185_track($pdo,$workspaceId,$unreadable);
    // Deliberately simulate a disappeared existing upload. A normal subsequent
    // metadata-only canonical save records its actual unavailable asset state.
    $missingPath='/uploads/artist-music/'.$workspaceId.'/catalog-review-missing.wav';
    $pdo->prepare('UPDATE artist_catalog_tracks_v181 SET audio_path=? WHERE workspace_id=? AND id=?')->execute([$missingPath,$workspaceId,$unreadable]);
    $pdo->prepare('UPDATE tracks SET audio_path=? WHERE workspace_id=? AND id=?')->execute([$missingPath,$workspaceId,(int)$catalog['source_track_id']]);
    music_catalog_write($pdo,$workspaceId,$user,'track','save',$input($unreadable));

    $archived=$create('archived','Archived recording for review',array_replace($base,['work_title'=>'Archived composition']));
    music_catalog_write($pdo,$workspaceId,$user,'track','delete',$input($archived));

    $foreign=$pdo->prepare('SELECT id,source_track_id FROM artist_catalog_tracks_v181 WHERE workspace_id<>? ORDER BY id LIMIT 1');
    $foreign->execute([$workspaceId]);$foreignRow=$foreign->fetch(PDO::FETCH_ASSOC)?:null;
    $mapping=$create('mapping','Recording mapping needs review',array_replace($base,['work_title'=>'Mapping composition']));
    if($foreignRow)$pdo->prepare('UPDATE music_recordings_v1 SET source_track_id=? WHERE workspace_id=? AND catalog_track_id=?')
        ->execute([(int)$foreignRow['source_track_id'],$workspaceId,$mapping]);

    return [
        'user'=>$user,'workspace_id'=>$workspaceId,
        'shared_catalog_ids'=>[$first,$second,$third],
        'shared_recording_ids'=>array_map(static fn(int $id):string=>$get($id)['recording_id'],[$first,$second,$third]),
        'work_id'=>$firstRecording['work_id'],'source_credit'=>$firstRecording['metadata']['writers'][0],
        'publisher_source'=>$firstRecording['metadata']['publishers'][0],
        'target_party'=>$target['metadata']['writers'][0],'publisher_target'=>$target['metadata']['publishers'][0],
        'performer_source'=>$firstRecording['metadata']['performers'][0],'performer_target'=>$target['metadata']['performers'][0],
        'replacement_catalog_id'=>$targetId,'incomplete_catalog_id'=>$incomplete,'unassigned_catalog_id'=>$unassigned,
        'unreadable_catalog_id'=>$unreadable,'archived_catalog_id'=>$archived,'mapping_catalog_id'=>$mapping,
        'foreign_catalog_id'=>$foreignRow?(int)$foreignRow['id']:null,
        'private_sentinels'=>['CATALOG-PRIVATE-AGREEMENT-KEEP','catalog-private@example.test','CATALOG-INCOMPLETE-PRIVATE-KEEP','incomplete-private@example.test',$missingPath],
    ];
}
