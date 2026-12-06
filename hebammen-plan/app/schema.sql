-- Dienstplan Hebammen – SQLite-Schema (Version 1)
PRAGMA foreign_keys = ON;

CREATE TABLE settings (
  key   TEXT PRIMARY KEY,
  value TEXT NOT NULL
);

CREATE TABLE staff (
  id             INTEGER PRIMARY KEY,
  name           TEXT NOT NULL,
  first_name     TEXT NOT NULL DEFAULT '',
  last_name      TEXT NOT NULL DEFAULT '',
  photo          TEXT,                          -- Dateiname in /team/
  active         INTEGER NOT NULL DEFAULT 1,
  scope_type     TEXT NOT NULL DEFAULT 'percent' CHECK (scope_type IN ('percent','shifts')),
  scope_value    REAL NOT NULL DEFAULT 100,     -- Prozent bzw. Dienste/Monat
  vacation_days  REAL NOT NULL DEFAULT 54,
  vacation_carry REAL NOT NULL DEFAULT 0,       -- Resturlaub Vorjahr
  rhythm         TEXT,                          -- z. B. '6/6'
  rhythm_anchor  TEXT,                          -- Startdatum des Rhythmus
  max_nights     INTEGER,                       -- NULL = Standard aus Einstellungen
  note           TEXT NOT NULL DEFAULT '',
  password_hash  TEXT,                          -- nur Login-Modus 'personal'
  email          TEXT NOT NULL DEFAULT '',      -- optional: Ziel für das Initialpasswort
  must_change    INTEGER NOT NULL DEFAULT 0,    -- 1 = Initial-/Admin-Passwort, beim ersten Login ersetzen
  sort           INTEGER NOT NULL DEFAULT 0,
  created_at     INTEGER NOT NULL,
  updated_at     INTEGER NOT NULL
);

CREATE TABLE shift_types (
  id            INTEGER PRIMARY KEY,
  code          TEXT NOT NULL,                  -- Kürzel für Druck, z. B. 'F'
  name          TEXT NOT NULL,
  start_time    TEXT NOT NULL,                  -- 'HH:MM'
  end_time      TEXT NOT NULL,                  -- 'HH:MM' (kleiner/gleich Start = über Mitternacht)
  rest_relevant INTEGER NOT NULL DEFAULT 1,     -- zählt für 11-h-Ruhezeit
  staffing      TEXT NOT NULL DEFAULT '[1,1,1,1,1,1,1]', -- Besetzung Mo..So
  color         TEXT NOT NULL DEFAULT '#888888',
  sort          INTEGER NOT NULL DEFAULT 0,
  active        INTEGER NOT NULL DEFAULT 1
);

CREATE TABLE absences (
  id         INTEGER PRIMARY KEY,
  staff_id   INTEGER NOT NULL REFERENCES staff(id) ON DELETE CASCADE,
  kind       TEXT NOT NULL CHECK (kind IN ('urlaub','frei','krank','fortbildung')),
  start_date TEXT NOT NULL,
  end_date   TEXT NOT NULL,
  status     TEXT NOT NULL DEFAULT 'wunsch' CHECK (status IN ('wunsch','genehmigt')),
  note       TEXT NOT NULL DEFAULT '',
  created_at INTEGER NOT NULL,
  updated_at INTEGER NOT NULL,
  CHECK (end_date >= start_date)
);
CREATE INDEX absences_range ON absences(start_date, end_date);
CREATE INDEX absences_staff ON absences(staff_id);

CREATE TABLE wishes (
  id            INTEGER PRIMARY KEY,
  staff_id      INTEGER NOT NULL REFERENCES staff(id) ON DELETE CASCADE,
  date          TEXT NOT NULL,
  kind          TEXT NOT NULL CHECK (kind IN ('frei','schicht')),
  shift_type_id INTEGER REFERENCES shift_types(id) ON DELETE CASCADE,
  note          TEXT NOT NULL DEFAULT '',
  created_at    INTEGER NOT NULL,
  updated_at    INTEGER NOT NULL,
  UNIQUE (staff_id, date)
);
CREATE INDEX wishes_date ON wishes(date);

CREATE TABLE preferences (
  staff_id      INTEGER NOT NULL REFERENCES staff(id) ON DELETE CASCADE,
  weekday       INTEGER NOT NULL CHECK (weekday BETWEEN 0 AND 6), -- 0 = Montag
  shift_type_id INTEGER NOT NULL REFERENCES shift_types(id) ON DELETE CASCADE,
  level         TEXT NOT NULL CHECK (level IN ('ja','manchmal','notfalls','nie')),
  PRIMARY KEY (staff_id, weekday, shift_type_id)
);

CREATE TABLE scenarios (
  id          INTEGER PRIMARY KEY,
  month       TEXT NOT NULL,                    -- 'YYYY-MM'
  name        TEXT NOT NULL,
  parent_id   INTEGER REFERENCES scenarios(id) ON DELETE SET NULL,
  origin      TEXT NOT NULL DEFAULT 'leer' CHECK (origin IN ('leer','solver','kopie')),
  released    INTEGER NOT NULL DEFAULT 0,
  released_at INTEGER,
  created_at  INTEGER NOT NULL,
  updated_at  INTEGER NOT NULL
);
CREATE INDEX scenarios_month ON scenarios(month);
-- höchstens ein freigegebenes Szenario je Monat
CREATE UNIQUE INDEX scenarios_one_released ON scenarios(month) WHERE released = 1;

CREATE TABLE assignments (
  scenario_id   INTEGER NOT NULL REFERENCES scenarios(id) ON DELETE CASCADE,
  staff_id      INTEGER NOT NULL REFERENCES staff(id) ON DELETE CASCADE,
  date          TEXT NOT NULL,
  shift_type_id INTEGER NOT NULL REFERENCES shift_types(id) ON DELETE CASCADE,
  PRIMARY KEY (scenario_id, staff_id, date)     -- strukturell max. 1 Dienst/Tag
);

CREATE TABLE rule_mutes (
  id            INTEGER PRIMARY KEY,
  rule          TEXT NOT NULL,
  scope         TEXT NOT NULL CHECK (scope IN ('all','staff','cell')),
  staff_id      INTEGER REFERENCES staff(id) ON DELETE CASCADE,
  date          TEXT,
  shift_type_id INTEGER REFERENCES shift_types(id) ON DELETE CASCADE,
  created_at    INTEGER NOT NULL
);

CREATE TABLE holidays (
  id         INTEGER PRIMARY KEY,
  kind       TEXT NOT NULL CHECK (kind IN ('school','public')),
  region     TEXT NOT NULL,                     -- 'NW' | 'RP'
  start_date TEXT NOT NULL,
  end_date   TEXT NOT NULL,
  name       TEXT NOT NULL
);
CREATE INDEX holidays_range ON holidays(start_date, end_date);

CREATE TABLE audit (
  id          INTEGER PRIMARY KEY,
  ts          INTEGER NOT NULL,
  actor_kind  TEXT NOT NULL,                    -- none|team|personal|lead|cli
  actor_staff INTEGER,                          -- "eingetragen als"
  device      TEXT NOT NULL DEFAULT '',         -- kurze Gerätekennung (Session-Hash-Präfix)
  action      TEXT NOT NULL,
  entity      TEXT,
  entity_id   TEXT,
  before_json TEXT,
  after_json  TEXT
);
CREATE INDEX audit_ts ON audit(ts);
CREATE INDEX audit_staff ON audit(actor_staff);

CREATE TABLE sessions (
  id           TEXT PRIMARY KEY,                -- sha256(token), Token selbst nie gespeichert
  kind         TEXT NOT NULL CHECK (kind IN ('team','personal','lead')),
  staff_id     INTEGER REFERENCES staff(id) ON DELETE CASCADE, -- bei 'personal' fest
  acting_staff INTEGER REFERENCES staff(id) ON DELETE SET NULL,
  csrf         TEXT NOT NULL,
  created_at   INTEGER NOT NULL,
  last_seen    INTEGER NOT NULL,
  ua           TEXT NOT NULL DEFAULT ''
);

CREATE TABLE throttle (
  k            TEXT PRIMARY KEY,
  fails        INTEGER NOT NULL DEFAULT 0,
  first_fail   INTEGER NOT NULL DEFAULT 0,
  last_fail    INTEGER NOT NULL DEFAULT 0,
  locked_until INTEGER NOT NULL DEFAULT 0
);

-- Grenzen ("nur x Nachtdienste im Monat", "höchstens y am Stück"); staff_id NULL = gilt für alle
CREATE TABLE limits (
  id            INTEGER PRIMARY KEY,
  staff_id      INTEGER REFERENCES staff(id) ON DELETE CASCADE,
  kind          TEXT NOT NULL CHECK (kind IN ('row','month')),
  target        TEXT NOT NULL CHECK (target IN ('night','any','weekend','shift')),
  shift_type_id INTEGER REFERENCES shift_types(id) ON DELETE CASCADE,
  max_count     INTEGER NOT NULL CHECK (max_count BETWEEN 0 AND 31),
  created_at    INTEGER NOT NULL
);
CREATE UNIQUE INDEX limits_key ON limits(COALESCE(staff_id, 0), kind, target, COALESCE(shift_type_id, 0));

PRAGMA user_version = 3;
