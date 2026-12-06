<?php
declare(strict_types=1);

// EINMAL-Einrichtung für Hoster ohne SSH (Testbetrieb). Nur per POST mit geheimem Token (hier steht nur dessen Hash),
// sperrt sich selbst sobald eine Datenbank existiert und löscht sich nach Erfolg. Danach aus dem Repo entfernen.
// Liegt im Webroot neben index.html; app/ liegt daneben.
if (PHP_SAPI === 'cli') { exit(1); }
const SETUP_TOKEN_SHA256 = 'eec999e7d47b2482b8f05d01ad360da51427bfd2fdf477c0c8ecd2bb4faea5a7';

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
if ($_SERVER['REQUEST_METHOD'] !== 'POST'
    || !hash_equals(SETUP_TOKEN_SHA256, hash('sha256', (string)($_POST['t'] ?? '')))) {
    http_response_code(404);
    exit('Not found');
}

require_once __DIR__ . '/app/bootstrap.php';
require_once __DIR__ . '/app/setup_lib.php';

try {
    if (is_file(dp_db_path())) { http_response_code(409); exit('Schon eingerichtet.'); }
    $alpha = 'abcdefghjkmnpqrstuvwxyz23456789';
    $gen = static function (int $n) use ($alpha): string {
        $s = '';
        for ($i = 0; $i < $n; $i++) $s .= $alpha[random_int(0, strlen($alpha) - 1)];
        return implode('-', str_split($s, 5));
    };
    $team = $gen(20);
    $lead = $gen(25);
    $r = dp_setup_init($team, $lead);

    $list = json_decode((string)file_get_contents(__DIR__ . '/app/team-seed.json'), true) ?: [];
    $now = time();
    $sort = 0;
    foreach ($list as $t) {
        db_q('INSERT INTO staff(name, first_name, last_name, photo, vacation_days, sort, created_at, updated_at) VALUES(?,?,?,?,?,?,?,?)',
            [$t['name'], $t['firstName'], $t['lastName'], $t['photo'], 54, ++$sort, $now, $now]);
    }
    if (!dp_holidays_refresh()) dp_holidays_ensure_fallback();

    echo "TEAM-PASSWORT:     {$team}\n";
    echo "LEITUNGS-PASSWORT: {$lead}\n";
    echo "EINRICHTUNGSCODE:  {$r['setupCode']}\n";
    echo "PERSONEN:          " . count($list) . "\n";
    @unlink(__FILE__);
} catch (Throwable $e) {
    error_log('setup-once: ' . $e->getMessage());
    http_response_code(500);
    echo 'Fehler: ' . $e->getMessage();
}
