<?php
declare(strict_types=1);

const DP_TEAM_IDLE = 14 * 86400;   // Team/persönlich: 14 Tage gleitend
const DP_LEAD_IDLE = 60 * 60;      // Leitung: 60 min Leerlauf
const DP_LEAD_ABS = 12 * 3600;     // Leitung: 12 h absolut

// ---------- Security-Header (API, Router, identisch zu .htaccess) ----------

function dp_csp(): string
{
    return "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data: blob:; "
        . "font-src 'self'; connect-src 'self'; worker-src 'self' blob:; manifest-src 'self'; "
        . "object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'";
}

function dp_security_headers(): void
{
    header('Content-Security-Policy: ' . dp_csp());
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=(), interest-cohort=()');
    header('Cross-Origin-Opener-Policy: same-origin');
    header('Cross-Origin-Resource-Policy: same-origin');
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    header_remove('X-Powered-By');
}

// ---------- Anfrage-Kontext ----------

function dp_is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
        || (($_SERVER['SERVER_PORT'] ?? '') === '443')
        || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}

function dp_is_loopback(): bool
{
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    return $ip === '127.0.0.1' || $ip === '::1';
}

/** Liegt die Adresse in einem Cloudflare-Netz? (https://www.cloudflare.com/ips/) */
function dp_is_cloudflare(string $ip): bool
{
    static $nets = ['173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18',
        '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17',
        '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32'];
    $bin = @inet_pton($ip);
    if ($bin === false) return false;
    foreach ($nets as $net) {
        [$base, $bits] = explode('/', $net);
        $nb = inet_pton($base);
        if (strlen($nb) !== strlen($bin)) continue;
        $bits = (int)$bits;
        $full = intdiv($bits, 8);
        if (substr($bin, 0, $full) !== substr($nb, 0, $full)) continue;
        $rest = $bits % 8;
        if ($rest === 0 || ((ord($bin[$full]) ^ ord($nb[$full])) >> (8 - $rest)) === 0) return true;
    }
    return false;
}

/** Echte Client-Adresse. Hinter Cloudflare nur dann aus CF-Connecting-IP, wenn die Anfrage wirklich von Cloudflare kommt. */
function dp_client_ip(): string
{
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    $cf = (string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? '');
    if ($cf !== '' && filter_var($cf, FILTER_VALIDATE_IP) && dp_is_cloudflare($ip)) return $cf;
    return $ip;
}

function dp_cookie_name(): string
{
    return dp_is_https() ? '__Host-dp' : 'dp_dev';
}

/** Nur Same-Origin-Anfragen aus dem Browser zulassen. */
function dp_check_origin(): void
{
    $site = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? null;
    if ($site !== null && $site !== 'same-origin') {
        throw new ApiError(403, 'Anfrage abgelehnt.');
    }
    $origin = $_SERVER['HTTP_ORIGIN'] ?? null;
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    if ($origin === null || $host === '') {
        throw new ApiError(403, 'Anfrage abgelehnt.');
    }
    $expected = (dp_is_https() ? 'https://' : 'http://') . $host;
    if (!hash_equals(strtolower($expected), strtolower((string)$origin))) {
        throw new ApiError(403, 'Anfrage abgelehnt.');
    }
}

// ---------- Sessions ----------

function dp_set_cookie(string $value, int $expires): void
{
    setcookie(dp_cookie_name(), $value, [
        'expires' => $expires,
        'path' => '/',
        'secure' => dp_is_https(),
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
}

/** Aktuelle Session (oder null). Abgelaufene werden gelöscht, Leerlauf wird verlängert. */
function dp_session(): ?array
{
    static $cache = false;
    if ($cache !== false) return $cache;
    $cache = null;
    $token = $_COOKIE[dp_cookie_name()] ?? null;
    if (!is_string($token) || !preg_match('/^[A-Za-z0-9_-]{43}$/', $token)) return null;
    $id = hash('sha256', $token);
    $s = db_q('SELECT * FROM sessions WHERE id = ?', [$id])->fetch();
    if (!$s) return null;
    $now = time();
    $expired = $s['kind'] === 'lead'
        ? ($now - (int)$s['last_seen'] > DP_LEAD_IDLE || $now - (int)$s['created_at'] > DP_LEAD_ABS)
        : ($now - (int)$s['last_seen'] > DP_TEAM_IDLE);
    if ($expired) {
        db_q('DELETE FROM sessions WHERE id = ?', [$id]);
        dp_set_cookie('', 1);
        return null;
    }
    $idle = $now - (int)$s['last_seen'];
    if ($idle > 60) {
        db_q('UPDATE sessions SET last_seen = ? WHERE id = ?', [$now, $id]);
        $s['last_seen'] = $now;
        // Team-Cookie gleitend verlängern (höchstens stündlich neu setzen)
        if ($s['kind'] !== 'lead' && $idle > 3600) dp_set_cookie($token, $now + DP_TEAM_IDLE);
    }
    $cache = $s;
    return $s;
}

/** Neue Session anlegen; alte des Geräts wird gelöscht (Regeneration). */
function dp_session_create(string $kind, ?int $staffId = null): array
{
    $old = $_COOKIE[dp_cookie_name()] ?? null;
    if (is_string($old) && $old !== '') {
        db_q('DELETE FROM sessions WHERE id = ?', [hash('sha256', $old)]);
    }
    $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $now = time();
    $s = [
        'id' => hash('sha256', $token),
        'kind' => $kind,
        'staff_id' => $staffId,
        'acting_staff' => $staffId,
        'csrf' => bin2hex(random_bytes(32)),
        'created_at' => $now,
        'last_seen' => $now,
        'ua' => mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200),
    ];
    db_q('INSERT INTO sessions(id, kind, staff_id, acting_staff, csrf, created_at, last_seen, ua) VALUES(?,?,?,?,?,?,?,?)', array_values($s));
    dp_set_cookie($token, $kind === 'lead' ? 0 : $now + DP_TEAM_IDLE);
    $GLOBALS['dp_current_session'] = $s;
    // Alte, abgelaufene Sessions aufräumen
    db_q('DELETE FROM sessions WHERE (kind = \'lead\' AND (last_seen < ? OR created_at < ?)) OR (kind <> \'lead\' AND last_seen < ?)',
        [$now - DP_LEAD_IDLE, $now - DP_LEAD_ABS, $now - DP_TEAM_IDLE]);
    return $s;
}

function dp_session_destroy(): void
{
    $s = dp_current_session();
    if ($s) db_q('DELETE FROM sessions WHERE id = ?', [$s['id']]);
    dp_set_cookie('', 1);
    $GLOBALS['dp_current_session'] = null;
}

/** Session inkl. Änderungen im selben Request (Login/Logout). */
function dp_current_session(): ?array
{
    if (array_key_exists('dp_current_session', $GLOBALS)) return $GLOBALS['dp_current_session'];
    return dp_session();
}

// ---------- Login-Drosselung ----------

const DP_IP_LOCK_AFTER = 10;       // Sperre nach 10 Fehlversuchen je IP
const DP_IP_LOCK_SECS = 1800;      // … für 30 min
const DP_GLOBAL_WINDOW = 600;      // globale Bremse: Fenster 10 min
const DP_GLOBAL_MAX = 200;         // … max. Fehlversuche, danach 60 s Pause
const DP_LEAD_WINDOW = 3600;       // Leitung: Fenster 1 h
const DP_LEAD_MAX = 20;            // … max. Fehlversuche, danach 15 min Sperre

function dp_throttle_keys(bool $lead): array
{
    $keys = ['ip:' . hash('sha256', dp_client_ip()), 'global'];
    if ($lead) $keys[] = 'lead';
    return $keys;
}

/**
 * Passwortprüfungen laufen nacheinander (Sperre bis zum Ende der Anfrage). Sonst könnten viele
 * gleichzeitige Versuche alle die Prüfung passieren, bevor der erste Fehlversuch gezählt ist.
 */
function dp_login_lock(): void
{
    static $h = null;
    if ($h !== null) return;
    $h = fopen(dp_data_dir() . '/login.lock', 'c');
    if ($h === false || !flock($h, LOCK_EX)) throw new RuntimeException('login.lock nicht verfügbar');
}

/** Wirft 429, wenn gerade gesperrt. */
function dp_throttle_check(bool $lead): void
{
    dp_login_lock();
    $now = time();
    $wait = 0;
    foreach (dp_throttle_keys($lead) as $k) {
        $until = (int)(db_q('SELECT locked_until FROM throttle WHERE k = ?', [$k])->fetchColumn() ?: 0);
        $wait = max($wait, $until - $now);
    }
    if ($wait > 0) {
        $min = (int)ceil($wait / 60);
        throw new ApiError(429, $wait < 60
            ? 'Zu viele Versuche. Bitte kurz warten und erneut versuchen.'
            : "Zu viele Versuche. Bitte in {$min} Minuten erneut versuchen.", ['retryAfter' => $wait]);
    }
}

function dp_throttle_fail(bool $lead): void
{
    $now = time();
    foreach (dp_throttle_keys($lead) as $k) {
        $row = db_q('SELECT * FROM throttle WHERE k = ?', [$k])->fetch();
        $window = $k === 'global' ? DP_GLOBAL_WINDOW : ($k === 'lead' ? DP_LEAD_WINDOW : 86400);
        if (!$row || $now - (int)$row['first_fail'] > $window) {
            $row = ['fails' => 0, 'first_fail' => $now];
        }
        $fails = (int)$row['fails'] + 1;
        $locked = 0;
        if (str_starts_with($k, 'ip:')) {
            if ($fails >= DP_IP_LOCK_AFTER) $locked = $now + DP_IP_LOCK_SECS;
            elseif ($fails >= 3) $locked = $now + min(2 ** ($fails - 1), 300); // 4, 8, 16, … s
        } elseif ($k === 'global' && $fails >= DP_GLOBAL_MAX) {
            $locked = $now + 60;
        } elseif ($k === 'lead' && $fails >= DP_LEAD_MAX) {
            $locked = $now + 900;
        }
        db_q('INSERT INTO throttle(k, fails, first_fail, last_fail, locked_until) VALUES(?,?,?,?,?)
              ON CONFLICT(k) DO UPDATE SET fails = excluded.fails, first_fail = excluded.first_fail,
              last_fail = excluded.last_fail, locked_until = excluded.locked_until',
            [$k, $fails, (int)$row['first_fail'], $now, $locked]);
    }
}

function dp_throttle_success(): void
{
    db_q('DELETE FROM throttle WHERE k = ?', ['ip:' . hash('sha256', dp_client_ip())]);
}

/** Immer gleiche Meldung bei falschen Zugangsdaten. */
function dp_login_failed(bool $lead): never
{
    dp_throttle_fail($lead);
    usleep(random_int(150000, 350000));
    throw new ApiError(401, 'Anmeldung fehlgeschlagen.');
}

/** password_verify gegen Dummy-Hash, damit fehlende Konten nicht schneller antworten. */
function dp_verify_password(string $pw, ?string $hash): bool
{
    if ($hash === null) {
        password_hash($pw, PASSWORD_ARGON2ID); // gleiche Rechenzeit wie ein echter Vergleich
        return false;
    }
    return password_verify($pw, $hash);
}
