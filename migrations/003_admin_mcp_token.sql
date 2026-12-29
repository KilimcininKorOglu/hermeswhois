-- applied when exists: admin_mcp_token
-- At most one row, with the SHA-256 hash of the token.

CREATE TABLE `admin_mcp_token` (
  `token_id` tinyint(4) NOT NULL PRIMARY KEY CHECK (`token_id` = 1),
  `token_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
