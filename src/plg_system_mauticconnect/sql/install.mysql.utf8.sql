CREATE TABLE IF NOT EXISTS `#__mauticconnect_store` (
  `store_key` varchar(191) NOT NULL,
  `store_value` mediumtext NOT NULL,
  `expires` int unsigned NOT NULL DEFAULT 0,
  `modified` datetime NULL DEFAULT NULL,
  PRIMARY KEY (`store_key`),
  KEY `idx_expires` (`expires`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci;
