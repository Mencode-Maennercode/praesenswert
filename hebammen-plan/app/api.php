<?php
declare(strict_types=1);

// Einziger API-Einstieg: POST api/index.php?a=<aktion> mit JSON.
// Tabelle: Aktion => [Handler, Rolle (none|team|lead), CSRF nötig]

function dp_actions(): array
{
    return [
        'session'           => ['act_session', 'none', false],
        'login'             => ['act_login', 'none', false],
        'lead.setupBegin'   => ['act_lead_setup_begin', 'none', false],
        'lead.setupConfirm' => ['act_lead_setup_confirm', 'none', false],
        'staff.public'      => ['act_staff_public', 'none', false],
        'logout'            => ['act_logout', 'team', true],
        'logoutAll'         => ['act_logout_all', 'lead', true],
        'session.actAs'     => ['act_session_act_as', 'team', true],
        'staff.list'        => ['act_staff_list', 'team', true],
        'holidays.list'     => ['act_holidays_list', 'team', true],
        'absences.list'     => ['act_absences_list', 'team', true],
        'absences.save'     => ['act_absences_save', 'team', true],
        'absences.delete'   => ['act_absences_delete', 'team', true],
        'staff.all'         => ['act_staff_all', 'lead', true],
        'staff.get'         => ['act_staff_get', 'team', true],
        'staff.update'      => ['act_staff_update', 'team', true],
        'staff.create'      => ['act_staff_create', 'lead', true],
        'staff.photo'       => ['act_staff_photo', 'lead', true],
        'staff.setPassword' => ['act_staff_set_password', 'lead', true],
        'staff.initPassword' => ['act_staff_init_password', 'lead', true],
        'me.setPassword'    => ['act_me_set_password', 'team', true],
        'settings.twofaBegin'   => ['act_twofa_begin', 'lead', true],
        'settings.twofaConfirm' => ['act_twofa_confirm', 'lead', true],
        'settings.twofaOff'     => ['act_twofa_off', 'lead', true],
        'prefs.get'         => ['act_prefs_get', 'team', true],
        'prefs.set'         => ['act_prefs_set', 'team', true],
        'limits.list'       => ['act_limits_list', 'team', true],
        'limits.set'        => ['act_limits_set', 'team', true],
        'wishes.list'       => ['act_wishes_list', 'team', true],
        'wishes.save'       => ['act_wishes_save', 'team', true],
        'wishes.delete'     => ['act_wishes_delete', 'team', true],
        'shifts.list'       => ['act_shifts_list', 'team', true],
        'shifts.save'       => ['act_shifts_save', 'lead', true],
        'settings.get'      => ['act_settings_get', 'lead', true],
        'settings.set'      => ['act_settings_set', 'lead', true],
        'settings.teamPassword' => ['act_settings_team_password', 'lead', true],
        'settings.leadPassword' => ['act_settings_lead_password', 'lead', true],
        'mutes.list'        => ['act_mutes_list', 'lead', true],
        'mutes.save'        => ['act_mutes_save', 'lead', true],
        'mutes.delete'      => ['act_mutes_delete', 'lead', true],
        'audit.list'        => ['act_audit_list', 'lead', true],
        'plan.data'         => ['act_plan_data', 'lead', true],
        'plan.setCells'     => ['act_plan_set_cells', 'lead', true],
        'plan.released'     => ['act_plan_released', 'team', true],
        'scenarios.list'    => ['act_scenarios_list', 'lead', true],
        'scenarios.get'     => ['act_scenarios_get', 'lead', true],
        'scenarios.save'    => ['act_scenarios_save', 'lead', true],
        'scenarios.delete'  => ['act_scenarios_delete', 'lead', true],
        'scenarios.setReleased' => ['act_scenarios_set_released', 'lead', true],
    ];
}

function dp_api_main(): void
{
    dp_security_headers();
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && ($_GET['a'] ?? '') === 'photo') {
        dp_photo_serve();
        return;
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    try {
        $out = dp_api_handle();
        http_response_code(200);
        echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } catch (ApiError $e) {
        http_response_code($e->status);
        if ($e->status === 429 && isset($e->extra['retryAfter'])) header('Retry-After: ' . (int)$e->extra['retryAfter']);
        echo json_encode(['error' => $e->getMessage()] + $e->extra, JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        error_log('API-Fehler: ' . $e::class . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
        http_response_code(500);
        echo json_encode(['error' => 'Interner Fehler. Bitte später erneut versuchen.'], JSON_UNESCAPED_UNICODE);
    }
}

function dp_api_handle(): array
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        throw new ApiError(405, 'Nur POST erlaubt.');
    }
    if (!dp_is_https() && !dp_is_loopback()) {
        throw new ApiError(403, 'Nur über HTTPS erreichbar.');
    }
    $action = $_GET['a'] ?? '';
    $actions = dp_actions();
    if (!is_string($action) || ($action !== 'cron' && !isset($actions[$action]))) {
        throw new ApiError(404, 'Unbekannte Aktion.');
    }

    // Größe + Format
    if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > DP_MAX_BODY) throw new ApiError(413, 'Anfrage zu groß.');
    $ctype = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
    if (!str_starts_with($ctype, 'application/json')) throw new ApiError(415, 'Nur JSON erlaubt.');
    $raw = (string)file_get_contents('php://input', false, null, 0, DP_MAX_BODY + 1);
    if (strlen($raw) > DP_MAX_BODY) throw new ApiError(413, 'Anfrage zu groß.');
    try {
        $in = $raw === '' ? [] : json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new ApiError(400, 'Ungültige Eingabe.');
    }
    if (!is_array($in) || ($in !== [] && array_is_list($in))) throw new ApiError(400, 'Ungültige Eingabe.');

    if ($action === 'cron') return act_cron($in);

    dp_check_origin();
    dp_daily_maintenance();

    [$fn, $role, $csrf] = $actions[$action];
    $s = dp_session();
    if ($role !== 'none') {
        if (!$s) throw new ApiError(401, 'Bitte neu anmelden.');
        if ($role === 'lead' && $s['kind'] !== 'lead') throw new ApiError(403, 'Nur für die Leitung.');
    }
    // Initial-/Admin-Passwort: erst ein eigenes festlegen, vorher ist sonst nichts erreichbar
    if ($s && $s['kind'] === 'personal' && !in_array($action, ['session', 'logout', 'me.setPassword'], true)
        && (int)db_q('SELECT must_change FROM staff WHERE id = ?', [$s['staff_id']])->fetchColumn() === 1) {
        throw new ApiError(403, 'Bitte zuerst ein eigenes Passwort festlegen.', ['mustChange' => true]);
    }
    if ($csrf) {
        $tok = $_SERVER['HTTP_X_CSRF'] ?? '';
        if (!$s || !is_string($tok) || !hash_equals($s['csrf'], $tok)) throw new ApiError(403, 'Sitzung abgelaufen. Bitte Seite neu laden.');
    }
    return $fn($in);
}

// ---------------------------------------------------------------- Aktionen

function dp_session_payload(): array
{
    $s = dp_current_session();
    return [
        'auth' => $s['kind'] ?? null,
        'csrf' => $s['csrf'] ?? null,
        'staffId' => isset($s['staff_id']) ? (int)$s['staff_id'] : null,
        'actingStaffId' => isset($s['acting_staff']) ? (int)$s['acting_staff'] : null,
        'loginMode' => setting('login_mode', 'team'),
        'passwordMin' => dp_pw_min(),
        'leadTwofa' => dp_lead_2fa_on() && setting('lead_totp_secret') !== null,
        'leadSetupRequired' => dp_lead_2fa_on() && setting('lead_totp_secret') === null,
        'mustChange' => ($s['kind'] ?? '') === 'personal'
            && (int)db_q('SELECT must_change FROM staff WHERE id = ?', [$s['staff_id']])->fetchColumn() === 1,
        'teamName' => setting('team_name', 'Hebammen am Marienhospital Bonn'),
        'vacationCountMode' => setting('vacation_counting', 'mo_fr'),
    ];
}

function act_session(array $in): array
{
    v_only($in, []);
    return dp_session_payload();
}

function act_login(array $in): array
{
    $kind = v_enum($in, 'kind', ['team', 'lead', 'personal']);
    $lead = $kind === 'lead';
    dp_throttle_check($lead);
    if ($kind === 'team') {
        v_only($in, ['kind', 'password']);
        $pw = v_str($in, 'password', 1, 200);
        $ok = dp_verify_password($pw, setting('team_password_hash'));
        if (!$ok || setting('login_mode', 'team') !== 'team') dp_login_failed(false);
        dp_throttle_success();
        dp_session_create('team');
        dp_audit('login', 'session', null, null, ['kind' => 'team']);
    } elseif ($kind === 'personal') {
        v_only($in, ['kind', 'password', 'staffId']);
        $pw = v_str($in, 'password', 1, 200);
        $sid = v_int($in, 'staffId', 1, PHP_INT_MAX);
        $hash = db_q('SELECT password_hash FROM staff WHERE id = ? AND active = 1', [$sid])->fetchColumn();
        $ok = dp_verify_password($pw, is_string($hash) ? $hash : null);
        if (!$ok || setting('login_mode', 'team') !== 'personal') dp_login_failed(false);
        dp_throttle_success();
        dp_session_create('personal', $sid);
        dp_audit('login', 'session', null, null, ['kind' => 'personal']);
    } else {
        v_only($in, ['kind', 'password', 'code']);
        $pw = v_str($in, 'password', 1, 200);
        $okPw = dp_verify_password($pw, setting('lead_password_hash'));
        if (dp_lead_2fa_on()) {
            $code = v_code6($in, 'code');
            $enc = setting('lead_totp_secret');
            $secret = $enc !== null ? dp_decrypt($enc) : null;
            $step = $secret !== null ? totp_verify($secret, $code, (int)setting('lead_totp_last_step', '0')) : null;
            if (!$okPw || $step === null) dp_login_failed(true);
            setting_set('lead_totp_last_step', (string)$step);
        } elseif (!$okPw) {
            dp_login_failed(true);
        }
        dp_throttle_success();
        dp_session_create('lead');
        dp_audit('login', 'session', null, null, ['kind' => 'lead']);
    }
    return dp_session_payload();
}

/** Prüft Leitungs-Passwort + einmaligen Einrichtungscode (aus setup.php init / reset-2fa). */
function dp_lead_setup_auth(array $in): void
{
    dp_throttle_check(true);
    $pw = v_str($in, 'password', 1, 200);
    $codeRaw = v_str($in, 'setupCode', 1, 40);
    $setup = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $codeRaw));
    $hash = setting('lead_setup_hash');
    $expires = (int)setting('lead_setup_expires', '0');
    $okPw = dp_verify_password($pw, setting('lead_password_hash'));
    $okCode = $hash !== null && hash_equals($hash, hash('sha256', $setup)) && $expires > time();
    if (!$okPw || !$okCode) dp_login_failed(true);
}

function act_lead_setup_begin(array $in): array
{
    v_only($in, ['password', 'setupCode']);
    dp_lead_setup_auth($in);
    $secret = totp_new_secret();
    setting_set('lead_totp_pending', dp_encrypt($secret));
    return [
        'secret' => trim(chunk_split($secret, 4, ' ')),
        'uri' => totp_uri($secret, 'Leitung', 'Dienstplan Hebammen'),
    ];
}

function act_lead_setup_confirm(array $in): array
{
    v_only($in, ['password', 'setupCode', 'code']);
    $code = v_code6($in, 'code');
    dp_lead_setup_auth($in);
    $enc = setting('lead_totp_pending');
    $secret = $enc !== null ? dp_decrypt($enc) : null;
    $step = $secret !== null ? totp_verify($secret, $code) : null;
    if ($step === null) dp_login_failed(true);
    setting_set('lead_totp_secret', dp_encrypt($secret));
    setting_set('lead_totp_last_step', (string)$step);
    setting_set('lead_totp_pending', null);
    setting_set('lead_setup_hash', null);
    setting_set('lead_setup_expires', null);
    setting_set('lead_2fa', '1');
    dp_throttle_success();
    dp_session_create('lead');
    dp_audit('lead.2fa_setup', 'settings', 'lead_totp');
    return dp_session_payload();
}

function act_staff_public(array $in): array
{
    v_only($in, []);
    if (setting('login_mode', 'team') !== 'personal') throw new ApiError(403, 'Nicht verfügbar.');
    return ['staff' => dp_staff_rows(false)];
}

function act_logout(array $in): array
{
    v_only($in, []);
    dp_audit('logout', 'session');
    dp_session_destroy();
    return dp_session_payload();
}

function act_logout_all(array $in): array
{
    v_only($in, []);
    $n = (int)db_q('SELECT COUNT(*) FROM sessions')->fetchColumn();
    dp_audit('logout_all', 'session', null, null, ['sessions' => $n]);
    db_q('DELETE FROM sessions');
    dp_set_cookie('', 1);
    $GLOBALS['dp_current_session'] = null;
    return dp_session_payload();
}

function act_session_act_as(array $in): array
{
    v_only($in, ['staffId']);
    $s = dp_current_session();
    if ($s['kind'] === 'personal') throw new ApiError(403, 'Nicht erlaubt.');
    $sid = v_int($in, 'staffId', 1, PHP_INT_MAX, false);
    if ($sid !== null && !db_q('SELECT 1 FROM staff WHERE id = ? AND active = 1', [$sid])->fetchColumn()) {
        throw new ApiError(400, 'Ungültige Eingabe.', ['field' => 'staffId']);
    }
    db_q('UPDATE sessions SET acting_staff = ? WHERE id = ?', [$sid, $s['id']]);
    $s['acting_staff'] = $sid;
    $GLOBALS['dp_current_session'] = $s;
    return dp_session_payload();
}

function dp_staff_rows(bool $full): array
{
    $rows = db_q('SELECT * FROM staff WHERE active = 1 ORDER BY sort, last_name, first_name')->fetchAll();
    return array_map(function (array $r) use ($full) {
        $base = [
            'id' => (int)$r['id'],
            'name' => $r['name'],
            'firstName' => $r['first_name'],
            'photo' => dp_photo_url($r['photo']),
        ];
        if (!$full) return $base;
        return $base + [
            'lastName' => $r['last_name'],
            'scopeType' => $r['scope_type'],
            'scopeValue' => (float)$r['scope_value'],
            'vacationDays' => (float)$r['vacation_days'],
            'vacationCarry' => (float)$r['vacation_carry'],
            'rhythm' => $r['rhythm'],
            'rhythmAnchor' => $r['rhythm_anchor'],
            'maxNights' => $r['max_nights'] === null ? null : (int)$r['max_nights'],
            'note' => $r['note'],
        ];
    }, $rows);
}

function act_staff_list(array $in): array
{
    v_only($in, []);
    $rows = dp_staff_rows(true);
    $s = dp_current_session();
    if ($s['kind'] === 'lead') return ['staff' => $rows];
    // Team: Notiz/Umfang usw. nur für die eigene Person, sonst Name + Foto
    $own = $s['kind'] === 'personal' ? $s['staff_id'] : $s['acting_staff'];
    return ['staff' => array_map(fn($r) => $r['id'] === (int)$own ? $r
        : ['id' => $r['id'], 'name' => $r['name'], 'firstName' => $r['firstName'], 'photo' => $r['photo']], $rows)];
}

function act_holidays_list(array $in): array
{
    v_only($in, ['from', 'to']);
    $from = v_date($in, 'from');
    $to = v_date($in, 'to');
    if ($to < $from || (strtotime($to) - strtotime($from)) > 800 * 86400) throw new ApiError(400, 'Ungültige Eingabe.', ['field' => 'to']);
    dp_holidays_ensure_fallback();
    $rows = db_q('SELECT kind, region, start_date AS start, end_date AS "end", name FROM holidays
                  WHERE end_date >= ? AND start_date <= ? ORDER BY start_date, kind, region', [$from, $to])->fetchAll();
    return ['holidays' => $rows, 'source' => setting('holidays_source', 'none')];
}

/** Cron-Endpunkt: Backup + Ferien-Refresh, geschützt per Schlüssel im Header X-Cron-Key. */
function act_cron(array $in): array
{
    $key = $_SERVER['HTTP_X_CRON_KEY'] ?? '';
    $hash = setting('cron_key_hash');
    if (!is_string($key) || $key === '' || $hash === null || !hash_equals($hash, hash('sha256', $key))) {
        throw new ApiError(403, 'Anfrage abgelehnt.');
    }
    $file = dp_backup();
    $ok = dp_holidays_refresh();
    setting_set('last_daily', date('Y-m-d'));
    return ['backup' => basename($file), 'holidays' => $ok ? 'api' : 'fallback'];
}
