-- Received orders (přijaté objednávky) of a company
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `orders` (
	`id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
	`company_id` INT UNSIGNED NOT NULL,
	`customer_id` INT UNSIGNED NULL,
	`number` VARCHAR(20) NOT NULL COMMENT 'Interní číslo, e.g. OBJ20260001',
	`customer_reference` VARCHAR(50) NULL COMMENT 'Číslo objednávky zákazníka',
	`status` VARCHAR(20) NOT NULL DEFAULT 'new' COMMENT 'new | confirmed | invoiced | cancelled',
	`vat_payer` TINYINT(1) NOT NULL COMMENT 'Společnost byla při uložení plátce DPH',
	`order_date` DATE NOT NULL COMMENT 'Datum přijetí objednávky',
	`delivery_date` DATE NULL COMMENT 'Požadovaný termín dodání',
	`currency` CHAR(3) NOT NULL DEFAULT 'CZK',
	`customer_name` VARCHAR(255) NOT NULL COMMENT 'Pro výpis a hledání',
	`total_base` DECIMAL(14,2) NOT NULL DEFAULT 0,
	`total_vat` DECIMAL(14,2) NOT NULL DEFAULT 0,
	`total` DECIMAL(14,2) NOT NULL DEFAULT 0,
	`note` TEXT NULL COMMENT 'Poznámka; přenáší se na fakturu',
	`created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
	`updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
	PRIMARY KEY (`id`),
	UNIQUE KEY `orders_company_number` (`company_id`, `number`),
	KEY `orders_company_date` (`company_id`, `order_date`),
	KEY `orders_customer` (`customer_id`),
	CONSTRAINT `orders_company_fk` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE,
	CONSTRAINT `orders_customer_fk` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci;

CREATE TABLE IF NOT EXISTS `order_items` (
	`id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
	`order_id` INT UNSIGNED NOT NULL,
	`position` SMALLINT UNSIGNED NOT NULL,
	`description` VARCHAR(500) NOT NULL,
	`quantity` DECIMAL(12,3) NOT NULL,
	`unit` VARCHAR(20) NULL,
	`unit_price` DECIMAL(14,2) NOT NULL COMMENT 'Jednotková cena bez DPH',
	`vat_rate` DECIMAL(5,2) NOT NULL DEFAULT 0,
	`total_base` DECIMAL(14,2) NOT NULL,
	PRIMARY KEY (`id`),
	KEY `order_items_order` (`order_id`, `position`),
	CONSTRAINT `order_items_order_fk` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci;

-- N:N – one invoice may cover several orders, one order may be invoiced in parts
CREATE TABLE IF NOT EXISTS `invoice_orders` (
	`invoice_id` INT UNSIGNED NOT NULL,
	`order_id` INT UNSIGNED NOT NULL,
	PRIMARY KEY (`invoice_id`, `order_id`),
	KEY `invoice_orders_order` (`order_id`),
	CONSTRAINT `invoice_orders_invoice_fk` FOREIGN KEY (`invoice_id`) REFERENCES `invoices` (`id`) ON DELETE CASCADE,
	CONSTRAINT `invoice_orders_order_fk` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci;
