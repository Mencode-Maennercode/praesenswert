<?php
declare(strict_types=1);

// Tägliche Wartung "lazy": beim ersten Request des Tages Backup + ggf. Ferien-Refresh.

const DP_BACKUP_KEEP = 30;
const DP_HOLIDAY_SOURCES = [
    ['school', 'NW', 'SchoolHolidays', 'DE-NW'],
    ['school', 'RP', 'SchoolHolidays', 'DE-RP'],
    ['public', 'NW', 'PublicHolidays', 'DE-NW'],
];

function dp_daily_maintenance(): void
{
    $today = date('Y-m-d');
    // Atomar "reservieren", damit parallele Requests es nicht doppelt tun
    $st = db_q("UPDATE settings SET value = ? WHERE key = 'last_daily' AND value <> ?", [$today, $today]);
    if ($st->rowCount() !== 1) return;
    try {
        dp_backup();
    } catch (Throwable $e) {
        error_log('Backup fehlgeschlagen: ' . $e->getMessage());
    }
    $fetched = (int)setting('holidays_fetched_at', '0');
    if (time() - $fetched > 86400) dp_holidays_refresh();
}

function dp_backup(): string
{
    $dir = dp_data_dir() . '/backups';
    if (!is_dir($dir)) mkdir($dir, 0700, true);
    $file = $dir . '/dienstplan-' . date('Y-m-d') . '.sqlite';
    if (is_file($file)) unlink($file);
    db()->exec('VACUUM INTO ' . db()->quote($file));
    $all = glob($dir . '/dienstplan-*.sqlite') ?: [];
    sort($all);
    foreach (array_slice($all, 0, max(0, count($all) - DP_BACKUP_KEEP)) as $old) @unlink($old);
    return $file;
}

/** Holt Ferien/Feiertage für aktuelles Jahr + 24 Monate. Nur bei vollständigem Erfolg wird der Cache ersetzt. */
function dp_holidays_refresh(): bool
{
    $from = date('Y') . '-01-01';
    $to = date('Y-m-t', strtotime('+24 months'));
    $items = [];
    foreach (DP_HOLIDAY_SOURCES as [$kind, $region, $endpoint, $sub]) {
        $url = 'https://openholidaysapi.org/' . $endpoint . '?' . http_build_query([
            'countryIsoCode' => 'DE', 'subdivisionCode' => $sub, 'languageIsoCode' => 'DE',
            'validFrom' => $from, 'validTo' => $to,
        ]);
        $list = dp_http_get_json($url);
        if (!is_array($list)) {
            dp_holidays_ensure_fallback();
            return false;
        }
        foreach ($list as $h) {
            $item = dp_holiday_item($kind, $region, $h);
            if ($item) $items[] = $item;
        }
    }
    if (!$items) {
        dp_holidays_ensure_fallback();
        return false;
    }
    dp_holidays_store($items);
    setting_set('holidays_fetched_at', (string)time());
    setting_set('holidays_source', 'api');
    return true;
}

function dp_holiday_item(string $kind, string $region, mixed $h): ?array
{
    if (!is_array($h)) return null;
    $s = $h['startDate'] ?? '';
    $e = $h['endDate'] ?? '';
    if (!is_string($s) || !is_string($e) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $e)) return null;
    $name = '';
    foreach (($h['name'] ?? []) as $n) {
        if (is_array($n) && ($n['language'] ?? '') === 'DE' && is_string($n['text'] ?? null)) $name = $n['text'];
    }
    $name = mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]/', '', $name)), 0, 80);
    return ['kind' => $kind, 'region' => $region, 'start' => $s, 'end' => $e, 'name' => $name !== '' ? $name : ($kind === 'school' ? 'Ferien' : 'Feiertag')];
}

function dp_holidays_store(array $items): void
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $pdo->exec('DELETE FROM holidays');
        $st = $pdo->prepare('INSERT INTO holidays(kind, region, start_date, end_date, name) VALUES(?,?,?,?,?)');
        foreach ($items as $i) $st->execute([$i['kind'], $i['region'], $i['start'], $i['end'], $i['name']]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/** Ist der Cache leer, wird die mitgelieferte Fallback-Datei geladen. */
function dp_holidays_ensure_fallback(): void
{
    if ((int)db_q('SELECT COUNT(*) FROM holidays')->fetchColumn() > 0) return;
    $data = json_decode((string)file_get_contents(__DIR__ . '/holidays-fallback.json'), true);
    if (!is_array($data['items'] ?? null)) return;
    dp_holidays_store($data['items']);
    setting_set('holidays_source', 'fallback');
}

function dp_http_get_json(string $url): mixed
{
    if (!function_exists('curl_init')) {
        $ctx = stream_context_create(['http' => ['timeout' => 5, 'header' => "Accept: application/json\r\n"]]);
        $body = @file_get_contents($url, false, $ctx);
        return $body === false ? null : json_decode($body, true);
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 5,
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_FOLLOWLOCATION => false,
    ]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if (!is_string($body) || $code !== 200 || strlen($body) > 2_000_000) return null;
    return json_decode($body, true);
}
