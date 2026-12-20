-- Customers (odběratelé) of a company
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `customers` (
	`id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
	`company_id` INT UNSIGNED NOT NULL,
	`name` VARCHAR(255) NOT NULL COMMENT 'Obchodní firma / jméno',
	`ico` CHAR(8) NULL COMMENT 'IČO',
	`dic` VARCHAR(15) NULL COMMENT 'DIČ',
	`vat_payer` TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Plátce DPH',
	`street` VARCHAR(255) NOT NULL COMMENT 'Fakturační adresa',
	`city` VARCHAR(255) NOT NULL,
	`zip` VARCHAR(10) NOT NULL,
	`country` CHAR(2) NOT NULL DEFAULT 'CZ',
	`delivery_name` VARCHAR(255) NULL COMMENT 'Dodací adresa (pokud se liší)',
	`delivery_street` VARCHAR(255) NULL,
	`delivery_city` VARCHAR(255) NULL,
	`delivery_zip` VARCHAR(10) NULL,
	`delivery_country` CHAR(2) NULL,
	`contact_person` VARCHAR(255) NULL,
	`email` VARCHAR(255) NULL COMMENT 'E-mail pro zasílání faktur',
	`phone` VARCHAR(50) NULL,
	`due_days` SMALLINT UNSIGNED NULL COMMENT 'Výchozí splatnost faktur ve dnech',
	`note` TEXT NULL,
	`archived_at` DATETIME NULL,
	`created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
	`updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
	PRIMARY KEY (`id`),
	UNIQUE KEY `customers_company_ico` (`company_id`, `ico`),
	KEY `customers_company_name` (`company_id`, `name`),
	CONSTRAINT `customers_company_fk` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci;
