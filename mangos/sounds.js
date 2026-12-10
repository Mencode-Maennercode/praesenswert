// Sounds: public/sounds/<name>.mp3 hat Vorrang, sonst synthetisch.
const AC = window.AudioContext || window.webkitAudioContext;
let ctx; const cache = {};
export function unlock() { ctx = ctx || new AC(); if (ctx.state !== 'running') ctx.resume(); }
async function file(name) {
  if (cache[name] !== undefined) return cache[name];
  try {
    const r = await fetch(`./sounds/${name}.mp3`, { method: 'HEAD' });
    const ct = r.headers.get('content-type') || '';
    cache[name] = r.ok && ct.includes('audio') ? new Audio(`./sounds/${name}.mp3`) : null;
  } catch { cache[name] = null; }
  return cache[name];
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
  unlock();
  const f = await file(name);
  if (f) { f.currentTime = 0; f.play().catch(() => {}); } else (synth[name] || synth.button)();
}
