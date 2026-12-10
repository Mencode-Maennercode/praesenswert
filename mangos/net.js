// Ersetzt die WebSocket-Verbindung der lokalen Version durch Polling gegen api.php.
// Gleiche Schnittstelle (readyState, send, onopen, onmessage, onclose), damit tv.html/ipad.html unverändert bleiben.
class PollWS {
  constructor() {
    this.readyState = 0; this.role = ''; this.since = null; this.sv = -1; this.tv = -1; this.fails = 0;
    this.cid = Math.random().toString(36).slice(2, 12);
    this.chain = Promise.resolve();
    setTimeout(() => this.tick(), 0);
  }
  emit(m) { this.onmessage && this.onmessage({ data: JSON.stringify(m) }); }
  async tick() {
    if (this.readyState > 1) return;
    try {
      const q = `api.php?a=poll&role=${this.role}&cid=${this.cid}&since=${this.since ?? ''}&_=${Date.now()}`;
      const r = await (await fetch(q, { cache: 'no-store' })).json();
      this.fails = 0;
      if (this.readyState === 0) { this.readyState = 1; this.since = r.last; this.onopen && this.onopen(); }
      else { this.since = r.last; r.msgs.forEach(m => this.emit(m)); }
      if (this.role && r.sv !== this.sv) { this.sv = r.sv; this.emit({ t: 'stand', stand: r.stand }); }
      if (this.role && r.tv !== this.tv) { this.tv = r.tv; this.emit({ t: 'clients', tv: r.tv }); }
    } catch (e) {
      if (++this.fails >= 4 && this.readyState === 1) return this.close();
      if (this.readyState === 0 && this.fails >= 4) return this.close();
    }
    setTimeout(() => this.tick(), document.hidden ? 1500 : 250);
  }
  send(raw) {
    const m = JSON.parse(raw);
    if (m.t === 'hello') { this.role = m.role; this.sv = -1; this.tv = -1; return; }
    this.chain = this.chain.then(() => fetch('api.php?a=send', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: raw })).catch(() => {});
  }
  close() { if (this.readyState > 1) return; this.readyState = 3; this.onclose && this.onclose(); }
}
window.PollWS = PollWS;
