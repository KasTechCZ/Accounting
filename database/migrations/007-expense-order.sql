-- Expense may belong to one order (order costs / profitability)
SET NAMES utf8mb4;

ALTER TABLE `expenses`
	ADD COLUMN `order_id` INT UNSIGNED NULL COMMENT 'Objednávka, ke které náklad patří' AFTER `company_id`,
	ADD KEY `expenses_order` (`order_id`),
	ADD CONSTRAINT `expenses_order_fk` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE SET NULL;
