<?php
declare(strict_types=1);

// R5 Phase 7. Export only the actual DDD roster for offline parity testing.
// This script never consumes an owner record, prompt, grant or room payload.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/includes/ddd-productivity-v1.php';

$roles = vp3_prod_roles_v1();
if (count($roles) !== 29 || ($roles['ob1'] ?? '') !== 'OB1') {
    throw new RuntimeException('Unexpected DDD role set');
}
echo json_encode($roles, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), PHP_EOL;
