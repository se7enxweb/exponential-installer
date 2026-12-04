-- Exponential Installer statistics (install.exponential.earth). No IP is ever stored: ip_hash is an HMAC with a
-- daily salt that is deleted after the retention period.
CREATE TABLE IF NOT EXISTS expinstaller_event (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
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
  KEY expinstaller_event_day_route (day, route),
  KEY expinstaller_event_hash_created (ip_hash, created),
  KEY expinstaller_event_asn_created (asn, created),
  KEY expinstaller_event_created (created)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS expinstaller_salt (
  day CHAR(10) NOT NULL PRIMARY KEY,
  salt CHAR(64) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS expinstaller_daily (
  day CHAR(10) NOT NULL,
  metric VARCHAR(32) NOT NULL,
  dims VARCHAR(512) NOT NULL,
  dims_hash CHAR(40) NOT NULL,
  hits INT NOT NULL DEFAULT 0,
  uniques INT NOT NULL DEFAULT 0,
  UNIQUE KEY expinstaller_daily_key (day, metric, dims_hash),
  KEY expinstaller_daily_metric_day (metric, day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS expinstaller_report (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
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
  steps TEXT,
  KEY expinstaller_report_day (day, recipe, ok)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS expinstaller_security (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  created INT NOT NULL,
  day CHAR(10) NOT NULL,
  type VARCHAR(32) NOT NULL,
  severity VARCHAR(8) NOT NULL,
  ip_hash CHAR(64) NOT NULL DEFAULT '',
  asn INT NOT NULL DEFAULT 0,
  country CHAR(2) NOT NULL DEFAULT '',
  detail TEXT,
  KEY expinstaller_security_day_type (day, type),
  KEY expinstaller_security_type_created (type, created)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS expinstaller_block (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  source_kind VARCHAR(8) NOT NULL,
  source VARCHAR(64) NOT NULL,
  reason VARCHAR(64) NOT NULL,
  created INT NOT NULL,
  expires INT NOT NULL,
  hits INT NOT NULL DEFAULT 0,
  KEY expinstaller_block_source (source_kind, source, expires)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS expinstaller_mirror (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  created INT NOT NULL,
  mirror VARCHAR(253) NOT NULL,
  status SMALLINT NOT NULL,
  ms INT NOT NULL,
  sha256 CHAR(64) NOT NULL DEFAULT '',
  KEY expinstaller_mirror_created (mirror, created)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
