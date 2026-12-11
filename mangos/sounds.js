// Ton für Safari/iPad/AirPlay: Safari gibt Ton nur pro Element frei, das einmal per Tipp gestartet wurde.
// Darum: feste, beim Start-Tipp freigeschaltete Player (media()) statt jedes Mal neuer Audio/Video-Elemente,
// kurze Effekte über WebAudio (einmal entsperrt = dauerhaft). Wird trotzdem geblockt: Bild läuft stumm weiter
// + Hinweis "Ton blockiert – tippen", ein Tipp holt den Ton zurück.
const AC = window.AudioContext || window.webkitAudioContext;
const SILENT = 'data:audio/wav;base64,UklGRkQDAABXQVZFZm10IBAAAAABAAEAQB8AAEAfAAABAAgAZGF0YSADAACAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgA==';
let ctx; const buf = {};
try { if (navigator.audioSession) navigator.audioSession.type = 'playback'; } catch {}

const players = {};
const KEYS = [['intro', 'audio'], ['px', 'audio'], ['outro', 'audio'], ['spot', 'video'], ['win', 'video'], ['ofg', 'video']];
export function media(key, tag = 'audio') {
  if (players[key]) return players[key];
  const e = document.createElement(tag);
  e.preload = 'auto'; e.playsInline = true; e.setAttribute('playsinline', '');
  e.disableRemotePlayback = true; e.setAttribute('x-webkit-airplay', 'deny'); // nicht separat an AirPlay abgeben
  return players[key] = e;
}
function bless(e) {
  if (e._ok || !e.paused) return;
  const real = e.getAttribute('src');
  e.muted = false; e.src = SILENT;
  const p = e.play();
  if (p) p.then(() => { if (e.src === SILENT) { e.pause(); e._ok = true; if (real) e.src = real; } }).catch(() => {});
}
function wake() {
  try { ctx = ctx || new AC(); if (ctx.state !== 'running') ctx.resume().catch(() => {}); } catch {}
}
export function unlock() {
  wake();
  KEYS.forEach(([k, t]) => bless(media(k, t)));
}
// AirPlay-Wechsel / Unterbrechung: AudioContext wieder anwerfen
document.addEventListener('visibilitychange', () => { if (ctx && !document.hidden && ctx.state !== 'running') ctx.resume().catch(() => {}); });

let hint, waiting = new Set();
function blocked(e) {
  waiting.add(e);
  if (hint) return;
  hint = document.createElement('div');
  hint.textContent = '🔇 Ton blockiert – einmal auf den Bildschirm tippen';
  hint.style.cssText = 'position:fixed;left:50%;top:3vh;transform:translateX(-50%);z-index:99;background:#c00;color:#fff;font:700 3vh/1.2 sans-serif;padding:1.4vh 3vh;border-radius:1vh;box-shadow:0 1vh 3vh #0008';
  document.body.appendChild(hint);
  const fix = () => {
    waiting.forEach(x => { x.muted = false; if (x.isConnected || x.tagName === 'AUDIO') x.play().catch(() => {}); });
    waiting.clear(); unlock(); hint.remove(); hint = null;
    removeEventListener('pointerdown', fix, true);
  };
  addEventListener('pointerdown', fix, true);
}
// Player starten (src optional, sonst fortsetzen). Geblockt → stumm weiter + Hinweis.
export function go(e, src) {
  if (src != null) e.src = src;
  e.muted = false;
  return e.play().catch(err => {
    if (err.name !== 'NotAllowedError') throw err;
    e.muted = true; blocked(e);
    return e.play();
  }).catch(() => {});
}

async function file(name) {
  if (buf[name] !== undefined) return buf[name];
  try {
    const r = await fetch(`./sounds/${name}.mp3`);
    const ct = r.headers.get('content-type') || '';
    buf[name] = r.ok && ct.includes('audio') ? await ctx.decodeAudioData(await r.arrayBuffer()) : null;
  } catch { buf[name] = null; }
  return buf[name];
}
function tone(f, t0, d, type = 'square', v = 0.25, f2) {
  const o = ctx.createOscillator(), g = ctx.createGain();
  o.type = type; o.frequency.setValueAtTime(f, t0);
  if (f2) o.frequency.exponentialRampToValueAtTime(f2, t0 + d);
  g.gain.setValueAtTime(v, t0); g.gain.exponentialRampToValueAtTime(0.001, t0 + d);
  o.connect(g).connect(ctx.destination); o.start(t0); o.stop(t0 + d + 0.02);
}
const synth = {
  button() { const t = ctx.currentTime; tone(880, t, .09, 'square', .3); tone(1320, t + .07, .25, 'square', .25); tone(110, t, .3, 'sawtooth', .3, 55); },
  fenster() { const t = ctx.currentTime; tone(300, t, .25, 'sine', .35, 900); tone(1200, t + .2, .15, 'triangle', .2); },
  intro() { const t = ctx.currentTime; [262, 330, 392, 523].forEach((f, i) => tone(f, t + i * .14, .3, 'sawtooth', .22)); tone(523, t + .6, .9, 'square', .25); tone(784, t + .6, .9, 'square', .18); },
  punkt() { const t = ctx.currentTime; [523, 659, 784, 1047].forEach((f, i) => tone(f, t + i * .09, .25, 'triangle', .3)); },
  gong() { const t = ctx.currentTime; tone(196, t, 2, 'sine', .5); tone(392, t, 1.6, 'sine', .25); },
  tick() { tone(1500, ctx.currentTime, .04, 'square', .12); },
};
export async function play(name) {
  wake(); if (!ctx) return;
  const b = await file(name);
  if (b) { const s = ctx.createBufferSource(); s.buffer = b; s.connect(ctx.destination); s.start(); }
  else (synth[name] || synth.button)();
}
