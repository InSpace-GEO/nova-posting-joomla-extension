CREATE TABLE IF NOT EXISTS `#__novaposting_state` (
  `name` varchar(100) NOT NULL,
  `value` varchar(255) NOT NULL DEFAULT '',
  PRIMARY KEY (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `#__novaposting_state` (`name`, `value`) VALUES ('schema_0_1_0', 'created by install'),
  ('schema_0_1_1', 'applied');

-- 0.2.0: connector ledger. Kept on uninstall (ADR-0002); only the secrets are removed.
CREATE TABLE IF NOT EXISTS `#__novaposting_setting` (
  `name` varchar(64) NOT NULL,
  `value` text NULL,
  PRIMARY KEY (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `#__novaposting_delivery` (
  `delivery_id` char(36) NOT NULL,
  `content_item_version_id` varchar(20) NOT NULL,
  `source_sha256` char(64) NOT NULL,
  `remote_created_at` varchar(40) NOT NULL,
  `state` varchar(16) NOT NULL DEFAULT 'active',
  `reason` varchar(255) NULL,
  `needs_fetch` tinyint(1) NOT NULL DEFAULT 1,
  `raw_body` longblob NULL,
  `etag` char(66) NULL,
  `attempt_id` char(36) NULL,
  `tries` int unsigned NOT NULL DEFAULT 0,
  `first_failure_at` datetime NULL,
  `next_try_at` datetime NULL,
  `discovered_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`delivery_id`),
  KEY `idx_state_next_try` (`state`, `next_try_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `#__novaposting_attempt` (
  `delivery_id` char(36) NOT NULL,
  `attempt_id` char(36) NOT NULL,
  `op_state` varchar(16) NOT NULL DEFAULT 'none',
  `target_type` varchar(32) NULL,
  `target_id` int unsigned NULL,
  `witness` char(64) NULL,
  `prior_value` mediumtext NULL,
  `publication_ref` varchar(1024) NULL,
  `published_at` varchar(32) NULL,
  `publication_json` text NULL,
  `failure_reason` varchar(1024) NULL,
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`delivery_id`, `attempt_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `#__novaposting_event` (
  `event_id` char(36) NOT NULL,
  `delivery_id` char(36) NOT NULL,
  `attempt_id` char(36) NOT NULL,
  `kind` varchar(32) NOT NULL,
  `body` mediumtext NOT NULL,
  `accepted` tinyint(1) NOT NULL DEFAULT 0,
  `accepted_at` datetime NULL,
  `last_status` smallint NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`event_id`),
  UNIQUE KEY `idx_one_outcome_per_kind` (`delivery_id`, `attempt_id`, `kind`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `#__novaposting_article` (
  `site_id` char(36) NOT NULL,
  `url_id` varchar(64) NOT NULL,
  `language` varchar(35) NOT NULL DEFAULT '',
  `article_id` int unsigned NOT NULL,
  `delivery_id` char(36) NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`site_id`, `url_id`, `language`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci;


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
