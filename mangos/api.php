<?php
// Web-Ersatz für server.js: gleiche Nachrichten, aber per Polling statt WebSocket.
// a=config  → Konfiguration wie /api/config
// a=poll    → neue Nachrichten seit "since" für die Rolle + Spielstand + Anzahl TVs
// a=send    → Nachricht (JSON im Body) verarbeiten wie im Node-Server
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$CFG = __DIR__ . '/cfg';
$DATA = __DIR__ . '/_data';
$MEDIA = __DIR__ . '/media';

function rj($f, $d) { $s = @file_get_contents($f); if ($s === false) return $d; $j = json_decode($s, true); return $j === null ? $d : $j; }
function out($v) { echo json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }
function standOut($s) { $s['done'] = (object)$s['done']; return $s; }

$a = $_GET['a'] ?? '';

if (!is_dir($DATA)) { @mkdir($DATA, 0775, true); @file_put_contents("$DATA/.htaccess", "Require all denied\n"); }
$lock = fopen("$DATA/.lock", 'c');
flock($lock, LOCK_EX);
$S = rj("$DATA/state.json", null);
if (!$S) $S = ['last' => 0, 'msgs' => [], 'sv' => 1, 'seen' => [],
  'stand' => ['teams' => [['name' => 'Team Rot', 'score' => 0], ['name' => 'Team Blau', 'score' => 0]], 'done' => []]];
$dirty = false;
$save = function () use (&$S, $DATA) { $t = "$DATA/state.json.tmp"; file_put_contents($t, json_encode($S, JSON_UNESCAPED_UNICODE)); rename($t, "$DATA/state.json"); };

if ($a === 'config') {
  flock($lock, LOCK_UN);
  $media = is_dir($MEDIA) ? array_flip(scandir($MEDIA)) : [];
  $buttons = array_map(function ($b) use ($media) { $b['vorhanden'] = empty($b['datei']) || isset($media[$b['datei']]); return $b; }, rj("$CFG/buttons.json", []));
  $pixel = is_dir("$MEDIA/pixel") ? array_values(array_filter(scandir("$MEDIA/pixel"), fn($f) => preg_match('/\.(jpe?g|png|webp)$/i', $f))) : [];
  sort($pixel);
  out(['buttons' => $buttons, 'games' => rj("$CFG/spiele.json", []), 'quiz' => rj("$CFG/quiz.json", []), 'pixel' => $pixel, 'rad' => rj("$CFG/rad.json", null), 'stand' => standOut($S['stand'])]);
}

$push = function ($to, $m) use (&$S, &$dirty) { $S['last']++; $S['msgs'][] = ['i' => $S['last'], 'to' => $to, 'm' => $m]; if (count($S['msgs']) > 300) $S['msgs'] = array_slice($S['msgs'], -300); $dirty = true; };
$standChanged = function () use (&$S, &$dirty) { $S['sv']++; $dirty = true; };

if ($a === 'send') {
  $m = json_decode(file_get_contents('php://input'), true);
  if (!is_array($m) || !isset($m['t'])) out(['ok' => false]);
  $t = $m['t'];
  $st = &$S['stand'];
  $team = isset($m['team']) ? (int)$m['team'] : -1;
  if (in_array($t, ['show', 'intro', 'clear', 'announce', 'stopmedia', 'quiz', 'pixel', 'rad'], true)) $push('tv', $m);
  elseif ($t === 'pxstate' || $t === 'radstate') $push('*', $m);
  elseif ($t === 'win' && isset($st['teams'][$team])) {
    $pts = (float)($m['pts'] ?? 0); $pts = $pts == (int)$pts ? (int)$pts : $pts;
    $st['teams'][$team]['score'] += $pts; $st['done'][(string)$m['nr']] = $team; $standChanged();
    $push('tv', ['t' => 'win', 'team' => $team, 'nr' => $m['nr'], 'pts' => $pts]);
  } elseif ($t === 'adj' && isset($st['teams'][$team])) { $st['teams'][$team]['score'] += $m['d']; $standChanged(); }
  elseif ($t === 'undo') { $k = (string)$m['nr']; if (isset($st['done'][$k])) { $st['teams'][$st['done'][$k]]['score'] -= $m['pts']; unset($st['done'][$k]); $standChanged(); } }
  elseif ($t === 'names') { $st['teams'][0]['name'] = (string)$m['a']; $st['teams'][1]['name'] = (string)$m['b']; $standChanged(); }
  elseif ($t === 'reset') { foreach ($st['teams'] as &$tm) $tm['score'] = 0; unset($tm); $st['done'] = []; $standChanged(); }
  unset($st);
  if ($dirty) $save();
  out(['ok' => true]);
}

if ($a === 'poll') {
  $now = time();
  $role = preg_replace('/[^a-z]/', '', $_GET['role'] ?? '');
  $cid = preg_replace('/[^a-z0-9]/', '', $_GET['cid'] ?? '');
  if ($cid !== '' && $role !== '') {
    $old = $S['seen'][$cid] ?? null;
    if (!$old || $now - $old[1] >= 2) { $S['seen'][$cid] = [$role, $now]; $dirty = true; }
  }
  foreach ($S['seen'] as $k => $v) if ($now - $v[1] > 20) { unset($S['seen'][$k]); $dirty = true; }
  $tv = 0; foreach ($S['seen'] as $v) if ($v[0] === 'tv' && $now - $v[1] <= 6) $tv++;
  $since = isset($_GET['since']) && $_GET['since'] !== '' ? (int)$_GET['since'] : null;
  $msgs = [];
  if ($since !== null) foreach ($S['msgs'] as $x) if ($x['i'] > $since && ($x['to'] === '*' || $x['to'] === $role)) $msgs[] = $x['m'];
  if ($dirty) $save();
  out(['last' => $S['last'], 'msgs' => $msgs, 'sv' => $S['sv'], 'stand' => standOut($S['stand']), 'tv' => $tv]);
}

http_response_code(400);
out(['ok' => false]);
