// Team-Rad: sieht zufällig aus, folgt aber dem geheimen Drehbuch aus rad.json.
// Winkel: Feld i liegt bei i*seg im Uhrzeigersinn ab oben. Rad dreht im Uhrzeigersinn (R steigt),
// unter dem Zeiger steht Feld round(-R/seg) – die Felder ziehen also absteigend vorbei.
import { play } from './sounds.js?v=mxj5rylq';
const gsap = window.gsap;
const IMG = './media/rad/';
const TEAMS = [{ n: 'TEAM ROT', c: '#e0101e' }, { n: 'TEAM BLAU', c: '#1c63e8' }];
let C, el, S = null, busy = false, send = () => {};
const mod = (a, n) => ((a % n) + n) % n;
const wait = s => new Promise(r => setTimeout(r, s * 1000));
const tw = (o, v) => new Promise(r => gsap.to(o, { ...v, onComplete: r }));

async function cfg() { if (!C) C = (await (await fetch('api.php?a=config')).json()).rad; return C; }
const bild = n => IMG + (n === 'Strafe' ? C.strafe.bild : C.personen[n]);

// Effektiver Trick + Tauschpartner für Schritt j bei gegebener Feldbelegung
function plan(lay, j) {
  const a = C.ablauf[j], N = lay.length, t = lay.indexOf(a.name), s = lay.indexOf('Strafe');
  let trick = a.trick, p = null;
  if (trick === 'strafeZurueck' && t !== mod(s + 1, N)) trick = 'zurueck';
  if (trick === 'strafeKnapp' && t !== mod(s - 1, N)) trick = 'knapp';
  if (trick === 'tausch') {
    const frei = C.ablauf.slice(j + 1).filter(x => /^strafe(Zurueck|Knapp)$/.test(x.trick)).map(x => x.name);
    for (const d of [0, 1, -1, 2, -2]) {
      const q = mod(t + Math.floor(N / 2) + d, N);
      if (q !== t && lay[q] !== 'Strafe' && !frei.includes(lay[q])) { p = q; break; }
    }
    if (p === null) trick = 'normal';
  }
  return { ...a, t, trick, p };
}
function zustand(k) {
  const lay = [...C.rad], team = {};
  for (let j = 0; j < k && j < C.ablauf.length; j++) {
    const P = plan(lay, j);
    if (P.trick === 'tausch') [lay[P.t], lay[P.p]] = [lay[P.p], lay[P.t]];
    team[P.name] = P.team;
  }
  return { k, lay, team, R: 0 };
}

const CSS = `
#rad{position:absolute;inset:0;z-index:30;display:none;overflow:hidden;font-family:Impact,"Arial Black",sans-serif;
 background:radial-gradient(ellipse at 50% 45%,#1f6fd1 0,#0e4a9e 45%,#072a63 100%)}
#rad:before{content:"";position:absolute;inset:0;opacity:.18;mix-blend-mode:overlay;
 background:repeating-radial-gradient(circle at 30% 20%,#fff 0 .08cqh,#0000 .1cqh .5cqh),repeating-radial-gradient(circle at 70% 80%,#000 0 .1cqh,#0000 .12cqh .7cqh)}
#rad .ww{position:absolute;left:50%;top:51%;width:86cqh;height:86cqh;margin:-43cqh 0 0 -43cqh}
#rad .wheel{position:absolute;inset:0;border-radius:50%;will-change:transform}
#rad .wheel svg{position:absolute;inset:0;width:100%;height:100%;overflow:visible}
#rad .f{position:absolute;width:16.5%;aspect-ratio:1;margin:-8.25% 0 0 -8.25%;border-radius:50%;background:#4fc3f7 center/cover;
 box-shadow:0 0 0 .55cqh #111,0 .6cqh 1cqh #0008;transition:filter .4s}
#rad .f.t0{box-shadow:0 0 0 .55cqh #111,0 0 0 1.2cqh #e0101e;filter:saturate(.55) brightness(.8)}
#rad .f.t1{box-shadow:0 0 0 .55cqh #111,0 0 0 1.2cqh #1c63e8;filter:saturate(.55) brightness(.8)}
#rad .f.st{box-shadow:0 0 0 .55cqh #111,0 0 0 1.1cqh #ffd400}
#rad .nm{position:absolute;width:20%;margin-left:-10%;text-align:center;font-size:2.9cqh;color:#fff;letter-spacing:.1cqh;
 -webkit-text-stroke:.25cqh #111;paint-order:stroke fill;line-height:1}
#rad .nm.st{color:#ffd400;font-size:3.3cqh}
#rad .mn{position:absolute;width:20%;margin-left:-10%;text-align:center;font-size:2.5cqh;color:#fff;-webkit-text-stroke:.22cqh #111;paint-order:stroke fill;line-height:1}
#rad .hub{position:absolute;left:50%;top:50%;width:17%;aspect-ratio:1;transform:translate(-50%,-50%);border-radius:50%;
 background:radial-gradient(circle at 35% 30%,#fff3b0,#ffb300 45%,#c46a00);box-shadow:0 0 0 .7cqh #111,0 1cqh 2cqh #0009;display:grid;place-items:center}
#rad .hub img{width:78%}
#rad .ptr{position:absolute;left:50%;top:-4.2%;width:9%;height:13%;margin-left:-4.5%;transform-origin:50% 22%;z-index:3;filter:drop-shadow(0 .8cqh .8cqh #0009)}
#rad .tm{position:absolute;top:9%;width:31cqh;display:grid;gap:1.6cqh;justify-items:center}
#rad .tm.l{left:5%}#rad .tm.r{right:5%}
#rad .tm h3{font-size:5cqh;letter-spacing:.3cqh;color:#fff;padding:.4cqh 3cqh;border-radius:1cqh;background:var(--c);box-shadow:0 .7cqh 0 #0006;font-weight:400}
#rad .sl{display:flex;align-items:center;gap:1.6cqh;width:100%;height:12cqh;padding:0 1.4cqh;border-radius:6cqh;background:#0004;border:.35cqh dashed #fff5}
#rad .sl i{width:10cqh;height:10cqh;border-radius:50%;flex:none;background:#fff1 center/cover}
#rad .sl b{font-size:4.2cqh;font-weight:400;color:#fff;letter-spacing:.15cqh;-webkit-text-stroke:.2cqh #111;paint-order:stroke fill}
#rad .sl.on{background:var(--c);border:.35cqh solid #fff;box-shadow:0 .6cqh 0 #0005}
#rad .sl.on i{background-color:#4fc3f7;box-shadow:0 0 0 .45cqh #111}
#rad .rv{position:absolute;inset:0;display:none;place-items:center;z-index:5;background:#0007}
#rad .rv .ci{position:relative;width:78cqh;height:78cqh;border-radius:50%;overflow:hidden;
 box-shadow:0 0 0 1.2cqh #111,0 0 0 2.4cqh var(--c),0 2cqh 6cqh #000c}
#rad .sp{position:absolute;inset:-40%;background:repeating-conic-gradient(from 0deg,#4fc3f7 0 9deg,#9fe6ff 9deg 18deg)}
#rad .rv .fc{position:absolute;inset:6%;background:center/cover;border-radius:50%}
#rad .rv .bn{position:absolute;left:50%;bottom:4%;transform:translateX(-50%);display:grid;justify-items:center;gap:.6cqh;white-space:nowrap}
#rad .rv .bn b{font-size:11cqh;font-weight:400;color:#fff;-webkit-text-stroke:.5cqh #111;paint-order:stroke fill;letter-spacing:.4cqh;line-height:1}
#rad .rv .bn span{font-size:5cqh;color:#fff;background:var(--c);padding:.4cqh 3cqh;border-radius:1cqh;box-shadow:0 .7cqh 0 #0007}
#rad .tease{position:absolute;left:50%;bottom:1.5%;transform:translateX(-50%);font-size:7cqh;color:#ffd400;-webkit-text-stroke:.35cqh #111;paint-order:stroke fill;opacity:0;z-index:4;white-space:nowrap}
#rad .fly{position:absolute;border-radius:50%;background:#4fc3f7 center/cover;box-shadow:0 0 0 .45cqh #111;z-index:7}
`;

function aufbauen() {
  if (el) return;
  const st = document.createElement('style'); st.textContent = CSS; document.head.append(st);
  el = document.createElement('div'); el.id = 'rad';
  el.innerHTML = `${[0, 1].map(i => `<div class="tm ${i ? 'r' : 'l'}" style="--c:${TEAMS[i].c}"><h3>${TEAMS[i].n}</h3>${'<div class="sl"><i></i><b></b></div>'.repeat(5)}</div>`).join('')}
  <div class="ww"><div class="wheel"></div><div class="hub"><img src="./img/logo.png" alt=""></div>
   <svg class="ptr" viewBox="0 0 90 130"><path d="M45 128 L8 30 A40 40 0 1 1 82 30 Z" fill="#ffd400" stroke="#111" stroke-width="7" stroke-linejoin="round"/><circle cx="45" cy="34" r="13" fill="#111"/></svg></div>
  <div class="tease"></div>
  <div class="rv"><div class="ci"><div class="sp"></div><div class="fc"></div></div><div class="bn"><b></b><span></span></div></div>`;
  document.getElementById('stage').append(el);
}

// Rad (Felder, Gesichter, Namen) für den aktuellen Zustand zeichnen
function zeichnen() {
  const N = S.lay.length, seg = 360 / N, w = el.querySelector('.wheel');
  const pt = (a, r) => [r * Math.sin(a * Math.PI / 180), -r * Math.cos(a * Math.PI / 180)].map(v => v.toFixed(1)).join(' ');
  let svg = `<svg viewBox="-500 -500 1000 1000"><defs><pattern id="hz" width="60" height="60" patternUnits="userSpaceOnUse" patternTransform="rotate(45)"><rect width="60" height="60" fill="#e0101e"/><rect width="30" height="60" fill="#111"/></pattern></defs>
   <circle r="498" fill="#111"/><circle r="486" fill="#ffb300"/><circle r="452" fill="#111"/>`;
  S.lay.forEach((n, i) => {
    const a0 = (i - .5) * seg, a1 = (i + .5) * seg;
    const fill = n === 'Strafe' ? 'url(#hz)' : (i % 2 ? '#1e88e5' : '#4fb3f6');
    svg += `<path d="M0 0 L${pt(a0, 444)} A444 444 0 0 1 ${pt(a1, 444)} Z" fill="${fill}" stroke="#fff" stroke-width="6"/>`;
  });
  for (let i = 0; i < N * 2; i++) svg += `<circle class="bulb" cx="${pt(i * seg / 2, 469).split(' ')[0]}" cy="${pt(i * seg / 2, 469).split(' ')[1]}" r="10" fill="#fff8d0" stroke="#111" stroke-width="3" style="opacity:${i % 2 ? .35 : 1}"/>`;
  svg += '</svg>';
  w.innerHTML = svg + S.lay.map((n, i) => {
    const a = i * seg, r = Math.PI / 180, x = 50 + 31 * Math.sin(a * r), y = 50 - 31 * Math.cos(a * r);
    const nx = 50 + 41.3 * Math.sin(a * r), ny = 50 - 41.3 * Math.cos(a * r);
    const cls = n === 'Strafe' ? 'st' : (S.team[n] !== undefined ? 't' + S.team[n] : '');
    return `<div class="f ${cls}" data-i="${i}" style="left:${x}%;top:${y}%;transform:rotate(${a}deg);background-image:url(${bild(n)})"></div>
      <div class="nm ${n === 'Strafe' ? 'st' : ''}" style="left:${nx}%;top:${ny}%;transform:translateY(-50%) rotate(${a}deg)">${n === 'Strafe' ? 'STRAFE' : n.toUpperCase()}</div>${n === 'Strafe' ? `<div class="mn" style="left:${50 + 20.6 * Math.sin(a * r)}%;top:${50 - 20.6 * Math.cos(a * r)}%;transform:translateY(-50%) rotate(${a}deg)">${C.strafe.name.toUpperCase()}</div>` : ''}`;
  }).join('');
  gsap.set(w, { rotation: S.R });
  slots();
}
function slots(neu) {
  [0, 1].forEach(t => {
    const L = C.ablauf.slice(0, S.k).filter(a => a.team === t);
    el.querySelectorAll(`.tm.${t ? 'r' : 'l'} .sl`).forEach((s, i) => {
      const a = L[i]; s.classList.toggle('on', !!a);
      s.querySelector('i').style.backgroundImage = a ? `url(${bild(a.name)})` : '';
      s.querySelector('b').textContent = a ? a.name.toUpperCase() : '';
      if (a && neu === a.name) gsap.from(s, { scale: 1.25, duration: .6, ease: 'back.out(3)' });
    });
  });
}

// --- Drehen ---
let lastIdx = null, lastTick = 0, bulbT;
function onUpd() {
  const w = el.querySelector('.wheel'), R = gsap.getProperty(w, 'rotation'), N = S.lay.length;
  S.R = R; const i = mod(Math.round(-R / (360 / N)), N);
  if (i !== lastIdx) {
    lastIdx = i; const now = performance.now();
    if (now - lastTick > 45) { lastTick = now; play('tick'); }
    gsap.fromTo(el.querySelector('.ptr'), { rotation: -22 }, { rotation: 0, duration: .25, ease: 'elastic.out(1,.4)', overwrite: true });
  }
}
const W = () => el.querySelector('.wheel');
const dreh = (to, d, ease) => tw(W(), { rotation: to, duration: d, ease, onUpdate: onUpd });
function ziel(idx, turns) { // kleinste Rotation >= R+turns*360, bei der Feld idx oben steht
  const N = S.lay.length, base = -idx * 360 / N;
  return base + 360 * Math.ceil((S.R + turns * 360 - base) / 360);
}
function blink(on) {
  clearInterval(bulbT); if (!on) return; let f = 0;
  bulbT = setInterval(() => { f ^= 1; el.querySelectorAll('.bulb').forEach((b, i) => b.style.opacity = (i + f) % 2 ? .35 : 1); }, 140);
}
async function tease(idx) {
  play('fz'); el.querySelector('.tease').textContent = `ZUR STRAFE MIT ${C.strafe.name.toUpperCase()}!`;
  const f = el.querySelector(`.f[data-i="${idx}"]`);
  gsap.fromTo(el.querySelector('.tease'), { opacity: 0, scale: .4 }, { opacity: 1, scale: 1, duration: .35, ease: 'back.out(3)' });
  gsap.to(f, { scale: 1.18, duration: .18, yoyo: true, repeat: 5 });
}
const teaseAus = () => gsap.to(el.querySelector('.tease'), { opacity: 0, duration: .25 });
async function tauschen(a, b) { // Fotos von Feld a und b fliegen übers Rad und tauschen die Plätze
  const fa = el.querySelector(`.f[data-i="${a}"]`), fb = el.querySelector(`.f[data-i="${b}"]`);
  const pa = { left: fa.style.left, top: fa.style.top }, pb = { left: fb.style.left, top: fb.style.top };
  const ra = gsap.getProperty(fa, 'rotation'), rb = gsap.getProperty(fb, 'rotation');
  [fa, fb].forEach(f => f.style.zIndex = 5); play('fz');
  const T = gsap.timeline();
  T.to([fa, fb], { scale: 1.6, duration: .35, ease: 'back.out(2)' })
   .to(fa, { ...pb, rotation: rb, duration: 1.1, ease: 'power2.inOut' }, '>')
   .to(fb, { ...pa, rotation: ra, duration: 1.1, ease: 'power2.inOut' }, '<')
   .to([fa, fb], { scale: 1, duration: .35, ease: 'back.out(3)' });
  await T;
  [S.lay[a], S.lay[b]] = [S.lay[b], S.lay[a]];
  zeichnen();
}
async function enthuellen(P) {
  const rv = el.querySelector('.rv'), T = TEAMS[P.team];
  rv.style.setProperty('--c', T.c); rv.querySelector('.fc').style.backgroundImage = `url(${bild(P.name)})`;
  rv.querySelector('.bn b').textContent = P.name.toUpperCase(); rv.querySelector('.bn span').textContent = T.n;
  rv.style.display = 'grid'; play('punkt');
  const sp = rv.querySelector('.sp'), spin = gsap.to(sp, { rotation: 360, duration: 6, ease: 'none', repeat: -1 });
  gsap.fromTo(rv.querySelector('.ci'), { scale: 0, rotation: -25 }, { scale: 1, rotation: 0, duration: .7, ease: 'back.out(1.8)' });
  gsap.fromTo(rv.querySelector('.bn'), { y: '30cqh', opacity: 0 }, { y: 0, opacity: 1, duration: .5, delay: .35, ease: 'back.out(2)' });
  await wait(3.2);
  // Gesicht fliegt in den Team-Slot
  const stage = document.getElementById('stage').getBoundingClientRect();
  const slot = el.querySelectorAll(`.tm.${P.team ? 'r' : 'l'} .sl`)[C.ablauf.slice(0, S.k).filter(a => a.team === P.team).length];
  const a = rv.querySelector('.fc').getBoundingClientRect(), b = slot.querySelector('i').getBoundingClientRect();
  const fly = document.createElement('div'); fly.className = 'fly'; fly.style.backgroundImage = `url(${bild(P.name)})`;
  const box = r => ({ left: (r.left - stage.left) + 'px', top: (r.top - stage.top) + 'px', width: r.width + 'px', height: r.height + 'px' });
  Object.assign(fly.style, box(a)); el.append(fly);
  gsap.to(rv, { opacity: 0, duration: .3, onComplete: () => { rv.style.display = 'none'; gsap.set(rv, { opacity: 1 }); spin.kill(); } });
  await tw(fly, { ...box(b), duration: .8, ease: 'power3.inOut' }); fly.remove();
}

async function drehen() {
  if (busy || S.k >= C.ablauf.length) return;
  busy = true; blink(true);
  const P = plan(S.lay, S.k), N = S.lay.length, seg = 360 / N, t = P.t, s = S.lay.indexOf('Strafe');
  const r = x => x + (Math.random() - .5) * seg * .3; // bleibt innerhalb des Ziel-Felds
  play('fz');
  switch (P.trick) {
    case 'knapp': {
      const F = ziel(t, 5); await dreh(F - seg / 2 - .7, 7, 'power4.out'); await wait(1.3);
      await dreh(F - seg / 2 + 1.4, 1.5, 'power1.inOut'); break;
    }
    case 'zurueck': {
      const F = ziel(t, 5); await dreh(F + seg * .78, 6.5, 'power4.out'); await wait(.55);
      await dreh(F + seg * .12, 1.1, 'elastic.out(1,.35)'); break;
    }
    case 'turbo': case 'strafeTurbo': {
      if (P.trick === 'turbo') {
        const st = S.lay[mod(t + 2, N)] === 'Strafe' ? 3.6 : 2.6; // Kriechpause nie auf dem Strafe-Feld
        const F0 = ziel(t, 3) - seg * st; await dreh(F0, 6, 'power3.out'); await dreh(F0 + seg * .3, 1.6, 'sine.out'); await wait(.5);
      } else { // kriecht bis an die Strafe-Kante, bleibt fast stehen – dann Turbo
        const Fs = ziel(s, 5) - seg / 2; await dreh(Fs - seg * .35, 6.5, 'power3.out'); tease(s);
        await dreh(Fs - .9, 2.2, 'sine.out'); await wait(.9); teaseAus();
      }
      await dreh(S.R + 540, 1.5, 'power2.in'); await dreh(r(ziel(t, 2)), 4.2, 'power3.out'); break;
    }
    case 'tausch': {
      await dreh(r(ziel(P.p, 5)), 7, 'power4.out'); await wait(1.3);
      blink(false); await tauschen(P.p, t); await wait(.4); break;
    }
    case 'strafeZurueck': {
      const F = ziel(t, 5); await dreh(F + seg * .95, 7, 'power4.out'); tease(s); await wait(1.6); teaseAus();
      await dreh(F + seg * .1, 1.2, 'elastic.out(1,.35)'); break;
    }
    case 'strafeKnapp': {
      const F = ziel(t, 5); await dreh(F - seg / 2 - .8, 7.5, 'power4.out'); tease(s); await wait(1.8);
      await dreh(F - seg / 2 + 1.5, 1.6, 'power1.inOut'); teaseAus(); break;
    }
    default: await dreh(r(ziel(t, 5)), 6.5, 'power4.out');
  }
  blink(false); await wait(.5);
  const idx = S.lay.indexOf(P.name);
  gsap.to(el.querySelector(`.f[data-i="${idx}"]`), { scale: 1.3, duration: .2, yoyo: true, repeat: 3 });
  await wait(.8);
  await enthuellen(P);
  S.team[P.name] = P.team; S.k++;
  zeichnen(); slots(P.name);
  send({ t: 'radstate', k: S.k });
  busy = false;
}

export async function rad(m, tx) {
  await cfg(); aufbauen(); if (tx) send = tx;
  if (m.cmd === 'close') return radStop();
  const k = Math.max(0, Math.min(C.ablauf.length, m.k | 0));
  if (!S || (!busy && S.k !== k)) { S = zustand(k); zeichnen(); }
  if (el.style.display !== 'block') { el.style.display = 'block'; gsap.fromTo(el.querySelector('.ww'), { scale: .3, rotation: -90 }, { scale: 1, rotation: 0, duration: .9, ease: 'back.out(1.6)' }); }
  if (m.cmd === 'spin') drehen();
}
export function radStop() { if (!el) return; el.style.display = 'none'; blink(false); }
