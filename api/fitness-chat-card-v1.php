<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/fitness-chat-card-v1.php';

vp3_connected_card_request_v1('vp3_fitness_chat_card_sync_v1');
