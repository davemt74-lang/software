<?php
declare(strict_types=1);

// Trusted operator with direct access to the private rehearsal register.
// Never expose this approval command through a store or an HTTP endpoint.
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require_once dirname(__DIR__).'/includes/vp3-dispatch.php';
umask(0077);
if ($argc!==4 || !in_array($argv[1],['--recipient-verified','--card-holder-verified'],true)) {
    fwrite(STDERR,"After independently verifying the original recipient, run\n".
        "php tools/vp3-recovery.php --recipient-verified UNIT ORDER\n".
        "For a returned damaged card, verify recipient consent and custody separately, then run\n".
        "php tools/vp3-recovery.php --card-holder-verified UNIT ORDER\n");
    exit(2);
}
try {
    $unit=vp3b_hex($argv[2]);
    $issuer=vp3d_open_unit($unit);
    $order=vp3b_hex($argv[3]);
    $approval=$argv[1]==='--card-holder-verified'
        ? Vp3Production::approveRepair($issuer,$unit,$order)
        : $issuer->approveAssistance($unit,$order);
    fwrite(STDERR,"Private test approval. Give only to the verified recipient. Valid once for 15 minutes.\n");
    echo $approval,PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR,"Check the private test configuration, original order and unit.\n");
    exit(1);
}
