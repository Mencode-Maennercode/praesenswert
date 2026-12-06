<?php
declare(strict_types=1);

// TOTP nach RFC 6238 (SHA1, 6 Stellen, 30 s) – kompatibel mit allen Authenticator-Apps.

function totp_base32_encode(string $bin): string
{
    $alpha = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    foreach (str_split($bin) as $c) $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
    $out = '';
    foreach (str_split($bits, 5) as $chunk) $out .= $alpha[bindec(str_pad($chunk, 5, '0'))];
    return $out;
}

function totp_base32_decode(string $b32): string
{
    $alpha = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $b32 = strtoupper(preg_replace('/[\s=]/', '', $b32));
    $bits = '';
    foreach (str_split($b32) as $c) {
        $p = strpos($alpha, $c);
        if ($p === false) throw new InvalidArgumentException('base32');
        $bits .= str_pad(decbin($p), 5, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 8) as $byte) if (strlen($byte) === 8) $out .= chr(bindec($byte));
    return $out;
}

function totp_new_secret(): string
{
    return totp_base32_encode(random_bytes(20));
}

function totp_code(string $secretB32, int $step): string
{
    $key = totp_base32_decode($secretB32);
    $hmac = hash_hmac('sha1', pack('J', $step), $key, true);
    $off = ord($hmac[19]) & 0x0F;
    $num = ((ord($hmac[$off]) & 0x7F) << 24) | (ord($hmac[$off + 1]) << 16) | (ord($hmac[$off + 2]) << 8) | ord($hmac[$off + 3]);
    return str_pad((string)($num % 1000000), 6, '0', STR_PAD_LEFT);
}

/** Liefert den getroffenen Zeitschritt (±1 Fenster) oder null. Schritte <= $lastStep werden abgelehnt (Replay). */
function totp_verify(string $secretB32, string $code, int $lastStep = 0, ?int $now = null): ?int
{
    $cur = intdiv($now ?? time(), 30);
    $hit = null;
    for ($i = -1; $i <= 1; $i++) {
        $step = $cur + $i;
        if (hash_equals(totp_code($secretB32, $step), $code) && $step > $lastStep) $hit = $step;
    }
    return $hit;
}

function totp_uri(string $secretB32, string $label, string $issuer): string
{
    return 'otpauth://totp/' . rawurlencode($issuer . ':' . $label)
        . '?secret=' . $secretB32 . '&issuer=' . rawurlencode($issuer) . '&algorithm=SHA1&digits=6&period=30';
}
