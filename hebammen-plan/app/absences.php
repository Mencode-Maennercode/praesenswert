<?php
declare(strict_types=1);

// Abwesenheiten (Urlaub/Frei/Krank/Fortbildung).
// Team/persönlich: nur für sich selbst ("eingetragen als" bzw. eigenes Konto), immer Status "wunsch",
// genehmigte Einträge sind gesperrt. Leitung: alles.
// Schreibende Aktionen liefern before/after (Rückgängig-Muster): save(before) stellt wieder her.

const DP_ABSENCE_KINDS = ['urlaub', 'frei', 'krank', 'fortbildung'];

function dp_absence_row(array $r): array
{
    return [
        'id' => (int)$r['id'],
        'staffId' => (int)$r['staff_id'],
        'kind' => $r['kind'],
        'start' => $r['start_date'],
        'end' => $r['end_date'],
        'status' => $r['status'],
        'note' => $r['note'],
    ];
}

function dp_absence_get(int $id): ?array
{
    $r = db_q('SELECT * FROM absences WHERE id = ?', [$id])->fetch();
    return $r ? dp_absence_row($r) : null;
}

/** Für wen darf die aktuelle Sitzung eintragen? null = beliebig (Leitung). */
function dp_absence_owner(): ?int
{
    $s = dp_current_session();
    if ($s['kind'] === 'lead') return null;
    $own = $s['kind'] === 'personal' ? $s['staff_id'] : $s['acting_staff'];
    if ($own === null) throw new ApiError(409, 'Bitte zuerst auswählen, wer du bist.');
    return (int)$own;
}

function act_absences_list(array $in): array
{
    v_only($in, ['from', 'to']);
    $from = v_date($in, 'from');
    $to = v_date($in, 'to');
    if ($to < $from || (strtotime($to) - strtotime($from)) > 800 * 86400) v_fail('to');
    $rows = db_q('SELECT a.* FROM absences a JOIN staff s ON s.id = a.staff_id
                  WHERE s.active = 1 AND a.end_date >= ? AND a.start_date <= ? ORDER BY a.start_date, a.id', [$from, $to])->fetchAll();
    $out = array_map('dp_absence_row', $rows);
    // Notizen sind persönlich: außer der Leitung sieht sie nur, wem der Eintrag gehört
    $s = dp_current_session();
    if ($s['kind'] !== 'lead') {
        $own = (int)($s['kind'] === 'personal' ? $s['staff_id'] : $s['acting_staff']);
        $out = array_map(fn($a) => $a['staffId'] === $own ? $a : ['note' => ''] + $a, $out);
    }
    return ['absences' => $out];
}

function act_absences_save(array $in): array
{
    v_only($in, ['id', 'staffId', 'kind', 'start', 'end', 'status', 'note']);
    $id = v_int($in, 'id', 1, PHP_INT_MAX, false);
    $staffId = v_int($in, 'staffId', 1, PHP_INT_MAX);
    $kind = v_enum($in, 'kind', DP_ABSENCE_KINDS);
    $start = v_date($in, 'start');
    $end = v_date($in, 'end');
    $status = v_enum($in, 'status', ['wunsch', 'genehmigt'], false) ?? 'wunsch';
    $note = v_str($in, 'note', 0, 300, false) ?? '';
    if ($end < $start) v_fail('end');
    if ((strtotime($end) - strtotime($start)) > 366 * 86400) v_fail('end');
    if (!db_q('SELECT 1 FROM staff WHERE id = ? AND active = 1', [$staffId])->fetchColumn()) v_fail('staffId');

    $owner = dp_absence_owner();
    $before = $id !== null ? dp_absence_get($id) : null;
    if ($owner !== null) {
        if ($staffId !== $owner) throw new ApiError(403, 'Nur für dich selbst möglich.');
        if ($before && $before['staffId'] !== $owner) throw new ApiError(403, 'Nur für dich selbst möglich.');
        if ($before && $before['status'] === 'genehmigt') throw new ApiError(403, 'Schon genehmigt. Änderung bitte über die Leitung.');
        $status = 'wunsch';
    }

    $clash = db_q('SELECT kind, start_date, end_date FROM absences WHERE staff_id = ? AND id IS NOT ? AND end_date >= ? AND start_date <= ? LIMIT 1',
        [$staffId, $id, $start, $end])->fetch();
    if ($clash) {
        throw new ApiError(409, 'Überschneidet sich mit einem Eintrag vom ' . date('d.m.', strtotime($clash['start_date']))
            . ($clash['end_date'] !== $clash['start_date'] ? '–' . date('d.m.', strtotime($clash['end_date'])) : '') . '.');
    }

    $now = time();
    if ($before) {
        db_q('UPDATE absences SET staff_id = ?, kind = ?, start_date = ?, end_date = ?, status = ?, note = ?, updated_at = ? WHERE id = ?',
            [$staffId, $kind, $start, $end, $status, $note, $now, $id]);
    } else {
        // Wiederherstellen (Rückgängig) mit alter ID oder neu anlegen
        db_q('INSERT INTO absences(id, staff_id, kind, start_date, end_date, status, note, created_at, updated_at) VALUES(?,?,?,?,?,?,?,?,?)',
            [$id, $staffId, $kind, $start, $end, $status, $note, $now, $now]);
        $id = (int)db()->lastInsertId();
    }
    $after = dp_absence_get($id);
    dp_audit($before ? 'absence.update' : 'absence.create', 'absence', $id, $before, $after);
    return ['before' => $before, 'after' => $after];
}

function act_absences_delete(array $in): array
{
    v_only($in, ['id']);
    $id = v_int($in, 'id', 1, PHP_INT_MAX);
    $before = dp_absence_get($id);
    if (!$before) throw new ApiError(404, 'Eintrag nicht gefunden.');
    $owner = dp_absence_owner();
    if ($owner !== null) {
        if ($before['staffId'] !== $owner) throw new ApiError(403, 'Nur für dich selbst möglich.');
        if ($before['status'] === 'genehmigt') throw new ApiError(403, 'Schon genehmigt. Löschen bitte über die Leitung.');
    }
    db_q('DELETE FROM absences WHERE id = ?', [$id]);
    dp_audit('absence.delete', 'absence', $id, $before, null);
    return ['before' => $before, 'after' => null];
}
