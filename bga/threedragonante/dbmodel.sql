-- Three Dragon Ante — Tournament Play
-- The whole rules-engine state is one JSON document (see modules/php/Engine.php).
CREATE TABLE IF NOT EXISTS `tda_state` (
  `id` INT UNSIGNED NOT NULL,
  `data` MEDIUMTEXT NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
