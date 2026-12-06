<?php
declare(strict_types=1);

// Session 3: Profile, Präferenzen, Tageswünsche, Schichttypen, Einstellungen, stummgeschaltete Hinweise, Verlauf.
// Muster wie überall: v_only + Feldprüfung, nur db_q, dp_audit(before/after), Antwort { before, after } für Rückgängig.
// Rechte: Team/persönlich nur für sich selbst ("eingetragen als" bzw. eigenes Konto), Leitung alles.

const DP_PREF_LEVELS = ['ja', 'manchmal', 'notfalls', 'nie'];
const DP_RULES_SOFT = ['wunsch_frei', 'wunsch_schicht', 'pref_notfalls', 'pref_manchmal', 'naechte_folge', 'soll', 'wochenende', 'rhythmus', 'grenze'];
const DP_RULES_ALL = ['abwesend', 'nie', 'doppelt', 'ruhezeit', 'besetzung', 'wunsch_frei', 'wunsch_schicht', 'pref_notfalls',
    'pref_manchmal', 'naechte_folge', 'soll', 'wochenende', 'rhythmus', 'grenze'];

function dp_is_lead(): bool
{
    return (dp_current_session()['kind'] ?? '') === 'lead';
}

/** Leitung: jede aktive Person. Sonst nur die eigene (persönlich) bzw. "eingetragen als" (Team). */
function dp_require_self_or_lead(int $staffId): void
{
    if (!db_q('SELECT 1 FROM staff WHERE id = ?', [$staffId])->fetchColumn()) v_fail('staffId');
    if (dp_is_lead()) return;
    $s = dp_current_session();
    $own = $s['kind'] === 'personal' ? $s['staff_id'] : $s['acting_staff'];
    if ($own === null) throw new ApiError(409, 'Bitte zuerst auswählen, wer du bist.');
    if ((int)$own !== $staffId) throw new ApiError(403, 'Nur für dich selbst möglich.');
}

// ------------------------------------------------------------------ Personen

function dp_staff_full(int $id): ?array
{
    $r = db_q('SELECT * FROM staff WHERE id = ?', [$id])->fetch();
    if (!$r) return null;
    return [
        'id' => (int)$r['id'],
        'name' => $r['name'],
        'firstName' => $r['first_name'],
        'lastName' => $r['last_name'],
        'photo' => dp_photo_url($r['photo']),
        'active' => (bool)$r['active'],
        'scopeType' => $r['scope_type'],
        'scopeValue' => (float)$r['scope_value'],
        'vacationDays' => (float)$r['vacation_days'],
        'vacationCarry' => (float)$r['vacation_carry'],
        'rhythm' => $r['rhythm'],
        'rhythmAnchor' => $r['rhythm_anchor'],
        'maxNights' => $r['max_nights'] === null ? null : (int)$r['max_nights'],
        'note' => $r['note'],
        'hasPassword' => $r['password_hash'] !== null,
        'mustChange' => (bool)$r['must_change'],
        'email' => (string)$r['email'],
    ];
}

function act_staff_all(array $in): array
{
    v_only($in, []);
    $ids = db_q('SELECT id FROM staff ORDER BY active DESC, sort, last_name, first_name')->fetchAll(PDO::FETCH_COLUMN);
    return ['staff' => array_map(fn($id) => dp_staff_full((int)$id), $ids)];
}

function act_staff_get(array $in): array
{
    v_only($in, ['id']);
    $id = v_int($in, 'id', 1, PHP_INT_MAX);
    dp_require_self_or_lead($id);
    return ['staff' => dp_staff_full($id)];
}

/** Felder → DB-Spalten. Team darf nur die eigene Notiz ändern. */
function act_staff_update(array $in): array
{
    $leadKeys = ['name', 'firstName', 'lastName', 'active', 'scopeType', 'scopeValue', 'vacationDays', 'vacationCarry', 'rhythm', 'rhythmAnchor', 'maxNights', 'email'];
    // photo/hasPassword dürfen mitkommen (Rückgängig schickt das ganze before-Objekt), werden aber ignoriert
    v_only($in, array_merge(['id', 'note', 'photo', 'hasPassword', 'mustChange'], $leadKeys));
    $id = v_int($in, 'id', 1, PHP_INT_MAX);
    dp_require_self_or_lead($id);
    if (!dp_is_lead()) {
        // Unveränderte Leitungsfelder sind erlaubt (Rückgängig schickt das ganze Profil), geänderte nicht
        $cur = dp_staff_full($id);
        foreach ($leadKeys as $k) {
            if (!array_key_exists($k, $in)) continue;
            if ($in[$k] != $cur[$k]) throw new ApiError(403, 'Nur die Leitung kann das ändern.');
            unset($in[$k]);
        }
    }
    $set = [];
    if (array_key_exists('name', $in)) $set['name'] = trim(v_str($in, 'name', 1, 80));
    if (array_key_exists('firstName', $in)) $set['first_name'] = trim(v_str($in, 'firstName', 0, 60));
    if (array_key_exists('lastName', $in)) $set['last_name'] = trim(v_str($in, 'lastName', 0, 60));
    if (array_key_exists('active', $in)) $set['active'] = v_bool($in, 'active') ? 1 : 0;
    if (array_key_exists('scopeType', $in)) $set['scope_type'] = v_enum($in, 'scopeType', ['percent', 'shifts']);
    if (array_key_exists('scopeValue', $in)) $set['scope_value'] = v_num($in, 'scopeValue', 0, 100);
    if (array_key_exists('vacationDays', $in)) $set['vacation_days'] = v_num($in, 'vacationDays', 0, 120);
    if (array_key_exists('vacationCarry', $in)) $set['vacation_carry'] = v_num($in, 'vacationCarry', -60, 120);
    if (array_key_exists('rhythm', $in)) {
        $r = v_str($in, 'rhythm', 0, 7, false);
        if ($r !== null && $r !== '' && !preg_match('/^([1-9]|1[0-4])\/([1-9]|1[0-4])$/', $r)) v_fail('rhythm');
        $set['rhythm'] = ($r === '' ? null : $r);
    }
    if (array_key_exists('rhythmAnchor', $in)) $set['rhythm_anchor'] = v_date($in, 'rhythmAnchor', false);
    if (array_key_exists('maxNights', $in)) $set['max_nights'] = v_int($in, 'maxNights', 1, 14, false);
    if (array_key_exists('email', $in)) {
        $mail = trim(v_str($in, 'email', 0, 120));
        if ($mail !== '' && !dp_mail_valid($mail)) v_fail('email');
        $set['email'] = $mail;
    }
    if (array_key_exists('note', $in)) $set['note'] = v_str($in, 'note', 0, 1000);
    if (isset($set['scope_type'], $set['scope_value']) && $set['scope_type'] === 'shifts' && $set['scope_value'] > 31) v_fail('scopeValue');
    if (!$set) v_fail('id');

    $before = dp_staff_full($id);
    $cols = implode(', ', array_map(fn($c) => "$c = ?", array_keys($set)));
    db_q("UPDATE staff SET $cols, updated_at = ? WHERE id = ?", [...array_values($set), time(), $id]);
    if (($set['active'] ?? 1) === 0) db_q('DELETE FROM sessions WHERE staff_id = ?', [$id]);
    $after = dp_staff_full($id);
    dp_audit('staff.update', 'staff', $id, $before, $after);
    return ['before' => $before, 'after' => $after];
}

function act_staff_create(array $in): array
{
    v_only($in, ['name']);
    $name = trim(v_str($in, 'name', 2, 80));
    $parts = preg_split('/\s+/', $name);
    $first = $parts[0];
    $last = count($parts) > 1 ? (string)end($parts) : '';
    $sort = (int)db_q('SELECT COALESCE(MAX(sort), 0) + 1 FROM staff')->fetchColumn();
    $now = time();
    db_q('INSERT INTO staff(name, first_name, last_name, vacation_days, sort, created_at, updated_at) VALUES(?,?,?,?,?,?,?)',
        [$name, $first, $last, (float)setting('vacation_default', '54'), $sort, $now, $now]);
    $id = (int)db()->lastInsertId();
    $after = dp_staff_full($id);
    dp_audit('staff.create', 'staff', $id, null, $after);
    return ['before' => null, 'after' => $after];
}

// ------------------------------------------------------------------ Fotos
// Hochgeladene Fotos liegen in data/photos/ (nie im Repo, nie im Webroot) und kommen per GET api/index.php?a=photo&f=…
// In der DB: "u:<datei>" = hochgeladen, sonst Dateiname aus public/team/ (Erstbestand).

const DP_PHOTO_FILE = '/^[1-9][0-9]{0,9}-[a-f0-9]{16}\.jpg$/';

function dp_photo_dir(): string { return dp_data_dir() . '/photos'; }

function dp_photo_url(?string $raw): ?string
{
    if ($raw === null || $raw === '') return null;
    return str_starts_with($raw, 'u:') ? 'api/index.php?a=photo&f=' . substr($raw, 2) : '/team/' . $raw;
}

/** GET api/index.php?a=photo&f=<datei> – ohne Sitzung (Fotos sind auch beim persönlichen Login vorab sichtbar). */
function dp_photo_serve(): void
{
    $f = $_GET['f'] ?? '';
    $path = dp_photo_dir() . '/' . (is_string($f) ? $f : '');
    if (!is_string($f) || !preg_match(DP_PHOTO_FILE, $f) || !is_file($path)) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Not found';
        return;
    }
    header('Content-Type: image/jpeg');
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: private, max-age=31536000, immutable');
    readfile($path);
}

/** Foto setzen: {id, data: JPEG als Base64} oder {id, photo: URL wie aus staff.get / null} (Rückgängig, Entfernen). */
function act_staff_photo(array $in): array
{
    v_only($in, ['id', 'data', 'photo']);
    $id = v_int($in, 'id', 1, PHP_INT_MAX);
    if (!db_q('SELECT 1 FROM staff WHERE id = ?', [$id])->fetchColumn()) v_fail('id');

    if (array_key_exists('data', $in)) {
        $bin = base64_decode(v_str($in, 'data', 100, 480000), true);
        if ($bin === false || strlen($bin) > 350000 || !str_starts_with($bin, "\xFF\xD8\xFF")) v_fail('data');
        $info = @getimagesizefromstring($bin);
        if (!$info || $info[2] !== IMAGETYPE_JPEG || $info[0] < 32 || $info[1] < 32 || $info[0] > 1200 || $info[1] > 1200) v_fail('data');
        $dir = dp_photo_dir();
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) throw new RuntimeException('Fotoordner fehlt');
        $file = $id . '-' . bin2hex(random_bytes(8)) . '.jpg';
        if (file_put_contents($dir . '/' . $file, $bin, LOCK_EX) !== strlen($bin)) throw new RuntimeException('Foto nicht gespeichert');
        $raw = 'u:' . $file;
    } elseif (array_key_exists('photo', $in)) {
        $url = v_str($in, 'photo', 1, 120, false);
        if ($url === null) $raw = null;
        elseif (preg_match('#^/team/([A-Za-z0-9._-]{1,80})$#', $url, $m) && !str_starts_with($m[1], '.')) $raw = $m[1];
        elseif (preg_match('#^api/index\.php\?a=photo&f=(.+)$#', $url, $m) && preg_match(DP_PHOTO_FILE, $m[1]) && is_file(dp_photo_dir() . '/' . $m[1])) $raw = 'u:' . $m[1];
        else v_fail('photo');
    } else {
        v_fail('data');
    }

    $before = dp_staff_full($id);
    db_q('UPDATE staff SET photo = ?, updated_at = ? WHERE id = ?', [$raw, time(), $id]);
    $after = dp_staff_full($id);
    dp_audit('staff.photo', 'staff', $id, ['photo' => $before['photo']], ['photo' => $after['photo']]);
    return ['before' => $before, 'after' => $after];
}

function act_staff_set_password(array $in): array
{
    v_only($in, ['staffId', 'password']);
    $id = v_int($in, 'staffId', 1, PHP_INT_MAX);
    $pw = v_str($in, 'password', dp_pw_min(), 200);
    if (!db_q('SELECT 1 FROM staff WHERE id = ?', [$id])->fetchColumn()) v_fail('staffId');
    db_q('UPDATE staff SET password_hash = ?, must_change = 1, updated_at = ? WHERE id = ?', [dp_hash_password($pw), time(), $id]);
    db_q('DELETE FROM sessions WHERE staff_id = ?', [$id]);
    dp_audit('staff.password', 'staff', $id);
    return ['ok' => true];
}

// ------------------------------------------------------------------ Präferenzen (Wochentag × Schicht)

function dp_prefs_of(int $staffId): array
{
    return array_map(fn($r) => ['weekday' => (int)$r['weekday'], 'shiftTypeId' => (int)$r['shift_type_id'], 'level' => $r['level']],
        db_q('SELECT weekday, shift_type_id, level FROM preferences WHERE staff_id = ? ORDER BY weekday, shift_type_id', [$staffId])->fetchAll());
}

function act_prefs_get(array $in): array
{
    v_only($in, ['staffId']);
    $id = v_int($in, 'staffId', 1, PHP_INT_MAX);
    dp_require_self_or_lead($id);
    return ['prefs' => dp_prefs_of($id)];
}

/** Setzt einzelne Zellen (level null = egal). before/after = dieselben Zellen vorher/nachher. */
function act_prefs_set(array $in): array
{
    v_only($in, ['staffId', 'cells']);
    $id = v_int($in, 'staffId', 1, PHP_INT_MAX);
    dp_require_self_or_lead($id);
    $cells = $in['cells'] ?? null;
    if (!is_array($cells) || !array_is_list($cells) || count($cells) < 1 || count($cells) > 7 * 30) v_fail('cells');
    $shiftIds = array_map('intval', db_q('SELECT id FROM shift_types')->fetchAll(PDO::FETCH_COLUMN));
    $clean = [];
    foreach ($cells as $c) {
        if (!is_array($c)) v_fail('cells');
        v_only($c, ['weekday', 'shiftTypeId', 'level']);
        $wd = v_int($c, 'weekday', 0, 6);
        $st = v_int($c, 'shiftTypeId', 1, PHP_INT_MAX);
        if (!in_array($st, $shiftIds, true)) v_fail('shiftTypeId');
        $clean["$wd:$st"] = ['weekday' => $wd, 'shiftTypeId' => $st, 'level' => v_enum($c, 'level', DP_PREF_LEVELS, false)];
    }
    $old = [];
    foreach (dp_prefs_of($id) as $p) $old["{$p['weekday']}:{$p['shiftTypeId']}"] = $p['level'];
    $before = [];
    db()->beginTransaction();
    try {
        foreach ($clean as $k => $c) {
            $before[] = ['weekday' => $c['weekday'], 'shiftTypeId' => $c['shiftTypeId'], 'level' => $old[$k] ?? null];
            if ($c['level'] === null) {
                db_q('DELETE FROM preferences WHERE staff_id = ? AND weekday = ? AND shift_type_id = ?', [$id, $c['weekday'], $c['shiftTypeId']]);
            } else {
                db_q('INSERT INTO preferences(staff_id, weekday, shift_type_id, level) VALUES(?,?,?,?)
                      ON CONFLICT(staff_id, weekday, shift_type_id) DO UPDATE SET level = excluded.level',
                    [$id, $c['weekday'], $c['shiftTypeId'], $c['level']]);
            }
        }
        db()->commit();
    } catch (Throwable $e) {
        db()->rollBack();
        throw $e;
    }
    $after = array_values($clean);
    dp_audit('prefs.set', 'staff', $id, ['staffId' => $id, 'cells' => $before], ['staffId' => $id, 'cells' => $after]);
    return ['before' => $before, 'after' => $after];
}

// ------------------------------------------------------------------ Grenzen ("nur x … im Monat / am Stück")

const DP_LIMIT_COMBOS = ['row:night', 'row:any', 'row:shift', 'month:night', 'month:any', 'month:weekend', 'month:shift'];

function dp_limit_row(array $r): array
{
    return [
        'id' => (int)$r['id'],
        'staffId' => $r['staff_id'] === null ? null : (int)$r['staff_id'],
        'kind' => $r['kind'], 'target' => $r['target'],
        'shiftTypeId' => $r['shift_type_id'] === null ? null : (int)$r['shift_type_id'],
        'max' => (int)$r['max_count'],
    ];
}

/** Wer legt die Regeln fest: jede Person selbst (Standard) oder die Leitung für das ganze Team. Es gilt immer nur eine Quelle. */
function dp_limits_mode(): string
{
    return setting('limits_mode', 'person') === 'team' ? 'team' : 'person';
}

/** Grenzen einer Person bzw. (staffId null) die für das ganze Team, plus der Modus. */
function act_limits_list(array $in): array
{
    v_only($in, ['staffId']);
    $id = v_int($in, 'staffId', 1, PHP_INT_MAX, false);
    if ($id === null) {
        $rows = db_q('SELECT * FROM limits WHERE staff_id IS NULL ORDER BY id')->fetchAll();
    } else {
        dp_require_self_or_lead($id);
        $rows = db_q('SELECT * FROM limits WHERE staff_id = ? ORDER BY id', [$id])->fetchAll();
    }
    return ['mode' => dp_limits_mode(), 'limits' => array_map('dp_limit_row', $rows)];
}

/** Setzt eine Grenze (max null = entfernen). staffId null = für alle (nur Leitung). before/after = {max} für Rückgängig. */
function act_limits_set(array $in): array
{
    v_only($in, ['staffId', 'kind', 'target', 'shiftTypeId', 'max']);
    $id = v_int($in, 'staffId', 1, PHP_INT_MAX, false);
    if ($id === null) {
        if (!dp_is_lead()) throw new ApiError(403, 'Nur die Dienstplanleitung darf Grenzen für alle setzen.');
    } else {
        dp_require_self_or_lead($id);
        if (dp_limits_mode() === 'team') throw new ApiError(409, 'Die Regeln legt gerade die Dienstplanleitung für das ganze Team fest.');
    }
    $kind = v_enum($in, 'kind', ['row', 'month']);
    $target = v_enum($in, 'target', ['night', 'any', 'weekend', 'shift']);
    if (!in_array("$kind:$target", DP_LIMIT_COMBOS, true)) v_fail('target');
    $shift = v_int($in, 'shiftTypeId', 1, PHP_INT_MAX, false);
    if ($target === 'shift') {
        if ($shift === null || !db_q('SELECT 1 FROM shift_types WHERE id = ?', [$shift])->fetchColumn()) v_fail('shiftTypeId');
    } else {
        $shift = null;
    }
    $max = v_int($in, 'max', 0, 31, false);
    $old = db_q('SELECT * FROM limits WHERE COALESCE(staff_id, 0) = CAST(? AS INTEGER) AND kind = ? AND target = ? AND COALESCE(shift_type_id, 0) = CAST(? AS INTEGER)',
        [$id ?? 0, $kind, $target, $shift ?? 0])->fetch();
    $before = ['max' => $old ? (int)$old['max_count'] : null];
    if ($max === null) {
        if ($old) db_q('DELETE FROM limits WHERE id = ?', [$old['id']]);
    } elseif ($old) {
        db_q('UPDATE limits SET max_count = ? WHERE id = ?', [$max, $old['id']]);
    } else {
        db_q('INSERT INTO limits(staff_id, kind, target, shift_type_id, max_count, created_at) VALUES(?,?,?,?,?,?)', [$id, $kind, $target, $shift, $max, time()]);
    }
    $after = ['max' => $max];
    $key = ['staffId' => $id, 'kind' => $kind, 'target' => $target, 'shiftTypeId' => $shift];
    dp_audit('limits.set', 'limit', $id ?? 'all', $key + $before, $key + $after);
    return ['before' => $before, 'after' => $after];
}

// ------------------------------------------------------------------ Tageswünsche

function dp_wish_row(array $r): array
{
    return [
        'id' => (int)$r['id'],
        'staffId' => (int)$r['staff_id'],
        'date' => $r['date'],
        'kind' => $r['kind'],
        'shiftTypeId' => $r['shift_type_id'] === null ? null : (int)$r['shift_type_id'],
        'note' => $r['note'],
    ];
}

function act_wishes_list(array $in): array
{
    v_only($in, ['from', 'to', 'staffId']);
    $from = v_date($in, 'from');
    $to = v_date($in, 'to');
    if ($to < $from || (strtotime($to) - strtotime($from)) > 800 * 86400) v_fail('to');
    $sid = v_int($in, 'staffId', 1, PHP_INT_MAX, false);
    if (!dp_is_lead()) {
        // Team sieht nur eigene Wünsche
        $s = dp_current_session();
        $own = $s['kind'] === 'personal' ? $s['staff_id'] : $s['acting_staff'];
        if ($own === null) return ['wishes' => []];
        if ($sid !== null && $sid !== (int)$own) throw new ApiError(403, 'Nur für dich selbst möglich.');
        $sid = (int)$own;
    }
    $sql = 'SELECT * FROM wishes WHERE date BETWEEN ? AND ?' . ($sid !== null ? ' AND staff_id = ?' : '') . ' ORDER BY date';
    $rows = db_q($sql, $sid !== null ? [$from, $to, $sid] : [$from, $to])->fetchAll();
    return ['wishes' => array_map('dp_wish_row', $rows)];
}

/** Ein Wunsch je Person und Tag: vorhandener Wunsch am Tag wird ersetzt (before). */
function act_wishes_save(array $in): array
{
    v_only($in, ['id', 'staffId', 'date', 'kind', 'shiftTypeId', 'note']);
    $id = v_int($in, 'id', 1, PHP_INT_MAX, false);
    $staffId = v_int($in, 'staffId', 1, PHP_INT_MAX);
    $date = v_date($in, 'date');
    $kind = v_enum($in, 'kind', ['frei', 'schicht']);
    $shift = v_int($in, 'shiftTypeId', 1, PHP_INT_MAX, false);
    $note = v_str($in, 'note', 0, 200, false) ?? '';
    dp_require_self_or_lead($staffId);
    if ($kind === 'schicht') {
        if ($shift === null || !db_q('SELECT 1 FROM shift_types WHERE id = ?', [$shift])->fetchColumn()) v_fail('shiftTypeId');
    } else {
        $shift = null;
    }
    if ($id !== null) {
        $other = db_q('SELECT staff_id FROM wishes WHERE id = ?', [$id])->fetchColumn();
        if ($other !== false && (int)$other !== $staffId) throw new ApiError(403, 'Nur für dich selbst möglich.');
    }
    $old = db_q('SELECT * FROM wishes WHERE staff_id = ? AND date = ?', [$staffId, $date])->fetch();
    $before = $old ? dp_wish_row($old) : null;
    $now = time();
    db()->beginTransaction();
    try {
        if ($old && ($id === null || (int)$old['id'] !== $id)) db_q('DELETE FROM wishes WHERE id = ?', [$old['id']]);
        if ($id !== null && db_q('SELECT 1 FROM wishes WHERE id = ?', [$id])->fetchColumn()) {
            db_q('UPDATE wishes SET date = ?, kind = ?, shift_type_id = ?, note = ?, updated_at = ? WHERE id = ?', [$date, $kind, $shift, $note, $now, $id]);
        } else {
            db_q('INSERT INTO wishes(id, staff_id, date, kind, shift_type_id, note, created_at, updated_at) VALUES(?,?,?,?,?,?,?,?)',
                [$id, $staffId, $date, $kind, $shift, $note, $now, $now]);
            $id = (int)db()->lastInsertId();
        }
        db()->commit();
    } catch (Throwable $e) {
        db()->rollBack();
        throw $e;
    }
    $after = dp_wish_row(db_q('SELECT * FROM wishes WHERE id = ?', [$id])->fetch());
    dp_audit($before ? 'wish.update' : 'wish.create', 'wish', $id, $before, $after);
    return ['before' => $before, 'after' => $after];
}

function act_wishes_delete(array $in): array
{
    v_only($in, ['id']);
    $id = v_int($in, 'id', 1, PHP_INT_MAX);
    $r = db_q('SELECT * FROM wishes WHERE id = ?', [$id])->fetch();
    if (!$r) throw new ApiError(404, 'Wunsch nicht gefunden.');
    dp_require_self_or_lead((int)$r['staff_id']);
    $before = dp_wish_row($r);
    db_q('DELETE FROM wishes WHERE id = ?', [$id]);
    dp_audit('wish.delete', 'wish', $id, $before, null);
    return ['before' => $before, 'after' => null];
}

// ------------------------------------------------------------------ Schichttypen

function dp_shift_row(array $r): array
{
    return [
        'id' => (int)$r['id'],
        'code' => $r['code'],
        'name' => $r['name'],
        'start' => $r['start_time'],
        'end' => $r['end_time'],
        'restRelevant' => (bool)$r['rest_relevant'],
        'staffing' => array_map('intval', json_decode($r['staffing'], true) ?: [0, 0, 0, 0, 0, 0, 0]),
        'color' => $r['color'],
        'sort' => (int)$r['sort'],
        'active' => (bool)$r['active'],
    ];
}

function act_shifts_list(array $in): array
{
    v_only($in, []);
    $rows = db_q('SELECT * FROM shift_types' . (dp_is_lead() ? '' : ' WHERE active = 1') . ' ORDER BY active DESC, sort, id')->fetchAll();
    return ['shifts' => array_map('dp_shift_row', $rows)];
}

function act_shifts_save(array $in): array
{
    v_only($in, ['id', 'code', 'name', 'start', 'end', 'restRelevant', 'staffing', 'color', 'sort', 'active']);
    $id = v_int($in, 'id', 1, PHP_INT_MAX, false);
    $code = v_str($in, 'code', 1, 3);
    if (!preg_match('/^[A-Za-zÄÖÜäöü0-9]{1,3}$/u', $code)) v_fail('code');
    $name = trim(v_str($in, 'name', 1, 30));
    $start = v_time($in, 'start');
    $end = v_time($in, 'end');
    $rest = v_bool($in, 'restRelevant');
    $staffing = $in['staffing'] ?? null;
    if (!is_array($staffing) || !array_is_list($staffing) || count($staffing) !== 7) v_fail('staffing');
    foreach ($staffing as $n) if (!is_int($n) || $n < 0 || $n > 20) v_fail('staffing');
    $color = v_str($in, 'color', 7, 7);
    if (!preg_match('/^#[0-9A-Fa-f]{6}$/', $color)) v_fail('color');
    $sort = v_int($in, 'sort', 0, 1000, false) ?? (int)db_q('SELECT COALESCE(MAX(sort), 0) + 1 FROM shift_types')->fetchColumn();
    $active = v_bool($in, 'active', false) ?? true;

    $old = $id !== null ? db_q('SELECT * FROM shift_types WHERE id = ?', [$id])->fetch() : false;
    $before = $old ? dp_shift_row($old) : null;
    $vals = [strtoupper($code), $name, $start, $end, $rest ? 1 : 0, json_encode($staffing), strtoupper($color), $sort, $active ? 1 : 0];
    if ($old) {
        db_q('UPDATE shift_types SET code = ?, name = ?, start_time = ?, end_time = ?, rest_relevant = ?, staffing = ?, color = ?, sort = ?, active = ? WHERE id = ?', [...$vals, $id]);
    } else {
        db_q('INSERT INTO shift_types(id, code, name, start_time, end_time, rest_relevant, staffing, color, sort, active) VALUES(?,?,?,?,?,?,?,?,?,?)', [$id, ...$vals]);
        $id = (int)db()->lastInsertId();
    }
    $after = dp_shift_row(db_q('SELECT * FROM shift_types WHERE id = ?', [$id])->fetch());
    dp_audit($before ? 'shift.update' : 'shift.create', 'shift_type', $id, $before, $after);
    return ['before' => $before, 'after' => $after];
}

// ------------------------------------------------------------------ Einstellungen

function dp_rule_weights(): array
{
    $w = json_decode((string)setting('rule_weights', '{}'), true) ?: [];
    $out = [];
    foreach (DP_RULES_SOFT as $r) $out[$r] = isset($w[$r]) ? (int)$w[$r] : 2;
    return $out;
}

function dp_settings_payload(): array
{
    return [
        'weeklyHours' => (float)setting('weekly_hours', '38.5'),
        'vacationCounting' => setting('vacation_counting', 'mo_fr'),
        'vacationDefault' => (float)setting('vacation_default', '54'),
        'maxNightsDefault' => (int)setting('max_nights_default', '4'),
        'loginMode' => setting('login_mode', 'team'),
        'passwordMin' => dp_pw_min(),
        'pwDelivery' => setting('pw_delivery', 'print'),
        'pwMail' => (string)setting('pw_mail', ''),
        'leadTwofa' => dp_lead_2fa_on() && setting('lead_totp_secret') !== null,
        'ruleWeights' => dp_rule_weights(),
        'limitsMode' => dp_limits_mode(),
        'staffWithoutPassword' => (int)db_q('SELECT COUNT(*) FROM staff WHERE active = 1 AND password_hash IS NULL')->fetchColumn(),
    ];
}

function act_settings_get(array $in): array
{
    v_only($in, []);
    return ['settings' => dp_settings_payload()];
}

/** Ein Schlüssel je Aufruf → Rückgängig = settings.set(key, before). */
function act_settings_set(array $in): array
{
    v_only($in, ['key', 'value']);
    $key = v_enum($in, 'key', ['weeklyHours', 'vacationCounting', 'vacationDefault', 'maxNightsDefault', 'loginMode', 'ruleWeights', 'passwordMin', 'pwDelivery', 'pwMail', 'limitsMode']);
    $before = dp_settings_payload()[$key];
    switch ($key) {
        case 'weeklyHours': setting_set('weekly_hours', (string)v_num($in, 'value', 1, 60)); break;
        case 'vacationCounting': setting_set('vacation_counting', v_enum($in, 'value', ['mo_fr', 'mo_sa', 'kalender'])); break;
        case 'vacationDefault': setting_set('vacation_default', (string)v_num($in, 'value', 0, 120)); break;
        case 'maxNightsDefault': setting_set('max_nights_default', (string)v_int($in, 'value', 1, 14)); break;
        case 'loginMode':
            $mode = v_enum($in, 'value', ['team', 'personal']);
            setting_set('login_mode', $mode);
            // Moduswechsel: Anmeldungen der alten Art dürfen nicht weiterlaufen
            if ($mode !== $before) db_q("DELETE FROM sessions WHERE kind <> 'lead'");
            break;
        case 'passwordMin': setting_set('password_min', (string)v_int($in, 'value', DP_PW_MIN_FLOOR, 64)); break;
        case 'limitsMode': setting_set('limits_mode', v_enum($in, 'value', ['person', 'team'])); break;
        case 'pwDelivery': setting_set('pw_delivery', v_enum($in, 'value', ['mail', 'print'])); break;
        case 'pwMail':
            $m = trim(v_str($in, 'value', 0, 120));
            if ($m !== '' && !dp_mail_valid($m)) v_fail('value');
            setting_set('pw_mail', $m);
            break;
        case 'ruleWeights':
            $w = $in['value'] ?? null;
            if (!is_array($w) || array_is_list($w)) v_fail('value');
            v_only($w, DP_RULES_SOFT);
            $cur = dp_rule_weights();
            foreach ($w as $r => $_) $cur[$r] = v_int($w, $r, 0, 3);
            setting_set('rule_weights', json_encode($cur));
            break;
    }
    $after = dp_settings_payload()[$key];
    dp_audit('settings.set', 'settings', $key, $before, $after);
    return ['before' => $before, 'after' => $after, 'settings' => dp_settings_payload()];
}

function act_settings_team_password(array $in): array
{
    v_only($in, ['password']);
    $pw = v_str($in, 'password', dp_pw_min(), 200);
    if (dp_verify_password($pw, setting('lead_password_hash'))) throw new ApiError(400, 'Muss sich vom Leitungs-Passwort unterscheiden.', ['field' => 'password']);
    setting_set('team_password_hash', dp_hash_password($pw));
    // Geteiltes Passwort geändert → alle Team-Geräte neu anmelden
    db_q("DELETE FROM sessions WHERE kind = 'team'");
    dp_audit('settings.team_password', 'settings', 'team_password');
    return ['ok' => true];
}

function act_settings_lead_password(array $in): array
{
    v_only($in, ['current', 'password']);
    $cur = v_str($in, 'current', 1, 200);
    $pw = v_str($in, 'password', dp_pw_min(), 200);
    dp_throttle_check(true);
    if (!dp_verify_password($cur, setting('lead_password_hash'))) dp_login_failed(true);
    if (dp_verify_password($pw, setting('team_password_hash'))) throw new ApiError(400, 'Muss sich vom Team-Passwort unterscheiden.', ['field' => 'password']);
    setting_set('lead_password_hash', dp_hash_password($pw));
    $sid = dp_current_session()['id'];
    db_q("DELETE FROM sessions WHERE kind = 'lead' AND id <> ?", [$sid]);
    dp_audit('settings.lead_password', 'settings', 'lead_password');
    return ['ok' => true];
}

// ------------------------------------------------------------------ Stummgeschaltete Hinweise

function dp_mute_row(array $r): array
{
    return [
        'id' => (int)$r['id'],
        'rule' => $r['rule'],
        'scope' => $r['scope'],
        'staffId' => $r['staff_id'] === null ? null : (int)$r['staff_id'],
        'date' => $r['date'],
        'shiftTypeId' => $r['shift_type_id'] === null ? null : (int)$r['shift_type_id'],
    ];
}

function act_mutes_list(array $in): array
{
    v_only($in, []);
    return ['mutes' => array_map('dp_mute_row', db_q('SELECT * FROM rule_mutes ORDER BY created_at DESC, id DESC')->fetchAll())];
}

function act_mutes_save(array $in): array
{
    v_only($in, ['id', 'rule', 'scope', 'staffId', 'date', 'shiftTypeId']);
    $id = v_int($in, 'id', 1, PHP_INT_MAX, false);
    $rule = v_enum($in, 'rule', DP_RULES_ALL);
    $scope = v_enum($in, 'scope', ['all', 'staff', 'cell']);
    $staff = v_int($in, 'staffId', 1, PHP_INT_MAX, false);
    $date = v_date($in, 'date', false);
    $shift = v_int($in, 'shiftTypeId', 1, PHP_INT_MAX, false);
    if ($scope === 'all') { $staff = null; $date = null; $shift = null; }
    if ($scope === 'staff') { if ($staff === null) v_fail('staffId'); $date = null; $shift = null; }
    // Zelle: Person + Tag; nur Besetzung hängt an keiner Person (Tag + Schicht)
    if ($scope === 'cell' && ($date === null || ($staff === null && ($rule !== 'besetzung' || $shift === null)))) v_fail('date');
    if ($id !== null && db_q('SELECT 1 FROM rule_mutes WHERE id = ?', [$id])->fetchColumn()) v_fail('id');
    if ($staff !== null && !db_q('SELECT 1 FROM staff WHERE id = ?', [$staff])->fetchColumn()) v_fail('staffId');
    if ($shift !== null && !db_q('SELECT 1 FROM shift_types WHERE id = ?', [$shift])->fetchColumn()) v_fail('shiftTypeId');
    db_q('INSERT INTO rule_mutes(id, rule, scope, staff_id, date, shift_type_id, created_at) VALUES(?,?,?,?,?,?,?)',
        [$id, $rule, $scope, $staff, $date, $shift, time()]);
    $id = (int)db()->lastInsertId();
    $after = dp_mute_row(db_q('SELECT * FROM rule_mutes WHERE id = ?', [$id])->fetch());
    dp_audit('mute.create', 'rule_mute', $id, null, $after);
    return ['before' => null, 'after' => $after];
}

function act_mutes_delete(array $in): array
{
    v_only($in, ['id']);
    $id = v_int($in, 'id', 1, PHP_INT_MAX);
    $r = db_q('SELECT * FROM rule_mutes WHERE id = ?', [$id])->fetch();
    if (!$r) throw new ApiError(404, 'Nicht gefunden.');
    $before = dp_mute_row($r);
    db_q('DELETE FROM rule_mutes WHERE id = ?', [$id]);
    dp_audit('mute.delete', 'rule_mute', $id, $before, null);
    return ['before' => $before, 'after' => null];
}

// ------------------------------------------------------------------ Verlauf (Audit)

function act_audit_list(array $in): array
{
    v_only($in, ['staffId', 'month', 'beforeId']);
    $sid = v_int($in, 'staffId', 1, PHP_INT_MAX, false);
    $month = v_str($in, 'month', 7, 7, false);
    if ($month !== null && !preg_match('/^(20\d\d)-(0[1-9]|1[0-2])$/', $month)) v_fail('month');
    $beforeId = v_int($in, 'beforeId', 1, PHP_INT_MAX, false);
    $where = [];
    $p = [];
    if ($sid !== null) {
        $where[] = "(actor_staff = ? OR (entity = 'staff' AND entity_id = ?) OR json_extract(after_json, '$.staffId') = ? OR json_extract(before_json, '$.staffId') = ?)";
        array_push($p, $sid, (string)$sid, $sid, $sid);
    }
    if ($month !== null) {
        $start = strtotime("$month-01 00:00:00");
        $where[] = 'ts >= ? AND ts < ?';
        array_push($p, $start, strtotime('+1 month', $start));
    }
    if ($beforeId !== null) { $where[] = 'id < ?'; $p[] = $beforeId; }
    $sql = 'SELECT * FROM audit' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY id DESC LIMIT 61';
    $rows = db_q($sql, $p)->fetchAll();
    $more = count($rows) > 60;
    $rows = array_slice($rows, 0, 60);
    $dec = fn($j) => $j === null ? null : json_decode($j, true);
    return [
        'entries' => array_map(fn($r) => [
            'id' => (int)$r['id'],
            'ts' => (int)$r['ts'],
            'actorKind' => $r['actor_kind'],
            'actorStaff' => $r['actor_staff'] === null ? null : (int)$r['actor_staff'],
            'device' => $r['device'],
            'action' => $r['action'],
            'entity' => $r['entity'],
            'entityId' => $r['entity_id'],
            'before' => $dec($r['before_json']),
            'after' => $dec($r['after_json']),
        ], $rows),
        'more' => $more,
    ];
}
