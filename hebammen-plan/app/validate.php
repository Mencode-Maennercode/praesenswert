<?php
declare(strict_types=1);

// Strikte Eingabeprüfung: jedes Feld wird einzeln per Whitelist geprüft.
// Fehler sind immer 400 mit neutraler Meldung.

function v_fail(string $field): never
{
    throw new ApiError(400, 'Ungültige Eingabe.', ['field' => $field]);
}

/** Erlaubt nur die genannten Schlüssel im Eingabeobjekt. */
function v_only(array $in, array $allowed): void
{
    foreach (array_keys($in) as $k) {
        if (!in_array($k, $allowed, true)) v_fail((string)$k);
    }
}

function v_str(array $in, string $key, int $min = 0, int $max = 200, bool $required = true): ?string
{
    if (!array_key_exists($key, $in) || $in[$key] === null) {
        if ($required) v_fail($key);
        return null;
    }
    $v = $in[$key];
    if (!is_string($v) || !mb_check_encoding($v, 'UTF-8')) v_fail($key);
    // Steuerzeichen außer Zeilenumbruch/Tab verbieten
    if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $v)) v_fail($key);
    $len = mb_strlen($v);
    if ($len < $min || $len > $max) v_fail($key);
    return $v;
}

function v_int(array $in, string $key, int $min, int $max, bool $required = true): ?int
{
    if (!array_key_exists($key, $in) || $in[$key] === null) {
        if ($required) v_fail($key);
        return null;
    }
    $v = $in[$key];
    if (!is_int($v) || $v < $min || $v > $max) v_fail($key);
    return $v;
}

function v_enum(array $in, string $key, array $allowed, bool $required = true): ?string
{
    if (!array_key_exists($key, $in) || $in[$key] === null) {
        if ($required) v_fail($key);
        return null;
    }
    $v = $in[$key];
    if (!is_string($v) || !in_array($v, $allowed, true)) v_fail($key);
    return $v;
}

function v_date(array $in, string $key, bool $required = true): ?string
{
    if (!array_key_exists($key, $in) || $in[$key] === null) {
        if ($required) v_fail($key);
        return null;
    }
    $v = $in[$key];
    if (!is_string($v) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m)) v_fail($key);
    if (!checkdate((int)$m[2], (int)$m[3], (int)$m[1]) || (int)$m[1] < 2000 || (int)$m[1] > 2100) v_fail($key);
    return $v;
}

function v_code6(array $in, string $key): string
{
    $v = $in[$key] ?? null;
    if (!is_string($v)) v_fail($key);
    $v = preg_replace('/\s+/', '', $v);
    if (!preg_match('/^\d{6}$/', $v)) v_fail($key);
    return $v;
}

function v_num(array $in, string $key, float $min, float $max, bool $required = true): ?float
{
    if (!array_key_exists($key, $in) || $in[$key] === null) {
        if ($required) v_fail($key);
        return null;
    }
    $v = $in[$key];
    if ((!is_int($v) && !is_float($v)) || !is_finite((float)$v) || $v < $min || $v > $max) v_fail($key);
    return round((float)$v, 2);
}

function v_bool(array $in, string $key, bool $required = true): ?bool
{
    if (!array_key_exists($key, $in) || $in[$key] === null) {
        if ($required) v_fail($key);
        return null;
    }
    if (!is_bool($in[$key])) v_fail($key);
    return $in[$key];
}

function v_time(array $in, string $key): string
{
    $v = $in[$key] ?? null;
    if (!is_string($v) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v)) v_fail($key);
    return $v;
}
