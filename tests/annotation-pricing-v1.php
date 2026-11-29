<?php
declare(strict_types=1);
require __DIR__.'/agent-specialist-pricing-v1.php';
$start=$checks;$groups=vp3_specialist_pricing_groups_v1();
pricing_check(isset($groups['annotation'])&&!$groups['annotation']['admin_only'],'Annotation is a canonical customer-eligible pricing group');
$context=pricing_context(['eligible_groups'=>['annotation'],'extra_slot_limit'=>1]);$before=$context;
$unknown=vp3_specialist_pricing_calculate_v1(vp3_specialist_pricing_normalize_assumptions_v1(pricing_raw(['extra_group_compute_monthly'=>[]])),$context);
pricing_check($unknown['status']==='incomplete'&&in_array('extra_group_compute_monthly.annotation',$unknown['missing_fields'],true)&&$unknown['price']['low_cents']===null,'An unestimated Annotation cost remains unknown rather than free');
$known=pricing_run(['extra_group_compute_monthly'=>['annotation'=>'4']],['eligible_groups'=>['annotation','annotation'],'extra_slot_limit'=>2]);
pricing_check($known['status']==='ready'&&$known['scope']['modeled_slots']===1&&$known['cost']['extra_high_micros']===4000000,'An explicit private estimate is charged once for one Annotation slot');
pricing_check($context===$before&&$unknown['comparison']['monthly_price_cents']===$context['monthly_price_cents'],'Calculating Annotation never changes the live package price or policy');
$none=pricing_run(['extra_group_compute_monthly'=>['annotation'=>'4']],['eligible_groups'=>['annotation'],'extra_slot_limit'=>0]);
pricing_check($none['scope']['modeled_slots']===0&&$none['cost']['extra_high_micros']===0,'No package slots cannot invent an Annotation selection');
echo 'ANNOTATION_PRICING=PASS ('.($checks-$start).' checks)'.PHP_EOL;
