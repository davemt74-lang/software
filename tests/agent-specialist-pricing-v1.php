<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/includes/agent-specialist-pricing-v1.php';

// A pricing calculation cannot silently fall back to settings, billing or accounting state.
function db(): never { throw new RuntimeException('The pure calculator attempted database access.'); }
function setting(mixed ...$args): never { throw new RuntimeException('The pure calculator attempted a settings read.'); }
function save_setting(mixed ...$args): never { throw new RuntimeException('The pure calculator attempted a settings write.'); }
function billing_currency(): never { throw new RuntimeException('The pure calculator attempted a live billing lookup.'); }

$checks = 0;
function pricing_check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException('FAIL '.$message);
    $GLOBALS['checks']++;
}
function pricing_reject(callable $call, string $message): void
{
    try { $call(); }
    catch (InvalidArgumentException $error) { pricing_check(true, $message); return; }
    throw new RuntimeException('FAIL '.$message.' was accepted.');
}
function pricing_raw(array $changes = []): array
{
    return array_replace(['included_compute_monthly'=>'3', 'shared_overhead_monthly'=>'1',
        'extra_group_compute_monthly'=>['gmail'=>'2','coding'=>'8','image-generator'=>'5'],
        'commercial_mode'=>'markup', 'commercial_rate_percent'=>'25', 'fixed_fee_monthly'=>null], $changes);
}
function pricing_context(array $changes = []): array
{
    return array_replace(['currency'=>'USD', 'slots_configured'=>true, 'extra_slot_limit'=>2,
        'eligible_groups'=>['gmail','coding','image-generator'], 'monthly_price_cents'=>1500,
        'annual_price_cents'=>15000, 'is_trial'=>false], $changes);
}
function pricing_run(array $raw = [], array $context = []): array
{
    return vp3_specialist_pricing_calculate_v1(vp3_specialist_pricing_normalize_assumptions_v1(pricing_raw($raw)), pricing_context($context));
}

$normalized = vp3_specialist_pricing_normalize_assumptions_v1(pricing_raw());
pricing_check($normalized['included_compute_monthly_micros'] === 3000000 && $normalized['commercial_rate_bps'] === 2500, 'dollars and percentages have distinct exact fixed-point units');
$result = vp3_specialist_pricing_calculate_v1($normalized, pricing_context());
pricing_check($result['status'] === 'ready' && $result['currency'] === 'USD' && $result['period'] === 'month', 'a complete supported monthly model is available');
pricing_check($result['scope']['configured_slots'] === 2 && $result['scope']['modeled_slots'] === 2 && $result['scope']['selection_basis'] === 'full_capacity', 'the model states its full-capacity selection assumption');
pricing_check($result['cost']['low_groups'] === ['gmail','image-generator'] && $result['cost']['high_groups'] === ['coding','image-generator'], 'the scenario uses two cheapest and two dearest eligible groups');
pricing_check($result['cost']['extra_low_micros'] === 7000000 && $result['cost']['extra_high_micros'] === 13000000, 'group costs are added once per selected slot');
pricing_check($result['cost']['total_low_micros'] === 11000000 && $result['cost']['total_high_micros'] === 17000000, 'included compute and shared overhead are each added once');
pricing_check($result['price']['low_cents'] === 1375 && $result['price']['high_cents'] === 2125, '25 percent markup on costs 11 and 17 produces prices 13.75 and 21.25');
pricing_check($result['price']['contribution_low_micros'] === 2750000 && $result['price']['contribution_high_micros'] === 4250000, 'preview contribution uses the matching scenario price and cost');
pricing_check($result['comparison']['delta_to_low_cents'] === -125 && $result['comparison']['delta_to_high_cents'] === 625, 'comparison preserves both directions relative to the current monthly catalog price');
pricing_check($result['comparison']['current_contribution_low_micros'] === -2000000 && $result['comparison']['current_contribution_high_micros'] === 4000000, 'the same current price can yield a modeled loss or contribution without clamping losses');
pricing_check($result['comparison']['annual_price_cents'] === 15000 && $result['comparison']['annual_available'] === true, 'the saved annual price remains informational');

$margin = pricing_run(['commercial_mode'=>'margin']);
pricing_check($margin['price']['low_cents'] === 1467 && $margin['price']['high_cents'] === 2267, '25 percent target margin divides by 0.75 and rounds final prices upward');
pricing_check($margin['price']['contribution_low_micros'] === 3670000 && $margin['price']['contribution_high_micros'] === 5670000, 'target margin contribution includes final cent rounding');
$fee = pricing_run(['commercial_mode'=>'fixed_fee','fixed_fee_monthly'=>'2.50','commercial_rate_percent'=>'999']);
pricing_check($fee['price']['low_cents'] === 1350 && $fee['price']['high_cents'] === 1950, 'fixed fee ignores a retained inactive percentage assumption');
pricing_check($fee['price']['contribution_low_micros'] === 2500000 && $fee['price']['contribution_high_micros'] === 2500000, 'fixed fee adds the same monthly contribution to both scenarios');
$inactiveFee = pricing_run(['fixed_fee_monthly'=>'999']);
pricing_check($inactiveFee['price']['low_cents'] === $result['price']['low_cents'] && $inactiveFee['price']['high_cents'] === $result['price']['high_cents'] && $inactiveFee['price']['contribution_high_micros'] === $result['price']['contribution_high_micros'], 'inactive fixed-fee input does not affect markup calculation');

$blank = vp3_specialist_pricing_calculate_v1(vp3_specialist_pricing_normalize_assumptions_v1([]), pricing_context());
pricing_check($blank['status'] === 'incomplete' && $blank['price']['low_cents'] === null && $blank['cost']['total_low_micros'] === null, 'an empty draft does not invent a free package');
pricing_check($blank['missing_fields'] === ['included_compute_monthly','shared_overhead_monthly','commercial_mode','extra_group_compute_monthly.coding','extra_group_compute_monthly.gmail','extra_group_compute_monthly.image-generator'], 'missing assumptions identify all eligible groups when capacity is positive');
$unknownExpensive = pricing_run(['extra_group_compute_monthly'=>['gmail'=>'2','coding'=>null,'image-generator'=>'5']], ['extra_slot_limit'=>1]);
pricing_check($unknownExpensive['status'] === 'incomplete' && $unknownExpensive['missing_fields'] === ['extra_group_compute_monthly.coding'] && $unknownExpensive['price']['high_cents'] === null, 'a missing eligible estimate cannot be silently dropped from a one-slot selection range');
pricing_check(pricing_run(['included_compute_monthly'=>' '])['status'] === 'incomplete', 'blank aggregate compute remains unknown');
pricing_check(pricing_run(['shared_overhead_monthly'=>null])['status'] === 'incomplete', 'unknown shared overhead does not become zero');
pricing_check(pricing_run(['commercial_rate_percent'=>null])['missing_fields'] === ['commercial_rate_percent'], 'percentage modes require an explicit percentage');
pricing_check(pricing_run(['commercial_mode'=>'fixed_fee','fixed_fee_monthly'=>null])['missing_fields'] === ['fixed_fee_monthly'], 'fixed-fee mode requires an explicit fee');

$zeroRaw = ['included_compute_monthly'=>'0','shared_overhead_monthly'=>'0','extra_group_compute_monthly'=>['gmail'=>'0','coding'=>'0','image-generator'=>'0'],'commercial_rate_percent'=>'0'];
$zero = pricing_run($zeroRaw);
pricing_check($zero['status'] === 'ready' && $zero['cost']['total_high_micros'] === 0 && $zero['price']['high_cents'] === 0 && $zero['missing_fields'] === [], 'explicit zero values are complete and remain zero');
pricing_check($zero['cost']['low_groups'] === ['coding','gmail'] && $zero['cost']['high_groups'] === ['coding','gmail'], 'equal-cost selections have a deterministic canonical tie break');
$noExtra = pricing_run(['extra_group_compute_monthly'=>[]], ['extra_slot_limit'=>0]);
pricing_check($noExtra['status'] === 'ready' && $noExtra['scope']['modeled_slots'] === 0 && $noExtra['price']['low_cents'] === 500, 'zero extra capacity needs no group estimates but still includes operating cost and overhead');
pricing_check($noExtra['cost']['low_groups'] === [] && $noExtra['cost']['extra_low_micros'] === 0 && $noExtra['cost']['extra_high_micros'] === 0, 'zero capacity has explicit zero selected extra compute');
$noEligible = pricing_run(['extra_group_compute_monthly'=>[]], ['eligible_groups'=>[]]);
pricing_check($noEligible['status'] === 'ready' && $noEligible['scope']['configured_slots'] === 2 && $noEligible['scope']['modeled_slots'] === 0, 'capacity cannot invent eligible groups');
$all = pricing_run([], ['extra_slot_limit'=>9999]);
pricing_check($all['scope']['modeled_slots'] === 3 && $all['cost']['total_low_micros'] === 19000000 && $all['cost']['total_high_micros'] === 19000000, 'modeled slots are capped by eligible distinct groups');
$shared = pricing_run(['extra_group_compute_monthly'=>['coding'=>'8']], ['eligible_groups'=>['coding','coding'],'extra_slot_limit'=>2]);
pricing_check($shared['scope']['modeled_slots'] === 1 && $shared['cost']['total_high_micros'] === 12000000, 'a shared Coding group is charged only once even if the server supplies a duplicate group');
$development = pricing_run(['extra_group_compute_monthly'=>[]], ['eligible_groups'=>['development']]);
pricing_check($development['status'] === 'ready' && $development['scope']['excluded_groups'] === ['development'] && $development['scope']['eligible_groups'] === [] && $development['scope']['modeled_slots'] === 0, 'administrator-only Development is explicitly excluded from regular package scenarios');
$ineligible = pricing_run(['extra_group_compute_monthly'=>['gmail'=>'2','coding'=>'8','image-generator'=>'5','operator'=>'42949672.95']]);
pricing_check($ineligible === $result, 'an estimate for an ineligible group neither raises the model nor fills missing eligible estimates');

foreach ([['slots_configured'=>false,'extra_slot_limit'=>null],['slots_configured'=>true,'extra_slot_limit'=>null],['slots_configured'=>false,'extra_slot_limit'=>0]] as $context) {
    $legacy = pricing_run([], $context);
    pricing_check($legacy['status'] === 'unconfigured_package' && $legacy['scope']['configured_slots'] === null && $legacy['price']['low_cents'] === null, 'missing finite policy is unavailable rather than zero capacity');
}
$unsupported = pricing_run([], ['currency'=>'EUR']);
pricing_check($unsupported['status'] === 'unsupported_currency' && $unsupported['currency'] === 'USD' && $unsupported['price']['low_cents'] === null, 'unsupported configured currency never relabels USD assumptions or produces a price');
pricing_check($unsupported['comparison']['monthly_price_cents'] === null && $unsupported['comparison']['annual_price_cents'] === null && $unsupported['comparison']['annual_available'] === null, 'non-USD package prices cannot appear in the USD comparison');
pricing_check(pricing_run([], ['currency'=>' usd '])['status'] === 'ready', 'the server currency is compared case-insensitively');
pricing_check(pricing_run([], ['is_trial'=>true])['status'] === 'unsupported_trial', 'trial packages do not gain invented recurring pricing');
pricing_check(pricing_run([], ['annual_price_cents'=>0])['comparison']['annual_available'] === false, 'zero annual price on a paid monthly plan means unavailable annual billing');
$free = pricing_run([], ['monthly_price_cents'=>0,'annual_price_cents'=>0]);
pricing_check($free['comparison']['annual_available'] === true && $free['comparison']['current_contribution_low_micros'] === -17000000, 'a free plan preserves native availability and its full modeled cost');
pricing_check(pricing_run([], ['annual_price_cents'=>1])['price'] === $result['price'], 'annual price changes do not alter monthly modeled prices');

$tiny = pricing_run(['included_compute_monthly'=>'0.000001','shared_overhead_monthly'=>'0.000001','extra_group_compute_monthly'=>['gmail'=>'0.000001'],'commercial_rate_percent'=>'0'], ['eligible_groups'=>['gmail'],'extra_slot_limit'=>1]);
pricing_check($tiny['cost']['total_low_micros'] === 3 && $tiny['price']['low_cents'] === 1, 'three micro-dollar components are summed before one final cent rounding');
pricing_check($tiny['price']['contribution_low_micros'] === 9997, 'rounding contribution is visible rather than hidden in the cost estimate');
$feeTiny = pricing_run(['included_compute_monthly'=>'0.004','shared_overhead_monthly'=>'0.004','commercial_mode'=>'fixed_fee','fixed_fee_monthly'=>'0.001'], ['extra_slot_limit'=>0]);
pricing_check($feeTiny['price']['low_cents'] === 1, 'fixed fee and compute are also combined before rounding');
$roundingScenarios = pricing_run(['included_compute_monthly'=>'0','shared_overhead_monthly'=>'0','extra_group_compute_monthly'=>['gmail'=>'0.004','coding'=>'0.009'],'commercial_mode'=>'fixed_fee','fixed_fee_monthly'=>'0'], ['extra_slot_limit'=>1,'eligible_groups'=>['gmail','coding']]);
pricing_check($roundingScenarios['price']['low_cents'] === 1 && $roundingScenarios['price']['high_cents'] === 1, 'different fractional-cent costs can share one rounded scenario price');
pricing_check($roundingScenarios['price']['contribution_low_micros'] === 6000 && $roundingScenarios['price']['contribution_high_micros'] === 1000, 'contribution stays attached to its cost scenario even when cent rounding reverses contribution order');
$nearMargin = pricing_run(['included_compute_monthly'=>'0.000001','shared_overhead_monthly'=>'0','commercial_mode'=>'margin','commercial_rate_percent'=>'99.99'], ['extra_slot_limit'=>0]);
pricing_check($nearMargin['price']['low_cents'] === 1, 'the highest supported margin retains exact micro-dollar precision');

$precise = vp3_specialist_pricing_normalize_assumptions_v1(pricing_raw(['included_compute_monthly'=>'00012.123456','shared_overhead_monthly'=>'0.000001','commercial_rate_percent'=>'012.34','fixed_fee_monthly'=>'0.010000']));
$exported = vp3_specialist_pricing_export_assumptions_v1($precise);
pricing_check($precise['included_compute_monthly_micros'] === 12123456 && $precise['commercial_rate_bps'] === 1234, 'decimal text preserves every accepted money and rate digit');
pricing_check($exported['included_compute_monthly'] === '12.123456' && $exported['shared_overhead_monthly'] === '0.000001' && $exported['commercial_rate_percent'] === '12.34' && $exported['fixed_fee_monthly'] === '0.01', 'export supplies canonical editing values without scientific notation');
pricing_check(vp3_specialist_pricing_normalize_assumptions_v1($exported) === $precise, 'normalized storage values round-trip exactly');
$partial = vp3_specialist_pricing_normalize_assumptions_v1(['included_compute_monthly'=>'','extra_group_compute_monthly'=>['gmail'=>null,'coding'=>'0']]);
pricing_check(vp3_specialist_pricing_export_assumptions_v1($partial)['extra_group_compute_monthly'] === ['coding'=>'0','gmail'=>null] && $partial['included_compute_monthly_micros'] === null, 'partial saved drafts preserve explicit zeros, blanks and omitted groups');

foreach (['-1','1e3','1E-2','+1','1,000','NaN','Infinity','0.0000001','1.','0x10','1 2','42949672.950001',str_repeat('9',100),0,1.25,true,[],new stdClass()] as $bad) {
    pricing_reject(fn()=>vp3_specialist_pricing_normalize_assumptions_v1(pricing_raw(['included_compute_monthly'=>$bad])), 'invalid money form is rejected without float coercion');
}
foreach (['-1','0.001','1000.01','1e2',25,25.0,true] as $bad) {
    pricing_reject(fn()=>vp3_specialist_pricing_normalize_assumptions_v1(pricing_raw(['commercial_rate_percent'=>$bad])), 'invalid percentage form is rejected');
}
foreach (['100','100.00','1000'] as $bad) {
    pricing_reject(fn()=>vp3_specialist_pricing_normalize_assumptions_v1(pricing_raw(['commercial_mode'=>'margin','commercial_rate_percent'=>$bad])), 'a target margin at or above 100 percent is impossible');
}
pricing_reject(fn()=>vp3_specialist_pricing_normalize_assumptions_v1(pricing_raw(['commercial_mode'=>'commission'])), 'ambiguous commission does not silently become markup or margin');
pricing_reject(fn()=>vp3_specialist_pricing_normalize_assumptions_v1(pricing_raw(['monthly_price_cents'=>'1000'])), 'live package price is not an assumption field');
pricing_reject(fn()=>vp3_specialist_pricing_normalize_assumptions_v1(pricing_raw(['currency'=>'EUR'])), 'client input cannot select a different currency');
pricing_reject(fn()=>vp3_specialist_pricing_normalize_assumptions_v1(pricing_raw(['extra_group_compute_monthly'=>['app-suggestions'=>'1']])), 'App Suggestions cannot acquire a second billable group');
pricing_reject(fn()=>vp3_specialist_pricing_normalize_assumptions_v1(pricing_raw(['extra_group_compute_monthly'=>['tasks'=>'1']])), 'included specialists cannot become extra slot costs');
pricing_reject(fn()=>vp3_specialist_pricing_normalize_assumptions_v1(pricing_raw(['extra_group_compute_monthly'=>null])), 'a malformed group map is not silently treated as an empty object');
pricing_reject(fn()=>vp3_specialist_pricing_calculate_v1(array_replace($normalized,['version'=>2]),pricing_context()), 'unsupported saved assumption versions fail explicitly');
pricing_reject(fn()=>vp3_specialist_pricing_calculate_v1(array_replace($normalized,['commercial_rate_bps'=>2500.0]),pricing_context()), 'direct normalized input cannot smuggle floating point arithmetic');
foreach ([['extra_slot_limit'=>-1],['extra_slot_limit'=>10000],['extra_slot_limit'=>'2'],['eligible_groups'=>['app-suggestions']],['eligible_groups'=>['coding'=>'coding']],['monthly_price_cents'=>-1],['monthly_price_cents'=>4294967296],['is_trial'=>0]] as $bad) {
    pricing_reject(fn()=>vp3_specialist_pricing_calculate_v1($normalized, pricing_context($bad)), 'malformed server context is rejected');
}

$max = pricing_run(['included_compute_monthly'=>'42949672.95','shared_overhead_monthly'=>'0','commercial_rate_percent'=>'0'], ['extra_slot_limit'=>0]);
pricing_check($max['status'] === 'ready' && $max['cost']['total_high_micros'] === 42949672950000 && $max['price']['high_cents'] === 4294967295, 'the native unsigned package cents ceiling remains exact and JSON-safe');
$costOverflow = pricing_run(['included_compute_monthly'=>'42949672.95','shared_overhead_monthly'=>'0.000001','commercial_rate_percent'=>'0'], ['extra_slot_limit'=>0]);
pricing_check($costOverflow['status'] === 'out_of_range' && $costOverflow['cost']['total_low_micros'] === null && $costOverflow['price']['low_cents'] === null, 'aggregate cost overflow does not wrap or publish partial prices');
$priceOverflow = pricing_run(['included_compute_monthly'=>'42949672.95','shared_overhead_monthly'=>'0','commercial_rate_percent'=>'0.01'], ['extra_slot_limit'=>0]);
pricing_check($priceOverflow['status'] === 'out_of_range' && $priceOverflow['price']['high_cents'] === null, 'a valid cost with an unrepresentable markup price is explicitly unavailable');
$markupOverflow = pricing_run(['included_compute_monthly'=>'42949672.95','shared_overhead_monthly'=>'0','commercial_rate_percent'=>'1000'], ['extra_slot_limit'=>0]);
pricing_check($markupOverflow['status'] === 'out_of_range', 'maximum cost and maximum markup use exact bounded integer intermediates');
$fixedOverflow = pricing_run(['included_compute_monthly'=>'42949672.95','shared_overhead_monthly'=>'0','commercial_mode'=>'fixed_fee','fixed_fee_monthly'=>'0.000001'], ['extra_slot_limit'=>0]);
pricing_check($fixedOverflow['status'] === 'out_of_range' && $fixedOverflow['price']['contribution_high_micros'] === null, 'final upward rounding cannot overflow the supported package price');
$marginOverflow = pricing_run(['included_compute_monthly'=>'42949672.95','shared_overhead_monthly'=>'0','commercial_mode'=>'margin','commercial_rate_percent'=>'99.99'], ['extra_slot_limit'=>0]);
pricing_check($marginOverflow['status'] === 'out_of_range', 'near-100 percent margin is checked against the output ceiling');

// Enumerate the independent selection possibilities instead of reproducing the calculator's sorting.
$selectionCosts = ['gmail'=>1000001,'coding'=>3000003,'image-generator'=>7000007,'operator'=>11000011];
$possibilities = [];
foreach ($selectionCosts as $left=>$leftCost) foreach ($selectionCosts as $right=>$rightCost) if (strcmp($left,$right) < 0) $possibilities[] = $leftCost + $rightCost;
$selectionRaw = [];
foreach ($selectionCosts as $key=>$cost) $selectionRaw[$key] = vp3_specialist_pricing_decimal_text_v1($cost,6);
$selection = pricing_run(['included_compute_monthly'=>'0','shared_overhead_monthly'=>'0','extra_group_compute_monthly'=>$selectionRaw,'commercial_rate_percent'=>'0'], ['eligible_groups'=>array_keys($selectionCosts),'extra_slot_limit'=>2]);
pricing_check($selection['cost']['total_low_micros'] === min($possibilities) && $selection['cost']['total_high_micros'] === max($possibilities), 'reported extrema match every actual allowed two-group selection');
foreach (['markup','margin'] as $mode) {
    $rate = 1234;
    $algebra = pricing_run(['included_compute_monthly'=>'12.345678','shared_overhead_monthly'=>'0','commercial_mode'=>$mode,'commercial_rate_percent'=>'12.34'], ['extra_slot_limit'=>0]);
    $cents = $algebra['price']['low_cents'];
    $numerator = $mode === 'markup' ? 12345678 * (10000 + $rate) : 12345678;
    $denominator = $mode === 'markup' ? 100000000 : 10000 - $rate;
    pricing_check($cents * $denominator >= $numerator && ($cents - 1) * $denominator < $numerator, 'rounded '.$mode.' price is the smallest whole cent meeting the exact commercial formula');
}
$context = pricing_context();
$before = serialize([$normalized,$context]);
vp3_specialist_pricing_calculate_v1($normalized,$context);
pricing_check(serialize([$normalized,$context]) === $before, 'calculations leave caller assumptions and package context unchanged');
pricing_check(json_decode(json_encode($max,JSON_THROW_ON_ERROR),true,512,JSON_THROW_ON_ERROR) === $max, 'maximum supported values retain their exact JSON representation');
echo 'PASS specialist pricing calculator: '.$checks.' behavioral checks'.PHP_EOL;
