<?php
/**
 * Vermittler der Fernhilfe (praesenzwert.de/mobile-praxis/fernhilfe.php).
 *
 * Nimmt verschlossene Umschlaege an und gibt sie an die andere Seite weiter. Er kann sie nicht lesen: Der
 * Schluessel entsteht aus dem Code, den die Praxis am Telefon nennt, und kommt hier nie an. Nichts bleibt liegen:
 * Abgeholtes ist sofort weg, ein Raum spaetestens nach 40 Minuten.
 *
 *   POST ?r=<32 hex>&f=h|p&n=<nr>   Umschlag Nummer n fuer Seite h (Helfer) oder p (Praxis) ablegen
 *   GET  ?r=<32 hex>&f=h|p&n=<nr>   alles nach Nummer n holen (wartet bis zu 20 Sekunden)
 *
 * Gegen Missbrauch: Holen und Antworten als Helfer geht nur mit der Unterschrift des Anbieters (Kopfzeile X-Ausweis,
 * Ed25519 ueber den Raum). Solange er nicht da war, nimmt ein Raum genau einen kleinen Umschlag. Wer den Schluessel
 * nicht hat, kann hier also nichts austauschen und nichts lagern - er kann nur etwas ablegen, das niemand abholt.
 * Dazu Grenzen je Absender, je Raum und insgesamt.
 */
declare(strict_types=1);

const ANBIETER = 'MCowBQYDK2VwAyEASVvevDcGUO9HFhygZZznBduigZQtYHjt63OpaMtmsOo=';
const ERSTER_BYTES = 2048;
const PRAXIS_BYTES = 2 * 1024 * 1024;
const HELFER_BYTES = 64 * 1024;
const FACH_BYTES = 6 * 1024 * 1024;
const FACH_STUECK = 80;
const RAEUME = 100;
const RAEUME_JE_ABSENDER = 10;
const RAUM_SEKUNDEN = 40 * 60;
/** Ohne Helfer: der Code gilt 15 Minuten. */
const WARTE_SEKUNDEN = 16 * 60;

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex');
header('Content-Type: application/octet-stream');

function schluss(int $status): never { http_response_code($status); exit; }

function raeume(string $ordner): void {
    foreach (glob($ordner . '/*') ?: [] as $datei) @unlink($datei);
    @rmdir($ordner);
}

function abgelaufen(string $ordner): bool {
    return (int) @filemtime($ordner . '/beginn') < time() - (is_file($ordner . '/frei') ? RAUM_SEKUNDEN : WARTE_SEKUNDEN);
}

/** Hoechstens so viele neue Raeume je Absender und Stunde. Gemerkt wird nur ein gesalzener Hash, hoechstens zwei Stunden. */
function absenderDarf(string $wurzel): bool {
    $salz = $wurzel . '/salz';
    if (!is_file($salz)) @file_put_contents($salz, bin2hex(random_bytes(32)), LOCK_EX);
    $adresse = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '';
    // Bei IPv6 zaehlt das Netz, nicht die einzelne Adresse - davon hat jeder Anschluss Milliarden.
    $roh = @inet_pton($adresse);
    if ($roh !== false && strlen($roh) === 16) $adresse = bin2hex(substr($roh, 0, 8));
    $zaehler = $wurzel . '/ip-' . hash('sha256', @file_get_contents($salz) . intdiv(time(), 3600) . $adresse);
    foreach (glob($wurzel . '/ip-*') ?: [] as $alt) if ((int) @filemtime($alt) < time() - 3600) @unlink($alt);
    if ((int) @filesize($zaehler) >= RAEUME_JE_ABSENDER) return false;
    @file_put_contents($zaehler, 'x', FILE_APPEND | LOCK_EX);
    return true;
}

function vomAnbieter(string $raum): bool {
    $u = base64_decode((string) ($_SERVER['HTTP_X_AUSWEIS'] ?? ''), true);
    if ($u === false || strlen($u) !== 64) return false;
    if (!function_exists('sodium_crypto_sign_verify_detached')) schluss(501);
    return sodium_crypto_sign_verify_detached($u, "mobile-praxis-fernhilfe-vermittler-1\n$raum\n", substr((string) base64_decode(ANBIETER), -32));
}

$raum = $_GET['r'] ?? '';
$fach = $_GET['f'] ?? '';
$nr = $_GET['n'] ?? '';
$art = $_SERVER['REQUEST_METHOD'];
if ($art !== 'POST' && $art !== 'GET') schluss(405);
if (!is_string($raum) || !preg_match('/\A[0-9a-f]{32}\z/', $raum)) schluss(400);
if ($fach !== 'h' && $fach !== 'p') schluss(400);
if (!is_string($nr) || !preg_match('/\A\d{1,9}\z/', $nr)) schluss(400);
$nr = (int) $nr;

// Der Helfer holt aus h und legt in p ab.
$alsHelfer = ($art === 'GET') === ($fach === 'h');
if ($alsHelfer && !vomAnbieter($raum)) schluss(403);

$wurzel = sys_get_temp_dir() . '/mobile-praxis-fernhilfe';
if (!is_dir($wurzel) && !@mkdir($wurzel, 0700, true) && !is_dir($wurzel)) schluss(500);
$ordner = $wurzel . '/raum-' . $raum;

if (is_dir($ordner) && abgelaufen($ordner)) { raeume($ordner); schluss(410); }

if (!is_dir($ordner)) {
    // Einen Raum macht nur die Praxis auf, mit ihrem ersten Umschlag an den Helfer.
    if ($art !== 'POST' || $fach !== 'h' || $nr !== 1) schluss(404);
    if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > ERSTER_BYTES) schluss(413);
    foreach (glob($wurzel . '/raum-*', GLOB_ONLYDIR) ?: [] as $alt) if (abgelaufen($alt)) raeume($alt);
    if (!absenderDarf($wurzel)) schluss(429);
    if (count(glob($wurzel . '/raum-*', GLOB_ONLYDIR) ?: []) >= RAEUME) schluss(503);
    if (!@mkdir($ordner, 0700)) schluss(409);
    touch($ordner . '/beginn');
}
if ($alsHelfer) @touch($ordner . '/frei');

if ($art === 'POST') {
    clearstatcache();
    $frei = is_file($ordner . '/frei');
    if (!$frei && $nr !== 1) schluss(403);
    $grenze = !$frei ? ERSTER_BYTES : ($alsHelfer ? HELFER_BYTES : PRAXIS_BYTES);
    if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > $grenze) schluss(413);
    $inhalt = file_get_contents('php://input', false, null, 0, $grenze + 1);
    if ($inhalt === false || $inhalt === '' || strlen($inhalt) > $grenze) schluss(413);
    $liegt = glob("$ordner/$fach-*") ?: [];
    if (count($liegt) >= FACH_STUECK || array_sum(array_map(fn($d) => (int) @filesize($d), $liegt)) + strlen($inhalt) > FACH_BYTES) schluss(429);
    $halb = $ordner . '/neu-' . bin2hex(random_bytes(8));
    if (@file_put_contents($halb, $inhalt) === false) schluss(500);
    if (!@rename($halb, sprintf('%s/%s-%09d', $ordner, $fach, $nr))) schluss(500);
    schluss(204);
}

// Je Fach wartet nur einer: Der neueste loest den vorigen ab, damit niemand den Server mit Wartenden fuellt.
$wer = bin2hex(random_bytes(8));
@file_put_contents("$ordner/wartet$fach", $wer, LOCK_EX);
$bis = microtime(true) + 20;
do {
    clearstatcache();
    if (!is_dir($ordner)) schluss(410);
    if (@file_get_contents("$ordner/wartet$fach") !== $wer) schluss(200);
    $aus = '';
    $dateien = glob("$ordner/$fach-*") ?: [];
    sort($dateien);
    foreach ($dateien as $datei) {
        $n = (int) substr($datei, -9);
        // Was die andere Seite schon hat, ist weg.
        if ($n <= $nr) { @unlink($datei); continue; }
        $inhalt = @file_get_contents($datei);
        if ($inhalt === false) continue;
        $aus .= pack('NN', $n, strlen($inhalt)) . $inhalt;
        if (strlen($aus) > PRAXIS_BYTES) break;
    }
    if ($aus !== '') { echo $aus; exit; }
    usleep(40000);
} while (microtime(true) < $bis && !connection_aborted());
schluss(200);
