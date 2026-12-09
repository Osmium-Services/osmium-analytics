CREATE TABLE IF NOT EXISTS `{PREFIX}page_hit_visitors` (
  `visit_date` date NOT NULL,
  `visit_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  PRIMARY KEY (`visit_date`,`visit_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
