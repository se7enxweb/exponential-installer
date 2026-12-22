-- generated from sql/mysql/schema.sql by bin/schema_convert.php; do not edit
-- Exponential Installer statistics (install.exponential.earth). No IP is ever stored: ip_hash is an HMAC with a
-- daily salt that is deleted after the retention period.
CREATE TABLE IF NOT EXISTS expinstaller_event (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  created INT NOT NULL,
  day CHAR(10) NOT NULL,
  route VARCHAR(24) NOT NULL,
  status SMALLINT NOT NULL DEFAULT 200,
  bytes INT NOT NULL DEFAULT 0,
  ms INT NOT NULL DEFAULT 0,
  ms_bucket VARCHAR(8) NOT NULL DEFAULT '',
  client VARCHAR(16) NOT NULL DEFAULT '',
  installer_version VARCHAR(32) NOT NULL DEFAULT '',
  os VARCHAR(10) NOT NULL DEFAULT '',
  arch VARCHAR(10) NOT NULL DEFAULT '',
  php VARCHAR(8) NOT NULL DEFAULT '',
  channel VARCHAR(10) NOT NULL DEFAULT '',
  recipe VARCHAR(64) NOT NULL DEFAULT '',
  version VARCHAR(32) NOT NULL DEFAULT '',
  country CHAR(2) NOT NULL DEFAULT '',
  asn INT NOT NULL DEFAULT 0,
  ip_hash CHAR(64) NOT NULL,
  referer_host VARCHAR(253) NOT NULL DEFAULT '',
  -- 1: a request of our own automation ([Stats] InternalSources, X-Exp-Internal: 1), never in the public figures
  internal SMALLINT NOT NULL DEFAULT 0
);

CREATE INDEX IF NOT EXISTS expinstaller_event_day_route ON expinstaller_event (day, route);

CREATE INDEX IF NOT EXISTS expinstaller_event_hash_created ON expinstaller_event (ip_hash, created);

CREATE INDEX IF NOT EXISTS expinstaller_event_asn_created ON expinstaller_event (asn, created);

CREATE INDEX IF NOT EXISTS expinstaller_event_created ON expinstaller_event (created);

CREATE TABLE IF NOT EXISTS expinstaller_salt (
  day CHAR(10) NOT NULL PRIMARY KEY,
  salt CHAR(64) NOT NULL
);

CREATE TABLE IF NOT EXISTS expinstaller_daily (
  day CHAR(10) NOT NULL,
  metric VARCHAR(32) NOT NULL,
  dims VARCHAR(512) NOT NULL,
  dims_hash CHAR(40) NOT NULL,
  hits INT NOT NULL DEFAULT 0,
  uniques INT NOT NULL DEFAULT 0
);

CREATE UNIQUE INDEX IF NOT EXISTS expinstaller_daily_key ON expinstaller_daily (day, metric, dims_hash);

CREATE INDEX IF NOT EXISTS expinstaller_daily_metric_day ON expinstaller_daily (metric, day);

CREATE TABLE IF NOT EXISTS expinstaller_report (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  created INT NOT NULL,
  day CHAR(10) NOT NULL,
  install_id CHAR(32) NOT NULL,
  recipe VARCHAR(64) NOT NULL,
  mode VARCHAR(12) NOT NULL DEFAULT '',
  ok SMALLINT NOT NULL,
  error_class VARCHAR(48) NOT NULL DEFAULT '',
  failed_step VARCHAR(48) NOT NULL DEFAULT '',
  seconds INT NOT NULL DEFAULT 0,
  installer VARCHAR(32) NOT NULL,
  exponential VARCHAR(32) NOT NULL DEFAULT '',
  php VARCHAR(12) NOT NULL,
  os VARCHAR(10) NOT NULL,
  distro VARCHAR(24) NOT NULL DEFAULT '',
  arch VARCHAR(10) NOT NULL,
  db VARCHAR(8) NOT NULL DEFAULT '',
  engine VARCHAR(12) NOT NULL DEFAULT '',
  steps TEXT
);

CREATE INDEX IF NOT EXISTS expinstaller_report_day ON expinstaller_report (day, recipe, ok);

CREATE TABLE IF NOT EXISTS expinstaller_security (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  created INT NOT NULL,
  day CHAR(10) NOT NULL,
  type VARCHAR(32) NOT NULL,
  severity VARCHAR(8) NOT NULL,
  ip_hash CHAR(64) NOT NULL DEFAULT '',
  asn INT NOT NULL DEFAULT 0,
  country CHAR(2) NOT NULL DEFAULT '',
  detail TEXT
);

CREATE INDEX IF NOT EXISTS expinstaller_security_day_type ON expinstaller_security (day, type);

CREATE INDEX IF NOT EXISTS expinstaller_security_type_created ON expinstaller_security (type, created);

CREATE TABLE IF NOT EXISTS expinstaller_block (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  source_kind VARCHAR(8) NOT NULL,
  source VARCHAR(64) NOT NULL,
  reason VARCHAR(64) NOT NULL,
  created INT NOT NULL,
  expires INT NOT NULL,
  hits INT NOT NULL DEFAULT 0
);

CREATE INDEX IF NOT EXISTS expinstaller_block_source ON expinstaller_block (source_kind, source, expires);

CREATE TABLE IF NOT EXISTS expinstaller_mirror (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  created INT NOT NULL,
  mirror VARCHAR(253) NOT NULL,
  status SMALLINT NOT NULL,
  ms INT NOT NULL,
  sha256 CHAR(64) NOT NULL DEFAULT ''
);

CREATE INDEX IF NOT EXISTS expinstaller_mirror_created ON expinstaller_mirror (mirror, created);

-- Install and upgrade runs of every install path (expInstallerRunStore, POST /api/v1/telemetry): a random run id,
-- never an address. Kept KeepRunDays (3 years), then folded into expinstaller_run_day and expinstaller_upgrade_month.
CREATE TABLE IF NOT EXISTS expinstaller_run (
  run_id CHAR(32) NOT NULL PRIMARY KEY,
  day CHAR(10) NOT NULL,
  created INT NOT NULL DEFAULT 0,
  updated INT NOT NULL DEFAULT 0,
  version VARCHAR(32) NOT NULL DEFAULT '',
  php VARCHAR(5) NOT NULL DEFAULT '',
  db VARCHAR(16) NOT NULL DEFAULT '',
  kind VARCHAR(10) NOT NULL DEFAULT '',
  viewed INT NOT NULL DEFAULT 0,
  done INT NOT NULL DEFAULT 0,
  auto INT NOT NULL DEFAULT 0,
  max_step SMALLINT NOT NULL DEFAULT 0,
  outcome VARCHAR(8) NOT NULL DEFAULT '',
  channel VARCHAR(10) NOT NULL DEFAULT 'wizard',
  internal SMALLINT NOT NULL DEFAULT 0,
  via SMALLINT NOT NULL DEFAULT 0,
  events INT NOT NULL DEFAULT 0
);

CREATE INDEX IF NOT EXISTS expinstaller_run_day_i ON expinstaller_run (day);
CREATE INDEX IF NOT EXISTS expinstaller_run_created ON expinstaller_run (created);
CREATE INDEX IF NOT EXISTS expinstaller_run_updated ON expinstaller_run (updated);

CREATE TABLE IF NOT EXISTS expinstaller_run_day (
  day CHAR(10) NOT NULL,
  version VARCHAR(32) NOT NULL,
  channel VARCHAR(10) NOT NULL,
  internal SMALLINT NOT NULL DEFAULT 0,
  class VARCHAR(10) NOT NULL,
  runs INT NOT NULL DEFAULT 0,
  both_ INT NOT NULL DEFAULT 0,
  PRIMARY KEY (day, version, channel, internal, class)
);

CREATE TABLE IF NOT EXISTS expinstaller_upgrade (
  run_id CHAR(32) NOT NULL PRIMARY KEY,
  day CHAR(10) NOT NULL,
  created INT NOT NULL DEFAULT 0,
  updated INT NOT NULL DEFAULT 0,
  from_version VARCHAR(32) NOT NULL DEFAULT '',
  to_version VARCHAR(32) NOT NULL DEFAULT '',
  php VARCHAR(5) NOT NULL DEFAULT '',
  db VARCHAR(16) NOT NULL DEFAULT '',
  channel VARCHAR(10) NOT NULL DEFAULT 'cli',
  internal SMALLINT NOT NULL DEFAULT 0,
  outcome VARCHAR(8) NOT NULL DEFAULT '',
  via SMALLINT NOT NULL DEFAULT 0,
  events INT NOT NULL DEFAULT 0
);

CREATE INDEX IF NOT EXISTS expinstaller_upgrade_day ON expinstaller_upgrade (day);
CREATE INDEX IF NOT EXISTS expinstaller_upgrade_created ON expinstaller_upgrade (created);
CREATE INDEX IF NOT EXISTS expinstaller_upgrade_updated ON expinstaller_upgrade (updated);

CREATE TABLE IF NOT EXISTS expinstaller_upgrade_month (
  month CHAR(7) NOT NULL,
  from_version VARCHAR(32) NOT NULL,
  to_version VARCHAR(32) NOT NULL,
  channel VARCHAR(10) NOT NULL,
  internal SMALLINT NOT NULL DEFAULT 0,
  ok INT NOT NULL DEFAULT 0,
  failed INT NOT NULL DEFAULT 0,
  PRIMARY KEY (month, from_version, to_version, channel, internal)
);
