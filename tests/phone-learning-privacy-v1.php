<?php
declare(strict_types=1);
require __DIR__.'/fixtures/phone-learning-privacy-v1.php';
$project='abcd19274728746324'.str_repeat('b',14);
$digest=$project.$project;
$phone=str_repeat('c',32);
$stored=['active'=>[$digest=>['nonce'=>$project,'proof'=>[$project=>$digest],
    'test'=>['runs'=>['routine'=>[[$project,'A']]]]]]];
$cases=[
    [true,$stored],[true,['groups'=>[['key'=>$digest,'observations'=>[['id'=>$project]]]],'token'=>$digest]],
    [true,[['method'=>$digest,'last'=>[$project]]]],
    [true,['groups'=>[['observations'=>[['finish'=>1797192730],['finish'=>1797463249],['finish'=>1797472878]]]]]],
    [false,['groups'=>[['observations'=>[['finish'=>1927]]]]]],
    [false,['groups'=>[['observations'=>[['finish'=>'1797192730']]]]]],
    [false,['answer'=>1797192730]],
    [false,$stored+['message'=>'1927 Private Way']],[false,['notes'=>$project]],
    [false,['summary'=>'Private response 47287']],[false,['nested'=>['before 1927 tomorrow']]],
    [false,['number'=>46324]],[false,['address'=>'1927']],[false,['Mike'=>1]],
    [false,['active'=>[$digest=>['nonce'=>$phone]]]],[false,['active'=>[$phone=>[]]]],
    [false,['active'=>[$digest=>['proof'=>[$project=>'bad-1927']]]]],
    [false,['summary'=>'Dara']],[false,['label'=>'Inspection']],[false,['title'=>'Private repair budget']],
];
foreach($cases as $i=>[$expected,$value]){
    if(learning_fixture_private_v1($value,[$phone])!==$expected)throw new RuntimeException("Privacy fixture case $i");
}
if(!learning_fixture_private_v1(['title'=>'Private repair budget'],[$phone],true)
    ||learning_fixture_private_v1(['title'=>'Private response 47287'],[$phone],true))throw new RuntimeException('History scope');
echo 'PASS privacy markers and opaque references · '.(count($cases)+2)." cases\n";
