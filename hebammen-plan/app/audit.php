<?php
declare(strict_types=1);

/** Audit-Eintrag: wer (Sessionart + "eingetragen als"), was, alt → neu. */
function dp_audit(string $action, ?string $entity = null, int|string|null $entityId = null, mixed $before = null, mixed $after = null): void
{
    $s = PHP_SAPI === 'cli' ? null : dp_current_session();
    $kind = PHP_SAPI === 'cli' ? 'cli' : ($s['kind'] ?? 'none');
    $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
    db_q('INSERT INTO audit(ts, actor_kind, actor_staff, device, action, entity, entity_id, before_json, after_json) VALUES(?,?,?,?,?,?,?,?,?)', [
        time(),
        $kind,
        $s['acting_staff'] ?? null,
        $s ? substr($s['id'], 0, 8) : '',
        $action,
        $entity,
        $entityId === null ? null : (string)$entityId,
        $before === null ? null : json_encode($before, $flags),
        $after === null ? null : json_encode($after, $flags),
    ]);
}
