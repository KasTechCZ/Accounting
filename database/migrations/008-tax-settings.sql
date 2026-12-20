-- Tax settings of a company (VAT period, tax office for EPO, income tax regime)
SET NAMES utf8mb4;

ALTER TABLE `companies`
	ADD COLUMN `legal_form` VARCHAR(10) NOT NULL DEFAULT 'company' COMMENT 'company = právnická osoba | person = fyzická osoba (OSVČ)' AFTER `registry_record`,
	ADD COLUMN `vat_period` VARCHAR(10) NOT NULL DEFAULT 'month' COMMENT 'month | quarter' AFTER `vat_payer`,
	ADD COLUMN `tax_office` SMALLINT UNSIGNED NULL COMMENT 'Kód finančního úřadu (c_ufo)' AFTER `vat_period`,
	ADD COLUMN `tax_workplace` SMALLINT UNSIGNED NULL COMMENT 'Kód územního pracoviště (c_pracufo)' AFTER `tax_office`,
	ADD COLUMN `nace` VARCHAR(6) NULL COMMENT 'Hlavní činnost CZ-NACE (c_okec)' AFTER `tax_workplace`,
	ADD COLUMN `flat_expenses` TINYINT UNSIGNED NULL COMMENT 'OSVČ: paušální výdaje v % (60/80/40/30), NULL = skutečné' AFTER `nace`;
