-- Companies and their N:N relation to users
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `companies` (
	`id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
	`name` VARCHAR(255) NOT NULL COMMENT 'Obchodní firma / jméno',
	`ico` CHAR(8) NULL COMMENT 'IČO',
	`dic` VARCHAR(15) NULL COMMENT 'DIČ, e.g. CZ12345678',
	`vat_payer` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Plátce DPH',
	`registry_record` VARCHAR(255) NULL COMMENT 'Spisová značka, e.g. C 12345 vedená u Městského soudu v Praze',
	`street` VARCHAR(255) NOT NULL COMMENT 'Ulice a číslo popisné/orientační',
	`city` VARCHAR(255) NOT NULL,
	`zip` VARCHAR(10) NOT NULL COMMENT 'PSČ',
	`country` CHAR(2) NOT NULL DEFAULT 'CZ' COMMENT 'ISO 3166-1 alpha-2',
	`email` VARCHAR(255) NULL,
	`phone` VARCHAR(50) NULL,
	`web` VARCHAR(255) NULL,
	`bank_account` VARCHAR(30) NULL COMMENT 'Číslo účtu, e.g. 123456-1234567890/0100',
	`iban` VARCHAR(34) NULL,
	`swift` VARCHAR(11) NULL,
	`created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
	`updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
	PRIMARY KEY (`id`),
	KEY `companies_ico` (`ico`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci;

CREATE TABLE IF NOT EXISTS `company_users` (
	`company_id` INT UNSIGNED NOT NULL,
	`user_id` INT UNSIGNED NOT NULL,
	`role` VARCHAR(20) NOT NULL DEFAULT 'member' COMMENT 'owner | member',
	`created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
	PRIMARY KEY (`company_id`, `user_id`),
	KEY `company_users_user` (`user_id`),
	CONSTRAINT `company_users_company_fk` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE,
	CONSTRAINT `company_users_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci;
