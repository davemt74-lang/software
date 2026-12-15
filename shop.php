<?php
declare(strict_types=1);

require __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/hardware-store-v1.php';
require_once __DIR__.'/includes/hardware-storefront-v6.php';
vp3_shop_page_v6(db(),current_user());
