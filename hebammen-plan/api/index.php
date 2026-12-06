<?php
declare(strict_types=1);

// Einstieg der API. Die Logik liegt außerhalb des Webroots in app/ –
// gesucht wird 1–4 Ebenen oberhalb dieses Ordners (Dev: web/static/api, Prod: public/api).
for ($i = 1; $i <= 4; $i++) {
    $boot = dirname(__DIR__, $i) . '/app/bootstrap.php';
    if (is_file($boot)) {
        require_once $boot;
        dp_api_main();
        exit;
    }
}
http_response_code(500);
header('Content-Type: application/json');
echo '{"error":"Konfigurationsfehler"}';
