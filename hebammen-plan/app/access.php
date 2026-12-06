<?php
declare(strict_types=1);

// Zugang: Passwort-Mindestlänge, 2FA der Leitung ein-/ausschaltbar, Initialpasswörter (Mail oder Ausdruck),
// eigenes Passwort beim ersten Login. Passwörter landen nie im Verlauf/Audit.

const DP_PW_MIN_FLOOR = 4;   // absolute Untergrenze (Testphase: "Team" / "Admin")

function dp_pw_min(): int
{
    return max(DP_PW_MIN_FLOOR, min(64, (int)setting('password_min', '10')));
}

/** 2FA der Leitung aktiv? Ohne Eintrag: ja (sicherer Standard). */
function dp_lead_2fa_on(): bool
{
    return setting('lead_2fa', '1') === '1';
}

// ------------------------------------------------------------------ 2FA ein-/ausschalten (angemeldete Leitung)

function act_twofa_begin(array $in): array
{
    v_only($in, []);
    $secret = totp_new_secret();
    setting_set('lead_totp_pending', dp_encrypt($secret));
    return [
        'secret' => trim(chunk_split($secret, 4, ' ')),
        'uri' => totp_uri($secret, 'Leitung', 'Dienstplan Hebammen'),
    ];
}

function act_twofa_confirm(array $in): array
{
    v_only($in, ['code']);
    $code = v_code6($in, 'code');
    $enc = setting('lead_totp_pending');
    $secret = $enc !== null ? dp_decrypt($enc) : null;
    $step = $secret !== null ? totp_verify($secret, $code) : null;
    if ($step === null) throw new ApiError(400, 'Code stimmt nicht. Bitte den aktuellen Code aus der App eingeben.', ['field' => 'code']);
    setting_set('lead_totp_secret', dp_encrypt($secret));
    setting_set('lead_totp_last_step', (string)$step);
    setting_set('lead_totp_pending', null);
    setting_set('lead_setup_hash', null);
    setting_set('lead_setup_expires', null);
    setting_set('lead_2fa', '1');
    dp_audit('lead.2fa_on', 'settings', 'lead_2fa');
    return ['settings' => dp_settings_payload()];
}

function act_twofa_off(array $in): array
{
    v_only($in, ['password']);
    $pw = v_str($in, 'password', 1, 200);
    dp_throttle_check(true);
    if (!dp_verify_password($pw, setting('lead_password_hash'))) dp_login_failed(true);
    setting_set('lead_2fa', '0');
    setting_set('lead_totp_secret', null);
    setting_set('lead_totp_pending', null);
    setting_set('lead_totp_last_step', null);
    dp_audit('lead.2fa_off', 'settings', 'lead_2fa');
    return ['settings' => dp_settings_payload()];
}

// ------------------------------------------------------------------ Eigenes Passwort (persönlicher Login)

function act_me_set_password(array $in): array
{
    v_only($in, ['current', 'password']);
    $s = dp_current_session();
    if (($s['kind'] ?? '') !== 'personal') throw new ApiError(403, 'Nicht erlaubt.');
    $cur = v_str($in, 'current', 1, 200);
    $pw = v_str($in, 'password', 1, 200);
    if (mb_strlen($pw) < dp_pw_min()) throw new ApiError(400, 'Mindestens ' . dp_pw_min() . ' Zeichen.', ['field' => 'password']);
    $sid = (int)$s['staff_id'];
    $hash = db_q('SELECT password_hash FROM staff WHERE id = ?', [$sid])->fetchColumn();
    dp_throttle_check(false);
    if (!dp_verify_password($cur, is_string($hash) ? $hash : null)) dp_login_failed(false);
    if (hash_equals($cur, $pw)) throw new ApiError(400, 'Das neue Passwort muss sich vom bisherigen unterscheiden.', ['field' => 'password']);
    db_q('UPDATE staff SET password_hash = ?, must_change = 0, updated_at = ? WHERE id = ?', [dp_hash_password($pw), time(), $sid]);
    db_q('DELETE FROM sessions WHERE staff_id = ? AND id <> ?', [$sid, $s['id']]);
    dp_audit('staff.own_password', 'staff', $sid);
    return dp_session_payload();
}

// ------------------------------------------------------------------ Initialpasswörter

function dp_initial_password(): string
{
    $alpha = 'abcdefghjkmnpqrstuvwxyz23456789'; // ohne i, l, o, 0, 1
    $s = '';
    for ($i = 0; $i < 10; $i++) $s .= $alpha[random_int(0, strlen($alpha) - 1)];
    return implode('-', str_split($s, 5));
}

/** Adresse der App (für den Link in der Mail), aus der aktuellen Anfrage. */
function dp_app_url(): string
{
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    if (!preg_match('/^[A-Za-z0-9.-]+(:\d+)?$/', $host)) return '';
    $dir = rtrim(str_replace('\\', '/', dirname(dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/api/index.php')))), '/');
    return (dp_is_https() ? 'https://' : 'http://') . $host . $dir . '/';
}

function dp_mail_mask(string $addr): string
{
    [$u, $d] = explode('@', $addr, 2) + ['', ''];
    return mb_substr($u, 0, 1) . '***@' . $d;
}

function dp_mail_valid(string $addr): bool
{
    return $addr !== '' && mb_strlen($addr) <= 120 && filter_var($addr, FILTER_VALIDATE_EMAIL) !== false;
}

function dp_send_mail(string $to, string $subject, string $body): bool
{
    $host = preg_replace('/^www\./', '', (string)preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost')));
    $from = 'noreply@' . $host;
    $headers = "From: Dienstplan <{$from}>\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\nX-Auto-Response-Suppress: All";
    return @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, $headers, '-f' . $from);
}

/**
 * Neue Initialpasswörter für die genannten Personen (oder alle ohne Passwort).
 * Zustellung nach Einstellung: "mail" (an die Person, sonst an die hinterlegte Adresse) oder "print" (Zettel).
 * Was nicht zugestellt werden konnte, kommt als Zettel zurück – nichts geht verloren.
 */
function act_staff_init_password(array $in): array
{
    v_only($in, ['staffIds', 'missing']);
    if (($in['missing'] ?? false) === true) {
        $ids = array_map('intval', db_q('SELECT id FROM staff WHERE active = 1 AND password_hash IS NULL ORDER BY sort, last_name, first_name')->fetchAll(PDO::FETCH_COLUMN));
    } else {
        $raw = $in['staffIds'] ?? null;
        if (!is_array($raw) || !array_is_list($raw) || count($raw) < 1 || count($raw) > 100) v_fail('staffIds');
        $ids = [];
        foreach ($raw as $v) { if (!is_int($v) || $v < 1) v_fail('staffIds'); $ids[$v] = $v; }
        $ids = array_values($ids);
    }
    if (!$ids) return ['delivery' => setting('pw_delivery', 'print'), 'count' => 0, 'slips' => [], 'sent' => []];

    $rows = [];
    $now = time();
    foreach ($ids as $id) {
        $r = db_q('SELECT id, name, first_name, email FROM staff WHERE id = ?', [$id])->fetch();
        if (!$r) v_fail('staffIds');
        $pw = dp_initial_password();
        db_q('UPDATE staff SET password_hash = ?, must_change = 1, updated_at = ? WHERE id = ?', [dp_hash_password($pw), $now, $id]);
        db_q('DELETE FROM sessions WHERE staff_id = ?', [$id]);
        $rows[] = ['id' => $id, 'name' => (string)$r['name'], 'first' => (string)$r['first_name'], 'email' => (string)$r['email'], 'password' => $pw];
    }

    $mode = setting('pw_delivery', 'print');
    $fallback = (string)setting('pw_mail', '');
    $slips = [];
    $sent = [];
    if ($mode !== 'mail') {
        $slips = $rows;
    } else {
        $groups = [];
        foreach ($rows as $r) {
            $to = dp_mail_valid($r['email']) ? $r['email'] : (dp_mail_valid($fallback) ? $fallback : '');
            if ($to === '') { $slips[] = $r; continue; }
            $groups[$to][] = $r;
        }
        $url = dp_app_url();
        foreach ($groups as $to => $list) {
            $own = count($list) === 1 && strcasecmp($list[0]['email'], $to) === 0;
            $lines = array_map(fn($r) => ($own ? '' : $r['name'] . ': ') . $r['password'], $list);
            $body = ($own ? "Hallo {$list[0]['first']},\n\ndein Zugang zum Dienstplan:\n\n" : "Initialpasswörter für den Dienstplan (bitte weitergeben):\n\n")
                . implode("\n", $lines) . "\n\n"
                . ($url !== '' ? "Anmelden unter: {$url}\n" : '')
                . "Beim ersten Anmelden legt jede Person ein eigenes Passwort fest.\n";
            if (dp_send_mail((string)$to, $own ? 'Dein Zugang zum Dienstplan' : 'Initialpasswörter Dienstplan', $body)) {
                $sent[] = ['to' => dp_mail_mask((string)$to), 'count' => count($list)];
            } else {
                foreach ($list as $r) $slips[] = $r;
            }
        }
    }
    dp_audit('staff.init_password', 'staff', null, null, ['ids' => $ids, 'delivery' => $mode, 'slips' => count($slips)]);
    return [
        'delivery' => $mode,
        'count' => count($rows),
        'slips' => array_map(fn($r) => ['id' => $r['id'], 'name' => $r['name'], 'password' => $r['password']], $slips),
        'sent' => $sent,
    ];
}
