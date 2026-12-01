<?php
declare(strict_types=1);

/** This owner workspace is independent of the future executable device protocol. */
function vp3_hardware_builds_enabled_v1(): bool
{
    return !function_exists('setting') || (string)setting('vp3_hardware_builds_enabled_v1', '1') === '1';
}

function vp3_hardware_catalog_v1(): array
{
    static $catalog;
    if ($catalog === null) {
        $catalog = json_decode((string)file_get_contents(dirname(__DIR__).'/assets/hardware-builds/catalog-v1.json'), true, 24, JSON_THROW_ON_ERROR);
    }
    return $catalog;
}
