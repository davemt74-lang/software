<?php
declare(strict_types=1);

use VP3\Ownership\Policy;

require_once __DIR__.'/vp3-ownership-policy.php';

/**
 * Legacy Commerce normalizes unknown product kinds to "other". Reserve the
 * edition type before normalization, including its snapshots on a retry.
 * A title, payer email, catalog ID or mention of VP3 in prose is never a type.
 */
function commerce_edition_fields_v1(array $line): bool
{
    if (Policy::protectedLine($line)) return true;
    foreach (['product_type_snapshot','fulfillment_type','fulfillment_ref_type','binding_type'] as $column) {
        if (isset($line[$column]) && Policy::protectedLine(['type'=>$line[$column]])) return true;
    }
    return false;
}

function commerce_edition_line_v1(array $line): bool
{
    if (commerce_edition_fields_v1($line)) return true;
    foreach (['metadata','metadata_json','terms_snapshot_json'] as $column) {
        $fields=$line[$column]??null;
        if (is_string($fields)) $fields=json_decode($fields,true);
        if (is_array($fields) && commerce_edition_fields_v1($fields)) return true;
    }
    return false;
}

/** Existing order-level delivery has no per-item recipient proof. */
function commerce_edition_requires_review_v1(array $record): bool
{
    if (commerce_edition_line_v1($record)) return true;
    foreach ((array)($record['items']??[]) as $line) {
        if (is_array($line) && commerce_edition_line_v1($line)) return true;
    }
    return false;
}

function commerce_require_legacy_v1(array ...$records): void
{
    foreach ($records as $record) {
        if (commerce_edition_requires_review_v1($record)) {
            throw new RuntimeException('Protected .vp3 editions cannot use this checkout.',409);
        }
    }
}
