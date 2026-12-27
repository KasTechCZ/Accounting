-- Vehicles (business / private used for business), trip log and reimbursement rates
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `vehicles` (
	`id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
	`company_id` INT UNSIGNED NOT NULL,
	`name` VARCHAR(255) NOT NULL COMMENT 'Značka a model',
	`registration` VARCHAR(20) NOT NULL COMMENT 'SPZ / RZ',
	`vin` VARCHAR(17) NULL,
	`ownership` VARCHAR(10) NOT NULL DEFAULT 'business' COMMENT 'business = obchodní majetek, private = soukromé',
	`fuel` VARCHAR(10) NOT NULL DEFAULT 'petrol' COMMENT 'petrol | diesel | lpg | cng | electric',
	`consumption` DECIMAL(5,2) NULL COMMENT 'Kombinovaná spotřeba dle TP (l nebo kWh / 100 km)',
	`odometer_initial` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Stav tachometru při zařazení',
	`in_use_from` DATE NULL COMMENT 'Používáno pro podnikání od',
	`default_driver` VARCHAR(255) NULL,
	`note` TEXT NULL,
	`archived_at` DATETIME NULL,
	`created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
	`updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
	PRIMARY KEY (`id`),
	UNIQUE KEY `vehicles_company_registration` (`company_id`, `registration`),
	CONSTRAINT `vehicles_company_fk` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci;

CREATE TABLE IF NOT EXISTS `trips` (
	`id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
	`company_id` INT UNSIGNED NOT NULL,
	`vehicle_id` INT UNSIGNED NOT NULL,
	`trip_date` DATE NOT NULL,
	`driver` VARCHAR(255) NOT NULL,
	`origin` VARCHAR(255) NOT NULL COMMENT 'Odkud',
	`destination` VARCHAR(255) NOT NULL COMMENT 'Kam (případně přes)',
	`purpose` VARCHAR(255) NULL COMMENT 'Účel jízdy',
	`type` VARCHAR(10) NOT NULL DEFAULT 'business' COMMENT 'business = služební, private = soukromá',
	`odometer_start` INT UNSIGNED NOT NULL,
	`odometer_end` INT UNSIGNED NOT NULL,
	`distance` INT UNSIGNED NOT NULL COMMENT 'km = konec - začátek',
	`note` TEXT NULL,
	`created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
	`updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
	PRIMARY KEY (`id`),
	KEY `trips_company_date` (`company_id`, `trip_date`),
	KEY `trips_vehicle_odometer` (`vehicle_id`, `odometer_start`),
	CONSTRAINT `trips_company_fk` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE,
	CONSTRAINT `trips_vehicle_fk` FOREIGN KEY (`vehicle_id`) REFERENCES `vehicles` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci;

CREATE TABLE IF NOT EXISTS `vehicle_rates` (
	`vehicle_id` INT UNSIGNED NOT NULL,
	`year` SMALLINT UNSIGNED NOT NULL,
	`rate_per_km` DECIMAL(6,2) NOT NULL COMMENT 'Základní náhrada Kč/km',
	`fuel_price` DECIMAL(6,2) NULL COMMENT 'Cena PHM Kč/l (kWh) – vyhláška nebo doložená',
	PRIMARY KEY (`vehicle_id`, `year`),
	CONSTRAINT `vehicle_rates_vehicle_fk` FOREIGN KEY (`vehicle_id`) REFERENCES `vehicles` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci;
