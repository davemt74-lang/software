<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
require_once dirname(__DIR__).'/includes/music-connect-domain-v2.php';

// Every network operation in this suite has an explicit in-process adapter.
$checks = 0;
$check = static function (bool $ok, string $case) use (&$checks): void {
    if (!$ok) throw new RuntimeException('FAILED '.$case);
    ++$checks;
};
$never = static fn() => throw new LogicException('Unexpected network request');
$adapters = ['domain_https'=>$never, 'domain_txt'=>$never];
$config = [];
$site = ['origin'=>'https://artist.example.test', 'challenge'=>str_repeat('a', 64),
    'control_hash'=>hash('sha256', str_repeat('c', 64))];
$reject = static function (array $record, array $context = [], string $code = 'verification_failed')
    use ($check, $adapters, $site): MusicProviderV1Exception {
    try {
        music_connect_domain_v2_verify($record + $site, $context + $adapters);
    } catch (MusicProviderV1Exception $error) {
        $check($error->publicCode === $code, 'exception category '.$code);
        $text = $error->getMessage().json_encode($error->details);
        foreach (['DO_NOT_RETURN', $site['challenge'], $site['control_hash']] as $private) {
            if (str_contains($text, $private)) throw new RuntimeException('Leaked verification detail');
        }
        return $error;
    }
    throw new RuntimeException('Verification accepted an invalid record');
};
music_connect_domain_v2_verify(['security'=>'standard'] + $site, $adapters);
$check(true, 'Standard never reads from the domain');
foreach ([null, '', 'STANDARD', false, 'unknown'] as $mode) $reject(['security'=>$mode]);
foreach (['dns','https'] as $mode) {
    $reject(['security'=>$mode, 'origin'=>'http://artist.example.test'], [], 'invalid_origin');
    $reject(['security'=>$mode, 'origin'=>'https://Artist.example.test']);
    $reject(['security'=>$mode, 'challenge'=>null]);
}

$managed = ['security'=>'managed'] + $site;
$reject($managed, ['managed_domains'=>['artist.example.test'=>$site['control_hash']]]);
$config['music_connect']['managed_domains'] = ['artist.example.test'=>$site['control_hash']];
music_connect_domain_v2_verify($managed, $adapters);
$check(true, 'Provisioned host and installation');
$reject(['origin'=>'https://www.artist.example.test'] + $managed);
$reject(['control_hash'=>str_repeat('a', 64)] + $managed);
$reject(['control_hash'=>[]] + $managed);
unset($config['music_connect']['managed_domains']['artist.example.test']);
$reject($managed);

$dns = ['security'=>'dns'] + $site;
$name = '_vp3-connect.artist.example.test';
$value = 'vp3-connect='.$site['challenge'];
$row = ['type'=>'TXT', 'class'=>'IN', 'host'=>$name, 'txt'=>$value];
$lookup = static function (array $records) use ($name): Closure {
    return static function (string $query) use ($name, $records): array {
        if ($query !== $name.'.') throw new LogicException('Wrong DNS question');
        return $records;
    };
};
foreach ([
    [['type'=>'CNAME','host'=>$name], $row],
    [['type'=>'TXT', 'host'=>strtoupper($name).'.', 'entries'=>str_split($value, 38)]],
] as $records) {
    music_connect_domain_v2_verify($dns, ['domain_txt'=>$lookup($records)] + $adapters);
    $check(true, 'DNS exact TXT');
}
foreach ([[], [['host'=>'other.example.test'] + $row], [['type'=>'CNAME'] + $row], [['class'=>'CH'] + $row],
    [['txt'=>$value.' extra'] + $row], [['txt'=>'DO_NOT_RETURN'] + $row], [['txt'=>null, 'entries'=>[[], $value]] + $row],
    [['txt'=>substr($value, 0, 10)] + $row, ['txt'=>substr($value, 10)] + $row]] as $records) {
    $reject($dns, ['domain_txt'=>$lookup($records)]);
}
$reject($dns, ['domain_txt'=>static fn()=>throw new RuntimeException('DO_NOT_RETURN')], 'verification_unavailable');
$reject($dns, ['domain_txt'=>static fn()=>false], 'verification_unavailable');
$reject(['origin'=>'https://'.str_repeat(str_repeat('a', 60).'.', 4).'com'] + $dns);

$https = ['security'=>'https'] + $site;
$proof = ['ok'=>true, 'protocol'=>'vp3_domain_v2', 'origin'=>$site['origin'], 'challenges'=>[$site['challenge']]];
$fetch = static function (array $reply, int $status = 200, array $headers = []) use ($site): Closure {
    return static function (string $origin, callable $observe) use ($reply, $status, $headers, $site): array {
        if ($origin !== $site['origin']) throw new LogicException('Wrong HTTPS host');
        $observe($status, 'application/json', $headers, '203.0.113.1', 0);
        return $reply;
    };
};
$other = str_repeat('b', 64);
foreach ([[$site['challenge']], [$other, $site['challenge']]] as $challenges) {
    music_connect_domain_v2_verify($https, ['domain_https'=>$fetch(['challenges'=>$challenges] + $proof)] + $adapters);
    $check(true, 'HTTPS exact or overlapping replacement proof');
}
foreach ([
    ['ok'=>1], ['protocol'=>'vp3_music_pair_v1'], ['origin'=>'https://elsewhere.example.test'], ['extra'=>'DO_NOT_RETURN'],
    ['challenges'=>[]], ['challenges'=>[$other]], ['challenges'=>[$other, $site['challenge'], $other]],
    ['challenges'=>[$site['challenge'], $site['challenge']]], ['challenges'=>[$site['challenge'], []]],
    ['challenges'=>['fake'=>$site['challenge']]],
] as $change) $reject($https, ['domain_https'=>$fetch($change + $proof)]);
foreach ([200, 403] as $status) {
    $failure = $reject($https,
        ['domain_https'=>$fetch($proof, $status, ['cf-mitigated'=>'challenge', 'cf-ray'=>'0123456789abcdef-PHX'])],
        'verification_unavailable');
    $check($failure->details['proof_reason'] === 'challenge'
        && str_contains($failure->details['check'], '/api/vp3-connect-domain.php')
        && str_contains($failure->details['check'], '0123456789abcdef-PHX'), 'Challenge detection and safe reference');
}
$failure = $reject($https, ['domain_https'=>$fetch($proof, 302, ['cf-ray'=>'DO_NOT_RETURN'])], 'verification_unavailable');
$check($failure->details['proof_reason'] === 'redirect', 'Redirect declined');
$reject($https, ['domain_https'=>static fn()=>throw new RuntimeException('DO_NOT_RETURN')], 'verification_unavailable');
echo "MUSIC_CONNECT_DOMAIN_V2=PASS checks=$checks Standard, managed, DNS, HTTPS and redaction\n";
