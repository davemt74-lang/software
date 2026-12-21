<?php
declare(strict_types=1);

vp3_production_schema_v1($pdo,'');
$ids=static fn(int $n)=>str_pad((string)$n,32,'0',STR_PAD_LEFT);
$pid=$ids(1);$sid=$ids(2);
$pdo->prepare("INSERT INTO vp3_productions_v1 VALUES(?,1,'Session','DO NOT COPY',NULL,'active',1,1,1)")->execute([$pid]);
$pdo->prepare("INSERT INTO vp3_production_stories_v1 VALUES(?,1,?,'Performance','DO NOT COPY',NULL,1,1,1)")->execute([$sid,$pid]);
$pdo->prepare('INSERT INTO vp3_story_shot_lists_v1 VALUES(?,1)')->execute([$sid]);
$add=static function(int $index,string $label)use($pdo,$sid,$ids){
    $pdo->prepare("INSERT INTO vp3_story_shots_v1 VALUES(?,?,?,?,'DO NOT COPY','video',NULL)")
        ->execute([$ids($index+10),$sid,$index,$label]);
};
$add(1,'Opening wide shot');
