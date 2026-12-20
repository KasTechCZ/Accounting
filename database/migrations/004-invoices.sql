-- Invoices (faktury) of a company
SET NAMES utf8mb4;

ALTER TABLE `companies`
	ADD COLUMN IF NOT EXISTS `invoice_due_days` SMALLINT UNSIGNED NOT NULL DEFAULT 14 COMMENT 'Výchozí splatnost faktur ve dnech' AFTER `swift`;

CREATE TABLE IF NOT EXISTS `invoices` (
	`id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
	`company_id` INT UNSIGNED NOT NULL,
	`customer_id` INT UNSIGNED NULL,
	`number` VARCHAR(20) NOT NULL COMMENT 'Číslo faktury, unikátní v rámci společnosti',
	`variable_symbol` VARCHAR(10) NOT NULL,
	`status` VARCHAR(20) NOT NULL DEFAULT 'issued' COMMENT 'issued | paid | cancelled',
	`vat_payer` TINYINT(1) NOT NULL COMMENT 'Dodavatel byl při vystavení plátce DPH (daňový doklad)',
	`issue_date` DATE NOT NULL COMMENT 'Datum vystavení',
	`taxable_date` DATE NULL COMMENT 'DUZP – jen u plátce DPH',
	`due_date` DATE NOT NULL COMMENT 'Datum splatnosti',
	`payment_method` VARCHAR(20) NOT NULL DEFAULT 'transfer' COMMENT 'transfer | cash | card',
	`currency` CHAR(3) NOT NULL DEFAULT 'CZK',
	`supplier` JSON NOT NULL COMMENT 'Snapshot údajů dodavatele při uložení',
	`customer` JSON NOT NULL COMMENT 'Snapshot údajů odběratele při uložení',
	`customer_name` VARCHAR(255) NOT NULL COMMENT 'Pro výpis a hledání',
	`total_base` DECIMAL(14,2) NOT NULL DEFAULT 0 COMMENT 'Základ (bez DPH)',
	`total_vat` DECIMAL(14,2) NOT NULL DEFAULT 0,
	`total` DECIMAL(14,2) NOT NULL DEFAULT 0 COMMENT 'Celkem k úhradě',
	`note` TEXT NULL COMMENT 'Text na faktuře',
	`paid_at` DATE NULL,
	`created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
	`updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
	PRIMARY KEY (`id`),
	UNIQUE KEY `invoices_company_number` (`company_id`, `number`),
	KEY `invoices_company_issue` (`company_id`, `issue_date`),
	KEY `invoices_customer` (`customer_id`),
	CONSTRAINT `invoices_company_fk` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE,
	CONSTRAINT `invoices_customer_fk` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci;

CREATE TABLE IF NOT EXISTS `invoice_items` (
	`id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
	`invoice_id` INT UNSIGNED NOT NULL,
	`position` SMALLINT UNSIGNED NOT NULL,
	`description` VARCHAR(500) NOT NULL,
	`quantity` DECIMAL(12,3) NOT NULL,
	`unit` VARCHAR(20) NULL,
	`unit_price` DECIMAL(14,2) NOT NULL COMMENT 'Jednotková cena bez DPH',
	`vat_rate` DECIMAL(5,2) NOT NULL DEFAULT 0,
	`total_base` DECIMAL(14,2) NOT NULL,
	PRIMARY KEY (`id`),
	KEY `invoice_items_invoice` (`invoice_id`, `position`),
	CONSTRAINT `invoice_items_invoice_fk` FOREIGN KEY (`invoice_id`) REFERENCES `invoices` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci;
