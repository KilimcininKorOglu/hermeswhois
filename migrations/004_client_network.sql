-- applied when exists: query_event_log.ip_network
-- ip_network is the value of client_network() in config.php, which the lookup limit counts.

ALTER TABLE `query_event_log`
  ADD COLUMN `ip_network` varchar(45) CHARACTER SET ascii COLLATE ascii_bin AS (IF(`ip` LIKE '%:%' AND `ip` NOT LIKE '::%', LEFT(HEX(INET6_ATON(`ip`)), 16), `ip`)) STORED,
  DROP KEY `idx_query_event_type_created`,
  DROP KEY `idx_query_event_result_created`,
  DROP KEY `idx_query_event_domain_created`,
  ADD KEY `idx_query_event_client` (`ip_network`, `query_type`, `created_at`),
  ADD KEY `idx_query_event_created` (`created_at`, `query_type`, `result_status`, `cache_status`);
