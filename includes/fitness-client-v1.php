<?php
declare(strict_types=1);

/** Resolve the same optional private key as the Fitness installation. Never create one on Cloud. */
function vp3_fitness_client_secret_v1(): string
{
    $secret = trim((string)getenv('VP3_FITNESS_CLIENT_SECRET'));
    if ($secret !== '') return preg_match('/^[!-~]{32,160}$/D', $secret) ? $secret : '';

    $root = dirname(__DIR__);
    $public = '~^(.+?)/(public_html|www|htdocs|httpdocs|wwwroot)(?:/|$)~i';
    $path = rtrim(trim((string)getenv('FITNESS_DATA_DIR')), '/');
    if ($path === '') {
        $home = preg_match($public, $root, $match) ? $match[1] : rtrim(trim((string)getenv('HOME')), '/');
        if ($home === '' || $home === '/root') return '';
        $path = $home.'/.vp3-fitness';
    }
    if ($path[0] !== '/' || @is_link($path)) return '';
    $private = @realpath($path);
    if (!$private || !@is_dir($private) || dirname($private) === '/' ||
        str_starts_with($private.'/', $root.'/') ||
        preg_match('~/(public_html|www|htdocs|httpdocs|wwwroot)(?:/|$)~i', $private)) return '';
    $mode = @fileperms($private);
    if ($mode === false || ($mode & 0077) !== 0) return '';
    $key = $private.'/vp3-client-secret';
    if (@is_link($key) || !@is_file($key)) return '';
    $secret = trim((string)@file_get_contents($key, false, null, 0, 162));
    return preg_match('/^[!-~]{32,160}$/D', $secret) ? $secret : '';
}
