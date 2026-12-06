<?php
declare(strict_types=1);

// Fehler nie ausgeben – nur ins Log unter data/logs/.
ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

const DP_ROOT = __DIR__ . '/..';
const DP_MAX_BODY = 524288; // 512 KB

/** Datenverzeichnis: Standard data/, für Tests per DP_DATA_DIR überschreibbar (nur CLI / Built-in-Server). */
function dp_data_dir(): string
{
    static $dir = null;
    if ($dir !== null) return $dir;
    $env = getenv('DP_DATA_DIR');
    if ($env !== false && $env !== '' && in_array(PHP_SAPI, ['cli', 'cli-server'], true)) {
        $dir = rtrim(str_replace('\\', '/', $env), '/');
    } else {
        $dir = str_replace('\\', '/', realpath(DP_ROOT) ?: DP_ROOT) . '/data';
    }
    return $dir;
}

function dp_db_path(): string { return dp_data_dir() . '/dienstplan.sqlite'; }

ini_set('error_log', dp_data_dir() . '/logs/php-error.log');

final class ApiError extends RuntimeException
{
    public function __construct(public int $status, string $message, public array $extra = [])
    {
        parent::__construct($message);
    }
}

function db(): PDO
{
    $pdo = $GLOBALS["dp_pdo"] ?? null;
    if ($pdo !== null) return $pdo;
    if (!is_file(dp_db_path())) {
        throw new ApiError(503, 'Die App ist noch nicht eingerichtet.');
    }
    $pdo = new PDO('sqlite:' . dp_db_path(), null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA busy_timeout = 5000');
    $pdo->exec('PRAGMA synchronous = NORMAL');
    dp_migrate($pdo);
    return $GLOBALS["dp_pdo"] = $pdo;
}

/** Schema-Stand 1 → 2: E-Mail + "Passwort beim ersten Login ändern" je Person. */
function dp_migrate(PDO $pdo): void
{
    $v = (int)$pdo->query('PRAGMA user_version')->fetchColumn();
    if ($v >= 3) return;
    $pdo->exec('BEGIN IMMEDIATE');
    try {
        $cols = array_column($pdo->query('PRAGMA table_info(staff)')->fetchAll(), 'name');
        if (!in_array('email', $cols, true)) $pdo->exec("ALTER TABLE staff ADD COLUMN email TEXT NOT NULL DEFAULT ''");
        if (!in_array('must_change', $cols, true)) $pdo->exec('ALTER TABLE staff ADD COLUMN must_change INTEGER NOT NULL DEFAULT 0');
        // v3: Grenzen je Person bzw. für alle
        $pdo->exec("CREATE TABLE IF NOT EXISTS limits (
  id INTEGER PRIMARY KEY,
  staff_id INTEGER REFERENCES staff(id) ON DELETE CASCADE,
  kind TEXT NOT NULL CHECK (kind IN ('row','month')),
  target TEXT NOT NULL CHECK (target IN ('night','any','weekend','shift')),
  shift_type_id INTEGER REFERENCES shift_types(id) ON DELETE CASCADE,
  max_count INTEGER NOT NULL CHECK (max_count BETWEEN 0 AND 31),
  created_at INTEGER NOT NULL)");
        $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS limits_key ON limits(COALESCE(staff_id, 0), kind, target, COALESCE(shift_type_id, 0))');
        $pdo->exec('PRAGMA user_version = 3');
        $pdo->exec('COMMIT');
    } catch (Throwable $e) {
        $pdo->exec('ROLLBACK');
        throw $e;
    }
}

function db_close(): void
{
    unset($GLOBALS["dp_pdo"]);
}

/** Prepared Statement ausführen – der einzige Weg, SQL mit Werten abzusetzen. */
function db_q(string $sql, array $params = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st;
}

function setting(string $key, ?string $default = null): ?string
{
    $v = db_q('SELECT value FROM settings WHERE key = ?', [$key])->fetchColumn();
    return $v === false ? $default : (string)$v;
}

function setting_set(string $key, ?string $value): void
{
    if ($value === null) {
        db_q('DELETE FROM settings WHERE key = ?', [$key]);
        return;
    }
    db_q('INSERT INTO settings(key, value) VALUES(?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value', [$key, $value]);
}

// ---------- Verschlüsselung für Geheimnisse in der DB (TOTP) ----------

function dp_app_key(): string
{
    $file = dp_data_dir() . '/app.key';
    $raw = is_file($file) ? trim((string)file_get_contents($file)) : '';
    $key = base64_decode($raw, true);
    if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
        throw new RuntimeException('app.key fehlt oder ist ungültig');
    }
    return $key;
}

function dp_encrypt(string $plain): string
{
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    return base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, dp_app_key()));
}

function dp_decrypt(string $enc): ?string
{
    $raw = base64_decode($enc, true);
    if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) return null;
    $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $out = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $nonce, dp_app_key());
    return $out === false ? null : $out;
}

function dp_hash_password(string $pw): string
{
    return password_hash($pw, PASSWORD_ARGON2ID);
}

require __DIR__ . '/validate.php';
require __DIR__ . '/security.php';
require __DIR__ . '/totp.php';
require __DIR__ . '/audit.php';
require __DIR__ . '/maintenance.php';
require __DIR__ . '/api.php';
require __DIR__ . '/absences.php';
require __DIR__ . '/manage.php';
require __DIR__ . '/access.php';
require __DIR__ . '/plan.php';
