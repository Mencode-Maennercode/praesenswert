<?php
declare(strict_types=1);

// Session 4: Planung – Monatsdaten für Regel-Engine/Solver, Szenarien, Planzellen, Freigabe.
// Der Solver läuft im Browser der Leitung (Web Worker); der Server speichert nur, prüft Eingaben und protokolliert.
// Rückgängig-Muster wie überall: before/after; Planzellen über plan.setCells, Szenarien über scenarios.save/delete.

const DP_MAX_SCENARIOS_PER_MONTH = 40;
const DP_MAX_CELLS = 2500;

function v_month(array $in, string $key): string
{
    $m = v_str($in, $key, 7, 7);
    if (!preg_match('/^(20\d\d)-(0[1-9]|1[0-2])$/', $m)) v_fail($key);
    return $m;
}

function dp_month_bounds(string $month): array
{
    $first = "$month-01";
    return [$first, date('Y-m-t', strtotime($first))];
}

function dp_scenario_row(array $r): array
{
    return [
        'id' => (int)$r['id'],
        'month' => $r['month'],
        'name' => $r['name'],
        'parentId' => $r['parent_id'] === null ? null : (int)$r['parent_id'],
        'origin' => $r['origin'],
        'released' => (bool)$r['released'],
        'releasedAt' => $r['released_at'] === null ? null : (int)$r['released_at'],
        'createdAt' => (int)$r['created_at'],
        'updatedAt' => (int)$r['updated_at'],
        'count' => (int)db_q('SELECT COUNT(*) FROM assignments WHERE scenario_id = ?', [$r['id']])->fetchColumn(),
    ];
}

function dp_scenario(int $id): ?array
{
    $r = db_q('SELECT * FROM scenarios WHERE id = ?', [$id])->fetch();
    return $r ? dp_scenario_row($r) : null;
}

/** Zuteilungen als kompakte Tripel [staffId, Datum, shiftTypeId]. */
function dp_assignments(int $scenarioId): array
{
    return array_map(fn($r) => [(int)$r['staff_id'], $r['date'], (int)$r['shift_type_id']],
        db_q('SELECT staff_id, date, shift_type_id FROM assignments WHERE scenario_id = ? ORDER BY date, staff_id', [$scenarioId])->fetchAll());
}

/** Szenario inkl. Zuteilungen + Kinder (für Löschen/Wiederherstellen). */
function dp_scenario_full(int $id): ?array
{
    $s = dp_scenario($id);
    if (!$s) return null;
    $s['assignments'] = dp_assignments($id);
    $s['children'] = array_map('intval', db_q('SELECT id FROM scenarios WHERE parent_id = ?', [$id])->fetchAll(PDO::FETCH_COLUMN));
    return $s;
}

/** Prüft eine Liste von Zellen [staffId, Datum, shiftTypeId|null] gegen den Monat. */
function dp_clean_cells(mixed $cells, string $month, bool $allowNull): array
{
    if (!is_array($cells) || !array_is_list($cells) || count($cells) > DP_MAX_CELLS) v_fail('cells');
    $staffIds = array_flip(array_map('intval', db_q('SELECT id FROM staff')->fetchAll(PDO::FETCH_COLUMN)));
    $shiftIds = array_flip(array_map('intval', db_q('SELECT id FROM shift_types')->fetchAll(PDO::FETCH_COLUMN)));
    $out = [];
    foreach ($cells as $c) {
        if (!is_array($c) || !array_is_list($c) || count($c) !== 3) v_fail('cells');
        [$sid, $date, $shift] = $c;
        if (!is_int($sid) || !isset($staffIds[$sid])) v_fail('cells');
        if (!is_string($date) || v_date(['d' => $date], 'd') === null || substr($date, 0, 7) !== $month) v_fail('cells');
        if ($shift === null) {
            if (!$allowNull) v_fail('cells');
        } elseif (!is_int($shift) || !isset($shiftIds[$shift])) {
            v_fail('cells');
        }
        $out["$sid|$date"] = [$sid, $date, $shift]; // letzter Eintrag je Person+Tag gewinnt
    }
    return array_values($out);
}

function dp_write_cells(int $scenarioId, array $cells): void
{
    foreach ($cells as [$sid, $date, $shift]) {
        if ($shift === null) {
            db_q('DELETE FROM assignments WHERE scenario_id = ? AND staff_id = ? AND date = ?', [$scenarioId, $sid, $date]);
        } else {
            db_q('INSERT INTO assignments(scenario_id, staff_id, date, shift_type_id) VALUES(?,?,?,?)
                  ON CONFLICT(scenario_id, staff_id, date) DO UPDATE SET shift_type_id = excluded.shift_type_id',
                [$scenarioId, $sid, $date, $shift]);
        }
    }
}

function dp_tx(callable $fn): mixed
{
    db()->beginTransaction();
    try {
        $r = $fn();
        db()->commit();
        return $r;
    } catch (Throwable $e) {
        db()->rollBack();
        throw $e;
    }
}

// ------------------------------------------------------------------ Monatsdaten

/** Alles, was Regel-Engine, Solver und Planen-Ansicht für einen Monat brauchen (nur Leitung). */
function act_plan_data(array $in): array
{
    v_only($in, ['month']);
    $month = v_month($in, 'month');
    [$first, $last] = dp_month_bounds($month);
    $year = substr($month, 0, 4);
    $from = min("$year-01-01", date('Y-m-d', strtotime("$first -7 days")));
    $to = max("$year-12-31", $last);

    $staff = array_map(fn($id) => dp_staff_full((int)$id),
        db_q('SELECT id FROM staff WHERE active = 1 ORDER BY sort, last_name, first_name')->fetchAll(PDO::FETCH_COLUMN));
    $prefs = array_map(fn($r) => [(int)$r['staff_id'], (int)$r['weekday'], (int)$r['shift_type_id'], $r['level']],
        db_q('SELECT p.* FROM preferences p JOIN staff s ON s.id = p.staff_id WHERE s.active = 1')->fetchAll());
    $absences = array_map('dp_absence_row', db_q('SELECT a.* FROM absences a JOIN staff s ON s.id = a.staff_id
        WHERE s.active = 1 AND a.end_date >= ? AND a.start_date <= ? ORDER BY a.start_date', [$from, $to])->fetchAll());
    $wishes = array_map('dp_wish_row', db_q('SELECT * FROM wishes WHERE date BETWEEN ? AND ?', [$first, $last])->fetchAll());
    dp_holidays_ensure_fallback();
    $holidays = db_q("SELECT kind, region, start_date AS start, end_date AS \"end\", name FROM holidays
        WHERE end_date >= ? AND start_date <= ? AND (kind = 'public' OR region = 'NW') ORDER BY start_date", ["$year-01-01", $to])->fetchAll();

    // Letzte 7 Tage des Vormonats aus dem freigegebenen Plan (Ruhezeit, Nächte am Stück über die Monatsgrenze)
    $prevMonth = date('Y-m', strtotime("$first -1 day"));
    $prevRel = db_q('SELECT id FROM scenarios WHERE month = ? AND released = 1', [$prevMonth])->fetchColumn();
    $prev = $prevRel === false ? [] : array_map(fn($r) => [(int)$r['staff_id'], $r['date'], (int)$r['shift_type_id']],
        db_q('SELECT staff_id, date, shift_type_id FROM assignments WHERE scenario_id = ? AND date >= ?',
            [$prevRel, date('Y-m-d', strtotime("$first -7 days"))])->fetchAll());

    return [
        'month' => $month,
        'staff' => $staff,
        'shifts' => array_map('dp_shift_row', db_q('SELECT * FROM shift_types WHERE active = 1 ORDER BY sort, id')->fetchAll()),
        'prefs' => $prefs,
        'limits' => array_map(fn($r) => [$r['staff_id'] === null ? null : (int)$r['staff_id'], $r['kind'], $r['target'], $r['shift_type_id'] === null ? null : (int)$r['shift_type_id'], (int)$r['max_count']],
            db_q(dp_limits_mode() === 'team' ? 'SELECT * FROM limits WHERE staff_id IS NULL' : 'SELECT * FROM limits WHERE staff_id IS NOT NULL')->fetchAll()),
        'absences' => $absences,
        'wishes' => $wishes,
        'holidays' => $holidays,
        'mutes' => array_map('dp_mute_row', db_q('SELECT * FROM rule_mutes')->fetchAll()),
        'settings' => array_intersect_key(dp_settings_payload(), array_flip(['weeklyHours', 'vacationCounting', 'maxNightsDefault', 'ruleWeights'])),
        'prev' => $prev,
        'prevReleased' => $prevRel !== false,
        'scenarios' => dp_scenarios_of($month),
    ];
}

function dp_scenarios_of(string $month): array
{
    return array_map('dp_scenario_row', db_q('SELECT * FROM scenarios WHERE month = ? ORDER BY created_at, id', [$month])->fetchAll());
}

// ------------------------------------------------------------------ Szenarien

function act_scenarios_list(array $in): array
{
    v_only($in, ['month']);
    return ['scenarios' => dp_scenarios_of(v_month($in, 'month'))];
}

function act_scenarios_get(array $in): array
{
    v_only($in, ['id']);
    $id = v_int($in, 'id', 1, PHP_INT_MAX);
    $s = dp_scenario($id);
    if (!$s) throw new ApiError(404, 'Szenario nicht gefunden.');
    $s['assignments'] = dp_assignments($id);
    return ['scenario' => $s];
}

/**
 * Anlegen (ohne id oder mit freier id = Wiederherstellen) oder Umbenennen (bestehende id).
 * origin 'kopie' ohne assignments kopiert die Zuteilungen des Eltern-Szenarios serverseitig.
 */
function act_scenarios_save(array $in): array
{
    // Felder aus dem kompletten before-Objekt (Rückgängig) sind erlaubt, werden aber nur beim Anlegen genutzt
    v_only($in, ['id', 'month', 'name', 'parentId', 'origin', 'assignments', 'children', 'released', 'releasedAt', 'createdAt', 'updatedAt', 'count']);
    $id = v_int($in, 'id', 1, PHP_INT_MAX, false);
    $name = trim(v_str($in, 'name', 1, 40));
    $existing = $id !== null ? dp_scenario($id) : null;

    if ($existing) {
        $before = $existing;
        db_q('UPDATE scenarios SET name = ?, updated_at = ? WHERE id = ?', [$name, time(), $id]);
        $after = dp_scenario($id);
        dp_audit('scenario.rename', 'scenario', $id, $before, $after);
        return ['before' => $before, 'after' => $after];
    }

    $month = v_month($in, 'month');
    $origin = v_enum($in, 'origin', ['leer', 'solver', 'kopie']);
    $parent = v_int($in, 'parentId', 1, PHP_INT_MAX, false);
    if ($parent !== null) {
        $p = dp_scenario($parent);
        if (!$p || $p['month'] !== $month) v_fail('parentId');
    }
    if ($origin === 'kopie' && $parent === null) v_fail('parentId');
    $cells = array_key_exists('assignments', $in) && $in['assignments'] !== null ? dp_clean_cells($in['assignments'], $month, false) : null;
    $children = $in['children'] ?? [];
    if (!is_array($children) || !array_is_list($children) || count($children) > DP_MAX_SCENARIOS_PER_MONTH) v_fail('children');
    foreach ($children as $c) if (!is_int($c) || $c < 1) v_fail('children');
    if ((int)db_q('SELECT COUNT(*) FROM scenarios WHERE month = ?', [$month])->fetchColumn() >= DP_MAX_SCENARIOS_PER_MONTH) {
        throw new ApiError(409, 'Zu viele Szenarien in diesem Monat. Bitte alte löschen.');
    }

    $newId = dp_tx(function () use ($id, $month, $name, $parent, $origin, $cells, $children) {
        $now = time();
        db_q('INSERT INTO scenarios(id, month, name, parent_id, origin, released, created_at, updated_at) VALUES(?,?,?,?,?,0,?,?)',
            [$id, $month, $name, $parent, $origin, $now, $now]);
        $newId = (int)db()->lastInsertId();
        if ($cells !== null) {
            dp_write_cells($newId, $cells);
        } elseif ($origin === 'kopie') {
            db_q('INSERT INTO assignments(scenario_id, staff_id, date, shift_type_id)
                  SELECT ?, staff_id, date, shift_type_id FROM assignments WHERE scenario_id = ?', [$newId, $parent]);
        }
        // Wiederherstellen: Ableitungen wieder anhängen
        foreach ($children as $c) db_q('UPDATE scenarios SET parent_id = ? WHERE id = ? AND parent_id IS NULL AND month = ?', [$newId, $c, $month]);
        return $newId;
    });
    $after = dp_scenario_full($newId);
    dp_audit('scenario.create', 'scenario', $newId, null, array_diff_key($after, ['assignments' => 1]) + ['cells' => count($after['assignments'])]);
    return ['before' => null, 'after' => $after];
}

function act_scenarios_delete(array $in): array
{
    v_only($in, ['id']);
    $id = v_int($in, 'id', 1, PHP_INT_MAX);
    $before = dp_scenario_full($id);
    if (!$before) throw new ApiError(404, 'Szenario nicht gefunden.');
    if ($before['released']) throw new ApiError(409, 'Freigegebener Plan. Erst die Freigabe zurücknehmen.');
    db_q('DELETE FROM scenarios WHERE id = ?', [$id]);
    dp_audit('scenario.delete', 'scenario', $id, array_diff_key($before, ['assignments' => 1]) + ['cells' => count($before['assignments'])], null);
    return ['before' => $before, 'after' => null];
}

/** Genau ein freigegebenes Szenario je Monat (id null = Freigabe zurücknehmen). */
function act_scenarios_set_released(array $in): array
{
    v_only($in, ['month', 'id']);
    $month = v_month($in, 'month');
    $id = v_int($in, 'id', 1, PHP_INT_MAX, false);
    if ($id !== null) {
        $s = dp_scenario($id);
        if (!$s || $s['month'] !== $month) v_fail('id');
    }
    $cur = db_q('SELECT id FROM scenarios WHERE month = ? AND released = 1', [$month])->fetchColumn();
    $before = ['month' => $month, 'id' => $cur === false ? null : (int)$cur];
    dp_tx(function () use ($month, $id) {
        db_q('UPDATE scenarios SET released = 0, released_at = NULL WHERE month = ? AND released = 1', [$month]);
        if ($id !== null) db_q('UPDATE scenarios SET released = 1, released_at = ? WHERE id = ?', [time(), $id]);
    });
    $after = ['month' => $month, 'id' => $id];
    dp_audit($id !== null ? 'plan.release' : 'plan.unrelease', 'scenario', $id ?? $before['id'], $before, $after);
    return ['before' => $before, 'after' => $after, 'scenarios' => dp_scenarios_of($month)];
}

// ------------------------------------------------------------------ Planzellen

/** Setzt Zellen eines Szenarios (shiftTypeId null = frei). before/after = dieselben Zellen vorher/nachher. */
function act_plan_set_cells(array $in): array
{
    v_only($in, ['scenarioId', 'cells']);
    $sid = v_int($in, 'scenarioId', 1, PHP_INT_MAX);
    $sc = dp_scenario($sid);
    if (!$sc) throw new ApiError(404, 'Szenario nicht gefunden.');
    $cells = dp_clean_cells($in['cells'] ?? null, $sc['month'], true);
    if (!$cells) v_fail('cells');
    $before = [];
    foreach ($cells as [$staff, $date]) {
        $v = db_q('SELECT shift_type_id FROM assignments WHERE scenario_id = ? AND staff_id = ? AND date = ?', [$sid, $staff, $date])->fetchColumn();
        $before[] = [$staff, $date, $v === false ? null : (int)$v];
    }
    dp_tx(function () use ($sid, $cells) {
        dp_write_cells($sid, $cells);
        db_q('UPDATE scenarios SET updated_at = ? WHERE id = ?', [time(), $sid]);
    });
    dp_audit('plan.cells', 'scenario', $sid, ['scenarioId' => $sid, 'cells' => $before], ['scenarioId' => $sid, 'cells' => $cells]);
    return ['before' => $before, 'after' => $cells, 'scenarioId' => $sid];
}

/** Freigegebener Plan eines Monats – für alle (Dienstplan-Ansicht, Session 5). */
function act_plan_released(array $in): array
{
    v_only($in, ['month']);
    $month = v_month($in, 'month');
    $r = db_q('SELECT * FROM scenarios WHERE month = ? AND released = 1', [$month])->fetch();
    if (!$r) return ['month' => $month, 'released' => null, 'assignments' => []];
    return [
        'month' => $month,
        'released' => ['id' => (int)$r['id'], 'releasedAt' => (int)$r['released_at']],
        'assignments' => dp_assignments((int)$r['id']),
    ];
}
