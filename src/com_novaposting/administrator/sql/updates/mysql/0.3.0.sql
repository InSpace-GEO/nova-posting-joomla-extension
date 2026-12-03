-- 0.3.0: V3 layouts and the native authority frozen per synced template revision. Kept on uninstall (ADR-0003).
CREATE TABLE IF NOT EXISTS `#__novaposting_layout` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `owner` char(64) NOT NULL,
  `page_type` varchar(64) NOT NULL,
  `name` varchar(255) NOT NULL,
  `catid` int unsigned NOT NULL,
  `example_id` int unsigned NOT NULL DEFAULT 0,
  `rules` mediumtext NOT NULL,
  `instructions` text NOT NULL,
  `revision` int unsigned NOT NULL DEFAULT 1,
  `template_id` char(36) NULL,
  `template_revision` int unsigned NULL,
  `synced_revision` int unsigned NULL,
  `sync_state` varchar(16) NOT NULL DEFAULT '',
  `pending` mediumtext NULL,
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_owner_page_type` (`owner`, `page_type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `#__novaposting_layout_revision` (
  `owner` char(64) NOT NULL,
  `template_id` char(36) NOT NULL,
  `template_revision` int unsigned NOT NULL,
  `authority` mediumtext NOT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`owner`, `template_id`, `template_revision`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci;
