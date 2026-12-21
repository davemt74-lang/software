<?php
declare(strict_types=1);

$GLOBALS['initiativeScreenAccess']=true;
$pdo->exec("CREATE TABLE knowledge_items(id INTEGER PRIMARY KEY,created_by_user_id INT,knowledge_scope TEXT,
    visibility TEXT,is_published INT,file_type TEXT,file_name TEXT,folder_id INT,content_text TEXT);
    INSERT INTO knowledge_items VALUES(331,1,'personal','private',0,'personal_note','personal-exercise',NULL,'PRIVATE_LESSON_CONTENT')");
$activity=['kind'=>'story','title'=>'Compare evidence','topic'=>'Venue deadlines','why'=>'Practice checking dates.',
    'question'=>'How can we verify a due date?', 'choices'=>[
        ['label'=>'Check the agreement','result'=>'Compare the signed terms.'],
        ['label'=>'Ask the venue','result'=>'Confirm the current date.']]];
$pdo->prepare('INSERT INTO agent_education_lessons_v1(knowledge_id,owner_user_id,agent_id,conversation_id,revision,lesson_json,progress_json,updated_epoch)
    VALUES(331,1,17,170,1,?,?,?)')->execute([
    json_encode(['marker'=>'personal-exercise','activity'=>$activity,'from'=>['chat']]),
    json_encode(['attempts'=>[['choice'=>0]],'checks'=>1,'correct'=>1,'last_check'=>['correct'=>true]]),time()]);
