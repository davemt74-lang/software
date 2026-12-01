<?php
declare(strict_types=1);

function vp3_dashboard_link_v1(array $options,string $kind,array $extra=[]):string
{
    return url('/admin/platform-records.php?'.http_build_query(array_replace([
        'kind'=>$kind,'period'=>$options['period'],'timezone'=>$options['timezone'],
        'as_of'=>str_replace(' ','T',$options['as_of']).'Z',
    ],$extra),'','&',PHP_QUERY_RFC3986));
}

function vp3_dashboard_money_v1(int $minor,string $currency):string
{return $currency.' '.($minor<0?'−':'').number_format(intdiv(abs($minor),100)).'.'.str_pad((string)(abs($minor)%100),2,'0',STR_PAD_LEFT);}

function vp3_dashboard_cost_v1(int $micros):string
{return $micros>0&&$micros<100?'< USD 0.0001':'USD '.number_format($micros/1000000,4);}

function vp3_dashboard_funding_label_v1(string $key):string
{return match($key){'user_provider'=>'User-supplied provider keys','homeserver_local'=>'User HomeServers',default=>vp3_specialist_usage_funding_v1()[$key]??'Unknown funding'};}

function vp3_dashboard_delta_v1(?int $current,?int $previous):string
{
    if($current===null||$previous===null)return 'No prior-period comparison';
    $difference=$current-$previous;if($difference===0)return 'No change from the comparable prior period';
    return ($difference>0?'+':'−').number_format(abs($difference))
        .($previous>0?' ('.number_format(abs($difference)*100/$previous,1).'%)':'; prior period was zero').' vs prior period';
}

function vp3_dashboard_card_v1(string $label,int|string|null $value,string $detail='',?string $href=null,?string $delta=null):void
{
    ?><article class="vd-kpi"><span><?= e($label) ?></span><strong><?= $value===null?'Unavailable':e(is_int($value)?number_format($value):$value) ?></strong><?php if($detail!==''): ?><small><?= e($detail) ?></small><?php endif; ?><?php if($delta!==null): ?><small class="vd-comparison"><?= e($delta) ?></small><?php endif; ?><?php if($href!==null): ?><a href="<?= e($href) ?>">View records <span aria-hidden="true">→</span></a><?php endif; ?></article><?php
}

function vp3_dashboard_unavailable_v1(array $section):bool
{
    if($section['state']==='ready')return false;
    ?><p class="vd-source-status" role="status"><?= e($section['message']) ?></p><?php return true;
}

function vp3_dashboard_group_head_v1(string $id,string $title,string $subtitle,?string $href=null,string $link='View records'):void
{
    ?><div class="vd-section-head"><div><h2 id="<?= e($id) ?>"><?= e($title) ?></h2><p><?= e($subtitle) ?></p></div><?php if($href!==null): ?><a class="btn button-small" href="<?= e($href) ?>"><?= e($link) ?></a><?php endif; ?></div><?php
}

function vp3_dashboard_coverage_v1(array $section):void
{
    if(empty($section['coverage']))return;
    ?><details class="vd-coverage"><summary>Source and measurement details</summary><p><?= e($section['coverage']) ?></p></details><?php
}
