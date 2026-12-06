<?php
declare(strict_types=1);

// Einrichtungs-Funktionen – nur von scripts/setup.php und scripts/selftest.php (CLI) genutzt.

const DP_TEAM_PW_MIN = 12;
const DP_LEAD_PW_MIN = 14;

const DP_DEFAULT_SHIFTS = [
    // code, name, start, end, rest_relevant, staffing Mo..So, color
    ['F', 'Früh',       '06:45', '14:30', 1, [3, 3, 3, 3, 3, 3, 3], '#D9A55B'],
    ['W', 'Wochenbett', '08:30', '13:30', 1, [1, 1, 1, 1, 1, 1, 1], '#B9A07C'],
    ['C', 'CTG',        '08:30', '13:30', 1, [1, 1, 1, 1, 1, 1, 1], '#A89A86'],
    ['S', 'Spät',       '14:15', '22:00', 1, [3, 3, 3, 3, 3, 3, 3], '#C07A55'],
    ['N', 'Nacht',      '21:45', '07:00', 1, [3, 3, 3, 3, 3, 3, 3], '#2F4E66'],
    ['R', 'Rufdienst',  '07:00', '07:00', 0, [1, 1, 1, 1, 1, 1, 1], '#6F8796'],
];

function dp_setup_code(): string
{
    $alpha = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $c = '';
    for ($i = 0; $i < 12; $i++) $c .= $alpha[random_int(0, strlen($alpha) - 1)];
    return implode('-', str_split($c, 4));
}

function dp_check_password_strength(string $pw, int $min): void
{
    if (mb_strlen($pw) < $min) throw new InvalidArgumentException("Mindestens {$min} Zeichen.");
    if (mb_strlen($pw) > 200) throw new InvalidArgumentException('Höchstens 200 Zeichen.');
}

/** Legt Datenordner, Schlüssel, Datenbank und Standardwerte an. Liefert Einrichtungscode + Cron-Schlüssel. */
function dp_setup_init(string $teamPw, string $leadPw): array
{
    dp_check_password_strength($teamPw, DP_TEAM_PW_MIN);
    dp_check_password_strength($leadPw, DP_LEAD_PW_MIN);
    if (hash_equals($teamPw, $leadPw)) throw new InvalidArgumentException('Team- und Leitungs-Passwort müssen verschieden sein.');
    $dir = dp_data_dir();
    if (is_file(dp_db_path())) throw new RuntimeException('Datenbank existiert schon: ' . dp_db_path());
    foreach ([$dir, "$dir/logs", "$dir/backups"] as $d) if (!is_dir($d)) mkdir($d, 0700, true);
    // Zweite Schutzschicht, falls data/ je im Webroot landet
    file_put_contents("$dir/.htaccess", "Require all denied\nDeny from all\n");
    if (!is_file("$dir/app.key")) file_put_contents("$dir/app.key", base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));

    $pdo = new PDO('sqlite:' . dp_db_path());
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec((string)file_get_contents(__DIR__ . '/schema.sql'));
    $pdo = null;

    $setup = dp_setup_code();
    $cron = bin2hex(random_bytes(24));
    $defaults = [
        'login_mode' => 'team',
        'team_name' => 'Hebammen am Marienhospital Bonn',
        'weekly_hours' => '38.5',
        'vacation_counting' => 'mo_fr',
        'vacation_default' => '54',
        'max_nights_default' => '4',
        'last_daily' => '1970-01-01',
        'holidays_fetched_at' => '0',
        'team_password_hash' => dp_hash_password($teamPw),
        'lead_password_hash' => dp_hash_password($leadPw),
        'lead_setup_hash' => hash('sha256', str_replace('-', '', $setup)),
        'lead_setup_expires' => (string)(time() + 7 * 86400),
        'cron_key_hash' => hash('sha256', $cron),
    ];
    foreach ($defaults as $k => $v) setting_set($k, $v);

    $st = db()->prepare('INSERT INTO shift_types(code, name, start_time, end_time, rest_relevant, staffing, color, sort) VALUES(?,?,?,?,?,?,?,?)');
    foreach (DP_DEFAULT_SHIFTS as $i => [$code, $name, $start, $end, $rest, $staffing, $color]) {
        $st->execute([$code, $name, $start, $end, $rest, json_encode($staffing), $color, $i]);
    }
    dp_audit('setup.init', 'settings');
    return ['setupCode' => $setup, 'cronKey' => $cron];
}

function dp_setup_team_password(string $pw): void
{
    dp_check_password_strength($pw, DP_TEAM_PW_MIN);
    if (dp_verify_password($pw, setting('lead_password_hash'))) throw new InvalidArgumentException('Darf nicht dem Leitungs-Passwort entsprechen.');
    setting_set('team_password_hash', dp_hash_password($pw));
    db_q("DELETE FROM sessions WHERE kind = 'team'");
    dp_audit('setup.team_password', 'settings');
}

function dp_setup_lead_password(string $pw): void
{
    dp_check_password_strength($pw, DP_LEAD_PW_MIN);
    if (dp_verify_password($pw, setting('team_password_hash'))) throw new InvalidArgumentException('Darf nicht dem Team-Passwort entsprechen.');
    setting_set('lead_password_hash', dp_hash_password($pw));
    db_q("DELETE FROM sessions WHERE kind = 'lead'");
    dp_audit('setup.lead_password', 'settings');
}

/** 2FA zurücksetzen: alter Schlüssel weg, neuer Einrichtungscode (7 Tage gültig). */
function dp_setup_reset_2fa(): string
{
    $setup = dp_setup_code();
    setting_set('lead_totp_secret', null);
    setting_set('lead_totp_pending', null);
    setting_set('lead_totp_last_step', null);
    setting_set('lead_setup_hash', hash('sha256', str_replace('-', '', $setup)));
    setting_set('lead_setup_expires', (string)(time() + 7 * 86400));
    db_q("DELETE FROM sessions WHERE kind = 'lead'");
    db_q("DELETE FROM throttle WHERE k = 'lead'");
    dp_audit('setup.reset_2fa', 'settings');
    return $setup;
}

/**
 * Übernimmt die Hebammen aus dem Website-Projekt (Namen + Fotos).
 * Bereits vorhandene Namen werden übersprungen. Liefert Anzahl neu angelegter Einträge.
 */
function dp_setup_seed_team(string $websiteDir, string $photoDest): int
{
    $json = json_decode((string)file_get_contents($websiteDir . '/src/data/content.json'), true);
    $team = $json['team'] ?? null;
    if (!is_array($team)) throw new RuntimeException('Keine Teamliste in content.json gefunden.');
    if (!is_dir($photoDest)) mkdir($photoDest, 0755, true);
    $default = (float)setting('vacation_default', '54');
    $now = time();
    $added = 0;
    $sort = (int)db_q('SELECT COALESCE(MAX(sort), 0) FROM staff')->fetchColumn();
    foreach ($team as $t) {
        $name = trim((string)($t['name'] ?? ''));
        $img = (string)($t['image'] ?? '');
        // Nur echte Personen mit Vor- und Nachname und Teamfoto (keine Platzhalter wie "hallodana")
        if ($name === '' || empty($t['firstName']) || empty($t['lastName']) || !preg_match('#^/team/([a-z0-9-]+\.webp)$#', $img, $m)) continue;
        if (db_q('SELECT 1 FROM staff WHERE name = ?', [$name])->fetchColumn()) continue;
        $src = $websiteDir . '/public/team/' . $m[1];
        $photo = null;
        if (is_file($src)) {
            copy($src, $photoDest . '/' . $m[1]);
            $photo = $m[1];
        }
        db_q('INSERT INTO staff(name, first_name, last_name, photo, vacation_days, sort, created_at, updated_at) VALUES(?,?,?,?,?,?,?,?)',
            [$name, trim((string)$t['firstName']), trim((string)$t['lastName']), $photo, $default, ++$sort, $now, $now]);
        $added++;
    }
    dp_audit('setup.seed_team', 'staff', null, null, ['added' => $added]);
    return $added;
}

function dp_setup_staff_password(int $staffId, string $pw): void
{
    dp_check_password_strength($pw, 10);
    $st = db_q('UPDATE staff SET password_hash = ?, updated_at = ? WHERE id = ?', [dp_hash_password($pw), time(), $staffId]);
    if ($st->rowCount() !== 1) throw new InvalidArgumentException('Unbekannte Person.');
    db_q('DELETE FROM sessions WHERE staff_id = ?', [$staffId]);
    dp_audit('setup.staff_password', 'staff', $staffId);
}
