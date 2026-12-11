// Outro (70 s): Schlag-den-Star-Siegerfoto mit absichtlich schlecht aufgeklebten Rad-Köpfen
// des Siegerteams -> Zoom in den Geldkoffer -> Montage aus Marcels noch ungenutzten Fotos/Videos.
// Start vom iPad: {t:'show', outro:0|1}  (0 = Rot, 1 = Blau)
const IMG_W = 960, IMG_H = 1213;
// Gesichter im Originalfoto (Pixel im 960x1213-Bild): Mitte x/y, Breite, Drehung
const SLOTS = [
  { x: 182, y: 676, w: 165, r: -8 },   // links, rotes Shirt
  { x: 384, y: 668, w: 120, r: 14 },   // blond, halb verdeckt
  { x: 600, y: 585, w: 100, r: 4, z: 3 },    // Mann mit Brille hinten
  { x: 662, y: 684, w: 128, r: -12 },  // Mitte, blaues Top
  { x: 768, y: 640, w: 150, r: 10 },   // rechts
];
const CASE = { x: 445, y: 245 };       // Kofferzentrum für den Zoom
const FOTOS = Array.from({ length: 23 }, (_, i) => `./media/outro/o${String(i + 1).padStart(2, '0')}.jpg`);
// ton: Originalton abspielen, Musik wird dafür leiser
const VIDS = [{ n: 1, ton: true }, { n: 2 }, { n: 3 }, { n: 4, ton: true }].map(v => ({ src: `./media/outro/v${v.n}.mp4`, ton: !!v.ton }));
const FARBE = ['#e0101e', '#1c63e8'], TEAMNAME = ['TEAM ROT', 'TEAM BLAU'];

let root = null, tl = null, audio = null, pend = [], sync = null;
// Timeline läuft an der Musik entlang, damit Bild und Ton nie auseinanderlaufen
// Ton: EINE vorgemischte Spur (Musik + Clip-Originalton, scripts/outro-mix.sh), Clips laufen stumm.
// Safari/AirPlay spielt zwei Tonquellen gleichzeitig nicht zuverlässig. Abgespielt über denselben Player wie die Intro-Musik.
import { media, go } from './sounds.js?v=mxj87h82';
const el = (tag, css, html = '') => { const e = document.createElement(tag); if (css) e.style.cssText = css; e.innerHTML = html; return e; };

export function outroStop() {
  if (sync) { gsap.ticker.remove(sync); sync = null; }
  if (tl) { tl.kill(); tl = null; }
  pend.forEach(clearTimeout); pend = [];
  if (audio) { audio.pause(); audio = null; }
  if (root) { gsap.killTweensOf(root.querySelectorAll('*')); root.remove(); root = null; }
}

export async function outro(team = 0) {
  outroStop();
  const rad = (await (await fetch('api.php?a=config')).json()).rad;
  const namen = rad.ablauf.filter(a => a.team === team).map(a => a.name);
  const koepfe = namen.map(n => './media/rad/' + rad.personen[n]);

  root = el('div', 'position:fixed;inset:0;z-index:60;background:#000;overflow:hidden;font-family:Impact,"Arial Black",sans-serif');
  document.body.appendChild(root);

  // ---------- Szene 1: Siegerfoto ----------
  const s1 = el('div', 'position:absolute;inset:0');
  s1.appendChild(el('div', `position:absolute;inset:-5%;background:url(./img/outro_src.png) center/cover;filter:blur(28px) brightness(.55)`));
  const h = innerHeight * 0.96, sc = h / IMG_H, w = IMG_W * sc;
  const bild = el('div', `position:absolute;left:50%;top:50%;width:${w}px;height:${h}px;margin:${-h / 2}px 0 0 ${-w / 2}px;transform-origin:${CASE.x * sc}px ${CASE.y * sc}px`);
  bild.appendChild(el('img', 'position:absolute;inset:0;width:100%;height:100%;box-shadow:0 0 60px #000a', ''));
  bild.firstChild.src = './img/outro_src.png';
  // Koffer als eigene "Papp"-Ebene, wackelt hoch/runter
  const koffer = el('div', `position:absolute;inset:0;background:url(./img/outro_src.png) 0 0/100% 100%;clip-path:polygon(26% 7%,59% 5%,66% 26%,64% 30%,32% 36%,28% 31%)`);
  bild.appendChild(koffer);
  // Instagram-Pfeil rechts überdecken
  bild.appendChild(el('div', `position:absolute;left:${880 * sc}px;top:${565 * sc}px;width:${70 * sc}px;height:${70 * sc}px;border-radius:50%;background:#c9a58c;filter:blur(6px)`));
  // Köpfe: billig ausgeschnitten (Ellipse, weißer Bastelrand)
  const kopfEls = SLOTS.map((s, i) => {
    const src = koepfe[i % koepfe.length], fw = s.w * sc * 1.18, fh = fw * 1.28;
    const k = el('div', `z-index:${s.z || 1};position:absolute;left:${s.x * sc - fw / 2}px;top:${s.y * sc - fh / 2}px;width:${fw}px;height:${fh}px;border-radius:50% 47% 52% 45%/55% 50% 48% 46%;overflow:hidden;border:${Math.max(2, fw * .03)}px solid #fff;box-shadow:3px 4px 6px #0008;transform:rotate(${s.r}deg) scale(0)`);
    const img = el('img', `position:absolute;width:${fw * 768 / 330}px;left:${-fw * 192 / 330}px;top:${-fw * 120 / 330}px`);
    img.src = src; k.appendChild(img); bild.appendChild(k); return k;
  });
  s1.appendChild(bild);
  // Lichtstrahlen-Flackern
  const blitz = el('div', 'position:absolute;inset:0;background:radial-gradient(circle at 30% 10%,#9cf8,transparent 45%),radial-gradient(circle at 80% 5%,#9cf6,transparent 40%);mix-blend-mode:screen;opacity:0');
  s1.appendChild(blitz);
  // Banner
  const banner = el('div', `position:absolute;left:50%;bottom:6vh;padding:1.2vh 4vh;background:linear-gradient(#ffe14a,#f6a800);color:#111;font-size:7vh;letter-spacing:.04em;border-radius:1.4vh;box-shadow:0 .8vh 0 #a35d00,0 0 50px #000;white-space:nowrap;opacity:0`,
    `<span style="color:${FARBE[team]};-webkit-text-stroke:.25vh #111">${TEAMNAME[team]}</span> SCHLÄGT DIE MANGO!`);
  s1.appendChild(banner);
  const namenZ = el('div', `position:absolute;left:0;right:0;top:3vh;text-align:center;color:#fff;font-size:4vh;text-shadow:0 .4vh 1vh #000;opacity:0`, namen.join(' · '));
  s1.appendChild(namenZ);
  root.appendChild(s1);

  // ---------- Szene 2: Montage ----------
  const s2 = el('div', 'position:absolute;inset:0;opacity:0;background:radial-gradient(ellipse at 50% 120%,#1c63e8 0%,#061433 55%,#000 100%)');
  const strahlen = el('div', 'position:absolute;inset:-50%;background:repeating-conic-gradient(from 0deg,#ffffff10 0 6deg,transparent 6deg 18deg);');
  s2.appendChild(strahlen);
  const buehne = el('div', 'position:absolute;inset:0');
  s2.appendChild(buehne);
  root.appendChild(s2);

  // ---------- Szene 3: Ende ----------
  const s3 = el('div', 'position:absolute;inset:0;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:3vh;opacity:0;background:#000');
  s3.appendChild(el('img', 'height:42vh'));
  s3.firstChild.src = './img/schlag_cut.png';
  s3.appendChild(el('div', 'color:#ffe14a;font-size:8vh;text-shadow:0 .6vh 0 #a35d00', 'FROHE WEIHNACHTEN, MANGOS! 🥭'));
  root.appendChild(s3);

  audio = media('intro');
  tl = gsap.timeline();
  go(audio, './sounds/outro_mix.mp3').then(() => {
    if (!tl || !audio) return;
    tl.pause(); const a = audio;
    sync = () => { if (a.paused || a.ended) { gsap.ticker.remove(sync); sync = null; tl && tl.play(); return; } tl.time(a.currentTime); };
    gsap.ticker.add(sync);
  });
  // Szene 1 (0–12 s)
  tl.fromTo(bild, { scale: 1.15, opacity: 0 }, { scale: 1, opacity: 1, duration: 1.2, ease: 'power2.out' }, 0);
  kopfEls.forEach((k, i) => tl.to(k, { scale: 1, duration: .35, ease: 'back.out(3)' }, 1.3 + i * .35));
  tl.to(namenZ, { opacity: 1, duration: .5 }, 3.3);
  tl.fromTo(banner, { xPercent: -50, opacity: 0, y: '6vh', scale: .6 }, { xPercent: -50, opacity: 1, y: 0, scale: 1, duration: .6, ease: 'back.out(2)' }, 3.6);
  // Stop-Motion-Wackeln (absichtlich ruckelig: steps)
  kopfEls.forEach((k, i) => tl.to(k, { y: '-=' + (6 + i * 2), rotation: '+=' + (i % 2 ? 7 : -7), duration: .32, ease: 'steps(2)', yoyo: true, repeat: 23 }, 2 + i * .1));
  tl.to(koffer, { y: -14, duration: .32, ease: 'steps(2)', yoyo: true, repeat: 25 }, 1.8);
  tl.to(bild, { rotation: 1.2, duration: .64, ease: 'steps(3)', yoyo: true, repeat: 13 }, 2);
  tl.to(blitz, { opacity: .9, duration: .12, yoyo: true, repeat: 17, repeatDelay: .4 }, 1);
  // Zoom in den Koffer (11–14 s)
  tl.to([banner, namenZ], { opacity: 0, duration: .3 }, 11);
  tl.to(bild, { scale: 14, rotation: 0, duration: 2.6, ease: 'power3.in' }, 11.2);
  tl.to(s1, { opacity: 0, duration: .4 }, 13.5);
  tl.to(s2, { opacity: 1, duration: .4 }, 13.5);
  tl.to(strahlen, { rotation: 360, duration: 60, ease: 'none' }, 13.5);

  // Montage-Plan: 23 Fotos, Videos nach Foto 4/10/16/22
  const plan = []; let v = 0;
  FOTOS.forEach((f, i) => { plan.push({ f }); if ([3, 9, 15, 21].includes(i) && v < VIDS.length) plan.push({ v: VIDS[v].src, ton: VIDS[v++].ton }); });
  let t = 14;
  plan.forEach((p, i) => {
    const dur = p.v ? 5.2 : 1.42;
    const t0 = t; tl.call(() => zeige(buehne, p, dur, i, t0), null, t);
    t += dur;
  });
  // Ende (≈66 s)
  tl.to(s2, { opacity: 0, duration: .5 }, 66.2);
  tl.fromTo(s3, { opacity: 0, scale: 1.2 }, { opacity: 1, scale: 1, duration: .8, ease: 'power2.out' }, 66.4);
  // bleibt auf „Frohe Weihnachten“ stehen, Musik blendet in der Mix-Datei aus (70–76 s)
}

function zeige(buehne, p, dur, i, t0) {
  const alt = [...buehne.children];
  alt.forEach(a => gsap.to(a, { opacity: 0, scale: .9, duration: .35, onComplete: () => a.remove() }));
  const rot = (i % 2 ? 1 : -1) * (2 + (i * 7) % 5);
  if (p.v) {
    const box = el('div', 'position:absolute;inset:0');
    const bg = el('video', 'position:absolute;inset:0;width:100%;height:100%;object-fit:cover;filter:blur(30px) brightness(.5)');
    const fg = el('video');
    fg.style.cssText = 'position:absolute;left:50%;top:50%;height:88vh;max-width:none;border:1.2vh solid #fff;box-shadow:0 2vh 5vh #000c';
    bg.src = p.v; bg.muted = true; bg.playsInline = true; bg.play().catch(() => {});
    fg.src = p.v; fg.muted = true; fg.playsInline = true; fg.play().catch(() => {});
    // Bild an die Tonspur angleichen (Clip-Ton steckt im Mix), falls das Video verzögert startet
    if (p.ton) fg.addEventListener('playing', () => { const a = audio; if (a && !a.paused) { const soll = a.currentTime - t0; if (Math.abs(fg.currentTime - soll) > .15) fg.currentTime = Math.max(0, soll); } }, { once: true });
    box.append(bg, fg); buehne.appendChild(box);
    gsap.fromTo(box, { opacity: 0 }, { opacity: 1, duration: .3 });
    // Zentrieren über xPercent (CSS-translate + GSAP rechnet in Safari mit Videobreite 0 = schief)
    gsap.killTweensOf(fg);
    gsap.fromTo(fg, { xPercent: -50, yPercent: -50, x: 0, y: 0, scale: .7, rotation: rot * 2 }, { xPercent: -50, yPercent: -50, x: 0, y: 0, scale: 1, rotation: rot / 2, duration: .5, ease: 'back.out(1.6)' });
    return;
  }
  const card = el('div', `position:absolute;left:50%;top:50%;padding:1.4vh 1.4vh 5vh;background:#fff;box-shadow:0 2vh 5vh #000c`);
  const img = el('img', 'display:block;max-width:82vw;max-height:76vh');
  const clip = el('div', 'overflow:hidden'); img.src = p.f; clip.appendChild(img); card.appendChild(clip); buehne.appendChild(card);
  const von = [['-120vw', 0], ['120vw', 0], [0, '-120vh'], [0, '120vh']][i % 4];
  gsap.fromTo(card, { x: von[0], y: von[1], xPercent: -50, yPercent: -50, rotation: rot * 4, scale: .8 },
    { x: 0, y: 0, rotation: rot, scale: 1, duration: .45, ease: 'power3.out' });
  gsap.to(img, { scale: 1.08, duration: dur + .4, ease: 'none', transformOrigin: i % 2 ? '30% 40%' : '70% 60%' });
}
