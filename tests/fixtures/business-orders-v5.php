<?php
declare(strict_types=1);

$pdo->exec("    CREATE TABLE agent_commerce_products_v800(id INTEGER PRIMARY KEY,owner_user_id INTEGER,workspace_owner_user_id INTEGER,is_active INTEGER,
        title TEXT,description TEXT,payment_mode TEXT,provider_mode TEXT,price_cents INTEGER,currency TEXT,fulfillment_type TEXT,metadata_json TEXT,updated_at TEXT);
    CREATE TABLE agent_commerce_product_bindings_v800(product_id INTEGER);
    CREATE TABLE agent_commerce_orders_v800(id INTEGER PRIMARY KEY,owner_user_id INTEGER DEFAULT 1,workspace_owner_user_id INTEGER,order_status TEXT DEFAULT 'processing',
        fulfillment_type TEXT DEFAULT 'digital',metadata_json TEXT,terms_snapshot_json TEXT,amount_paid_cents INTEGER DEFAULT 1000,
        amount_refunded_cents INTEGER DEFAULT 0,amount_due_cents INTEGER DEFAULT 0,total_cents INTEGER DEFAULT 1000,payment_status TEXT DEFAULT 'paid',
        currency TEXT DEFAULT 'usd',connection_id INTEGER DEFAULT 9,cancelled_at TEXT,refunded_at TEXT,created_at TEXT DEFAULT CURRENT_TIMESTAMP);
    CREATE TABLE agent_commerce_order_items_v800(id INTEGER PRIMARY KEY,order_id INTEGER,product_id INTEGER,fulfillment_status TEXT,terms_snapshot_json TEXT);
    INSERT INTO agent_commerce_order_items_v800 VALUES(1,2,101,'processing',NULL);
    CREATE TABLE profile_conversation_checkouts_pa5(id INTEGER,order_id INTEGER,review_id TEXT,conversation_id INTEGER,owner_user_id INTEGER,product_id INTEGER,connection_id INTEGER);
    CREATE TABLE agent_commerce_payments_v800(order_id INTEGER,amount_cents INTEGER,status TEXT,provider TEXT,currency TEXT,external_payment_id TEXT,checkout_attempt_id INTEGER);
    CREATE TABLE agent_commerce_checkout_attempts_v800(id INTEGER,order_id INTEGER,connection_id INTEGER,status TEXT,provider TEXT,currency TEXT,external_payment_id TEXT,amount_cents INTEGER);
    INSERT INTO agent_commerce_payments_v800 VALUES(2,1000,'completed','test','usd','example',2);
    INSERT INTO agent_commerce_checkout_attempts_v800 VALUES(2,2,9,'completed','test','usd','example',1000);");
$add=$pdo->prepare("INSERT INTO agent_commerce_products_v800 VALUES(?,1,NULL,1,'DO NOT COPY','','full','guest_choice',1000,'usd','digital',?,CURRENT_TIMESTAMP)");
for($i=101;$i<111;$i++)$add->execute([$i,json_encode(['profile_visibility'=>'public'])]);
$review=str_repeat('a',32);
$pdo->prepare('INSERT INTO profile_conversation_checkouts_pa5 VALUES(1,2,?,1,1,101,9)')->execute([$review]);
$meta=['source'=>'profile_commerce_v900','profile_checkout_review_id'=>$review,'profile_conversation_id'=>1];
$request=['request_id'=>str_repeat('b',32),'status'=>'pending','requested_at'=>gmdate('c',time()-10),
    'requested_amount_cents'=>1000,'reason'=>'DO NOT COPY'];
$old=$pdo->prepare("INSERT INTO agent_commerce_orders_v800(id,metadata_json,created_at) VALUES(1,?,'2024-02-01 00:00:00')");
$old->execute([json_encode($meta+['customer_refund_request'=>$request])]);
$pdo->prepare("INSERT INTO agent_commerce_orders_v800(id,metadata_json,terms_snapshot_json) VALUES(2,?,?)")
    ->execute([json_encode($meta),json_encode(['fulfillment_due_at'=>gmdate('c',time()-300)])]);
