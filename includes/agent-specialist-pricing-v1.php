<?php
declare(strict_types=1);

require_once __DIR__.'/agent-specialist-catalog-v1.php';

/** Planning arithmetic only. No settings, subscriptions, ledgers or providers are read or written here. */
const VP3_SPECIALIST_PRICING_MAX_CENTS_V1 = 4294967295;
const VP3_SPECIALIST_PRICING_MAX_MICROS_V1 = 42949672950000;
const VP3_SPECIALIST_PRICING_MAX_MARKUP_BPS_V1 = 100000;

/** One cost estimate covers every specialist sharing a slot, including Coding and App Suggestions. */
function vp3_specialist_pricing_groups_v1(): array
{
    $groups = [];
    foreach (vp3_specialist_catalog_v1() as $row) {
        if ($row['kind'] !== 'extra') continue;
        $key = $row['slot_group'];
        if (!isset($groups[$key])) $groups[$key] = ['id'=>$key, 'admin_only'=>true];
        $groups[$key]['admin_only'] = $groups[$key]['admin_only'] && $row['admin_only'];
    }
    return $groups;
}

/** Parse decimal text without a binary floating-point conversion. Blank remains unknown. */
function vp3_specialist_pricing_decimal_v1(mixed $raw, int $scale, int $maximum, string $label): ?int
{
    if ($raw === null) return null;
    if (!is_string($raw)) throw new InvalidArgumentException('Enter '.$label.' as decimal text or leave it blank.');
    $value = trim($raw);
    if ($value === '') return null;
    if (strlen($value) > 32 || !preg_match('/\A[0-9]+(?:\.[0-9]{1,'.$scale.'})?\z/D', $value)) {
        throw new InvalidArgumentException('Enter a non-negative decimal for '.$label.' with at most '.$scale.' decimal places.');
    }
    $factor = match ($scale) { 6=>1000000, 2=>100, default=>throw new LogicException('Unsupported planning precision.') };
    $parts = explode('.', $value, 2);
    $whole = ltrim($parts[0], '0');
    if ($whole === '') $whole = '0';
    $maximumWhole = (string)intdiv($maximum, $factor);
    if (strlen($whole) > strlen($maximumWhole)
        || (strlen($whole) === strlen($maximumWhole) && strcmp($whole, $maximumWhole) > 0)) {
        throw new InvalidArgumentException('The '.$label.' exceeds the supported planning range.');
    }
    $parsed = (int)$whole * $factor + (int)str_pad($parts[1] ?? '', $scale, '0');
    if ($parsed > $maximum) throw new InvalidArgumentException('The '.$label.' exceeds the supported planning range.');
    return $parsed;
}

/** Validate an internal normalized document as well as documents returned by the public normalizer. */
function vp3_specialist_pricing_validated_v1(array $value): array
{
    $keys = ['version','currency','included_compute_monthly_micros','shared_overhead_monthly_micros',
        'extra_group_compute_monthly_micros','commercial_mode','commercial_rate_bps','fixed_fee_monthly_micros'];
    if (count($value) !== count($keys) || array_diff($keys, array_keys($value)) || array_diff(array_keys($value), $keys)
        || $value['version'] !== 1 || $value['currency'] !== 'USD') {
        throw new InvalidArgumentException('Use a supported USD planning assumptions document.');
    }
    foreach (['included_compute_monthly_micros','shared_overhead_monthly_micros','fixed_fee_monthly_micros'] as $key) {
        $amount = $value[$key];
        if ($amount !== null && (!is_int($amount) || $amount < 0 || $amount > VP3_SPECIALIST_PRICING_MAX_MICROS_V1)) {
            throw new InvalidArgumentException('Use a supported planning amount.');
        }
    }
    $groups = $value['extra_group_compute_monthly_micros'];
    if (!is_array($groups) || array_diff(array_keys($groups), array_keys(vp3_specialist_pricing_groups_v1()))) {
        throw new InvalidArgumentException('Use canonical extra specialist slot groups.');
    }
    foreach ($groups as $amount) {
        if ($amount !== null && (!is_int($amount) || $amount < 0 || $amount > VP3_SPECIALIST_PRICING_MAX_MICROS_V1)) {
            throw new InvalidArgumentException('Use a supported extra specialist compute estimate.');
        }
    }
    if (!in_array($value['commercial_mode'], [null,'fixed_fee','markup','margin'], true)) {
        throw new InvalidArgumentException('Choose fixed fee, markup or target margin.');
    }
    $rate = $value['commercial_rate_bps'];
    if ($rate !== null && (!is_int($rate) || $rate < 0 || $rate > VP3_SPECIALIST_PRICING_MAX_MARKUP_BPS_V1)) {
        throw new InvalidArgumentException('Enter a percentage from 0 to 1000 with at most two decimal places.');
    }
    if ($value['commercial_mode'] === 'margin' && $rate !== null && $rate >= 10000) {
        throw new InvalidArgumentException('Target margin must be below 100 percent.');
    }
    ksort($groups, SORT_STRING);
    return ['version'=>1, 'currency'=>'USD',
        'included_compute_monthly_micros'=>$value['included_compute_monthly_micros'],
        'shared_overhead_monthly_micros'=>$value['shared_overhead_monthly_micros'],
        'extra_group_compute_monthly_micros'=>$groups, 'commercial_mode'=>$value['commercial_mode'],
        'commercial_rate_bps'=>$rate, 'fixed_fee_monthly_micros'=>$value['fixed_fee_monthly_micros']];
}

/** Public input is decimal text; missing values are saved as unknown, never silently filled with zero. */
function vp3_specialist_pricing_normalize_assumptions_v1(array $raw): array
{
    $keys = ['included_compute_monthly','shared_overhead_monthly','extra_group_compute_monthly',
        'commercial_mode','commercial_rate_percent','fixed_fee_monthly'];
    if (array_diff(array_keys($raw), $keys)) throw new InvalidArgumentException('Use the supported planning assumption fields.');
    $extra = array_key_exists('extra_group_compute_monthly', $raw) ? $raw['extra_group_compute_monthly'] : [];
    if (!is_array($extra) || array_diff(array_keys($extra), array_keys(vp3_specialist_pricing_groups_v1()))) {
        throw new InvalidArgumentException('Use canonical extra specialist slot groups.');
    }
    $mode = $raw['commercial_mode'] ?? null;
    if (is_string($mode)) { $mode = trim($mode); if ($mode === '') $mode = null; }
    $money = static fn(mixed $value, string $label): ?int=>vp3_specialist_pricing_decimal_v1($value, 6, VP3_SPECIALIST_PRICING_MAX_MICROS_V1, $label);
    $groups = [];
    foreach ($extra as $key=>$value) $groups[$key] = $money($value, $key.' monthly compute');
    return vp3_specialist_pricing_validated_v1(['version'=>1, 'currency'=>'USD',
        'included_compute_monthly_micros'=>$money($raw['included_compute_monthly'] ?? null, 'included monthly compute'),
        'shared_overhead_monthly_micros'=>$money($raw['shared_overhead_monthly'] ?? null, 'shared monthly overhead'),
        'extra_group_compute_monthly_micros'=>$groups, 'commercial_mode'=>$mode,
        'commercial_rate_bps'=>vp3_specialist_pricing_decimal_v1($raw['commercial_rate_percent'] ?? null, 2, VP3_SPECIALIST_PRICING_MAX_MARKUP_BPS_V1, 'commercial percentage'),
        'fixed_fee_monthly_micros'=>$money($raw['fixed_fee_monthly'] ?? null, 'fixed monthly fee')]);
}

/** Canonical decimal strings round-trip through forms and JSON without losing a micro-dollar. */
function vp3_specialist_pricing_decimal_text_v1(?int $value, int $scale): ?string
{
    if ($value === null) return null;
    $factor = match ($scale) { 6=>1000000, 2=>100, default=>throw new LogicException('Unsupported planning precision.') };
    $fraction = rtrim(str_pad((string)($value % $factor), $scale, '0', STR_PAD_LEFT), '0');
    return (string)intdiv($value, $factor).($fraction === '' ? '' : '.'.$fraction);
}

function vp3_specialist_pricing_export_assumptions_v1(array $normalized): array
{
    $value = vp3_specialist_pricing_validated_v1($normalized);
    $groups = [];
    foreach ($value['extra_group_compute_monthly_micros'] as $key=>$amount) $groups[$key] = vp3_specialist_pricing_decimal_text_v1($amount, 6);
    return ['included_compute_monthly'=>vp3_specialist_pricing_decimal_text_v1($value['included_compute_monthly_micros'], 6),
        'shared_overhead_monthly'=>vp3_specialist_pricing_decimal_text_v1($value['shared_overhead_monthly_micros'], 6),
        'extra_group_compute_monthly'=>$groups, 'commercial_mode'=>$value['commercial_mode'],
        'commercial_rate_percent'=>vp3_specialist_pricing_decimal_text_v1($value['commercial_rate_bps'], 2),
        'fixed_fee_monthly'=>vp3_specialist_pricing_decimal_text_v1($value['fixed_fee_monthly_micros'], 6)];
}

/** Context is supplied by the package service, not selected by the public assumptions payload. */
function vp3_specialist_pricing_context_v1(array $context): array
{
    $keys = ['currency','slots_configured','extra_slot_limit','eligible_groups','monthly_price_cents','annual_price_cents','is_trial'];
    if (count($context) !== count($keys) || array_diff($keys, array_keys($context)) || array_diff(array_keys($context), $keys)
        || !is_string($context['currency']) || !is_bool($context['slots_configured']) || !is_bool($context['is_trial'])
        || !is_array($context['eligible_groups']) || !array_is_list($context['eligible_groups'])) {
        throw new InvalidArgumentException('Use a complete server package context.');
    }
    $slots = $context['extra_slot_limit'];
    if ($slots !== null && (!is_int($slots) || $slots < 0 || $slots > 9999)) throw new InvalidArgumentException('Use a finite package slot allowance from 0 to 9999.');
    foreach (['monthly_price_cents','annual_price_cents'] as $key) {
        if (!is_int($context[$key]) || $context[$key] < 0 || $context[$key] > VP3_SPECIALIST_PRICING_MAX_CENTS_V1) {
            throw new InvalidArgumentException('Use a supported package price in cents.');
        }
    }
    $catalog = vp3_specialist_pricing_groups_v1();
    $groups = [];
    foreach ($context['eligible_groups'] as $key) {
        if (!is_string($key) || !isset($catalog[$key])) throw new InvalidArgumentException('Use canonical eligible slot groups.');
        $groups[$key] = $key;
    }
    ksort($groups, SORT_STRING);
    $context['eligible_groups'] = array_values($groups);
    $context['currency'] = strtoupper(trim($context['currency']));
    return $context;
}

function vp3_specialist_pricing_ceil_div_v1(int $numerator, int $denominator): int
{
    return intdiv($numerator, $denominator) + ($numerator % $denominator === 0 ? 0 : 1);
}

/** Cost is bounded before multiplication, so all intermediates remain exact 64-bit integers. */
function vp3_specialist_pricing_price_cents_v1(int $cost, array $assumptions): ?int
{
    $price = match ($assumptions['commercial_mode']) {
        'fixed_fee'=>vp3_specialist_pricing_ceil_div_v1($cost + $assumptions['fixed_fee_monthly_micros'], 10000),
        'markup'=>vp3_specialist_pricing_ceil_div_v1($cost * (10000 + $assumptions['commercial_rate_bps']), 100000000),
        // (micro-dollars / (1 - bps/10000)) / 10000 micro-dollars per cent.
        'margin'=>vp3_specialist_pricing_ceil_div_v1($cost, 10000 - $assumptions['commercial_rate_bps']),
        default=>throw new LogicException('Choose a complete commercial method before calculating.')
    };
    return $price <= VP3_SPECIALIST_PRICING_MAX_CENTS_V1 ? $price : null;
}

/**
 * Low/high are alternative group selections at full modeled capacity, using explicit assumptions.
 * They are not guaranteed provider-spend bounds or a forecast of customer usage or invoices.
 */
function vp3_specialist_pricing_calculate_v1(array $normalized, array $context): array
{
    $value = vp3_specialist_pricing_validated_v1($normalized);
    $context = vp3_specialist_pricing_context_v1($context);
    $catalog = vp3_specialist_pricing_groups_v1();
    $eligible = $excluded = [];
    foreach ($context['eligible_groups'] as $key) {
        if ($catalog[$key]['admin_only']) $excluded[] = $key; else $eligible[] = $key;
    }
    $configured = $context['slots_configured'] && $context['extra_slot_limit'] !== null;
    $slots = $configured ? $context['extra_slot_limit'] : null;
    $modeled = $configured ? min($slots, count($eligible)) : null;
    $sameCurrency = $context['currency'] === 'USD';
    $out = ['status'=>'incomplete', 'currency'=>'USD', 'period'=>'month', 'missing_fields'=>[],
        'scope'=>['configured_slots'=>$slots, 'modeled_slots'=>$modeled, 'eligible_groups'=>$eligible,
            'excluded_groups'=>$excluded, 'selection_basis'=>'full_capacity'],
        'cost'=>['included_compute_micros'=>$value['included_compute_monthly_micros'],
            'shared_overhead_micros'=>$value['shared_overhead_monthly_micros'], 'extra_low_micros'=>null,
            'extra_high_micros'=>null, 'total_low_micros'=>null, 'total_high_micros'=>null, 'low_groups'=>[], 'high_groups'=>[]],
        'price'=>['low_cents'=>null, 'high_cents'=>null, 'commercial_mode'=>$value['commercial_mode'],
            'rate_bps'=>$value['commercial_rate_bps'], 'fixed_fee_micros'=>$value['fixed_fee_monthly_micros'],
            'contribution_low_micros'=>null, 'contribution_high_micros'=>null, 'rounding'=>'ceil_cent'],
        'comparison'=>['monthly_price_cents'=>$sameCurrency ? $context['monthly_price_cents'] : null,
            'annual_price_cents'=>$sameCurrency ? $context['annual_price_cents'] : null,
            'annual_available'=>$sameCurrency ? ($context['annual_price_cents'] > 0 || $context['monthly_price_cents'] === 0) : null,
            'delta_to_low_cents'=>null, 'delta_to_high_cents'=>null,
            'current_contribution_low_micros'=>null, 'current_contribution_high_micros'=>null]];
    foreach (['included_compute_monthly','shared_overhead_monthly'] as $key) {
        if ($value[$key.'_micros'] === null) $out['missing_fields'][] = $key;
    }
    if ($value['commercial_mode'] === null) $out['missing_fields'][] = 'commercial_mode';
    elseif ($value['commercial_mode'] === 'fixed_fee') {
        if ($value['fixed_fee_monthly_micros'] === null) $out['missing_fields'][] = 'fixed_fee_monthly';
    } elseif ($value['commercial_rate_bps'] === null) $out['missing_fields'][] = 'commercial_rate_percent';
    if ($modeled !== null && $modeled > 0) {
        foreach ($eligible as $key) {
            if (($value['extra_group_compute_monthly_micros'][$key] ?? null) === null) $out['missing_fields'][] = 'extra_group_compute_monthly.'.$key;
        }
    }
    if (!$sameCurrency) { $out['status'] = 'unsupported_currency'; return $out; }
    if ($context['is_trial']) { $out['status'] = 'unsupported_trial'; return $out; }
    if (!$configured) { $out['status'] = 'unconfigured_package'; return $out; }
    if ($out['missing_fields']) return $out;

    $ranked = $modeled > 0 ? $eligible : [];
    $estimates = $value['extra_group_compute_monthly_micros'];
    usort($ranked, static fn(string $left, string $right): int=>($estimates[$left] <=> $estimates[$right]) ?: strcmp($left, $right));
    $lowGroups = array_slice($ranked, 0, $modeled);
    usort($ranked, static fn(string $left, string $right): int=>($estimates[$right] <=> $estimates[$left]) ?: strcmp($left, $right));
    $highGroups = array_slice($ranked, 0, $modeled);
    $lowExtra = $highExtra = 0;
    foreach ($lowGroups as $key) $lowExtra += $estimates[$key];
    foreach ($highGroups as $key) $highExtra += $estimates[$key];
    // At most thirteen canonical groups and two aggregate inputs: sums are also safely below 2^53.
    $base = $value['included_compute_monthly_micros'] + $value['shared_overhead_monthly_micros'];
    $low = $base + $lowExtra;
    $high = $base + $highExtra;
    if ($high > VP3_SPECIALIST_PRICING_MAX_MICROS_V1) { $out['status'] = 'out_of_range'; return $out; }
    $lowPrice = vp3_specialist_pricing_price_cents_v1($low, $value);
    $highPrice = vp3_specialist_pricing_price_cents_v1($high, $value);
    if ($lowPrice === null || $highPrice === null) { $out['status'] = 'out_of_range'; return $out; }
    $out['status'] = 'ready';
    $out['cost'] = array_replace($out['cost'], ['extra_low_micros'=>$lowExtra, 'extra_high_micros'=>$highExtra,
        'total_low_micros'=>$low, 'total_high_micros'=>$high, 'low_groups'=>$lowGroups, 'high_groups'=>$highGroups]);
    $out['price'] = array_replace($out['price'], ['low_cents'=>$lowPrice, 'high_cents'=>$highPrice,
        'contribution_low_micros'=>$lowPrice * 10000 - $low, 'contribution_high_micros'=>$highPrice * 10000 - $high]);
    $current = $context['monthly_price_cents'];
    $out['comparison'] = array_replace($out['comparison'], ['delta_to_low_cents'=>$lowPrice - $current,
        'delta_to_high_cents'=>$highPrice - $current, 'current_contribution_low_micros'=>$current * 10000 - $high,
        'current_contribution_high_micros'=>$current * 10000 - $low]);
    return $out;
}
