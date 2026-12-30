-- AgronomyTas: database example
-- MySQL 8.0 or MariaDB 10.4 and newer.
--
-- The app can make these tables itself. lib/FarmStore.php::ensureSchema() runs
-- on the first API request and creates every table below.
--
-- This file is a template. {{database}} is the database name and {{prefix}} is
-- the table prefix. Fill them in with:
--
--   php bin/load-schema.php                 (uses config.local.php)
--   php bin/load-schema.php --database=farm --prefix=farm_
--
-- Or copy this file and replace the placeholders by hand, then run:
--
--   mysql -u root -p < schema.sql

CREATE DATABASE IF NOT EXISTS `{{database}}`
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

USE `{{database}}`;

SET NAMES utf8mb4;

-- One row for each farm. Every other table points at a farm with farm_id.
-- area_unit, distance_unit and label_mode keep the choices a farm's users have
-- made, so every browser that opens the farm sees them.
-- movement_destinations keeps saved sale yards, abattoirs and properties for
-- animal movement notes as a JSON list. pic and abn hold farm clearance codes.
CREATE TABLE IF NOT EXISTS `{{prefix}}farms` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `name` VARCHAR(120) NOT NULL,
    `area_unit` VARCHAR(12) NOT NULL DEFAULT 'acres',
    `distance_unit` VARCHAR(8) NOT NULL DEFAULT 'm',
    `timezone` VARCHAR(64) NOT NULL DEFAULT 'UTC',
    `label_mode` VARCHAR(8) NOT NULL DEFAULT 'hover',
    `label_names_only` TINYINT(1) NOT NULL DEFAULT 0,
    `layer_labels` VARCHAR(255) NOT NULL DEFAULT '{}',
    `saved_views` VARCHAR(4000) NOT NULL DEFAULT '[]',
    `movement_destinations` MEDIUMTEXT NULL DEFAULT NULL,
    `pic` VARCHAR(20) NOT NULL DEFAULT '',
    `abn` VARCHAR(20) NOT NULL DEFAULT '',
    `version` INT UNSIGNED NOT NULL DEFAULT 1,
    `archived_at` DATETIME NULL DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Small key and value rows, such as schema_version and demo_seeded.
CREATE TABLE IF NOT EXISTS `{{prefix}}meta` (
    `name` VARCHAR(60) NOT NULL,
    `value` LONGTEXT NOT NULL,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Areas and fences. points holds [[lat, lng], ...] as JSON text.
-- category = fence with geometry_type = line makes a fence line.
-- planted_on and harvest_on are the dates for the crop in this area.
-- gates holds the gates of an area as JSON: id (stable id), at (0 to 1 round
-- the area), width in metres, swing (in or out) and hinge (left or right).
-- fence_type is the boundary fence type of an area, or the type of a fence line.
-- asset_type names a water supply, irrigator or farm asset type.
-- irrigation_type and water_supply_type name how an area is watered.
-- deleted_at is set when the row is in the bin.
CREATE TABLE IF NOT EXISTS `{{prefix}}features` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `farm_id` INT UNSIGNED NOT NULL DEFAULT 1,
    `name` VARCHAR(120) NOT NULL,
    `category` ENUM('pasture','crop','garden','tree','building','road','fence','other','water','structure','irrigator')
        NOT NULL DEFAULT 'pasture',
    `geometry_type` ENUM('polygon','line') NOT NULL DEFAULT 'polygon',
    `crop_type` VARCHAR(60) NOT NULL DEFAULT '',
    `planted_on` DATE NULL DEFAULT NULL,
    `harvest_on` DATE NULL DEFAULT NULL,
    `fence_type` VARCHAR(60) NOT NULL DEFAULT '',
    `asset_type` VARCHAR(40) NOT NULL DEFAULT '',
    `irrigation_type` VARCHAR(40) NOT NULL DEFAULT '',
    `water_supply_type` VARCHAR(40) NOT NULL DEFAULT '',
    `color` CHAR(7) NOT NULL DEFAULT '#8a9a5b',
    `notes` TEXT NOT NULL,
    `points` LONGTEXT NOT NULL,
    `gates` LONGTEXT NOT NULL,
    `area_sqm` DOUBLE NOT NULL DEFAULT 0,
    `length_m` DOUBLE NOT NULL DEFAULT 0,
    `svg` MEDIUMTEXT NOT NULL,
    `version` INT UNSIGNED NOT NULL DEFAULT 1,
    `grazing_days` INT UNSIGNED NULL DEFAULT NULL,
    `rest_days` INT UNSIGNED NULL DEFAULT NULL,
    `rest_since` DATE NULL DEFAULT NULL,
    `pasture_cover` DOUBLE NULL DEFAULT NULL,
    `cover_date` DATE NULL DEFAULT NULL,
    `garden_status` VARCHAR(20) NOT NULL DEFAULT '',
    `bed_type` VARCHAR(40) NOT NULL DEFAULT '',
    `bed_height_cm` SMALLINT UNSIGNED NULL DEFAULT NULL,
    `bed_material` VARCHAR(40) NOT NULL DEFAULT '',
    `sun_exposure` VARCHAR(40) NOT NULL DEFAULT '',
    `soil_type` VARCHAR(60) NOT NULL DEFAULT '',
    `soil_ph` DECIMAL(4,2) NULL DEFAULT NULL,
    `mulch` VARCHAR(60) NOT NULL DEFAULT '',
    `enclosure_type` VARCHAR(60) NOT NULL DEFAULT '',
    `frost_protection` VARCHAR(60) NOT NULL DEFAULT '',
    `deleted_at` DATETIME NULL DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `category_idx` (`category`),
    KEY `farm_idx` (`farm_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row for each animal. area_id points at a farm_features row, or is NULL.
CREATE TABLE IF NOT EXISTS `{{prefix}}livestock` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `farm_id` INT UNSIGNED NOT NULL DEFAULT 1,
    `eid` VARCHAR(40) NOT NULL,
    `name` VARCHAR(80) NOT NULL DEFAULT '',
    `species` VARCHAR(40) NOT NULL DEFAULT 'Cattle',
    `sex` VARCHAR(20) NOT NULL DEFAULT '',
    `dob` VARCHAR(10) NOT NULL DEFAULT '',
    `weight_kg` DOUBLE NULL,
    `target_weight_kg` DOUBLE NULL DEFAULT NULL,
    `health` ENUM('healthy','watch','sick','treatment') NOT NULL DEFAULT 'healthy',
    `health_notes` TEXT NOT NULL,
    `area_id` INT UNSIGNED NULL,
    `lat` DECIMAL(10,7) NULL,
    `lng` DECIMAL(10,7) NULL,
    `version` INT UNSIGNED NOT NULL DEFAULT 1,
    `area_since` DATE NULL DEFAULT NULL,
    `move_on` DATE NULL DEFAULT NULL,
    `status` VARCHAR(16) NOT NULL DEFAULT 'active',
    `status_date` DATE NULL DEFAULT NULL,
    `status_note` VARCHAR(240) NOT NULL DEFAULT '',
    `dam_id` INT UNSIGNED NULL DEFAULT NULL,
    `sire_id` INT UNSIGNED NULL DEFAULT NULL,
    `tag_history` TEXT NULL DEFAULT NULL,
    `deleted_at` DATETIME NULL DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `eid_farm` (`farm_id`, `eid`),
    KEY `area_idx` (`area_id`),
    KEY `farm_idx` (`farm_id`),
    CONSTRAINT `{{prefix}}livestock_area_fk` FOREIGN KEY (`area_id`)
        REFERENCES `{{prefix}}features` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Grazing, crop, spray, harvest and maintenance notes for one area.
CREATE TABLE IF NOT EXISTS `{{prefix}}records` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `farm_id` INT UNSIGNED NOT NULL DEFAULT 1,
    `feature_id` INT UNSIGNED NOT NULL,
    `kind` ENUM('grazing','crop','spray','fertiliser','harvest','maintenance','water','irrigation','issue','other')
        NOT NULL DEFAULT 'grazing',
    `record_date` DATE NULL,
    `note` TEXT NOT NULL,
    `yield_amount` DECIMAL(12,2) NULL DEFAULT NULL,
    `yield_unit` VARCHAR(12) NOT NULL DEFAULT '',
    `product` VARCHAR(120) NOT NULL DEFAULT '',
    `rate` VARCHAR(120) NOT NULL DEFAULT '',
    `reentry_until` DATE NULL DEFAULT NULL,
    `harvest_withhold_until` DATE NULL DEFAULT NULL,
    `issue_type` VARCHAR(40) NOT NULL DEFAULT '',
    `severity` VARCHAR(16) NOT NULL DEFAULT '',
    `issue_status` VARCHAR(16) NOT NULL DEFAULT '',
    `lat` DECIMAL(10,7) NULL DEFAULT NULL,
    `lng` DECIMAL(10,7) NULL DEFAULT NULL,
    `chemical_id` INT UNSIGNED NULL DEFAULT NULL,
    `chemical_qty` DOUBLE NOT NULL DEFAULT 0,
    `pest_name` VARCHAR(120) NOT NULL DEFAULT '',
    `pest_count` INT UNSIGNED NULL DEFAULT NULL,
    `affected_pct` DECIMAL(5,2) NULL DEFAULT NULL,
    `follow_up_on` DATE NULL DEFAULT NULL,
    `follow_up_reminder_id` INT UNSIGNED NULL DEFAULT NULL,
    `section_id` INT UNSIGNED NULL DEFAULT NULL,
    `version` INT UNSIGNED NOT NULL DEFAULT 1,
    `deleted_at` DATETIME NULL DEFAULT NULL,
    `equipment_id` INT UNSIGNED NULL DEFAULT NULL,
    `operator` VARCHAR(80) NOT NULL DEFAULT '',
    `hours_used` DOUBLE NULL DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `feature_idx` (`feature_id`),
    KEY `farm_idx` (`farm_id`),
    CONSTRAINT `{{prefix}}records_feature_fk` FOREIGN KEY (`feature_id`)
        REFERENCES `{{prefix}}features` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Photos of an area or an animal. The full image is a file in uploads/photos.
-- data_url keeps its public path, thumb_url keeps the small preview, and
-- file_path is the relative path of the stored file. Deleting a photo removes
-- its row and file.
CREATE TABLE IF NOT EXISTS `{{prefix}}photos` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `farm_id` INT UNSIGNED NOT NULL DEFAULT 1,
    `entity_type` ENUM('feature','animal','reminder','record') NOT NULL DEFAULT 'feature',
    `entity_id` INT UNSIGNED NOT NULL,
    `caption` VARCHAR(120) NOT NULL DEFAULT '',
    `data_url` MEDIUMTEXT NOT NULL,
    `thumb_url` MEDIUMTEXT NULL,
    `file_path` VARCHAR(255) NOT NULL DEFAULT '',
    `taken_at` DATETIME NULL DEFAULT NULL,
    `lat` DECIMAL(10,7) NULL DEFAULT NULL,
    `lng` DECIMAL(10,7) NULL DEFAULT NULL,
    `version` INT UNSIGNED NOT NULL DEFAULT 1,
    `deleted_at` DATETIME NULL DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `entity_idx` (`entity_type`, `entity_id`),
    KEY `farm_idx` (`farm_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Activity log. Shows changes, moves, bin actions and restores in the editor.
CREATE TABLE IF NOT EXISTS `{{prefix}}history` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `farm_id` INT UNSIGNED NOT NULL DEFAULT 1,
    `entity_type` ENUM('feature','animal','farm','record','reminder','photo') NOT NULL DEFAULT 'feature',
    `entity_id` INT UNSIGNED NOT NULL DEFAULT 0,
    `action` VARCHAR(24) NOT NULL DEFAULT 'update',
    `summary` VARCHAR(240) NOT NULL,
    `details` MEDIUMTEXT NULL,
    `actor` VARCHAR(120) NOT NULL DEFAULT '',
    `target_type` ENUM('','feature','animal') NOT NULL DEFAULT '',
    `target_id` INT UNSIGNED NOT NULL DEFAULT 0,
    `batch_id` VARCHAR(40) NOT NULL DEFAULT '',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `farm_idx` (`farm_id`),
    KEY `entity_idx` (`entity_type`, `entity_id`),
    KEY `created_idx` (`created_at`),
    KEY `batch_idx` (`batch_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Planting, harvest and animal care reminders. A done reminder stays listed.
-- entity_type and entity_id link a reminder to one area or one animal.
CREATE TABLE IF NOT EXISTS `{{prefix}}reminders` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `farm_id` INT UNSIGNED NOT NULL DEFAULT 1,
    `title` VARCHAR(160) NOT NULL,
    `kind` VARCHAR(24) NOT NULL DEFAULT 'other',
    `due_on` DATE NULL DEFAULT NULL,
    `repeat_days` INT UNSIGNED NULL DEFAULT NULL,
    `note` VARCHAR(500) NOT NULL DEFAULT '',
    `entity_type` ENUM('','feature','animal','section') NOT NULL DEFAULT '',
    `entity_id` INT UNSIGNED NULL DEFAULT NULL,
    `done` TINYINT(1) NOT NULL DEFAULT 0,
    `assignee` VARCHAR(80) NOT NULL DEFAULT '',
    `done_by` VARCHAR(80) NOT NULL DEFAULT '',
    `done_at` DATETIME NULL DEFAULT NULL,
    `proof_photo_id` INT UNSIGNED NULL DEFAULT NULL,
    `version` INT UNSIGNED NOT NULL DEFAULT 1,
    `deleted_at` DATETIME NULL DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `farm_idx` (`farm_id`),
    KEY `due_idx` (`due_on`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Dated treatment and weight records for one animal.
CREATE TABLE IF NOT EXISTS `{{prefix}}animal_records` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `farm_id` INT UNSIGNED NOT NULL DEFAULT 1,
    `animal_id` INT UNSIGNED NOT NULL,
    `kind` ENUM('treatment','weight') NOT NULL DEFAULT 'treatment',
    `record_date` DATE NULL,
    `weight_kg` DOUBLE NULL,
    `note` TEXT NOT NULL,
    `medicine` VARCHAR(120) NOT NULL DEFAULT '',
    `dose` VARCHAR(120) NOT NULL DEFAULT '',
    `withdrawal_until` DATE NULL DEFAULT NULL,
    `meat_withdrawal_until` DATE NULL DEFAULT NULL,
    `milk_withdrawal_until` DATE NULL DEFAULT NULL,
    `version` INT UNSIGNED NOT NULL DEFAULT 1,
    `deleted_at` DATETIME NULL DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `animal_idx` (`animal_id`),
    KEY `farm_idx` (`farm_id`),
    CONSTRAINT `{{prefix}}animal_records_animal_fk` FOREIGN KEY (`animal_id`)
        REFERENCES `{{prefix}}livestock` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Results of queued offline changes. An op_id is saved once, so a repeated
-- send returns the first result and does not make the change twice.
CREATE TABLE IF NOT EXISTS `{{prefix}}client_ops` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `farm_id` INT UNSIGNED NOT NULL DEFAULT 1,
    `op_id` VARCHAR(64) NOT NULL,
    `resource` VARCHAR(24) NOT NULL DEFAULT '',
    `result_status` SMALLINT UNSIGNED NOT NULL DEFAULT 200,
    `result_body` MEDIUMTEXT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `op_unique` (`farm_id`, `op_id`),
    KEY `farm_idx` (`farm_id`),
    KEY `created_idx` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Sign-in and access events for the audit log.
CREATE TABLE IF NOT EXISTS `{{prefix}}auth_log` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `farm_id` INT UNSIGNED NOT NULL DEFAULT 0,
    `actor` VARCHAR(120) NOT NULL DEFAULT '',
    `action` VARCHAR(40) NOT NULL DEFAULT '',
    `detail` VARCHAR(255) NOT NULL DEFAULT '',
    `ip` VARCHAR(64) NOT NULL DEFAULT '',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `farm_idx` (`farm_id`),
    KEY `created_idx` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Labeled read-only share links and their expiry and revoke state.
CREATE TABLE IF NOT EXISTS `{{prefix}}share_links` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `farm_id` INT UNSIGNED NOT NULL DEFAULT 1,
    `label` VARCHAR(120) NOT NULL DEFAULT '',
    `view_name` VARCHAR(120) NOT NULL DEFAULT '',
    `expires_at` DATETIME NULL DEFAULT NULL,
    `created_by` VARCHAR(120) NOT NULL DEFAULT '',
    `revoked_at` DATETIME NULL DEFAULT NULL,
    `layers` VARCHAR(255) NOT NULL DEFAULT '',
    `hide_notes` TINYINT(1) NOT NULL DEFAULT 0,
    `passcode_hash` VARCHAR(255) NOT NULL DEFAULT '',
    `open_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `first_used_at` DATETIME NULL DEFAULT NULL,
    `last_used_at` DATETIME NULL DEFAULT NULL,
    `last_ip` VARCHAR(64) NOT NULL DEFAULT '',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `farm_idx` (`farm_id`),
    KEY `created_idx` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Saved backups made before a restore, so a restore can be undone.
CREATE TABLE IF NOT EXISTS `{{prefix}}backup_snapshots` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `farm_id` INT UNSIGNED NOT NULL DEFAULT 1,
    `reason` VARCHAR(120) NOT NULL DEFAULT '',
    `created_by` VARCHAR(120) NOT NULL DEFAULT '',
    `payload` LONGTEXT NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `farm_idx` (`farm_id`),
    KEY `created_idx` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Signed-in browser sessions, so a person can sign out another device.
CREATE TABLE IF NOT EXISTS `{{prefix}}sessions` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `session_key` CHAR(64) NOT NULL,
    `username` VARCHAR(120) NOT NULL DEFAULT '',
    `name` VARCHAR(120) NOT NULL DEFAULT '',
    `ip` VARCHAR(64) NOT NULL DEFAULT '',
    `user_agent` VARCHAR(255) NOT NULL DEFAULT '',
    `auth_at` INT UNSIGNED NOT NULL DEFAULT 0,
    `seen_at` INT UNSIGNED NOT NULL DEFAULT 0,
    `revoked_at` DATETIME NULL DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `session_key_unique` (`session_key`),
    KEY `user_idx` (`username`),
    KEY `seen_idx` (`seen_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Who is looking at the farm now, for live updates and item warnings.
CREATE TABLE IF NOT EXISTS `{{prefix}}presence` (
    `farm_id` INT UNSIGNED NOT NULL DEFAULT 1,
    `client_id` VARCHAR(64) NOT NULL,
    `user_name` VARCHAR(120) NOT NULL DEFAULT '',
    `item_type` VARCHAR(16) NOT NULL DEFAULT '',
    `item_id` INT UNSIGNED NOT NULL DEFAULT 0,
    `seen_at` INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`farm_id`, `client_id`),
    KEY `seen_idx` (`seen_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Withdrawal defaults by species and medicine.
CREATE TABLE IF NOT EXISTS `{{prefix}}treatment_rules` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `farm_id` INT UNSIGNED NOT NULL DEFAULT 1,
    `species` VARCHAR(40) NOT NULL DEFAULT '',
    `medicine` VARCHAR(120) NOT NULL DEFAULT '',
    `meat_days` INT UNSIGNED NULL DEFAULT NULL,
    `milk_days` INT UNSIGNED NULL DEFAULT NULL,
    `dose_days` INT UNSIGNED NULL DEFAULT NULL,
    `note` VARCHAR(240) NOT NULL DEFAULT '',
    `version` INT UNSIGNED NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `farm_idx` (`farm_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Births, purchases, sales, deaths, transfers and area moves per animal.
CREATE TABLE IF NOT EXISTS `{{prefix}}animal_movements` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `farm_id` INT UNSIGNED NOT NULL DEFAULT 1,
    `animal_id` INT UNSIGNED NOT NULL,
    `move_date` DATE NULL DEFAULT NULL,
    `kind` VARCHAR(20) NOT NULL DEFAULT 'move',
    `from_area_id` INT UNSIGNED NULL DEFAULT NULL,
    `to_area_id` INT UNSIGNED NULL DEFAULT NULL,
    `note` VARCHAR(240) NOT NULL DEFAULT '',
    `waybill` VARCHAR(80) NOT NULL DEFAULT '',
    `truck` VARCHAR(80) NOT NULL DEFAULT '',
    `driver` VARCHAR(80) NOT NULL DEFAULT '',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `farm_idx` (`farm_id`),
    KEY `animal_idx` (`animal_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Cross-hatched monitoring sections inside areas.
CREATE TABLE IF NOT EXISTS `{{prefix}}area_sections` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `farm_id` INT UNSIGNED NOT NULL DEFAULT 1,
    `feature_id` INT UNSIGNED NOT NULL,
    `name` VARCHAR(120) NOT NULL DEFAULT '',
    `section_type` VARCHAR(24) NOT NULL DEFAULT 'pest',
    `severity` TINYINT UNSIGNED NOT NULL DEFAULT 3,
    `lat` DECIMAL(10,7) NOT NULL,
    `lng` DECIMAL(10,7) NOT NULL,
    `width_m` DOUBLE NOT NULL DEFAULT 10,
    `height_m` DOUBLE NOT NULL DEFAULT 10,
    `rotation_deg` DOUBLE NOT NULL DEFAULT 0,
    `notes` VARCHAR(500) NOT NULL DEFAULT '',
    `next_check_on` DATE NULL DEFAULT NULL,
    `last_checked_on` DATE NULL DEFAULT NULL,
    `version` INT UNSIGNED NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `farm_idx` (`farm_id`),
    KEY `feature_idx` (`feature_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Dated grade and size history for each monitoring section.
CREATE TABLE IF NOT EXISTS `{{prefix}}area_section_history` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `farm_id` INT UNSIGNED NOT NULL DEFAULT 1,
    `section_id` INT UNSIGNED NOT NULL,
    `feature_id` INT UNSIGNED NOT NULL,
    `action` VARCHAR(16) NOT NULL DEFAULT 'updated',
    `name` VARCHAR(120) NOT NULL DEFAULT '',
    `section_type` VARCHAR(24) NOT NULL DEFAULT 'pest',
    `severity` TINYINT UNSIGNED NOT NULL DEFAULT 3,
    `width_m` DOUBLE NOT NULL DEFAULT 10,
    `height_m` DOUBLE NOT NULL DEFAULT 10,
    `notes` VARCHAR(500) NOT NULL DEFAULT '',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `farm_idx` (`farm_id`),
    KEY `section_idx` (`section_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Soil and nutrition lab tests, with one row per sample area and test.
CREATE TABLE IF NOT EXISTS `{{prefix}}soil_tests` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `farm_id` INT UNSIGNED NOT NULL DEFAULT 1,
    `feature_id` INT UNSIGNED NULL DEFAULT NULL,
    `section_id` INT UNSIGNED NULL DEFAULT NULL,
    `lat` DECIMAL(10,7) NULL DEFAULT NULL,
    `lng` DECIMAL(10,7) NULL DEFAULT NULL,
    `lab_name` VARCHAR(120) NOT NULL DEFAULT '',
    `sample_ref` VARCHAR(80) NOT NULL DEFAULT '',
    `sampled_on` DATE NULL DEFAULT NULL,
    `received_on` DATE NULL DEFAULT NULL,
    `next_due_on` DATE NULL DEFAULT NULL,
    `notes` VARCHAR(500) NOT NULL DEFAULT '',
    `version` INT UNSIGNED NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `farm_idx` (`farm_id`),
    KEY `feature_idx` (`feature_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Depth layers for a soil lab test.
CREATE TABLE IF NOT EXISTS `{{prefix}}soil_test_depths` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `farm_id` INT UNSIGNED NOT NULL DEFAULT 1,
    `test_id` INT UNSIGNED NOT NULL,
    `depth_from_cm` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `depth_to_cm` SMALLINT UNSIGNED NOT NULL DEFAULT 10,
    `ph` DECIMAL(4,2) NULL DEFAULT NULL,
    `organic_carbon_pct` DECIMAL(5,2) NULL DEFAULT NULL,
    `nitrogen` DECIMAL(8,3) NULL DEFAULT NULL,
    `phosphorus` DECIMAL(8,3) NULL DEFAULT NULL,
    `potassium` DECIMAL(8,3) NULL DEFAULT NULL,
    `sulfur` DECIMAL(8,3) NULL DEFAULT NULL,
    `calcium` DECIMAL(8,2) NULL DEFAULT NULL,
    `magnesium` DECIMAL(8,2) NULL DEFAULT NULL,
    `lime_requirement_t_ha` DECIMAL(6,2) NULL DEFAULT NULL,
    `note` VARCHAR(240) NOT NULL DEFAULT '',
    `sort_order` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `farm_idx` (`farm_id`),
    KEY `test_idx` (`test_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Lime and fertiliser applied to areas for nutrition balances and yield comparisons.
CREATE TABLE IF NOT EXISTS `{{prefix}}soil_applications` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `farm_id` INT UNSIGNED NOT NULL DEFAULT 1,
    `feature_id` INT UNSIGNED NOT NULL,
    `section_id` INT UNSIGNED NULL DEFAULT NULL,
    `applied_on` DATE NOT NULL,
    `kind` VARCHAR(20) NOT NULL DEFAULT 'fertiliser',
    `product` VARCHAR(120) NOT NULL DEFAULT '',
    `quantity` DOUBLE NOT NULL DEFAULT 0,
    `unit` VARCHAR(12) NOT NULL DEFAULT 'kg',
    `n_pct` DECIMAL(6,2) NULL DEFAULT NULL,
    `p_pct` DECIMAL(6,2) NULL DEFAULT NULL,
    `k_pct` DECIMAL(6,2) NULL DEFAULT NULL,
    `s_pct` DECIMAL(6,2) NULL DEFAULT NULL,
    `lime_equivalent_pct` DECIMAL(6,2) NULL DEFAULT NULL,
    `notes` VARCHAR(500) NOT NULL DEFAULT '',
    `version` INT UNSIGNED NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `farm_idx` (`farm_id`),
    KEY `feature_idx` (`feature_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- Equipment inventory. Map fields place the machine on the farm map.
CREATE TABLE IF NOT EXISTS `{{prefix}}equipment` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `farm_id` INT UNSIGNED NOT NULL DEFAULT 1,
    `name` VARCHAR(120) NOT NULL,
    `equipment_type` VARCHAR(24) NOT NULL DEFAULT 'tractor',
    `brand` VARCHAR(80) NOT NULL DEFAULT '',
    `model` VARCHAR(80) NOT NULL DEFAULT '',
    `serial_number` VARCHAR(80) NOT NULL DEFAULT '',
    `registration` VARCHAR(40) NOT NULL DEFAULT '',
    `year` SMALLINT UNSIGNED NULL DEFAULT NULL,
    `status` VARCHAR(24) NOT NULL DEFAULT 'active',
    `ownership` VARCHAR(16) NOT NULL DEFAULT 'owned',
    `meter_type` VARCHAR(8) NOT NULL DEFAULT 'hours',
    `meter_reading` DOUBLE NULL DEFAULT NULL,
    `fuel_type` VARCHAR(20) NOT NULL DEFAULT 'diesel',
    `tank_capacity` DOUBLE NULL DEFAULT NULL,
    `service_interval_hours` DOUBLE NULL DEFAULT NULL,
    `service_interval_days` INT UNSIGNED NULL DEFAULT NULL,
    `last_service_hours` DOUBLE NULL DEFAULT NULL,
    `last_service_on` DATE NULL DEFAULT NULL,
    `next_service_hours` DOUBLE NULL DEFAULT NULL,
    `next_service_on` DATE NULL DEFAULT NULL,
    `purchase_on` DATE NULL DEFAULT NULL,
    `purchase_price` DECIMAL(12,2) NULL DEFAULT NULL,
    `warranty_until` DATE NULL DEFAULT NULL,
    `insurance_policy` VARCHAR(80) NOT NULL DEFAULT '',
    `insurance_until` DATE NULL DEFAULT NULL,
    `registration_until` DATE NULL DEFAULT NULL,
    `assigned_area_id` INT UNSIGNED NULL DEFAULT NULL,
    `lat` DECIMAL(10,7) NULL DEFAULT NULL,
    `lng` DECIMAL(10,7) NULL DEFAULT NULL,
    `width_m` DOUBLE NOT NULL DEFAULT 6,
    `height_m` DOUBLE NOT NULL DEFAULT 3,
    `rotation_deg` DOUBLE NOT NULL DEFAULT 0,
    `notes` VARCHAR(500) NOT NULL DEFAULT '',
    `version` INT UNSIGNED NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `farm_idx` (`farm_id`),
    KEY `type_idx` (`equipment_type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Service, repair and inspection records for equipment.
CREATE TABLE IF NOT EXISTS `{{prefix}}equipment_service` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `farm_id` INT UNSIGNED NOT NULL DEFAULT 1,
    `equipment_id` INT UNSIGNED NOT NULL,
    `service_on` DATE NOT NULL,
    `service_type` VARCHAR(20) NOT NULL DEFAULT 'service',
    `meter_reading` DOUBLE NULL DEFAULT NULL,
    `description` VARCHAR(300) NOT NULL DEFAULT '',
    `parts_cost` DECIMAL(12,2) NULL DEFAULT NULL,
    `labour_cost` DECIMAL(12,2) NULL DEFAULT NULL,
    `mechanic` VARCHAR(80) NOT NULL DEFAULT '',
    `next_due_hours` DOUBLE NULL DEFAULT NULL,
    `next_due_on` DATE NULL DEFAULT NULL,
    `notes` VARCHAR(500) NOT NULL DEFAULT '',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `farm_idx` (`farm_id`),
    KEY `equipment_idx` (`equipment_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- History log for equipment changes, service and use.
CREATE TABLE IF NOT EXISTS `{{prefix}}equipment_history` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `farm_id` INT UNSIGNED NOT NULL DEFAULT 1,
    `equipment_id` INT UNSIGNED NOT NULL,
    `event_on` DATE NULL DEFAULT NULL,
    `action` VARCHAR(24) NOT NULL DEFAULT 'note',
    `status` VARCHAR(24) NOT NULL DEFAULT '',
    `meter_reading` DOUBLE NULL DEFAULT NULL,
    `notes` VARCHAR(500) NOT NULL DEFAULT '',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `farm_idx` (`farm_id`),
    KEY `equipment_idx` (`equipment_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Fuel and lubricant stock, with fuel type and tank details.
CREATE TABLE IF NOT EXISTS `{{prefix}}fuel_stock` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `farm_id` INT UNSIGNED NOT NULL DEFAULT 1,
    `name` VARCHAR(120) NOT NULL,
    `fuel_type` VARCHAR(24) NOT NULL DEFAULT 'diesel',
    `quantity` DOUBLE NOT NULL DEFAULT 0,
    `unit` VARCHAR(20) NOT NULL DEFAULT 'L',
    `capacity` DOUBLE NULL DEFAULT NULL,
    `low_level` DOUBLE NOT NULL DEFAULT 0,
    `supplier` VARCHAR(120) NOT NULL DEFAULT '',
    `last_delivery_on` DATE NULL DEFAULT NULL,
    `unit_price` DECIMAL(10,3) NULL DEFAULT NULL,
    `notes` VARCHAR(300) NOT NULL DEFAULT '',
    `version` INT UNSIGNED NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `farm_idx` (`farm_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Fuel in and out records linked to stock and machines.
CREATE TABLE IF NOT EXISTS `{{prefix}}fuel_records` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `farm_id` INT UNSIGNED NOT NULL DEFAULT 1,
    `fuel_stock_id` INT UNSIGNED NOT NULL,
    `equipment_id` INT UNSIGNED NULL DEFAULT NULL,
    `record_type` VARCHAR(12) NOT NULL DEFAULT 'delivery',
    `occurred_on` DATE NOT NULL,
    `quantity` DOUBLE NOT NULL DEFAULT 0,
    `unit` VARCHAR(20) NOT NULL DEFAULT 'L',
    `unit_price` DECIMAL(10,3) NULL DEFAULT NULL,
    `total_cost` DECIMAL(12,2) NULL DEFAULT NULL,
    `meter_reading` DOUBLE NULL DEFAULT NULL,
    `feature_id` INT UNSIGNED NULL DEFAULT NULL,
    `reference` VARCHAR(120) NOT NULL DEFAULT '',
    `notes` VARCHAR(500) NOT NULL DEFAULT '',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `farm_idx` (`farm_id`),
    KEY `equipment_idx` (`equipment_id`),
    KEY `stock_idx` (`fuel_stock_id`),
    KEY `date_idx` (`farm_id`, `occurred_on`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Registered sensor devices, with units for each named value.
CREATE TABLE IF NOT EXISTS `{{prefix}}sensors` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `farm_id` INT UNSIGNED NOT NULL DEFAULT 1,
    `device_id` VARCHAR(80) NOT NULL,
    `name` VARCHAR(120) NOT NULL,
    `sensor_type` VARCHAR(24) NOT NULL DEFAULT 'general',
    `feature_id` INT UNSIGNED NULL DEFAULT NULL,
    `location` VARCHAR(160) NOT NULL DEFAULT '',
    `status` VARCHAR(16) NOT NULL DEFAULT 'active',
    `units_json` TEXT NULL DEFAULT NULL,
    `lat` DOUBLE NULL DEFAULT NULL,
    `lng` DOUBLE NULL DEFAULT NULL,
    `stale_after_minutes` INT UNSIGNED NOT NULL DEFAULT 1440,
    `calibration_json` TEXT NULL DEFAULT NULL,
    `notes` VARCHAR(500) NOT NULL DEFAULT '',
    `last_seen_at` DATETIME NULL DEFAULT NULL,
    `version` INT UNSIGNED NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `farm_device_unique` (`farm_id`, `device_id`),
    KEY `farm_idx` (`farm_id`),
    KEY `feature_idx` (`feature_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Sensor readings with named numeric values in JSON, stored in UTC.
CREATE TABLE IF NOT EXISTS `{{prefix}}sensor_readings` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `farm_id` INT UNSIGNED NOT NULL DEFAULT 1,
    `sensor_id` INT UNSIGNED NOT NULL,
    `recorded_at` DATETIME NOT NULL,
    `values_json` TEXT NOT NULL,
    `battery_pct` DOUBLE NULL DEFAULT NULL,
    `signal` DOUBLE NULL DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `farm_idx` (`farm_id`),
    KEY `sensor_time_idx` (`farm_id`, `sensor_id`, `recorded_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Low and high alert limits for one sensor value.
CREATE TABLE IF NOT EXISTS `{{prefix}}sensor_thresholds` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `farm_id` INT UNSIGNED NOT NULL DEFAULT 1,
    `sensor_id` INT UNSIGNED NOT NULL,
    `metric` VARCHAR(60) NOT NULL,
    `low_limit` DOUBLE NULL DEFAULT NULL,
    `high_limit` DOUBLE NULL DEFAULT NULL,
    `enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `version` INT UNSIGNED NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `farm_sensor_metric_unique` (`farm_id`, `sensor_id`, `metric`),
    KEY `farm_idx` (`farm_id`),
    KEY `sensor_idx` (`sensor_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Open and resolved sensor alerts made by reading thresholds.
CREATE TABLE IF NOT EXISTS `{{prefix}}sensor_alerts` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `farm_id` INT UNSIGNED NOT NULL DEFAULT 1,
    `sensor_id` INT UNSIGNED NOT NULL,
    `metric` VARCHAR(60) NOT NULL,
    `reading_id` INT UNSIGNED NULL DEFAULT NULL,
    `level` VARCHAR(8) NOT NULL DEFAULT 'low',
    `value` DOUBLE NOT NULL DEFAULT 0,
    `threshold_value` DOUBLE NOT NULL DEFAULT 0,
    `status` VARCHAR(12) NOT NULL DEFAULT 'open',
    `message` VARCHAR(300) NOT NULL DEFAULT '',
    `triggered_at` DATETIME NOT NULL,
    `resolved_at` DATETIME NULL DEFAULT NULL,
    `acknowledged_at` DATETIME NULL DEFAULT NULL,
    `acknowledged_by` VARCHAR(120) NOT NULL DEFAULT '',
    `snoozed_until` DATETIME NULL DEFAULT NULL,
    `note` VARCHAR(240) NOT NULL DEFAULT '',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `farm_idx` (`farm_id`),
    KEY `sensor_idx` (`sensor_id`),
    KEY `status_idx` (`farm_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Saved results for sensor reading idempotency keys.
CREATE TABLE IF NOT EXISTS `{{prefix}}sensor_batches` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `farm_id` INT UNSIGNED NOT NULL DEFAULT 1,
    `idempotency_key` VARCHAR(120) NOT NULL,
    `result_json` MEDIUMTEXT NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `farm_key_unique` (`farm_id`, `idempotency_key`),
    KEY `farm_idx` (`farm_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Chemical stock for treatments and spray records.
CREATE TABLE IF NOT EXISTS `{{prefix}}chemicals` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `farm_id` INT UNSIGNED NOT NULL DEFAULT 1,
    `name` VARCHAR(120) NOT NULL,
    `active_ingredient` VARCHAR(120) NOT NULL DEFAULT '',
    `batch` VARCHAR(80) NOT NULL DEFAULT '',
    `quantity` DOUBLE NOT NULL DEFAULT 0,
    `unit` VARCHAR(20) NOT NULL DEFAULT 'L',
    `low_level` DOUBLE NOT NULL DEFAULT 0,
    `expiry_on` DATE NULL DEFAULT NULL,
    `default_rate` VARCHAR(120) NOT NULL DEFAULT '',
    `reentry_days` INT UNSIGNED NULL DEFAULT NULL,
    `withhold_days` INT UNSIGNED NULL DEFAULT NULL,
    `note` VARCHAR(240) NOT NULL DEFAULT '',
    `version` INT UNSIGNED NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `farm_idx` (`farm_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Feed stock for the farm.
CREATE TABLE IF NOT EXISTS `{{prefix}}feed_stock` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `farm_id` INT UNSIGNED NOT NULL DEFAULT 1,
    `name` VARCHAR(120) NOT NULL,
    `feed_type` VARCHAR(80) NOT NULL DEFAULT '',
    `batch` VARCHAR(80) NOT NULL DEFAULT '',
    `quantity` DOUBLE NOT NULL DEFAULT 0,
    `unit` VARCHAR(20) NOT NULL DEFAULT 'kg',
    `low_level` DOUBLE NOT NULL DEFAULT 0,
    `expiry_on` DATE NULL DEFAULT NULL,
    `note` VARCHAR(240) NOT NULL DEFAULT '',
    `version` INT UNSIGNED NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `farm_idx` (`farm_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Rain records for the farm or one area.
CREATE TABLE IF NOT EXISTS `{{prefix}}rainfall` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `farm_id` INT UNSIGNED NOT NULL DEFAULT 1,
    `rain_date` DATE NULL DEFAULT NULL,
    `amount_mm` DECIMAL(8,2) NOT NULL DEFAULT 0,
    `area_id` INT UNSIGNED NULL DEFAULT NULL,
    `note` VARCHAR(240) NOT NULL DEFAULT '',
    `version` INT UNSIGNED NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `farm_idx` (`farm_id`),
    KEY `date_idx` (`rain_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One planting of a crop or plant in a garden or crop area.
CREATE TABLE IF NOT EXISTS `{{prefix}}garden_plantings` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `farm_id` INT UNSIGNED NOT NULL DEFAULT 1,
    `feature_id` INT UNSIGNED NOT NULL,
    `crop_type` VARCHAR(60) NOT NULL DEFAULT '',
    `variety` VARCHAR(80) NOT NULL DEFAULT '',
    `quantity` INT UNSIGNED NULL DEFAULT NULL,
    `planted_on` DATE NULL DEFAULT NULL,
    `expected_harvest_on` DATE NULL DEFAULT NULL,
    `harvested_on` DATE NULL DEFAULT NULL,
    `status` VARCHAR(16) NOT NULL DEFAULT 'planted',
    `spacing_cm` SMALLINT UNSIGNED NULL DEFAULT NULL,
    `harvest_interval_days` SMALLINT UNSIGNED NULL DEFAULT NULL,
    `notes` VARCHAR(500) NOT NULL DEFAULT '',
    `version` INT UNSIGNED NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `farm_idx` (`farm_id`),
    KEY `feature_idx` (`feature_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One harvest or pick from a garden or crop planting.
CREATE TABLE IF NOT EXISTS `{{prefix}}garden_harvests` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `farm_id` INT UNSIGNED NOT NULL DEFAULT 1,
    `planting_id` INT UNSIGNED NOT NULL,
    `feature_id` INT UNSIGNED NOT NULL,
    `harvested_on` DATE NOT NULL,
    `quantity` INT UNSIGNED NULL DEFAULT NULL,
    `weight_kg` DECIMAL(10,2) NULL DEFAULT NULL,
    `notes` VARCHAR(240) NOT NULL DEFAULT '',
    `version` INT UNSIGNED NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `farm_idx` (`farm_id`),
    KEY `planting_idx` (`planting_id`),
    KEY `feature_idx` (`feature_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One irrigation zone, with an optional bed or crop area and water asset.
CREATE TABLE IF NOT EXISTS `{{prefix}}irrigation_zones` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `farm_id` INT UNSIGNED NOT NULL DEFAULT 1,
    `name` VARCHAR(120) NOT NULL DEFAULT '',
    `feature_id` INT UNSIGNED NULL DEFAULT NULL,
    `water_asset_id` INT UNSIGNED NULL DEFAULT NULL,
    `irrigation_type` VARCHAR(40) NOT NULL DEFAULT '',
    `emitter_rate_lph` DOUBLE NULL DEFAULT NULL,
    `run_minutes` SMALLINT UNSIGNED NULL DEFAULT NULL,
    `interval_days` SMALLINT UNSIGNED NULL DEFAULT NULL,
    `start_time` VARCHAR(5) NOT NULL DEFAULT '',
    `active` TINYINT(1) NOT NULL DEFAULT 1,
    `last_run_on` DATE NULL DEFAULT NULL,
    `notes` VARCHAR(500) NOT NULL DEFAULT '',
    `version` INT UNSIGNED NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `farm_idx` (`farm_id`),
    KEY `feature_idx` (`feature_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Plants for garden, crop, tree and shrub plant types on one farm.
CREATE TABLE IF NOT EXISTS `{{prefix}}plant_types` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `farm_id` INT UNSIGNED NOT NULL DEFAULT 1,
    `name` VARCHAR(80) NOT NULL DEFAULT '',
    `sub_species` VARCHAR(80) NOT NULL DEFAULT '',
    `group_name` VARCHAR(60) NOT NULL DEFAULT 'Other',
    `growing_season` VARCHAR(120) NOT NULL DEFAULT '',
    `regions` VARCHAR(200) NOT NULL DEFAULT '',
    `soil_types` VARCHAR(200) NOT NULL DEFAULT '',
    `soil_ph_min` DOUBLE NULL DEFAULT NULL,
    `soil_ph_max` DOUBLE NULL DEFAULT NULL,
    `water_needs` VARCHAR(60) NOT NULL DEFAULT '',
    `sun_needs` VARCHAR(60) NOT NULL DEFAULT '',
    `spacing_cm` SMALLINT UNSIGNED NULL DEFAULT NULL,
    `row_spacing_cm` SMALLINT UNSIGNED NULL DEFAULT NULL,
    `days_to_harvest` SMALLINT UNSIGNED NULL DEFAULT NULL,
    `companions` VARCHAR(500) NOT NULL DEFAULT '',
    `avoid_plants` VARCHAR(500) NOT NULL DEFAULT '',
    `notes` VARCHAR(1000) NOT NULL DEFAULT '',
    `image_url` MEDIUMTEXT NULL DEFAULT NULL,
    `mature_height_m` DOUBLE NULL DEFAULT NULL,
    `years_to_fruit` SMALLINT UNSIGNED NULL DEFAULT NULL,
    `years_to_maturity` SMALLINT UNSIGNED NULL DEFAULT NULL,
    `lifespan_years` SMALLINT UNSIGNED NULL DEFAULT NULL,
    `cut_and_come_again` TINYINT(1) NOT NULL DEFAULT 0,
    `harvest_interval_days` SMALLINT UNSIGNED NULL DEFAULT NULL,
    `version` INT UNSIGNED NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `farm_idx` (`farm_id`),
    KEY `name_idx` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Editable plant groups. builtin_key links a row to one built-in group label.
CREATE TABLE IF NOT EXISTS `{{prefix}}plant_groups` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `farm_id` INT UNSIGNED NOT NULL DEFAULT 1,
    `name` VARCHAR(60) NOT NULL DEFAULT '',
    `builtin_key` VARCHAR(40) NOT NULL DEFAULT '',
    `version` INT UNSIGNED NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `farm_idx` (`farm_id`),
    KEY `name_idx` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Plant changes sent by a user who is not a manager, waiting for manager approval.
-- action is create, update or delete. payload is JSON for the plant fields.
CREATE TABLE IF NOT EXISTS `{{prefix}}plant_type_changes` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `farm_id` INT UNSIGNED NOT NULL DEFAULT 1,
    `plant_id` INT UNSIGNED NOT NULL DEFAULT 0,
    `action` VARCHAR(12) NOT NULL DEFAULT 'update',
    `plant_name` VARCHAR(80) NOT NULL DEFAULT '',
    `payload` LONGTEXT NULL DEFAULT NULL,
    `base_version` INT UNSIGNED NULL DEFAULT NULL,
    `submitted_by` VARCHAR(120) NOT NULL DEFAULT '',
    `submitted_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `farm_idx` (`farm_id`),
    KEY `plant_idx` (`plant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- API tokens for one farm. scope is read (GET only) or write (GET and edits).
CREATE TABLE IF NOT EXISTS `{{prefix}}api_tokens` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `farm_id` INT UNSIGNED NOT NULL DEFAULT 1,
    `label` VARCHAR(120) NOT NULL DEFAULT '',
    `token_hash` CHAR(64) NOT NULL,
    `created_by` VARCHAR(120) NOT NULL DEFAULT '',
    `scope` VARCHAR(16) NOT NULL DEFAULT 'read',
    `expires_at` DATETIME NULL DEFAULT NULL,
    `last_used_at` DATETIME NULL DEFAULT NULL,
    `last_used_ip` VARCHAR(64) NOT NULL DEFAULT '',
    `revoked_at` DATETIME NULL DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `token_hash_unique` (`token_hash`),
    KEY `farm_idx` (`farm_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Change webhooks with HMAC-signed payloads.
CREATE TABLE IF NOT EXISTS `{{prefix}}webhooks` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `farm_id` INT UNSIGNED NOT NULL DEFAULT 1,
    `label` VARCHAR(120) NOT NULL DEFAULT '',
    `url` VARCHAR(500) NOT NULL,
    `secret` VARCHAR(120) NOT NULL DEFAULT '',
    `secret_rotated_at` DATETIME NULL DEFAULT NULL,
    `active` TINYINT(1) NOT NULL DEFAULT 1,
    `last_status` SMALLINT NOT NULL DEFAULT 0,
    `last_called_at` DATETIME NULL DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `farm_idx` (`farm_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row for each reminder alert sent to a channel, with its result.
CREATE TABLE IF NOT EXISTS `{{prefix}}notification_deliveries` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `farm_id` INT UNSIGNED NOT NULL DEFAULT 1,
    `channel` VARCHAR(16) NOT NULL DEFAULT '',
    `status` VARCHAR(16) NOT NULL DEFAULT '',
    `error` VARCHAR(500) NOT NULL DEFAULT '',
    `item_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `farm_idx` (`farm_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- SQL accounts for the public sign-in page. farms is '*' for every farm or a JSON list of farm ids.
CREATE TABLE IF NOT EXISTS `{{prefix}}users` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `username` VARCHAR(120) NOT NULL,
    `name` VARCHAR(120) NOT NULL DEFAULT '',
    `email` VARCHAR(190) NOT NULL DEFAULT '',
    `password_hash` VARCHAR(255) NOT NULL,
    `role` VARCHAR(16) NOT NULL DEFAULT 'viewer',
    `farms` VARCHAR(500) NOT NULL DEFAULT '[]',
    `active` TINYINT(1) NOT NULL DEFAULT 1,
    `two_factor` TINYINT(1) NOT NULL DEFAULT 0,
    `can_manage_plants` TINYINT(1) NOT NULL DEFAULT 0,
    `theme` VARCHAR(8) NOT NULL DEFAULT 'light',
    `webhook_url` VARCHAR(500) NOT NULL DEFAULT '',
    `notify` TEXT NULL DEFAULT NULL,
    `last_login_at` DATETIME NULL DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `username_unique` (`username`),
    KEY `email_idx` (`email`),
    KEY `active_idx` (`active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One-time password reset tokens. Only a SHA-256 hash of each token is stored.
CREATE TABLE IF NOT EXISTS `{{prefix}}password_resets` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` INT UNSIGNED NOT NULL,
    `token_hash` CHAR(64) NOT NULL,
    `expires_at` DATETIME NOT NULL,
    `used_at` DATETIME NULL DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `token_hash_unique` (`token_hash`),
    KEY `user_idx` (`user_id`),
    KEY `expires_idx` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Feature switches that a manager can change on the admin features page.
CREATE TABLE IF NOT EXISTS `{{prefix}}feature_flags` (
    `key` VARCHAR(60) NOT NULL,
    `label` VARCHAR(120) NOT NULL DEFAULT '',
    `description` VARCHAR(255) NOT NULL DEFAULT '',
    `enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `{{prefix}}feature_flags` (`key`, `label`, `description`, `enabled`) VALUES
    ('weather', 'Weather', 'Weather forecast widget, API key settings and weather alerts.', 1),
    ('sharing', 'Share links', 'Read-only share links, passcodes and calendar feed links.', 1),
    ('backup', 'Backup and restore', 'Automatic backups, backup snapshots, restore and restore drill.', 1),
    ('reports', 'Reports and data tools', 'Farm reports, CSV and map exports, and CSV or GeoJSON imports.', 1),
    ('api_tokens', 'API tokens', 'Long-lived read or write tokens for the HTTP API.', 1),
    ('webhooks', 'Webhooks', 'Signed webhook calls when farm data changes.', 1),
    ('notifications', 'Reminder alerts', 'Sending reminder alerts by email or webhook.', 1),
    ('offline_maps', 'Offline map areas', 'Saving map tiles for use without a network connection.', 1);

-- Notes:
-- The app adds a farm named "Briar Ridge Farm" when the farms table is empty.
-- It also adds 9 example areas and 10 example animals once, when the database is
-- new (FarmStore::seedIfEmpty). The farm_meta row demo_seeded marks that this
-- has happened, so deleting every area does not bring the demo data back.
--
-- To start with an empty map instead, add a farm row and mark demo_seeded
-- before the first request:
--
-- INSERT INTO `{{prefix}}farms` (`name`) VALUES ('My farm');
-- INSERT INTO `{{prefix}}meta` (`name`, `value`) VALUES ('demo_seeded', '1');
