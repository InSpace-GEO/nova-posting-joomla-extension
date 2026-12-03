CREATE TABLE IF NOT EXISTS `#__novaposting_state` (
  `name` varchar(100) NOT NULL,
  `value` varchar(255) NOT NULL DEFAULT '',
  PRIMARY KEY (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 DEFAULT COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `#__novaposting_state` (`name`, `value`) VALUES ('schema_0_1_0', 'created by install'),
  ('schema_0_1_1', 'applied');
