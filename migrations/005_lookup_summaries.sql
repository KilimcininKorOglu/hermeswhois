-- applied when exists: lookup_hours
-- Summaries of whois_log and ssl_log for the panel. save_lookup_log() in config.php updates them with each log row.

-- Older versions could store a text that is longer than a domain or an address.
UPDATE `whois_log` SET `domain` = LEFT(`domain`, 253) WHERE CHAR_LENGTH(`domain`) > 253;

UPDATE `ssl_log` SET `domain` = LEFT(`domain`, 253) WHERE CHAR_LENGTH(`domain`) > 253;

UPDATE `whois_log` SET `ip` = LEFT(`ip`, 43) WHERE CHAR_LENGTH(`ip`) > 43;

UPDATE `ssl_log` SET `ip` = LEFT(`ip`, 43) WHERE CHAR_LENGTH(`ip`) > 43;

-- ip_masked is the value of admin_mask_ip() in admin.php, which the panel searches.
ALTER TABLE `whois_log`
  MODIFY `domain` varchar(253) CHARACTER SET utf8mb4 COLLATE utf8mb4_turkish_ci DEFAULT NULL,
  MODIFY `ip` varchar(45) CHARACTER SET utf8mb4 COLLATE utf8mb4_turkish_ci DEFAULT NULL,
  ADD COLUMN `ip_masked` varchar(45) CHARACTER SET utf8mb4 COLLATE utf8mb4_turkish_ci AS (CASE WHEN `ip` LIKE '%:%' THEN INET6_NTOA(CONCAT(LEFT(INET6_ATON(`ip`), 8), UNHEX(REPEAT('00', 8)))) WHEN `ip` LIKE '%.%' THEN CONCAT(SUBSTRING_INDEX(`ip`, '.', 3), '.0') ELSE `ip` END) STORED,
  DROP KEY `idx_whois_log_domain`,
  ADD KEY `idx_whois_log_domain_created` (`domain`, `created_at`),
  ADD KEY `idx_whois_log_ip_created` (`ip_masked`, `created_at`);

ALTER TABLE `ssl_log`
  MODIFY `domain` varchar(253) CHARACTER SET utf8mb4 COLLATE utf8mb4_turkish_ci DEFAULT NULL,
  MODIFY `ip` varchar(45) CHARACTER SET utf8mb4 COLLATE utf8mb4_turkish_ci DEFAULT NULL,
  ADD COLUMN `ip_masked` varchar(45) CHARACTER SET utf8mb4 COLLATE utf8mb4_turkish_ci AS (CASE WHEN `ip` LIKE '%:%' THEN INET6_NTOA(CONCAT(LEFT(INET6_ATON(`ip`), 8), UNHEX(REPEAT('00', 8)))) WHEN `ip` LIKE '%.%' THEN CONCAT(SUBSTRING_INDEX(`ip`, '.', 3), '.0') ELSE `ip` END) STORED,
  DROP KEY `idx_ssl_log_domain`,
  ADD KEY `idx_ssl_log_domain_created` (`domain`, `created_at`),
  ADD KEY `idx_ssl_log_ip_created` (`ip_masked`, `created_at`);

CREATE TABLE `lookup_domains` (
  `domain` varchar(253) CHARACTER SET utf8mb4 COLLATE utf8mb4_turkish_ci NOT NULL PRIMARY KEY,
  `requests` bigint(20) NOT NULL,
  `latest_at` datetime NOT NULL,
  KEY `idx_lookup_domains_requests` (`requests`, `latest_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE `lookup_hours` (
  `hour` datetime NOT NULL,
  `query_type` varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `requests` bigint(20) NOT NULL,
  PRIMARY KEY (`hour`, `query_type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- REPLACE gives the same result when an interrupted run repeats the statement.
REPLACE INTO `lookup_domains` (`domain`, `requests`, `latest_at`)
  SELECT `domain`, COUNT(*), MAX(`created_at`)
  FROM (SELECT `domain`, `created_at` FROM `whois_log` UNION ALL SELECT `domain`, `created_at` FROM `ssl_log`) logs
  WHERE `domain` IS NOT NULL
  GROUP BY `domain`;

REPLACE INTO `lookup_hours` (`hour`, `query_type`, `requests`)
  SELECT DATE_FORMAT(`created_at`, '%Y-%m-%d %H:00:00') AS started, 'whois', COUNT(*) FROM `whois_log` GROUP BY started
  UNION ALL
  SELECT DATE_FORMAT(`created_at`, '%Y-%m-%d %H:00:00') AS started, 'ssl', COUNT(*) FROM `ssl_log` GROUP BY started;
