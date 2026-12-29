<?php
declare(strict_types=1);

require_once __DIR__.'/music-site-connect-v1.php';

/** Verify the policy on the stored enrollment. The caller separately checks the installation and consent. */
function music_connect_domain_v2_verify(array $record, array $context = []): void
{
    global $config;
    $mode = $record['security'] ?? null;
    if ($mode === 'standard') return;
    if (!in_array($mode, ['https','dns','managed'], true)) {
        music_provider_v1_error('verification_failed', 422, 'Choose a supported domain verification method.');
    }
    $origin = music_provider_v1_management_origin($record['origin'] ?? null);
    if ($origin !== $record['origin']) {
        music_provider_v1_error('verification_failed', 422, 'Check the exact HTTPS origin in Stoneward.');
    }
    $host = substr($origin, 8);
    if ($mode === 'managed') {
        // Provisioned by the hosting operator. Never infer ownership from a hostname suffix or a client flag.
        $domains = $config['music_connect']['managed_domains'] ?? null;
        $expected = is_array($domains) ? ($domains[$host] ?? null) : null;
        $digest = $record['control_hash'] ?? null;
        if (!is_string($expected) || !preg_match('/^[a-f0-9]{64}$/D', $expected)
            || !is_string($digest) || !hash_equals($expected, $digest)) {
            music_provider_v1_error('verification_failed', 422,
                'Ask your VP3 hosting operator to confirm provisioning for this exact domain and installation.',
                ['proof_reason'=>'mismatch']);
        }
        return;
    }
    $challenge = $record['challenge'] ?? null;
    if (!is_string($challenge) || !preg_match('/^[a-f0-9]{64}$/D', $challenge)) {
        music_provider_v1_error('verification_failed', 422, 'Start a new domain verification in Stoneward.',
            ['proof_reason'=>'mismatch']);
    }
    if ($mode === 'dns') {
        music_connect_domain_v2_dns('_vp3-connect.'.$host, $challenge, $context);
        return;
    }
    music_connect_domain_v2_https($origin, $challenge, $context);
}

/** Use an absolute DNS name and match a single exact TXT record at that owner. */
function music_connect_domain_v2_dns(string $name, string $challenge, array $context): void
{
    if (strlen($name) > 253) {
        music_provider_v1_error('verification_failed', 422, 'This hostname is too long for a VP3 TXT record. Choose HTTPS verification.');
    }
    try {
        $rows = ($context['domain_txt'] ?? null) instanceof Closure
            ? $context['domain_txt']($name.'.') : @dns_get_record($name.'.', DNS_TXT);
    } catch (Throwable) {
        $rows = false;
    }
    if (!is_array($rows)) {
        music_provider_v1_error('verification_unavailable', 502, 'VP3 could not query the domain verification TXT record. Try again later.',
            ['proof_reason'=>'dns']);
    }
    $expected = 'vp3-connect='.$challenge;
    foreach ($rows as $row) {
        if (!is_array($row) || ($row['type'] ?? null) !== 'TXT' || ($row['class'] ?? 'IN') !== 'IN'
            || !is_string($row['host'] ?? null) || strtolower(rtrim($row['host'], '.')) !== $name) continue;
        $text = $row['txt'] ?? null;
        if (!is_string($text) && is_array($row['entries'] ?? null) && array_is_list($row['entries'])
            && count(array_filter($row['entries'], 'is_string')) === count($row['entries'])) {
            $text = implode('', $row['entries']);
        }
        if (is_string($text) && hash_equals($expected, $text)) return;
    }
    music_provider_v1_error('verification_failed', 422,
        'The TXT record at '.$name.' does not match yet. Check the value in Stoneward and allow time for DNS updates.',
        ['proof_reason'=>'mismatch']);
}

/** Read only the anonymous fixed proof, with the same DNS pinning and TLS checks as the original connector. */
function music_connect_domain_v2_https(string $origin, string $challenge, array $context): void
{
    $status = 0;
    $ray = '';
    $reason = 'dns';
    $observe = music_site_connect_v1_observer($status, $ray, $reason);
    try {
        if (($context['domain_https'] ?? null) instanceof Closure) {
            $proof = $context['domain_https']($origin, $observe);
        } else {
            $fetch = vp3_connected_site_transport_v1($origin, '/api/vp3-connect-domain.php', 'Stoneward',
                observeDiscovery:$observe, freshProof:true);
            $reason = 'transport';
            $proof = $fetch();
        }
    } catch (Throwable $error) {
        if ($reason === 'dns' && $error->getCode() === 503) $reason = 'transport';
        music_site_connect_v1_unavailable($origin, $reason, $status, $ray, true);
    }
    if ($reason === 'challenge' || ($status !== 0 && ($status < 200 || $status >= 300))) {
        music_site_connect_v1_unavailable($origin, $reason, $status, $ray, true);
    }
    // During reconnection the current and pending challenges may coexist.
    $values = is_array($proof) ? ($proof['challenges'] ?? null) : null;
    if (is_array($proof) && ($proof['ok'] ?? null) === true && ($proof['protocol'] ?? null) === 'vp3_domain_v2'
        && ($proof['origin'] ?? null) === $origin && !array_diff(array_keys($proof), ['ok','protocol','origin','challenges'])
        && is_array($values) && array_is_list($values) && count($values) >= 1 && count($values) <= 2
        && count(array_filter($values, static fn($s) => is_string($s) && preg_match('/^[a-f0-9]{64}$/D', $s))) === count($values)
        && count(array_unique($values)) === count($values) && in_array($challenge, $values, true)) return;
    music_provider_v1_error('verification_failed', 422,
        'The Stoneward HTTPS proof did not match the domain and installation. Check the site address and pending request.',
        ['proof_reason'=>'mismatch']);
}
