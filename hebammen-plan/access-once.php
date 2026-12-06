<?php
declare(strict_types=1);

// EINMAL-Umstellung des Testbetriebs (Hoster ohne SSH): Schema-Migration, Team-/Leitungs-Passwort aus den POST-Feldern
// team/lead (stehen nie im Repo), Mindestlänge 4, 2FA der Leitung aus. Nur per POST mit geheimem Token (hier nur dessen Hash);
// löscht sich nach Erfolg.
if (PHP_SAPI === 'cli') { exit(1); }
const ACCESS_TOKEN_SHA256 = '8738aeebfeb49f23e0d334c0fdfd838c17d4897e0fccada04a00eaea91a3207a';

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
if ($_SERVER['REQUEST_METHOD'] !== 'POST'
    || !hash_equals(ACCESS_TOKEN_SHA256, hash('sha256', (string)($_POST['t'] ?? '')))) {
    http_response_code(404);
    exit('Not found');
}

require_once __DIR__ . '/app/bootstrap.php';

try {
    if (!is_file(dp_db_path())) { http_response_code(409); exit('Keine Datenbank.'); }
    $team = (string)($_POST['team'] ?? '');
    $lead = (string)($_POST['lead'] ?? '');
    if (mb_strlen($team) < 4 || mb_strlen($lead) < 4 || $team === $lead) { http_response_code(400); exit('Passwörter fehlen oder gleich.'); }
    db(); // Schema-Migration läuft hier
    setting_set('password_min', '4');
    setting_set('team_password_hash', dp_hash_password($team));
    setting_set('lead_password_hash', dp_hash_password($lead));
    setting_set('lead_2fa', '0');
    setting_set('lead_totp_secret', null);
    setting_set('lead_totp_pending', null);
    setting_set('pw_delivery', setting('pw_delivery', 'print'));
    db_q('DELETE FROM sessions');
    db_q('DELETE FROM throttle');
    dp_audit('setup.test_access', 'settings');
    echo "OK user_version=" . (int)db()->query('PRAGMA user_version')->fetchColumn() . "\n";
    @unlink(__FILE__);
} catch (Throwable $e) {
    error_log('access-once: ' . $e->getMessage());
    http_response_code(500);
    echo 'Fehler: ' . $e->getMessage();
}
