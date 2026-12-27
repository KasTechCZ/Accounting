-- Append-only change log of all business records (who, when, what changed)
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `audit_log` (
	`id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
	`company_id` INT UNSIGNED NULL COMMENT 'NULL = změna uživatelského účtu',
	`user_id` INT UNSIGNED NULL,
	`user_name` VARCHAR(255) NULL COMMENT 'Jméno v době změny',
	`source` VARCHAR(10) NOT NULL DEFAULT 'web' COMMENT 'web | mcp | system',
	`entity` VARCHAR(30) NOT NULL,
	`entity_id` INT UNSIGNED NULL,
	`label` VARCHAR(255) NULL COMMENT 'Číslo dokladu, název…',
	`action` VARCHAR(10) NOT NULL COMMENT 'create | update | delete',
	`changes` LONGTEXT NOT NULL COMMENT 'JSON {pole: [staré, nové]}' CHECK (JSON_VALID(`changes`)),
	`created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
	PRIMARY KEY (`id`),
	KEY `audit_company_time` (`company_id`, `created_at`),
	KEY `audit_entity` (`entity`, `entity_id`),
	KEY `audit_user` (`user_id`),
	CONSTRAINT `audit_company_fk` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE,
	CONSTRAINT `audit_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci;
