<?php
declare(strict_types=1);

namespace VP3\Ownership;

// A paired integration test loads the two identical files in one process.
if (class_exists(Policy::class, false)) {
    return;
}

/**
 * The VP3 and Stoneward copies are identical. These inputs are server/reader
 * decisions, never HTTP payloads. A policy decision cannot sign or sell a file.
 */
final class Policy
{
    public const ITEM = 'vp3_edition';
    public const CONNECTED_LIMIT = 5;

    public static function availability(): array
    {
        return [
            'item_type' => self::ITEM, 'issuer' => 'vp3',
            'sales_enabled' => false, 'manufacturing_enabled' => false, 'issuance_enabled' => false,
            'requires' => ['verified_site', 'seller', 'edition', 'operation'],
        ];
    }

    /** Reserve the protected type before any fallback to download, print or physical goods. */
    public static function protectedLine(array $line): bool
    {
        foreach (['vp3_edition', 'vp3_unit', 'vp3_unit_id', 'vp3_edition_id'] as $key) {
            if (array_key_exists($key, $line)) {
                return true;
            }
        }
        foreach (['type','kind','sku','product_type','item_type','format','delivery',
                  'purchase_type','delivery_mode','product','asset_type'] as $key) {
            if (is_string($line[$key] ?? null)) {
                $tag = preg_replace('/[\s-]+/', '_', strtolower(trim($line[$key])));
                // A legacy shirt SKU or a VP3 streaming reference can also say "VP3".
                if (($key === 'sku' && $tag !== self::ITEM) || ($key === 'kind' && $tag === 'vp3')) {
                    continue;
                }
                if (in_array($tag, [self::ITEM,'vp3','.vp3','protected_vp3','vp3_album'], true)) {
                    return true;
                }
            }
        }
        return false;
    }

    /** Exact scope from persistent records. Grant expiry affects new business only. */
    public static function authorized(array $target, array $grant, string $operation, int $now): bool
    {
        if (!in_array($operation, ['publish','sell','manufacture'], true)
            || ($grant['issuer'] ?? null) !== 'vp3'
            || ($grant['active'] ?? null) !== true
            || ($grant['verified_site'] ?? null) !== true
            || ($grant['seller_approved'] ?? null) !== true
            || !is_int($grant['valid_from'] ?? null) || !is_int($grant['valid_until'] ?? null)
            || $now < $grant['valid_from'] || $now >= $grant['valid_until']
            || !in_array($target['store'] ?? null, ['vp3','stoneward'], true)
            || !in_array($target['environment'] ?? null, ['test','live'], true)
            || !is_array($grant['operations'] ?? null)
            || !in_array($operation, $grant['operations'], true)) {
            return false;
        }
        foreach (['environment','store','installation','merchant','seller','artist','publisher',
                  'site','origin','workspace','edition','offer_digest','grant_revision'] as $key) {
            $value = $target[$key] ?? null;
            if (!is_string($value) || $value === '' || strlen($value) > 255
                || preg_match('/[\x00-\x20\x7f]/', $value) || ($grant[$key] ?? null) !== $value) {
                return false;
            }
        }
        return preg_match('/\A[a-f0-9]{64}\z/', $target['offer_digest']) === 1
            && preg_match('/\Ahttps:\/\/[a-z0-9.-]+(?::[0-9]{1,5})?\z/', $target['origin']) === 1;
    }

    /** Per-take, per-use permission. The release, seller and performer are different authorities. */
    public static function permitted(array $take, array $consent, string $use): bool
    {
        if (($consent['actor_role'] ?? null) !== 'performer' || ($consent['confirmed'] ?? null) !== true
            || !in_array($use, ['role_credit','name_credit','external_listening','declaration'], true)
            || ($consent['uses'][$use] ?? null) !== true) {
            return false;
        }
        foreach (['performer','edition','take','revision','part','role'] as $key) {
            if (!is_string($take[$key] ?? null) || trim($take[$key]) === ''
                || ($consent[$key] ?? null) !== $take[$key]) {
                return false;
            }
        }
        return is_int($take['start'] ?? null) && is_int($take['end'] ?? null)
            && is_int($consent['start'] ?? null) && is_int($consent['end'] ?? null)
            && 0 <= $consent['start'] && $consent['start'] <= $take['start']
            && $take['start'] < $take['end'] && $take['end'] <= $consent['end'];
    }

    /** Local verdicts consume independently verified proof, not a token, order ID or caller-supplied flag. */
    public static function playback(array $copy, array $grant, array $profile): string
    {
        if (($copy['item_type'] ?? null) !== self::ITEM || ($copy['verified'] ?? null) !== true
            || ($grant['verified'] ?? null) !== true || ($grant['issuer'] ?? null) !== 'vp3'
            || ($grant['rights'] ?? null) !== 3
            || !is_int($profile['version'] ?? null) || $profile['version'] < 1
            || ($grant['version'] ?? null) !== $profile['version']) {
            return 'locked';
        }
        foreach (['unit','root','license','edition','credential','listener','player'] as $k) {
            $bound = in_array($k, ['listener','player','credential'], true) ? $profile : $copy;
            if (!self::id($bound[$k] ?? null) || ($grant[$k] ?? null) !== $bound[$k]) {
                return 'locked';
            }
        }
        // These identities refer to independently verified objects. Public preview,
        // history, account, pairing, catalog, device enrollment and time are irrelevant.
        return 'local_full';
    }

    /** No entitlement arithmetic here. Existing raw and manufacturing entitlements stay with their owners. */
    public static function access(array $documented, ?array $local = null): array
    {
        $playback = $local === null ? 'public' : self::playback(
            $local['copy'] ?? [], $local['grant'] ?? [], $local['profile'] ?? []
        );
        $owned = $playback === 'local_full';
        $active = static fn(string $k): bool => ($documented[$k] ?? null) === true;
        $source = match (true) {
            $owned => 'local_full',
            $playback === 'locked' => 'locked', // Never fetch public audio to cover a failed local unlock.
            $playback !== 'public' => 'none',
            $active('subscription') => 'subscription',
            $active('venue') => 'venue',
            $active('public_stream') => 'public_stream',
            $active('preview_clip') => 'preview_clip',
            default => 'none',
        };
        return [
            'source' => $source, 'backup' => $owned, 'renewal' => false,
            'raw_download' => $active('raw_download'), 'vinyl' => $active('vinyl'),
            'print_credits' => is_int($documented['print_credits'] ?? null) ? max(0, $documented['print_credits']) : 0,
            'source_master' => $active('source_master'),
        ];
    }

    /** Only a verified backup for this unit's recipient key can authorize a fresh local install.
     * The reader checks the actual envelope, secret and trust history (Format 1.0 §§11–14).
     * No online registration, invoice or server receipt substitutes for those checks.
     */
    public static function restorable(array $license, array $backup): bool
    {
        if (($license['verified'] ?? null) !== true || ($license['issuer'] ?? null) !== 'vp3'
            || ($license['rights'] ?? null) !== 3 || ($backup['unlocked'] ?? null) !== true
            || !self::id($backup['listener'] ?? null) || !self::id($license['unit'] ?? null)) {
            return false;
        }
        // A previously resolved local binding must agree. A portable license
        // contains no listener ID. A clean reader derives it from the backup.
        if (array_key_exists('listener', $license) && $license['listener'] !== $backup['listener']) {
            return false;
        }
        return self::id($backup['credential'] ?? null)
            && $backup['credential'] === ($license['credential'] ?? null)
            && is_int($backup['version'] ?? null) && $backup['version'] > 0
            && $backup['version'] === ($license['version'] ?? null);
    }

    public static function id(mixed $id): bool
    {
        return is_string($id) && preg_match('/\A[0-9a-f]{32}\z/', $id) === 1 && $id !== str_repeat('0',32);
    }
}
