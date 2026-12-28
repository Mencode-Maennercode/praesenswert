/*
 * Liest die Termine aus dem Teil der Adresse hinter „#“ und macht daraus eine Kalenderdatei mit allen Terminen.
 * Nichts davon verlaesst das Handy. Gegenstueck: praxis-app/shared/handykalender.ts (Fassung 1).
 */
(function (g) {
  'use strict'
  var START = Date.UTC(2026, 0, 1)

  /** { praxis, telefon, termine: [{ ms, dauer, ort }] } - oder null, wenn der Code beschaedigt ist. */
  function lies(hash) {
    try {
      var roh = atob(hash.replace(/^#/, '').replace(/-/g, '+').replace(/_/g, '/'))
      var t = new TextDecoder('utf-8', { fatal: true }).decode(Uint8Array.from(roh, function (c) { return c.charCodeAt(0) })).split('~')
      if (t[0] !== '1' || t.length !== 5) return null
      var orte = t[3].split('|')
      var termine = t[4].split(',').map(function (x) {
        var m = /^([0-9a-z]{1,6})\.([0-9a-z]{1,3})(?:\.([0-9a-z]))?$/.exec(x)
        if (!m) throw new Error('Termin')
        return { ms: START + parseInt(m[1], 36) * 60000, dauer: parseInt(m[2], 36), ort: orte[parseInt(m[3] || '0', 36)] || '' }
      })
      return { praxis: t[1].slice(0, 80), telefon: t[2].slice(0, 40), termine: termine.slice(0, 60) }
    } catch (e) { return null }
  }

  function zwei(n) { return (n < 10 ? '0' : '') + n }
  /** Die Uhrzeit der Praxis; `ms` traegt sie als UTC, damit das Handy nichts umrechnet. */
  function zeit(ms) {
    var d = new Date(ms)
    return d.getUTCFullYear() + zwei(d.getUTCMonth() + 1) + zwei(d.getUTCDate()) + 'T' + zwei(d.getUTCHours()) + zwei(d.getUTCMinutes()) + '00'
  }
  function text(t) { return t.replace(/[\r\n]+/g, ' ').replace(/\\/g, '\\\\').replace(/([;,])/g, '\\$1') }
  /** RFC 5545 3.1: hoechstens 75 Oktette je Zeile, Fortsetzung mit Leerzeichen; Umlaute nie zerteilen. */
  function falte(z) {
    var aus = '', n = 0
    Array.from(z).forEach(function (c) {
      var b = new TextEncoder().encode(c).length
      if (n + b > 74) { aus += '\r\n '; n = 1 }
      aus += c; n += b
    })
    return aus
  }

  function ics(d, termine) {
    var jetzt = new Date().toISOString().slice(0, 19).replace(/[-:]/g, '') + 'Z'
    var z = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Mobile Praxis//Termine//DE', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH',
      'BEGIN:VTIMEZONE', 'TZID:Europe/Berlin',
      'BEGIN:DAYLIGHT', 'TZOFFSETFROM:+0100', 'TZOFFSETTO:+0200', 'TZNAME:CEST', 'DTSTART:19700329T020000', 'RRULE:FREQ=YEARLY;BYMONTH=3;BYDAY=-1SU', 'END:DAYLIGHT',
      'BEGIN:STANDARD', 'TZOFFSETFROM:+0200', 'TZOFFSETTO:+0100', 'TZNAME:CET', 'DTSTART:19701025T030000', 'RRULE:FREQ=YEARLY;BYMONTH=10;BYDAY=-1SU', 'END:STANDARD',
      'END:VTIMEZONE']
    // Dieselbe Kennung beim zweiten Scan, damit ein Kalender den Termin wiedererkennen kann.
    var kern = 0
    Array.from(d.praxis).forEach(function (c) { kern = (kern * 31 + c.codePointAt(0)) >>> 0 })
    termine.forEach(function (t) {
      z.push('BEGIN:VEVENT', 'UID:' + zeit(t.ms) + '-' + kern.toString(36) + '@mobile-praxis', 'DTSTAMP:' + jetzt,
        'DTSTART;TZID=Europe/Berlin:' + zeit(t.ms), 'DTEND;TZID=Europe/Berlin:' + zeit(t.ms + t.dauer * 60000), 'SUMMARY:' + text('Termin ' + d.praxis))
      if (t.ort) z.push('LOCATION:' + text(t.ort))
      if (d.telefon) z.push('DESCRIPTION:' + text('Absagen: Tel. ' + d.telefon))
      z.push('END:VEVENT')
    })
    z.push('END:VCALENDAR')
    return z.map(falte).join('\r\n') + '\r\n'
  }
  /** Als data-Adresse: So oeffnet Safari die Kalenderansicht, und Android laedt die Datei fuer die Kalender-App. */
  function adresse(d, termine) { return 'data:text/calendar;charset=utf-8,' + encodeURIComponent(ics(d, termine)) }

  g.HandyTermine = { lies: lies, ics: ics }
  if (typeof document === 'undefined') return

  var id = function (x) { return document.getElementById(x) }
  function zeige() {
    var d = lies(location.hash)
    id('liste').textContent = ''
    ;['alle', 'hilfe', 'liste'].forEach(function (x) { id(x).hidden = !d })
    if (!d) {
      id('stand').textContent = 'Der QR-Code konnte nicht gelesen werden. Bitte noch einmal scannen oder die Praxis fragen.'
      return
    }
    var viele = d.termine.length > 1
    var ios = /iphone|ipad|ipod/i.test(navigator.userAgent) || (/macintosh/i.test(navigator.userAgent) && navigator.maxTouchPoints > 1)
    var safari = !/crios|fxios|edgios|opt\/|gsa\//i.test(navigator.userAgent)
    id('praxis').textContent = d.praxis
    id('stand').textContent = viele ? 'Ihre ' + d.termine.length + ' Termine' : 'Ihr Termin'
    var alle = id('alle')
    alle.textContent = viele ? 'Alle ' + d.termine.length + ' Termine in meinen Kalender' : 'Termin in meinen Kalender'
    alle.href = adresse(d, d.termine)
    alle.download = 'Termine.ics'
    id('hilfe').textContent = ios
      ? safari ? 'Danach ' + (viele ? '„Alle hinzufügen“' : '„Hinzufügen“') + ' antippen.' : 'Bitte diese Seite in Safari öffnen – andere Browser geben auf dem iPhone keine Termine weiter.'
      : 'Danach die Datei „Termine.ics“ öffnen und im Kalender speichern.' + (viele ? ' Übernimmt Ihr Handy nur einen Termin, die übrigen unten einzeln antippen.' : '')
    d.termine.forEach(function (t) {
      var li = document.createElement('li'), s = document.createElement('span'), w = document.createElement('strong')
      var tag = new Date(t.ms).toLocaleDateString('de-DE', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric', timeZone: 'UTC' })
      var uhr = new Date(t.ms)
      w.textContent = tag
      s.append(w, zwei(uhr.getUTCHours()) + ':' + zwei(uhr.getUTCMinutes()) + ' Uhr' + (t.ort ? ' · ' + t.ort : ''))
      li.append(s)
      if (viele) {
        var a = document.createElement('a')
        a.textContent = 'einzeln'
        a.setAttribute('aria-label', tag + ' einzeln speichern')
        a.href = adresse(d, [t])
        a.download = 'Termin.ics'
        li.append(a)
      }
      id('liste').append(li)
    })
  }
  addEventListener('hashchange', zeige)
  zeige()
})(typeof window === 'undefined' ? globalThis : window)
