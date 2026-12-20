-- Personal API tokens (MCP server); only the SHA-256 hash is stored
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `api_tokens` (
	`id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
	`user_id` INT UNSIGNED NOT NULL,
	`token_hash` CHAR(64) NOT NULL COMMENT 'sha256 of the token',
	`token_hint` VARCHAR(12) NOT NULL COMMENT 'Prefix shown in the profile',
	`scope` VARCHAR(10) NOT NULL DEFAULT 'read' COMMENT 'read | write',
	`created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
	`last_used_at` DATETIME NULL,
	PRIMARY KEY (`id`),
	UNIQUE KEY `api_tokens_user` (`user_id`),
	UNIQUE KEY `api_tokens_hash` (`token_hash`),
	CONSTRAINT `api_tokens_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci;
