<?php
declare(strict_types=1);

require_once __DIR__ . '/geometry.php';
require_once __DIR__ . '/FarmMail.php';

final class FarmStore
{
    public const SCHEMA_VERSION = 52;

    /** Garden detail fields on a garden area. */
    public const GARDEN_FIELDS = [
        'bed_type', 'bed_height_cm', 'bed_material', 'sun_exposure', 'soil_type',
        'soil_ph', 'mulch', 'enclosure_type', 'frost_protection', 'garden_status',
    ];
    public const CATEGORIES = ['pasture', 'crop', 'garden', 'tree', 'building', 'road', 'fence', 'other', 'water', 'structure', 'irrigator'];
    public const ASSET_TYPES = ['Mains water', 'Water tank', 'Dam', 'Bore', 'Trough', 'Pump', 'Pipe', 'Creek', 'Shed', 'Sprinkler', 'Drip line', 'Pivot', 'Gun', 'Hose reel', 'Other'];
    public const WATER_SUPPLY_TYPES = ['Mains water', 'Water tank', 'Dam', 'Bore', 'Trough', 'Pump', 'Pipe', 'Creek', 'Other'];
    public const IRRIGATION_TYPES = ['Drip', 'Sprinkler', 'Pivot', 'Flood', 'Hose reel', 'Other'];
    public const IRRIGATOR_TYPES = ['Sprinkler', 'Drip line', 'Pivot', 'Gun', 'Hose reel', 'Other'];
    public const AREA_CATEGORIES = ['pasture', 'crop', 'garden', 'other'];
    public const ANIMAL_CATEGORIES = ['pasture', 'crop', 'garden', 'other'];
    public const HEALTH = ['healthy', 'watch', 'sick', 'treatment'];
    public const RECORD_KINDS = ['grazing', 'crop', 'spray', 'fertiliser', 'harvest', 'maintenance', 'water', 'irrigation', 'issue', 'other'];
    public const ISSUE_TYPES = ['Weed', 'Pest', 'Animal pest', 'Weed pest', 'Invasive plant', 'Invasive weed', 'Disease', 'Fence damage', 'Water leak', 'Other'];
    public const PEST_ISSUE_TYPES = ['Weed', 'Pest', 'Animal pest', 'Weed pest', 'Invasive plant', 'Invasive weed'];
    public const ISSUE_SEVERITIES = ['low', 'medium', 'high'];
    public const ISSUE_STATUSES = ['open', 'in_progress', 'resolved'];
    public const REMINDER_KINDS = ['planting', 'harvest', 'dose', 'drench', 'vet', 'maintenance', 'pest', 'other'];
    public const YIELD_UNITS = ['kg', 't', 'lb', 'bu', 'bales'];
    public const ANIMAL_RECORD_KINDS = ['treatment', 'weight'];
    public const ANIMAL_STATUSES = ['active', 'sold', 'dead', 'transferred'];
    public const SECTION_TYPES = ['pest', 'bad_soil', 'problem_weed'];
    public const SOIL_APPLICATION_KINDS = ['lime', 'fertiliser'];
    public const SOIL_APPLICATION_UNITS = ['kg', 't', 'L', 'g'];
    public const MOVEMENT_KINDS = ['move', 'birth', 'purchase', 'sale', 'death', 'transfer'];
    private const BACKUP_FARM_KEYS = ['name', 'area_unit', 'distance_unit', 'timezone', 'pic', 'abn', 'label_mode', 'label_names_only', 'layer_labels', 'saved_views', 'movement_destinations'];
    private const SHARE_LINK_COLUMNS = 'id, farm_id, label, view_name, expires_at, created_by, revoked_at, layers, hide_notes, passcode_hash, open_count, first_used_at, last_used_at, last_ip, created_at';
    public const CATEGORY_COLORS = [
        'pasture' => '#8a9a5b',
        'crop' => '#c9a227',
        'garden' => '#a47148',
        'tree' => '#4f8a4b',
        'building' => '#6b7280',
        'road' => '#9096a1',
        'fence' => '#b06a2c',
        'other' => '#7c8794',
        'water' => '#2f7ab8',
        'structure' => '#8a6f52',
        'irrigator' => '#0f8b8d',
    ];

    private string $farms;
    private string $features;
    private string $livestock;
    private string $records;
    private string $photos;
    private string $history;
    private string $reminders;
    private string $animalRecords;
    private string $clientOps;
    private string $authLog;
    private string $shareLinks;
    private string $backupSnapshots;
    private string $sessions;
    private string $presence;
    private string $treatmentRules;
    private string $chemicals;
    private string $feedStock;
    private string $animalMovements;
    private string $rainfall;
    private string $plantings;
    private string $gardenHarvests;
    private string $irrigationZones;
    private string $plantTypes;
    private string $plantGroups;
    private string $plantTypeChanges;
    private string $apiTokens;
    private string $webhooks;
    private string $notificationDeliveries;
    private string $users;
    private string $passwordResets;
    private string $featureFlags;
    private string $areaSections;
    private string $areaSectionHistory;
    private string $soilTests;
    private string $soilDepths;
    private string $soilApplications;
    private string $equipment;
    private string $equipmentService;
    private string $equipmentHistory;
    private string $fuelStock;
    private string $fuelRecords;
    private string $sensors;
    private string $sensorReadings;
    private string $sensorThresholds;
    private string $sensorAlerts;
    private string $sensorBatches;
    private string $meta;
    private array $settings;
    private int $farmId = 0;
    private string $actor = '';
    private int $lastHistoryId = 0;
    private string $historyBatch = '';
    private ?array $shareLayers = null;
    private bool $shareHideNotes = false;

    public function __construct(private readonly PDO $pdo, string $prefix = 'farm_', array $settings = [])
    {
        if (!preg_match('/^[A-Za-z0-9_]*$/', $prefix)) {
            throw new InvalidArgumentException('Table prefix may only contain letters, numbers and underscores.');
        }
        $this->farms = $prefix . 'farms';
        $this->features = $prefix . 'features';
        $this->livestock = $prefix . 'livestock';
        $this->records = $prefix . 'records';
        $this->photos = $prefix . 'photos';
        $this->history = $prefix . 'history';
        $this->reminders = $prefix . 'reminders';
        $this->animalRecords = $prefix . 'animal_records';
        $this->clientOps = $prefix . 'client_ops';
        $this->authLog = $prefix . 'auth_log';
        $this->shareLinks = $prefix . 'share_links';
        $this->backupSnapshots = $prefix . 'backup_snapshots';
        $this->sessions = $prefix . 'sessions';
        $this->presence = $prefix . 'presence';
        $this->treatmentRules = $prefix . 'treatment_rules';
        $this->chemicals = $prefix . 'chemicals';
        $this->feedStock = $prefix . 'feed_stock';
        $this->animalMovements = $prefix . 'animal_movements';
        $this->rainfall = $prefix . 'rainfall';
        $this->plantings = $prefix . 'garden_plantings';
        $this->gardenHarvests = $prefix . 'garden_harvests';
        $this->irrigationZones = $prefix . 'irrigation_zones';
        $this->plantTypes = $prefix . 'plant_types';
        $this->plantGroups = $prefix . 'plant_groups';
        $this->plantTypeChanges = $prefix . 'plant_type_changes';
        $this->apiTokens = $prefix . 'api_tokens';
        $this->webhooks = $prefix . 'webhooks';
        $this->notificationDeliveries = $prefix . 'notification_deliveries';
        $this->users = $prefix . 'users';
        $this->passwordResets = $prefix . 'password_resets';
        $this->featureFlags = $prefix . 'feature_flags';
        $this->areaSections = $prefix . 'area_sections';
        $this->areaSectionHistory = $prefix . 'area_section_history';
        $this->soilTests = $prefix . 'soil_tests';
        $this->soilDepths = $prefix . 'soil_test_depths';
        $this->soilApplications = $prefix . 'soil_applications';
        $this->equipment = $prefix . 'equipment';
        $this->equipmentService = $prefix . 'equipment_service';
        $this->equipmentHistory = $prefix . 'equipment_history';
        $this->fuelStock = $prefix . 'fuel_stock';
        $this->fuelRecords = $prefix . 'fuel_records';
        $this->sensors = $prefix . 'sensors';
        $this->sensorReadings = $prefix . 'sensor_readings';
        $this->sensorThresholds = $prefix . 'sensor_thresholds';
        $this->sensorAlerts = $prefix . 'sensor_alerts';
        $this->sensorBatches = $prefix . 'sensor_batches';
        $this->meta = $prefix . 'meta';
        $this->settings = $settings;
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        try {
            $this->pdo->exec("SET time_zone = '+00:00'");
        } catch (Throwable) {
            /* use the database time zone when the session time zone cannot change */
        }
    }

    public function ensureSchema(): void
    {
        $farms = $this->farms;
        $features = $this->features;
        $livestock = $this->livestock;
        $records = $this->records;
        $photos = $this->photos;
        $history = $this->history;
        $reminders = $this->reminders;

        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS `$farms` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS `$this->meta` (
    `name` VARCHAR(60) NOT NULL,
    `value` LONGTEXT NOT NULL,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        $farmCount = (int) $this->pdo->query("SELECT COUNT(*) FROM `$farms`")->fetchColumn();
        if ($farmCount === 0) {
            $this->pdo->exec("INSERT INTO `$farms` (name) VALUES ('Briar Ridge Farm')");
        }
        $activeSql = $this->columnExists($farms, 'archived_at')
            ? "SELECT id FROM `$farms` WHERE archived_at IS NULL ORDER BY id LIMIT 1"
            : "SELECT id FROM `$farms` ORDER BY id LIMIT 1";
        $firstFarm = (int) $this->pdo->query($activeSql)->fetchColumn();
        if ($firstFarm <= 0) {
            $firstFarm = (int) $this->pdo->query("SELECT id FROM `$farms` ORDER BY id LIMIT 1")->fetchColumn();
        }
        $this->farmId = $firstFarm;

        // A database at the current version needs no more checks or ALTERs.
        if ($this->metaGet('schema_version') === (string) self::SCHEMA_VERSION && $this->tableExists($features)) {
            $this->pruneRetentionIfDue();
            $this->autoBackupIfDue();
            return;
        }
        $installedVersion = (int) ($this->metaGet('schema_version') ?? 0);
        if ($installedVersion > 0 && $installedVersion < self::SCHEMA_VERSION && $this->tableExists($features)) {
            $this->writePreUpgradeBackup($installedVersion);
        }

        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS `$features` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `farm_id` INT UNSIGNED NOT NULL DEFAULT 1,
    `name` VARCHAR(120) NOT NULL,
    `category` ENUM('pasture','crop','garden','tree','building','road','fence','other','water','structure','irrigator') NOT NULL DEFAULT 'pasture',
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS `$livestock` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `farm_id` INT UNSIGNED NOT NULL DEFAULT 1,
    `eid` VARCHAR(40) NOT NULL,
    `name` VARCHAR(80) NOT NULL DEFAULT '',
    `species` VARCHAR(40) NOT NULL DEFAULT 'Cattle',
    `sex` VARCHAR(20) NOT NULL DEFAULT '',
    `dob` VARCHAR(10) NOT NULL DEFAULT '',
    `weight_kg` DOUBLE NULL,
    `health` ENUM('healthy','watch','sick','treatment') NOT NULL DEFAULT 'healthy',
    `health_notes` TEXT NOT NULL,
    `area_id` INT UNSIGNED NULL,
    `lat` DECIMAL(10,7) NULL,
    `lng` DECIMAL(10,7) NULL,
    `version` INT UNSIGNED NOT NULL DEFAULT 1,
    `area_since` DATE NULL DEFAULT NULL,
    `move_on` DATE NULL DEFAULT NULL,
    `deleted_at` DATETIME NULL DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `eid_unique` (`eid`),
    KEY `area_idx` (`area_id`),
    KEY `farm_idx` (`farm_id`),
    CONSTRAINT `{$livestock}_area_fk` FOREIGN KEY (`area_id`)
        REFERENCES `$features` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        $this->pdo->exec("ALTER TABLE `{$this->meta}` MODIFY COLUMN `value` LONGTEXT NOT NULL");
        if (!$this->columnExists($features, 'farm_id')) {
            $this->pdo->exec("ALTER TABLE `$features` ADD COLUMN `farm_id` INT UNSIGNED NOT NULL DEFAULT 1 AFTER `id`");
        }
        if (!$this->columnExists($features, 'deleted_at')) {
            $this->pdo->exec("ALTER TABLE `$features` ADD COLUMN `deleted_at` DATETIME NULL DEFAULT NULL");
        }
        if (!$this->columnExists($features, 'version')) {
            $this->pdo->exec("ALTER TABLE `$features` ADD COLUMN `version` INT UNSIGNED NOT NULL DEFAULT 1");
        }
        foreach ([
            'grazing_days' => "ALTER TABLE `$features` ADD COLUMN `grazing_days` INT UNSIGNED NULL DEFAULT NULL AFTER `version`",
            'rest_days' => "ALTER TABLE `$features` ADD COLUMN `rest_days` INT UNSIGNED NULL DEFAULT NULL AFTER `grazing_days`",
            'rest_since' => "ALTER TABLE `$features` ADD COLUMN `rest_since` DATE NULL DEFAULT NULL AFTER `rest_days`",
            'pasture_cover' => "ALTER TABLE `$features` ADD COLUMN `pasture_cover` DOUBLE NULL DEFAULT NULL AFTER `rest_since`",
            'cover_date' => "ALTER TABLE `$features` ADD COLUMN `cover_date` DATE NULL DEFAULT NULL AFTER `pasture_cover`",
            'garden_status' => "ALTER TABLE `$features` ADD COLUMN `garden_status` VARCHAR(20) NOT NULL DEFAULT '' AFTER `cover_date`",
            'bed_type' => "ALTER TABLE `$features` ADD COLUMN `bed_type` VARCHAR(40) NOT NULL DEFAULT '' AFTER `garden_status`",
            'bed_height_cm' => "ALTER TABLE `$features` ADD COLUMN `bed_height_cm` SMALLINT UNSIGNED NULL DEFAULT NULL AFTER `bed_type`",
            'bed_material' => "ALTER TABLE `$features` ADD COLUMN `bed_material` VARCHAR(40) NOT NULL DEFAULT '' AFTER `bed_height_cm`",
            'sun_exposure' => "ALTER TABLE `$features` ADD COLUMN `sun_exposure` VARCHAR(40) NOT NULL DEFAULT '' AFTER `bed_material`",
            'soil_type' => "ALTER TABLE `$features` ADD COLUMN `soil_type` VARCHAR(60) NOT NULL DEFAULT '' AFTER `sun_exposure`",
            'soil_ph' => "ALTER TABLE `$features` ADD COLUMN `soil_ph` DECIMAL(4,2) NULL DEFAULT NULL AFTER `soil_type`",
            'mulch' => "ALTER TABLE `$features` ADD COLUMN `mulch` VARCHAR(60) NOT NULL DEFAULT '' AFTER `soil_ph`",
            'enclosure_type' => "ALTER TABLE `$features` ADD COLUMN `enclosure_type` VARCHAR(60) NOT NULL DEFAULT '' AFTER `mulch`",
            'frost_protection' => "ALTER TABLE `$features` ADD COLUMN `frost_protection` VARCHAR(60) NOT NULL DEFAULT '' AFTER `enclosure_type`",
        ] as $column => $sql) {
            if (!$this->columnExists($features, $column)) {
                $this->pdo->exec($sql);
            }
        }
        if (!$this->columnExists($features, 'planted_on')) {
            $this->pdo->exec("ALTER TABLE `$features` ADD COLUMN `planted_on` DATE NULL DEFAULT NULL AFTER `crop_type`");
        }
        if (!$this->columnExists($features, 'harvest_on')) {
            $this->pdo->exec("ALTER TABLE `$features` ADD COLUMN `harvest_on` DATE NULL DEFAULT NULL AFTER `planted_on`");
        }
        if (!$this->columnExists($features, 'gates')) {
            $this->pdo->exec("ALTER TABLE `$features` ADD COLUMN `gates` LONGTEXT NOT NULL AFTER `points`");
        }
        if (!$this->columnExists($features, 'asset_type')) {
            $this->pdo->exec("ALTER TABLE `$features` ADD COLUMN `asset_type` VARCHAR(40) NOT NULL DEFAULT '' AFTER `fence_type`");
        }
        if (!$this->columnExists($features, 'irrigation_type')) {
            $this->pdo->exec("ALTER TABLE `$features` ADD COLUMN `irrigation_type` VARCHAR(40) NOT NULL DEFAULT '' AFTER `asset_type`");
        }
        if (!$this->columnExists($features, 'water_supply_type')) {
            $this->pdo->exec("ALTER TABLE `$features` ADD COLUMN `water_supply_type` VARCHAR(40) NOT NULL DEFAULT '' AFTER `irrigation_type`");
        }
        $this->pdo->exec(
            "ALTER TABLE `$features` MODIFY COLUMN `category` ENUM('pasture','crop','garden','tree','building','road','fence','other','water','structure','irrigator') NOT NULL DEFAULT 'pasture'"
        );
        $this->pdo->exec(
            "UPDATE `$features` SET `asset_type` = 'Water tank' WHERE `category` = 'water' AND `asset_type` = 'Tank'"
        );
        if (!$this->columnExists($livestock, 'farm_id')) {
            $this->pdo->exec("ALTER TABLE `$livestock` ADD COLUMN `farm_id` INT UNSIGNED NOT NULL DEFAULT 1 AFTER `id`");
        }
        if (!$this->columnExists($livestock, 'deleted_at')) {
            $this->pdo->exec("ALTER TABLE `$livestock` ADD COLUMN `deleted_at` DATETIME NULL DEFAULT NULL");
        }
        if (!$this->columnExists($livestock, 'version')) {
            $this->pdo->exec("ALTER TABLE `$livestock` ADD COLUMN `version` INT UNSIGNED NOT NULL DEFAULT 1");
        }
        foreach ([
            'target_weight_kg' => "ALTER TABLE `$livestock` ADD COLUMN `target_weight_kg` DOUBLE NULL DEFAULT NULL AFTER `weight_kg`",
            'area_since' => "ALTER TABLE `$livestock` ADD COLUMN `area_since` DATE NULL DEFAULT NULL AFTER `version`",
            'move_on' => "ALTER TABLE `$livestock` ADD COLUMN `move_on` DATE NULL DEFAULT NULL AFTER `area_since`",
            'status' => "ALTER TABLE `$livestock` ADD COLUMN `status` VARCHAR(16) NOT NULL DEFAULT 'active' AFTER `move_on`",
            'status_date' => "ALTER TABLE `$livestock` ADD COLUMN `status_date` DATE NULL DEFAULT NULL AFTER `status`",
            'status_note' => "ALTER TABLE `$livestock` ADD COLUMN `status_note` VARCHAR(240) NOT NULL DEFAULT '' AFTER `status_date`",
            'dam_id' => "ALTER TABLE `$livestock` ADD COLUMN `dam_id` INT UNSIGNED NULL DEFAULT NULL AFTER `status_note`",
            'sire_id' => "ALTER TABLE `$livestock` ADD COLUMN `sire_id` INT UNSIGNED NULL DEFAULT NULL AFTER `dam_id`",
            'tag_history' => "ALTER TABLE `$livestock` ADD COLUMN `tag_history` TEXT NULL DEFAULT NULL AFTER `sire_id`",
        ] as $column => $sql) {
            if (!$this->columnExists($livestock, $column)) {
                $this->pdo->exec($sql);
            }
        }
        if ($this->indexExists($livestock, 'eid_unique')) {
            $this->pdo->exec("ALTER TABLE `$livestock` DROP INDEX `eid_unique`");
        }
        if (!$this->indexExists($livestock, 'eid_farm')) {
            $this->pdo->exec("ALTER TABLE `$livestock` ADD UNIQUE KEY `eid_farm` (`farm_id`, `eid`)");
        }

        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS `$records` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `farm_id` INT UNSIGNED NOT NULL DEFAULT 1,
    `feature_id` INT UNSIGNED NOT NULL,
    `kind` ENUM('grazing','crop','spray','harvest','maintenance','water','irrigation','other') NOT NULL DEFAULT 'grazing',
    `record_date` DATE NULL,
    `note` TEXT NOT NULL,
    `yield_amount` DECIMAL(12,2) NULL DEFAULT NULL,
    `yield_unit` VARCHAR(12) NOT NULL DEFAULT '',
    `version` INT UNSIGNED NOT NULL DEFAULT 1,
    `deleted_at` DATETIME NULL DEFAULT NULL,
    `equipment_id` INT UNSIGNED NULL DEFAULT NULL,
    `operator` VARCHAR(80) NOT NULL DEFAULT '',
    `hours_used` DOUBLE NULL DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `feature_idx` (`feature_id`),
    KEY `farm_idx` (`farm_id`),
    CONSTRAINT `{$records}_feature_fk` FOREIGN KEY (`feature_id`)
        REFERENCES `$features` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        $this->pdo->exec(
            "ALTER TABLE `$records` MODIFY COLUMN `kind` ENUM('grazing','crop','spray','fertiliser','harvest','maintenance','water','irrigation','issue','other') NOT NULL DEFAULT 'grazing'"
        );
        foreach ([
            'yield_amount' => "ALTER TABLE `$records` ADD COLUMN `yield_amount` DECIMAL(12,2) NULL DEFAULT NULL AFTER `note`",
            'yield_unit' => "ALTER TABLE `$records` ADD COLUMN `yield_unit` VARCHAR(12) NOT NULL DEFAULT '' AFTER `yield_amount`",
            'product' => "ALTER TABLE `$records` ADD COLUMN `product` VARCHAR(120) NOT NULL DEFAULT '' AFTER `yield_unit`",
            'rate' => "ALTER TABLE `$records` ADD COLUMN `rate` VARCHAR(120) NOT NULL DEFAULT '' AFTER `product`",
            'reentry_until' => "ALTER TABLE `$records` ADD COLUMN `reentry_until` DATE NULL DEFAULT NULL AFTER `rate`",
            'harvest_withhold_until' => "ALTER TABLE `$records` ADD COLUMN `harvest_withhold_until` DATE NULL DEFAULT NULL AFTER `reentry_until`",
            'issue_type' => "ALTER TABLE `$records` ADD COLUMN `issue_type` VARCHAR(40) NOT NULL DEFAULT '' AFTER `harvest_withhold_until`",
            'severity' => "ALTER TABLE `$records` ADD COLUMN `severity` VARCHAR(16) NOT NULL DEFAULT '' AFTER `issue_type`",
            'issue_status' => "ALTER TABLE `$records` ADD COLUMN `issue_status` VARCHAR(16) NOT NULL DEFAULT '' AFTER `severity`",
            'lat' => "ALTER TABLE `$records` ADD COLUMN `lat` DECIMAL(10,7) NULL DEFAULT NULL AFTER `issue_status`",
            'lng' => "ALTER TABLE `$records` ADD COLUMN `lng` DECIMAL(10,7) NULL DEFAULT NULL AFTER `lat`",
            'chemical_id' => "ALTER TABLE `$records` ADD COLUMN `chemical_id` INT UNSIGNED NULL DEFAULT NULL AFTER `lng`",
            'chemical_qty' => "ALTER TABLE `$records` ADD COLUMN `chemical_qty` DOUBLE NOT NULL DEFAULT 0 AFTER `chemical_id`",
            'pest_name' => "ALTER TABLE `$records` ADD COLUMN `pest_name` VARCHAR(120) NOT NULL DEFAULT '' AFTER `chemical_qty`",
            'pest_count' => "ALTER TABLE `$records` ADD COLUMN `pest_count` INT UNSIGNED NULL DEFAULT NULL AFTER `pest_name`",
            'affected_pct' => "ALTER TABLE `$records` ADD COLUMN `affected_pct` DECIMAL(5,2) NULL DEFAULT NULL AFTER `pest_count`",
            'follow_up_on' => "ALTER TABLE `$records` ADD COLUMN `follow_up_on` DATE NULL DEFAULT NULL AFTER `affected_pct`",
            'follow_up_reminder_id' => "ALTER TABLE `$records` ADD COLUMN `follow_up_reminder_id` INT UNSIGNED NULL DEFAULT NULL AFTER `follow_up_on`",
            'section_id' => "ALTER TABLE `$records` ADD COLUMN `section_id` INT UNSIGNED NULL DEFAULT NULL AFTER `follow_up_reminder_id`",
            'version' => "ALTER TABLE `$records` ADD COLUMN `version` INT UNSIGNED NOT NULL DEFAULT 1 AFTER `section_id`",
            'deleted_at' => "ALTER TABLE `$records` ADD COLUMN `deleted_at` DATETIME NULL DEFAULT NULL AFTER `version`",
            'equipment_id' => "ALTER TABLE `$records` ADD COLUMN `equipment_id` INT UNSIGNED NULL DEFAULT NULL AFTER `deleted_at`",
            'operator' => "ALTER TABLE `$records` ADD COLUMN `operator` VARCHAR(80) NOT NULL DEFAULT '' AFTER `equipment_id`",
            'hours_used' => "ALTER TABLE `$records` ADD COLUMN `hours_used` DOUBLE NULL DEFAULT NULL AFTER `operator`",
        ] as $column => $sql) {
            if (!$this->columnExists($records, $column)) {
                $this->pdo->exec($sql);
            }
        }

        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS `$photos` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        if (!$this->columnExists($photos, 'deleted_at')) {
            $this->pdo->exec("ALTER TABLE `$photos` ADD COLUMN `deleted_at` DATETIME NULL DEFAULT NULL AFTER `version`");
        }
        if (!$this->columnExists($photos, 'thumb_url')) {
            $this->pdo->exec("ALTER TABLE `$photos` ADD COLUMN `thumb_url` MEDIUMTEXT NULL AFTER `data_url`");
        }
        if (!$this->columnExists($photos, 'file_path')) {
            $this->pdo->exec("ALTER TABLE `$photos` ADD COLUMN `file_path` VARCHAR(255) NOT NULL DEFAULT '' AFTER `thumb_url`");
        }
        if (!$this->columnExists($photos, 'taken_at')) {
            $this->pdo->exec("ALTER TABLE `$photos` ADD COLUMN `taken_at` DATETIME NULL DEFAULT NULL AFTER `file_path`");
        }
        if (!$this->columnExists($photos, 'lat')) {
            $this->pdo->exec("ALTER TABLE `$photos` ADD COLUMN `lat` DECIMAL(10,7) NULL DEFAULT NULL AFTER `taken_at`");
        }
        if (!$this->columnExists($photos, 'lng')) {
            $this->pdo->exec("ALTER TABLE `$photos` ADD COLUMN `lng` DECIMAL(10,7) NULL DEFAULT NULL AFTER `lat`");
        }
        if (!$this->columnExists($photos, 'version')) {
            $this->pdo->exec("ALTER TABLE `$photos` ADD COLUMN `version` INT UNSIGNED NOT NULL DEFAULT 1 AFTER `lng`");
        }
        if (!$this->columnExists($farms, 'area_unit')) {
            $this->pdo->exec("ALTER TABLE `$farms` ADD COLUMN `area_unit` VARCHAR(12) NOT NULL DEFAULT 'acres' AFTER `name`");
        }
        if (!$this->columnExists($farms, 'distance_unit')) {
            $this->pdo->exec("ALTER TABLE `$farms` ADD COLUMN `distance_unit` VARCHAR(8) NOT NULL DEFAULT 'm' AFTER `area_unit`");
        }
        if (!$this->columnExists($farms, 'timezone')) {
            $this->pdo->exec("ALTER TABLE `$farms` ADD COLUMN `timezone` VARCHAR(64) NOT NULL DEFAULT 'UTC' AFTER `distance_unit`");
        }
        if (!$this->columnExists($farms, 'label_mode')) {
            $this->pdo->exec("ALTER TABLE `$farms` ADD COLUMN `label_mode` VARCHAR(8) NOT NULL DEFAULT 'hover' AFTER `timezone`");
        }
        if (!$this->columnExists($farms, 'label_names_only')) {
            $this->pdo->exec("ALTER TABLE `$farms` ADD COLUMN `label_names_only` TINYINT(1) NOT NULL DEFAULT 0 AFTER `label_mode`");
        }
        if (!$this->columnExists($farms, 'layer_labels')) {
            $this->pdo->exec("ALTER TABLE `$farms` ADD COLUMN `layer_labels` VARCHAR(255) NOT NULL DEFAULT '{}' AFTER `label_names_only`");
        }
        if (!$this->columnExists($farms, 'saved_views')) {
            $this->pdo->exec("ALTER TABLE `$farms` ADD COLUMN `saved_views` VARCHAR(4000) NOT NULL DEFAULT '[]' AFTER `layer_labels`");
        }
        if (!$this->columnExists($farms, 'movement_destinations')) {
            $this->pdo->exec("ALTER TABLE `$farms` ADD COLUMN `movement_destinations` MEDIUMTEXT NULL DEFAULT NULL AFTER `saved_views`");
        } else {
            $this->pdo->exec("ALTER TABLE `$farms` MODIFY COLUMN `movement_destinations` MEDIUMTEXT NULL DEFAULT NULL");
        }
        if (!$this->columnExists($farms, 'pic')) {
            $this->pdo->exec("ALTER TABLE `$farms` ADD COLUMN `pic` VARCHAR(20) NOT NULL DEFAULT '' AFTER `movement_destinations`");
        }
        if (!$this->columnExists($farms, 'abn')) {
            $this->pdo->exec("ALTER TABLE `$farms` ADD COLUMN `abn` VARCHAR(20) NOT NULL DEFAULT '' AFTER `pic`");
        }
        if (!$this->columnExists($farms, 'version')) {
            $this->pdo->exec("ALTER TABLE `$farms` ADD COLUMN `version` INT UNSIGNED NOT NULL DEFAULT 1 AFTER `abn`");
        }
        if (!$this->columnExists($farms, 'archived_at')) {
            $this->pdo->exec("ALTER TABLE `$farms` ADD COLUMN `archived_at` DATETIME NULL DEFAULT NULL AFTER `version`");
        }
        if (!$this->indexExists($features, 'farm_idx')) {
            $this->pdo->exec("ALTER TABLE `$features` ADD KEY `farm_idx` (`farm_id`)");
        }
        if (!$this->indexExists($livestock, 'farm_idx')) {
            $this->pdo->exec("ALTER TABLE `$livestock` ADD KEY `farm_idx` (`farm_id`)");
        }

        $this->pdo->exec(
            "ALTER TABLE `$photos` MODIFY COLUMN `entity_type` ENUM('feature','animal','reminder','record') NOT NULL DEFAULT 'feature'"
        );
        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS `$history` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        $this->pdo->exec(
            "ALTER TABLE `$history` MODIFY COLUMN `entity_type` ENUM('feature','animal','farm','record','reminder','photo') NOT NULL DEFAULT 'feature'"
        );
        if (!$this->columnExists($history, 'details')) {
            $this->pdo->exec("ALTER TABLE `$history` ADD COLUMN `details` MEDIUMTEXT NULL AFTER `summary`");
        }
        if (!$this->columnExists($history, 'actor')) {
            $this->pdo->exec("ALTER TABLE `$history` ADD COLUMN `actor` VARCHAR(120) NOT NULL DEFAULT '' AFTER `details`");
        }
        if (!$this->columnExists($history, 'target_type')) {
            $this->pdo->exec("ALTER TABLE `$history` ADD COLUMN `target_type` ENUM('','feature','animal') NOT NULL DEFAULT '' AFTER `actor`");
        }
        if (!$this->columnExists($history, 'target_id')) {
            $this->pdo->exec("ALTER TABLE `$history` ADD COLUMN `target_id` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `target_type`");
        }
        if (!$this->columnExists($history, 'batch_id')) {
            $this->pdo->exec("ALTER TABLE `$history` ADD COLUMN `batch_id` VARCHAR(40) NOT NULL DEFAULT '' AFTER `target_id`");
        }
        if (!$this->indexExists($history, 'batch_idx')) {
            $this->pdo->exec("ALTER TABLE `$history` ADD KEY `batch_idx` (`batch_id`)");
        }

        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS `$reminders` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        if (!$this->columnExists($reminders, 'repeat_days')) {
            $this->pdo->exec("ALTER TABLE `$reminders` ADD COLUMN `repeat_days` INT UNSIGNED NULL DEFAULT NULL AFTER `due_on`");
        }
        if (!$this->columnExists($reminders, 'entity_type')) {
            $this->pdo->exec("ALTER TABLE `$reminders` ADD COLUMN `entity_type` ENUM('','feature','animal') NOT NULL DEFAULT '' AFTER `note`");
        }
        if (!$this->columnExists($reminders, 'entity_id')) {
            $this->pdo->exec("ALTER TABLE `$reminders` ADD COLUMN `entity_id` INT UNSIGNED NULL DEFAULT NULL AFTER `entity_type`");
        }
        $this->pdo->exec("ALTER TABLE `$reminders` MODIFY COLUMN `entity_type` ENUM('','feature','animal','section') NOT NULL DEFAULT ''");
        foreach ([
            'assignee' => "ALTER TABLE `$reminders` ADD COLUMN `assignee` VARCHAR(80) NOT NULL DEFAULT '' AFTER `done`",
            'done_by' => "ALTER TABLE `$reminders` ADD COLUMN `done_by` VARCHAR(80) NOT NULL DEFAULT '' AFTER `assignee`",
            'done_at' => "ALTER TABLE `$reminders` ADD COLUMN `done_at` DATETIME NULL DEFAULT NULL AFTER `done_by`",
            'proof_photo_id' => "ALTER TABLE `$reminders` ADD COLUMN `proof_photo_id` INT UNSIGNED NULL DEFAULT NULL AFTER `done_at`",
            'version' => "ALTER TABLE `$reminders` ADD COLUMN `version` INT UNSIGNED NOT NULL DEFAULT 1 AFTER `proof_photo_id`",
        ] as $column => $sql) {
            if (!$this->columnExists($reminders, $column)) {
                $this->pdo->exec($sql);
            }
        }
        if (!$this->columnExists($reminders, 'deleted_at')) {
            $this->pdo->exec("ALTER TABLE `$reminders` ADD COLUMN `deleted_at` DATETIME NULL DEFAULT NULL AFTER `version`");
        }

        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS `$this->animalRecords` (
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
    `version` INT UNSIGNED NOT NULL DEFAULT 1,
    `deleted_at` DATETIME NULL DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `animal_idx` (`animal_id`),
    KEY `farm_idx` (`farm_id`),
    CONSTRAINT `{$this->animalRecords}_animal_fk` FOREIGN KEY (`animal_id`)
        REFERENCES `$livestock` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
        foreach ([
            'medicine' => "ALTER TABLE `$this->animalRecords` ADD COLUMN `medicine` VARCHAR(120) NOT NULL DEFAULT '' AFTER `note`",
            'dose' => "ALTER TABLE `$this->animalRecords` ADD COLUMN `dose` VARCHAR(120) NOT NULL DEFAULT '' AFTER `medicine`",
            'withdrawal_until' => "ALTER TABLE `$this->animalRecords` ADD COLUMN `withdrawal_until` DATE NULL DEFAULT NULL AFTER `dose`",
            'meat_withdrawal_until' => "ALTER TABLE `$this->animalRecords` ADD COLUMN `meat_withdrawal_until` DATE NULL DEFAULT NULL AFTER `withdrawal_until`",
            'milk_withdrawal_until' => "ALTER TABLE `$this->animalRecords` ADD COLUMN `milk_withdrawal_until` DATE NULL DEFAULT NULL AFTER `meat_withdrawal_until`",
            'version' => "ALTER TABLE `$this->animalRecords` ADD COLUMN `version` INT UNSIGNED NOT NULL DEFAULT 1 AFTER `milk_withdrawal_until`",
            'deleted_at' => "ALTER TABLE `$this->animalRecords` ADD COLUMN `deleted_at` DATETIME NULL DEFAULT NULL AFTER `version`",
        ] as $column => $sql) {
            if (!$this->columnExists($this->animalRecords, $column)) {
                $this->pdo->exec($sql);
            }
        }

        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS `$this->clientOps` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS `$this->authLog` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS `$this->shareLinks` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        $shareExtras = [
            'layers' => "ALTER TABLE `$this->shareLinks` ADD COLUMN `layers` VARCHAR(255) NOT NULL DEFAULT '' AFTER `revoked_at`",
            'hide_notes' => "ALTER TABLE `$this->shareLinks` ADD COLUMN `hide_notes` TINYINT(1) NOT NULL DEFAULT 0 AFTER `layers`",
            'passcode_hash' => "ALTER TABLE `$this->shareLinks` ADD COLUMN `passcode_hash` VARCHAR(255) NOT NULL DEFAULT '' AFTER `hide_notes`",
            'open_count' => "ALTER TABLE `$this->shareLinks` ADD COLUMN `open_count` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `passcode_hash`",
            'first_used_at' => "ALTER TABLE `$this->shareLinks` ADD COLUMN `first_used_at` DATETIME NULL DEFAULT NULL AFTER `open_count`",
            'last_used_at' => "ALTER TABLE `$this->shareLinks` ADD COLUMN `last_used_at` DATETIME NULL DEFAULT NULL AFTER `first_used_at`",
            'last_ip' => "ALTER TABLE `$this->shareLinks` ADD COLUMN `last_ip` VARCHAR(64) NOT NULL DEFAULT '' AFTER `last_used_at`",
        ];
        foreach ($shareExtras as $column => $sql) {
            if (!$this->columnExists($this->shareLinks, $column)) {
                $this->pdo->exec($sql);
            }
        }

        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS `$this->backupSnapshots` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `farm_id` INT UNSIGNED NOT NULL DEFAULT 1,
    `reason` VARCHAR(120) NOT NULL DEFAULT '',
    `created_by` VARCHAR(120) NOT NULL DEFAULT '',
    `payload` LONGTEXT NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `farm_idx` (`farm_id`),
    KEY `created_idx` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS `$this->sessions` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS `$this->presence` (
    `farm_id` INT UNSIGNED NOT NULL DEFAULT 1,
    `client_id` VARCHAR(64) NOT NULL,
    `user_name` VARCHAR(120) NOT NULL DEFAULT '',
    `item_type` VARCHAR(16) NOT NULL DEFAULT '',
    `item_id` INT UNSIGNED NOT NULL DEFAULT 0,
    `seen_at` INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`farm_id`, `client_id`),
    KEY `seen_idx` (`seen_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS `$this->treatmentRules` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
        if (!$this->columnExists($this->treatmentRules, 'dose_days')) {
            $this->pdo->exec("ALTER TABLE `{$this->treatmentRules}` ADD COLUMN `dose_days` INT UNSIGNED NULL DEFAULT NULL AFTER `milk_days`");
        }

        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS `$this->animalMovements` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
        foreach ([
            'waybill' => "ALTER TABLE `$this->animalMovements` ADD COLUMN `waybill` VARCHAR(80) NOT NULL DEFAULT '' AFTER `note`",
            'truck' => "ALTER TABLE `$this->animalMovements` ADD COLUMN `truck` VARCHAR(80) NOT NULL DEFAULT '' AFTER `waybill`",
            'driver' => "ALTER TABLE `$this->animalMovements` ADD COLUMN `driver` VARCHAR(80) NOT NULL DEFAULT '' AFTER `truck`",
        ] as $column => $sql) {
            if (!$this->columnExists($this->animalMovements, $column)) {
                $this->pdo->exec($sql);
            }
        }

        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS `$this->chemicals` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
        foreach ([
            'default_rate' => "ALTER TABLE `{$this->chemicals}` ADD COLUMN `default_rate` VARCHAR(120) NOT NULL DEFAULT '' AFTER `expiry_on`",
            'reentry_days' => "ALTER TABLE `{$this->chemicals}` ADD COLUMN `reentry_days` INT UNSIGNED NULL DEFAULT NULL AFTER `default_rate`",
            'withhold_days' => "ALTER TABLE `{$this->chemicals}` ADD COLUMN `withhold_days` INT UNSIGNED NULL DEFAULT NULL AFTER `reentry_days`",
        ] as $column => $sql) {
            if (!$this->columnExists($this->chemicals, $column)) {
                $this->pdo->exec($sql);
            }
        }

        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS `$this->feedStock` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS `$this->rainfall` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS `$this->plantings` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
        if (!$this->columnExists($this->plantings, 'harvest_interval_days')) {
            $this->pdo->exec("ALTER TABLE `{$this->plantings}` ADD COLUMN `harvest_interval_days` SMALLINT UNSIGNED NULL DEFAULT NULL AFTER `spacing_cm`");
        }

        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS `$this->gardenHarvests` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS `$this->irrigationZones` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS `$this->plantTypes` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        if (!$this->columnExists($this->plantTypes, 'sub_species')) {
            $this->pdo->exec("ALTER TABLE `{$this->plantTypes}` ADD COLUMN `sub_species` VARCHAR(80) NOT NULL DEFAULT '' AFTER `name`");
        }
        if (!$this->columnExists($this->plantTypes, 'image_url')) {
            $this->pdo->exec("ALTER TABLE `{$this->plantTypes}` ADD COLUMN `image_url` MEDIUMTEXT NULL DEFAULT NULL AFTER `notes`");
        }
        foreach ([
            'mature_height_m' => "ALTER TABLE `{$this->plantTypes}` ADD COLUMN `mature_height_m` DOUBLE NULL DEFAULT NULL AFTER `image_url`",
            'years_to_fruit' => "ALTER TABLE `{$this->plantTypes}` ADD COLUMN `years_to_fruit` SMALLINT UNSIGNED NULL DEFAULT NULL AFTER `mature_height_m`",
            'years_to_maturity' => "ALTER TABLE `{$this->plantTypes}` ADD COLUMN `years_to_maturity` SMALLINT UNSIGNED NULL DEFAULT NULL AFTER `years_to_fruit`",
            'lifespan_years' => "ALTER TABLE `{$this->plantTypes}` ADD COLUMN `lifespan_years` SMALLINT UNSIGNED NULL DEFAULT NULL AFTER `years_to_maturity`",
            'cut_and_come_again' => "ALTER TABLE `{$this->plantTypes}` ADD COLUMN `cut_and_come_again` TINYINT(1) NOT NULL DEFAULT 0 AFTER `lifespan_years`",
            'harvest_interval_days' => "ALTER TABLE `{$this->plantTypes}` ADD COLUMN `harvest_interval_days` SMALLINT UNSIGNED NULL DEFAULT NULL AFTER `cut_and_come_again`",
        ] as $column => $sql) {
            if (!$this->columnExists($this->plantTypes, $column)) {
                $this->pdo->exec($sql);
            }
        }

        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS `$this->plantGroups` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS `$this->plantTypeChanges` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS `$this->apiTokens` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
        foreach ([
            'scope' => "ALTER TABLE `$this->apiTokens` ADD COLUMN `scope` VARCHAR(16) NOT NULL DEFAULT 'read' AFTER `created_by`",
            'expires_at' => "ALTER TABLE `$this->apiTokens` ADD COLUMN `expires_at` DATETIME NULL DEFAULT NULL AFTER `scope`",
            'last_used_ip' => "ALTER TABLE `$this->apiTokens` ADD COLUMN `last_used_ip` VARCHAR(64) NOT NULL DEFAULT '' AFTER `last_used_at`",
        ] as $column => $sql) {
            if (!$this->columnExists($this->apiTokens, $column)) {
                $this->pdo->exec($sql);
            }
        }

        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS `$this->webhooks` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
        if (!$this->columnExists($this->webhooks, 'secret_rotated_at')) {
            $this->pdo->exec("ALTER TABLE `$this->webhooks` ADD COLUMN `secret_rotated_at` DATETIME NULL DEFAULT NULL AFTER `secret`");
        }

        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS `$this->notificationDeliveries` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `farm_id` INT UNSIGNED NOT NULL DEFAULT 1,
    `channel` VARCHAR(16) NOT NULL DEFAULT '',
    `status` VARCHAR(16) NOT NULL DEFAULT '',
    `error` VARCHAR(500) NOT NULL DEFAULT '',
    `item_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `farm_idx` (`farm_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS `$this->users` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
        if (!$this->columnExists($this->users, 'can_manage_plants')) {
            $this->pdo->exec("ALTER TABLE `{$this->users}` ADD COLUMN `can_manage_plants` TINYINT(1) NOT NULL DEFAULT 0 AFTER `two_factor`");
        }
        if (!$this->columnExists($this->users, 'theme')) {
            $this->pdo->exec("ALTER TABLE `{$this->users}` ADD COLUMN `theme` VARCHAR(8) NOT NULL DEFAULT 'light' AFTER `can_manage_plants`");
        }
        if (!$this->columnExists($this->users, 'webhook_url')) {
            $this->pdo->exec("ALTER TABLE `{$this->users}` ADD COLUMN `webhook_url` VARCHAR(500) NOT NULL DEFAULT '' AFTER `theme`");
        }
        if (!$this->columnExists($this->users, 'notify')) {
            $this->pdo->exec("ALTER TABLE `{$this->users}` ADD COLUMN `notify` TEXT NULL DEFAULT NULL AFTER `webhook_url`");
        }

        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS `$this->passwordResets` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS `$this->featureFlags` (
    `key` VARCHAR(60) NOT NULL,
    `label` VARCHAR(120) NOT NULL DEFAULT '',
    `description` VARCHAR(255) NOT NULL DEFAULT '',
    `enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS `$this->areaSections` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
        foreach ([
            'next_check_on' => "ALTER TABLE `{$this->areaSections}` ADD COLUMN `next_check_on` DATE NULL DEFAULT NULL AFTER `notes`",
            'last_checked_on' => "ALTER TABLE `{$this->areaSections}` ADD COLUMN `last_checked_on` DATE NULL DEFAULT NULL AFTER `next_check_on`",
        ] as $column => $sql) {
            if (!$this->columnExists($this->areaSections, $column)) {
                $this->pdo->exec($sql);
            }
        }
        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS `$this->areaSectionHistory` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS `$this->soilTests` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
        foreach ([
            'section_id' => "ALTER TABLE `{$this->soilTests}` ADD COLUMN `section_id` INT UNSIGNED NULL DEFAULT NULL AFTER `feature_id`",
            'lat' => "ALTER TABLE `{$this->soilTests}` ADD COLUMN `lat` DECIMAL(10,7) NULL DEFAULT NULL AFTER `section_id`",
            'lng' => "ALTER TABLE `{$this->soilTests}` ADD COLUMN `lng` DECIMAL(10,7) NULL DEFAULT NULL AFTER `lat`",
            'next_due_on' => "ALTER TABLE `{$this->soilTests}` ADD COLUMN `next_due_on` DATE NULL DEFAULT NULL AFTER `received_on`",
        ] as $column => $sql) {
            if (!$this->columnExists($this->soilTests, $column)) {
                $this->pdo->exec($sql);
            }
        }

        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS `$this->soilDepths` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS `$this->soilApplications` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
        if (!$this->columnExists($this->soilApplications, 'section_id')) {
            $this->pdo->exec("ALTER TABLE `{$this->soilApplications}` ADD COLUMN `section_id` INT UNSIGNED NULL DEFAULT NULL AFTER `feature_id`");
        }

        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS `$this->equipment` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS `$this->equipmentService` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS `$this->equipmentHistory` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS `$this->fuelStock` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS `$this->fuelRecords` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        if (!$this->columnExists($this->equipment, 'registration_until')) {
            $this->pdo->exec("ALTER TABLE `{$this->equipment}` ADD COLUMN `registration_until` DATE NULL DEFAULT NULL AFTER `insurance_until`");
        }
        if (!$this->columnExists($this->equipmentHistory, 'status')) {
            $this->pdo->exec("ALTER TABLE `{$this->equipmentHistory}` ADD COLUMN `status` VARCHAR(24) NOT NULL DEFAULT '' AFTER `action`");
        }

        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS `$this->sensors` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS `$this->sensorReadings` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS `$this->sensorThresholds` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS `$this->sensorAlerts` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        foreach ([
            'lat' => "ALTER TABLE `{$this->sensors}` ADD COLUMN `lat` DOUBLE NULL DEFAULT NULL AFTER `units_json`",
            'lng' => "ALTER TABLE `{$this->sensors}` ADD COLUMN `lng` DOUBLE NULL DEFAULT NULL AFTER `lat`",
            'stale_after_minutes' => "ALTER TABLE `{$this->sensors}` ADD COLUMN `stale_after_minutes` INT UNSIGNED NOT NULL DEFAULT 1440 AFTER `lng`",
            'calibration_json' => "ALTER TABLE `{$this->sensors}` ADD COLUMN `calibration_json` TEXT NULL DEFAULT NULL AFTER `stale_after_minutes`",
        ] as $column => $sql) {
            if (!$this->columnExists($this->sensors, $column)) {
                $this->pdo->exec($sql);
            }
        }
        foreach ([
            'acknowledged_at' => "ALTER TABLE `{$this->sensorAlerts}` ADD COLUMN `acknowledged_at` DATETIME NULL DEFAULT NULL AFTER `resolved_at`",
            'acknowledged_by' => "ALTER TABLE `{$this->sensorAlerts}` ADD COLUMN `acknowledged_by` VARCHAR(120) NOT NULL DEFAULT '' AFTER `acknowledged_at`",
            'snoozed_until' => "ALTER TABLE `{$this->sensorAlerts}` ADD COLUMN `snoozed_until` DATETIME NULL DEFAULT NULL AFTER `acknowledged_by`",
            'note' => "ALTER TABLE `{$this->sensorAlerts}` ADD COLUMN `note` VARCHAR(240) NOT NULL DEFAULT '' AFTER `snoozed_until`",
        ] as $column => $sql) {
            if (!$this->columnExists($this->sensorAlerts, $column)) {
                $this->pdo->exec($sql);
            }
        }

        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS `$this->sensorBatches` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `farm_id` INT UNSIGNED NOT NULL DEFAULT 1,
    `idempotency_key` VARCHAR(120) NOT NULL,
    `result_json` MEDIUMTEXT NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `farm_key_unique` (`farm_id`, `idempotency_key`),
    KEY `farm_idx` (`farm_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
        $this->pdo->exec(
            "INSERT IGNORE INTO `{$this->featureFlags}` (`key`, `label`, `description`, `enabled`) VALUES"
            . " ('weather', 'Weather', 'Weather forecast widget, API key settings and weather alerts.', 1),"
            . " ('sharing', 'Share links', 'Read-only share links, passcodes and calendar feed links.', 1),"
            . " ('backup', 'Backup and restore', 'Automatic backups, backup snapshots, restore and restore drill.', 1),"
            . " ('reports', 'Reports and data tools', 'Farm reports, CSV and map exports, and CSV or GeoJSON imports.', 1),"
            . " ('api_tokens', 'API tokens', 'Long-lived read or write tokens for the HTTP API.', 1),"
            . " ('webhooks', 'Webhooks', 'Signed webhook calls when farm data changes.', 1),"
            . " ('notifications', 'Reminder alerts', 'Sending reminder alerts by email or webhook.', 1),"
            . " ('offline_maps', 'Offline map areas', 'Saving map tiles for use without a network connection.', 1)"
        );

        $this->migrateGateIds();
        $this->migrateWeatherSettings();
        $this->migrateDeletedPhotos();

        // Write the version last so a failed migration runs again on the next request.
        $this->metaSet('schema_version', (string) self::SCHEMA_VERSION);
        $this->pruneRetentionIfDue();
        $this->autoBackupIfDue();
    }

    private function tableExists(string $table): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
        );
        $stmt->execute([$table]);
        return (int) $stmt->fetchColumn() > 0;
    }

    private function columnExists(string $table, string $column): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
        );
        $stmt->execute([$table, $column]);
        return (int) $stmt->fetchColumn() > 0;
    }

    private function indexExists(string $table, string $index): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?'
        );
        $stmt->execute([$table, $index]);
        return (int) $stmt->fetchColumn() > 0;
    }

    public function setFarm(int $farmId, bool $allowArchived = false): void
    {
        if ($farmId <= 0) {
            return;
        }
        $stmt = $this->pdo->prepare("SELECT id, archived_at FROM `{$this->farms}` WHERE id = ?");
        $stmt->execute([$farmId]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            throw new FarmStoreError(404, 'Farm not found.');
        }
        if (!$allowArchived && ($row['archived_at'] ?? null) !== null) {
            throw new FarmStoreError(403, 'This farm is archived. Restore it first.', 'farm_archived');
        }
        $this->farmId = $farmId;
    }

    public function farmId(): int
    {
        return $this->farmId;
    }

    public function setActor(string $actor): void
    {
        $this->actor = mb_substr(trim($actor), 0, 120);
    }

    public function actor(): string
    {
        return $this->actor;
    }

    public function farms(bool $archivedOnly = false): array
    {
        $where = $archivedOnly ? 'WHERE f.archived_at IS NOT NULL' : 'WHERE f.archived_at IS NULL';
        $stmt = $this->pdo->query(
            "SELECT f.id, f.name, f.area_unit, f.distance_unit, f.timezone, f.pic, f.abn, f.label_mode, f.label_names_only, f.layer_labels, f.saved_views, f.movement_destinations, f.version, f.archived_at, f.created_at,
                (SELECT COUNT(*) FROM `{$this->features}` x WHERE x.farm_id = f.id AND x.deleted_at IS NULL) AS feature_count,
                (SELECT COUNT(*) FROM `{$this->livestock}` a WHERE a.farm_id = f.id AND a.deleted_at IS NULL) AS animal_count
             FROM `{$this->farms}` f {$where} ORDER BY f.name COLLATE utf8mb4_unicode_ci"
        );
        return array_map(fn (array $row): array => $this->farmOut($row), $stmt->fetchAll());
    }

    private function farmOut(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'name' => $row['name'],
            'area_unit' => $row['area_unit'],
            'distance_unit' => $row['distance_unit'],
            'timezone' => (string) ($row['timezone'] ?? 'UTC'),
            'pic' => (string) ($row['pic'] ?? ''),
            'abn' => (string) ($row['abn'] ?? ''),
            'label_mode' => $row['label_mode'],
            'label_names_only' => (bool) $row['label_names_only'],
            'layer_labels' => json_decode((string) $row['layer_labels'], true) ?: [],
            'saved_views' => is_array($decodedViews = json_decode((string) ($row['saved_views'] ?? '[]'), true)) ? $decodedViews : [],
            'movement_destinations' => self::readMovementDestinations(json_decode((string) ($row['movement_destinations'] ?? '[]'), true)),
            'version' => (int) $row['version'],
            'archived' => ($row['archived_at'] ?? null) !== null,
            'archived_at' => $row['archived_at'] ?? null,
            'created_at' => $row['created_at'],
            'feature_count' => (int) $row['feature_count'],
            'animal_count' => (int) $row['animal_count'],
        ];
    }

    private function farmById(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT f.id, f.name, f.area_unit, f.distance_unit, f.timezone, f.pic, f.abn, f.label_mode, f.label_names_only, f.layer_labels, f.saved_views, f.movement_destinations, f.version, f.archived_at, f.created_at,
                (SELECT COUNT(*) FROM `{$this->features}` x WHERE x.farm_id = f.id AND x.deleted_at IS NULL) AS feature_count,
                (SELECT COUNT(*) FROM `{$this->livestock}` a WHERE a.farm_id = f.id AND a.deleted_at IS NULL) AS animal_count
             FROM `{$this->farms}` f WHERE f.id = ?"
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return is_array($row) ? $this->farmOut($row) : null;
    }

    public function farmName(): string
    {
        $stmt = $this->pdo->prepare("SELECT name FROM `{$this->farms}` WHERE id = ?");
        $stmt->execute([$this->farmId]);
        return (string) ($stmt->fetchColumn() ?: 'Farm');
    }

    public function createFarm(array $body): array
    {
        $name = trim((string) ($body['name'] ?? ''));
        if ($name === '') {
            throw new FarmStoreError(400, 'Give the farm a name.');
        }
        if (mb_strlen($name) > 120) {
            throw new FarmStoreError(400, 'The farm name is too long.');
        }
        $timezone = $this->normalizeFarmTimezone($body['timezone'] ?? 'UTC');
        $pic = trim((string) ($body['pic'] ?? ''));
        $abn = trim((string) ($body['abn'] ?? ''));
        if (mb_strlen($pic) > 20 || mb_strlen($abn) > 20) {
            throw new FarmStoreError(400, 'Keep PIC and ABN to 20 characters or fewer.');
        }
        $stmt = $this->pdo->prepare("INSERT INTO `{$this->farms}` (name, timezone, pic, abn) VALUES (?, ?, ?, ?)");
        $stmt->execute([$name, $timezone, $pic, $abn]);
        $id = (int) $this->pdo->lastInsertId();
        $previousFarm = $this->farmId;
        $this->farmId = $id;
        $this->log('farm', $id, 'create', "Created farm {$name}");
        $this->farmId = $previousFarm;
        return [
            'id' => $id,
            'name' => $name,
            'area_unit' => 'acres',
            'distance_unit' => 'm',
            'timezone' => $timezone,
            'pic' => $pic,
            'abn' => $abn,
            'label_mode' => 'hover',
            'label_names_only' => false,
            'layer_labels' => [],
            'saved_views' => [],
            'movement_destinations' => [],
            'version' => 1,
            'archived' => false,
            'archived_at' => null,
            'feature_count' => 0,
            'animal_count' => 0,
        ];
    }

    /** Change a farm name, the units it uses, or how it shows labels. */
    public function updateFarm(int $id, array $body): array
    {
        $farm = $this->farmById($id);
        if (!$farm) {
            throw new FarmStoreError(404, 'Farm not found.');
        }
        if ($farm['archived_at'] !== null && !(array_key_exists('archived', $body) && !$body['archived'])) {
            throw new FarmStoreError(403, 'This farm is archived. Restore it first.', 'farm_archived');
        }
        $this->assertFresh($farm, $body);

        if (array_key_exists('archived', $body)) {
            $archived = (bool) $body['archived'];
            if ($archived) {
                $confirm = trim((string) ($body['confirm_name'] ?? ''));
                if ($confirm !== (string) $farm['name']) {
                    throw new FarmStoreError(400, 'Type the farm name to archive it.');
                }
                if (count($this->farms()) <= 1) {
                    throw new FarmStoreError(400, 'Keep at least one active farm. Archive another farm first.');
                }
                $stmt = $this->pdo->prepare(
                    "UPDATE `{$this->farms}` SET archived_at = NOW(), version = version + 1 WHERE id = ?"
                );
                $stmt->execute([$id]);
                $this->log('farm', $id, 'archive', 'Archived farm ' . $farm['name'] . '.');
            } else {
                if ($farm['archived_at'] !== null) {
                    $stmt = $this->pdo->prepare(
                        "UPDATE `{$this->farms}` SET archived_at = NULL, version = version + 1 WHERE id = ?"
                    );
                    $stmt->execute([$id]);
                    $this->log('farm', $id, 'restore', 'Restored farm ' . $farm['name'] . ' from the archive.');
                }
            }
            return $this->farmById($id) ?? throw new FarmStoreError(404, 'Farm not found.');
        }

        $name = array_key_exists('name', $body) ? trim((string) $body['name']) : $farm['name'];
        if ($name === '') {
            throw new FarmStoreError(400, 'Give the farm a name.');
        }
        if (mb_strlen($name) > 120) {
            throw new FarmStoreError(400, 'The farm name is too long.');
        }
        $areaUnit = array_key_exists('area_unit', $body) ? (string) $body['area_unit'] : $farm['area_unit'];
        if (!in_array($areaUnit, ['acres', 'hectares', 'sqm'], true)) {
            throw new FarmStoreError(400, 'Unknown area unit.');
        }
        $distanceUnit = array_key_exists('distance_unit', $body) ? (string) $body['distance_unit'] : $farm['distance_unit'];
        if (!in_array($distanceUnit, ['m', 'ft'], true)) {
            throw new FarmStoreError(400, 'Unknown distance unit.');
        }
        $timezone = array_key_exists('timezone', $body)
            ? $this->normalizeFarmTimezone($body['timezone'])
            : (string) ($farm['timezone'] ?? 'UTC');
        $pic = array_key_exists('pic', $body) ? trim((string) $body['pic']) : (string) ($farm['pic'] ?? '');
        $abn = array_key_exists('abn', $body) ? trim((string) $body['abn']) : (string) ($farm['abn'] ?? '');
        if (mb_strlen($pic) > 20 || mb_strlen($abn) > 20) {
            throw new FarmStoreError(400, 'Keep PIC and ABN to 20 characters or fewer.');
        }
        $labelMode = array_key_exists('label_mode', $body) ? (string) $body['label_mode'] : $farm['label_mode'];
        if (!in_array($labelMode, ['hover', 'always', 'off'], true)) {
            throw new FarmStoreError(400, 'Unknown label choice.');
        }
        $labelNamesOnly = array_key_exists('label_names_only', $body)
            ? (bool) $body['label_names_only']
            : $farm['label_names_only'];
        $layerLabels = $farm['layer_labels'];
        if (array_key_exists('layer_labels', $body)) {
            $raw = $body['layer_labels'];
            if (!is_array($raw) || count($raw) > 32) {
                throw new FarmStoreError(400, 'Unknown layer labels.');
            }
            $layerLabels = [];
            foreach ($raw as $key => $value) {
                if (!is_string($key) || !preg_match('/^[a-z_]{1,24}$/', $key) || !is_bool($value)) {
                    throw new FarmStoreError(400, 'Unknown layer labels.');
                }
                $layerLabels[$key] = $value;
            }
        }
        $layerJson = json_encode($layerLabels, JSON_UNESCAPED_SLASHES);
        $savedViews = $farm['saved_views'] ?? [];
        if (array_key_exists('saved_views', $body)) {
            $raw = $body['saved_views'];
            if (!is_array($raw) || count($raw) > 20) {
                throw new FarmStoreError(400, 'Choose 20 saved views or fewer.');
            }
            $savedViews = [];
            $seenViewIds = [];
            foreach ($raw as $view) {
                if (!is_array($view)) {
                    throw new FarmStoreError(400, 'Each saved view needs a name and a map position.');
                }
                $viewName = trim((string) ($view['name'] ?? ''));
                if ($viewName === '' || mb_strlen($viewName) > 60) {
                    throw new FarmStoreError(400, 'Give each saved view a name of 60 characters or fewer.');
                }
                $lat = $view['lat'] ?? null;
                $lng = $view['lng'] ?? null;
                $zoom = $view['zoom'] ?? null;
                if (!is_numeric($lat) || !is_numeric($lng) || !is_numeric($zoom)
                    || (float) $lat < -85 || (float) $lat > 85
                    || (float) $lng < -180 || (float) $lng > 180
                    || (float) $zoom < 3 || (float) $zoom > 24) {
                    throw new FarmStoreError(400, 'Each saved view needs a valid map position and zoom.');
                }
                $viewId = trim((string) ($view['id'] ?? ''));
                if (!preg_match('/^[A-Za-z0-9_-]{1,40}$/', $viewId) || isset($seenViewIds[$viewId])) {
                    $viewId = 'view-' . (count($savedViews) + 1);
                    while (isset($seenViewIds[$viewId])) {
                        $viewId .= '-x';
                    }
                }
                $seenViewIds[$viewId] = true;
                $savedViews[] = [
                    'id' => $viewId,
                    'name' => $viewName,
                    'lat' => round((float) $lat, 6),
                    'lng' => round((float) $lng, 6),
                    'zoom' => round((float) $zoom, 2),
                ];
            }
        }
        $viewsJson = json_encode($savedViews, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $destinations = $farm['movement_destinations'] ?? [];
        if (array_key_exists('movement_destinations', $body)) {
            $destinations = $this->cleanMovementDestinations($body['movement_destinations']);
        }
        $destinationsJson = json_encode(array_values($destinations), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $stmt = $this->pdo->prepare(
            "UPDATE `{$this->farms}` SET name = ?, area_unit = ?, distance_unit = ?, timezone = ?, pic = ?, abn = ?, label_mode = ?,"
            . " label_names_only = ?, layer_labels = ?, saved_views = ?, movement_destinations = ?, version = version + 1 WHERE id = ?"
        );
        $stmt->execute([
            $name, $areaUnit, $distanceUnit, $timezone, $pic, $abn, $labelMode, $labelNamesOnly ? 1 : 0, $layerJson, $viewsJson, $destinationsJson, $id,
        ]);

        if ($name !== $farm['name'] || $areaUnit !== $farm['area_unit'] || $distanceUnit !== $farm['distance_unit']
            || $timezone !== ($farm['timezone'] ?? 'UTC') || $pic !== ($farm['pic'] ?? '') || $abn !== ($farm['abn'] ?? '')
            || $labelMode !== $farm['label_mode'] || $labelNamesOnly !== $farm['label_names_only']
            || $layerLabels !== $farm['layer_labels'] || $savedViews !== ($farm['saved_views'] ?? [])
            || $destinations !== ($farm['movement_destinations'] ?? [])) {
            $before = [
                'name' => $farm['name'],
                'area_unit' => $farm['area_unit'],
                'distance_unit' => $farm['distance_unit'],
                'timezone' => $farm['timezone'] ?? 'UTC',
                'pic' => $farm['pic'] ?? '',
                'abn' => $farm['abn'] ?? '',
                'label_mode' => $farm['label_mode'],
                'label_names_only' => (bool) $farm['label_names_only'],
                'layer_labels' => $farm['layer_labels'],
                'saved_views' => $farm['saved_views'] ?? [],
                'movement_destinations' => $farm['movement_destinations'] ?? [],
            ];
            $this->log(
                'farm', $id, 'update', "Changed settings for {$name}.",
                (string) json_encode(['before' => $before], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            );
        }
        return $this->farmById($id) ?? throw new FarmStoreError(404, 'Farm not found.');
    }

    /** Read saved destination entries from a farm row and accept old text entries. */
    private static function readMovementDestinations(mixed $raw): array
    {
        $list = [];
        foreach (is_array($raw) ? $raw : [] as $item) {
            if (is_string($item)) {
                $name = trim($item);
                $kind = '';
                $pic = '';
                $contact = '';
            } elseif (is_array($item)) {
                $name = trim((string) ($item['name'] ?? ''));
                $kind = trim((string) ($item['kind'] ?? ''));
                $pic = trim((string) ($item['pic'] ?? ''));
                $contact = trim((string) ($item['contact'] ?? ''));
            } else {
                continue;
            }
            if ($name === '') {
                continue;
            }
            $list[] = [
                'name' => mb_substr($name, 0, 80),
                'kind' => in_array($kind, ['property', 'sale_yard', 'abattoir'], true) ? $kind : '',
                'pic' => mb_substr($pic, 0, 20),
                'contact' => mb_substr($contact, 0, 60),
            ];
        }
        return array_slice($list, 0, 40);
    }

    /** Check and clean the saved destination list from an API request. */
    private function cleanMovementDestinations(mixed $raw): array
    {
        if (!is_array($raw) || count($raw) > 40) {
            throw new FarmStoreError(400, 'Choose 40 destinations or fewer.');
        }
        $destinations = [];
        $seen = [];
        foreach ($raw as $item) {
            if (is_string($item)) {
                $item = ['name' => $item];
            }
            if (!is_array($item)) {
                throw new FarmStoreError(400, 'Each destination needs a name.');
            }
            $name = trim((string) ($item['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            if (mb_strlen($name) > 80) {
                throw new FarmStoreError(400, 'Keep each destination name to 80 characters or fewer.');
            }
            $kind = trim((string) ($item['kind'] ?? ''));
            if ($kind !== '' && !in_array($kind, ['property', 'sale_yard', 'abattoir'], true)) {
                throw new FarmStoreError(400, 'Choose property, sale yard or abattoir for a destination type.');
            }
            $pic = trim((string) ($item['pic'] ?? ''));
            $contact = trim((string) ($item['contact'] ?? ''));
            if (mb_strlen($pic) > 20 || mb_strlen($contact) > 60) {
                throw new FarmStoreError(400, 'Keep destination PIC to 20 characters and contact to 60 characters or fewer.');
            }
            $key = mb_strtolower($name);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $destinations[] = ['name' => $name, 'kind' => $kind, 'pic' => $pic, 'contact' => $contact];
        }
        return $destinations;
    }

    /** Check and clean one farm time zone value. */
    private function normalizeFarmTimezone(mixed $value): string
    {
        $timezone = trim((string) $value);
        if ($timezone === '') {
            return 'UTC';
        }
        if (strlen($timezone) > 64) {
            throw new FarmStoreError(400, 'Choose a valid time zone.');
        }
        try {
            new DateTimeZone($timezone);
        } catch (Throwable) {
            throw new FarmStoreError(400, 'Choose a valid time zone.');
        }
        return $timezone;
    }

    /** The farm's time zone, or UTC when it is missing or invalid. */
    private function farmTimezone(): string
    {
        $row = $this->farmId > 0 ? $this->farmById($this->farmId) : null;
        try {
            return $this->normalizeFarmTimezone($row['timezone'] ?? 'UTC');
        } catch (Throwable) {
            return 'UTC';
        }
    }

    /** Today's date in the farm's time zone, as YYYY-MM-DD. */
    private function farmToday(): string
    {
        try {
            return (new DateTimeImmutable('now', new DateTimeZone($this->farmTimezone())))->format('Y-m-d');
        } catch (Throwable) {
            return gmdate('Y-m-d');
        }
    }

    private function isoDateFilter(?string $value, string $label): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $match)
            || !checkdate((int) $match[2], (int) $match[3], (int) $match[1])) {
            throw new FarmStoreError(400, "Use a valid date for {$label}.");
        }
        return $value;
    }

    private function metaGet(string $name): ?string
    {
        $stmt = $this->pdo->prepare("SELECT value FROM `{$this->meta}` WHERE name = ?");
        $stmt->execute([$name]);
        $value = $stmt->fetchColumn();
        return $value === false ? null : (string) $value;
    }

    private function metaSet(string $name, string $value): void
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$this->meta}` (name, value) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE value = VALUES(value)"
        );
        $stmt->execute([$name, $value]);
    }

    private function metaDelete(string $name): void
    {
        $stmt = $this->pdo->prepare("DELETE FROM `{$this->meta}` WHERE name = ?");
        $stmt->execute([$name]);
    }

    /* ------------------------- login page background ------------------------ */

    private const LOGIN_BG_PATTERN = '/^background-[a-f0-9]{32}\.(jpg|png|webp|gif)$/';
    public const LOGIN_BG_POSITIONS = ['center', 'top', 'bottom', 'left', 'right', 'top left', 'top right', 'bottom left', 'bottom right'];
    public const LOGIN_BG_OVERLAYS = ['light', 'normal', 'strong'];

    public static function loginBgPosition(string $position): string
    {
        $clean = trim((string) preg_replace('/\s+/', ' ', $position));
        return in_array($clean, self::LOGIN_BG_POSITIONS, true) ? $clean : 'center';
    }

    public static function loginBgOverlay(string $overlay): string
    {
        $clean = strtolower(trim($overlay));
        return in_array($clean, self::LOGIN_BG_OVERLAYS, true) ? $clean : 'normal';
    }

    /** Folder for the optional login page background image. */
    private function loginBackgroundDir(): string
    {
        $custom = getenv('FARM_LOGIN_BG_DIR');
        if (is_string($custom) && trim($custom) !== '') {
            return rtrim(trim($custom), '/');
        }
        $upload = getenv('FARM_UPLOAD_DIR');
        if (is_string($upload) && trim($upload) !== '') {
            return rtrim(trim($upload), '/') . '/login';
        }
        return dirname(__DIR__) . '/uploads/login';
    }

    /** The current login page background, or null when none is set. */
    public function loginBackground(): ?array
    {
        $file = trim((string) ($this->metaGet('login_background_file') ?? ''));
        if ($file === '' || !preg_match(self::LOGIN_BG_PATTERN, $file, $match)) {
            return null;
        }
        $dir = $this->loginBackgroundDir();
        $realDir = realpath($dir);
        $realFile = realpath($dir . '/' . $file);
        if ($realDir === false || $realFile === false
            || !str_starts_with($realFile, $realDir . DIRECTORY_SEPARATOR) || !is_file($realFile)) {
            return null;
        }
        $mimes = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif'];
        $position = self::loginBgPosition((string) ($this->metaGet('login_background_position') ?? 'center'));
        $overlay = self::loginBgOverlay((string) ($this->metaGet('login_background_overlay') ?? 'normal'));
        return [
            'file' => $file,
            'name' => (string) ($this->metaGet('login_background_name') ?? $file),
            'mime' => $mimes[$match[1]],
            'url' => 'login-background?v=' . rawurlencode($file),
            'path' => $realFile,
            'position' => $position,
            'overlay' => $overlay,
        ];
    }

    /** Save an uploaded login page background image and remove the old one. */
    public function uploadLoginBackground(array $file, string $position = 'center', string $overlay = 'normal'): string
    {
        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error !== UPLOAD_ERR_OK) {
            $messages = [
                UPLOAD_ERR_INI_SIZE => 'The image is larger than the server upload limit.',
                UPLOAD_ERR_FORM_SIZE => 'The image is larger than the form upload limit.',
                UPLOAD_ERR_PARTIAL => 'The image did not upload in full. Try again.',
                UPLOAD_ERR_NO_FILE => 'Choose an image file.',
            ];
            throw new FarmStoreError(400, $messages[$error] ?? 'The image upload failed.');
        }
        $tmp = (string) ($file['tmp_name'] ?? '');
        $size = (int) ($file['size'] ?? 0);
        if ($tmp === '' || !is_uploaded_file($tmp)) {
            throw new FarmStoreError(400, 'The image upload failed.');
        }
        if ($size <= 0 || $size > 8 * 1024 * 1024) {
            throw new FarmStoreError(400, 'Use an image up to 8 MB.');
        }
        $info = @getimagesize($tmp);
        if (!is_array($info) || empty($info[0]) || empty($info[1])) {
            throw new FarmStoreError(400, 'Choose a JPEG, PNG, WebP or GIF image.');
        }
        $types = [
            IMAGETYPE_JPEG => 'jpg',
            IMAGETYPE_PNG => 'png',
            IMAGETYPE_WEBP => 'webp',
            IMAGETYPE_GIF => 'gif',
        ];
        $type = (int) ($info[2] ?? 0);
        if (!isset($types[$type])) {
            throw new FarmStoreError(400, 'Choose a JPEG, PNG, WebP or GIF image.');
        }
        $width = (int) $info[0];
        $height = (int) $info[1];
        if ($width > 8000 || $height > 8000 || $width * $height > 40000000) {
            throw new FarmStoreError(400, 'Use an image up to 8000 by 8000 pixels and 40 megapixels.');
        }
        if (!function_exists('imagecreatefromstring') || !function_exists('imagejpeg')) {
            throw new FarmStoreError(500, 'The PHP GD image extension is needed to prepare the background image.');
        }
        $raw = @file_get_contents($tmp);
        $image = is_string($raw) ? @imagecreatefromstring($raw) : false;
        if ($image === false) {
            throw new FarmStoreError(400, 'Choose a JPEG, PNG, WebP or GIF image.');
        }
        if ($type === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $exif = @exif_read_data($tmp);
            $orientation = (int) ($exif['Orientation'] ?? 1);
            if (in_array($orientation, [2, 4, 5, 7], true)) {
                imagedestroy($image);
                throw new FarmStoreError(400, 'This image is mirrored. Rotate or flip it, then upload it again.');
            }
            $angle = match ($orientation) { 3 => 180, 6 => -90, 8 => 90, default => 0 };
            if ($angle !== 0) {
                $rotated = @imagerotate($image, $angle, 0);
                if ($rotated !== false) {
                    imagedestroy($image);
                    $image = $rotated;
                }
            }
        }
        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1, 2560 / max(1, $width), 1600 / max(1, $height));
        $newWidth = max(1, (int) round($width * $scale));
        $newHeight = max(1, (int) round($height * $scale));
        $canvas = imagecreatetruecolor($newWidth, $newHeight);
        if ($canvas === false) {
            imagedestroy($image);
            throw new FarmStoreError(500, 'The login background image could not be prepared.');
        }
        $white = imagecolorallocate($canvas, 255, 255, 255);
        imagefilledrectangle($canvas, 0, 0, $newWidth, $newHeight, $white);
        imagecopyresampled($canvas, $image, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
        imagedestroy($image);
        $dir = $this->loginBackgroundDir();
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            imagedestroy($canvas);
            throw new FarmStoreError(500, 'The login background folder is not writable.');
        }
        $filename = 'background-' . bin2hex(random_bytes(16)) . '.jpg';
        $target = $dir . '/' . $filename;
        $saved = imagejpeg($canvas, $target, 82);
        imagedestroy($canvas);
        if (!$saved) {
            throw new FarmStoreError(500, 'The login background image could not be saved.');
        }
        @chmod($target, 0644);
        $position = self::loginBgPosition($position);
        $overlay = self::loginBgOverlay($overlay);
        $old = (string) ($this->metaGet('login_background_file') ?? '');
        $name = mb_substr(trim((string) ($file['name'] ?? '')), 0, 190);
        if ($name !== '') {
            $name = (string) preg_replace('/\.[^.]+$/', '', $name) . '.jpg';
        }
        $this->metaSet('login_background_file', $filename);
        $this->metaSet('login_background_name', $name);
        $this->metaSet('login_background_position', $position);
        $this->metaSet('login_background_overlay', $overlay);
        if ($old !== '' && $old !== $filename && preg_match(self::LOGIN_BG_PATTERN, $old)) {
            @unlink($dir . '/' . $old);
        }
        return $name !== '' ? $name : $filename;
    }

    /** Change the focal point and overlay of the current login background. */
    public function updateLoginBackgroundView(string $position, string $overlay = 'normal'): string
    {
        $file = trim((string) ($this->metaGet('login_background_file') ?? ''));
        if ($file === '' || !preg_match(self::LOGIN_BG_PATTERN, $file)) {
            throw new FarmStoreError(400, 'Upload a background image first.');
        }
        $this->metaSet('login_background_position', self::loginBgPosition($position));
        $this->metaSet('login_background_overlay', self::loginBgOverlay($overlay));
        return $file;
    }

    /** Remove the login page background image and its settings. */
    public function clearLoginBackground(): void
    {
        $old = (string) ($this->metaGet('login_background_file') ?? '');
        $this->metaDelete('login_background_file');
        $this->metaDelete('login_background_name');
        $this->metaDelete('login_background_position');
        $this->metaDelete('login_background_overlay');
        if ($old !== '' && preg_match(self::LOGIN_BG_PATTERN, $old)) {
            @unlink($this->loginBackgroundDir() . '/' . $old);
        }
    }

    /* --------------------------- auth, share, feed -------------------------- */

    public function audit(string $actor, string $action, string $detail = '', int $farmId = 0, string $ip = ''): void
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$this->authLog}` (farm_id, actor, action, detail, ip) VALUES (?, ?, ?, ?, ?)"
        );
        $stmt->execute([
            max(0, $farmId),
            mb_substr(trim($actor), 0, 120),
            mb_substr(trim($action), 0, 40),
            mb_substr(trim($detail), 0, 255),
            mb_substr(trim($ip), 0, 64),
        ]);
    }

    private function authLogWhere(array $filters): array
    {
        $where = [];
        $params = [];
        $action = trim((string) ($filters['action'] ?? ''));
        if ($action !== '') {
            $where[] = 'action = ?';
            $params[] = mb_substr($action, 0, 40);
        }
        $actor = trim((string) ($filters['actor'] ?? ''));
        if ($actor !== '') {
            $where[] = 'actor LIKE ?';
            $params[] = '%' . mb_substr($actor, 0, 120) . '%';
        }
        $fromDate = $this->isoDateFilter(trim((string) ($filters['from'] ?? '')), 'the start date');
        $toDate = $this->isoDateFilter(trim((string) ($filters['to'] ?? '')), 'the end date');
        if ($fromDate !== null && $toDate !== null && $fromDate > $toDate) {
            throw new FarmStoreError(400, 'The start date must be on or before the end date.');
        }
        if ($fromDate !== null) {
            $where[] = 'created_at >= ?';
            $params[] = $fromDate . ' 00:00:00';
        }
        if ($toDate !== null) {
            $where[] = 'created_at < DATE_ADD(?, INTERVAL 1 DAY)';
            $params[] = $toDate;
        }
        $before = (int) ($filters['before'] ?? 0);
        if ($before > 0) {
            $where[] = 'id < ?';
            $params[] = $before;
        }
        return [$where ? ' WHERE ' . implode(' AND ', $where) : '', $params];
    }

    public function authLog(int $limit = 100, array $filters = []): array
    {
        $limit = max(1, min(200, $limit));
        [$where, $params] = $this->authLogWhere($filters);
        $stmt = $this->pdo->prepare(
            "SELECT id, farm_id, actor, action, detail, ip, created_at
             FROM `{$this->authLog}`{$where} ORDER BY id DESC LIMIT " . $limit
        );
        $stmt->execute($params);
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'farm_id' => (int) $row['farm_id'],
            'actor' => (string) $row['actor'],
            'action' => (string) $row['action'],
            'detail' => (string) $row['detail'],
            'ip' => (string) $row['ip'],
            'created_at' => $row['created_at'],
        ], $stmt->fetchAll());
    }

    public function authLogCsv(array $filters = [], int $limit = 5000): array
    {
        $limit = max(1, min(10000, $limit));
        [$where, $params] = $this->authLogWhere($filters);
        $stmt = $this->pdo->prepare(
            "SELECT created_at, actor, action, detail, ip
             FROM `{$this->authLog}`{$where} ORDER BY id DESC LIMIT " . $limit
        );
        $stmt->execute($params);
        $lines = [$this->csvLine(['date', 'actor', 'action', 'detail', 'ip'])];
        foreach ($stmt->fetchAll() as $row) {
            $lines[] = $this->csvLine([
                $row['created_at'],
                (string) ($row['actor'] ?? ''),
                (string) ($row['action'] ?? ''),
                (string) ($row['detail'] ?? ''),
                (string) ($row['ip'] ?? ''),
            ]);
        }
        return [
            'filename' => 'farm-auth-log-' . gmdate('Y-m-d') . '.csv',
            'csv' => implode("\r\n", $lines) . "\r\n",
        ];
    }

    private function pruneRetentionIfDue(): void
    {
        $last = (int) ($this->metaGet('retention_pruned_at') ?? 0);
        if ($last > time() - 86400) {
            return;
        }
        $this->pruneRetention();
    }

    /** Delete old audit, history, result, snapshot, session and presence rows. */
    public function pruneRetention(): array
    {
        $retention = is_array($this->settings['retention'] ?? null) ? $this->settings['retention'] : [];
        $days = static function (string $key, int $fallback) use ($retention): int {
            $value = array_key_exists($key, $retention) ? (int) $retention[$key] : $fallback;
            return max(0, $value);
        };
        $counts = [
            'auth_log' => 0, 'history' => 0, 'client_ops' => 0,
            'snapshots' => 0, 'sessions' => 0, 'presence' => 0, 'sensor_readings' => 0,
        ];
        $authDays = $days('auth_log_days', 365);
        if ($authDays > 0) {
            $stmt = $this->pdo->prepare(
                "DELETE FROM `{$this->authLog}` WHERE created_at < DATE_SUB(NOW(), INTERVAL {$authDays} DAY)"
            );
            $stmt->execute();
            $counts['auth_log'] = $stmt->rowCount();
        }
        $historyDays = $days('history_days', 730);
        if ($historyDays > 0) {
            $stmt = $this->pdo->prepare(
                "DELETE FROM `{$this->history}` WHERE created_at < DATE_SUB(NOW(), INTERVAL {$historyDays} DAY)"
            );
            $stmt->execute();
            $counts['history'] = $stmt->rowCount();
        }
        $opsDays = $days('client_ops_days', 30);
        if ($opsDays > 0) {
            $stmt = $this->pdo->prepare(
                "DELETE FROM `{$this->clientOps}` WHERE created_at < DATE_SUB(NOW(), INTERVAL {$opsDays} DAY)"
            );
            $stmt->execute();
            $counts['client_ops'] = $stmt->rowCount();
        }
        $snapshotDays = $days('snapshot_days', 90);
        if ($snapshotDays > 0) {
            $stmt = $this->pdo->prepare(
                "DELETE FROM `{$this->backupSnapshots}` WHERE created_at < DATE_SUB(NOW(), INTERVAL {$snapshotDays} DAY)"
            );
            $stmt->execute();
            $counts['snapshots'] += $stmt->rowCount();
        }
        $farmsStmt = $this->pdo->query("SELECT DISTINCT farm_id FROM `{$this->backupSnapshots}`");
        foreach ($farmsStmt->fetchAll(PDO::FETCH_COLUMN) as $farmId) {
            $counts['snapshots'] += $this->trimBackupSnapshots((int) $farmId);
        }
        $cutoff = time() - 30 * 86400;
        $stmt = $this->pdo->prepare(
            "DELETE FROM `{$this->sessions}`
             WHERE (revoked_at IS NOT NULL AND revoked_at < DATE_SUB(NOW(), INTERVAL 1 DAY))
                OR (seen_at > 0 AND seen_at < ?)"
        );
        $stmt->execute([$cutoff]);
        $counts['sessions'] = $stmt->rowCount();
        $stmt = $this->pdo->prepare("DELETE FROM `{$this->presence}` WHERE seen_at > 0 AND seen_at < ?");
        $stmt->execute([time() - 86400]);
        $counts['presence'] = $stmt->rowCount();
        $sensorDays = $days('sensor_readings_days', 365);
        if ($sensorDays > 0) {
            $stmt = $this->pdo->prepare(
                "DELETE FROM `{$this->sensorReadings}` WHERE recorded_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL {$sensorDays} DAY)"
            );
            $stmt->execute();
            $counts['sensor_readings'] = $stmt->rowCount();
        }
        $this->metaSet('retention_pruned_at', (string) time());
        return $counts;
    }

    private function loginFailKey(string $username, string $ip): string
    {
        return 'login_fail:' . sha1(strtolower(trim($username)) . '|' . trim($ip));
    }

    private function loginFailIpKey(string $ip): string
    {
        return 'login_fail_ip:' . sha1(trim($ip));
    }

    private function lockSecondsFor(string $key): int
    {
        $raw = $this->metaGet($key);
        if ($raw === null) {
            return 0;
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return 0;
        }
        $until = (int) ($data['until'] ?? 0);
        return $until > time() ? $until - time() : 0;
    }

    public function loginLockSeconds(string $username, string $ip): int
    {
        return $this->lockSecondsFor($this->loginFailKey($username, $ip));
    }

    public function ipLoginLockSeconds(string $ip): int
    {
        return $this->lockSecondsFor($this->loginFailIpKey($ip));
    }

    private function recordFailureFor(string $key, int $maxFailed, int $lockoutSeconds): int
    {
        $raw = $this->metaGet($key);
        $data = $raw !== null ? json_decode($raw, true) : null;
        if (!is_array($data) || ((int) ($data['until'] ?? 0) > 0 && (int) $data['until'] <= time())) {
            $data = ['count' => 0, 'until' => 0];
        }
        $count = (int) ($data['count'] ?? 0) + 1;
        $until = (int) ($data['until'] ?? 0);
        if ($maxFailed > 0 && $lockoutSeconds > 0 && $count >= $maxFailed) {
            $until = time() + $lockoutSeconds;
            $count = 0;
        }
        $this->metaSet($key, (string) json_encode(['count' => $count, 'until' => $until]));
        return $until > time() ? $until - time() : 0;
    }

    public function recordLoginFailure(string $username, string $ip, int $maxFailed, int $lockoutSeconds): int
    {
        return $this->recordFailureFor($this->loginFailKey($username, $ip), $maxFailed, $lockoutSeconds);
    }

    public function recordIpLoginFailure(string $ip, int $maxFailed, int $lockoutSeconds): int
    {
        return $this->recordFailureFor($this->loginFailIpKey($ip), $maxFailed, $lockoutSeconds);
    }

    public function clearLoginFailures(string $username, string $ip): void
    {
        // A successful sign in clears this account pair only. The per-address
        // counter stays, so one valid account cannot reset attacks on others.
        $stmt = $this->pdo->prepare("DELETE FROM `{$this->meta}` WHERE name = ?");
        $stmt->execute([$this->loginFailKey($username, $ip)]);
    }

    public function configuredShareSecret(): string
    {
        $auth = $this->settings['auth'] ?? null;
        if (is_array($auth) && isset($auth['share_secret']) && trim((string) $auth['share_secret']) !== '') {
            return trim((string) $auth['share_secret']);
        }
        return '';
    }

    public function ensureShareSecret(): string
    {
        $configured = $this->configuredShareSecret();
        if ($configured !== '') {
            return $configured;
        }
        $existing = $this->metaGet('share_secret');
        if ($existing !== null && $existing !== '') {
            return $existing;
        }
        $secret = bin2hex(random_bytes(32));
        $this->metaSet('share_secret', $secret);
        return $secret;
    }

    public function shareVersion(int $farmId): int
    {
        $raw = $this->metaGet('share_version:' . $farmId);
        return $raw !== null ? max(0, (int) $raw) : 0;
    }

    public function revokeShareTokens(int $farmId): int
    {
        $next = $this->shareVersion($farmId) + 1;
        $this->metaSet('share_version:' . $farmId, (string) $next);
        $stmt = $this->pdo->prepare(
            "UPDATE `{$this->shareLinks}` SET revoked_at = NOW() WHERE farm_id = ? AND revoked_at IS NULL"
        );
        $stmt->execute([$farmId]);
        return $next;
    }

    private static function shareLayersFromString(string $raw): array
    {
        $layers = [];
        foreach (explode(',', $raw) as $item) {
            $item = trim($item);
            if (in_array($item, self::CATEGORIES, true) && !in_array($item, $layers, true)) {
                $layers[] = $item;
            }
        }
        return $layers;
    }

    public static function validShareLayers(mixed $raw): array
    {
        if (!is_array($raw)) {
            throw new FarmStoreError(400, 'Choose valid layers for the link.');
        }
        $layers = [];
        foreach ($raw as $item) {
            if (!is_string($item) || !in_array($item, self::CATEGORIES, true)) {
                throw new FarmStoreError(400, 'Choose valid layers for the link.');
            }
            if (!in_array($item, $layers, true)) {
                $layers[] = $item;
            }
        }
        return $layers;
    }

    public function createShareLink(
        int $farmId,
        string $label,
        string $viewName,
        int $expires,
        string $createdBy,
        array $options = []
    ): array {
        $label = mb_substr(trim($label), 0, 120);
        $viewName = mb_substr(trim($viewName), 0, 120);
        $layers = array_key_exists('layers', $options) ? self::validShareLayers($options['layers']) : [];
        $hideNotes = !empty($options['hide_notes']);
        $passcode = trim((string) ($options['passcode'] ?? ''));
        if (mb_strlen($passcode) > 120) {
            throw new FarmStoreError(400, 'Keep the passcode under 120 characters.');
        }
        $passcodeHash = $passcode === '' ? '' : (string) password_hash($passcode, PASSWORD_DEFAULT);
        $expiresSql = $expires > 0 ? gmdate('Y-m-d H:i:s', $expires) : null;
        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$this->shareLinks}`
                (farm_id, label, view_name, expires_at, created_by, layers, hide_notes, passcode_hash)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([
            $farmId, $label, $viewName, $expiresSql, mb_substr(trim($createdBy), 0, 120),
            implode(',', $layers), $hideNotes ? 1 : 0, $passcodeHash,
        ]);
        $id = (int) $this->pdo->lastInsertId();
        $row = $this->shareLinkRow($farmId, $id);
        if (!$row) {
            throw new FarmStoreError(500, 'The share link could not be read back.');
        }
        return $this->shareLinkOut($row);
    }

    private function shareLinkRow(int $farmId, int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::SHARE_LINK_COLUMNS . " FROM `{$this->shareLinks}` WHERE id = ? AND farm_id = ?"
        );
        $stmt->execute([$id, $farmId]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    private function shareLinkOut(array $row): array
    {
        $now = time();
        return [
            'id' => (int) $row['id'],
            'farm_id' => (int) $row['farm_id'],
            'label' => (string) $row['label'],
            'view_name' => (string) $row['view_name'],
            'expires_at' => $row['expires_at'],
            'created_by' => (string) $row['created_by'],
            'revoked_at' => $row['revoked_at'],
            'created_at' => $row['created_at'],
            'active' => $row['revoked_at'] === null
                && ($row['expires_at'] === null || strtotime((string) $row['expires_at'] . ' UTC') > $now),
            'layers' => self::shareLayersFromString((string) ($row['layers'] ?? '')),
            'hide_notes' => (bool) ($row['hide_notes'] ?? false),
            'has_passcode' => trim((string) ($row['passcode_hash'] ?? '')) !== '',
            'open_count' => (int) ($row['open_count'] ?? 0),
            'first_used_at' => $row['first_used_at'] ?? null,
            'last_used_at' => $row['last_used_at'] ?? null,
            'last_ip' => (string) ($row['last_ip'] ?? ''),
        ];
    }

    public function shareLinks(int $farmId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::SHARE_LINK_COLUMNS . " FROM `{$this->shareLinks}` WHERE farm_id = ? ORDER BY id DESC LIMIT 200"
        );
        $stmt->execute([$farmId]);
        return array_map(fn (array $row): array => $this->shareLinkOut($row), $stmt->fetchAll());
    }

    public function revokeShareLink(int $farmId, int $id): void
    {
        if ($id <= 0) {
            throw new FarmStoreError(400, 'Choose a share link to revoke.');
        }
        $row = $this->shareLinkRow($farmId, $id);
        if (!$row) {
            throw new FarmStoreError(404, 'Share link not found.');
        }
        $stmt = $this->pdo->prepare(
            "UPDATE `{$this->shareLinks}` SET revoked_at = NOW() WHERE id = ? AND farm_id = ? AND revoked_at IS NULL"
        );
        $stmt->execute([$id, $farmId]);
    }

    public function shareLinkForToken(int $id, int $farmId, int $expires): ?array
    {
        $row = $this->shareLinkRow($farmId, $id);
        if (!$row || $row['revoked_at'] !== null) {
            return null;
        }
        $storedExpires = $row['expires_at'] === null ? 0 : (int) strtotime((string) $row['expires_at'] . ' UTC');
        if ($storedExpires !== $expires) {
            return null;
        }
        if ($storedExpires !== 0 && $storedExpires < time()) {
            return null;
        }
        return $row;
    }

    public function recordShareAccess(int $id, string $ip): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE `{$this->shareLinks}`
             SET open_count = open_count + 1,
                 first_used_at = COALESCE(first_used_at, NOW()),
                 last_used_at = NOW(),
                 last_ip = ?
             WHERE id = ? AND farm_id = ?"
        );
        $stmt->execute([mb_substr(trim($ip), 0, 64), $id, $this->farmId]);
    }

    public function checkSharePasscode(array $link, string $passcode): bool
    {
        $hash = trim((string) ($link['passcode_hash'] ?? ''));
        if ($hash === '') {
            return true;
        }
        return password_verify($passcode, $hash);
    }

    private function sharePasscodeFailKey(int $linkId, string $ip): string
    {
        return 'share_fail:' . sha1($linkId . '|' . trim($ip));
    }

    private function shareAuthLimits(): array
    {
        $auth = is_array($this->settings['auth'] ?? null) ? $this->settings['auth'] : [];
        return [
            max(0, (int) ($auth['max_failed'] ?? 5)),
            max(0, (int) ($auth['lockout_seconds'] ?? 300)),
        ];
    }

    public function sharePasscodeLockSeconds(int $linkId, string $ip): int
    {
        return $this->lockSecondsFor($this->sharePasscodeFailKey($linkId, $ip));
    }

    public function recordSharePasscodeFailure(int $linkId, string $ip): int
    {
        [$maxFailed, $lockout] = $this->shareAuthLimits();
        return $this->recordFailureFor($this->sharePasscodeFailKey($linkId, $ip), $maxFailed, $lockout);
    }

    public function clearSharePasscodeFailures(int $linkId, string $ip): void
    {
        $stmt = $this->pdo->prepare("DELETE FROM `{$this->meta}` WHERE name = ?");
        $stmt->execute([$this->sharePasscodeFailKey($linkId, $ip)]);
    }

    /** Change a link label, expiry or passcode without making a new link. */
    public function updateShareLink(int $farmId, int $id, array $body): array
    {
        $row = $this->shareLinkRow($farmId, $id);
        if (!$row || $row['revoked_at'] !== null) {
            throw new FarmStoreError(404, 'Share link not found.');
        }
        $expiresSql = $row['expires_at'];
        if (array_key_exists('expires_days', $body)) {
            $days = (int) $body['expires_days'];
            if ($days < 0 || $days > 365) {
                throw new FarmStoreError(400, 'Choose an expiry from 0 to 365 days.');
            }
            $expiresSql = $days === 0 ? null : gmdate('Y-m-d H:i:s', time() + $days * 86400);
        }
        $passcodeSql = $row['passcode_hash'];
        if (array_key_exists('passcode', $body)) {
            $passcode = trim((string) $body['passcode']);
            if (mb_strlen($passcode) > 120) {
                throw new FarmStoreError(400, 'Keep the passcode under 120 characters.');
            }
            $passcodeSql = $passcode === '' ? '' : (string) password_hash($passcode, PASSWORD_DEFAULT);
        }
        $stmt = $this->pdo->prepare(
            "UPDATE `{$this->shareLinks}` SET expires_at = ?, passcode_hash = ?
             WHERE id = ? AND farm_id = ?"
        );
        $stmt->execute([$expiresSql, $passcodeSql, $id, $farmId]);
        $updated = $this->shareLinkRow($farmId, $id);
        if (!$updated) {
            throw new FarmStoreError(500, 'The share link could not be read back.');
        }
        return $this->shareLinkOut($updated);
    }

    /** Limit what a share link reads. Null layers means every layer. */
    public function setShareScope(?array $layers, bool $hideNotes): void
    {
        $this->shareLayers = $layers === null ? null : array_values($layers);
        $this->shareHideNotes = $hideNotes;
    }

    /* ------------------------- sessions, presence, feed -------------------- */

    public function registerSession(string $key, string $username, string $name, string $ip, string $ua): void
    {
        if ($key === '') {
            return;
        }
        $now = time();
        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$this->sessions}`
                (session_key, username, name, ip, user_agent, auth_at, seen_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                username = VALUES(username), name = VALUES(name), ip = VALUES(ip),
                user_agent = VALUES(user_agent), seen_at = VALUES(seen_at)"
        );
        $stmt->execute([
            $key, mb_substr(trim($username), 0, 120), mb_substr(trim($name), 0, 120),
            mb_substr(trim($ip), 0, 64), mb_substr(trim($ua), 0, 255), $now, $now,
        ]);
    }

    public function sessionRevoked(string $key): bool
    {
        if ($key === '') {
            return false;
        }
        $stmt = $this->pdo->prepare("SELECT revoked_at FROM `{$this->sessions}` WHERE session_key = ?");
        $stmt->execute([$key]);
        $value = $stmt->fetchColumn();
        return $value !== false && $value !== null;
    }

    public function revokeSessionByKey(string $key): void
    {
        if ($key === '') {
            return;
        }
        $stmt = $this->pdo->prepare(
            "UPDATE `{$this->sessions}` SET revoked_at = NOW()
             WHERE session_key = ? AND revoked_at IS NULL"
        );
        $stmt->execute([$key]);
    }

    public function activeSessions(string $username, int $idleTimeout, int $absoluteTimeout, string $currentKey): array
    {
        $now = time();
        $sql = "SELECT id, session_key, ip, user_agent, auth_at, seen_at FROM `{$this->sessions}`
                WHERE username = ? AND revoked_at IS NULL";
        $params = [$username];
        if ($idleTimeout > 0) {
            $sql .= ' AND seen_at >= ?';
            $params[] = $now - $idleTimeout;
        }
        if ($absoluteTimeout > 0) {
            $sql .= ' AND auth_at >= ?';
            $params[] = $now - $absoluteTimeout;
        }
        $params[] = $currentKey;
        $sql .= ' ORDER BY (session_key = ?) DESC, seen_at DESC, id DESC LIMIT 100';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'current' => $currentKey !== '' && hash_equals((string) $row['session_key'], $currentKey),
            'ip' => (string) $row['ip'],
            'user_agent' => (string) $row['user_agent'],
            'auth_at' => gmdate('Y-m-d H:i:s', (int) $row['auth_at']),
            'seen_at' => gmdate('Y-m-d H:i:s', (int) $row['seen_at']),
        ], $stmt->fetchAll());
    }

    public function revokeSession(string $username, int $id, string $currentKey): int
    {
        if ($id > 0) {
            $stmt = $this->pdo->prepare(
                "UPDATE `{$this->sessions}` SET revoked_at = NOW()
                 WHERE id = ? AND username = ? AND session_key <> ? AND revoked_at IS NULL"
            );
            $stmt->execute([$id, $username, $currentKey]);
            return $stmt->rowCount();
        }
        $stmt = $this->pdo->prepare(
            "UPDATE `{$this->sessions}` SET revoked_at = NOW()
             WHERE username = ? AND session_key <> ? AND revoked_at IS NULL"
        );
        $stmt->execute([$username, $currentKey]);
        return $stmt->rowCount();
    }

    public function touchPresence(int $farmId, string $clientId, string $name, string $itemType, int $itemId): array
    {
        $farmId = max(1, $farmId);
        if (!preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $clientId)) {
            return [];
        }
        $itemType = in_array($itemType, ['feature', 'animal'], true) ? $itemType : '';
        $itemId = $itemType === '' ? 0 : max(0, $itemId);
        $now = time();
        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$this->presence}` (farm_id, client_id, user_name, item_type, item_id, seen_at)
             VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                user_name = VALUES(user_name), item_type = VALUES(item_type),
                item_id = VALUES(item_id), seen_at = VALUES(seen_at)"
        );
        $stmt->execute([$farmId, $clientId, mb_substr(trim($name), 0, 120) ?: 'Guest', $itemType, $itemId, $now]);
        $clean = $this->pdo->prepare("DELETE FROM `{$this->presence}` WHERE farm_id = ? AND seen_at < ?");
        $clean->execute([$farmId, $now - 300]);
        $list = $this->pdo->prepare(
            "SELECT client_id, user_name, item_type, item_id, seen_at FROM `{$this->presence}`
             WHERE farm_id = ? AND seen_at >= ? ORDER BY seen_at DESC, client_id ASC LIMIT 100"
        );
        $list->execute([$farmId, $now - 30]);
        return array_map(static fn (array $row): array => [
            'client_id' => (string) $row['client_id'],
            'name' => (string) $row['user_name'],
            'item_type' => (string) $row['item_type'],
            'item_id' => (int) $row['item_id'],
        ], $list->fetchAll());
    }

    public function calendarVersion(int $farmId): int
    {
        $raw = $this->metaGet('calendar_version:' . $farmId);
        return $raw !== null ? max(0, (int) $raw) : 0;
    }

    public function rotateCalendarVersion(int $farmId): int
    {
        $next = $this->calendarVersion($farmId) + 1;
        $this->metaSet('calendar_version:' . $farmId, (string) $next);
        return $next;
    }

    public function disableCalendar(int $farmId): void
    {
        $this->metaSet('calendar_version:' . $farmId, '0');
    }

    /** A per-farm counter that changes on every saved farm change. */
    public function changeRevision(): string
    {
        return $this->metaGet('change_rev:' . $this->farmId) ?? '0';
    }

    public function bumpChangeRevision(int $farmId): string
    {
        $key = 'change_rev:' . max(0, $farmId);
        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$this->meta}` (name, value) VALUES (?, '1')
             ON DUPLICATE KEY UPDATE value = CAST(value AS UNSIGNED) + 1, updated_at = CURRENT_TIMESTAMP"
        );
        $stmt->execute([$key]);
        return $this->metaGet($key) ?? '0';
    }

    public function latestHistoryId(): int
    {
        $stmt = $this->pdo->prepare("SELECT COALESCE(MAX(id), 0) FROM `{$this->history}` WHERE farm_id = ?");
        $stmt->execute([$this->farmId]);
        return (int) $stmt->fetchColumn();
    }

    public function photoQuotaBytes(): int
    {
        $photos = $this->settings['photos'] ?? null;
        return is_array($photos) && isset($photos['quota_bytes'])
            ? max(0, (int) $photos['quota_bytes'])
            : 52428800;
    }

    public function storageUsage(): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT data_url, file_path FROM `{$this->photos}` WHERE farm_id = ? AND deleted_at IS NULL"
        );
        $stmt->execute([$this->farmId]);
        $photos = $stmt->fetchAll();
        $count = count($photos);
        $bytes = 0;
        foreach ($photos as $photo) {
            $path = trim((string) ($photo['file_path'] ?? '')) ?: trim((string) ($photo['data_url'] ?? ''));
            $file = $this->photoFile($path);
            if ($file !== '') {
                $bytes += (int) filesize($file);
            }
        }
        return [
            'photos' => [
                'count' => $count,
                'bytes' => $bytes,
                'quota_bytes' => $this->photoQuotaBytes(),
            ],
        ];
    }

    /* -------------------------------- seed -------------------------------- */

    private const DEMO_PHOTO_PASTURE = '/9j/4AAQSkZJRgABAQEAYABgAAD//gA7Q1JFQVRPUjogZ2QtanBlZyB2MS4wICh1c2luZyBJSkcgSlBFRyB2ODApLCBxdWFsaXR5ID0gNTAK/9sAQwAQCwwODAoQDg0OEhEQExgoGhgWFhgxIyUdKDozPTw5Mzg3QEhcTkBEV0U3OFBtUVdfYmdoZz5NcXlwZHhcZWdj/9sAQwEREhIYFRgvGhovY0I4QmNjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2Nj/8AAEQgAoADwAwEiAAIRAQMRAf/EAB8AAAEFAQEBAQEBAAAAAAAAAAABAgMEBQYHCAkKC//EALUQAAIBAwMCBAMFBQQEAAABfQECAwAEEQUSITFBBhNRYQcicRQygZGhCCNCscEVUtHwJDNicoIJChYXGBkaJSYnKCkqNDU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6g4SFhoeIiYqSk5SVlpeYmZqio6Slpqeoqaqys7S1tre4ubrCw8TFxsfIycrS09TV1tfY2drh4uPk5ebn6Onq8fLz9PX29/j5+v/EAB8BAAMBAQEBAQEBAQEAAAAAAAABAgMEBQYHCAkKC//EALURAAIBAgQEAwQHBQQEAAECdwABAgMRBAUhMQYSQVEHYXETIjKBCBRCkaGxwQkjM1LwFWJy0QoWJDThJfEXGBkaJicoKSo1Njc4OTpDREVGR0hJSlNUVVZXWFlaY2RlZmdoaWpzdHV2d3h5eoKDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uLj5OXm5+jp6vLz9PX29/j5+v/aAAwDAQACEQMRAD8A1qKKK6zkCiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAp8UTythBn1PpTACTgDJNa0MYijCDn1PrWFet7Jabs1pU+dldbFMfM7E+3FMlsSATG272NXqK89Ymone50ulBq1jGIIOCMEUVdvohgSjr0PH61Sr06VRVI8yOSceV2CiiitCAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKAHRELKhPQMCa16xq0LW4DqEdvnHc964sXTckpLodFCSTsyzRRSEhRliAPU15x1kN6QLZge5AFZtT3U/nPhSdg6e/vUFevh6bhCzOGrJSloFFFFbmQUUUUAFFFFABRRRQAUUUUAFFFFABRRRQAUUUUAFFFFABRRRQAUUUUAFFFFABRRRQBKtzMowJD+PNNeV5PvsT7dqZRUqEU7pFczelwoooqiQooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKY8scf33VeM4J5rHe5eTO+UkHqM8flUaHO7nPNczxHZF8jtc1mvoFGQxb2AqNtRUH5YyR7nFZ9FZuvNisXG1GTPyooHvzTWv5iMAKvuBVNzjb9adUe1n3K5dLk/2y4/56foKPtlx/z0/QVBRS55dxWJ/tlx/z0/QU9b+ZRg7W9yKpoc7vrTqPaS7jas7FsahLkZVMfjUi6iM/NGQPY5qhTXONv1qlWmuoKN3Y1lvoGzksv1H+FSpNFJjY6knoM8/lWNRVrES6k2N2isVJZI/uOy85wDxUttfSJv3/ALzLE8nkVqsRF7hy6XNWiq0V7FJwTsP+10/OpmljQAvIihuhLAZrVSTV0yR9FZ91qEJEZikY7XBYAEZHemvq6A/JCzD/AGjj/Gp9pHuVbS5pUVjnV58nCRgdsg/41EdSuiSRIB7BRxSdaIrG7RXPNd3DdZn654OKb9pn/wCe8n/fZqfbrsNxs7HR0Vzn2mf/AJ7yf99mgXM//PeT/vs0e3XYFG7sdHRXPpfXKDAmY/73P86eupXSsCXDD0KjH6U/bRFY3aKx11eYMN8aFfQZBp9vqap5nnK53MWXBzgelP2sR8ulyttX+6Pypiqpzkd6dub+5+tNViM5U9e1cBslKz1HeWvpR5a+lG//AGW/Kjf/ALLflQL3+41kAxjI5p2z/ab86azA4yCOe4p3mL60FPnsg2f7TfnV/S9NN47M8jrEvBI6k+1UPMX1rT0fU4rYvFM2I2OQcdDTQR5r6mjNoto8ZWJWibqGBJ/Q1Jp+i28CK8+J5cc7vuj6D/H9KlbULNdubqL5jjhwf5dKvgYGK0SRo0hERI0CRqqKOgUYArkvEHiGNb17e3tIJjHlJJJkJOfReQRjnn/9Z6+uf1fwtBqF19ohm+zO3MgCbgx9eowfX1/mwMe3xf2TXNopDxf6+I5O3OcMp7rx06jHfrUWXHYH6GumgtLLw/pMgwrkj52brK2OB9Pbt+Zrk2kZu+B7VDXYynZdCQyFeq/rTRLgHA6nNRUGlYSkrPQeXY/xUzFFFMm67CikxQKKBtqy0DBowaKKBXj2FNJSmkoQ5ctwpRSUooYR5biUUZNGTQK0e4UGjNKaBpKz1LVNUEZz3NOoqSbhRRRQIawJxjsadRRQO4UhAPUA0tFADFQc5A61qWOs3FoqxsBLEowFPBA9jWdUckoXIXrQvIfM73OlHiS1VAZYpVfuq4P9RUE/ihBkW9sx+XhpDjB+gzkfjXNkknJ60lXdj9oyze39xfSB7h84ztUDAX6VWzRRQTzS7hmlzSUUrD52Gfajj0ooosHMxeKTiiiiwc7DijiiigObyF4pOPWiiiwOV90HHrS/jSUUApJdAxRiiigLrsGKUikooC8bbFuiiipJCiiigAooooAKKKjlk2/KOtACSyY+Vevc1DRRVAFFFFMAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigD/9k=';
    private const DEMO_PHOTO_ORCHARD = '/9j/4AAQSkZJRgABAQEAYABgAAD//gA7Q1JFQVRPUjogZ2QtanBlZyB2MS4wICh1c2luZyBJSkcgSlBFRyB2ODApLCBxdWFsaXR5ID0gNTAK/9sAQwAQCwwODAoQDg0OEhEQExgoGhgWFhgxIyUdKDozPTw5Mzg3QEhcTkBEV0U3OFBtUVdfYmdoZz5NcXlwZHhcZWdj/9sAQwEREhIYFRgvGhovY0I4QmNjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2Nj/8AAEQgAoADwAwEiAAIRAQMRAf/EAB8AAAEFAQEBAQEBAAAAAAAAAAABAgMEBQYHCAkKC//EALUQAAIBAwMCBAMFBQQEAAABfQECAwAEEQUSITFBBhNRYQcicRQygZGhCCNCscEVUtHwJDNicoIJChYXGBkaJSYnKCkqNDU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6g4SFhoeIiYqSk5SVlpeYmZqio6Slpqeoqaqys7S1tre4ubrCw8TFxsfIycrS09TV1tfY2drh4uPk5ebn6Onq8fLz9PX29/j5+v/EAB8BAAMBAQEBAQEBAQEAAAAAAAABAgMEBQYHCAkKC//EALURAAIBAgQEAwQHBQQEAAECdwABAgMRBAUhMQYSQVEHYXETIjKBCBRCkaGxwQkjM1LwFWJy0QoWJDThJfEXGBkaJicoKSo1Njc4OTpDREVGR0hJSlNUVVZXWFlaY2RlZmdoaWpzdHV2d3h5eoKDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uLj5OXm5+jp6vLz9PX29/j5+v/aAAwDAQACEQMRAD8A6Ciiiug5wooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAopssiQxtJIwVVGSTXN6hqMl25CkpD0CZ6+5qJzUQNmbVbSLI83ew7IM5/HpUS65algCsoBPUqOP1rnqkCAfe61g60gScnZI6m3u4LnPkyhiO3Q/kamrkx8pBXgjkEcEVq2GpnKxXJGMYDn+v+NXCsnoxXNeiiq97eR2cO9+WP3VHVjWzdtWMmd1jUs7BVHUk4FUZNZtExtZ5M/3V6fnisK5uZbqQvK5PPA7D6CogCTgVhKs+grnQx61aO2G8xBjqy/4Zq9FNHOgeJw6+oNcoFUHHU1JE7QuHiYow7jipVd9RtOO6OqoqjYagLr5JAFl9B0Ye1Xq6YyUldAFRT3ENsu6aQIO2ep/CqeqakLVTFEQZiP++f8A69c+7tIxZ2LMepJyaznV5dEK5vvrdorEASOPULwfzNSRavaS4y5jJOMOP6jiucVd30p6qvYZrL20hpNq9tDrVIZQykEEZBHelrmrW6ltWzEeO6n7p/Ct60ukuot6cEfeXuDW0KikK5PRRWHqmqlmMNq5Cg/NIp6/T2/z9alJRV2M1J762t22yyhW9BkkflVT+3LX/nnN+Q/xrn6eq8ZbpXO6zErt2R00Go2s7BUlAYj7rDH4fWrVckFXHAFXrLUZLbCPl4s9CeQPb/CqjW7htozfopsciyoHRgyt0Ip1dAwooooAxNeum3rbI3ygbnwep7A/z/Gserusf8hOb/gP/oIqlXHN3kyWPiHJNOZcnNMRtp56VLWTNKVWVKXNEKKKCcDJoM276m/pMpksgDn5CVyT17/1rE1O6a5u3O7MaEqgByMev41raEd1nIf+mh/kK56uibfIkMKljGFz61FUkbdjWDEKE59qdRRSNKlWdVpyYoJUgqSCOQR2rpGuQll9pYADZvwT7dM1zLMFFbV3/wAi+v8A1zj/AKVvSbSZCMGWR5pGkkYszHJJptFFZCJtvy4oVcUI2R70tTY0jVnGDgnowqzp8pivYiM/MdpGcdeKrVJbNi8gHfzF/nVR3RmbWr3TW1piNtsjnaCDyB3P+fWuara8Rf8ALv8A8C/pWLWtV3kDFUZYCpWGarmTaeOTTTK5bO41la5vSjOMlOOhbUYFFRRzg8PwfWpevSptYzqczk3LdmpokpEkkXOCN3Xp/nP6VsVhaI2b5wO0Z/mK3a7KPwkoKKj+0Q/89Y/++hR9oh/56x/99CtOZDMvXrVmC3K8hRtbnoM8fzrEHWuuaaBlKtJGQRggsOawNQsFicvbOrxHnaGBK+3vXPVit0CfK0yiaVXK02isEiqtR1ZuTRJvJ6cUgDyyKi8sxwB70iIzsFUZJrc0u1gtVEsssZmI/vD5f/r1UIXZU5xlCKjGzRfs4Ps1rHDnJUcn36msDV7Vre7Z+qSkspz37/zroftEP/PWP/voVFcfZbmExSyRlT/tDIPqK6ZpSjZMzscsKD1qa6tWt3I3K6Z4dSDn/CoK5bWZo6z9n7Ow8SEdeaUuetR1LBA877UwB3LHAFK1wpTjFNSje5JZWzXl0sfbqxzjArqJYxLE8bZAdSpx71Vso7Wzh2JLGWP3mLDLGrH2iH/nrH/30K66aUVqZpHKXEL28zRSY3KecUwYxXRajb217HkTRrKo+Vtw/I+1c/LE8TbXGD7HI/MVzzhZmlKq6MuZK4zODkU8SHuKZRUGSa5rtDy5ArS0O1Z5zcn7iZA56nH+BqrZWRuJAZXWOLuSwBP0FbF9cR2mmP8AZJERkAChSD3Fa0o21ZrUcak7xVkM16SEWex5AJAwZUB5Pbp6YzXNM5PsKRmLMWYksTkk9TSUSfM7m0aajqFFFFSahTlkZRgHj0ptFAmk9GdB4ekh2SL5gEzMPkJ6gDt+tbVcLXTaLemWzJuZgWV9o3EA4wK3pzWxzTp8uqKVFFFcZIUUUUARzIpjclRnBOcVVtFDykMMgDNXJv8AUv8A7pqpZf64/wC7TLik4tl0KFGFAH0ooopEBRRRQAVWvEVYwVUA5xwKs1Xvf9SP96hFRV2riWiK0ZZlBOcc1ZAwMCq9l/qT/vVYoYSSTdgooooJCggEYIBHvRRQBRuwElAUAAjPFWoY0EaHaMkA5qte/wCuH+7VuH/Up/uimXJLlTHUUUUiCC6/h/Gq9WLr+H8ar0HbS+BASAMkgD3pvmx/31/Om3P+ob8P51Qq0rjlKxpKyt91gfoaWq1l/H+FWalqzKTuia2/1h+lWarW3+sP0qzSOSt8QUUUUGQUUUUANm/1L/7pqpZf64/7tW5v9S/+6aqWX+uP+7T6GkfhZdooopGYUUUUAFV73/Uj/eqxVe9/1I/3qEVD4kFl/qT/AL1WKr2X+pP+9VihhP4mFFFFBIUUUUAUr3/XD/dq3D/qU/3RVS9/1w/3atw/6lP90UzSXwodRRRSMyC6/h/Gq9XyobqAfrSbE/uL+VBvCqoxtYzbn/UN+H86oV0BijIwUUj3FZ/lp9qxsXG/GMe9XF2K5+chsv4/wqzVxYYl+7Gg+iinbE/uL+VS3diVZJbFe2/1h+lWaQKo6KB9BS0jKcuZ3CiiiggKKKKAGyAtGwHUggVXtYZI5CXXAxjrVqigpSaVgooooJCiiigAqG6jaSMBBk5zU1FA07O5DaxtHGQ4wc5qaiigG7u4UUUUCCiiigCrdQySSAouRjHWrEYKxqD1AANOooKcm1YKKKKCQooooAKp+RJ9p37fl35zkdM1cooKjJoKKKKCQooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooAKKKKACiiigAooooA//2Q==';

    public function seedIfEmpty(): void
    {
        // The flag stops the example data from coming back after a user clears the map.
        if ($this->metaGet('demo_seeded') !== null) {
            return;
        }
        $count = (int) $this->pdo->query("SELECT COUNT(*) FROM `{$this->features}`")->fetchColumn();
        if ($count > 0) {
            $this->metaSet('demo_seeded', '1');
            return;
        }

        $areas = [
            [
                'name' => 'North Pasture', 'category' => 'pasture', 'crop_type' => '', 'fence_type' => '',
                'notes' => 'Main grazing block. Rotate cattle every 10 days.',
                'points' => [[-37.6505, 144.7510], [-37.6500, 144.7565], [-37.6530, 144.7580], [-37.6538, 144.7535]],
                // One gate on the road side of the block, where the stock come in.
                'gates' => [['at' => 0.12, 'width' => 3.6, 'swing' => 'in', 'hinge' => 'left']],
            ],
            [
                'name' => 'South Pasture', 'category' => 'pasture', 'crop_type' => '', 'fence_type' => '',
                'notes' => 'River flat. Good regrowth after rain.',
                'points' => [[-37.6560, 144.7505], [-37.6555, 144.7585], [-37.6590, 144.7590], [-37.6595, 144.7515]],
            ],
            [
                'name' => 'Creek Paddock', 'category' => 'pasture', 'crop_type' => '', 'fence_type' => '',
                'notes' => 'Sheep and goats. Shade along the creek.',
                'points' => [[-37.6525, 144.7600], [-37.6523, 144.7650], [-37.6560, 144.7660], [-37.6568, 144.7608]],
            ],
            [
                'name' => 'Home Crop Block', 'category' => 'crop', 'crop_type' => 'Oats', 'fence_type' => '',
                'notes' => 'Oats for hay. Sown in April.',
                'points' => [[-37.6560, 144.7455], [-37.6555, 144.7495], [-37.6585, 144.7498], [-37.6590, 144.7460]],
            ],
            [
                'name' => 'House Vegetable Garden', 'category' => 'garden', 'crop_type' => 'Vegetables', 'fence_type' => '',
                'notes' => 'Raised beds beside the house. Small patch for salad and herbs.',
                'points' => [[-37.65430, 144.74950], [-37.65426, 144.75000], [-37.65452, 144.75003], [-37.65456, 144.74953]],
            ],
            [
                'name' => 'Farmhouse', 'category' => 'building', 'crop_type' => '', 'fence_type' => '',
                'notes' => 'Main house and office.',
                'points' => [[-37.65395, 144.74920], [-37.65393, 144.74940], [-37.65410, 144.74942], [-37.65412, 144.74922]],
            ],
            [
                'name' => 'Homestead Driveway', 'category' => 'road', 'crop_type' => '', 'fence_type' => '',
                'notes' => 'Gravel drive from the main gate.',
                'points' => [[-37.65416, 144.74795], [-37.65410, 144.74795], [-37.65434, 144.74912], [-37.65440, 144.74912]],
            ],
        ];

        foreach ($areas as $area) {
            $points = $area['points'];
            $category = $area['category'];
            $color = self::CATEGORY_COLORS[$category];
            $areaGates = $this->gatesField(['gates' => $area['gates'] ?? []], null);
            $this->insertFeature([
                'name' => $area['name'],
                'category' => $category,
                'geometry_type' => 'polygon',
                'crop_type' => $area['crop_type'],
                'fence_type' => '',
                'color' => $color,
                'notes' => $area['notes'],
                'points' => $points,
                'gates' => json_encode($areaGates, JSON_UNESCAPED_SLASHES),
                'area_sqm' => polygon_area_sqm($points),
                'length_m' => 0.0,
                'svg' => build_feature_svg($area['name'], $category, $color, $points, false, $area['crop_type'], '', $areaGates),
            ]);
        }

        $assets = [
            [
                'name' => 'East Orchard', 'category' => 'garden', 'crop_type' => 'Apples',
                'asset_type' => '', 'irrigation_type' => 'Drip', 'water_supply_type' => '',
                'notes' => 'Apple and pear rows. Drip line on a timer.',
                'points' => [[-37.6572, 144.7420], [-37.6570, 144.7450], [-37.6593, 144.7452], [-37.6595, 144.7422]],
            ],
            [
                'name' => 'Stock Trough', 'category' => 'water', 'crop_type' => '',
                'asset_type' => 'Trough', 'irrigation_type' => '', 'water_supply_type' => 'Tank',
                'notes' => 'Concrete trough beside the laneway. Float valve.',
                'points' => [[-37.65260, 144.75585], [-37.65260, 144.75600], [-37.65270, 144.75600], [-37.65270, 144.75585]],
            ],
            [
                'name' => 'Farm Dam', 'category' => 'water', 'crop_type' => '',
                'asset_type' => 'Dam', 'irrigation_type' => '', 'water_supply_type' => 'Dam',
                'notes' => 'Main water storage. Check the pump and fence after rain.',
                'points' => [[-37.6576, 144.7620], [-37.6572, 144.7648], [-37.6590, 144.7652], [-37.6594, 144.7624]],
            ],
            [
                'name' => 'Machinery Shed', 'category' => 'structure', 'crop_type' => '',
                'asset_type' => 'Shed', 'irrigation_type' => '', 'water_supply_type' => '',
                'notes' => 'Tractor and implement storage.',
                'points' => [[-37.65420, 144.74965], [-37.65418, 144.74995], [-37.65438, 144.74998], [-37.65440, 144.74968]],
            ],
            [
                'name' => 'Pivot Irrigator', 'category' => 'irrigator', 'crop_type' => 'Oats',
                'asset_type' => 'Pivot', 'irrigation_type' => 'Pivot', 'water_supply_type' => 'Dam',
                'notes' => 'Centre pivot on the home crop block.',
                'points' => [[-37.6562, 144.7462], [-37.6560, 144.7490], [-37.6581, 144.7492], [-37.6582, 144.7464]],
            ],
        ];

        foreach ($assets as $asset) {
            $points = $asset['points'];
            $category = $asset['category'];
            $color = self::CATEGORY_COLORS[$category];
            $this->insertFeature([
                'name' => $asset['name'],
                'category' => $category,
                'geometry_type' => 'polygon',
                'crop_type' => $asset['crop_type'],
                'fence_type' => '',
                'asset_type' => $asset['asset_type'],
                'irrigation_type' => $asset['irrigation_type'],
                'water_supply_type' => $asset['water_supply_type'],
                'color' => $color,
                'notes' => $asset['notes'],
                'points' => $points,
                'gates' => '[]',
                'area_sqm' => polygon_area_sqm($points),
                'length_m' => 0.0,
                'svg' => build_feature_svg($asset['name'], $category, $color, $points, false, $asset['crop_type'], ''),
            ]);
        }

        $fences = [
            [
                'name' => 'North Boundary Fence', 'fence_type' => 'Post and rail',
                'notes' => 'Timber fence along the road reserve.',
                'points' => [[-37.6505, 144.7510], [-37.6500, 144.7565], [-37.6530, 144.7580]],
            ],
            [
                'name' => 'Garden Mesh Fence', 'fence_type' => 'Mesh',
                'notes' => 'Wire mesh around the vegetable garden.',
                'points' => [[-37.65428, 144.74948], [-37.65424, 144.75002], [-37.65454, 144.75005], [-37.65458, 144.74951]],
            ],
        ];

        foreach ($fences as $fence) {
            $points = $fence['points'];
            $color = self::CATEGORY_COLORS['fence'];
            $this->insertFeature([
                'name' => $fence['name'],
                'category' => 'fence',
                'geometry_type' => 'line',
                'crop_type' => '',
                'fence_type' => $fence['fence_type'],
                'color' => $color,
                'notes' => $fence['notes'],
                'points' => $points,
                'area_sqm' => 0.0,
                'length_m' => polyline_length_m($points),
                'svg' => build_feature_svg($fence['name'], 'fence', $color, $points, true, '', $fence['fence_type']),
            ]);
        }

        $featureRows = $this->features();
        $byName = [];
        foreach ($featureRows as $row) {
            $byName[$row['name']] = $row;
        }

        $animals = [
            ['982000012345671', 'Daisy', 'Cattle', 'female', '2019-08-12', 542, 'healthy', 'Routine check clear.', 'North Pasture'],
            ['982000012345672', 'Bella', 'Cattle', 'female', '2020-03-04', 498, 'watch', 'Slight limp on left rear. Check in 3 days.', 'North Pasture'],
            ['982000012345673', 'Storm', 'Cattle', 'male', '2018-11-21', 631, 'healthy', '', 'South Pasture'],
            ['982000012345674', 'Clover', 'Cattle', 'female', '2021-09-02', 455, 'treatment', 'Foot rot treatment started. Isolate from herd.', 'South Pasture'],
            ['982000012345675', 'Pip', 'Sheep', 'female', '2022-01-15', 68, 'healthy', '', 'Creek Paddock'],
            ['982000012345676', 'Moss', 'Sheep', 'female', '2022-01-15', 71, 'healthy', '', 'Creek Paddock'],
            ['982000012345677', 'Fern', 'Sheep', 'female', '2021-10-30', 65, 'sick', 'Low appetite since Tuesday. Vet booked.', 'Creek Paddock'],
            ['982000012345678', 'Rusty', 'Cattle', 'male', '2017-06-10', 702, 'healthy', 'Lead animal.', 'South Pasture'],
            ['982000012345679', 'Juniper', 'Goat', 'female', '2023-02-18', 48, 'healthy', 'Escaped twice this month.', 'Creek Paddock'],
            ['982000012345680', 'Ash', 'Cattle', 'male', '2022-07-07', 388, 'watch', 'Growing well. Watch weight.', 'North Pasture'],
        ];

        $groupCounts = [];
        foreach ($animals as $row) {
            $area = $byName[$row[8]] ?? null;
            if (!$area) {
                continue;
            }
            $areaPoints = $area['points'];
            $index = $groupCounts[$area['id']] ?? 0;
            $groupTotal = count(array_filter($animals, static fn (array $item): bool => $item[8] === $row[8]));
            [$lat, $lng] = spread_position(polygon_centroid($areaPoints), $index, $groupTotal);
            $groupCounts[$area['id']] = $index + 1;

            $this->insertAnimal([
                'eid' => $row[0],
                'name' => $row[1],
                'species' => $row[2],
                'sex' => $row[3],
                'dob' => $row[4],
                'weight_kg' => $row[5],
                'health' => $row[6],
                'health_notes' => $row[7],
                'area_id' => $area['id'],
                'lat' => $lat,
                'lng' => $lng,
            ]);
        }

        $today = new DateTimeImmutable('today');
        $day = static fn (int $offset): string => $today->modify(($offset >= 0 ? '+' : '') . $offset . ' days')->format('Y-m-d');

        $this->updateFarm($this->farmId, [
            'timezone' => 'Australia/Melbourne',
            'saved_views' => [
                ['id' => 'farm', 'name' => 'Whole farm', 'lat' => -37.6545, 'lng' => 144.7545, 'zoom' => 16],
                ['id' => 'north', 'name' => 'North Pasture', 'lat' => -37.6518, 'lng' => 144.7545, 'zoom' => 17],
                ['id' => 'crop', 'name' => 'Crop and garden', 'lat' => -37.6568, 'lng' => 144.7475, 'zoom' => 17],
            ],
        ]);

        $records = [
            ['North Pasture', ['kind' => 'grazing', 'record_date' => $day(-12), 'note' => 'Cattle grazed for 8 days. Move to South Pasture next.']],
            ['North Pasture', ['kind' => 'fertiliser', 'record_date' => $day(-8), 'note' => 'Super spread before rain.', 'product' => 'Superphosphate', 'rate' => '150 kg/ha', 'reentry_until' => $day(0), 'harvest_withhold_until' => $day(-1)]],
            ['North Pasture', ['kind' => 'spray', 'record_date' => $day(-5), 'note' => 'Spot spray thistles along the fence.', 'product' => 'Glyphosate', 'rate' => '2 L/ha', 'reentry_until' => $day(0), 'harvest_withhold_until' => $day(4)]],
            ['North Pasture', ['kind' => 'issue', 'record_date' => $day(-2), 'note' => 'Thistles spreading near the road gate.', 'issue_type' => 'Weed', 'severity' => 'high', 'issue_status' => 'open']],
            ['South Pasture', ['kind' => 'grazing', 'record_date' => $day(-6), 'note' => 'Dry cows grazing the river flat.']],
            ['South Pasture', ['kind' => 'maintenance', 'record_date' => $day(-15), 'note' => 'Replaced two broken posts at the river gate.']],
            ['Creek Paddock', ['kind' => 'grazing', 'record_date' => $day(-4), 'note' => 'Sheep and goats moved in for shade.']],
            ['Creek Paddock', ['kind' => 'water', 'record_date' => $day(-3), 'note' => 'Checked trough flow and cleared the inlet.']],
            ['Creek Paddock', ['kind' => 'issue', 'record_date' => $day(-20), 'note' => 'Loose wire on the creek fence.', 'issue_type' => 'Fence damage', 'severity' => 'low', 'issue_status' => 'resolved']],
            ['Home Crop Block', ['kind' => 'crop', 'record_date' => $day(-60), 'note' => 'Oats sown for hay.']],
            ['Home Crop Block', ['kind' => 'fertiliser', 'record_date' => $day(-50), 'note' => 'Urea applied before sowing rain.', 'product' => 'Urea', 'rate' => '100 kg/ha', 'reentry_until' => $day(-49), 'harvest_withhold_until' => $day(-49)]],
            ['Home Crop Block', ['kind' => 'irrigation', 'record_date' => $day(-7), 'note' => 'Pivot ran for 6 hours.']],
            ['Home Crop Block', ['kind' => 'harvest', 'record_date' => $day(-1), 'note' => 'Oat hay baled from the home block.', 'yield_amount' => 12.5, 'yield_unit' => 't']],
            ['Home Crop Block', ['kind' => 'issue', 'record_date' => $day(-3), 'note' => 'Caterpillars on the crop edge. Monitoring.', 'issue_type' => 'Pest', 'severity' => 'medium', 'issue_status' => 'in_progress']],
            ['House Vegetable Garden', ['kind' => 'crop', 'record_date' => $day(-30), 'note' => 'Planted salad greens and herbs.']],
            ['House Vegetable Garden', ['kind' => 'irrigation', 'record_date' => $day(-2), 'note' => 'Hand watered the raised beds.']],
            ['East Orchard', ['kind' => 'crop', 'record_date' => $day(-25), 'note' => 'Mulched the apple and pear rows.']],
            ['East Orchard', ['kind' => 'harvest', 'record_date' => $day(-10), 'note' => 'First apple pick.', 'yield_amount' => 850, 'yield_unit' => 'kg']],
        ];
        foreach ($records as [$featureName, $record]) {
            $feature = $byName[$featureName] ?? null;
            if ($feature === null) {
                continue;
            }
            $record['feature_id'] = (int) $feature['id'];
            $this->createRecord($record);
        }

        $this->createTreatmentRule([
            'species' => 'Cattle', 'medicine' => 'Oxytetracycline',
            'meat_days' => 28, 'milk_days' => 7, 'dose_days' => 1,
            'note' => 'Standard cattle treatment rule.',
        ]);
        $this->createTreatmentRule([
            'species' => 'Sheep', 'medicine' => 'Trimethoprim',
            'meat_days' => 10, 'milk_days' => 0, 'dose_days' => 1,
            'note' => 'Standard sheep treatment rule.',
        ]);

        $animalByName = [];
        foreach ($this->livestock() as $animalRow) {
            $animalByName[(string) $animalRow['name']] = $animalRow;
        }
        $animalRecords = [
            ['Daisy', ['kind' => 'weight', 'record_date' => $day(-7), 'weight_kg' => 548, 'note' => 'Routine weigh-in.']],
            ['Daisy', ['kind' => 'treatment', 'record_date' => $day(-3), 'medicine' => 'Oxytetracycline', 'dose' => '20 mL', 'note' => 'Mild eye infection.']],
            ['Bella', ['kind' => 'weight', 'record_date' => $day(-7), 'weight_kg' => 494, 'note' => 'Slight weight drop.']],
            ['Bella', ['kind' => 'treatment', 'record_date' => $day(-3), 'medicine' => 'Oxytetracycline', 'dose' => '18 mL', 'note' => 'Left rear leg check.']],
            ['Clover', ['kind' => 'treatment', 'record_date' => $day(-2), 'medicine' => 'Oxytetracycline', 'dose' => '18 mL', 'note' => 'Foot rot treatment started.']],
            ['Fern', ['kind' => 'treatment', 'record_date' => $day(-2), 'medicine' => 'Trimethoprim', 'dose' => '15 mL', 'note' => 'Low appetite. Vet booked.']],
            ['Storm', ['kind' => 'weight', 'record_date' => $day(-5), 'weight_kg' => 636, 'note' => 'Lead animal weigh-in.']],
            ['Pip', ['kind' => 'weight', 'record_date' => $day(-5), 'weight_kg' => 69, 'note' => 'Sheep weigh-in.']],
        ];
        foreach ($animalRecords as [$animalName, $record]) {
            $animal = $animalByName[$animalName] ?? null;
            if ($animal === null) {
                continue;
            }
            $record['animal_id'] = (int) $animal['id'];
            $this->createAnimalRecord($record);
        }

        $reminders = [
            ['Move cattle to South Pasture', 'other', $day(2), 10, 'Check the gate and water before the move.', 'feature', 'North Pasture', 'Sam', false],
            ['Check Bella limp', 'vet', $day(1), null, 'Watch her walk and call the vet if it is worse.', 'animal', 'Bella', 'Sam', false],
            ['Spray weeds along north fence', 'maintenance', $day(5), null, 'Use the spot sprayer on the thistles.', 'feature', 'North Pasture', '', false],
            ['Drench sheep', 'drench', $day(-2), 90, 'Check weights before dosing.', 'feature', 'Creek Paddock', 'Alex', false],
            ['Harvest oats', 'harvest', $day(7), null, 'Book the baler and check the weather.', 'feature', 'Home Crop Block', '', false],
            ['Service pivot irrigator', 'maintenance', $day(14), 180, 'Check the joints and end gun.', 'feature', 'Pivot Irrigator', '', false],
        ];
        foreach ($reminders as [$title, $kind, $due, $repeat, $note, $entityType, $entityName, $assignee, $done]) {
            $entity = $entityType === 'feature' ? ($byName[$entityName] ?? null) : ($animalByName[$entityName] ?? null);
            if ($entity === null) {
                continue;
            }
            $this->createReminder([
                'title' => $title, 'kind' => $kind, 'due_on' => $due,
                'repeat_days' => $repeat, 'note' => $note,
                'entity_type' => $entityType, 'entity_id' => (int) $entity['id'],
                'assignee' => $assignee, 'done' => $done,
            ]);
        }

        $rain = [
            [$day(-1), 12.4, null, 'Steady overnight rain.'],
            [$day(-3), 5.2, 'South Pasture', 'Shower over the river flat.'],
            [$day(-8), 18.6, null, 'Heavy storm. Check the dam.'],
            [$day(-15), 3.0, 'North Pasture', 'Light shower.'],
            [$day(-22), 24.1, null, 'Main rain for the month.'],
        ];
        foreach ($rain as [$rainDate, $amount, $areaName, $note]) {
            $area = $areaName !== null ? ($byName[$areaName] ?? null) : null;
            $this->createRainfall([
                'rain_date' => $rainDate, 'amount_mm' => $amount,
                'area_id' => $area !== null ? (int) $area['id'] : null, 'note' => $note,
            ]);
        }

        $this->seedDemoExtras($byName, $animalByName, $day);

        $this->metaSet('demo_seeded', '1');
    }

    /** Add photo, share, backup, API, webhook and alert examples to the example farm. */
    private function seedDemoExtras(array $byName, array $animalByName, callable $day): void
    {
        $orchard = $byName['East Orchard'] ?? null;
        if ($orchard !== null) {
            $this->seedDemoPhoto(
                'feature',
                (int) $orchard['id'],
                'Apple rows in the orchard.',
                self::DEMO_PHOTO_ORCHARD,
                $day(-2) . ' 10:15:00',
                -37.6582,
                144.7436
            );
        }
        $daisy = $animalByName['Daisy'] ?? null;
        if ($daisy !== null) {
            $this->seedDemoPhoto(
                'animal',
                (int) $daisy['id'],
                'Daisy in North Pasture.',
                self::DEMO_PHOTO_PASTURE,
                $day(-1) . ' 08:40:00',
                -37.6529,
                144.7538
            );
        }

        // The example links and token never expire, so the showcase stays valid.
        $this->createShareLink(
            $this->farmId,
            'Whole farm view (example)',
            'Whole farm',
            0,
            'Demo data',
            ['layers' => ['pasture', 'crop', 'garden']]
        );
        $this->createShareLink(
            $this->farmId,
            'Crop and garden (example)',
            'Crop and garden',
            0,
            'Demo data',
            ['layers' => ['crop', 'garden'], 'hide_notes' => true]
        );

        $this->createBackupSnapshot('Example snapshot after setup', 'Demo data');

        $this->createApiToken('Weather app (example)', 'Demo data', 'read', null);
        $hook = $this->createWebhook([
            'label' => 'Farm alerts (example)',
            'url' => 'https://alerts.example.test/hooks/agronomy',
        ]);
        $hookStmt = $this->pdo->prepare(
            "UPDATE `{$this->webhooks}` SET last_status = 200, last_called_at = NOW() WHERE id = ? AND farm_id = ?"
        );
        $hookStmt->execute([(int) ($hook['id'] ?? 0), $this->farmId]);

        $this->recordNotificationDelivery('email', 'sent', '', 2);
        $this->recordNotificationDelivery('webhook', 'sent', '', 2);
        $this->metaSet('notify_sent_at:' . $this->farmId, gmdate('c'));
    }

    /** Write one embedded JPEG to the photo folder and link it to a demo item. */
    private function seedDemoPhoto(
        string $entityType,
        int $entityId,
        string $caption,
        string $base64,
        string $takenAt,
        float $lat,
        float $lng
    ): void {
        $binary = base64_decode($base64, true);
        if (!is_string($binary) || $binary === '') {
            return;
        }
        // Keep the small demo image in the row so seeding needs no photo folder.
        $dataUrl = 'data:image/jpeg;base64,' . $base64;
        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$this->photos}` (farm_id, entity_type, entity_id, caption, data_url, thumb_url, file_path, taken_at, lat, lng) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([
            $this->farmId, $entityType, $entityId, $caption, $dataUrl, $dataUrl, '',
            $takenAt, $lat, $lng,
        ]);
        $id = (int) $this->pdo->lastInsertId();
        $this->log('photo', $id, 'photo', 'Added a photo: ' . $caption, null, $entityType, $entityId);
    }

    /* ------------------------------ features ------------------------------ */

    public function features(): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT * FROM `{$this->features}`
             WHERE farm_id = ? AND deleted_at IS NULL
             ORDER BY name COLLATE utf8mb4_unicode_ci"
        );
        $stmt->execute([$this->farmId]);
        $rows = array_map([$this, 'featureOut'], $stmt->fetchAll());
        if ($this->shareLayers !== null && count($this->shareLayers) > 0) {
            $rows = array_values(array_filter(
                $rows,
                fn (array $row): bool => in_array((string) $row['category'], $this->shareLayers ?? [], true),
            ));
        }
        if ($this->shareHideNotes) {
            foreach ($rows as &$row) {
                $row['notes'] = '';
            }
            unset($row);
        }
        return $rows;
    }

    public function feature(int $id, bool $includeDeleted = false): ?array
    {
        $sql = "SELECT * FROM `{$this->features}` WHERE id = ? AND farm_id = ?";
        if (!$includeDeleted) {
            $sql .= ' AND deleted_at IS NULL';
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$id, $this->farmId]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }
        $out = $this->featureOut($row);
        if ($this->shareLayers !== null && count($this->shareLayers) > 0
            && !in_array((string) $out['category'], $this->shareLayers, true)) {
            return null;
        }
        if ($this->shareHideNotes) {
            $out['notes'] = '';
        }
        return $out;
    }

    public function createFeature(array $body): array
    {
        $payload = $this->featurePayload($body);
        $id = $this->insertFeature($payload);
        $this->log('feature', $id, 'create', 'Created ' . ($payload['geometry_type'] === 'line' ? 'fence ' : 'area ') . $payload['name']);
        return $this->feature($id);
    }

    public function divideFeature(int $id, array $pieces, array $body = []): array
    {
        $feature = $this->feature($id);
        if (!$feature) {
            throw new FarmStoreError(404, 'Area or feature not found.');
        }
        if ($feature['geometry_type'] === 'line') {
            throw new FarmStoreError(400, 'A fence cannot be divided into areas.');
        }
        if (count($pieces) < 2 || count($pieces) > 100) {
            throw new FarmStoreError(400, 'Choose between 2 and 100 parts.');
        }

        $batchId = $this->beginHistoryBatch();
        $this->pdo->beginTransaction();
        try {
            $this->lockFarmRow();
            $feature = $this->feature($id);
            if (!$feature) {
                throw new FarmStoreError(404, 'Area or feature not found.');
            }
            $this->assertFeatureUnlocked($id);
            if ($feature['geometry_type'] === 'line') {
                throw new FarmStoreError(400, 'A fence cannot be divided into areas.');
            }
            if (count($pieces) < 2 || count($pieces) > 100) {
                throw new FarmStoreError(400, 'Choose between 2 and 100 parts.');
            }
            $this->assertFresh($feature, $body);
            $created = [];
            $piecePoints = [];
            $pieceArea = 0.0;
            foreach ($pieces as $piece) {
                if (!is_array($piece)) {
                    throw new FarmStoreError(400, 'Each part must be an area.');
                }
                $payload = $this->featurePayload($piece);
                if ($payload['geometry_type'] !== 'polygon') {
                    throw new FarmStoreError(400, 'Each part must be an area.');
                }
                foreach ($payload['points'] as $point) {
                    if (!point_in_polygon((float) $point[0], (float) $point[1], $feature['points'])
                        && point_polygon_distance_m((float) $point[0], (float) $point[1], $feature['points']) > 1.0) {
                        throw new FarmStoreError(400, 'Each part must stay inside the original area.');
                    }
                }
                $piecePoints[] = $payload['points'];
                $pieceArea += $payload['area_sqm'];
                $created[] = $this->feature($this->insertFeature($payload));
            }
            // The parts must cover the original area, with no large gap or overlap.
            $originalArea = (float) $feature['area_sqm'];
            if (abs($pieceArea - $originalArea) > max(1.0, $originalArea * 0.01)) {
                throw new FarmStoreError(400, 'The parts must cover the whole area and not overlap.');
            }
            foreach ($piecePoints as $index => $first) {
                $firstCentre = polygon_centroid($first);
                foreach ($piecePoints as $otherIndex => $second) {
                    if ($otherIndex <= $index) {
                        continue;
                    }
                    if (point_in_polygon((float) $firstCentre[0], (float) $firstCentre[1], $second)
                        || point_in_polygon((float) polygon_centroid($second)[0], (float) polygon_centroid($second)[1], $first)) {
                        throw new FarmStoreError(400, 'The parts must cover the whole area and not overlap.');
                    }
                }
            }
            unset($piecePoints);

            $pieceAreas = array_map(
                static fn (array $piece): array => [
                    'id' => (int) $piece['id'],
                    'name' => $piece['name'],
                    'points' => $piece['points'],
                ],
                $created,
            );
            $stmt = $this->pdo->prepare(
                "SELECT id, lat, lng FROM `{$this->livestock}`
                 WHERE farm_id = ? AND area_id = ? AND deleted_at IS NULL"
            );
            $stmt->execute([$this->farmId, $id]);
            $animals = $stmt->fetchAll();
            $moveStmt = $this->pdo->prepare(
                "UPDATE `{$this->livestock}` SET area_id = ?, version = version + 1
                 WHERE id = ? AND farm_id = ?"
            );
            $moved = 0;
            foreach ($animals as $animal) {
                if ($animal['lat'] === null || $animal['lng'] === null) {
                    continue;
                }
                foreach ($pieceAreas as $piece) {
                    if (!point_in_polygon((float) $animal['lat'], (float) $animal['lng'], $piece['points'])) {
                        continue;
                    }
                    $moveStmt->execute([$piece['id'], $animal['id'], $this->farmId]);
                    $animalRow = $this->animal((int) $animal['id']);
                    $this->log(
                        'animal',
                        (int) $animal['id'],
                        'move',
                        'Moved ' . $this->animalLabel($animalRow) . ' to ' . $piece['name']
                            . ' when dividing ' . $feature['name'] . '.',
                    );
                    $moved += 1;
                    break;
                }
            }

            // A gate stays with the part whose boundary runs nearest it.
            $carry = [];
            foreach ($feature['gates'] ?? [] as $gate) {
                $place = perimeter_point_at($feature['points'], (float) ($gate['at'] ?? 0));
                if (!$place) {
                    continue;
                }
                $best = null;
                foreach ($pieceAreas as $piece) {
                    $at = perimeter_fraction_near($piece['points'], $place['point']);
                    $spot = perimeter_point_at($piece['points'], $at);
                    if (!$spot) {
                        continue;
                    }
                    $distance = polyline_length_m([$place['point'], $spot['point']]);
                    if ($best === null || $distance < $best['distance']) {
                        $best = ['id' => $piece['id'], 'at' => $at, 'distance' => $distance];
                    }
                }
                // A gate with no boundary near it fell on the cut, so it goes.
                if ($best === null || $best['distance'] > (float) $gate['width']) {
                    continue;
                }
                $carry[$best['id']][] = array_merge($this->gateDetails($gate), [
                    'id' => (string) ($gate['id'] ?? ''),
                    'at' => round($best['at'], 5),
                    'width' => $gate['width'],
                    'swing' => $gate['swing'],
                    'hinge' => $gate['hinge'],
                ]);
            }
            foreach ($carry as $pieceId => $list) {
                $this->setGates((int) $pieceId, $list);
            }
            if ($carry) {
                foreach ($created as $index => $part) {
                    $created[$index] = $this->feature((int) $part['id']);
                }
            }

            // Put each monitoring section in the part that holds its centre.
            $sectionStmt = $this->pdo->prepare(
                "SELECT id, lat, lng FROM `{$this->areaSections}` WHERE farm_id = ? AND feature_id = ?"
            );
            $sectionStmt->execute([$this->farmId, $id]);
            $moveSection = $this->pdo->prepare(
                "UPDATE `{$this->areaSections}` SET feature_id = ?, version = version + 1 WHERE id = ? AND farm_id = ?"
            );
            foreach ($sectionStmt->fetchAll() as $sectionRow) {
                $targetId = (int) $created[0]['id'];
                foreach ($created as $piece) {
                    if (point_in_polygon((float) $sectionRow['lat'], (float) $sectionRow['lng'], $piece['points'])) {
                        $targetId = (int) $piece['id'];
                        break;
                    }
                }
                $moveSection->execute([$targetId, (int) $sectionRow['id'], $this->farmId]);
            }

            // Records, soil tests and inputs have no position, so they go to the first part.
            $this->moveAreaExtras($id, (int) $created[0]['id']);
            $this->deleteFeature($id);
            $this->log('feature', $id, 'divide', 'Divided ' . $feature['name'] . ' into ' . count($created) . ' parts.');
            $this->pdo->commit();
            $this->endHistoryBatch();
            return [
                'original_id' => $id,
                'features' => $created,
                'moved_animals' => $moved,
                'unassigned_animals' => count($animals) - $moved,
                'batch_id' => $batchId,
            ];
        } catch (Throwable $error) {
            $this->endHistoryBatch();
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }
    }

    /** Join two or more areas of one type into a new area. The sources move to the bin. */
    public function mergeFeatures(array $ids, array $body): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $ids),
            static fn (int $id): bool => $id > 0,
        )));
        if (count($ids) < 2) {
            throw new FarmStoreError(400, 'Choose two or more areas to merge.');
        }

        $batchId = '';
        $this->pdo->beginTransaction();
        try {
            $this->lockFarmRow();
            $sources = [];
            foreach ($ids as $id) {
                $feature = $this->feature($id);
                if (!$feature) {
                    throw new FarmStoreError(404, 'Area or feature not found.');
                }
                if ($feature['geometry_type'] === 'line') {
                    throw new FarmStoreError(400, 'A fence cannot be merged into an area.');
                }
                $sources[] = $feature;
            }
            $first = $sources[0];
            $versions = is_array($body['versions'] ?? null) ? $body['versions'] : [];
            foreach ($sources as $source) {
                $this->assertFeatureUnlocked((int) $source['id']);
                if ($source['category'] !== $first['category']) {
                    throw new FarmStoreError(400, 'Merge areas of the same type.');
                }
                $expected = $versions[(string) $source['id']] ?? $versions[$source['id']] ?? null;
                if ($expected !== null && is_numeric($expected) && (int) $source['version'] !== (int) $expected) {
                    throw new FarmStoreError(
                        409,
                        'This record changed in another tab or session. Reload it and try again.',
                        'stale_version',
                        ['current' => $source]
                    );
                }
            }

            $gap = is_numeric($body['gap'] ?? null) ? max(0.0, min(5.0, (float) $body['gap'])) : 0.0;
            // Build the outline here. The browser must not choose the new shape.
            $outline = $this->joinAreaPoints($sources, $gap);
            $posted = $body['points'] ?? [];
            if (!is_array($posted) || !$this->sameRing($outline, $posted)) {
                throw new FarmStoreError(400, 'The merged outline does not match these areas.');
            }

            // The gates of the sources move to the nearest place on the new outline.
            $gates = [];
            foreach ($sources as $source) {
                foreach ($source['gates'] ?? [] as $gate) {
                    $place = perimeter_point_at($source['points'], (float) ($gate['at'] ?? 0));
                    if (!$place) {
                        continue;
                    }
                    $at = perimeter_fraction_near($outline, $place['point']);
                    $spot = perimeter_point_at($outline, $at);
                    if (!$spot) {
                        continue;
                    }
                    // A gate goes when the new outline no longer runs through it.
                    if (polyline_length_m([$place['point'], $spot['point']]) > (float) $gate['width']) {
                        continue;
                    }
                    $gates[] = array_merge($this->gateDetails($gate), [
                        'id' => (string) ($gate['id'] ?? ''),
                        'at' => round($at, 5),
                        'width' => $gate['width'],
                        'swing' => $gate['swing'],
                        'hinge' => $gate['hinge'],
                    ]);
                    if (count($gates) >= 20) {
                        break 2;
                    }
                }
            }

            $name = trim((string) ($body['name'] ?? '')) ?: $first['name'];
            $payload = $this->featurePayload([
                'name' => $name,
                'category' => $first['category'],
                'crop_type' => $first['crop_type'],
                'fence_type' => $first['fence_type'],
                'asset_type' => $first['asset_type'] ?? '',
                'irrigation_type' => $first['irrigation_type'] ?? '',
                'water_supply_type' => $first['water_supply_type'] ?? '',
                'color' => $first['color'],
                'notes' => $first['notes'],
                'points' => $outline,
                'gates' => $gates,
            ] + array_intersect_key($first, array_flip(self::GARDEN_FIELDS)));

            $batchId = $this->beginHistoryBatch();
            $newId = $this->insertFeature($payload);
            $moved = 0;
            $move = $this->pdo->prepare(
                "UPDATE `{$this->livestock}` SET area_id = ?, version = version + 1
                 WHERE farm_id = ? AND area_id = ? AND deleted_at IS NULL"
            );
            $bin = $this->pdo->prepare(
                "UPDATE `{$this->features}` SET deleted_at = NOW() WHERE id = ? AND farm_id = ?"
            );
            foreach ($ids as $id) {
                $move->execute([$newId, $this->farmId, $id]);
                $moved += $move->rowCount();
                $this->moveAreaExtras($id, $newId);
                $bin->execute([$id, $this->farmId]);
            }

            $this->log(
                'feature',
                $newId,
                'merge',
                'Merged ' . implode(', ', array_map(
                    static fn (array $source): string => $source['name'],
                    $sources,
                )) . ' into ' . $payload['name'] . '.',
            );
            $this->pdo->commit();
            $this->endHistoryBatch();
            return [
                'feature' => $this->feature($newId),
                'merged_ids' => $ids,
                'moved_animals' => $moved,
                'batch_id' => $batchId,
            ];
        } catch (Throwable $error) {
            if ($batchId !== '') {
                $this->endHistoryBatch();
            }
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }
    }

    /**
     * Join the areas along their shared edges and return one outline.
     * It fails when the areas do not touch, do not form one ring, or overlap.
     */
    private function joinAreaPoints(array $features, float $gapMetres = 0.0): array
    {
        $rings = [];
        foreach ($features as $feature) {
            $ring = [];
            foreach ((array) ($feature['points'] ?? []) as $point) {
                if (!is_array($point) || count($point) < 2) {
                    continue;
                }
                $next = [(float) $point[0], (float) $point[1]];
                if (!is_finite($next[0]) || !is_finite($next[1])) {
                    continue;
                }
                $last = $ring ? $ring[count($ring) - 1] : null;
                if ($last && $this->nearPoint($last, $next)) {
                    continue;
                }
                $ring[] = $next;
            }
            if (count($ring) > 2 && $this->nearPoint($ring[0], $ring[count($ring) - 1])) {
                array_pop($ring);
            }
            if (count($ring) < 3) {
                throw new FarmStoreError(400, 'Each area needs a shape to merge.');
            }
            $rings[] = $ring;
        }

        // Work in metres from the first point so small gaps and edges are easy to measure.
        $lat0 = $rings[0][0][0];
        $lng0 = $rings[0][0][1];
        $perLng = 111320.0 * max(cos(deg2rad($lat0)), 0.01);
        $perLat = 110574.0;
        $toXy = static fn (array $p): array => [($p[1] - $lng0) * $perLng, ($p[0] - $lat0) * $perLat];
        $toLatLng = static fn (array $p): array => [$lat0 + $p[1] / $perLat, $lng0 + $p[0] / $perLng];
        $xy = array_map(static fn (array $ring): array => array_map($toXy, $ring), $rings);
        $nearXy = static fn (array $a, array $b, float $tol = 0.02): bool => hypot($a[0] - $b[0], $a[1] - $b[1]) <= $tol;
        $closestOn = static function (array $point, array $a, array $b): array {
            $dx = $b[0] - $a[0];
            $dy = $b[1] - $a[1];
            $len2 = $dx * $dx + $dy * $dy;
            if ($len2 < 1e-12) {
                return ['point' => [$a[0], $a[1]], 'dist' => hypot($point[0] - $a[0], $point[1] - $a[1])];
            }
            $t = max(0.0, min(1.0, (($point[0] - $a[0]) * $dx + ($point[1] - $a[1]) * $dy) / $len2));
            $q = [$a[0] + $dx * $t, $a[1] + $dy * $t];
            return ['point' => $q, 'dist' => hypot($point[0] - $q[0], $point[1] - $q[1])];
        };
        if ($gapMetres > 0) {
            $targets = [];
            foreach ($xy as $ringIndex => $ring) {
                foreach ($ring as $pointIndex => $point) {
                    $best = null;
                    foreach ($xy as $otherIndex => $other) {
                        if ($otherIndex === $ringIndex) {
                            continue;
                        }
                        $otherCount = count($other);
                        for ($i = 0; $i < $otherCount; $i += 1) {
                            $hit = $closestOn($point, $other[$i], $other[($i + 1) % $otherCount]);
                            if ($hit['dist'] > 0 && $hit['dist'] <= $gapMetres && ($best === null || $hit['dist'] < $best['dist'])) {
                                $best = $hit;
                            }
                        }
                    }
                    $targets[$ringIndex][$pointIndex] = $best['point'] ?? null;
                }
            }
            foreach ($xy as $ringIndex => $ring) {
                foreach ($ring as $pointIndex => $point) {
                    foreach ($xy as $otherIndex => $other) {
                        if ($otherIndex === $ringIndex) {
                            continue;
                        }
                        foreach ($other as $otherPointIndex => $otherPoint) {
                            $dist = hypot($point[0] - $otherPoint[0], $point[1] - $otherPoint[1]);
                            if ($dist > 0.001 && $dist <= $gapMetres) {
                                $mid = [($point[0] + $otherPoint[0]) / 2, ($point[1] + $otherPoint[1]) / 2];
                                $targets[$ringIndex][$pointIndex] = $mid;
                                $targets[$otherIndex][$otherPointIndex] = $mid;
                            }
                        }
                    }
                }
            }
            foreach ($xy as $ringIndex => $ring) {
                foreach ($ring as $pointIndex => $point) {
                    if ($targets[$ringIndex][$pointIndex] !== null) {
                        $xy[$ringIndex][$pointIndex] = $targets[$ringIndex][$pointIndex];
                    }
                }
            }
        }
        $dedupe = static function (array $ring): array {
            $out = [];
            foreach ($ring as $point) {
                $last = $out ? $out[count($out) - 1] : null;
                if ($last && hypot($last[0] - $point[0], $last[1] - $point[1]) <= 0.002) {
                    continue;
                }
                $out[] = $point;
            }
            if (count($out) > 1 && hypot($out[0][0] - $out[count($out) - 1][0], $out[0][1] - $out[count($out) - 1][1]) <= 0.002) {
                array_pop($out);
            }
            return $out;
        };
        $xy = array_map($dedupe, $xy);
        // Split each edge where a corner of another area lies on it.
        $split = [];
        foreach ($xy as $ringIndex => $ring) {
            $out = [];
            $ringCount = count($ring);
            for ($i = 0; $i < $ringCount; $i += 1) {
                $a = $ring[$i];
                $b = $ring[($i + 1) % $ringCount];
                $out[] = $a;
                $hits = [];
                $dx = $b[0] - $a[0];
                $dy = $b[1] - $a[1];
                $len2 = $dx * $dx + $dy * $dy;
                if ($len2 >= 1e-12) {
                    foreach ($xy as $otherIndex => $other) {
                        if ($otherIndex === $ringIndex) {
                            continue;
                        }
                        foreach ($other as $point) {
                            $t = (($point[0] - $a[0]) * $dx + ($point[1] - $a[1]) * $dy) / $len2;
                            if ($t <= 0.02 || $t >= 0.98) {
                                continue;
                            }
                            $dist = hypot($point[0] - ($a[0] + $dx * $t), $point[1] - ($a[1] + $dy * $t));
                            if ($dist <= 0.05) {
                                $hits[] = ['t' => $t, 'point' => [$point[0], $point[1]]];
                            }
                        }
                    }
                }
                usort($hits, static fn (array $x, array $y): int => $x['t'] <=> $y['t']);
                foreach ($hits as $hit) {
                    $last = $out[count($out) - 1];
                    if (hypot($last[0] - $hit['point'][0], $last[1] - $hit['point'][1]) <= 0.001) {
                        continue;
                    }
                    $out[] = $hit['point'];
                }
            }
            $split[] = $out;
        }
        $xy = $split;

        $edges = [];
        foreach ($xy as $index => $ring) {
            $count = count($ring);
            for ($i = 0; $i < $count; $i += 1) {
                $edges[] = [$index, $ring[$i], $ring[($i + 1) % $count]];
            }
        }

        $used = array_fill(0, count($edges), false);
        $kept = [];
        foreach ($edges as $i => [$ringIndex, $start, $end]) {
            if ($used[$i]) {
                continue;
            }
            $matched = false;
            foreach ($edges as $j => [$otherRing, $otherStart, $otherEnd]) {
                if ($used[$j] || $j === $i || $otherRing === $ringIndex) {
                    continue;
                }
                if ($nearXy($start, $otherEnd) && $nearXy($end, $otherStart)) {
                    $used[$i] = true;
                    $used[$j] = true;
                    $matched = true;
                    break;
                }
            }
            if ($matched) {
                continue;
            }
            foreach ($edges as $j => [$otherRing, $otherStart, $otherEnd]) {
                if ($used[$j] || $j === $i || $otherRing === $ringIndex) {
                    continue;
                }
                if ($nearXy($start, $otherStart) && $nearXy($end, $otherEnd)) {
                    throw new FarmStoreError(400, 'These areas overlap. Move a point so they only touch, then merge.');
                }
            }
            $kept[] = [$start, $end];
        }

        if (!$kept || count($kept) === count($edges)) {
            throw new FarmStoreError(
                400,
                $gapMetres > 0
                    ? 'These areas do not touch. Increase the gap to close, or move a point so they share an edge.'
                    : 'These areas do not share an edge. Increase the gap to close, or move a point so they touch.'
            );
        }

        $first = array_shift($kept);
        $outlineXy = [$first[0], $first[1]];
        $guard = 0;
        while ($kept && $guard < count($edges) + 2) {
            $guard += 1;
            $end = $outlineXy[count($outlineXy) - 1];
            $found = null;
            foreach ($kept as $index => [$start]) {
                if ($nearXy($start, $end)) {
                    $found = $index;
                    break;
                }
            }
            if ($found === null) {
                throw new FarmStoreError(400, 'These areas do not join into one shape.');
            }
            [, $point] = $kept[$found];
            array_splice($kept, $found, 1);
            $outlineXy[] = $point;
            if ($nearXy($point, $outlineXy[0])) {
                break;
            }
        }
        if (count($outlineXy) > 1 && $nearXy($outlineXy[0], $outlineXy[count($outlineXy) - 1])) {
            array_pop($outlineXy);
        }
        if ($kept || count($outlineXy) < 3) {
            throw new FarmStoreError(400, 'These areas do not join into one shape. Corner-only contacts need a shared edge.');
        }
        $outline = array_map($toLatLng, $outlineXy);

        $total = 0.0;
        foreach ($rings as $ring) {
            $total += polygon_area_sqm($ring);
        }
        $joined = polygon_area_sqm($outline);
        if (abs($joined - $total) > max(1.0, $total * 0.01)) {
            throw new FarmStoreError(400, 'These areas overlap or leave a gap. Move a point so they share an edge, or set a gap to close.');
        }

        return $outline;
    }

    /** True when two rings describe the same outline, in any start point or direction. */
    private function sameRing(array $a, array $b): bool
    {
        $count = count($a);
        if ($count < 3 || count($b) !== $count) {
            return false;
        }
        foreach ([1, -1] as $step) {
            for ($offset = 0; $offset < $count; $offset += 1) {
                $same = true;
                for ($i = 0; $i < $count; $i += 1) {
                    $index = $step === 1
                        ? ($offset + $i) % $count
                        : (($offset - $i) % $count + $count) % $count;
                    if (!$this->samePoint($a[$i], $b[$index])) {
                        $same = false;
                        break;
                    }
                }
                if ($same) {
                    return true;
                }
            }
        }
        return false;
    }

    private function samePoint(array $a, array $b): bool
    {
        return abs($a[0] - $b[0]) < 1e-7 && abs($a[1] - $b[1]) < 1e-7;
    }

    /** About half a metre, so hand-drawn edges can still join. */
    private function nearPoint(array $a, array $b): bool
    {
        return abs($a[0] - $b[0]) < 5e-6 && abs($a[1] - $b[1]) < 5e-6;
    }

    /** Move the records, photos, reminders, rain and movements of one area to another area. */
    private function moveAreaExtras(int $fromId, int $toId): void
    {
        if ($fromId === $toId || $fromId <= 0 || $toId <= 0) {
            return;
        }
        $stmt = $this->pdo->prepare(
            "UPDATE `{$this->records}` SET feature_id = ? WHERE farm_id = ? AND feature_id = ?"
        );
        $stmt->execute([$toId, $this->farmId, $fromId]);
        $stmt = $this->pdo->prepare(
            "UPDATE `{$this->photos}` SET entity_id = ?
             WHERE farm_id = ? AND entity_type = 'feature' AND entity_id = ?"
        );
        $stmt->execute([$toId, $this->farmId, $fromId]);
        if ($this->tableExists($this->reminders)) {
            $stmt = $this->pdo->prepare(
                "UPDATE `{$this->reminders}` SET entity_id = ?
                 WHERE farm_id = ? AND entity_type = 'feature' AND entity_id = ?"
            );
            $stmt->execute([$toId, $this->farmId, $fromId]);
        }
        if ($this->tableExists($this->rainfall)) {
            $stmt = $this->pdo->prepare(
                "UPDATE `{$this->rainfall}` SET area_id = ? WHERE farm_id = ? AND area_id = ?"
            );
            $stmt->execute([$toId, $this->farmId, $fromId]);
        }
        if ($this->tableExists($this->animalMovements)) {
            foreach (['from_area_id', 'to_area_id'] as $column) {
                $stmt = $this->pdo->prepare(
                    "UPDATE `{$this->animalMovements}` SET `$column` = ? WHERE farm_id = ? AND `$column` = ?"
                );
                $stmt->execute([$toId, $this->farmId, $fromId]);
            }
        }
        foreach ([$this->plantings, $this->gardenHarvests, $this->irrigationZones, $this->areaSections, $this->areaSectionHistory, $this->soilTests, $this->soilApplications] as $table) {
            if ($this->tableExists($table)) {
                $stmt = $this->pdo->prepare(
                    "UPDATE `{$table}` SET feature_id = ? WHERE farm_id = ? AND feature_id = ?"
                );
                $stmt->execute([$toId, $this->farmId, $fromId]);
            }
        }
        if ($this->tableExists($this->irrigationZones)) {
            $stmt = $this->pdo->prepare(
                "UPDATE `{$this->irrigationZones}` SET water_asset_id = ? WHERE farm_id = ? AND water_asset_id = ?"
            );
            $stmt->execute([$toId, $this->farmId, $fromId]);
        }
    }

    public function updateFeature(int $id, array $body): array
    {
        $ownTransaction = !$this->pdo->inTransaction();
        if ($ownTransaction) {
            $this->pdo->beginTransaction();
        }
        try {
        $this->lockFarmRow();
        $existing = $this->feature($id);
        if (!$existing) {
            throw new FarmStoreError(404, 'Area or feature not found.');
        }
        $this->assertFeatureUnlocked($id);
        $this->assertFresh($existing, $body);
        $payload = $this->featurePayload($body, $existing);

        $changes = [];
        foreach (['name', 'category', 'crop_type', 'fence_type', 'asset_type', 'irrigation_type', 'water_supply_type', 'color', 'notes', 'planted_on', 'harvest_on', 'gates', 'grazing_days', 'rest_days', 'pasture_cover', 'cover_date', 'bed_type', 'bed_height_cm', 'bed_material', 'sun_exposure', 'soil_type', 'soil_ph', 'mulch', 'enclosure_type', 'frost_protection', 'garden_status'] as $field) {
            $changed = $field === 'gates'
                ? $existing[$field] !== (json_decode((string) $payload[$field], true) ?: [])
                : (string) $existing[$field] !== (string) $payload[$field];
            if ($changed) {
                $changes[] = $field === 'asset_type' ? 'asset type' : str_replace('_', ' ', $field);
            }
        }
        $pointsChanged = $existing['points'] !== $payload['points'];
        if ($pointsChanged && ($payload['geometry_type'] ?? 'polygon') !== 'line') {
            foreach ($this->areaSections($id) as $sectionRow) {
                $outside = !point_in_polygon((float) $sectionRow['lat'], (float) $sectionRow['lng'], $payload['points']);
                if (!$outside) {
                    foreach ($sectionRow['points'] as $corner) {
                        if (!point_in_polygon((float) $corner[0], (float) $corner[1], $payload['points'])) {
                            $outside = true;
                            break;
                        }
                    }
                }
                if ($outside) {
                    throw new FarmStoreError(400, 'Move or delete monitoring sections inside this area before you change its shape.');
                }
            }
        }

        $stmt = $this->pdo->prepare(
            "UPDATE `{$this->features}` SET
                name = ?, category = ?, geometry_type = ?, crop_type = ?, planted_on = ?, harvest_on = ?, fence_type = ?, asset_type = ?,
                irrigation_type = ?, water_supply_type = ?,
                color = ?, notes = ?, points = ?, gates = ?, area_sqm = ?, length_m = ?, svg = ?,
                grazing_days = ?, rest_days = ?, pasture_cover = ?, cover_date = ?,
                bed_type = ?, bed_height_cm = ?, bed_material = ?, sun_exposure = ?, soil_type = ?,
                soil_ph = ?, mulch = ?, enclosure_type = ?, frost_protection = ?, garden_status = ?,
                version = version + 1
             WHERE id = ? AND farm_id = ?"
        );
        $stmt->execute([
            $payload['name'],
            $payload['category'],
            $payload['geometry_type'],
            $payload['crop_type'],
            $payload['planted_on'],
            $payload['harvest_on'],
            $payload['fence_type'],
            $payload['asset_type'],
            $payload['irrigation_type'],
            $payload['water_supply_type'],
            $payload['color'],
            $payload['notes'],
            json_encode($payload['points'], JSON_UNESCAPED_SLASHES),
            $payload['gates'],
            $payload['area_sqm'],
            $payload['length_m'],
            $payload['svg'],
            $payload['grazing_days'],
            $payload['rest_days'],
            $payload['pasture_cover'],
            $payload['cover_date'],
            $payload['bed_type'] ?? '',
            $payload['bed_height_cm'] ?? null,
            $payload['bed_material'] ?? '',
            $payload['sun_exposure'] ?? '',
            $payload['soil_type'] ?? '',
            $payload['soil_ph'] ?? null,
            $payload['mulch'] ?? '',
            $payload['enclosure_type'] ?? '',
            $payload['frost_protection'] ?? '',
            $payload['garden_status'] ?? '',
            $id,
            $this->farmId,
        ]);
        if ($payload['category'] === 'tree' && !empty($existing['rest_since'])) {
            $clearRest = $this->pdo->prepare("UPDATE `{$this->features}` SET rest_since = NULL WHERE id = ? AND farm_id = ?");
            $clearRest->execute([$id, $this->farmId]);
        }

        $summary = [];
        if ($changes) {
            $summary[] = 'Changed ' . implode(', ', array_slice($changes, 0, 4)) . ($payload['name'] !== $existing['name'] ? ' on ' . $payload['name'] : '');
        }
        if ($pointsChanged) {
            $summary[] = 'Reshaped boundary of ' . $payload['name'];
        }
        if ($summary) {
            $afterGates = json_decode((string) $payload['gates'], true);
            $details = json_encode([
                'before' => $existing,
                'after_gates' => is_array($afterGates) ? $afterGates : [],
            ], JSON_UNESCAPED_SLASHES);
            $this->log('feature', $id, 'update', implode('. ', $summary) . '.', $details ?: null);
        }

        if ($ownTransaction) {
            $this->pdo->commit();
        }
        return $this->feature($id);
        } catch (Throwable $error) {
            if ($ownTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }
    }

    /** Save several features as one transaction: all changes save, or none do. */
    public function updateFeaturesBatch(array $items): array
    {
        $seen = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                throw new FarmStoreError(400, 'Each shape item must be an object.');
            }
            $id = (int) ($item['id'] ?? 0);
            if ($id <= 0) {
                throw new FarmStoreError(400, 'Each shape item needs an id.');
            }
            if (isset($seen[$id])) {
                throw new FarmStoreError(400, 'Each shape can only appear once.');
            }
            $seen[$id] = true;
        }

        $saved = [];
        $batchId = $this->beginHistoryBatch();
        $this->pdo->beginTransaction();
        try {
            foreach ($items as $item) {
                $id = (int) $item['id'];
                unset($item['id']);
                $saved[] = $this->updateFeature($id, $item);
            }
            $this->pdo->commit();
            $this->endHistoryBatch();
        } catch (Throwable $error) {
            $this->endHistoryBatch();
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($error instanceof FarmStoreError && $error->reason === 'stale_version') {
                $currents = [];
                foreach ($items as $item) {
                    $existing = $this->feature((int) $item['id']);
                    if ($existing) {
                        $currents[] = $existing;
                    }
                }
                throw new FarmStoreError(
                    409,
                    $error->getMessage(),
                    'stale_version',
                    ['current' => $error->details['current'] ?? null, 'currents' => $currents]
                );
            }
            throw $error;
        }
        return ['features' => $saved, 'batch_id' => $batchId];
    }

    public function deleteFeature(int $id): void
    {
        $feature = $this->feature($id);
        if (!$feature) {
            throw new FarmStoreError(404, 'Area or feature not found.');
        }

        $stmt = $this->pdo->prepare(
            "UPDATE `{$this->livestock}` SET area_id = NULL, version = version + 1
             WHERE area_id = ? AND farm_id = ? AND deleted_at IS NULL"
        );
        $stmt->execute([$id, $this->farmId]);
        $moved = $stmt->rowCount();

        $stmt = $this->pdo->prepare(
            "UPDATE `{$this->features}` SET deleted_at = NOW() WHERE id = ? AND farm_id = ?"
        );
        $stmt->execute([$id, $this->farmId]);

        $label = ($feature['geometry_type'] === 'line' ? 'fence ' : 'area ') . $feature['name'];
        $this->log('feature', $id, 'delete', 'Moved ' . $label . ' to the bin' . ($moved ? " and unassigned {$moved} animal" . ($moved === 1 ? '' : 's') : '') . '.');
    }

    public function restoreFeature(int $id): array
    {
        $feature = $this->feature($id, true);
        if (!$feature || $feature['deleted_at'] === null) {
            throw new FarmStoreError(404, 'That item is not in the bin.');
        }
        $stmt = $this->pdo->prepare(
            "UPDATE `{$this->features}` SET deleted_at = NULL WHERE id = ? AND farm_id = ?"
        );
        $stmt->execute([$id, $this->farmId]);
        $this->log('feature', $id, 'restore', 'Restored ' . $feature['name'] . ' from the bin.');
        return $this->feature($id);
    }

    public function purgeFeature(int $id, bool $quiet = false, int $moveTo = 0): void
    {
        $this->withFarmLock(function () use ($id, $quiet, $moveTo): void {
            $feature = $this->feature($id, true);
            if (!$feature) {
                throw new FarmStoreError(404, 'Area or feature not found.');
            }
            if ($moveTo > 0 && $moveTo !== $id) {
                $target = $this->feature($moveTo, true);
                if (!$target) {
                    throw new FarmStoreError(404, 'The area to move records to was not found.');
                }
                $this->moveAreaExtras($id, $moveTo);
            }
            $this->removePhotoFilesForEntity('feature', $id);
            foreach ([$this->plantings, $this->gardenHarvests, $this->irrigationZones, $this->areaSections, $this->areaSectionHistory, $this->soilApplications] as $table) {
                if ($this->tableExists($table)) {
                    $stmt = $this->pdo->prepare("DELETE FROM `{$table}` WHERE farm_id = ? AND feature_id = ?");
                    $stmt->execute([$this->farmId, $id]);
                }
            }
            if ($this->tableExists($this->soilTests)) {
                $stmt = $this->pdo->prepare(
                    "DELETE d FROM `{$this->soilDepths}` d
                     INNER JOIN `{$this->soilTests}` t ON t.id = d.test_id AND t.farm_id = d.farm_id
                     WHERE d.farm_id = ? AND t.feature_id = ?"
                );
                $stmt->execute([$this->farmId, $id]);
                $stmt = $this->pdo->prepare("DELETE FROM `{$this->soilTests}` WHERE farm_id = ? AND feature_id = ?");
                $stmt->execute([$this->farmId, $id]);
            }
            if ($this->tableExists($this->irrigationZones)) {
                $stmt = $this->pdo->prepare("UPDATE `{$this->irrigationZones}` SET water_asset_id = NULL WHERE farm_id = ? AND water_asset_id = ?");
                $stmt->execute([$this->farmId, $id]);
            }
            $stmt = $this->pdo->prepare("DELETE FROM `{$this->features}` WHERE id = ? AND farm_id = ?");
            $stmt->execute([$id, $this->farmId]);
            $this->removeFeatureLock($id);
            if (!$quiet) {
                $this->log('feature', $id, 'purge', 'Permanently deleted ' . $feature['name'] . '.');
            }
        });
    }

    private function featurePayload(array $body, ?array $existing = null): array
    {
        $name = array_key_exists('name', $body)
            ? trim((string) $body['name'])
            : ($existing['name'] ?? '');
        if ($name === '') {
            throw new FarmStoreError(400, 'Give the area a name.');
        }
        if (mb_strlen($name) > 120) {
            throw new FarmStoreError(400, 'The name is too long.');
        }

        $category = $body['category'] ?? $existing['category'] ?? 'pasture';
        if (!in_array($category, self::CATEGORIES, true)) {
            throw new FarmStoreError(400, 'Unknown feature type.');
        }

        $existingLine = ($existing['geometry_type'] ?? 'polygon') === 'line';
        $isLine = $category === 'fence';
        if ($existing && $existingLine !== $isLine) {
            throw new FarmStoreError(400, 'You cannot change a fence into an area, or an area into a fence. Draw a new feature instead.');
        }
        $geometryType = $isLine ? 'line' : 'polygon';

        $points = array_key_exists('points', $body)
            ? $this->parsePoints($body['points'], $isLine)
            : ($existing['points'] ?? null);
        if (!is_array($points) || count($points) < ($isLine ? 2 : 3)) {
            throw new FarmStoreError(400, $isLine ? 'A fence needs at least 2 points.' : 'An area needs at least 3 points.');
        }

        $color = $body['color'] ?? $existing['color'] ?? null;
        if (!is_string($color) || !preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
            $color = $existing['color'] ?? self::CATEGORY_COLORS[$category];
        }

        $cropType = array_key_exists('crop_type', $body)
            ? mb_substr(trim((string) $body['crop_type']), 0, 60)
            : ($existing['crop_type'] ?? '');
        if (!in_array($category, ['crop', 'garden', 'tree'], true)) {
            $cropType = '';
        }

        $fenceType = array_key_exists('fence_type', $body)
            ? mb_substr(trim((string) $body['fence_type']), 0, 60)
            : ($existing['fence_type'] ?? '');
        if ($isLine && $fenceType === '') {
            $fenceType = 'Electric';
        }
        if ($category === 'tree') {
            $fenceType = '';
        }

        $assetType = array_key_exists('asset_type', $body)
            ? mb_substr(trim((string) $body['asset_type']), 0, 40)
            : ($existing['asset_type'] ?? '');
        if (!in_array($category, ['water', 'structure', 'building', 'irrigator'], true)) {
            $assetType = '';
        }
        if ($category === 'water' && $assetType === 'Tank') {
            $assetType = 'Water tank';
        }
        $irrigationType = array_key_exists('irrigation_type', $body)
            ? mb_substr(trim((string) $body['irrigation_type']), 0, 40)
            : ($existing['irrigation_type'] ?? '');
        if ($isLine || !in_array($category, self::AREA_CATEGORIES, true)) {
            $irrigationType = '';
        }
        $waterSupplyType = array_key_exists('water_supply_type', $body)
            ? mb_substr(trim((string) $body['water_supply_type']), 0, 40)
            : ($existing['water_supply_type'] ?? '');
        if ($isLine || !in_array($category, self::AREA_CATEGORIES, true)) {
            $waterSupplyType = '';
        }

        // Garden details belong to a garden area only.
        $gardenText = function (string $field, int $max) use ($body, $existing, $category, $isLine): string {
            if ($category !== 'garden' || $isLine) {
                return '';
            }
            $value = array_key_exists($field, $body) ? $body[$field] : ($existing[$field] ?? '');
            return mb_substr(trim((string) $value), 0, $max);
        };
        $bedType = $gardenText('bed_type', 40);
        $bedMaterial = $gardenText('bed_material', 40);
        $sunExposure = $gardenText('sun_exposure', 40);
        $soilType = $gardenText('soil_type', 60);
        $mulch = $gardenText('mulch', 60);
        $enclosureType = $gardenText('enclosure_type', 60);
        $frostProtection = $gardenText('frost_protection', 60);
        $gardenStatus = $gardenText('garden_status', 20);
        if (!in_array($gardenStatus, ['', 'planted', 'growing', 'resting', 'fallow'], true)) {
            $gardenStatus = '';
        }
        $rawBedHeight = $category === 'garden' && !$isLine
            ? (array_key_exists('bed_height_cm', $body) ? $body['bed_height_cm'] : ($existing['bed_height_cm'] ?? null))
            : null;
        if ($rawBedHeight === null || $rawBedHeight === '') {
            $bedHeight = null;
        } elseif (!is_numeric($rawBedHeight) || (float) $rawBedHeight < 0 || (float) $rawBedHeight > 500) {
            throw new FarmStoreError(400, 'Bed height must be from 0 to 500 cm.');
        } else {
            $bedHeight = (int) round((float) $rawBedHeight);
        }
        $rawSoilPh = $category === 'garden' && !$isLine
            ? (array_key_exists('soil_ph', $body) ? $body['soil_ph'] : ($existing['soil_ph'] ?? null))
            : null;
        if ($rawSoilPh === null || $rawSoilPh === '') {
            $soilPh = null;
        } elseif (!is_numeric($rawSoilPh) || (float) $rawSoilPh < 0 || (float) $rawSoilPh > 14) {
            throw new FarmStoreError(400, 'Soil pH must be from 0 to 14.');
        } else {
            $soilPh = round((float) $rawSoilPh, 2);
        }

        // A tree keeps its planted date; the harvest date belongs to a crop or a garden bed.
        $plantedOn = $isLine ? null : $this->dateField($body, 'planted_on', $existing);
        $harvestOn = $isLine || $category === 'tree' ? null : $this->dateField($body, 'harvest_on', $existing);
        // Gates sit on the boundary of an area, or on a fence line, not on a tree.
        $gates = $category === 'tree' ? [] : $this->gatesField($body, $existing);

        $notes = array_key_exists('notes', $body)
            ? mb_substr((string) $body['notes'], 0, 2000)
            : ($existing['notes'] ?? '');
        $grazingDays = $this->daysField($body, 'grazing_days', $existing);
        $restDays = $this->daysField($body, 'rest_days', $existing);
        $rawCover = array_key_exists('pasture_cover', $body)
            ? $body['pasture_cover']
            : ($existing['pasture_cover'] ?? null);
        if ($rawCover === null || $rawCover === '') {
            $pastureCover = null;
        } elseif (!is_numeric($rawCover) || (float) $rawCover < 0 || (float) $rawCover > 20000) {
            throw new FarmStoreError(400, 'Pasture cover must be between 0 and 20000 kg DM/ha.');
        } else {
            $pastureCover = round((float) $rawCover, 1);
        }
        $coverDate = $isLine || $pastureCover === null ? null : $this->dateField($body, 'cover_date', $existing);
        if ($category === 'tree') {
            $grazingDays = null;
            $restDays = null;
            $pastureCover = null;
            $coverDate = null;
        }

        return [
            'name' => $name,
            'category' => $category,
            'geometry_type' => $geometryType,
            'crop_type' => $cropType,
            'planted_on' => $plantedOn,
            'harvest_on' => $harvestOn,
            'fence_type' => $fenceType,
            'asset_type' => $assetType,
            'irrigation_type' => $irrigationType,
            'water_supply_type' => $waterSupplyType,
            'bed_type' => $bedType,
            'bed_height_cm' => $bedHeight,
            'bed_material' => $bedMaterial,
            'sun_exposure' => $sunExposure,
            'soil_type' => $soilType,
            'soil_ph' => $soilPh,
            'mulch' => $mulch,
            'enclosure_type' => $enclosureType,
            'frost_protection' => $frostProtection,
            'garden_status' => $gardenStatus,
            'color' => $color,
            'notes' => $notes,
            'points' => $points,
            'gates' => json_encode($gates, JSON_UNESCAPED_SLASHES),
            'area_sqm' => $isLine ? 0.0 : polygon_area_sqm($points),
            'length_m' => $isLine ? polyline_length_m($points) : 0.0,
            'grazing_days' => $grazingDays,
            'rest_days' => $restDays,
            'pasture_cover' => $pastureCover,
            'cover_date' => $coverDate,
            'svg' => build_feature_svg($name, $category, $color, $points, $isLine, $cropType, $fenceType, $gates),
        ];
    }

    /** Write the gates of one feature, and rebuild its stored SVG. */
    private function setGates(int $id, array $gates): void
    {
        $feature = $this->feature($id);
        if (!$feature) {
            return;
        }
        $gates = $this->withGateIds(array_slice($gates, 0, 20));
        $stmt = $this->pdo->prepare(
            "UPDATE `{$this->features}` SET gates = ?, svg = ? WHERE id = ? AND farm_id = ?"
        );
        $stmt->execute([
            json_encode($gates, JSON_UNESCAPED_SLASHES),
            build_feature_svg(
                $feature['name'],
                $feature['category'],
                $feature['color'],
                $feature['points'],
                $feature['geometry_type'] === 'line',
                $feature['crop_type'],
                $feature['fence_type'],
                $gates,
            ),
            $id,
            $this->farmId,
        ]);
    }

    /**
     * The gates of an area: a list of at (0 to 1 round the area), width,
     * swing (in or out) and hinge (left or right). A bad gate is dropped.
     */
    private function gatesField(array $body, ?array $existing): array
    {
        $value = array_key_exists('gates', $body) ? $body['gates'] : ($existing['gates'] ?? []);
        if (is_string($value)) {
            $value = json_decode($value, true) ?: [];
        }
        if (!is_array($value)) {
            return [];
        }
        $gates = [];
        foreach ($value as $gate) {
            if (!is_array($gate) || !isset($gate['width'])) {
                continue;
            }
            $width = (float) $gate['width'];
            if ($width < 0.5 || $width > 12) {
                continue;
            }
            $gates[] = array_merge($this->gateDetails($gate), [
                'id' => $gate['id'] ?? '',
                'at' => round(max(0.0, min(1.0, (float) ($gate['at'] ?? 0))), 5),
                'width' => round($width, 2),
                'swing' => ($gate['swing'] ?? 'in') === 'out' ? 'out' : 'in',
                'hinge' => ($gate['hinge'] ?? 'left') === 'right' ? 'right' : 'left',
            ]);
            if (count($gates) >= 20) {
                break;
            }
        }
        return $this->withGateIds($gates);
    }

    /** Name, notes, use, hinge type, lock type, condition log and service reminder for one gate. */
    private function gateDetails(array $gate): array
    {
        $date = static function (mixed $value): string {
            $text = trim((string) $value);
            if ($text === '') {
                return '';
            }
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $text);
            return $parsed && $parsed->format('Y-m-d') === $text ? $text : '';
        };
        $condition = in_array($gate['condition'] ?? '', ['Good', 'Needs repair', 'Broken'], true)
            ? (string) $gate['condition'] : 'Good';
        $log = [];
        if (is_array($gate['condition_log'] ?? null)) {
            foreach (array_slice($gate['condition_log'], -20) as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $on = $date($entry['on'] ?? '');
                $status = in_array($entry['status'] ?? '', ['Good', 'Needs repair', 'Broken'], true)
                    ? (string) $entry['status'] : 'Good';
                $note = mb_substr(trim((string) ($entry['note'] ?? '')), 0, 300);
                if ($on === '' && $note === '') {
                    continue;
                }
                $item = ['on' => $on, 'status' => $status, 'note' => $note];
                $photoId = (int) ($entry['photo_id'] ?? 0);
                if ($photoId > 0) {
                    $item['photo_id'] = $photoId;
                }
                $log[] = $item;
            }
        }
        $days = (int) ($gate['service_days'] ?? 0);
        $details = [];
        $text = static function (string $key, int $limit) use ($gate): string {
            return mb_substr(trim((string) ($gate[$key] ?? '')), 0, $limit);
        };
        foreach (['name' => 80, 'notes' => 500, 'gate_type' => 40, 'hinge_type' => 40, 'lock_type' => 40] as $key => $limit) {
            $value = $text($key, $limit);
            if ($value !== '') {
                $details[$key] = $value;
            }
        }
        if ($condition !== 'Good') {
            $details['condition'] = $condition;
        }
        foreach (['condition_on' => 10, 'condition_note' => 300, 'service_on' => 10] as $key => $limit) {
            $value = $key === 'condition_note' ? $text($key, $limit) : $date($gate[$key] ?? '');
            if ($value !== '') {
                $details[$key] = $value;
            }
        }
        if ($log) {
            $details['condition_log'] = $log;
        }
        if ($days >= 1 && $days <= 3650) {
            $details['service_days'] = $days;
        }
        return $details;
    }

    /** A gate id starts with a letter, so it never looks like an old gate index. */
    private function validGateId(mixed $value): string
    {
        $id = is_string($value) ? trim($value) : '';
        return preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,31}$/', $id) ? $id : '';
    }

    /** A new gate id that no other gate in the list uses. */
    private function newGateId(array $used = []): string
    {
        do {
            $id = 'g' . bin2hex(random_bytes(4));
        } while (isset($used[$id]));
        return $id;
    }

    /** Keep the gate ids already there, and give new ids to old gates. */
    private function withGateIds(array $gates): array
    {
        $seen = [];
        foreach ($gates as $index => $gate) {
            if (!is_array($gate)) {
                continue;
            }
            $id = $this->validGateId($gate['id'] ?? '');
            if ($id === '' || isset($seen[$id])) {
                $id = $this->newGateId($seen);
            }
            $gate['id'] = $id;
            $gates[$index] = $gate;
            $seen[$id] = true;
        }
        return $gates;
    }

    /** Move saved weather keys, source and key test from one farm to the whole site. */
    private function migrateWeatherSettings(): void
    {
        foreach (['openweather_api_key', 'weather_provider', 'weather_key_test'] as $globalKey) {
            $prefix = $globalKey . ':';
            $length = strlen($prefix);
            $stmt = $this->pdo->prepare(
                "SELECT value FROM `{$this->meta}` WHERE LEFT(name, ?) = ? AND value <> '' ORDER BY updated_at DESC, name ASC LIMIT 1"
            );
            $stmt->execute([$length, $prefix]);
            $value = $stmt->fetchColumn();
            if ($value !== false && $this->metaGet($globalKey) === null) {
                $this->metaSet($globalKey, (string) $value);
            }
            $delete = $this->pdo->prepare("DELETE FROM `{$this->meta}` WHERE LEFT(name, ?) = ?");
            $delete->execute([$length, $prefix]);
        }
        // Old cache and rate keys include a farm id. Clear them on upgrade.
        $this->pdo->exec("DELETE FROM `{$this->meta}` WHERE LEFT(name, 14) = 'weather_cache:' OR LEFT(name, 13) = 'weather_rate:'");
    }

    /** Remove photos that an older version soft-deleted, along with their files. */
    private function migrateDeletedPhotos(): void
    {
        $stmt = $this->pdo->query("SELECT data_url, file_path FROM `{$this->photos}` WHERE deleted_at IS NOT NULL");
        foreach ($stmt->fetchAll() as $row) {
            $file = trim((string) ($row['file_path'] ?? '')) ?: (string) ($row['data_url'] ?? '');
            $this->removePhotoFile($file);
        }
        $this->pdo->exec("DELETE FROM `{$this->photos}` WHERE deleted_at IS NOT NULL");
    }

    /** Add stable ids to gates saved before gate ids existed. */
    private function migrateGateIds(): void
    {
        $stmt = $this->pdo->query("SELECT id, farm_id, gates FROM `{$this->features}`");
        $update = $this->pdo->prepare(
            "UPDATE `{$this->features}` SET gates = ? WHERE id = ? AND farm_id = ?"
        );
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $gates = json_decode((string) ($row['gates'] ?? '[]'), true);
            if (!is_array($gates) || !$gates) {
                continue;
            }
            $fixed = $this->withGateIds($gates);
            if ($fixed !== $gates) {
                $update->execute([
                    json_encode($fixed, JSON_UNESCAPED_SLASHES),
                    $row['id'],
                    $row['farm_id'],
                ]);
            }
        }
    }

    /** A whole number of days from 1 to 3650, or null when empty or zero. */
    private function daysField(array $body, string $field, ?array $existing): ?int
    {
        $value = array_key_exists($field, $body) ? $body[$field] : ($existing[$field] ?? null);
        if ($value === null || $value === '' || $value === 0 || $value === '0') {
            return null;
        }
        if (!is_numeric($value) || (int) $value < 1 || (int) $value > 3650) {
            throw new FarmStoreError(400, 'Enter a number of days from 1 to 3650.');
        }
        return (int) $value;
    }

    private function dateField(array $body, string $field, ?array $existing): ?string
    {
        $value = array_key_exists($field, $body) ? $body[$field] : ($existing[$field] ?? null);
        if ($value === null) {
            return null;
        }
        $text = substr(trim((string) $value), 0, 10);
        if ($text === '') {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $text);
        return $date && $date->format('Y-m-d') === $text ? $text : null;
    }

    private function parsePoints(mixed $value, bool $line): array
    {
        if (!is_array($value) || count($value) < ($line ? 2 : 3)) {
            throw new FarmStoreError(400, $line ? 'A fence needs at least 2 points.' : 'An area needs at least 3 points.');
        }
        if (count($value) > 500) {
            throw new FarmStoreError(400, 'A shape can have 500 points or fewer.');
        }
        $points = [];
        foreach ($value as $pair) {
            if (!is_array($pair) || count($pair) < 2) {
                throw new FarmStoreError(400, 'Each point needs a latitude and longitude.');
            }
            $lat = filter_var($pair[0], FILTER_VALIDATE_FLOAT);
            $lng = filter_var($pair[1], FILTER_VALIDATE_FLOAT);
            if ($lat === false || $lng === false || abs($lat) > 85 || abs($lng) > 180) {
                throw new FarmStoreError(400, 'A point is out of range.');
            }
            $points[] = [(float) $lat, (float) $lng];
        }
        $problem = shape_problem($points, !$line);
        if ($problem !== null) {
            throw new FarmStoreError(400, $problem);
        }
        return $points;
    }

    private function insertFeature(array $payload): int
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$this->features}`
                (farm_id, name, category, geometry_type, crop_type, planted_on, harvest_on, fence_type, asset_type, irrigation_type, water_supply_type, color, notes, points, gates, area_sqm, length_m, svg, grazing_days, rest_days, pasture_cover, cover_date, bed_type, bed_height_cm, bed_material, sun_exposure, soil_type, soil_ph, mulch, enclosure_type, frost_protection, garden_status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([
            $this->farmId,
            $payload['name'],
            $payload['category'],
            $payload['geometry_type'],
            $payload['crop_type'],
            $payload['planted_on'] ?? null,
            $payload['harvest_on'] ?? null,
            $payload['fence_type'],
            $payload['asset_type'] ?? '',
            $payload['irrigation_type'] ?? '',
            $payload['water_supply_type'] ?? '',
            $payload['color'],
            $payload['notes'],
            json_encode($payload['points'], JSON_UNESCAPED_SLASHES),
            $payload['gates'] ?? '[]',
            $payload['area_sqm'],
            $payload['length_m'],
            $payload['svg'],
            $payload['grazing_days'] ?? null,
            $payload['rest_days'] ?? null,
            $payload['pasture_cover'] ?? null,
            $payload['cover_date'] ?? null,
            $payload['bed_type'] ?? '',
            $payload['bed_height_cm'] ?? null,
            $payload['bed_material'] ?? '',
            $payload['sun_exposure'] ?? '',
            $payload['soil_type'] ?? '',
            $payload['soil_ph'] ?? null,
            $payload['mulch'] ?? '',
            $payload['enclosure_type'] ?? '',
            $payload['frost_protection'] ?? '',
            $payload['garden_status'] ?? '',
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    private function featureOut(array $row): array
    {
        $row['id'] = (int) $row['id'];
        $row['farm_id'] = (int) $row['farm_id'];
        $row['area_sqm'] = (float) $row['area_sqm'];
        $row['length_m'] = (float) $row['length_m'];
        $row['version'] = (int) $row['version'];
        $row['grazing_days'] = isset($row['grazing_days']) && $row['grazing_days'] !== null ? (int) $row['grazing_days'] : null;
        $row['rest_days'] = isset($row['rest_days']) && $row['rest_days'] !== null ? (int) $row['rest_days'] : null;
        $row['rest_since'] = $row['rest_since'] ?? null;
        $row['pasture_cover'] = isset($row['pasture_cover']) && $row['pasture_cover'] !== null ? (float) $row['pasture_cover'] : null;
        $row['cover_date'] = $row['cover_date'] ?? null;
        $row['points'] = json_decode($row['points'], true) ?: [];
        $row['gates'] = json_decode($row['gates'] ?? '[]', true) ?: [];
        return $row;
    }

    /* ------------------------------ livestock ----------------------------- */

    public function livestock(?int $page = null, ?int $perPage = null): array
    {
        $where = "FROM `{$this->livestock}` WHERE farm_id = ? AND deleted_at IS NULL";
        $params = [$this->farmId];
        $order = ' ORDER BY name COLLATE utf8mb4_unicode_ci, eid';
        $window = $this->pageWindow($page, $perPage);
        $sql = 'SELECT * ' . $where;
        $total = 0;
        if ($window !== null) {
            $total = $this->countRows('SELECT COUNT(*) ' . $where, $params);
            $sql .= $order . ' LIMIT ' . $window[1] . ' OFFSET ' . $window[2];
        } else {
            $sql .= $order;
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = array_map([$this, 'animalOut'], $stmt->fetchAll());
        if ($this->shareLayers !== null && count($this->shareLayers) > 0) {
            $catStmt = $this->pdo->prepare(
                "SELECT id, category FROM `{$this->features}` WHERE farm_id = ? AND deleted_at IS NULL"
            );
            $catStmt->execute([$this->farmId]);
            $categories = [];
            foreach ($catStmt->fetchAll() as $featureRow) {
                $categories[(int) $featureRow['id']] = (string) $featureRow['category'];
            }
            foreach ($rows as &$row) {
                if ($row['area_id'] !== null) {
                    $category = $categories[(int) $row['area_id']] ?? '';
                    if (!in_array($category, $this->shareLayers, true)) {
                        $row['area_id'] = null;
                    }
                }
            }
            unset($row);
        }
        if ($this->shareHideNotes) {
            foreach ($rows as &$row) {
                $row['health_notes'] = '';
            }
            unset($row);
        }
        $withdrawals = $this->withdrawalsByAnimal(array_column($rows, 'id'), $this->farmToday());
        foreach ($rows as &$row) {
            $row['withdrawal'] = $withdrawals[(int) $row['id']] ?? self::noWithdrawal();
        }
        unset($row);
        return $window !== null ? $this->pagedFromSql($rows, $total, $window) : $rows;
    }

    /** The shape returned for an animal with no active withdrawal. */
    private static function noWithdrawal(): array
    {
        return ['active' => false, 'meat_until' => null, 'milk_until' => null, 'until' => null, 'medicines' => []];
    }

    /** Wrap a full list in page details when the caller asks for pages. */
    private function paged(array $items, ?int $page, ?int $perPage): array
    {
        $window = $this->pageWindow($page, $perPage);
        if ($window === null) {
            return $items;
        }
        return $this->pagedFromSql(array_slice($items, $window[2], $window[1]), count($items), $window);
    }

    /** Page number, page size and offset for a list request, or null when it is not paged. */
    private function pageWindow(?int $page, ?int $perPage): ?array
    {
        if ($page === null && $perPage === null) {
            return null;
        }
        $perPage = $perPage === null ? 50 : max(1, min(200, $perPage));
        $page = max(1, $page ?? 1);
        return [$page, $perPage, ($page - 1) * $perPage];
    }

    private function pagedFromSql(array $items, int $total, array $window): array
    {
        [$page, $perPage] = $window;
        return [
            'items' => $items,
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'pages' => $total > 0 ? (int) ceil($total / $perPage) : 0,
        ];
    }

    private function countRows(string $sql, array $params): int
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }

    /** Active meat or milk withdrawal for one animal on a date, or null when none. */
    public function activeWithdrawal(int $animalId, ?string $today = null): ?array
    {
        return $this->withdrawalsByAnimal([$animalId], $today ?? $this->farmToday())[$animalId] ?? null;
    }

    /** Active withdrawals keyed by animal id, from one query. */
    private function withdrawalsByAnimal(array $animalIds, string $today): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $animalIds),
            static fn (int $id): bool => $id > 0,
        )));
        if (!$ids) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT animal_id, medicine, withdrawal_until, meat_withdrawal_until, milk_withdrawal_until
             FROM `{$this->animalRecords}`
             WHERE farm_id = ? AND kind = 'treatment' AND deleted_at IS NULL AND animal_id IN ({$marks})"
        );
        $stmt->execute(array_merge([$this->farmId], $ids));
        $active = [];
        foreach ($stmt->fetchAll() as $row) {
            $id = (int) $row['animal_id'];
            $general = $row['withdrawal_until'] !== null && $row['withdrawal_until'] !== '' ? (string) $row['withdrawal_until'] : null;
            $meat = $row['meat_withdrawal_until'] !== null && $row['meat_withdrawal_until'] !== '' ? (string) $row['meat_withdrawal_until'] : $general;
            $milk = $row['milk_withdrawal_until'] !== null && $row['milk_withdrawal_until'] !== '' ? (string) $row['milk_withdrawal_until'] : $general;
            $meatActive = $meat !== null && $meat >= $today;
            $milkActive = $milk !== null && $milk >= $today;
            if (!$meatActive && !$milkActive) {
                continue;
            }
            $entry = $active[$id] ?? self::noWithdrawal();
            $entry['active'] = true;
            if ($meatActive) {
                $entry['meat_until'] = $entry['meat_until'] === null ? $meat : max($entry['meat_until'], $meat);
            }
            if ($milkActive) {
                $entry['milk_until'] = $entry['milk_until'] === null ? $milk : max($entry['milk_until'], $milk);
            }
            $until = max($meatActive ? (string) $meat : '', $milkActive ? (string) $milk : '');
            if ($until !== '') {
                $entry['until'] = $entry['until'] === null ? $until : max($entry['until'], $until);
            }
            $medicine = trim((string) $row['medicine']);
            if ($medicine !== '' && !in_array($medicine, $entry['medicines'], true)) {
                $entry['medicines'][] = $medicine;
            }
            $active[$id] = $entry;
        }
        return $active;
    }

    public function animal(int $id, bool $includeDeleted = false): ?array
    {
        $sql = "SELECT * FROM `{$this->livestock}` WHERE id = ? AND farm_id = ?";
        if (!$includeDeleted) {
            $sql .= ' AND deleted_at IS NULL';
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$id, $this->farmId]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }
        $animal = $this->animalOut($row);
        $animal['withdrawal'] = $this->activeWithdrawal($id) ?? self::noWithdrawal();
        return $animal;
    }

    public function createAnimal(array $body): array
    {
        $payload = $this->animalPayload($body);
        $lat = isset($body['lat']) && is_numeric($body['lat']) ? (float) $body['lat'] : null;
        $lng = isset($body['lng']) && is_numeric($body['lng']) ? (float) $body['lng'] : null;

        if ($payload['area_id'] !== null) {
            $area = $this->feature($payload['area_id']);
            if (!$area || !$this->isAnimalArea($area)) {
                throw new FarmStoreError(400, 'Animals can only go in a pasture, crop, garden or other area.');
            }
            if ($lat === null || $lng === null) {
                [$lat, $lng] = $this->placementInArea($area);
            }
            if (($payload['area_since'] ?? null) === null) {
                $payload['area_since'] = $this->farmToday();
            }
        }

        $id = $this->insertAnimal([...$payload, 'lat' => $lat, 'lng' => $lng]);
        if ($payload['area_id'] !== null) {
            $this->clearAreaRest((int) $payload['area_id']);
        }
        $this->log('animal', $id, 'create', 'Added ' . $this->animalLabel($payload) . '.');
        return $this->animal($id);
    }

    public function updateAnimal(int $id, array $body): array
    {
        $existing = $this->animal($id);
        if (!$existing) {
            throw new FarmStoreError(404, 'Animal not found.');
        }
        $this->assertFresh($existing, $body);

        $payload = $this->animalPayload($body, $existing);
        if ((string) $existing['eid'] !== '' && strcasecmp((string) $existing['eid'], (string) $payload['eid']) !== 0) {
            $payload['tag_history'][] = [
                'eid' => mb_substr((string) $existing['eid'], 0, 40),
                'replaced_on' => $this->farmToday(),
            ];
            $payload['tag_history'] = array_slice($payload['tag_history'], -50);
        }

        if (in_array($payload['status'], ['sold', 'dead', 'transferred'], true) && $payload['status'] !== $existing['status']) {
            $kind = match ($payload['status']) {
                'sold' => 'sale',
                'dead' => 'death',
                default => 'transfer',
            };
            $this->assertWithdrawalClear($existing, $kind, $payload['status_date'] ?: $this->farmToday(), $body);
        }

        if ($payload['area_id'] !== null) {
            $area = $this->feature($payload['area_id']);
            if (!$area || !$this->isAnimalArea($area)) {
                throw new FarmStoreError(400, 'Animals can only go in a pasture, crop, garden or other area.');
            }
        }

        $lat = $existing['lat'];
        $lng = $existing['lng'];
        $hasCoords = false;
        if (array_key_exists('lat', $body) || array_key_exists('lng', $body)) {
            $rawLat = $body['lat'] ?? null;
            $rawLng = $body['lng'] ?? null;
            if (($rawLat === null || $rawLat === '') && ($rawLng === null || $rawLng === '')) {
                $lat = null;
                $lng = null;
            } elseif (is_numeric($rawLat) && is_numeric($rawLng)) {
                $lat = (float) $rawLat;
                $lng = (float) $rawLng;
                $hasCoords = true;
            } else {
                throw new FarmStoreError(400, 'Enter both latitude and longitude, or leave both empty.');
            }
        }
        $areaChanged = $payload['area_id'] !== $existing['area_id'];
        $sinceGiven = array_key_exists('area_since', $body) && trim((string) $body['area_since']) !== '';
        if ($areaChanged && !$sinceGiven) {
            $payload['area_since'] = $payload['area_id'] !== null ? $this->farmToday() : null;
        }

        if ($areaChanged && !$hasCoords && $payload['area_id'] !== null) {
            [$lat, $lng] = $this->placementInArea($this->feature($payload['area_id']), $id);
        }

        $stmt = $this->pdo->prepare(
            "UPDATE `{$this->livestock}` SET
                eid = ?, name = ?, species = ?, sex = ?, dob = ?, weight_kg = ?, target_weight_kg = ?,
                health = ?, health_notes = ?, area_id = ?, lat = ?, lng = ?, area_since = ?, move_on = ?,
                status = ?, status_date = ?, status_note = ?, dam_id = ?, sire_id = ?, tag_history = ?, version = version + 1
             WHERE id = ? AND farm_id = ?"
        );
        $stmt->execute([
            $payload['eid'],
            $payload['name'],
            $payload['species'],
            $payload['sex'],
            $payload['dob'],
            $payload['weight_kg'],
            $payload['target_weight_kg'],
            $payload['health'],
            $payload['health_notes'],
            $payload['area_id'],
            $lat,
            $lng,
            $payload['area_since'],
            $payload['move_on'],
            $payload['status'],
            $payload['status_date'],
            $payload['status_note'],
            $payload['dam_id'],
            $payload['sire_id'],
            $payload['tag_history'] ? json_encode($payload['tag_history'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null,
            $id,
            $this->farmId,
        ]);

        if ($areaChanged) {
            $this->insertMovement($id, [
                'move_date' => $payload['area_since'] ?? $this->farmToday(),
                'kind' => 'move',
                'from_area_id' => $existing['area_id'],
                'to_area_id' => $payload['area_id'],
                'note' => 'Area move',
            ]);
        }
        if ($areaChanged && $payload['area_id'] !== null) {
            $this->clearAreaRest((int) $payload['area_id']);
        }
        if ($areaChanged && $existing['area_id'] !== null) {
            $this->markAreaLeft((int) $existing['area_id']);
        }

        $label = $this->animalLabel($payload);
        $coordsChanged = $existing['lat'] !== $lat || $existing['lng'] !== $lng;
        $fieldChanges = [];
        foreach (['eid', 'name', 'species', 'sex', 'dob', 'weight_kg', 'target_weight_kg', 'health', 'health_notes', 'move_on', 'status', 'status_date', 'status_note', 'dam_id', 'sire_id'] as $field) {
            if ((string) ($existing[$field] ?? '') !== (string) ($payload[$field] ?? '')) {
                $fieldChanges[] = $field === 'health_notes' ? 'health notes' : str_replace('_', ' ', $field);
            }
        }

        $details = json_encode(['before' => $existing], JSON_UNESCAPED_SLASHES) ?: null;
        if ($areaChanged) {
            $from = $this->areaLabel($existing['area_id']);
            $to = $this->areaLabel($payload['area_id']);
            $this->log('animal', $id, 'move', "Moved {$label} from {$from} to {$to}.", $details);
        } elseif ($coordsChanged) {
            $this->log('animal', $id, 'move', "Moved {$label} within " . $this->areaLabel($payload['area_id']) . '.', $details);
        }
        if ($fieldChanges) {
            $this->log('animal', $id, 'update', "Changed " . implode(', ', array_slice($fieldChanges, 0, 4)) . " for {$label}.", $details);
        }

        return $this->animal($id);
    }

    private function clearAreaRest(int $areaId): void
    {
        $stmt = $this->pdo->prepare("UPDATE `{$this->features}` SET rest_since = NULL WHERE id = ? AND farm_id = ?");
        $stmt->execute([$areaId, $this->farmId]);
    }

    /** Start the rest clock when the last animal leaves an area. */
    private function markAreaLeft(int $areaId): void
    {
        $left = $this->pdo->prepare(
            "SELECT COUNT(*) FROM `{$this->livestock}` WHERE farm_id = ? AND area_id = ? AND deleted_at IS NULL"
        );
        $left->execute([$this->farmId, $areaId]);
        if ((int) $left->fetchColumn() === 0) {
            $rest = $this->pdo->prepare(
                "UPDATE `{$this->features}` SET rest_since = ? WHERE id = ? AND farm_id = ?"
            );
            $rest->execute([$this->farmToday(), $areaId, $this->farmId]);
        }
    }

    public function deleteAnimal(int $id): void
    {
        $animal = $this->animal($id);
        if (!$animal) {
            throw new FarmStoreError(404, 'Animal not found.');
        }
        $stmt = $this->pdo->prepare(
            "UPDATE `{$this->livestock}` SET deleted_at = NOW() WHERE id = ? AND farm_id = ?"
        );
        $stmt->execute([$id, $this->farmId]);
        $this->log('animal', $id, 'delete', 'Moved ' . $this->animalLabel($animal) . ' to the bin.');
    }

    public function restoreAnimal(int $id): array
    {
        $animal = $this->animal($id, true);
        if (!$animal || $animal['deleted_at'] === null) {
            throw new FarmStoreError(404, 'That animal is not in the bin.');
        }
        $stmt = $this->pdo->prepare(
            "UPDATE `{$this->livestock}` SET deleted_at = NULL WHERE id = ? AND farm_id = ?"
        );
        $stmt->execute([$id, $this->farmId]);

        if ($animal['area_id'] !== null && !$this->feature($animal['area_id'])) {
            $clear = $this->pdo->prepare("UPDATE `{$this->livestock}` SET area_id = NULL WHERE id = ? AND farm_id = ?");
            $clear->execute([$id, $this->farmId]);
        }
        $this->log('animal', $id, 'restore', 'Restored ' . $this->animalLabel($animal) . ' from the bin.');
        return $this->animal($id);
    }

    public function purgeAnimal(int $id): void
    {
        $animal = $this->animal($id, true);
        if (!$animal) {
            throw new FarmStoreError(404, 'Animal not found.');
        }
        $this->removePhotoFilesForEntity('animal', $id);
        $stmt = $this->pdo->prepare("DELETE FROM `{$this->livestock}` WHERE id = ? AND farm_id = ?");
        $stmt->execute([$id, $this->farmId]);
        $this->log('animal', $id, 'purge', 'Permanently deleted ' . $this->animalLabel($animal) . '.');
    }

    private function animalPayload(array $body, ?array $existing = null): array
    {
        $eid = array_key_exists('eid', $body)
            ? trim((string) $body['eid'])
            : ($existing['eid'] ?? '');
        if ($eid === '') {
            throw new FarmStoreError(400, 'eID is required.');
        }
        if (mb_strlen($eid) > 40) {
            throw new FarmStoreError(400, 'eID is too long.');
        }

        $rawWeight = array_key_exists('weight_kg', $body)
            ? $body['weight_kg']
            : ($existing['weight_kg'] ?? null);
        if ($rawWeight === null || $rawWeight === '' || $rawWeight === false) {
            $weight = null;
        } elseif (!is_numeric($rawWeight) || (float) $rawWeight < 0) {
            throw new FarmStoreError(400, 'Weight must be a positive number.');
        } else {
            $weight = (float) $rawWeight;
        }
        $rawTarget = array_key_exists('target_weight_kg', $body)
            ? $body['target_weight_kg']
            : ($existing['target_weight_kg'] ?? null);
        if ($rawTarget === null || $rawTarget === '' || $rawTarget === false) {
            $targetWeight = null;
        } elseif (!is_numeric($rawTarget) || (float) $rawTarget < 0) {
            throw new FarmStoreError(400, 'Target weight must be a positive number.');
        } else {
            $targetWeight = (float) $rawTarget;
        }

        $rawArea = array_key_exists('area_id', $body)
            ? $body['area_id']
            : ($existing['area_id'] ?? null);
        if ($rawArea === null || $rawArea === '') {
            $areaId = null;
        } elseif (!is_numeric($rawArea)) {
            throw new FarmStoreError(400, 'Area is not valid.');
        } else {
            $areaId = (int) $rawArea;
        }

        $health = $body['health'] ?? $existing['health'] ?? 'healthy';
        if (!in_array($health, self::HEALTH, true)) {
            $health = 'healthy';
        }

        $text = static fn (string $key, string $fallback = ''): string =>
            array_key_exists($key, $body) ? trim((string) $body[$key]) : (string) ($existing[$key] ?? $fallback);

        $dateOrNull = function (string $key) use ($body, $existing): ?string {
            $raw = array_key_exists($key, $body) ? $body[$key] : ($existing[$key] ?? null);
            $value = trim((string) ($raw ?? ''));
            if ($value === '') {
                return null;
            }
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
            if (!$date || $date->format('Y-m-d') !== $value) {
                throw new FarmStoreError(400, 'Use a valid date for ' . str_replace('_', ' ', $key) . '.');
            }
            return $value;
        };

        $status = $text('status', 'active');
        if (!in_array($status, self::ANIMAL_STATUSES, true)) {
            $status = 'active';
        }
        $parentId = function (string $key) use ($body, $existing): ?int {
            $raw = array_key_exists($key, $body) ? $body[$key] : ($existing[$key] ?? null);
            if ($raw === null || $raw === '') {
                return null;
            }
            if (!is_numeric($raw) || (int) $raw <= 0) {
                throw new FarmStoreError(400, 'Choose a valid parent animal.');
            }
            $parent = (int) $raw;
            if ($existing !== null && $parent === (int) ($existing['id'] ?? 0)) {
                throw new FarmStoreError(400, 'An animal cannot be its own parent.');
            }
            $check = $this->pdo->prepare(
                "SELECT COUNT(*) FROM `{$this->livestock}` WHERE id = ? AND farm_id = ? AND deleted_at IS NULL"
            );
            $check->execute([$parent, $this->farmId]);
            if ((int) $check->fetchColumn() === 0) {
                throw new FarmStoreError(400, 'Choose a parent animal from this farm.');
            }
            return $parent;
        };

        $rawTagHistory = array_key_exists('tag_history', $body) ? $body['tag_history'] : ($existing['tag_history'] ?? []);
        $tagHistory = [];
        foreach (is_array($rawTagHistory) ? $rawTagHistory : [] as $tagEntry) {
            if (is_string($tagEntry)) {
                $oldEid = trim($tagEntry);
                $replacedOn = '';
            } elseif (is_array($tagEntry)) {
                $oldEid = trim((string) ($tagEntry['eid'] ?? ''));
                $replacedOn = trim((string) ($tagEntry['replaced_on'] ?? ''));
            } else {
                continue;
            }
            if ($oldEid === '') {
                continue;
            }
            $tagHistory[] = ['eid' => mb_substr($oldEid, 0, 40), 'replaced_on' => mb_substr($replacedOn, 0, 10)];
            if (count($tagHistory) >= 50) {
                break;
            }
        }

        return [
            'eid' => $eid,
            'name' => mb_substr($text('name'), 0, 80),
            'species' => mb_substr($text('species', 'Cattle'), 0, 40) ?: 'Cattle',
            'sex' => mb_substr($text('sex'), 0, 20),
            'dob' => mb_substr($text('dob'), 0, 10),
            'weight_kg' => $weight,
            'target_weight_kg' => $targetWeight,
            'health' => $health,
            'health_notes' => mb_substr($text('health_notes'), 0, 2000),
            'area_id' => $areaId,
            'area_since' => $dateOrNull('area_since'),
            'move_on' => $dateOrNull('move_on'),
            'status' => $status,
            'status_date' => $dateOrNull('status_date'),
            'status_note' => mb_substr($text('status_note'), 0, 240),
            'dam_id' => $parentId('dam_id'),
            'sire_id' => $parentId('sire_id'),
            'tag_history' => $tagHistory,
        ];
    }

    private function isAnimalArea(array $area): bool
    {
        return in_array($area['category'], self::ANIMAL_CATEGORIES, true);
    }

    private function placementInArea(array $area, ?int $excludeId = null): array
    {
        if ($excludeId !== null) {
            $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM `{$this->livestock}` WHERE area_id = ? AND id != ?");
            $stmt->execute([$area['id'], $excludeId]);
        } else {
            $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM `{$this->livestock}` WHERE area_id = ?");
            $stmt->execute([$area['id']]);
        }
        $count = (int) $stmt->fetchColumn();
        return spread_position(polygon_centroid($area['points']), $count, $count + 1);
    }

    private function insertAnimal(array $payload): int
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$this->livestock}`
                (farm_id, eid, name, species, sex, dob, weight_kg, target_weight_kg, health, health_notes, area_id, lat, lng, area_since, move_on, status, status_date, status_note, dam_id, sire_id, tag_history)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([
            $this->farmId,
            $payload['eid'],
            $payload['name'],
            $payload['species'],
            $payload['sex'],
            $payload['dob'],
            $payload['weight_kg'],
            $payload['target_weight_kg'] ?? null,
            $payload['health'],
            $payload['health_notes'],
            $payload['area_id'],
            $payload['lat'],
            $payload['lng'],
            $payload['area_since'] ?? null,
            $payload['move_on'] ?? null,
            $payload['status'] ?? 'active',
            $payload['status_date'] ?? null,
            $payload['status_note'] ?? '',
            $payload['dam_id'] ?? null,
            $payload['sire_id'] ?? null,
            !empty($payload['tag_history']) ? json_encode($payload['tag_history'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null,
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    private function animalOut(array $row): array
    {
        $row['id'] = (int) $row['id'];
        $row['farm_id'] = (int) $row['farm_id'];
        $row['area_id'] = $row['area_id'] === null ? null : (int) $row['area_id'];
        $row['weight_kg'] = $row['weight_kg'] === null ? null : (float) $row['weight_kg'];
        $row['target_weight_kg'] = isset($row['target_weight_kg']) && $row['target_weight_kg'] !== null ? (float) $row['target_weight_kg'] : null;
        $row['lat'] = $row['lat'] === null ? null : (float) $row['lat'];
        $row['lng'] = $row['lng'] === null ? null : (float) $row['lng'];
        $row['version'] = (int) $row['version'];
        $row['status'] = (string) ($row['status'] ?? 'active');
        $row['status_date'] = $row['status_date'] ?? null;
        $row['status_note'] = (string) ($row['status_note'] ?? '');
        $row['dam_id'] = isset($row['dam_id']) && $row['dam_id'] !== null ? (int) $row['dam_id'] : null;
        $row['sire_id'] = isset($row['sire_id']) && $row['sire_id'] !== null ? (int) $row['sire_id'] : null;
        $rawTags = json_decode((string) ($row['tag_history'] ?? ''), true);
        $row['tag_history'] = is_array($rawTags) ? $rawTags : [];
        return $row;
    }

    private function animalLabel(array $animal): string
    {
        return trim((string) ($animal['name'] ?? '')) !== ''
            ? (string) $animal['name']
            : (string) ($animal['eid'] ?? 'animal');
    }

    private function areaLabel(?int $areaId): string
    {
        if ($areaId === null || $areaId <= 0) {
            return 'Unassigned';
        }
        $area = $this->feature($areaId, true);
        return $area ? $area['name'] : 'Unassigned';
    }

    /* -------------------------------- trash -------------------------------- */

    public function trash(): array
    {
        $features = $this->pdo->prepare(
            "SELECT id, name, category, geometry_type, deleted_at FROM `{$this->features}`
             WHERE farm_id = ? AND deleted_at IS NOT NULL ORDER BY deleted_at DESC"
        );
        $features->execute([$this->farmId]);

        $animals = $this->pdo->prepare(
            "SELECT id, eid, name, species, deleted_at FROM `{$this->livestock}`
             WHERE farm_id = ? AND deleted_at IS NOT NULL ORDER BY deleted_at DESC"
        );
        $animals->execute([$this->farmId]);

        $records = $this->pdo->prepare(
            "SELECT r.id, r.feature_id, r.kind, r.record_date, r.note, r.deleted_at, f.name AS feature_name
             FROM `{$this->records}` r LEFT JOIN `{$this->features}` f ON f.id = r.feature_id
             WHERE r.farm_id = ? AND r.deleted_at IS NOT NULL ORDER BY r.deleted_at DESC"
        );
        $records->execute([$this->farmId]);

        $animalRecords = $this->pdo->prepare(
            "SELECT r.id, r.animal_id, r.kind, r.record_date, r.note, r.medicine, r.deleted_at,
                    a.name AS animal_name, a.eid AS animal_eid
             FROM `{$this->animalRecords}` r LEFT JOIN `{$this->livestock}` a ON a.id = r.animal_id
             WHERE r.farm_id = ? AND r.deleted_at IS NOT NULL ORDER BY r.deleted_at DESC"
        );
        $animalRecords->execute([$this->farmId]);

        $reminders = $this->pdo->prepare(
            "SELECT id, title, kind, due_on, deleted_at FROM `{$this->reminders}`
             WHERE farm_id = ? AND deleted_at IS NOT NULL ORDER BY deleted_at DESC"
        );
        $reminders->execute([$this->farmId]);

        return [
            'features' => array_map(static fn (array $row): array => [
                'id' => (int) $row['id'],
                'name' => $row['name'],
                'category' => $row['category'],
                'geometry_type' => $row['geometry_type'],
                'deleted_at' => $row['deleted_at'],
            ], $features->fetchAll()),
            'animals' => array_map(static fn (array $row): array => [
                'id' => (int) $row['id'],
                'eid' => $row['eid'],
                'name' => $row['name'],
                'species' => $row['species'],
                'deleted_at' => $row['deleted_at'],
            ], $animals->fetchAll()),
            'records' => array_map(static fn (array $row): array => [
                'id' => (int) $row['id'], 'feature_id' => (int) $row['feature_id'],
                'feature_name' => (string) ($row['feature_name'] ?? ''), 'kind' => $row['kind'],
                'record_date' => $row['record_date'], 'note' => $row['note'],
                'yield_amount' => $row['yield_amount'] === null ? null : (float) $row['yield_amount'],
                'yield_unit' => (string) ($row['yield_unit'] ?? ''),
                'deleted_at' => $row['deleted_at'],
            ], $records->fetchAll()),
            'animal_records' => array_map(static fn (array $row): array => [
                'id' => (int) $row['id'], 'animal_id' => (int) $row['animal_id'],
                'animal_name' => (string) ($row['animal_name'] ?? ''), 'animal_eid' => (string) ($row['animal_eid'] ?? ''),
                'kind' => $row['kind'], 'record_date' => $row['record_date'], 'note' => $row['note'],
                'medicine' => (string) ($row['medicine'] ?? ''), 'deleted_at' => $row['deleted_at'],
            ], $animalRecords->fetchAll()),
            'reminders' => array_map(static fn (array $row): array => [
                'id' => (int) $row['id'], 'title' => $row['title'], 'kind' => $row['kind'],
                'due_on' => $row['due_on'], 'deleted_at' => $row['deleted_at'],
            ], $reminders->fetchAll()),
        ];
    }

    /* ------------------------------- records ------------------------------- */

    public function records(?int $featureId = null, ?int $page = null, ?int $perPage = null, ?int $sectionId = null): array
    {
        $where = "FROM `{$this->records}` r JOIN `{$this->features}` f ON f.id = r.feature_id
                LEFT JOIN `{$this->equipment}` e ON e.id = r.equipment_id AND e.farm_id = r.farm_id
                WHERE r.farm_id = ? AND r.deleted_at IS NULL";
        $params = [$this->farmId];
        if ($featureId !== null) {
            $where .= ' AND r.feature_id = ?';
            $params[] = $featureId;
        }
        if ($sectionId !== null) {
            $where .= ' AND r.section_id = ?';
            $params[] = $sectionId;
        }
        $order = ' ORDER BY COALESCE(r.record_date, DATE(r.created_at)) DESC, r.id DESC';
        $shared = $this->shareLayers !== null && count($this->shareLayers) > 0;
        $window = $shared ? null : $this->pageWindow($page, $perPage);
        $sql = 'SELECT r.*, f.name AS feature_name, e.name AS equipment_name, (SELECT p.thumb_url FROM `' . $this->photos . "` p WHERE p.farm_id = r.farm_id AND p.entity_type = 'record' AND p.entity_id = r.id AND p.deleted_at IS NULL ORDER BY p.id DESC LIMIT 1) AS photo_thumb " . $where;
        $total = 0;
        if ($window !== null) {
            $total = $this->countRows("SELECT COUNT(*) FROM `{$this->records}` r JOIN `{$this->features}` f ON f.id = r.feature_id WHERE r.farm_id = ? AND r.deleted_at IS NULL"
                . ($featureId !== null ? ' AND r.feature_id = ?' : '')
                . ($sectionId !== null ? ' AND r.section_id = ?' : ''), $params);
            $sql .= $order . ' LIMIT ' . $window[1] . ' OFFSET ' . $window[2];
        } else {
            $sql .= $order;
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $this->scopeRecordRows($this->recordOuts($stmt->fetchAll()));
        return $window !== null ? $this->pagedFromSql($rows, $total, $window) : ($shared ? $this->paged($rows, $page, $perPage) : $rows);
    }

    /** Apply share limits to record rows. */
    private function scopeRecordRows(array $rows): array
    {
        if ($this->shareLayers !== null && count($this->shareLayers) > 0) {
            $allowed = [];
            foreach ($this->features() as $featureRow) {
                $allowed[(int) $featureRow['id']] = true;
            }
            $rows = array_values(array_filter($rows, static fn (array $row): bool => isset($allowed[$row['feature_id']])));
        }
        if ($this->shareHideNotes) {
            foreach ($rows as &$row) {
                $row['note'] = '';
            }
            unset($row);
        }
        return $rows;
    }

    /** Shape record rows and load issue photos in one query. */
    private function recordOuts(array $rows): array
    {
        $issueIds = [];
        foreach ($rows as $row) {
            if (($row['kind'] ?? '') === 'issue' && (int) ($row['id'] ?? 0) > 0) {
                $issueIds[] = (int) $row['id'];
            }
        }
        $photos = $this->recordPhotosFor($issueIds);
        return array_map(
            fn (array $row): array => $this->recordOut($row, $photos[(int) ($row['id'] ?? 0)] ?? []),
            $rows,
        );
    }

    /** Shape one record row for the API and reports. */
    private function recordOut(array $row, array $photos = []): array
    {
        return [
            'id' => (int) $row['id'],
            'feature_id' => (int) $row['feature_id'],
            'feature_name' => $row['feature_name'],
            'kind' => $row['kind'],
            'record_date' => $row['record_date'],
            'note' => $row['note'],
            'yield_amount' => $row['yield_amount'] === null ? null : (float) $row['yield_amount'],
            'yield_unit' => (string) ($row['yield_unit'] ?? ''),
            'product' => (string) ($row['product'] ?? ''),
            'rate' => (string) ($row['rate'] ?? ''),
            'reentry_until' => $row['reentry_until'] ?? null,
            'harvest_withhold_until' => $row['harvest_withhold_until'] ?? null,
            'issue_type' => (string) ($row['issue_type'] ?? ''),
            'severity' => (string) ($row['severity'] ?? ''),
            'issue_status' => (string) ($row['issue_status'] ?? ''),
            'lat' => isset($row['lat']) && $row['lat'] !== null ? (float) $row['lat'] : null,
            'lng' => isset($row['lng']) && $row['lng'] !== null ? (float) $row['lng'] : null,
            'chemical_id' => isset($row['chemical_id']) && $row['chemical_id'] !== null ? (int) $row['chemical_id'] : null,
            'chemical_qty' => (float) ($row['chemical_qty'] ?? 0),
            'pest_name' => (string) ($row['pest_name'] ?? ''),
            'pest_count' => isset($row['pest_count']) && $row['pest_count'] !== null ? (int) $row['pest_count'] : null,
            'affected_pct' => isset($row['affected_pct']) && $row['affected_pct'] !== null ? (float) $row['affected_pct'] : null,
            'follow_up_on' => $row['follow_up_on'] ?? null,
            'follow_up_reminder_id' => isset($row['follow_up_reminder_id']) && $row['follow_up_reminder_id'] !== null ? (int) $row['follow_up_reminder_id'] : null,
            'section_id' => isset($row['section_id']) && $row['section_id'] !== null ? (int) $row['section_id'] : null,
            'equipment_id' => isset($row['equipment_id']) && $row['equipment_id'] !== null ? (int) $row['equipment_id'] : null,
            'equipment_name' => (string) ($row['equipment_name'] ?? ''),
            'operator' => (string) ($row['operator'] ?? ''),
            'hours_used' => isset($row['hours_used']) && $row['hours_used'] !== null ? (float) $row['hours_used'] : null,
            'photo_thumb' => (string) ($row['photo_thumb'] ?? ''),
            'photos' => ($row['kind'] ?? '') === 'issue' ? $photos : [],
            'version' => (int) ($row['version'] ?? 1),
            'created_at' => $row['created_at'],
        ];
    }

    /** Live photos for several records, oldest first, so pest records can show before and after. */
    private function recordPhotosFor(array $recordIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $recordIds), static fn (int $id): bool => $id > 0)));
        if (!$ids) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT id, entity_id, caption, data_url, thumb_url, taken_at, created_at FROM `{$this->photos}`
             WHERE farm_id = ? AND entity_type = 'record' AND entity_id IN ({$marks}) AND deleted_at IS NULL ORDER BY id ASC"
        );
        $stmt->execute([$this->farmId, ...$ids]);
        $out = [];
        foreach ($stmt->fetchAll() as $photo) {
            $recordId = (int) $photo['entity_id'];
            $out[$recordId][] = [
                'id' => (int) $photo['id'],
                'caption' => (string) $photo['caption'],
                'data_url' => (string) $photo['data_url'],
                'thumb_url' => (string) ($photo['thumb_url'] ?? ''),
                'taken_at' => $photo['taken_at'],
                'created_at' => $photo['created_at'],
            ];
        }
        return $out;
    }

    /** All open and in-progress scouting issues for this farm, without paging. */
    public function openIssues(): array
    {
        return array_values(array_filter(
            $this->issueRows(),
            static fn (array $row): bool => ($row['issue_status'] ?? '') !== 'resolved'
        ));
    }

    /** Spray and fertiliser records whose re-entry or harvest withholding date is today or later. */
    public function activeWithholdings(): array
    {
        $today = $this->farmToday();
        $sql = "SELECT r.*, f.name AS feature_name, (SELECT p.thumb_url FROM `{$this->photos}` p WHERE p.farm_id = r.farm_id AND p.entity_type = 'record' AND p.entity_id = r.id AND p.deleted_at IS NULL ORDER BY p.id DESC LIMIT 1) AS photo_thumb
                FROM `{$this->records}` r JOIN `{$this->features}` f ON f.id = r.feature_id AND f.farm_id = r.farm_id AND f.deleted_at IS NULL
                WHERE r.farm_id = ? AND r.deleted_at IS NULL AND r.kind IN ('spray', 'fertiliser', 'issue')
                    AND ((r.reentry_until IS NOT NULL AND r.reentry_until >= ?)
                        OR (r.harvest_withhold_until IS NOT NULL AND r.harvest_withhold_until >= ?))
                ORDER BY f.name ASC, COALESCE(r.record_date, DATE(r.created_at)) DESC, r.id DESC";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$this->farmId, $today, $today]);
        return $this->scopeRecordRows($this->recordOuts($stmt->fetchAll()));
    }

    /** All active scouting issues with feature names and photo thumbnails. */
    private function issueRows(): array
    {
        $sql = "SELECT r.*, f.name AS feature_name, (SELECT p.thumb_url FROM `{$this->photos}` p WHERE p.farm_id = r.farm_id AND p.entity_type = 'record' AND p.entity_id = r.id AND p.deleted_at IS NULL ORDER BY p.id DESC LIMIT 1) AS photo_thumb
                FROM `{$this->records}` r JOIN `{$this->features}` f ON f.id = r.feature_id AND f.farm_id = r.farm_id AND f.deleted_at IS NULL
                WHERE r.farm_id = ? AND r.deleted_at IS NULL AND r.kind = 'issue'
                ORDER BY COALESCE(r.record_date, DATE(r.created_at)) DESC, r.id DESC";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$this->farmId]);
        return $this->scopeRecordRows($this->recordOuts($stmt->fetchAll()));
    }

    /** Scouting issues with optional filters, for the issues report. */
    public function issueReport(?string $from = null, ?string $to = null, ?string $type = null, ?string $severity = null, ?string $status = null, ?int $areaId = null): array
    {
        $dateCheck = static function (?string $value, string $label): ?string {
            $value = $value === null ? '' : trim($value);
            if ($value === '') {
                return null;
            }
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
            if (!$parsed || $parsed->format('Y-m-d') !== $value) {
                throw new FarmStoreError(400, 'Use a valid ' . $label . ' date in YYYY-MM-DD form.');
            }
            return $value;
        };
        $from = $dateCheck($from, 'start');
        $to = $dateCheck($to, 'end');
        if ($from !== null && $to !== null && $from > $to) {
            throw new FarmStoreError(400, 'The start date must be on or before the end date.');
        }
        $type = $type === null ? '' : trim($type);
        if ($type !== '' && !in_array($type, self::ISSUE_TYPES, true)) {
            throw new FarmStoreError(400, 'Choose a valid issue type.');
        }
        $severity = $severity === null ? '' : trim($severity);
        if ($severity !== '' && !in_array($severity, self::ISSUE_SEVERITIES, true)) {
            throw new FarmStoreError(400, 'Choose a valid issue severity.');
        }
        $status = $status === null ? '' : trim($status);
        if ($status !== '' && !in_array($status, self::ISSUE_STATUSES, true)) {
            throw new FarmStoreError(400, 'Choose a valid issue status.');
        }
        $areaId = $areaId !== null && $areaId > 0 ? $areaId : null;
        $items = [];
        $totals = [
            'total' => 0, 'open' => 0, 'in_progress' => 0, 'resolved' => 0,
            'high' => 0, 'medium' => 0, 'low' => 0,
        ];
        foreach ($this->issueRows() as $row) {
            $date = (string) (($row['record_date'] ?? '') ?: substr((string) ($row['created_at'] ?? ''), 0, 10));
            if ($from !== null && $date < $from) {
                continue;
            }
            if ($to !== null && $date > $to) {
                continue;
            }
            if ($areaId !== null && (int) $row['feature_id'] !== $areaId) {
                continue;
            }
            if ($type !== '' && (string) ($row['issue_type'] ?? '') !== $type) {
                continue;
            }
            if ($severity !== '' && (string) ($row['severity'] ?? '') !== $severity) {
                continue;
            }
            if ($status !== '' && (string) ($row['issue_status'] ?? '') !== $status) {
                continue;
            }
            $items[] = $row;
            $totals['total'] += 1;
            $issueStatus = (string) ($row['issue_status'] ?? '');
            if (in_array($issueStatus, self::ISSUE_STATUSES, true)) {
                $totals[$issueStatus] += 1;
            }
            $issueSeverity = (string) ($row['severity'] ?? '');
            if (in_array($issueSeverity, ['high', 'medium', 'low'], true)) {
                $totals[$issueSeverity] += 1;
            }
        }
        return [
            'from' => $from,
            'to' => $to,
            'type' => $type,
            'severity' => $severity,
            'status' => $status,
            'area_id' => $areaId,
            'items' => $items,
            'totals' => $totals,
        ];
    }

    private function optionalDate(array $body, string $key, ?array $existing = null): ?string
    {
        $raw = array_key_exists($key, $body) ? $body[$key] : ($existing[$key] ?? null);
        if ($raw === null || trim((string) $raw) === '') {
            return null;
        }
        $value = trim((string) $raw);
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (!$parsed || $parsed->format('Y-m-d') !== $value) {
            throw new FarmStoreError(400, 'Use a valid date in YYYY-MM-DD form.');
        }
        return $value;
    }

    /** Optional monitoring section for a record, kept inside the record feature. */
    private function recordSectionId(array $body, int $featureId, ?array $existing = null): ?int
    {
        $raw = array_key_exists('section_id', $body) ? $body['section_id'] : ($existing['section_id'] ?? null);
        if ($raw === null || $raw === '' || (int) $raw <= 0) {
            return null;
        }
        $section = $this->sectionById((int) $raw);
        if ((int) $section['feature_id'] !== $featureId) {
            throw new FarmStoreError(400, 'Choose a section in the selected area.');
        }
        return (int) $section['id'];
    }

    /** Product, rate, re-entry, withholding, treatment and scouting fields for a record. */
    private function recordExtras(array $body, string $kind, ?array $existing = null): array
    {
        $productKind = in_array($kind, ['spray', 'fertiliser', 'issue'], true);
        $rawProduct = array_key_exists('product', $body) ? $body['product'] : ($existing['product'] ?? '');
        $chemicalId = null;
        $rawChemical = array_key_exists('chemical_id', $body) ? $body['chemical_id'] : ($existing['chemical_id'] ?? null);
        if ($productKind && $rawChemical !== null && $rawChemical !== '' && (int) $rawChemical > 0) {
            try {
                $chemical = $this->stockById('chemical', (int) $rawChemical);
            } catch (FarmStoreError) {
                throw new FarmStoreError(400, 'Choose a chemical from stock.');
            }
            $chemicalId = (int) $chemical['id'];
            $chemicalChanged = array_key_exists('chemical_id', $body)
                && (int) ($existing['chemical_id'] ?? 0) !== $chemicalId;
            if (trim((string) $rawProduct) === '' || ($chemicalChanged && !array_key_exists('product', $body))) {
                $rawProduct = $chemical['name'];
            }
        }
        $product = $productKind ? mb_substr(trim((string) $rawProduct), 0, 120) : '';
        $rate = $productKind ? mb_substr(trim((string) ($body['rate'] ?? $existing['rate'] ?? '')), 0, 120) : '';
        $reentry = $productKind ? $this->optionalDate($body, 'reentry_until', $existing) : null;
        $withhold = $productKind ? $this->optionalDate($body, 'harvest_withhold_until', $existing) : null;
        $rawQty = array_key_exists('chemical_qty', $body) ? $body['chemical_qty'] : ($existing['chemical_qty'] ?? 0);
        if (!$productKind || $rawQty === null || trim((string) $rawQty) === '') {
            $chemicalQty = 0.0;
        } elseif (!is_numeric($rawQty) || (float) $rawQty < 0 || (float) $rawQty > 100000) {
            throw new FarmStoreError(400, 'Enter a chemical quantity from 0 to 100000.');
        } else {
            $chemicalQty = round((float) $rawQty, 3);
        }
        $isIssue = $kind === 'issue';
        $issueType = '';
        $severity = '';
        $status = '';
        $lat = null;
        $lng = null;
        $pestName = '';
        $pestCount = null;
        $affectedPct = null;
        $followUp = null;
        if ($isIssue) {
            $issueType = (string) ($body['issue_type'] ?? $existing['issue_type'] ?? 'Other');
            if (!in_array($issueType, self::ISSUE_TYPES, true)) {
                $issueType = 'Other';
            }
            $severity = (string) ($body['severity'] ?? $existing['severity'] ?? 'medium');
            if (!in_array($severity, self::ISSUE_SEVERITIES, true)) {
                $severity = 'medium';
            }
            $status = (string) ($body['issue_status'] ?? $existing['issue_status'] ?? 'open');
            if (!in_array($status, self::ISSUE_STATUSES, true)) {
                $status = 'open';
            }
            $pestName = mb_substr(trim((string) ($body['pest_name'] ?? $existing['pest_name'] ?? '')), 0, 120);
            $rawCount = array_key_exists('pest_count', $body) ? $body['pest_count'] : ($existing['pest_count'] ?? null);
            if ($rawCount !== null && trim((string) $rawCount) !== '') {
                if (!is_numeric($rawCount) || (int) $rawCount < 0 || (int) $rawCount > 1000000) {
                    throw new FarmStoreError(400, 'Enter a pest count from 0 to 1000000.');
                }
                $pestCount = (int) $rawCount;
            }
            $rawAffected = array_key_exists('affected_pct', $body) ? $body['affected_pct'] : ($existing['affected_pct'] ?? null);
            if ($rawAffected !== null && trim((string) $rawAffected) !== '') {
                if (!is_numeric($rawAffected) || (float) $rawAffected < 0 || (float) $rawAffected > 100) {
                    throw new FarmStoreError(400, 'Enter an affected area from 0 to 100 percent.');
                }
                $affectedPct = round((float) $rawAffected, 2);
            }
            $followUp = $this->optionalDate($body, 'follow_up_on', $existing);
            $rawLat = array_key_exists('lat', $body) ? $body['lat'] : ($existing['lat'] ?? null);
            $rawLng = array_key_exists('lng', $body) ? $body['lng'] : ($existing['lng'] ?? null);
            if ($rawLat !== null && $rawLat !== '' && $rawLng !== null && $rawLng !== '') {
                if (!is_numeric($rawLat) || !is_numeric($rawLng) || abs((float) $rawLat) > 85 || abs((float) $rawLng) > 180) {
                    throw new FarmStoreError(400, 'Enter a valid latitude and longitude.');
                }
                $lat = round((float) $rawLat, 7);
                $lng = round((float) $rawLng, 7);
            }
        }
        $rawEquipment = array_key_exists('equipment_id', $body) ? $body['equipment_id'] : ($existing['equipment_id'] ?? null);
        $equipmentId = null;
        if ($rawEquipment !== null && $rawEquipment !== '' && (int) $rawEquipment > 0) {
            try {
                $this->equipmentById((int) $rawEquipment);
                $equipmentId = (int) $rawEquipment;
            } catch (FarmStoreError) {
                throw new FarmStoreError(400, 'Choose a machine from the equipment list.');
            }
        }
        $operator = mb_substr(trim((string) ($body['operator'] ?? $existing['operator'] ?? '')), 0, 80);
        $rawHours = array_key_exists('hours_used', $body) ? $body['hours_used'] : ($existing['hours_used'] ?? null);
        $hoursUsed = null;
        if ($rawHours !== null && trim((string) $rawHours) !== '') {
            if (!is_numeric($rawHours) || (float) $rawHours < 0 || (float) $rawHours > 1000000) {
                throw new FarmStoreError(400, 'Enter hours used from 0 to 1000000.');
            }
            $hoursUsed = round((float) $rawHours, 2);
        }
        return [
            'product' => $product, 'rate' => $rate,
            'reentry_until' => $reentry, 'harvest_withhold_until' => $withhold,
            'issue_type' => $issueType, 'severity' => $severity, 'issue_status' => $status,
            'lat' => $lat, 'lng' => $lng, 'chemical_id' => $chemicalId, 'chemical_qty' => $chemicalQty,
            'pest_name' => $pestName, 'pest_count' => $pestCount,
            'affected_pct' => $affectedPct, 'follow_up_on' => $followUp,
            'equipment_id' => $equipmentId, 'operator' => $operator, 'hours_used' => $hoursUsed,
        ];
    }

    public function createRecord(array $body): array
    {
        $featureId = (int) ($body['feature_id'] ?? 0);
        $feature = $this->feature($featureId);
        if (!$feature) {
            throw new FarmStoreError(404, 'Area or feature not found.');
        }
        $kind = (string) ($body['kind'] ?? 'grazing');
        if (!in_array($kind, self::RECORD_KINDS, true)) {
            throw new FarmStoreError(400, 'Unknown record type.');
        }
        $date = trim((string) ($body['record_date'] ?? ''));
        if ($date !== '') {
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
            if (!$parsed || $parsed->format('Y-m-d') !== $date) {
                throw new FarmStoreError(400, 'The record date must be a real date in YYYY-MM-DD form.');
            }
        } else {
            $date = null;
        }
        $note = mb_substr(trim((string) ($body['note'] ?? '')), 0, 2000);
        if ($note === '' && $date === null) {
            throw new FarmStoreError(400, 'Add a date or a note to the record.');
        }
        [$yieldAmount, $yieldUnit] = $this->recordYield($body, $kind);

        $extra = $this->recordExtras($body, $kind);
        $sectionId = $this->recordSectionId($body, $featureId);
        $this->assertChemicalStockAvailable($extra['chemical_id'], $extra['chemical_qty']);
        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$this->records}` (farm_id, feature_id, kind, record_date, note, yield_amount, yield_unit, product, rate, reentry_until, harvest_withhold_until, issue_type, severity, issue_status, lat, lng, chemical_id, chemical_qty, pest_name, pest_count, affected_pct, follow_up_on, section_id, equipment_id, operator, hours_used) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([
            $this->farmId, $featureId, $kind, $date, $note, $yieldAmount, $yieldUnit,
            $extra['product'], $extra['rate'], $extra['reentry_until'], $extra['harvest_withhold_until'],
            $extra['issue_type'], $extra['severity'], $extra['issue_status'], $extra['lat'], $extra['lng'],
            $extra['chemical_id'], $extra['chemical_qty'], $extra['pest_name'], $extra['pest_count'], $extra['affected_pct'],
            $extra['follow_up_on'], $sectionId, $extra['equipment_id'], $extra['operator'], $extra['hours_used'],
        ]);
        $id = (int) $this->pdo->lastInsertId();
        $this->adjustChemicalStock($extra['chemical_id'], -$extra['chemical_qty']);
        $this->syncPestFollowUp($id, $feature, $kind, $extra['issue_type'], $extra['follow_up_on'], $extra['pest_name'], $note);
        $this->log('record', $id, 'create', 'Added a ' . $kind . ' record to ' . $feature['name'] . '.', null, 'feature', $featureId);

        foreach ($this->records($featureId) as $record) {
            if ($record['id'] === $id) {
                return $record;
            }
        }
        throw new FarmStoreError(500, 'The record could not be read back.');
    }

    public function updateRecord(int $id, array $body): array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM `{$this->records}` WHERE id = ? AND farm_id = ? AND deleted_at IS NULL");
        $stmt->execute([$id, $this->farmId]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new FarmStoreError(404, 'Record not found.');
        }
        $this->assertFresh($row, $body);
        $kind = array_key_exists('kind', $body) ? (string) $body['kind'] : (string) $row['kind'];
        if (!in_array($kind, self::RECORD_KINDS, true)) {
            throw new FarmStoreError(400, 'Unknown record type.');
        }
        $date = array_key_exists('record_date', $body) ? trim((string) $body['record_date']) : (string) ($row['record_date'] ?? '');
        if ($date !== '') {
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
            if (!$parsed || $parsed->format('Y-m-d') !== $date) {
                throw new FarmStoreError(400, 'The record date must be a real date in YYYY-MM-DD form.');
            }
        } else {
            $date = null;
        }
        $note = array_key_exists('note', $body) ? mb_substr(trim((string) $body['note']), 0, 2000) : (string) $row['note'];
        if ($note === '' && $date === null) {
            throw new FarmStoreError(400, 'Add a date or a note to the record.');
        }
        [$yieldAmount, $yieldUnit] = $this->recordYield($body, $kind, $row);
        $extra = $this->recordExtras($body, $kind, $row);
        $sectionId = $this->recordSectionId($body, (int) $row['feature_id'], $row);
        $restoreQty = isset($row['chemical_id']) && (int) $row['chemical_id'] === (int) ($extra['chemical_id'] ?? 0)
            ? (float) ($row['chemical_qty'] ?? 0) : 0.0;
        $this->assertChemicalStockAvailable($extra['chemical_id'], $extra['chemical_qty'], $restoreQty);
        $update = $this->pdo->prepare(
            "UPDATE `{$this->records}` SET kind = ?, record_date = ?, note = ?, yield_amount = ?, yield_unit = ?, product = ?, rate = ?, reentry_until = ?, harvest_withhold_until = ?, issue_type = ?, severity = ?, issue_status = ?, lat = ?, lng = ?, chemical_id = ?, chemical_qty = ?, pest_name = ?, pest_count = ?, affected_pct = ?, follow_up_on = ?, section_id = ?, equipment_id = ?, operator = ?, hours_used = ?, version = version + 1 WHERE id = ? AND farm_id = ?"
        );
        $update->execute([
            $kind, $date, $note, $yieldAmount, $yieldUnit,
            $extra['product'], $extra['rate'], $extra['reentry_until'], $extra['harvest_withhold_until'],
            $extra['issue_type'], $extra['severity'], $extra['issue_status'], $extra['lat'], $extra['lng'],
            $extra['chemical_id'], $extra['chemical_qty'], $extra['pest_name'], $extra['pest_count'], $extra['affected_pct'],
            $extra['follow_up_on'], $sectionId, $extra['equipment_id'], $extra['operator'], $extra['hours_used'],
            $id, $this->farmId,
        ]);
        $this->adjustChemicalStock(isset($row['chemical_id']) && $row['chemical_id'] !== null ? (int) $row['chemical_id'] : null, (float) ($row['chemical_qty'] ?? 0));
        $this->adjustChemicalStock($extra['chemical_id'], -$extra['chemical_qty']);
        $feature = $this->feature((int) $row['feature_id']);
        if ($feature) {
            $this->syncPestFollowUp($id, $feature, $kind, $extra['issue_type'], $extra['follow_up_on'], $extra['pest_name'], $note);
        }
        $before = [
            'feature_id' => (int) $row['feature_id'], 'kind' => $row['kind'],
            'record_date' => $row['record_date'], 'note' => $row['note'],
            'yield_amount' => $row['yield_amount'] === null ? null : (float) $row['yield_amount'],
            'yield_unit' => (string) ($row['yield_unit'] ?? ''),
            'version' => (int) ($row['version'] ?? 1),
        ];
        $this->log(
            'record', $id, 'update', 'Changed a ' . $kind . ' record.',
            (string) json_encode(['before' => $before], JSON_UNESCAPED_SLASHES), 'feature', (int) $row['feature_id']
        );
        foreach ($this->records((int) $row['feature_id']) as $record) {
            if ($record['id'] === $id) {
                return $record;
            }
        }
        throw new FarmStoreError(500, 'The record could not be read back.');
    }

    public function deleteRecord(int $id): void
    {
        $stmt = $this->pdo->prepare("SELECT * FROM `{$this->records}` WHERE id = ? AND farm_id = ? AND deleted_at IS NULL");
        $stmt->execute([$id, $this->farmId]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new FarmStoreError(404, 'Record not found.');
        }
        $featureId = (int) $row['feature_id'];
        $delete = $this->pdo->prepare(
            "UPDATE `{$this->records}` SET deleted_at = NOW(), version = version + 1 WHERE id = ? AND farm_id = ?"
        );
        $delete->execute([$id, $this->farmId]);
        $this->adjustChemicalStock(isset($row['chemical_id']) && $row['chemical_id'] !== null ? (int) $row['chemical_id'] : null, (float) ($row['chemical_qty'] ?? 0));
        if (!empty($row['follow_up_reminder_id'])) {
            $closeTask = $this->pdo->prepare(
                "UPDATE `{$this->reminders}` SET deleted_at = NOW(), version = version + 1 WHERE id = ? AND farm_id = ? AND deleted_at IS NULL"
            );
            $closeTask->execute([(int) $row['follow_up_reminder_id'], $this->farmId]);
        }
        $this->removePhotoFilesForEntity('record', $id);
        $before = [
            'id' => $id, 'feature_id' => $featureId, 'kind' => $row['kind'],
            'record_date' => $row['record_date'], 'note' => $row['note'],
            'yield_amount' => $row['yield_amount'] === null ? null : (float) $row['yield_amount'],
            'yield_unit' => (string) ($row['yield_unit'] ?? ''),
            'version' => (int) ($row['version'] ?? 1),
        ];
        $this->log(
            'record', $id, 'delete', 'Deleted a ' . $row['kind'] . ' record.',
            (string) json_encode(['before' => $before], JSON_UNESCAPED_SLASHES),
            'feature', $featureId
        );
    }

    /** Stop a treatment that uses more stock than the chemical has left. */
    private function assertChemicalStockAvailable(?int $chemicalId, float $qty, float $restoreQty = 0.0): void
    {
        if (!$chemicalId || $qty <= 0) {
            return;
        }
        $chemical = $this->stockById('chemical', $chemicalId);
        $available = round((float) ($chemical['quantity'] ?? 0) + $restoreQty, 3);
        if ($qty > $available + 0.0001) {
            $amount = rtrim(rtrim(number_format($available, 3, '.', ''), '0'), '.');
            throw new FarmStoreError(400, 'Not enough ' . $chemical['name'] . ' in stock. Only ' . $amount . ' ' . ($chemical['unit'] ?? '') . ' available.');
        }
    }

    /** Add a stock change from a saved treatment. A positive value restores stock. */
    private function adjustChemicalStock(?int $chemicalId, float $delta): void
    {
        if (!$chemicalId || abs($delta) < 0.0001) {
            return;
        }
        $stmt = $this->pdo->prepare(
            "UPDATE `{$this->chemicals}` SET quantity = GREATEST(0, quantity + ?), version = version + 1 WHERE id = ? AND farm_id = ?"
        );
        $stmt->execute([round($delta, 3), $chemicalId, $this->farmId]);
    }

    /** Create or update the task that asks for a follow-up pest check. */
    private function syncPestFollowUp(int $recordId, array $feature, string $kind, string $issueType, ?string $followUpOn, string $pestName, string $note): ?int
    {
        $stmt = $this->pdo->prepare("SELECT follow_up_reminder_id FROM `{$this->records}` WHERE id = ? AND farm_id = ?");
        $stmt->execute([$recordId, $this->farmId]);
        $linkedId = $stmt->fetchColumn();
        $linkedId = $linkedId === false || $linkedId === null ? 0 : (int) $linkedId;
        $isPestIssue = $kind === 'issue' && in_array($issueType, self::PEST_ISSUE_TYPES, true);
        if (!$isPestIssue || $followUpOn === null) {
            if ($linkedId > 0) {
                $doneStmt = $this->pdo->prepare("SELECT done FROM `{$this->reminders}` WHERE id = ? AND farm_id = ? AND deleted_at IS NULL");
                $doneStmt->execute([$linkedId, $this->farmId]);
                $isDone = (int) $doneStmt->fetchColumn() === 1;
                if (!$isDone) {
                    $close = $this->pdo->prepare(
                        "UPDATE `{$this->reminders}` SET deleted_at = NOW(), version = version + 1 WHERE id = ? AND farm_id = ? AND deleted_at IS NULL"
                    );
                    $close->execute([$linkedId, $this->farmId]);
                }
                $unlink = $this->pdo->prepare("UPDATE `{$this->records}` SET follow_up_reminder_id = NULL WHERE id = ? AND farm_id = ?");
                $unlink->execute([$recordId, $this->farmId]);
            }
            return null;
        }
        $title = 'Check pest' . ($pestName !== '' ? ' ' . $pestName : '') . ': ' . $feature['name'];
        $title = mb_substr($title, 0, 160);
        $detail = 'Follow-up field check for pest record #' . $recordId . '.';
        if ($note !== '') {
            $detail .= ' ' . $note;
        }
        $detail = mb_substr($detail, 0, 500);
        $reminderId = 0;
        if ($linkedId > 0) {
            $find = $this->pdo->prepare("SELECT id FROM `{$this->reminders}` WHERE id = ? AND farm_id = ? AND deleted_at IS NULL");
            $find->execute([$linkedId, $this->farmId]);
            if ($find->fetchColumn() !== false) {
                $reminderId = $linkedId;
                $update = $this->pdo->prepare(
                    "UPDATE `{$this->reminders}` SET title = ?, kind = 'pest', due_on = ?, note = ?, done = 0, done_by = '', done_at = NULL, version = version + 1 WHERE id = ? AND farm_id = ?"
                );
                $update->execute([$title, $followUpOn, $detail, $reminderId, $this->farmId]);
            }
        }
        if ($reminderId === 0) {
            $insert = $this->pdo->prepare(
                "INSERT INTO `{$this->reminders}` (farm_id, title, kind, due_on, note, entity_type, entity_id, done) VALUES (?, ?, 'pest', ?, ?, 'feature', ?, 0)"
            );
            $insert->execute([$this->farmId, $title, $followUpOn, $detail, (int) $feature['id']]);
            $reminderId = (int) $this->pdo->lastInsertId();
        }
        $link = $this->pdo->prepare("UPDATE `{$this->records}` SET follow_up_reminder_id = ? WHERE id = ? AND farm_id = ?");
        $link->execute([$reminderId, $recordId, $this->farmId]);
        return $reminderId;
    }

    /** Distinct pest names used before on this farm. */
    public function pestNames(): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT DISTINCT pest_name FROM `{$this->records}` WHERE farm_id = ? AND deleted_at IS NULL AND kind = 'issue' AND pest_name <> '' ORDER BY pest_name ASC LIMIT 200"
        );
        $stmt->execute([$this->farmId]);
        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Check the harvest yield fields of a record. */
    private function recordYield(array $body, string $kind, ?array $existing = null): array
    {
        if ($kind !== 'harvest') {
            return [null, ''];
        }
        $rawAmount = array_key_exists('yield_amount', $body)
            ? $body['yield_amount']
            : ($existing['yield_amount'] ?? null);
        if ($rawAmount === null || $rawAmount === '') {
            return [null, ''];
        }
        if (!is_numeric($rawAmount) || (float) $rawAmount < 0 || (float) $rawAmount > 1000000000) {
            throw new FarmStoreError(400, 'Enter a yield amount of 0 or more.');
        }
        $unit = array_key_exists('yield_unit', $body)
            ? trim((string) $body['yield_unit'])
            : trim((string) ($existing['yield_unit'] ?? ''));
        if ($unit === '') {
            $unit = 'kg';
        }
        if (!in_array($unit, self::YIELD_UNITS, true)) {
            throw new FarmStoreError(400, 'Choose a yield unit: kg, t, lb, bu or bales.');
        }
        return [round((float) $rawAmount, 2), $unit];
    }

    /** Harvest totals for each area, crop and unit. Adds kg and yield per hectare when the unit can convert. */
    public function harvestReport(?string $from = null, ?string $to = null, ?string $crop = null, ?string $season = null, ?string $compareSeason = null): array
    {
        $dateCheck = static function (?string $value, string $label): ?string {
            $value = $value === null ? '' : trim($value);
            if ($value === '') {
                return null;
            }
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
            if (!$parsed || $parsed->format('Y-m-d') !== $value) {
                throw new FarmStoreError(400, 'Use a valid ' . $label . ' date in YYYY-MM-DD form.');
            }
            return $value;
        };
        $seasonCheck = static function (?string $value): ?string {
            $value = $value === null ? '' : trim($value);
            if ($value === '') {
                return null;
            }
            if (!preg_match('/^\d{4}$/', $value) || (int) $value < 1900 || (int) $value > 2200) {
                throw new FarmStoreError(400, 'Use a season year from 1900 to 2200.');
            }
            return $value;
        };
        $from = $dateCheck($from, 'start');
        $to = $dateCheck($to, 'end');
        $cropFilter = $crop !== null ? mb_strtolower(trim($crop)) : '';
        $seasonFilter = $seasonCheck($season);
        $compareFilter = $seasonCheck($compareSeason);
        if ($compareFilter !== null && $seasonFilter === null) {
            $seasonFilter = substr($this->farmToday(), 0, 4);
        }
        $allowed = null;
        if ($this->shareLayers !== null) {
            $allowed = [];
            foreach ($this->features() as $featureRow) {
                $allowed[(int) $featureRow['id']] = true;
            }
        }
        $toKg = ['kg' => 1.0, 't' => 1000.0, 'lb' => 0.45359237];
        $buildRows = function (?string $seasonYear) use ($from, $to, $cropFilter, $allowed, $toKg): array {
            $sql = "SELECT r.feature_id, f.name AS feature_name, f.crop_type, f.area_sqm, r.yield_unit,
                        COUNT(*) AS harvest_count, SUM(COALESCE(r.yield_amount, 0)) AS total_yield,
                        MAX(COALESCE(r.record_date, DATE(r.created_at))) AS last_harvest_on
                    FROM `{$this->records}` r
                    JOIN `{$this->features}` f ON f.id = r.feature_id
                    WHERE r.farm_id = ? AND r.deleted_at IS NULL AND f.deleted_at IS NULL AND r.kind = 'harvest'";
            $params = [$this->farmId];
            if ($from !== null) {
                $sql .= ' AND COALESCE(r.record_date, DATE(r.created_at)) >= ?';
                $params[] = $from;
            }
            if ($to !== null) {
                $sql .= ' AND COALESCE(r.record_date, DATE(r.created_at)) <= ?';
                $params[] = $to;
            }
            if ($cropFilter !== '') {
                $sql .= ' AND LOWER(COALESCE(f.crop_type, \'\')) LIKE ?';
                $params[] = '%' . $cropFilter . '%';
            }
            if ($seasonYear !== null) {
                $sql .= ' AND YEAR(COALESCE(r.record_date, DATE(r.created_at))) = ?';
                $params[] = (int) $seasonYear;
            }
            $sql .= ' GROUP BY r.feature_id, f.name, f.crop_type, f.area_sqm, r.yield_unit ORDER BY f.name ASC, r.yield_unit ASC';
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            $rows = [];
            foreach ($stmt->fetchAll() as $row) {
                if ($allowed !== null && !isset($allowed[(int) $row['feature_id']])) {
                    continue;
                }
                $unit = (string) ($row['yield_unit'] ?? '');
                $areaSqm = (float) ($row['area_sqm'] ?? 0);
                $areaHa = $areaSqm > 0 ? round($areaSqm / 10000, 4) : 0.0;
                $factor = $toKg[$unit] ?? null;
                $totalYield = round((float) $row['total_yield'], 2);
                $totalKg = $factor !== null ? round($totalYield * $factor, 2) : null;
                $perHa = $factor !== null && $areaSqm > 0 ? round(($totalYield * $factor) / ($areaSqm / 10000), 2) : null;
                $rows[] = [
                    'feature_id' => (int) $row['feature_id'],
                    'feature_name' => (string) $row['feature_name'],
                    'crop_type' => (string) ($row['crop_type'] ?? ''),
                    'area_sqm' => round($areaSqm, 2),
                    'area_ha' => $areaHa,
                    'yield_unit' => $unit,
                    'harvest_count' => (int) $row['harvest_count'],
                    'total_yield' => $totalYield,
                    'total_kg' => $totalKg,
                    'yield_per_ha' => $perHa,
                    'yield_per_ha_unit' => $perHa !== null ? 'kg/ha' : '',
                    'last_harvest_on' => $row['last_harvest_on'],
                ];
            }
            return $rows;
        };
        $rows = $buildRows($seasonFilter);
        $result = [
            'from' => $from, 'to' => $to,
            'crop' => (string) ($crop ?? ''), 'season' => (string) ($seasonFilter ?? ''),
            'rows' => $rows,
        ];
        if ($compareFilter !== null) {
            $result['compare_season'] = $compareFilter;
            $result['compare_rows'] = $buildRows($compareFilter);
            $result['rain'] = [
                'season' => $seasonFilter !== null ? $this->rainYearTotal((int) $seasonFilter) : null,
                'compare' => $this->rainYearTotal((int) $compareFilter),
            ];
        }
        return $result;
    }

    /** Total rain in one calendar year, for the harvest season compare. */
    private function rainYearTotal(int $year): float
    {
        $stmt = $this->pdo->prepare(
            "SELECT COALESCE(SUM(amount_mm), 0) FROM `{$this->rainfall}`
             WHERE farm_id = ? AND YEAR(COALESCE(rain_date, DATE(created_at))) = ?"
        );
        $stmt->execute([$this->farmId, $year]);
        return round((float) $stmt->fetchColumn(), 1);
    }

    public function restoreRecord(int $id): array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM `{$this->records}` WHERE id = ? AND farm_id = ? AND deleted_at IS NOT NULL");
        $stmt->execute([$id, $this->farmId]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new FarmStoreError(404, 'That record is not in the bin.');
        }
        $update = $this->pdo->prepare(
            "UPDATE `{$this->records}` SET deleted_at = NULL, version = version + 1 WHERE id = ? AND farm_id = ?"
        );
        $update->execute([$id, $this->farmId]);
        $this->log('record', $id, 'restore', 'Restored a ' . $row['kind'] . ' record from the bin.', null, 'feature', (int) $row['feature_id']);
        foreach ($this->records((int) $row['feature_id']) as $record) {
            if ($record['id'] === $id) {
                return $record;
            }
        }
        throw new FarmStoreError(500, 'The record could not be read back.');
    }

    public function purgeRecord(int $id): void
    {
        $stmt = $this->pdo->prepare("SELECT id FROM `{$this->records}` WHERE id = ? AND farm_id = ? AND deleted_at IS NOT NULL");
        $stmt->execute([$id, $this->farmId]);
        if ($stmt->fetchColumn() === false) {
            throw new FarmStoreError(404, 'That record is not in the bin.');
        }
        $this->removePhotoFilesForEntity('record', $id);
        $delete = $this->pdo->prepare("DELETE FROM `{$this->records}` WHERE id = ? AND farm_id = ?");
        $delete->execute([$id, $this->farmId]);
    }

    /* ----------------------------- animal records -------------------------- */

    public function animalRecords(?int $animalId = null, ?int $page = null, ?int $perPage = null): array
    {
        $where = "FROM `{$this->animalRecords}` r JOIN `{$this->livestock}` a ON a.id = r.animal_id
                WHERE r.farm_id = ? AND r.deleted_at IS NULL";
        $params = [$this->farmId];
        if ($animalId !== null) {
            $where .= ' AND r.animal_id = ?';
            $params[] = $animalId;
        }
        $order = ' ORDER BY COALESCE(r.record_date, DATE(r.created_at)) DESC, r.id DESC';
        $window = $this->pageWindow($page, $perPage);
        $sql = 'SELECT r.*, a.eid AS animal_eid, a.name AS animal_name ' . $where;
        $total = 0;
        if ($window !== null) {
            $total = $this->countRows("SELECT COUNT(*) FROM `{$this->animalRecords}` r JOIN `{$this->livestock}` a ON a.id = r.animal_id WHERE r.farm_id = ? AND r.deleted_at IS NULL"
                . ($animalId !== null ? ' AND r.animal_id = ?' : ''), $params);
            $sql .= $order . ' LIMIT ' . $window[1] . ' OFFSET ' . $window[2];
        } else {
            $sql .= $order;
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'animal_id' => (int) $row['animal_id'],
            'animal_eid' => $row['animal_eid'],
            'animal_name' => $row['animal_name'],
            'kind' => $row['kind'],
            'record_date' => $row['record_date'],
            'weight_kg' => $row['weight_kg'] === null ? null : (float) $row['weight_kg'],
            'note' => $row['note'],
            'medicine' => (string) ($row['medicine'] ?? ''),
            'dose' => (string) ($row['dose'] ?? ''),
            'withdrawal_until' => $row['withdrawal_until'] ?? null,
            'meat_withdrawal_until' => $row['meat_withdrawal_until'] ?? null,
            'milk_withdrawal_until' => $row['milk_withdrawal_until'] ?? null,
            'version' => (int) ($row['version'] ?? 1),
            'created_at' => $row['created_at'],
        ], $stmt->fetchAll());
        if ($this->shareHideNotes) {
            foreach ($rows as &$row) {
                $row['note'] = '';
            }
            unset($row);
        }
        return $window !== null ? $this->pagedFromSql($rows, $total, $window) : $rows;
    }

    public function createAnimalRecords(array $body): array
    {
        $ids = $body['animal_ids'] ?? null;
        if (!is_array($ids)) {
            throw new FarmStoreError(400, 'Choose one or more animals.');
        }
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $ids),
            static fn (int $id): bool => $id > 0,
        )));
        if (!$ids) {
            throw new FarmStoreError(400, 'Choose one or more animals.');
        }
        if (count($ids) > 500) {
            throw new FarmStoreError(400, 'Choose 500 animals or fewer.');
        }
        $batchId = $this->beginHistoryBatch();
        $this->pdo->beginTransaction();
        try {
            $records = [];
            foreach ($ids as $animalId) {
                $entry = $body;
                unset($entry['animal_ids']);
                $entry['animal_id'] = $animalId;
                $records[] = $this->createAnimalRecord($entry);
            }
            $this->pdo->commit();
            $this->endHistoryBatch();
            return [
                'id' => $records[0]['id'] ?? null,
                'count' => count($records),
                'records' => $records,
                'batch_id' => $batchId,
            ];
        } catch (Throwable $error) {
            $this->endHistoryBatch();
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }
    }

    public function createAnimalRecord(array $body, bool $log = true): array
    {
        $animalId = (int) ($body['animal_id'] ?? 0);
        $animal = $this->animal($animalId);
        if (!$animal) {
            throw new FarmStoreError(404, 'Animal not found.');
        }
        $kind = (string) ($body['kind'] ?? 'treatment');
        if (!in_array($kind, self::ANIMAL_RECORD_KINDS, true)) {
            throw new FarmStoreError(400, 'Unknown animal record type.');
        }
        $date = trim((string) ($body['record_date'] ?? ''));
        if ($date === '') {
            throw new FarmStoreError(400, 'Choose the date for this record.');
        }
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (!$parsed || $parsed->format('Y-m-d') !== $date) {
            throw new FarmStoreError(400, 'The record date must be a real date in YYYY-MM-DD form.');
        }
        $weight = null;
        if ($kind === 'weight') {
            $rawWeight = $body['weight_kg'] ?? null;
            if (!is_numeric($rawWeight) || (float) $rawWeight <= 0 || (float) $rawWeight > 10000) {
                throw new FarmStoreError(400, 'Enter the weight in kg.');
            }
            $weight = round((float) $rawWeight, 2);
        }
        $note = mb_substr(trim((string) ($body['note'] ?? '')), 0, 2000);
        $medicine = $kind === 'treatment' ? mb_substr(trim((string) ($body['medicine'] ?? '')), 0, 120) : '';
        $dose = $kind === 'treatment' ? mb_substr(trim((string) ($body['dose'] ?? '')), 0, 120) : '';
        [$withdrawal, $meatWithdrawal, $milkWithdrawal] = $kind === 'treatment'
            ? $this->withdrawalFields($animal, $date, $medicine, $body)
            : [null, null, null];
        if ($kind === 'treatment' && $note === '' && $medicine === '') {
            throw new FarmStoreError(400, 'Add a note or medicine to the treatment record.');
        }

        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$this->animalRecords}` (farm_id, animal_id, kind, record_date, weight_kg, note, medicine, dose, withdrawal_until, meat_withdrawal_until, milk_withdrawal_until)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([$this->farmId, $animalId, $kind, $date, $weight, $note, $medicine, $dose, $withdrawal, $meatWithdrawal, $milkWithdrawal]);
        $id = (int) $this->pdo->lastInsertId();
        if ($log) {
            $details = (string) json_encode([
                'record' => [
                    'id' => $id, 'animal_id' => $animalId, 'kind' => $kind,
                    'record_date' => $date, 'weight_kg' => $weight, 'note' => $note,
                    'medicine' => $medicine, 'dose' => $dose, 'withdrawal_until' => $withdrawal,
                    'meat_withdrawal_until' => $meatWithdrawal, 'milk_withdrawal_until' => $milkWithdrawal,
                ],
                'created' => true,
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $this->log('animal', $animalId, 'record', 'Added a ' . $kind . ' record for ' . $this->animalLabel($animal) . '.', $details, 'animal', $animalId);
        }
        foreach ($this->animalRecords($animalId) as $record) {
            if ($record['id'] === $id) {
                return $record;
            }
        }
        throw new FarmStoreError(500, 'The animal record could not be read back.');
    }

    public function updateAnimalRecord(int $id, array $body): array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM `{$this->animalRecords}` WHERE id = ? AND farm_id = ? AND deleted_at IS NULL");
        $stmt->execute([$id, $this->farmId]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new FarmStoreError(404, 'Animal record not found.');
        }
        $this->assertFresh($row, $body);
        $kind = array_key_exists('kind', $body) ? (string) $body['kind'] : (string) $row['kind'];
        if (!in_array($kind, self::ANIMAL_RECORD_KINDS, true)) {
            throw new FarmStoreError(400, 'Unknown animal record type.');
        }
        $date = array_key_exists('record_date', $body) ? trim((string) $body['record_date']) : (string) ($row['record_date'] ?? '');
        $parsed = $date === '' ? false : DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (!$parsed || $parsed->format('Y-m-d') !== $date) {
            throw new FarmStoreError(400, 'Choose the date for this record.');
        }
        $weight = $row['weight_kg'] === null ? null : (float) $row['weight_kg'];
        if ($kind === 'weight') {
            $rawWeight = array_key_exists('weight_kg', $body) ? $body['weight_kg'] : $row['weight_kg'];
            if (!is_numeric($rawWeight) || (float) $rawWeight <= 0 || (float) $rawWeight > 10000) {
                throw new FarmStoreError(400, 'Enter the weight in kg.');
            }
            $weight = round((float) $rawWeight, 2);
        } else {
            $weight = null;
        }
        $note = array_key_exists('note', $body) ? mb_substr(trim((string) $body['note']), 0, 2000) : (string) $row['note'];
        $medicine = $kind === 'treatment' ? (array_key_exists('medicine', $body) ? mb_substr(trim((string) $body['medicine']), 0, 120) : (string) $row['medicine']) : '';
        $dose = $kind === 'treatment' ? (array_key_exists('dose', $body) ? mb_substr(trim((string) $body['dose']), 0, 120) : (string) $row['dose']) : '';
        $animal = $this->animal((int) $row['animal_id']);
        if (!$animal) {
            throw new FarmStoreError(404, 'Animal not found.');
        }
        [$withdrawal, $meatWithdrawal, $milkWithdrawal] = $kind === 'treatment'
            ? $this->withdrawalFields($animal, $date, $medicine, $body, $row)
            : [null, null, null];
        if ($kind === 'treatment' && $note === '' && $medicine === '') {
            throw new FarmStoreError(400, 'Add a note or medicine to the treatment record.');
        }
        $update = $this->pdo->prepare(
            "UPDATE `{$this->animalRecords}` SET kind = ?, record_date = ?, weight_kg = ?, note = ?, medicine = ?, dose = ?, withdrawal_until = ?, meat_withdrawal_until = ?, milk_withdrawal_until = ?, version = version + 1
             WHERE id = ? AND farm_id = ?"
        );
        $update->execute([$kind, $date, $weight, $note, $medicine, $dose, $withdrawal, $meatWithdrawal, $milkWithdrawal, $id, $this->farmId]);
        $before = [
            'id' => $id, 'animal_id' => (int) $row['animal_id'], 'kind' => $row['kind'],
            'record_date' => $row['record_date'], 'weight_kg' => $row['weight_kg'] === null ? null : (float) $row['weight_kg'],
            'note' => $row['note'], 'medicine' => (string) $row['medicine'], 'dose' => (string) $row['dose'],
            'withdrawal_until' => $row['withdrawal_until'],
            'meat_withdrawal_until' => $row['meat_withdrawal_until'] ?? null,
            'milk_withdrawal_until' => $row['milk_withdrawal_until'] ?? null,
            'version' => (int) $row['version'],
        ];
        $details = (string) json_encode(['before' => $before, 'record' => $before], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->log('animal', (int) $row['animal_id'], 'record-update', 'Changed a ' . $kind . ' record.', $details, 'animal', (int) $row['animal_id']);
        foreach ($this->animalRecords((int) $row['animal_id']) as $record) {
            if ($record['id'] === $id) {
                return $record;
            }
        }
        throw new FarmStoreError(500, 'The animal record could not be read back.');
    }

    public function deleteAnimalRecord(int $id, bool $log = true): void
    {
        $stmt = $this->pdo->prepare("SELECT * FROM `{$this->animalRecords}` WHERE id = ? AND farm_id = ? AND deleted_at IS NULL");
        $stmt->execute([$id, $this->farmId]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new FarmStoreError(404, 'Animal record not found.');
        }
        $delete = $this->pdo->prepare(
            "UPDATE `{$this->animalRecords}` SET deleted_at = NOW(), version = version + 1 WHERE id = ? AND farm_id = ?"
        );
        $delete->execute([$id, $this->farmId]);
        if ($log) {
            $details = (string) json_encode([
                'record' => [
                    'id' => $id, 'animal_id' => (int) $row['animal_id'], 'kind' => $row['kind'],
                    'record_date' => $row['record_date'], 'weight_kg' => $row['weight_kg'], 'note' => $row['note'],
                    'medicine' => (string) ($row['medicine'] ?? ''), 'dose' => (string) ($row['dose'] ?? ''),
                    'withdrawal_until' => $row['withdrawal_until'] ?? null, 'version' => (int) ($row['version'] ?? 1),
                ],
                'created' => false,
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $this->log('animal', (int) $row['animal_id'], 'record', 'Deleted a ' . $row['kind'] . ' record.', $details, 'animal', (int) $row['animal_id']);
        }
    }

    public function restoreAnimalRecord(int $id): array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM `{$this->animalRecords}` WHERE id = ? AND farm_id = ? AND deleted_at IS NOT NULL");
        $stmt->execute([$id, $this->farmId]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new FarmStoreError(404, 'That animal record is not in the bin.');
        }
        $update = $this->pdo->prepare(
            "UPDATE `{$this->animalRecords}` SET deleted_at = NULL, version = version + 1 WHERE id = ? AND farm_id = ?"
        );
        $update->execute([$id, $this->farmId]);
        $this->log('animal', (int) $row['animal_id'], 'record', 'Restored a ' . $row['kind'] . ' record from the bin.', null, 'animal', (int) $row['animal_id']);
        foreach ($this->animalRecords((int) $row['animal_id']) as $record) {
            if ($record['id'] === $id) {
                return $record;
            }
        }
        throw new FarmStoreError(500, 'The animal record could not be read back.');
    }

    public function purgeAnimalRecord(int $id): void
    {
        $stmt = $this->pdo->prepare("SELECT id FROM `{$this->animalRecords}` WHERE id = ? AND farm_id = ? AND deleted_at IS NOT NULL");
        $stmt->execute([$id, $this->farmId]);
        if ($stmt->fetchColumn() === false) {
            throw new FarmStoreError(404, 'That animal record is not in the bin.');
        }
        $delete = $this->pdo->prepare("DELETE FROM `{$this->animalRecords}` WHERE id = ? AND farm_id = ?");
        $delete->execute([$id, $this->farmId]);
    }

    /* -------------------------------- photos ------------------------------- */

    /** Convert a photo time from an ISO date or database value to UTC. */
    private function normalizePhotoTakenAt(mixed $value): ?string
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }
        $text = trim((string) $value);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}([T ]\d{2}:\d{2}(:\d{2})?(\.\d+)?(Z|[+-]\d{2}:?\d{2})?)?$/', $text)) {
            throw new FarmStoreError(400, 'The photo time is not valid.');
        }
        try {
            $date = new DateTimeImmutable($text, new DateTimeZone('UTC'));
        } catch (Throwable) {
            throw new FarmStoreError(400, 'The photo time is not valid.');
        }
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** Validate a photo latitude and longitude pair. */
    private function normalizePhotoPlace(mixed $lat, mixed $lng): array
    {
        $latEmpty = $lat === null || trim((string) $lat) === '';
        $lngEmpty = $lng === null || trim((string) $lng) === '';
        if ($latEmpty && $lngEmpty) {
            return [null, null];
        }
        if ($latEmpty || $lngEmpty) {
            throw new FarmStoreError(400, 'Enter both latitude and longitude, or leave both empty.');
        }
        if (!is_numeric($lat) || !is_numeric($lng)) {
            throw new FarmStoreError(400, 'Enter a valid latitude and longitude.');
        }
        $latValue = (float) $lat;
        $lngValue = (float) $lng;
        if (!is_finite($latValue) || !is_finite($lngValue)
            || abs($latValue) > 85 || abs($lngValue) > 180) {
            throw new FarmStoreError(400, 'Enter a valid latitude and longitude.');
        }
        return [$latValue, $lngValue];
    }

    private function photoIsoTime(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }
        $timestamp = strtotime(trim($value) . ' UTC');
        return $timestamp === false ? null : gmdate('Y-m-d\TH:i:s\Z', $timestamp);
    }

    private function photoPlaceFields(array $row): array
    {
        return [
            'taken_at' => $this->photoIsoTime(isset($row['taken_at']) ? (string) $row['taken_at'] : null),
            'lat' => isset($row['lat']) && $row['lat'] !== null ? (float) $row['lat'] : null,
            'lng' => isset($row['lng']) && $row['lng'] !== null ? (float) $row['lng'] : null,
        ];
    }

    private function photoSelectFields(bool $withThumbs, bool $withImages): string
    {
        $fields = "p.id, p.entity_type, p.entity_id, p.caption, p.taken_at, p.lat, p.lng, p.created_at, p.version,
                CASE WHEN p.entity_type = 'feature'
                    THEN (SELECT name FROM `{$this->features}` WHERE id = p.entity_id)
                    ELSE (SELECT COALESCE(NULLIF(name, ''), eid) FROM `{$this->livestock}` WHERE id = p.entity_id)
                END AS entity_name";
        if ($withThumbs) {
            $fields .= ', p.thumb_url';
        }
        if ($withImages) {
            $fields .= ', p.file_path, p.data_url';
        }
        return $fields;
    }

    private function photoRow(array $row, bool $withThumbs, bool $withImages): array
    {
        $item = [
            'id' => (int) $row['id'],
            'entity_type' => (string) $row['entity_type'],
            'entity_id' => (int) $row['entity_id'],
            'entity_name' => (string) ($row['entity_name'] ?? ''),
            'caption' => (string) $row['caption'],
            'created_at' => $row['created_at'],
            'version' => (int) $row['version'],
        ] + $this->photoPlaceFields($row);
        if ($withThumbs) {
            $item['thumb_url'] = (string) ($row['thumb_url'] ?? '');
        }
        if ($withImages) {
            $item['data_url'] = ($row['file_path'] ?? '') !== '' ? $row['file_path'] : $row['data_url'];
        }
        return $item;
    }

    private function photoShareAllowed(string $entityType, int $entityId): bool
    {
        if ($this->shareLayers === null) {
            return true;
        }
        if (in_array($entityType, ['reminder', 'record'], true)) {
            return false;
        }
        return !(count($this->shareLayers) > 0 && $entityType === 'feature' && $this->feature($entityId) === null);
    }

    public function photos(string $entityType, int $entityId, ?int $page = null, ?int $perPage = null): array
    {
        if (!$this->photoShareAllowed($entityType, $entityId)) {
            return [];
        }
        $this->assertPhotoEntity($entityType, $entityId);
        $where = "FROM `{$this->photos}` WHERE farm_id = ? AND entity_type = ? AND entity_id = ? AND deleted_at IS NULL";
        $params = [$this->farmId, $entityType, $entityId];
        $window = $this->pageWindow($page, $perPage);
        $sql = 'SELECT id, entity_type, entity_id, caption, data_url, thumb_url, file_path, taken_at, lat, lng, version, created_at ' . $where . ' ORDER BY id DESC';
        $total = 0;
        if ($window !== null) {
            $total = $this->countRows('SELECT COUNT(*) ' . $where, $params);
            $sql .= ' LIMIT ' . $window[1] . ' OFFSET ' . $window[2];
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = array_map(function (array $row): array {
            return [
                'id' => (int) $row['id'],
                'entity_type' => $row['entity_type'],
                'entity_id' => (int) $row['entity_id'],
                'caption' => $row['caption'],
                'data_url' => ($row['file_path'] ?? '') !== '' ? $row['file_path'] : $row['data_url'],
                'thumb_url' => (string) ($row['thumb_url'] ?? ''),
                'version' => (int) $row['version'],
                'created_at' => $row['created_at'],
            ] + $this->photoPlaceFields($row);
        }, $stmt->fetchAll());
        if ($this->shareHideNotes) {
            foreach ($rows as &$row) {
                $row['caption'] = '';
            }
            unset($row);
        }
        return $window !== null ? $this->pagedFromSql($rows, $total, $window) : $rows;
    }

    /** Validate an image data URL and return its bytes, extension and GD image. */
    private function decodePhotoDataUrl(string $dataUrl): array
    {
        if (!preg_match('#^data:image/(png|jpe?g|webp);base64,([A-Za-z0-9+/=\r\n]+)$#', $dataUrl, $match)) {
            throw new FarmStoreError(400, 'The photo must be a PNG, JPEG or WebP image.');
        }
        if (strlen($dataUrl) > 3_000_000) {
            throw new FarmStoreError(400, 'The photo is too large. Use a smaller image.');
        }
        $binary = base64_decode(preg_replace('/\s+/', '', $match[2]), true);
        if ($binary === false || strlen($binary) < 20) {
            throw new FarmStoreError(400, 'The photo data is not valid.');
        }
        $info = @getimagesize('data://image/' . $match[1] . ';base64,' . base64_encode($binary));
        if (!is_array($info) || ($info[0] ?? 0) < 1 || ($info[1] ?? 0) < 1
            || $info[0] > 10000 || $info[1] > 10000
            || !in_array((int) ($info[2] ?? 0), [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP], true)) {
            throw new FarmStoreError(400, 'The photo is not a valid image.');
        }
        $image = function_exists('imagecreatefromstring') ? @imagecreatefromstring($binary) : false;
        if (!$image) {
            throw new FarmStoreError(400, 'The photo is not a valid image.');
        }
        return ['binary' => $binary, 'extension' => strtolower($match[1]), 'image' => $image];
    }

    /** Resize an image with GD and return JPEG bytes and a small data URL preview. */
    private function renderPhotoImage($image, int $max, int $quality): string
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1, $max / max(1, max($width, $height)));
        $newWidth = max(1, (int) round($width * $scale));
        $newHeight = max(1, (int) round($height * $scale));
        $canvas = imagecreatetruecolor($newWidth, $newHeight);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $image, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
        ob_start();
        imagejpeg($canvas, null, $quality);
        $bytes = (string) ob_get_clean();
        imagedestroy($canvas);
        return $bytes;
    }

    public function createPhoto(array $body): array
    {
        $entityType = (string) ($body['entity_type'] ?? 'feature');
        $entityId = (int) ($body['entity_id'] ?? 0);
        $this->assertPhotoEntity($entityType, $entityId);

        $decoded = $this->decodePhotoDataUrl((string) ($body['data_url'] ?? ''));
        $binary = $this->renderPhotoImage($decoded['image'], 1400, 78);
        imagedestroy($decoded['image']);
        $quota = $this->photoQuotaBytes();
        if ($quota > 0 && $this->storageUsage()['photos']['bytes'] + strlen($binary) > $quota) {
            throw new FarmStoreError(413, 'This farm has reached its photo storage limit. Remove a photo first.');
        }
        $thumbRaw = (string) ($body['thumb_url'] ?? '');
        if ($thumbRaw !== '' && strlen($thumbRaw) <= 400_000) {
            try {
                $thumbDecoded = $this->decodePhotoDataUrl($thumbRaw);
                $thumbBinary = $this->renderPhotoImage($thumbDecoded['image'], 360, 70);
                imagedestroy($thumbDecoded['image']);
                $thumbUrl = 'data:image/jpeg;base64,' . base64_encode($thumbBinary);
            } catch (Throwable) {
                $thumbUrl = '';
            }
        } else {
            $thumbUrl = '';
        }
        if ($thumbUrl === '') {
            $decoded = $this->decodePhotoDataUrl((string) ($body['data_url'] ?? ''));
            $thumbBinary = $this->renderPhotoImage($decoded['image'], 360, 70);
            imagedestroy($decoded['image']);
            $thumbUrl = 'data:image/jpeg;base64,' . base64_encode($thumbBinary);
        }

        $caption = mb_substr(trim((string) ($body['caption'] ?? '')), 0, 120);
        $takenAt = $this->normalizePhotoTakenAt($body['taken_at'] ?? null);
        $hasLat = array_key_exists('lat', $body);
        $hasLng = array_key_exists('lng', $body);
        if ($hasLat !== $hasLng && (($hasLat && $body['lat'] !== null) || ($hasLng && $body['lng'] !== null))) {
            throw new FarmStoreError(400, 'Enter both latitude and longitude, or leave both empty.');
        }
        [$lat, $lng] = $this->normalizePhotoPlace($body['lat'] ?? null, $body['lng'] ?? null);
        $stored = $this->storePhotoFile($binary, 'jpg');
        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$this->photos}` (farm_id, entity_type, entity_id, caption, data_url, thumb_url, file_path, taken_at, lat, lng) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([$this->farmId, $entityType, $entityId, $caption, $stored, $thumbUrl, $stored, $takenAt, $lat, $lng]);
        $id = (int) $this->pdo->lastInsertId();
        $this->log('photo', $id, 'photo', 'Added a photo' . ($caption !== '' ? ': ' . $caption : '') . '.', null, $entityType, $entityId);

        return [
            'id' => $id,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'caption' => $caption,
            'data_url' => $stored,
            'thumb_url' => $thumbUrl,
            'version' => 1,
            'created_at' => gmdate('Y-m-d H:i:s'),
            'taken_at' => $this->photoIsoTime($takenAt),
            'lat' => $lat,
            'lng' => $lng,
        ];
    }

    /** Store the full image in the photo folder and return its public path. */
    private function storePhotoFile(string $binary, string $extension): string
    {
        $safeExtension = in_array(strtolower($extension), ['png', 'jpg', 'jpeg', 'webp'], true)
            ? (strtolower($extension) === 'jpeg' ? 'jpg' : strtolower($extension))
            : 'jpg';
        $dir = $this->photoDir() . '/' . $this->farmId;
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new FarmStoreError(500, 'Photo storage is not writable.');
        }
        $name = bin2hex(random_bytes(16)) . '.' . $safeExtension;
        $target = $dir . '/' . $name;
        if (file_put_contents($target, $binary) === false) {
            throw new FarmStoreError(500, 'Photo storage is not writable.');
        }
        return $this->photoUrlPrefix() . '/' . $this->farmId . '/' . $name;
    }

    /** Folder for photo files. Set photos.dir or FARM_PHOTO_DIR to change it. */
    private function photoDir(): string
    {
        $photos = is_array($this->settings['photos'] ?? null) ? $this->settings['photos'] : [];
        $dir = trim((string) ($photos['dir'] ?? ''));
        if ($dir !== '') {
            return rtrim($dir, '/');
        }
        $custom = getenv('FARM_UPLOAD_DIR');
        return $custom !== false && $custom !== '' ? rtrim($custom, '/') . '/photos' : dirname(__DIR__) . '/uploads/photos';
    }

    /** Public URL prefix for photo files. Set photos.url or FARM_PHOTO_URL to change it. */
    private function photoUrlPrefix(): string
    {
        $photos = is_array($this->settings['photos'] ?? null) ? $this->settings['photos'] : [];
        $url = trim((string) ($photos['url'] ?? ''));
        return rtrim($url !== '' ? $url : 'uploads/photos', '/');
    }

    /** Find the stored file for a photo path, including paths from the old folder. */
    private function photoFile(string $path): string
    {
        $path = trim($path);
        $prefix = $this->photoUrlPrefix() . '/';
        if (str_starts_with($path, $prefix)) {
            $root = $this->photoDir();
            $relative = substr($path, strlen($prefix));
        } elseif (str_starts_with($path, 'uploads/photos/')) {
            $root = dirname(__DIR__) . '/uploads/photos';
            $relative = substr($path, strlen('uploads/photos/'));
        } else {
            return '';
        }
        if ($relative === '' || str_contains($relative, '..')) {
            return '';
        }
        $realRoot = realpath($root);
        $realFile = realpath($root . '/' . $relative);
        if ($realRoot === false || $realFile === false
            || !str_starts_with($realFile, $realRoot . DIRECTORY_SEPARATOR) || !is_file($realFile)) {
            return '';
        }
        return $realFile;
    }

    /** Remove a stored photo file. Paths outside the photo folders are left alone. */
    private function removePhotoFile(string $path): void
    {
        $file = $this->photoFile($path);
        if ($file !== '') {
            @unlink($file);
        }
    }

    private function removePhotoFilesForEntity(string $entityType, int $entityId): void
    {
        $stmt = $this->pdo->prepare(
            "SELECT data_url, file_path FROM `{$this->photos}` WHERE farm_id = ? AND entity_type = ? AND entity_id = ?"
        );
        $stmt->execute([$this->farmId, $entityType, $entityId]);
        foreach ($stmt->fetchAll() as $photo) {
            $file = trim((string) ($photo['file_path'] ?? '')) ?: (string) ($photo['data_url'] ?? '');
            $this->removePhotoFile($file);
        }
        $delete = $this->pdo->prepare(
            "DELETE FROM `{$this->photos}` WHERE farm_id = ? AND entity_type = ? AND entity_id = ?"
        );
        $delete->execute([$this->farmId, $entityType, $entityId]);
    }

    public function updatePhotoCaption(int $id, ?string $caption, array $body = []): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, entity_type, entity_id, caption, thumb_url, file_path, taken_at, lat, lng, version FROM `{$this->photos}`
             WHERE id = ? AND farm_id = ? AND deleted_at IS NULL"
        );
        $stmt->execute([$id, $this->farmId]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new FarmStoreError(404, 'Photo not found.');
        }
        $this->assertFresh($row, $body);
        $nextCaption = $caption !== null ? mb_substr(trim($caption), 0, 120) : (string) $row['caption'];
        $nextTakenAt = $row['taken_at'] ?? null;
        if (array_key_exists('taken_at', $body)) {
            $nextTakenAt = $this->normalizePhotoTakenAt($body['taken_at']);
        }
        $nextLat = isset($row['lat']) && $row['lat'] !== null ? (float) $row['lat'] : null;
        $nextLng = isset($row['lng']) && $row['lng'] !== null ? (float) $row['lng'] : null;
        $hasLat = array_key_exists('lat', $body);
        $hasLng = array_key_exists('lng', $body);
        if ($hasLat || $hasLng) {
            if (!$hasLat || !$hasLng) {
                throw new FarmStoreError(400, 'Enter both latitude and longitude, or leave both empty.');
            }
            [$nextLat, $nextLng] = $this->normalizePhotoPlace($body['lat'], $body['lng']);
        }
        $update = $this->pdo->prepare(
            "UPDATE `{$this->photos}` SET caption = ?, taken_at = ?, lat = ?, lng = ?, version = version + 1 WHERE id = ? AND farm_id = ?"
        );
        $update->execute([$nextCaption, $nextTakenAt, $nextLat, $nextLng, $id, $this->farmId]);
        $before = [
            'id' => $id, 'entity_type' => $row['entity_type'], 'entity_id' => (int) $row['entity_id'],
            'caption' => (string) $row['caption'], 'version' => (int) $row['version'],
        ] + $this->photoPlaceFields($row);
        $this->log(
            'photo', $id, 'update', 'Updated a photo.',
            (string) json_encode(['before' => $before], JSON_UNESCAPED_SLASHES),
            (string) $row['entity_type'], (int) $row['entity_id'],
        );
        return [
            'id' => $id,
            'caption' => $nextCaption,
            'version' => (int) $row['version'] + 1,
            'taken_at' => $this->photoIsoTime($nextTakenAt !== null ? (string) $nextTakenAt : null),
            'lat' => $nextLat,
            'lng' => $nextLng,
        ];
    }

    /** One active photo with its full image, for the photo viewer. */
    public function photo(int $id): array
    {
        $fields = $this->photoSelectFields(true, true);
        $stmt = $this->pdo->prepare(
            "SELECT {$fields}
             FROM `{$this->photos}` p
             WHERE p.id = ? AND p.farm_id = ? AND p.deleted_at IS NULL"
        );
        $stmt->execute([$id, $this->farmId]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            throw new FarmStoreError(404, 'Photo not found.');
        }
        if (!$this->photoShareAllowed((string) $row['entity_type'], (int) $row['entity_id'])) {
            throw new FarmStoreError(404, 'Photo not found.');
        }
        $item = $this->photoRow($row, true, true);
        if ($this->shareHideNotes) {
            $item['caption'] = '';
        }
        return $item;
    }

    /** All active photos with the linked item name, for search and the Photos page. */
    public function allPhotos(?int $page = null, ?int $perPage = null, bool $withImages = false, bool $withThumbs = false): array
    {
        $shareMode = $this->shareLayers !== null;
        $shared = $shareMode && count($this->shareLayers) > 0;
        $window = $shared ? null : $this->pageWindow($page, $perPage);
        $needThumbs = $withImages || $withThumbs;
        $fields = $this->photoSelectFields($needThumbs, $withImages);
        $sql = "SELECT {$fields}
             FROM `{$this->photos}` p
             WHERE p.farm_id = ? AND p.deleted_at IS NULL ORDER BY p.id DESC";
        $params = [$this->farmId];
        $total = 0;
        if ($window !== null) {
            $total = $this->countRows("SELECT COUNT(*) FROM `{$this->photos}` WHERE farm_id = ? AND deleted_at IS NULL", $params);
            $sql .= ' LIMIT ' . $window[1] . ' OFFSET ' . $window[2];
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = array_map(
            fn (array $row): array => $this->photoRow($row, $needThumbs, $withImages),
            $stmt->fetchAll()
        );
        if ($shareMode) {
            $rows = array_values(array_filter(
                $rows,
                static fn (array $row): bool => !in_array($row['entity_type'], ['reminder', 'record'], true)
            ));
        }
        if ($shared) {
            $allowed = [];
            foreach ($this->features() as $featureRow) {
                $allowed[(int) $featureRow['id']] = true;
            }
            $rows = array_values(array_filter(
                $rows,
                static fn (array $row): bool => $row['entity_type'] !== 'feature' || isset($allowed[$row['entity_id']])
            ));
        }
        if ($this->shareHideNotes) {
            foreach ($rows as &$row) {
                $row['caption'] = '';
            }
            unset($row);
        }
        return $window !== null ? $this->pagedFromSql($rows, $total, $window) : ($shared ? $this->paged($rows, $page, $perPage) : $rows);
    }

    public function deletePhoto(int $id): void
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, entity_type, entity_id, caption, data_url, thumb_url, file_path, taken_at, lat, lng, version FROM `{$this->photos}`
             WHERE id = ? AND farm_id = ? AND deleted_at IS NULL"
        );
        $stmt->execute([$id, $this->farmId]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new FarmStoreError(404, 'Photo not found.');
        }
        $delete = $this->pdo->prepare(
            "DELETE FROM `{$this->photos}` WHERE id = ? AND farm_id = ?"
        );
        $delete->execute([$id, $this->farmId]);
        $file = trim((string) ($row['file_path'] ?? '')) ?: (string) ($row['data_url'] ?? '');
        $this->removePhotoFile($file);
        if ((string) $row['entity_type'] === 'reminder') {
            $clearProof = $this->pdo->prepare(
                "UPDATE `{$this->reminders}` SET proof_photo_id = NULL WHERE farm_id = ? AND id = ? AND proof_photo_id = ?"
            );
            $clearProof->execute([$this->farmId, (int) $row['entity_id'], $id]);
        }
        $before = [
            'id' => $id, 'entity_type' => $row['entity_type'], 'entity_id' => (int) $row['entity_id'],
            'caption' => (string) $row['caption'], 'version' => (int) $row['version'],
        ] + $this->photoPlaceFields($row);
        $this->log(
            'photo', $id, 'photo-delete', 'Deleted a photo.',
            (string) json_encode(['before' => $before], JSON_UNESCAPED_SLASHES),
            (string) $row['entity_type'], (int) $row['entity_id'],
        );
    }

    private function assertPhotoEntity(string $entityType, int $entityId): void
    {
        if ($entityType === 'feature') {
            if (!$this->feature($entityId)) {
                throw new FarmStoreError(404, 'Area or feature not found.');
            }
            return;
        }
        if ($entityType === 'animal') {
            if (!$this->animal($entityId)) {
                throw new FarmStoreError(404, 'Animal not found.');
            }
            return;
        }
        if ($entityType === 'reminder') {
            if (!$this->reminder($entityId)) {
                throw new FarmStoreError(404, 'Reminder not found.');
            }
            return;
        }
        if ($entityType === 'record') {
            $stmt = $this->pdo->prepare("SELECT id FROM `{$this->records}` WHERE id = ? AND farm_id = ? AND deleted_at IS NULL");
            $stmt->execute([$entityId, $this->farmId]);
            if ($stmt->fetchColumn() === false) {
                throw new FarmStoreError(404, 'Record not found.');
            }
            return;
        }
        throw new FarmStoreError(400, 'Photos can belong to an area, an animal, a reminder or a record.');
    }

    /* ------------------------------- reminders ----------------------------- */

    public function reminders(): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT r.*, (SELECT p.thumb_url FROM `{$this->photos}` p
                WHERE p.farm_id = r.farm_id AND p.entity_type = 'reminder' AND p.entity_id = r.id
                AND p.deleted_at IS NULL ORDER BY p.id DESC LIMIT 1) AS proof_thumb
             FROM `{$this->reminders}` r WHERE r.farm_id = ? AND r.deleted_at IS NULL
             ORDER BY r.done ASC, r.due_on IS NULL, r.due_on ASC, r.id DESC"
        );
        $stmt->execute([$this->farmId]);
        $rows = array_map([$this, 'reminderOut'], $stmt->fetchAll());
        if ($this->shareHideNotes) {
            foreach ($rows as &$row) {
                $row['note'] = '';
            }
            unset($row);
        }
        return $rows;
    }

    public function createReminder(array $body): array
    {
        $payload = $this->reminderPayload($body);
        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$this->reminders}` (farm_id, title, kind, due_on, repeat_days, note, entity_type, entity_id, done, assignee, done_by, done_at, proof_photo_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([
            $this->farmId,
            $payload['title'],
            $payload['kind'],
            $payload['due_on'],
            $payload['repeat_days'],
            $payload['note'],
            $payload['entity_type'],
            $payload['entity_id'],
            $payload['done'] ? 1 : 0,
            $payload['assignee'],
            $payload['done_by'],
            $payload['done_at'],
            $payload['proof_photo_id'],
        ]);
        $id = (int) $this->pdo->lastInsertId();
        $created = $this->reminder($id);
        $target = $created && in_array($created['entity_type'], ['feature', 'animal', 'section'], true) && $created['entity_id']
            ? [$created['entity_type'], (int) $created['entity_id']] : ['', 0];
        $this->log(
            'reminder', $id, 'create', 'Added reminder “' . $payload['title'] . '”.', null, $target[0], $target[1]
        );
        return $created;
    }

    public function updateReminder(int $id, array $body): array
    {
        $existing = $this->reminder($id);
        if (!$existing) {
            throw new FarmStoreError(404, 'Reminder not found.');
        }
        $this->assertFresh($existing, $body);
        $payload = $this->reminderPayload($body, $existing);
        if (array_key_exists('done', $body) && (bool) $body['done'] && !$existing['done']
            && ($payload['repeat_days'] ?? 0) > 0) {
            $base = (string) ($existing['due_on'] ?: $this->farmToday());
            $from = DateTimeImmutable::createFromFormat('!Y-m-d', $base);
            if ($from) {
                $payload['due_on'] = $from
                    ->modify('+' . (int) $payload['repeat_days'] . ' days')
                    ->format('Y-m-d');
            }
            $payload['done'] = false;
        }
        $stmt = $this->pdo->prepare(
            "UPDATE `{$this->reminders}` SET title = ?, kind = ?, due_on = ?, repeat_days = ?, note = ?, entity_type = ?, entity_id = ?, done = ?, assignee = ?, done_by = ?, done_at = ?, proof_photo_id = ?, version = version + 1
             WHERE id = ? AND farm_id = ?"
        );
        $stmt->execute([
            $payload['title'],
            $payload['kind'],
            $payload['due_on'],
            $payload['repeat_days'],
            $payload['note'],
            $payload['entity_type'],
            $payload['entity_id'],
            $payload['done'] ? 1 : 0,
            $payload['assignee'],
            $payload['done_by'],
            $payload['done_at'],
            $payload['proof_photo_id'],
            $id,
            $this->farmId,
        ]);
        $target = in_array($existing['entity_type'], ['feature', 'animal', 'section'], true) && $existing['entity_id']
            ? [$existing['entity_type'], (int) $existing['entity_id']] : ['', 0];
        $this->log(
            'reminder', $id, 'update', 'Changed reminder “' . $payload['title'] . '”.',
            (string) json_encode(['before' => $existing], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            $target[0], $target[1]
        );
        return $this->reminder($id);
    }

    public function deleteReminder(int $id): void
    {
        $existing = $this->reminder($id);
        if (!$existing) {
            throw new FarmStoreError(404, 'Reminder not found.');
        }
        $stmt = $this->pdo->prepare(
            "UPDATE `{$this->reminders}` SET deleted_at = NOW(), proof_photo_id = NULL, version = version + 1 WHERE id = ? AND farm_id = ?"
        );
        $stmt->execute([$id, $this->farmId]);
        $this->removePhotoFilesForEntity('reminder', $id);
        $target = in_array($existing['entity_type'], ['feature', 'animal', 'section'], true) && $existing['entity_id']
            ? [$existing['entity_type'], (int) $existing['entity_id']] : ['', 0];
        $this->log(
            'reminder', $id, 'delete', 'Deleted reminder “' . $existing['title'] . '”.',
            (string) json_encode(['before' => $existing], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            $target[0], $target[1]
        );
    }

    public function restoreReminder(int $id): array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM `{$this->reminders}` WHERE id = ? AND farm_id = ? AND deleted_at IS NOT NULL");
        $stmt->execute([$id, $this->farmId]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new FarmStoreError(404, 'That reminder is not in the bin.');
        }
        $update = $this->pdo->prepare(
            "UPDATE `{$this->reminders}` SET deleted_at = NULL, version = version + 1 WHERE id = ? AND farm_id = ?"
        );
        $update->execute([$id, $this->farmId]);
        $target = in_array((string) $row['entity_type'], ['feature', 'animal', 'section'], true) && $row['entity_id']
            ? [(string) $row['entity_type'], (int) $row['entity_id']] : ['', 0];
        $this->log('reminder', $id, 'restore', 'Restored reminder “' . $row['title'] . '” from the bin.', null, $target[0], $target[1]);
        return $this->reminder($id) ?? throw new FarmStoreError(500, 'The reminder could not be read back.');
    }

    public function purgeReminder(int $id): void
    {
        $stmt = $this->pdo->prepare("SELECT id FROM `{$this->reminders}` WHERE id = ? AND farm_id = ? AND deleted_at IS NOT NULL");
        $stmt->execute([$id, $this->farmId]);
        if ($stmt->fetchColumn() === false) {
            throw new FarmStoreError(404, 'That reminder is not in the bin.');
        }
        $this->removePhotoFilesForEntity('reminder', $id);
        $delete = $this->pdo->prepare("DELETE FROM `{$this->reminders}` WHERE id = ? AND farm_id = ?");
        $delete->execute([$id, $this->farmId]);
    }

    private function reminder(int $id, bool $includeDeleted = false): ?array
    {
        $sql = "SELECT * FROM `{$this->reminders}` WHERE id = ? AND farm_id = ?";
        if (!$includeDeleted) {
            $sql .= ' AND deleted_at IS NULL';
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$id, $this->farmId]);
        $row = $stmt->fetch();
        return $row ? $this->reminderOut($row) : null;
    }

    private function reminderOut(array $row): array
    {
        $row['id'] = (int) $row['id'];
        $row['farm_id'] = (int) $row['farm_id'];
        $row['entity_type'] = (string) ($row['entity_type'] ?? '');
        $row['entity_id'] = isset($row['entity_id']) && $row['entity_id'] !== null ? (int) $row['entity_id'] : null;
        $row['repeat_days'] = isset($row['repeat_days']) && $row['repeat_days'] !== null ? (int) $row['repeat_days'] : null;
        $row['done'] = (bool) $row['done'];
        $row['assignee'] = (string) ($row['assignee'] ?? '');
        $row['done_by'] = (string) ($row['done_by'] ?? '');
        $row['done_at'] = $row['done_at'] ?? null;
        $row['proof_photo_id'] = isset($row['proof_photo_id']) && $row['proof_photo_id'] !== null ? (int) $row['proof_photo_id'] : null;
        $row['proof_thumb'] = (string) ($row['proof_thumb'] ?? '');
        $row['version'] = (int) ($row['version'] ?? 1);
        return $row;
    }

    private function reminderPayload(array $body, ?array $existing = null): array
    {
        $title = array_key_exists('title', $body)
            ? trim((string) $body['title'])
            : ($existing['title'] ?? '');
        if ($title === '') {
            throw new FarmStoreError(400, 'Give the reminder a title.');
        }
        if (mb_strlen($title) > 160) {
            throw new FarmStoreError(400, 'The reminder title is too long.');
        }
        $kind = $body['kind'] ?? $existing['kind'] ?? 'other';
        if (!in_array($kind, self::REMINDER_KINDS, true)) {
            $kind = 'other';
        }
        $due = array_key_exists('due_on', $body)
            ? trim((string) $body['due_on'])
            : (string) ($existing['due_on'] ?? '');
        if ($due === '') {
            $due = null;
        } elseif (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $due, $match) || !checkdate((int) $match[2], (int) $match[3], (int) $match[1])) {
            throw new FarmStoreError(400, 'Use a valid due date.');
        }
        $rawRepeat = array_key_exists('repeat_days', $body)
            ? $body['repeat_days']
            : ($existing['repeat_days'] ?? null);
        $repeatDays = null;
        if ($rawRepeat !== null && $rawRepeat !== '' && $rawRepeat !== 0 && $rawRepeat !== '0') {
            if (!is_numeric($rawRepeat) || (int) $rawRepeat < 1 || (int) $rawRepeat > 3650) {
                throw new FarmStoreError(400, 'Repeat must be between 1 and 3650 days.');
            }
            $repeatDays = (int) $rawRepeat;
        }
        $note = array_key_exists('note', $body)
            ? mb_substr(trim((string) $body['note']), 0, 500)
            : ($existing['note'] ?? '');
        $entityType = array_key_exists('entity_type', $body)
            ? (string) $body['entity_type']
            : (string) ($existing['entity_type'] ?? '');
        $rawEntityId = array_key_exists('entity_id', $body)
            ? $body['entity_id']
            : ($existing['entity_id'] ?? null);
        $entityType = in_array($entityType, ['feature', 'animal', 'section'], true) ? $entityType : '';
        $entityId = null;
        if ($entityType !== '') {
            $entityId = (int) $rawEntityId;
            if ($entityId <= 0) {
                throw new FarmStoreError(400, 'Choose an area, section or animal for the reminder.');
            }
            if ($entityType === 'feature' && !$this->feature($entityId)) {
                throw new FarmStoreError(400, 'That area or fence is no longer on the map.');
            }
            if ($entityType === 'animal' && !$this->animal($entityId)) {
                throw new FarmStoreError(400, 'That animal is no longer on the list.');
            }
            if ($entityType === 'section') {
                try {
                    $this->sectionById($entityId);
                } catch (FarmStoreError) {
                    throw new FarmStoreError(400, 'That monitoring section is no longer in the area.');
                }
            }
        }
        $done = array_key_exists('done', $body) ? (bool) $body['done'] : (bool) ($existing['done'] ?? false);
        $assignee = array_key_exists('assignee', $body)
            ? mb_substr(trim((string) $body['assignee']), 0, 80)
            : (string) ($existing['assignee'] ?? '');
        $doneBy = (string) ($existing['done_by'] ?? '');
        $doneAt = $existing['done_at'] ?? null;
        if ($done && !($existing['done'] ?? false)) {
            $doneBy = array_key_exists('done_by', $body) && trim((string) $body['done_by']) !== ''
                ? mb_substr(trim((string) $body['done_by']), 0, 80)
                : ($this->actor !== '' ? mb_substr($this->actor, 0, 80) : $assignee);
            $doneAt = gmdate('Y-m-d H:i:s');
        } elseif (!$done) {
            $doneBy = '';
            $doneAt = null;
        }
        $proofId = array_key_exists('proof_photo_id', $body)
            ? (int) $body['proof_photo_id']
            : ($existing['proof_photo_id'] ?? null);
        if ($proofId !== null && $proofId <= 0) {
            $proofId = null;
        }
        if ($proofId !== null) {
            $reminderId = (int) ($existing['id'] ?? 0);
            if ($reminderId <= 0) {
                throw new FarmStoreError(400, 'Add the task first, then add a proof photo.');
            }
            $photoCheck = $this->pdo->prepare(
                "SELECT id FROM `{$this->photos}` WHERE id = ? AND farm_id = ? AND entity_type = 'reminder' AND entity_id = ? AND deleted_at IS NULL"
            );
            $photoCheck->execute([$proofId, $this->farmId, $reminderId]);
            if ($photoCheck->fetchColumn() === false) {
                throw new FarmStoreError(400, 'Choose a proof photo from this reminder.');
            }
        }
        return [
            'title' => $title,
            'kind' => $kind,
            'due_on' => $due,
            'repeat_days' => $repeatDays,
            'note' => $note,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'done' => $done,
            'assignee' => $assignee,
            'done_by' => $doneBy,
            'done_at' => $doneAt,
            'proof_photo_id' => $proofId,
        ];
    }

    /* -------------------------------- history ------------------------------ */

    private function historyFilters(
        ?string $entityType,
        ?int $entityId,
        ?string $from,
        ?string $to,
        ?string $actor,
        ?int $before = null
    ): array {
        $fromDate = $this->isoDateFilter($from, 'the start date');
        $toDate = $this->isoDateFilter($to, 'the end date');
        if ($fromDate !== null && $toDate !== null && $fromDate > $toDate) {
            throw new FarmStoreError(400, 'The start date must be on or before the end date.');
        }
        $sql = " FROM `{$this->history}` WHERE farm_id = ?";
        $params = [$this->farmId];
        if ($entityType !== null && in_array($entityType, ['feature', 'animal', 'farm', 'record', 'reminder', 'photo'], true)) {
            if ($entityType === 'record' && $entityId !== null && $entityId > 0) {
                $sql .= " AND entity_type = 'record' AND target_type = 'feature' AND target_id = ?";
                $params[] = $entityId;
            } else {
                $sql .= ' AND entity_type = ?';
                $params[] = $entityType;
                if ($entityId !== null && $entityId > 0) {
                    $sql .= ' AND entity_id = ?';
                    $params[] = $entityId;
                }
            }
        }
        if ($fromDate !== null) {
            $sql .= ' AND created_at >= ?';
            $params[] = $fromDate . ' 00:00:00';
        }
        if ($toDate !== null) {
            $sql .= ' AND created_at < DATE_ADD(?, INTERVAL 1 DAY)';
            $params[] = $toDate;
        }
        $actorName = $actor === null ? '' : trim($actor);
        if ($actorName !== '') {
            $sql .= ' AND actor = ?';
            $params[] = mb_substr($actorName, 0, 120);
        }
        if ($before !== null && $before > 0) {
            $sql .= ' AND id < ?';
            $params[] = $before;
        }
        return [$sql, $params];
    }

    public function history(
        int $limit = 50,
        ?string $entityType = null,
        ?int $entityId = null,
        ?string $from = null,
        ?string $to = null,
        ?string $actor = null,
        ?int $before = null,
        ?int $page = null,
        ?int $perPage = null
    ): array {
        $limit = max(1, min(200, $limit));
        $paged = $page !== null || $perPage !== null;
        [$where, $params] = $this->historyFilters($entityType, $entityId, $from, $to, $actor, $before);
        $total = null;
        if ($paged) {
            $perPage = $perPage === null ? 50 : max(1, min(200, $perPage));
            $page = max(1, $page ?? 1);
            $countStmt = $this->pdo->prepare('SELECT COUNT(*)' . $where);
            $countStmt->execute($params);
            $total = (int) $countStmt->fetchColumn();
            $sql = 'SELECT *' . $where . ' ORDER BY id DESC LIMIT ' . $perPage . ' OFFSET ' . (($page - 1) * $perPage);
        } else {
            $sql = 'SELECT *' . $where . ' ORDER BY id DESC LIMIT ' . $limit;
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = array_map(fn (array $row): array => [
            'id' => (int) $row['id'],
            'entity_type' => $row['entity_type'],
            'entity_id' => (int) $row['entity_id'],
            'action' => $row['action'],
            'summary' => $row['summary'],
            'actor' => (string) ($row['actor'] ?? ''),
            'target_type' => (string) ($row['target_type'] ?? ''),
            'target_id' => (int) ($row['target_id'] ?? 0),
            'batch_id' => (string) ($row['batch_id'] ?? ''),
            'can_restore' => $this->historyCanRestore($row),
            'batch_restorable' => (string) ($row['batch_id'] ?? '') !== ''
                && ($this->isSimpleRestorable($row) || $this->historyCanRestore($row)),
            'created_at' => $row['created_at'],
        ], $stmt->fetchAll());
        if (!$paged) {
            return $rows;
        }
        return [
            'items' => $rows,
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'pages' => $total > 0 ? (int) ceil($total / $perPage) : 0,
        ];
    }

    /** History entries that changed one gate of an area, newest first. */
    public function gateHistory(int $featureId, string $gateId): array
    {
        $gateId = trim($gateId);
        if ($featureId <= 0 || !$this->feature($featureId)) {
            throw new FarmStoreError(404, 'Area or feature not found.');
        }
        if (!preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,31}$/', $gateId)) {
            return [];
        }
        $stmt = $this->pdo->prepare(
            "SELECT id, action, summary, details, actor, created_at FROM `{$this->history}`
             WHERE farm_id = ? AND entity_type = 'feature' AND entity_id = ? ORDER BY id DESC LIMIT 300"
        );
        $stmt->execute([$this->farmId, $featureId]);
        $findGate = static function (mixed $list) use ($gateId): ?array {
            if (!is_array($list)) {
                return null;
            }
            foreach ($list as $gate) {
                if (is_array($gate) && (string) ($gate['id'] ?? '') === $gateId) {
                    return $gate;
                }
            }
            return null;
        };
        $items = [];
        foreach ($stmt->fetchAll() as $row) {
            $details = json_decode((string) ($row['details'] ?? ''), true);
            $before = is_array($details) ? $findGate($details['before']['gates'] ?? null) : null;
            $after = is_array($details) ? $findGate($details['after_gates'] ?? null) : null;
            if ($before === null && $after === null) {
                continue;
            }
            $items[] = [
                'id' => (int) $row['id'],
                'action' => (string) $row['action'],
                'summary' => (string) $row['summary'],
                'actor' => (string) ($row['actor'] ?? ''),
                'created_at' => (string) $row['created_at'],
                'before' => $before,
                'after' => $after,
            ];
        }
        return $items;
    }

    /** Distinct non-empty actor names in this farm history. */
    public function historyActors(): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT DISTINCT actor FROM `{$this->history}`
             WHERE farm_id = ? AND actor <> '' ORDER BY actor COLLATE utf8mb4_unicode_ci"
        );
        $stmt->execute([$this->farmId]);
        return array_values(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** Export filtered farm history as CSV. */
    public function exportHistoryCsv(
        ?string $entityType = null,
        ?int $entityId = null,
        ?string $from = null,
        ?string $to = null,
        ?string $actor = null
    ): array {
        [$where, $params] = $this->historyFilters($entityType, $entityId, $from, $to, $actor);
        $sql = "SELECT created_at, entity_type, action, summary, actor" . $where . ' ORDER BY id DESC LIMIT 10000';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $lines = [$this->csvLine(['date', 'type', 'action', 'summary', 'user'])];
        foreach ($stmt->fetchAll() as $row) {
            $lines[] = $this->csvLine([
                $row['created_at'],
                $row['entity_type'],
                $row['action'],
                $row['summary'],
                (string) ($row['actor'] ?? ''),
            ]);
        }
        return [
            'filename' => 'farm-history-' . gmdate('Y-m-d') . '.csv',
            'csv' => implode("\r\n", $lines) . "\r\n",
        ];
    }

    private function historyRow(int $id): array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM `{$this->history}` WHERE id = ? AND farm_id = ?");
        $stmt->execute([$id, $this->farmId]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new FarmStoreError(404, 'History entry not found.');
        }
        return $row;
    }

    private function historyBefore(array $row): ?array
    {
        $details = json_decode((string) ($row['details'] ?? ''), true);
        return is_array($details) && is_array($details['before'] ?? null) ? $details['before'] : null;
    }

    private function historyFieldLabels(string $entityType): array
    {
        return match ($entityType) {
            'feature' => [
                'name' => 'Name', 'category' => 'Type', 'crop_type' => 'Crop type',
                'planted_on' => 'Planted', 'harvest_on' => 'Harvest', 'fence_type' => 'Fence type',
                'asset_type' => 'Asset type', 'irrigation_type' => 'Irrigation type',
                'water_supply_type' => 'Water supply', 'color' => 'Colour', 'notes' => 'Notes',
                'points' => 'Shape', 'gates' => 'Gates', 'grazing_days' => 'Grazing days',
                'rest_days' => 'Rest days',
            ],
            'animal' => [
                'eid' => 'eID', 'name' => 'Name', 'species' => 'Species', 'sex' => 'Sex',
                'dob' => 'Date of birth', 'weight_kg' => 'Weight (kg)', 'health' => 'Health',
                'health_notes' => 'Health notes', 'area_id' => 'Area',
                'area_since' => 'In area since', 'move_on' => 'Planned move',
            ],
            'farm' => [
                'name' => 'Farm name', 'area_unit' => 'Area unit', 'distance_unit' => 'Distance unit',
                'timezone' => 'Time zone', 'pic' => 'PIC', 'abn' => 'ABN',
                'label_mode' => 'Label choice', 'label_names_only' => 'Names only',
                'layer_labels' => 'Layer labels', 'saved_views' => 'Saved views',
                'movement_destinations' => 'Destinations',
            ],
            'record' => [
                'feature_id' => 'Area', 'kind' => 'Type', 'record_date' => 'Date', 'note' => 'Note',
            ],
            'reminder' => [
                'title' => 'Title', 'kind' => 'Kind', 'due_on' => 'Due date',
                'repeat_days' => 'Repeat days', 'note' => 'Note', 'done' => 'Done',
                'entity_type' => 'Linked item type', 'entity_id' => 'Linked item',
            ],
            'photo' => ['caption' => 'Caption', 'taken_at' => 'Taken at', 'lat' => 'Latitude', 'lng' => 'Longitude'],
            default => [],
        };
    }

    private function historyCanRestore(array $row): bool
    {
        $type = (string) $row['entity_type'];
        $action = (string) $row['action'];
        if ($type === 'farm' && $action === 'geojson') {
            $details = json_decode((string) ($row['details'] ?? ''), true);
            return is_array($details) && (bool) $this->csvImportIdList($details, 'feature_ids');
        }
        if ($type === 'farm' && $action === 'csv-import') {
            $details = json_decode((string) ($row['details'] ?? ''), true);
            if (!is_array($details)) {
                return false;
            }
            foreach (['feature_ids', 'animal_ids', 'record_ids', 'animal_record_ids', 'reminder_ids'] as $key) {
                if ($this->csvImportIdList($details, $key)) {
                    return true;
                }
            }
            return false;
        }
        if (!in_array($type, ['feature', 'animal', 'farm', 'record', 'reminder', 'photo'], true)) {
            return false;
        }
        $details = json_decode((string) ($row['details'] ?? ''), true);
        if ($type === 'animal' && $action === 'record-update') {
            return is_array($details) && is_array($details['before'] ?? null);
        }
        if ($type === 'photo' && $action === 'photo-delete') {
            return false;
        }
        return is_array($details) && is_array($details['before'] ?? null);
    }

    private function historyChanges(string $entityType, ?array $current, array $before): array
    {
        $labels = $this->historyFieldLabels($entityType);
        $changes = [];
        foreach ($labels as $field => $label) {
            $inCurrent = is_array($current) && array_key_exists($field, $current);
            $inBefore = array_key_exists($field, $before);
            if (!$inCurrent && !$inBefore) {
                continue;
            }
            $from = $inCurrent ? $this->historyPreviewValue($entityType, $field, $current[$field] ?? null) : '—';
            $to = $inBefore ? $this->historyPreviewValue($entityType, $field, $before[$field] ?? null) : '—';
            $different = !$inCurrent || !$inBefore
                || json_encode($current[$field] ?? null) !== json_encode($before[$field] ?? null);
            if (!$different) {
                continue;
            }
            if (in_array($field, ['points', 'gates'], true) && $from === $to) {
                $to .= ' (different layout)';
            }
            $changes[] = ['label' => $label, 'from' => $from, 'to' => $to];
        }
        if ($entityType === 'animal' || $entityType === 'reminder') {
            $latField = $entityType === 'animal' ? 'lat' : null;
            if ($latField !== null) {
                $pos = static fn (?array $row): string => (isset($row['lat'], $row['lng'])
                    && $row['lat'] !== null && $row['lng'] !== null)
                    ? (string) ((float) $row['lat']) . ', ' . (string) ((float) $row['lng'])
                    : 'No position';
                if (($current['lat'] ?? null) !== ($before['lat'] ?? null)
                    || ($current['lng'] ?? null) !== ($before['lng'] ?? null)) {
                    $changes[] = ['label' => 'Position', 'from' => $pos($current), 'to' => $pos($before)];
                }
            }
        }
        return $changes;
    }

    private function historyPreviewValue(string $entityType, string $field, mixed $value): string
    {
        if ($field === 'points') {
            return count(is_array($value) ? $value : []) . ' points';
        }
        if ($field === 'gates') {
            return count(is_array($value) ? $value : []) . ' gates';
        }
        if (in_array($field, ['area_id', 'entity_id'], true) && $entityType !== 'farm') {
            if ($value === null || $value === '') {
                return 'None';
            }
            if ($entityType === 'animal' || $entityType === 'reminder') {
                return $this->areaLabel((int) $value);
            }
        }
        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }
        if ($field === 'saved_views' && is_array($value)) {
            $names = array_map(static fn ($view): string => is_array($view) ? (string) ($view['name'] ?? 'View') : (string) $view, $value);
            return count($value) . ' ' . (count($value) === 1 ? 'view' : 'views')
                . ($names ? ': ' . implode(', ', array_slice($names, 0, 3)) . (count($names) > 3 ? '…' : '') : '');
        }
        if ($field === 'movement_destinations' && is_array($value)) {
            $names = array_map(static fn ($item): string => is_array($item) ? (string) ($item['name'] ?? 'Destination') : (string) $item, $value);
            return count($value) . ' ' . (count($value) === 1 ? 'destination' : 'destinations')
                . ($names ? ': ' . implode(', ', array_slice($names, 0, 3)) . (count($names) > 3 ? '…' : '') : '');
        }
        if (is_array($value)) {
            if ($field === 'layer_labels') {
                $on = [];
                foreach ($value as $key => $flag) {
                    if ($flag) {
                        $on[] = (string) $key;
                    }
                }
                return $on ? implode(', ', $on) : 'None';
            }
            return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        if ($value === null) {
            return '';
        }
        return (string) $value;
    }

    /** Show what a history restore would change before it runs. */
    public function historyPreview(int $id): array
    {
        $row = $this->historyRow($id);
        $out = [
            'id' => (int) $row['id'],
            'entity_type' => $row['entity_type'],
            'entity_id' => (int) $row['entity_id'],
            'action' => $row['action'],
            'summary' => $row['summary'],
            'actor' => (string) ($row['actor'] ?? ''),
            'batch_id' => (string) ($row['batch_id'] ?? ''),
            'created_at' => $row['created_at'],
            'entity_label' => '',
            'can_restore' => false,
            'reason' => '',
            'changes' => [],
        ];
        $entityType = (string) $row['entity_type'];
        $action = (string) $row['action'];
        $entityId = (int) $row['entity_id'];
        if ($entityType === 'farm' && $action === 'geojson') {
            $details = json_decode((string) ($row['details'] ?? ''), true);
            $ids = is_array($details['feature_ids'] ?? null) ? array_map('intval', $details['feature_ids']) : [];
            $active = 0;
            if ($ids) {
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                $stmt = $this->pdo->prepare(
                    "SELECT COUNT(*) FROM `{$this->features}` WHERE farm_id = ? AND deleted_at IS NULL AND id IN ({$placeholders})"
                );
                $stmt->execute(array_merge([$this->farmId], $ids));
                $active = (int) $stmt->fetchColumn();
            }
            $out['entity_label'] = 'GeoJSON import';
            if ($active <= 0) {
                $out['reason'] = 'These imported map features are already in the bin.';
                return $out;
            }
            $out['changes'] = [[
                'label' => 'Map features', 'from' => "{$active} on the map",
                'to' => 'Move ' . $active . ' to the bin',
            ]];
            $out['can_restore'] = true;
            return $out;
        }
        if ($entityType === 'farm' && $action === 'csv-import') {
            $details = json_decode((string) ($row['details'] ?? ''), true);
            $counts = $this->csvImportActiveCounts($details);
            $total = array_sum($counts);
            $out['entity_label'] = 'CSV import';
            if ($total <= 0) {
                $out['reason'] = 'These imported rows are already gone.';
                return $out;
            }
            $parts = [];
            foreach (['features' => 'areas', 'animals' => 'animals', 'records' => 'records',
                'animal_records' => 'animal records', 'reminders' => 'reminders'] as $key => $label) {
                if (($counts[$key] ?? 0) > 0) {
                    $parts[] = $counts[$key] . ' ' . $label;
                }
            }
            $out['changes'] = [[
                'label' => 'Imported rows', 'from' => implode(', ', $parts),
                'to' => 'Remove the imported rows',
            ]];
            $out['can_restore'] = true;
            return $out;
        }
        if (!in_array($entityType, ['feature', 'animal', 'farm', 'record', 'reminder', 'photo'], true)) {
            $out['reason'] = 'This history entry cannot be restored.';
            return $out;
        }
        $before = $this->historyBefore($row);
        if (!$before) {
            $out['reason'] = 'This history entry cannot be restored.';
            return $out;
        }
        if ($entityType === 'animal' && $action === 'record-update') {
            $stmt = $this->pdo->prepare("SELECT * FROM `{$this->animalRecords}` WHERE id = ? AND farm_id = ?");
            $stmt->execute([(int) ($before['id'] ?? 0), $this->farmId]);
            $currentRow = $stmt->fetch();
            $current = is_array($currentRow) ? [
                'kind' => $currentRow['kind'], 'record_date' => $currentRow['record_date'],
                'weight_kg' => $currentRow['weight_kg'], 'note' => $currentRow['note'],
                'medicine' => (string) $currentRow['medicine'], 'dose' => (string) $currentRow['dose'],
                'withdrawal_until' => $currentRow['withdrawal_until'],
            ] : null;
            $out['entity_label'] = 'Animal record';
            $out['changes'] = [
                ['label' => 'Note', 'from' => (string) ($current['note'] ?? '—'), 'to' => (string) ($before['note'] ?? '')],
                ['label' => 'Medicine', 'from' => (string) ($current['medicine'] ?? '—'), 'to' => (string) ($before['medicine'] ?? '')],
                ['label' => 'Withdrawal until', 'from' => (string) ($current['withdrawal_until'] ?? '—'), 'to' => (string) ($before['withdrawal_until'] ?? '')],
            ];
        } elseif ($entityType === 'feature') {
            $current = $this->feature($entityId);
            if (!$current) {
                $out['reason'] = 'That area or fence is no longer on the map.';
                return $out;
            }
            $out['entity_label'] = (string) ($current['name'] ?? $before['name'] ?? 'Area');
            $out['changes'] = $this->historyChanges('feature', $current, $before);
        } elseif ($entityType === 'animal') {
            $current = $this->animal($entityId);
            if (!$current) {
                $out['reason'] = 'That animal is no longer on the list.';
                return $out;
            }
            $out['entity_label'] = $this->animalLabel($current);
            $out['changes'] = $this->historyChanges('animal', $current, $before);
        } elseif ($entityType === 'farm') {
            $current = $this->farmById($entityId);
            if (!$current) {
                $out['reason'] = 'That farm is no longer available.';
                return $out;
            }
            $out['entity_label'] = (string) $current['name'];
            $out['changes'] = $this->historyChanges('farm', $current, $before);
        } elseif ($entityType === 'record') {
            $stmt = $this->pdo->prepare("SELECT * FROM `{$this->records}` WHERE id = ? AND farm_id = ?");
            $stmt->execute([$entityId, $this->farmId]);
            $currentRow = $stmt->fetch();
            $current = is_array($currentRow) && ($currentRow['deleted_at'] ?? null) === null ? [
                'feature_id' => (int) $currentRow['feature_id'], 'kind' => $currentRow['kind'],
                'record_date' => $currentRow['record_date'], 'note' => $currentRow['note'],
            ] : null;
            $featureId = (int) ($current['feature_id'] ?? $before['feature_id'] ?? 0);
            $feature = $featureId > 0 ? $this->feature($featureId) : null;
            if (!$feature) {
                $out['reason'] = 'The area for this record is no longer on the map.';
                return $out;
            }
            $out['entity_label'] = (string) $feature['name'];
            $out['changes'] = $this->historyChanges('record', $current, $before);
        } elseif ($entityType === 'reminder') {
            $current = $this->reminder($entityId);
            if (!$current && $action === 'update') {
                $out['reason'] = 'That reminder is no longer on the list.';
                return $out;
            }
            $out['entity_label'] = (string) ($current['title'] ?? $before['title'] ?? 'Reminder');
            $out['changes'] = $this->historyChanges('reminder', $current, $before);
        } else {
            $stmt = $this->pdo->prepare("SELECT * FROM `{$this->photos}` WHERE id = ? AND farm_id = ?");
            $stmt->execute([$entityId, $this->farmId]);
            $photo = $stmt->fetch();
            if (!$photo) {
                $out['reason'] = 'That photo is no longer available.';
                return $out;
            }
            $current = ['caption' => $photo['caption']] + $this->photoPlaceFields($photo);
            $out['entity_label'] = 'Photo';
            $out['changes'] = $this->historyChanges('photo', $current, $before);
        }
        if (!$out['changes']) {
            $out['reason'] = 'The current data already matches this earlier change.';
            return $out;
        }
        $out['can_restore'] = true;
        return $out;
    }

    /** Put a feature or animal back to the state before the chosen change. */
    public function restoreHistory(int $id): array
    {
        $row = $this->historyRow($id);
        $entityType = (string) $row['entity_type'];
        $action = (string) $row['action'];
        $entityId = (int) $row['entity_id'];
        $this->lastHistoryId = 0;
        if ($entityType === 'farm' && $action === 'geojson') {
            $result = $this->undoGeoJsonImport($id);
            return [
                'entity_type' => 'farm', 'action' => 'geojson-undo',
                'features' => $result['features'], 'undo_entry_id' => 0,
            ];
        }
        if ($entityType === 'farm' && $action === 'csv-import') {
            $result = $this->undoCsvImport($id);
            return [
                'entity_type' => 'farm', 'action' => 'csv-import-undo',
                'features' => $result['features'], 'animals' => $result['animals'],
                'records' => $result['records'], 'animal_records' => $result['animal_records'],
                'reminders' => $result['reminders'], 'undo_entry_id' => $result['undo_entry_id'],
            ];
        }
        $simple = $this->restoreSimpleHistory($row);
        if ($simple !== null) {
            return $simple;
        }
        $before = $this->historyBefore($row);
        if (!$before) {
            throw new FarmStoreError(400, 'This history entry cannot be restored.');
        }
        if ($entityType === 'feature') {
            $current = $this->feature($entityId);
            if (!$current) {
                throw new FarmStoreError(404, 'That area or fence is no longer on the map.');
            }
            $body = ['base_version' => $current['version']];
            foreach (['name', 'category', 'crop_type', 'fence_type', 'asset_type', 'irrigation_type', 'water_supply_type', 'color', 'notes', 'planted_on', 'harvest_on', 'points', 'gates', 'grazing_days', 'rest_days'] as $field) {
                if (array_key_exists($field, $before)) {
                    $body[$field] = $before[$field];
                }
            }
            $entity = $this->updateFeature($entityId, $body);
            return ['entity_type' => 'feature', 'entity' => $entity, 'undo_entry_id' => $this->lastHistoryId];
        }
        if ($entityType === 'animal' && $action === 'record-update') {
            $recordId = (int) ($before['id'] ?? 0);
            if ($recordId <= 0) {
                throw new FarmStoreError(400, 'This history entry cannot be restored.');
            }
            $stmt = $this->pdo->prepare("SELECT * FROM `{$this->animalRecords}` WHERE id = ? AND farm_id = ?");
            $stmt->execute([$recordId, $this->farmId]);
            $current = $stmt->fetch();
            if (!$current) {
                throw new FarmStoreError(404, 'That animal record is no longer available.');
            }
            $update = $this->pdo->prepare(
                "UPDATE `{$this->animalRecords}` SET kind = ?, record_date = ?, weight_kg = ?, note = ?, medicine = ?, dose = ?, withdrawal_until = ?, deleted_at = NULL, version = version + 1
                 WHERE id = ? AND farm_id = ?"
            );
            $update->execute([
                (string) ($before['kind'] ?? 'treatment'), $before['record_date'] ?? null,
                $before['weight_kg'] ?? null, (string) ($before['note'] ?? ''),
                (string) ($before['medicine'] ?? ''), (string) ($before['dose'] ?? ''),
                $before['withdrawal_until'] ?? null, $recordId, $this->farmId,
            ]);
            foreach ($this->animalRecords((int) $current['animal_id']) as $record) {
                if ($record['id'] === $recordId) {
                    return ['entity_type' => 'animal_record', 'entity' => $record, 'undo_entry_id' => 0];
                }
            }
            throw new FarmStoreError(500, 'The animal record could not be read back.');
        }
        if ($entityType === 'animal') {
            $current = $this->animal($entityId);
            if (!$current) {
                throw new FarmStoreError(404, 'That animal is no longer on the list.');
            }
            $body = ['base_version' => $current['version']];
            foreach (['eid', 'name', 'species', 'sex', 'dob', 'weight_kg', 'health', 'health_notes', 'area_id', 'lat', 'lng', 'area_since', 'move_on'] as $field) {
                if (array_key_exists($field, $before)) {
                    $body[$field] = $before[$field];
                }
            }
            if (isset($body['area_id']) && $body['area_id'] !== null) {
                $area = $this->feature((int) $body['area_id']);
                if (!$area || !$this->isAnimalArea($area)) {
                    $body['area_id'] = null;
                }
            }
            $entity = $this->updateAnimal($entityId, $body);
            return ['entity_type' => 'animal', 'entity' => $entity, 'undo_entry_id' => $this->lastHistoryId];
        }
        if ($entityType === 'farm') {
            $current = $this->farmById($entityId);
            if (!$current) {
                throw new FarmStoreError(404, 'Farm not found.');
            }
            $body = ['base_version' => $current['version']];
            foreach (['name', 'area_unit', 'distance_unit', 'timezone', 'pic', 'abn', 'label_mode', 'label_names_only', 'layer_labels', 'saved_views', 'movement_destinations'] as $field) {
                if (array_key_exists($field, $before)) {
                    $body[$field] = $before[$field];
                }
            }
            $entity = $this->updateFarm($entityId, $body);
            return ['entity_type' => 'farm', 'entity' => $entity, 'undo_entry_id' => $this->lastHistoryId];
        }
        if ($entityType === 'record') {
            $stmt = $this->pdo->prepare("SELECT id FROM `{$this->records}` WHERE id = ? AND farm_id = ?");
            $stmt->execute([$entityId, $this->farmId]);
            $current = $stmt->fetch();
            $restoreKind = (string) ($before['kind'] ?? 'other');
            $restoreRawYield = $before['yield_amount'] ?? null;
            $restoreYield = $restoreKind === 'harvest' && $restoreRawYield !== null && $restoreRawYield !== '' && is_numeric($restoreRawYield)
                ? max(0.0, round((float) $restoreRawYield, 2)) : null;
            $restoreUnitRaw = trim((string) ($before['yield_unit'] ?? ''));
            $restoreUnit = $restoreYield === null ? ''
                : (in_array($restoreUnitRaw, self::YIELD_UNITS, true) ? $restoreUnitRaw : 'kg');
            if ($current && array_key_exists('note', $before)) {
                $update = $this->pdo->prepare(
                    "UPDATE `{$this->records}` SET note = ?, kind = ?, record_date = ?, yield_amount = ?, yield_unit = ?, deleted_at = NULL, version = version + 1 WHERE id = ? AND farm_id = ?"
                );
                $update->execute([
                    (string) ($before['note'] ?? ''), $restoreKind,
                    $before['record_date'] ?? null, $restoreYield, $restoreUnit, $entityId, $this->farmId,
                ]);
            } else {
                if ($current) {
                    throw new FarmStoreError(400, 'This history entry cannot be restored.');
                }
                $featureId = (int) ($before['feature_id'] ?? 0);
                if ($featureId <= 0 || !$this->feature($featureId)) {
                    throw new FarmStoreError(404, 'That area is no longer on the map.');
                }
                $insert = $this->pdo->prepare(
                    "INSERT INTO `{$this->records}` (farm_id, feature_id, kind, record_date, note, yield_amount, yield_unit) VALUES (?, ?, ?, ?, ?, ?, ?)"
                );
                $insert->execute([
                    $this->farmId, $featureId, $restoreKind,
                    $before['record_date'] ?? null, (string) ($before['note'] ?? ''), $restoreYield, $restoreUnit,
                ]);
            }
            $recordId = $current ? $entityId : (int) $this->pdo->lastInsertId();
            $found = null;
            foreach ($this->records((int) ($before['feature_id'] ?? 0)) as $record) {
                if ($record['id'] === $recordId) {
                    $found = $record;
                    break;
                }
            }
            return ['entity_type' => 'record', 'entity' => $found, 'undo_entry_id' => 0];
        }
        if ($entityType === 'reminder') {
            $current = $this->reminder($entityId);
            if (!$current && $action === 'delete' && $this->reminder($entityId, true)) {
                $this->restoreReminder($entityId);
                $current = $this->reminder($entityId);
            }
            if ($current) {
                $body = ['base_version' => $current['version']];
                foreach (['title', 'kind', 'due_on', 'repeat_days', 'note', 'done', 'entity_type', 'entity_id'] as $field) {
                    if (array_key_exists($field, $before)) {
                        $body[$field] = $before[$field];
                    }
                }
                $entity = $this->updateReminder($entityId, $body);
                return ['entity_type' => 'reminder', 'entity' => $entity, 'undo_entry_id' => $this->lastHistoryId];
            }
            if ($action === 'delete') {
                $body = [];
                foreach (['title', 'kind', 'due_on', 'repeat_days', 'note', 'done', 'entity_type', 'entity_id'] as $field) {
                    if (array_key_exists($field, $before)) {
                        $body[$field] = $before[$field];
                    }
                }
                if (($body['entity_type'] ?? '') !== '' && isset($body['entity_id'])) {
                    $linked = (string) $body['entity_type'] === 'feature'
                        ? $this->feature((int) $body['entity_id'])
                        : $this->animal((int) $body['entity_id']);
                    if (!$linked) {
                        $body['entity_type'] = '';
                        $body['entity_id'] = null;
                    }
                }
                $entity = $this->createReminder($body);
                return ['entity_type' => 'reminder', 'entity' => $entity, 'undo_entry_id' => 0];
            }
            throw new FarmStoreError(404, 'That reminder is no longer on the list.');
        }
        if ($entityType === 'photo') {
            $stmt = $this->pdo->prepare("SELECT * FROM `{$this->photos}` WHERE id = ? AND farm_id = ?");
            $stmt->execute([$entityId, $this->farmId]);
            $photo = $stmt->fetch();
            if (!$photo) {
                throw new FarmStoreError(404, 'That photo is no longer available.');
            }
            $currentFields = $this->photoPlaceFields($photo);
            $body = ['base_version' => (int) $photo['version']];
            $caption = null;
            if (array_key_exists('caption', $before) && $before['caption'] !== $photo['caption']) {
                $caption = (string) $before['caption'];
            }
            $changed = $caption !== null;
            foreach (['taken_at', 'lat', 'lng'] as $field) {
                if (!array_key_exists($field, $before)) {
                    continue;
                }
                if (json_encode($currentFields[$field]) !== json_encode($before[$field])) {
                    $changed = true;
                }
            }
            if ($changed) {
                if (array_key_exists('taken_at', $before)) {
                    $body['taken_at'] = $before['taken_at'];
                }
                if (array_key_exists('lat', $before) || array_key_exists('lng', $before)) {
                    $body['lat'] = $before['lat'] ?? null;
                    $body['lng'] = $before['lng'] ?? null;
                }
                $entity = $this->updatePhotoCaption($entityId, $caption, $body);
                return ['entity_type' => 'photo', 'entity' => $entity, 'undo_entry_id' => $this->lastHistoryId];
            }
            throw new FarmStoreError(400, 'The current data already matches this earlier change.');
        }
        throw new FarmStoreError(400, 'This history entry cannot be restored.');
    }

    private function isSimpleRestorable(array $row): bool
    {
        $entityType = (string) $row['entity_type'];
        $action = (string) $row['action'];
        if ($action === 'create' && in_array($entityType, ['feature', 'animal', 'reminder', 'record', 'photo'], true)) {
            return true;
        }
        if ($entityType === 'animal' && $action === 'record') {
            $details = json_decode((string) ($row['details'] ?? ''), true);
            return is_array($details['record'] ?? null);
        }
        return false;
    }

    /** Undo a simple create or animal record row for a batch restore. */
    private function restoreSimpleHistory(array $row): ?array
    {
        $entityType = (string) $row['entity_type'];
        $action = (string) $row['action'];
        $entityId = (int) $row['entity_id'];
        if ($action === 'create' && in_array($entityType, ['feature', 'animal', 'reminder', 'record', 'photo'], true)) {
            if ($entityType === 'feature') {
                if ($this->feature($entityId)) {
                    $this->deleteFeature($entityId);
                    return ['entity_type' => 'feature', 'deleted' => true, 'undo_entry_id' => $this->lastHistoryId];
                }
                return ['entity_type' => 'feature', 'noop' => true, 'undo_entry_id' => 0];
            }
            if ($entityType === 'animal') {
                if ($this->animal($entityId)) {
                    $this->deleteAnimal($entityId);
                    return ['entity_type' => 'animal', 'deleted' => true, 'undo_entry_id' => $this->lastHistoryId];
                }
                return ['entity_type' => 'animal', 'noop' => true, 'undo_entry_id' => 0];
            }
            if ($entityType === 'reminder') {
                if ($this->reminder($entityId)) {
                    $this->deleteReminder($entityId);
                    return ['entity_type' => 'reminder', 'deleted' => true, 'undo_entry_id' => $this->lastHistoryId];
                }
                return ['entity_type' => 'reminder', 'noop' => true, 'undo_entry_id' => 0];
            }
            if ($entityType === 'record') {
                $stmt = $this->pdo->prepare("SELECT id FROM `{$this->records}` WHERE id = ? AND farm_id = ? AND deleted_at IS NULL");
                $stmt->execute([$entityId, $this->farmId]);
                if ($stmt->fetchColumn() !== false) {
                    $this->deleteRecord($entityId);
                    return ['entity_type' => 'record', 'deleted' => true, 'undo_entry_id' => $this->lastHistoryId];
                }
                return ['entity_type' => 'record', 'noop' => true, 'undo_entry_id' => 0];
            }
            $stmt = $this->pdo->prepare("SELECT id FROM `{$this->photos}` WHERE id = ? AND farm_id = ? AND deleted_at IS NULL");
            $stmt->execute([$entityId, $this->farmId]);
            if ($stmt->fetchColumn() !== false) {
                $this->deletePhoto($entityId);
                return ['entity_type' => 'photo', 'deleted' => true, 'undo_entry_id' => $this->lastHistoryId];
            }
            return ['entity_type' => 'photo', 'noop' => true, 'undo_entry_id' => 0];
        }
        if ($entityType === 'animal' && $action === 'record') {
            $details = json_decode((string) ($row['details'] ?? ''), true);
            $record = is_array($details['record'] ?? null) ? $details['record'] : null;
            if (!$record) {
                return null;
            }
            if (!empty($details['created'])) {
                $stmt = $this->pdo->prepare(
                    "UPDATE `{$this->animalRecords}` SET deleted_at = NOW(), version = version + 1 WHERE id = ? AND farm_id = ? AND deleted_at IS NULL"
                );
                $stmt->execute([(int) ($record['id'] ?? 0), $this->farmId]);
                return ['entity_type' => 'animal_record', 'deleted' => $stmt->rowCount(), 'undo_entry_id' => 0];
            }
            $stmt = $this->pdo->prepare(
                "SELECT id FROM `{$this->animalRecords}` WHERE id = ? AND farm_id = ?"
            );
            $stmt->execute([(int) ($record['id'] ?? 0), $this->farmId]);
            if ($stmt->fetchColumn() === false) {
                $insert = $this->pdo->prepare(
                    "INSERT INTO `{$this->animalRecords}` (farm_id, animal_id, kind, record_date, weight_kg, note, medicine, dose, withdrawal_until)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
                );
                $insert->execute([
                    $this->farmId,
                    (int) ($record['animal_id'] ?? 0),
                    (string) ($record['kind'] ?? 'treatment'),
                    $record['record_date'] ?? null,
                    $record['weight_kg'] ?? null,
                    (string) ($record['note'] ?? ''),
                    (string) ($record['medicine'] ?? ''),
                    (string) ($record['dose'] ?? ''),
                    $record['withdrawal_until'] ?? null,
                ]);
            } else {
                $update = $this->pdo->prepare(
                    "UPDATE `{$this->animalRecords}` SET deleted_at = NULL, kind = ?, record_date = ?, weight_kg = ?, note = ?, medicine = ?, dose = ?, withdrawal_until = ?, version = version + 1 WHERE id = ? AND farm_id = ?"
                );
                $update->execute([
                    (string) ($record['kind'] ?? 'treatment'),
                    $record['record_date'] ?? null,
                    $record['weight_kg'] ?? null,
                    (string) ($record['note'] ?? ''),
                    (string) ($record['medicine'] ?? ''),
                    (string) ($record['dose'] ?? ''),
                    $record['withdrawal_until'] ?? null,
                    (int) ($record['id'] ?? 0), $this->farmId,
                ]);
            }
            return ['entity_type' => 'animal_record', 'restored' => true, 'undo_entry_id' => 0];
        }
        return null;
    }

    /** Restore every row in one batch operation, newest change first. */
    public function restoreHistoryBatch(string $batchId): array
    {
        $batchId = trim($batchId);
        if (!preg_match('/^[A-Za-z0-9_.:-]{1,40}$/', $batchId)) {
            throw new FarmStoreError(400, 'Choose a valid change batch.');
        }
        $stmt = $this->pdo->prepare(
            "SELECT id, entity_type, action FROM `{$this->history}`
             WHERE farm_id = ? AND batch_id = ? ORDER BY id DESC"
        );
        $stmt->execute([$this->farmId, $batchId]);
        $rows = $stmt->fetchAll();
        if (!$rows) {
            throw new FarmStoreError(404, 'That change batch was not found.');
        }
        $hasGeoJson = false;
        foreach ($rows as $row) {
            if ($row['entity_type'] === 'farm' && in_array($row['action'], ['geojson', 'csv-import'], true)) {
                $hasGeoJson = true;
                break;
            }
        }
        $previousBatch = $this->historyBatch;
        $this->historyBatch = '';
        $ownTransaction = !$hasGeoJson && !$this->pdo->inTransaction();
        if ($ownTransaction) {
            $this->pdo->beginTransaction();
        }
        $restored = 0;
        $skipped = 0;
        try {
            foreach ($rows as $row) {
                $full = $this->historyRow((int) $row['id']);
                if (!$this->isSimpleRestorable($full) && !$this->historyCanRestore($full)) {
                    $skipped += 1;
                    continue;
                }
                $this->restoreHistory((int) $row['id']);
                $restored += 1;
            }
            if ($ownTransaction) {
                $this->pdo->commit();
            }
        } catch (Throwable $error) {
            if ($ownTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        } finally {
            $this->historyBatch = $previousBatch;
        }
        return ['entity_type' => 'batch', 'batch_id' => $batchId, 'restored' => $restored, 'skipped' => $skipped];
    }

    public function beginHistoryBatch(?string $batchId = null): string
    {
        if ($batchId !== null && preg_match('/^[A-Za-z0-9_.:-]{1,40}$/', $batchId)) {
            $this->historyBatch = $batchId;
        } elseif ($this->historyBatch === '') {
            $this->historyBatch = bin2hex(random_bytes(8));
        }
        return $this->historyBatch;
    }

    public function endHistoryBatch(): void
    {
        $this->historyBatch = '';
    }

    private function log(
        string $entityType,
        int $entityId,
        string $action,
        string $summary,
        ?string $details = null,
        string $targetType = '',
        int $targetId = 0
    ): void {
        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$this->history}` (farm_id, entity_type, entity_id, action, summary, details, actor, target_type, target_id, batch_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([
            $this->farmId,
            $entityType,
            $entityId,
            mb_substr($action, 0, 24),
            mb_substr($summary, 0, 240),
            $details === null ? null : mb_substr($details, 0, 60000),
            mb_substr($this->actor, 0, 120),
            in_array($targetType, ['feature', 'animal'], true) ? $targetType : '',
            max(0, $targetId),
            mb_substr($this->historyBatch, 0, 40),
        ]);
        $this->lastHistoryId = (int) $this->pdo->lastInsertId();
    }

    private function assertFresh(array $existing, array $body): void
    {
        if (isset($body['base_version']) && is_numeric($body['base_version'])) {
            if ((int) $existing['version'] !== (int) $body['base_version']) {
                throw new FarmStoreError(
                    409,
                    'This record changed in another tab or session. Reload it and try again.',
                    'stale_version',
                    ['current' => $existing]
                );
            }
        }
    }

    /* ---------------------------- offline replay --------------------------- */

    /** The first saved result for an offline change, so a repeat does not apply it twice. */
    public function clientOp(string $opId): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT result_status, result_body FROM `{$this->clientOps}` WHERE farm_id = ? AND op_id = ?"
        );
        $stmt->execute([$this->farmId, $opId]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }
        return [
            'status' => (int) $row['result_status'],
            'body' => (string) ($row['result_body'] ?? ''),
        ];
    }

    /** Save the result of an offline change under its operation id. */
    public function saveClientOp(string $opId, string $resource, int $status, string $body): void
    {
        $stmt = $this->pdo->prepare(
            "INSERT IGNORE INTO `{$this->clientOps}` (farm_id, op_id, resource, result_status, result_body)
             VALUES (?, ?, ?, ?, ?)"
        );
        $stmt->execute([
            $this->farmId,
            mb_substr($opId, 0, 64),
            mb_substr($resource, 0, 24),
            max(100, min(599, $status)),
            $body,
        ]);
    }

    /* -------------------------------- geojson ------------------------------- */

    /** Areas, fences and gates as a GeoJSON FeatureCollection in longitude, latitude order. */
    public function exportGeoJson(): array
    {
        $items = [];
        foreach ($this->features() as $row) {
            $line = $row['geometry_type'] === 'line';
            $ring = [];
            foreach ($row['points'] as $point) {
                $ring[] = [(float) $point[1], (float) $point[0]];
            }
            if (!$line && $ring) {
                $ring[] = $ring[0];
            }
            $items[] = [
                'type' => 'Feature',
                'id' => (int) $row['id'],
                'geometry' => [
                    'type' => $line ? 'LineString' : 'Polygon',
                    'coordinates' => $line ? $ring : [$ring],
                ],
                'properties' => [
                    'name' => $row['name'],
                    'category' => $row['category'],
                    'geometry_type' => $row['geometry_type'],
                    'crop_type' => $row['crop_type'] ?? '',
                    'planted_on' => $row['planted_on'] ?? null,
                    'harvest_on' => $row['harvest_on'] ?? null,
                    'fence_type' => $row['fence_type'] ?? '',
                    'asset_type' => $row['asset_type'] ?? '',
                    'irrigation_type' => $row['irrigation_type'] ?? '',
                    'water_supply_type' => $row['water_supply_type'] ?? '',
                    'color' => $row['color'] ?? '',
                    'notes' => $row['notes'] ?? '',
                    'gates' => $row['gates'] ?? [],
                    'area_sqm' => $row['area_sqm'] ?? 0,
                    'length_m' => $row['length_m'] ?? 0,
                ],
            ];
        }
        foreach ($this->issueRows() as $issue) {
            if ($issue['lat'] === null || $issue['lng'] === null) {
                continue;
            }
            $items[] = [
                'type' => 'Feature',
                'id' => 'issue-' . $issue['id'],
                'geometry' => [
                    'type' => 'Point',
                    'coordinates' => [$issue['lng'], $issue['lat']],
                ],
                'properties' => [
                    'name' => ($issue['issue_type'] ?: 'Issue') . ' - ' . $issue['feature_name'],
                    'category' => 'scouting-issue',
                    'kind' => 'issue',
                    'record_id' => $issue['id'],
                    'feature_id' => $issue['feature_id'],
                    'feature_name' => $issue['feature_name'],
                    'issue_type' => $issue['issue_type'],
                    'severity' => $issue['severity'],
                    'issue_status' => $issue['issue_status'],
                    'record_date' => $issue['record_date'],
                    'note' => $issue['note'],
                    'lat' => $issue['lat'],
                    'lng' => $issue['lng'],
                ],
            ];
        }
        return [
            'type' => 'FeatureCollection',
            'name' => $this->farmName(),
            'features' => $items,
        ];
    }

    /** Areas, fences, gates and scouting issues as a KML 2.2 document. */
    public function exportKml(): array
    {
        $esc = static fn (string $text): string => htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $placemarks = [];
        foreach ($this->features() as $row) {
            $line = ($row['geometry_type'] ?? '') === 'line';
            $coords = [];
            foreach ($row['points'] ?? [] as $point) {
                $coords[] = (float) $point[1] . ',' . (float) $point[0] . ',0';
            }
            if (!$line && $coords) {
                $coords[] = $coords[0];
            }
            if (!$coords) {
                continue;
            }
            $geometry = $line
                ? '<LineString><coordinates>' . $esc(implode(' ', $coords)) . '</coordinates></LineString>'
                : '<Polygon><outerBoundaryIs><LinearRing><coordinates>' . $esc(implode(' ', $coords)) . '</coordinates></LinearRing></outerBoundaryIs></Polygon>';
            $notes = trim((string) ($row['notes'] ?? ''));
            $description = $notes === '' ? '' : '<description>' . $esc($notes) . '</description>';
            $placemarks[] = '<Placemark><name>' . $esc((string) $row['name']) . '</name>' . $description . $geometry . '</Placemark>';
            foreach ($row['gates'] ?? [] as $gate) {
                if (!is_array($gate)) {
                    continue;
                }
                $place = perimeter_point_at($row['points'] ?? [], (float) ($gate['at'] ?? 0), !$line);
                if (!$place) {
                    continue;
                }
                [$lat, $lng] = $place['point'];
                $gateName = trim((string) ($gate['name'] ?? ''));
                $gateTitle = $gateName !== '' ? $gateName : ((string) $row['name'] . ' gate');
                $placemarks[] = '<Placemark><name>' . $esc($gateTitle) . '</name>'
                    . '<Point><coordinates>' . (float) $lng . ',' . (float) $lat . ',0</coordinates></Point></Placemark>';
            }
        }
        foreach ($this->issueRows() as $issue) {
            if ($issue['lat'] === null || $issue['lng'] === null) {
                continue;
            }
            $title = 'Scouting issue: ' . ($issue['issue_type'] ?: 'Issue') . ' - ' . $issue['feature_name'];
            $detail = [
                'Severity: ' . ($issue['severity'] ?: 'medium'),
                'Status: ' . str_replace('_', ' ', (string) ($issue['issue_status'] ?: 'open')),
                'Date: ' . (($issue['record_date'] ?? '') ?: substr((string) ($issue['created_at'] ?? ''), 0, 10)),
            ];
            $issueNote = trim((string) ($issue['note'] ?? ''));
            if ($issueNote !== '') {
                $detail[] = 'Note: ' . $issueNote;
            }
            $placemarks[] = '<Placemark><name>' . $esc($title) . '</name>'
                . '<description>' . $esc(implode("\n", $detail)) . '</description>'
                . '<Point><coordinates>' . (float) $issue['lng'] . ',' . (float) $issue['lat'] . ',0</coordinates></Point></Placemark>';
        }
        $body = implode("\n", array_map(static fn (string $item): string => '    ' . $item, $placemarks));
        $kml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<kml xmlns="http://www.opengis.net/kml/2.2">' . "\n"
            . '  <Document>' . "\n"
            . '    <name>' . $esc($this->farmName()) . '</name>' . "\n"
            . ($body === '' ? '' : $body . "\n")
            . '  </Document>' . "\n"
            . '</kml>' . "\n";
        return [
            'filename' => 'farm-map-' . gmdate('Y-m-d') . '.kml',
            'kml' => $kml,
        ];
    }

    /** Validate GeoJSON features without writing them. */
    private function geoJsonPlan(array $body): array
    {
        if (($body['type'] ?? '') !== 'FeatureCollection' || !is_array($body['features'] ?? null)) {
            throw new FarmStoreError(400, 'Choose a GeoJSON FeatureCollection.');
        }
        $rawItems = $body['features'];
        if (!$rawItems) {
            throw new FarmStoreError(400, 'The GeoJSON file has no features to import.');
        }
        if (count($rawItems) > 500) {
            throw new FarmStoreError(400, 'Import 500 features or fewer at one time.');
        }
        $existingKeys = [];
        foreach ($this->features() as $featureRow) {
            $key = mb_strtolower(trim((string) ($featureRow['name'] ?? ''))) . '|' . (($featureRow['geometry_type'] ?? '') === 'line' ? 'line' : 'polygon');
            $existingKeys[$key] = true;
        }
        $seenKeys = [];
        $plan = [];
        $errors = [];
        foreach (array_values($rawItems) as $index => $item) {
            $position = $index + 1;
            $entry = [
                'index' => $position,
                'name' => '',
                'category' => 'pasture',
                'geometry_type' => 'polygon',
                'valid' => false,
                'error' => '',
            ];
            try {
                if (!is_array($item) || ($item['type'] ?? '') !== 'Feature' || !is_array($item['geometry'] ?? null)) {
                    throw new FarmStoreError(400, 'Each item needs a GeoJSON Feature geometry.');
                }
                $geometry = $item['geometry'];
                $type = (string) ($geometry['type'] ?? '');
                $coords = $geometry['coordinates'] ?? null;
                $line = $type === 'LineString';
                if (!$line && $type !== 'Polygon') {
                    throw new FarmStoreError(400, 'Use Polygon or LineString features.');
                }
                $ring = $line ? $coords : (is_array($coords) ? ($coords[0] ?? null) : null);
                if (!is_array($ring)) {
                    throw new FarmStoreError(400, 'The geometry has no points.');
                }
                $points = [];
                foreach ($ring as $pair) {
                    if (!is_array($pair) || count($pair) < 2 || !is_numeric($pair[0]) || !is_numeric($pair[1])) {
                        throw new FarmStoreError(400, 'Each point needs a longitude and latitude.');
                    }
                    $points[] = [(float) $pair[1], (float) $pair[0]];
                }
                if (!$line && count($points) >= 4
                    && abs($points[0][0] - $points[count($points) - 1][0]) < 1e-12
                    && abs($points[0][1] - $points[count($points) - 1][1]) < 1e-12) {
                    array_pop($points);
                }
                $props = is_array($item['properties'] ?? null) ? $item['properties'] : [];
                $name = trim((string) ($props['name'] ?? ''));
                if ($name === '') {
                    throw new FarmStoreError(400, 'Give the feature a name.');
                }
                $category = $line ? 'fence' : (string) ($props['category'] ?? 'pasture');
                if (!$line && $category === 'fence') {
                    $category = 'pasture';
                }
                $entry['name'] = $name;
                $entry['category'] = $category;
                $entry['geometry_type'] = $line ? 'line' : 'polygon';
                $key = mb_strtolower($name) . '|' . $entry['geometry_type'];
                if (isset($existingKeys[$key]) || isset($seenKeys[$key])) {
                    throw new FarmStoreError(400, 'An item named "' . $name . '" already exists.');
                }
                $seenKeys[$key] = true;
                $gates = $props['gates'] ?? [];
                if (is_string($gates)) {
                    $gates = json_decode($gates, true) ?: [];
                }
                $rawNotes = $props['notes'] ?? $props['description'] ?? '';
                $notes = is_scalar($rawNotes) ? trim((string) $rawNotes) : '';
                $entry['payload'] = $this->featurePayload([
                    'name' => $name,
                    'category' => $category,
                    'crop_type' => (string) ($props['crop_type'] ?? ''),
                    'planted_on' => $props['planted_on'] ?? '',
                    'harvest_on' => $props['harvest_on'] ?? '',
                    'fence_type' => (string) ($props['fence_type'] ?? ''),
                    'asset_type' => (string) ($props['asset_type'] ?? ''),
                    'irrigation_type' => (string) ($props['irrigation_type'] ?? ''),
                    'water_supply_type' => (string) ($props['water_supply_type'] ?? ''),
                    'color' => (string) ($props['color'] ?? ''),
                    'notes' => $notes,
                    'points' => $points,
                    'gates' => is_array($gates) ? $gates : [],
                ]);
                $entry['valid'] = true;
            } catch (Throwable $error) {
                $entry['error'] = $error->getMessage();
                $errors[] = 'Feature ' . $position . ': ' . $error->getMessage();
            }
            $plan[] = $entry;
        }
        return [$plan, $errors];
    }

    /** Preview GeoJSON features and list the bad ones without writing data. */
    public function previewGeoJson(array $body): array
    {
        [$plan, $errors] = $this->geoJsonPlan($body);
        $valid = count(array_filter($plan, static fn (array $item): bool => $item['valid']));
        $items = array_map(static function (array $item): array {
            unset($item['payload']);
            return $item;
        }, $plan);
        return [
            'total' => count($plan),
            'features' => $valid,
            'skipped' => count($errors),
            'items' => $items,
            'errors' => $errors,
        ];
    }

    /** Add areas and fences from a GeoJSON FeatureCollection. Bad features are skipped. */
    public function importGeoJson(array $body): array
    {
        [$plan, $errors] = $this->geoJsonPlan($body);
        $valid = array_values(array_filter($plan, static fn (array $item): bool => $item['valid']));
        $featureIds = [];
        $importId = 0;
        $batchId = $this->beginHistoryBatch();
        $this->pdo->beginTransaction();
        try {
            foreach ($valid as $item) {
                $featureIds[] = $this->insertFeature($item['payload']);
            }
            if ($featureIds) {
                $noun = count($featureIds) === 1 ? 'feature' : 'features';
                $this->log(
                    'farm',
                    $this->farmId,
                    'geojson',
                    'Imported ' . count($featureIds) . ' map ' . $noun . '.',
                    (string) json_encode(['feature_ids' => $featureIds], JSON_UNESCAPED_SLASHES),
                );
                $importId = $this->lastHistoryId;
            }
            $this->pdo->commit();
            $this->endHistoryBatch();
        } catch (Throwable $error) {
            $this->endHistoryBatch();
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }
        return [
            'features' => count($featureIds),
            'skipped' => count($errors),
            'errors' => $errors,
            'feature_ids' => $featureIds,
            'import_id' => $importId,
            'batch_id' => $batchId,
        ];
    }

    /** Move the features from one GeoJSON import to the bin. */
    public function undoGeoJsonImport(int $historyId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT * FROM `{$this->history}`
             WHERE id = ? AND farm_id = ? AND entity_type = 'farm' AND action = 'geojson'"
        );
        $stmt->execute([$historyId, $this->farmId]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new FarmStoreError(404, 'GeoJSON import not found.');
        }
        $details = json_decode((string) ($row['details'] ?? ''), true);
        $ids = is_array($details['feature_ids'] ?? null) ? $details['feature_ids'] : [];
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        if (!$ids) {
            throw new FarmStoreError(400, 'This GeoJSON import has no features to undo.');
        }
        $this->pdo->beginTransaction();
        try {
            $removed = 0;
            foreach ($ids as $id) {
                if (!$this->feature($id)) {
                    continue;
                }
                $this->deleteFeature($id);
                $removed += 1;
            }
            $noun = $removed === 1 ? 'feature' : 'features';
            $this->log(
                'farm',
                $this->farmId,
                'geojson-undo',
                'Undid a GeoJSON import: moved ' . $removed . ' map ' . $noun . ' to the bin.',
            );
            $newId = $this->lastHistoryId;
            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }
        return ['features' => $removed, 'history_id' => $newId];
    }

    private function csvImportIdList(array $details, string $key): array
    {
        $ids = is_array($details[$key] ?? null) ? $details[$key] : [];
        return array_values(array_unique(array_filter(
            array_map('intval', $ids),
            static fn (int $id): bool => $id > 0,
        )));
    }

    private function csvImportActiveCounts(mixed $details): array
    {
        $details = is_array($details) ? $details : [];
        $count = function (string $table, string $idsKey) use ($details): int {
            $ids = $this->csvImportIdList($details, $idsKey);
            if (!$ids) {
                return 0;
            }
            $marks = implode(',', array_fill(0, count($ids), '?'));
            $stmt = $this->pdo->prepare(
                "SELECT COUNT(*) FROM `{$table}` WHERE farm_id = ? AND deleted_at IS NULL AND id IN ({$marks})"
            );
            $stmt->execute(array_merge([$this->farmId], $ids));
            return (int) $stmt->fetchColumn();
        };
        return [
            'features' => $count($this->features, 'feature_ids'),
            'animals' => $count($this->livestock, 'animal_ids'),
            'records' => $count($this->records, 'record_ids'),
            'animal_records' => $count($this->animalRecords, 'animal_record_ids'),
            'reminders' => $count($this->reminders, 'reminder_ids'),
        ];
    }

    /** Remove the rows made by one CSV import, including their records and photos. */
    public function undoCsvImport(int $historyId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT * FROM `{$this->history}`
             WHERE id = ? AND farm_id = ? AND entity_type = 'farm' AND action = 'csv-import'"
        );
        $stmt->execute([$historyId, $this->farmId]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new FarmStoreError(404, 'CSV import not found.');
        }
        $details = json_decode((string) ($row['details'] ?? ''), true);
        $details = is_array($details) ? $details : [];
        $featureIds = $this->csvImportIdList($details, 'feature_ids');
        $animalIds = $this->csvImportIdList($details, 'animal_ids');
        $recordIds = $this->csvImportIdList($details, 'record_ids');
        $animalRecordIds = $this->csvImportIdList($details, 'animal_record_ids');
        $reminderIds = $this->csvImportIdList($details, 'reminder_ids');
        if (!$featureIds && !$animalIds && !$recordIds && !$animalRecordIds && !$reminderIds) {
            throw new FarmStoreError(400, 'This CSV import has no rows to undo.');
        }
        $deleteIds = function (string $table, array $ids): int {
            if (!$ids) {
                return 0;
            }
            $marks = implode(',', array_fill(0, count($ids), '?'));
            $del = $this->pdo->prepare(
                "DELETE FROM `{$table}` WHERE farm_id = ? AND id IN ({$marks})"
            );
            $del->execute(array_merge([$this->farmId], $ids));
            return $del->rowCount();
        };
        $this->pdo->beginTransaction();
        try {
            $removed = [
                'features' => 0, 'animals' => 0, 'records' => 0,
                'animal_records' => 0, 'reminders' => 0,
            ];
            $removed['animal_records'] += $deleteIds($this->animalRecords, $animalRecordIds);
            $removed['records'] += $deleteIds($this->records, $recordIds);
            $removed['reminders'] += $deleteIds($this->reminders, $reminderIds);
            $removed['animals'] += $deleteIds($this->livestock, $animalIds);
            $removed['features'] += $deleteIds($this->features, $featureIds);
            foreach ([['feature', $featureIds], ['animal', $animalIds]] as [$type, $ids]) {
                if (!$ids) {
                    continue;
                }
                $marks = implode(',', array_fill(0, count($ids), '?'));
                $photoStmt = $this->pdo->prepare(
                    "SELECT id, data_url, file_path FROM `{$this->photos}`
                     WHERE farm_id = ? AND entity_type = ? AND entity_id IN ({$marks})"
                );
                $photoStmt->execute(array_merge([$this->farmId, $type], $ids));
                $photos = $photoStmt->fetchAll();
                foreach ($photos as $photoRow) {
                    $file = trim((string) ($photoRow['file_path'] ?? '')) ?: (string) ($photoRow['data_url'] ?? '');
                    $this->removePhotoFile($file);
                }
                $deletePhotos = $this->pdo->prepare(
                    "DELETE FROM `{$this->photos}` WHERE farm_id = ? AND entity_type = ? AND entity_id IN ({$marks})"
                );
                $deletePhotos->execute(array_merge([$this->farmId, $type], $ids));
            }
            $this->log(
                'farm',
                $this->farmId,
                'csv-import-undo',
                sprintf(
                    'Undid a CSV import: removed %d areas, %d animals, %d records, %d animal records and %d reminders.',
                    $removed['features'], $removed['animals'], $removed['records'],
                    $removed['animal_records'], $removed['reminders'],
                ),
            );
            $newId = $this->lastHistoryId;
            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }
        $removed['undo_entry_id'] = $newId;
        return $removed;
    }

    /* ---------------------------------- csv -------------------------------- */

    private function sensorExportId(array $params): ?int
    {
        $raw = $params['sensor'] ?? $params['sensor_id'] ?? null;
        if ($raw === null || $raw === '') {
            return null;
        }
        if (!is_string($raw) && !is_int($raw)) {
            throw new FarmStoreError(400, 'Sensor id must be a positive number.');
        }
        $id = self::sensorPositiveId($raw);
        if ($id === null) {
            throw new FarmStoreError(400, 'Sensor id must be a positive number.');
        }
        return $id;
    }

    private function sensorExportText(array $params, string $key): ?string
    {
        if (!array_key_exists($key, $params) || $params[$key] === null) {
            return null;
        }
        if (!is_string($params[$key]) && !is_int($params[$key])) {
            throw new FarmStoreError(400, 'Use a valid ' . $key . ' filter.');
        }
        $text = trim((string) $params[$key]);
        return $text === '' ? null : $text;
    }

    /** One CSV export: areas, animals, area records, animal records or reminders. */
    public function exportCsv(string $type = 'records', array $params = []): array
    {
        $types = ['areas', 'animals', 'records', 'animal-records', 'reminders', 'herd', 'equipment', 'equipment-service', 'fuel-stock', 'fuel-records', 'sensor-readings', 'sensor-alerts'];
        if (!in_array($type, $types, true)) {
            throw new FarmStoreError(400, 'Unknown CSV export type.');
        }
        if ($type === 'sensor-readings') {
            $sensorId = $this->sensorExportId($params);
            $from = $this->sensorExportText($params, 'from');
            $to = $this->sensorExportText($params, 'to');
            $lines = [$this->csvLine(['id', 'sensor_id', 'sensor_name', 'device_id', 'recorded_at', 'battery_pct', 'signal', 'values_json'])];
            foreach ($this->sensorReadings($sensorId, null, $from, $to, 0) as $row) {
                $lines[] = $this->csvLine([
                    $row['id'], $row['sensor_id'], $row['sensor_name'], $row['device_id'], $row['recorded_at'],
                    $row['battery_pct'] ?? '', $row['signal'] ?? '',
                    json_encode($row['values'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                ]);
            }
            return ['filename' => 'farm-sensor-readings-' . gmdate('Y-m-d') . '.csv', 'csv' => implode("\r\n", $lines) . "\r\n"];
        }
        if ($type === 'sensor-alerts') {
            $sensorId = $this->sensorExportId($params);
            $status = strtolower($this->sensorExportText($params, 'status') ?? 'all');
            if (!in_array($status, ['open', 'resolved', 'all'], true)) {
                throw new FarmStoreError(400, 'Use status open, resolved or all.');
            }
            $lines = [$this->csvLine(['id', 'sensor_id', 'sensor_name', 'device_id', 'metric', 'level', 'value', 'threshold_value', 'status', 'message', 'triggered_at', 'resolved_at', 'acknowledged_at', 'acknowledged_by', 'snoozed_until', 'note'])];
            foreach ($this->sensorAlerts($sensorId, $status, 0) as $row) {
                $lines[] = $this->csvLine([
                    $row['id'], $row['sensor_id'], $row['sensor_name'], $row['device_id'], $row['metric'], $row['level'],
                    $row['value'], $row['threshold_value'], $row['status'], $row['message'], $row['triggered_at'],
                    $row['resolved_at'] ?? '', $row['acknowledged_at'] ?? '', $row['acknowledged_by'],
                    $row['snoozed_until'] ?? '', $row['note'],
                ]);
            }
            return ['filename' => 'farm-sensor-alerts-' . gmdate('Y-m-d') . '.csv', 'csv' => implode("\r\n", $lines) . "\r\n"];
        }
        $lines = [];
        if ($type === 'areas') {
            $lines[] = $this->csvLine([
                'name', 'category', 'geometry_type', 'crop_type', 'planted_on', 'harvest_on',
                'fence_type', 'asset_type', 'irrigation_type', 'water_supply_type', 'color', 'notes',
                'area_sqm', 'length_m', 'points', 'gates',
            ]);
            foreach ($this->features() as $row) {
                $lines[] = $this->csvLine([
                    $row['name'], $row['category'], $row['geometry_type'], $row['crop_type'],
                    $row['planted_on'] ?? '', $row['harvest_on'] ?? '', $row['fence_type'],
                    $row['asset_type'] ?? '', $row['irrigation_type'] ?? '', $row['water_supply_type'] ?? '',
                    $row['color'], $row['notes'], $row['area_sqm'], $row['length_m'],
                    json_encode($row['points'], JSON_UNESCAPED_SLASHES),
                    json_encode($row['gates'] ?? [], JSON_UNESCAPED_SLASHES),
                ]);
            }
        } elseif ($type === 'animals') {
            $lines[] = $this->csvLine([
                'eid', 'name', 'species', 'sex', 'dob', 'weight_kg', 'health', 'health_notes',
                'area_name', 'lat', 'lng',
            ]);
            foreach ($this->livestock() as $row) {
                $lines[] = $this->csvLine([
                    $row['eid'], $row['name'], $row['species'], $row['sex'], $row['dob'],
                    $row['weight_kg'] ?? '', $row['health'], $row['health_notes'],
                    $this->areaLabel($row['area_id'] === null ? null : (int) $row['area_id']),
                    $row['lat'] ?? '', $row['lng'] ?? '',
                ]);
            }
        } elseif ($type === 'records') {
            $lines[] = $this->csvLine(['feature_name', 'kind', 'record_date', 'note', 'yield_amount', 'yield_unit', 'equipment_name', 'operator', 'hours_used']);
            foreach ($this->records() as $row) {
                $lines[] = $this->csvLine([
                    $row['feature_name'], $row['kind'], $row['record_date'] ?? '', $row['note'],
                    $row['yield_amount'] ?? '', $row['yield_unit'] ?? '',
                    $row['equipment_name'] ?? '', $row['operator'] ?? '', $row['hours_used'] ?? '',
                ]);
            }
        } elseif ($type === 'animal-records') {
            $lines[] = $this->csvLine([
                'animal_eid', 'animal_name', 'kind', 'record_date', 'weight_kg', 'note',
                'medicine', 'dose', 'withdrawal_until', 'meat_withdrawal_until', 'milk_withdrawal_until',
            ]);
            foreach ($this->animalRecords() as $row) {
                $lines[] = $this->csvLine([
                    $row['animal_eid'], $row['animal_name'], $row['kind'], $row['record_date'] ?? '',
                    $row['weight_kg'] ?? '', $row['note'],
                    $row['medicine'] ?? '', $row['dose'] ?? '', $row['withdrawal_until'] ?? '',
                    $row['meat_withdrawal_until'] ?? '', $row['milk_withdrawal_until'] ?? '',
                ]);
            }
        } elseif ($type === 'herd') {
            $lines[] = $this->csvLine([
                'eid', 'name', 'species', 'health', 'weight_kg', 'first_weight_kg', 'weight_change_kg',
                'treatments', 'last_treatment', 'medicine', 'withdrawal_until',
            ]);
            $recordsByAnimal = [];
            foreach ($this->animalRecords() as $record) {
                $recordsByAnimal[(int) $record['animal_id']][] = $record;
            }
            foreach ($this->livestock() as $animal) {
                $weights = [];
                $treatments = [];
                foreach ($recordsByAnimal[(int) $animal['id']] ?? [] as $record) {
                    if ($record['kind'] === 'weight' && $record['weight_kg'] !== null) {
                        $weights[] = $record;
                    } elseif ($record['kind'] === 'treatment') {
                        $treatments[] = $record;
                    }
                }
                usort($weights, static function (array $a, array $b): int {
                    $date = strcmp((string) $a['record_date'], (string) $b['record_date']);
                    return $date !== 0 ? $date : ((int) $a['id'] <=> (int) $b['id']);
                });
                usort($treatments, static function (array $a, array $b): int {
                    $date = strcmp((string) $b['record_date'], (string) $a['record_date']);
                    return $date !== 0 ? $date : ((int) $b['id'] <=> (int) $a['id']);
                });
                $firstWeight = $weights ? (float) $weights[0]['weight_kg'] : null;
                $latestWeight = $weights ? (float) $weights[count($weights) - 1]['weight_kg'] : ($animal['weight_kg'] !== null ? (float) $animal['weight_kg'] : null);
                $change = $firstWeight !== null && $latestWeight !== null ? round($latestWeight - $firstWeight, 2) : null;
                $lastTreatment = $treatments ? $treatments[count($treatments) - 1] : null;
                $lines[] = $this->csvLine([
                    $animal['eid'], $animal['name'], $animal['species'], $animal['health'],
                    $latestWeight ?? '', $firstWeight ?? '', $change ?? '', count($treatments),
                    $lastTreatment['record_date'] ?? '', $lastTreatment['medicine'] ?? '',
                    $lastTreatment['withdrawal_until'] ?? '',
                ]);
            }
        } elseif ($type === 'equipment') {
            $lines[] = $this->csvLine([
                'name', 'equipment_type', 'brand', 'model', 'serial_number', 'registration', 'year',
                'status', 'ownership', 'meter_type', 'meter_reading', 'fuel_type', 'tank_capacity',
                'service_interval_hours', 'service_interval_days', 'last_service_hours', 'last_service_on',
                'next_service_hours', 'next_service_on', 'purchase_on', 'purchase_price', 'warranty_until',
                'insurance_policy', 'insurance_until', 'registration_until', 'assigned_area_name', 'notes',
            ]);
            foreach ($this->equipment() as $row) {
                $lines[] = $this->csvLine([
                    $row['name'], $row['equipment_type'], $row['brand'], $row['model'], $row['serial_number'],
                    $row['registration'], $row['year'] ?? '', $row['status'], $row['ownership'], $row['meter_type'],
                    $row['meter_reading'] ?? '', $row['fuel_type'], $row['tank_capacity'] ?? '',
                    $row['service_interval_hours'] ?? '', $row['service_interval_days'] ?? '',
                    $row['last_service_hours'] ?? '', $row['last_service_on'] ?? '', $row['next_service_hours'] ?? '',
                    $row['next_service_on'] ?? '', $row['purchase_on'] ?? '', $row['purchase_price'] ?? '',
                    $row['warranty_until'] ?? '', $row['insurance_policy'], $row['insurance_until'] ?? '',
                    $row['registration_until'] ?? '',
                    $row['assigned_area_id'] === null ? '' : $this->areaLabel((int) $row['assigned_area_id']),
                    $row['notes'],
                ]);
            }
        } elseif ($type === 'equipment-service') {
            $lines[] = $this->csvLine([
                'equipment_name', 'service_on', 'service_type', 'meter_reading', 'description',
                'parts_cost', 'labour_cost', 'mechanic', 'next_due_hours', 'next_due_on', 'notes',
            ]);
            $names = [];
            foreach ($this->equipment() as $machine) {
                $names[(int) $machine['id']] = (string) $machine['name'];
            }
            foreach ($this->equipmentService() as $row) {
                $lines[] = $this->csvLine([
                    $names[(int) $row['equipment_id']] ?? '', $row['service_on'], $row['service_type'],
                    $row['meter_reading'] ?? '', $row['description'], $row['parts_cost'] ?? '',
                    $row['labour_cost'] ?? '', $row['mechanic'], $row['next_due_hours'] ?? '',
                    $row['next_due_on'] ?? '', $row['notes'],
                ]);
            }
        } elseif ($type === 'fuel-stock') {
            $lines[] = $this->csvLine([
                'name', 'fuel_type', 'quantity', 'unit', 'capacity', 'low_level', 'supplier',
                'last_delivery_on', 'unit_price', 'notes',
            ]);
            foreach ($this->fuelStock() as $row) {
                $lines[] = $this->csvLine([
                    $row['name'], $row['fuel_type'], $row['quantity'], $row['unit'], $row['capacity'] ?? '',
                    $row['low_level'], $row['supplier'], $row['last_delivery_on'] ?? '',
                    $row['unit_price'] ?? '', $row['notes'],
                ]);
            }
        } elseif ($type === 'fuel-records') {
            $lines[] = $this->csvLine([
                'fuel_stock_name', 'record_type', 'occurred_on', 'quantity', 'unit', 'unit_price',
                'total_cost', 'equipment_name', 'area_name', 'meter_reading', 'reference', 'notes',
            ]);
            foreach ($this->fuelRecords() as $row) {
                $lines[] = $this->csvLine([
                    $row['fuel_stock_name'], $row['record_type'], $row['occurred_on'], $row['quantity'],
                    $row['unit'], $row['unit_price'] ?? '', $row['total_cost'] ?? '', $row['equipment_name'],
                    $row['feature_name'], $row['meter_reading'] ?? '', $row['reference'], $row['notes'],
                ]);
            }
        } else {
            $lines[] = $this->csvLine([
                'title', 'kind', 'due_on', 'repeat_days', 'note', 'entity_type', 'entity_ref', 'done',
            ]);
            $featureNames = [];
            foreach ($this->features() as $feature) {
                $featureNames[(int) $feature['id']] = (string) $feature['name'];
            }
            $animalEids = [];
            foreach ($this->livestock() as $animal) {
                $animalEids[(int) $animal['id']] = (string) $animal['eid'];
            }
            foreach ($this->reminders() as $row) {
                $ref = '';
                if ($row['entity_type'] === 'feature') {
                    $ref = $featureNames[(int) $row['entity_id']] ?? '';
                } elseif ($row['entity_type'] === 'animal') {
                    $ref = $animalEids[(int) $row['entity_id']] ?? '';
                }
                $lines[] = $this->csvLine([
                    $row['title'], $row['kind'], $row['due_on'] ?? '', $row['repeat_days'] ?? '',
                    $row['note'], $row['entity_type'], $ref, $row['done'] ? '1' : '0',
                ]);
            }
        }
        return [
            'filename' => 'farm-' . $type . '-' . gmdate('Y-m-d') . '.csv',
            'csv' => implode("\r\n", $lines) . "\r\n",
        ];
    }

    private function csvLine(array $cells): string
    {
        return implode(',', array_map(static function (mixed $cell): string {
            $text = $cell === null ? '' : (string) $cell;
            $trimmed = ltrim($text);
            if (($trimmed !== '' && in_array($trimmed[0], ['=', '+', '-', '@'], true))
                || ($text !== '' && in_array($text[0], ["\t", "\r"], true))) {
                $text = "'" . $text;
            }
            if (str_contains($text, ',') || str_contains($text, '"') || str_contains($text, "\n") || str_contains($text, "\r")) {
                return '"' . str_replace('"', '""', $text) . '"';
            }
            return $text;
        }, $cells));
    }

    /** Add areas, animals, records, animal records and reminders from CSV rows. Bad rows are skipped and listed. */
    public function importRows(array $body): array
    {
        $featureRows = is_array($body['features'] ?? null) ? $body['features'] : [];
        $animalRows = is_array($body['animals'] ?? null) ? $body['animals'] : [];
        $recordRows = is_array($body['records'] ?? null) ? $body['records'] : [];
        $animalRecordRows = is_array($body['animal_records'] ?? null) ? $body['animal_records'] : [];
        $reminderRows = is_array($body['reminders'] ?? null) ? $body['reminders'] : [];
        $equipmentRows = is_array($body['equipment'] ?? null) ? $body['equipment'] : [];
        $equipmentServiceRows = is_array($body['equipment_service'] ?? null) ? $body['equipment_service'] : [];
        $fuelStockRows = is_array($body['fuel_stock'] ?? null) ? $body['fuel_stock'] : [];
        $totalRows = count($featureRows) + count($animalRows) + count($recordRows) + count($animalRecordRows) + count($reminderRows)
            + count($equipmentRows) + count($equipmentServiceRows) + count($fuelStockRows);
        if (!$totalRows) {
            throw new FarmStoreError(400, 'The CSV file has no rows to import.');
        }
        if ($totalRows > 2000) {
            throw new FarmStoreError(400, 'Import 2000 rows or fewer at one time.');
        }
        $batchId = $this->beginHistoryBatch();

        $featureCount = 0;
        $animalCount = 0;
        $featureIds = [];
        $animalIds = [];
        $recordIds = [];
        $animalRecordIds = [];
        $reminderIds = [];
        $equipmentCount = 0;
        $equipmentServiceCount = 0;
        $fuelStockCount = 0;
        $equipmentIds = [];
        $equipmentServiceIds = [];
        $fuelStockIds = [];
        $errors = [];
        foreach ($featureRows as $index => $row) {
            if (!is_array($row)) {
                continue;
            }
            try {
                $points = $row['points'] ?? null;
                if (is_string($points)) {
                    $points = json_decode($points, true);
                }
                $gates = $row['gates'] ?? [];
                if (is_string($gates)) {
                    $gates = json_decode($gates, true) ?: [];
                }
                $name = trim((string) ($row['name'] ?? ''));
                if ($name === '') {
                    throw new FarmStoreError(400, 'An area row needs a name.');
                }
                $createdFeature = $this->createFeature([
                    'name' => $name,
                    'category' => (string) ($row['category'] ?? 'pasture'),
                    'crop_type' => (string) ($row['crop_type'] ?? ''),
                    'planted_on' => $row['planted_on'] ?? '',
                    'harvest_on' => $row['harvest_on'] ?? '',
                    'fence_type' => (string) ($row['fence_type'] ?? ''),
                    'asset_type' => (string) ($row['asset_type'] ?? ''),
                    'irrigation_type' => (string) ($row['irrigation_type'] ?? ''),
                    'water_supply_type' => (string) ($row['water_supply_type'] ?? ''),
                    'color' => (string) ($row['color'] ?? ''),
                    'notes' => (string) ($row['notes'] ?? ''),
                    'points' => $points,
                    'gates' => $gates,
                ]);
                $featureIds[] = (int) ($createdFeature['id'] ?? 0);
                $featureCount += 1;
            } catch (Throwable $error) {
                $errors[] = 'Area row ' . ($index + 2) . ': ' . $error->getMessage();
            }
        }

        $areaByName = [];
        foreach ($this->features() as $feature) {
            $areaByName[mb_strtolower((string) $feature['name'])] = (int) $feature['id'];
        }
        $equipmentByName = [];
        foreach ($this->equipment() as $machine) {
            $equipmentByName[mb_strtolower((string) $machine['name'])] = (int) $machine['id'];
        }
        foreach ($equipmentRows as $index => $row) {
            if (!is_array($row)) continue;
            try {
                $body = $row;
                $areaName = trim((string) ($row['assigned_area_name'] ?? $row['area_name'] ?? ''));
                $body['assigned_area_id'] = $areaName === '' ? null : ($areaByName[mb_strtolower($areaName)] ?? null);
                $machine = $this->createEquipment($body);
                $equipmentIds[] = (int) ($machine['id'] ?? 0);
                $equipmentByName[mb_strtolower((string) $machine['name'])] = (int) $machine['id'];
                $equipmentCount += 1;
            } catch (Throwable $error) {
                $errors[] = 'Equipment row ' . ($index + 2) . ': ' . $error->getMessage();
            }
        }
        foreach ($equipmentServiceRows as $index => $row) {
            if (!is_array($row)) continue;
            try {
                $name = trim((string) ($row['equipment_name'] ?? ''));
                if ($name === '') throw new FarmStoreError(400, 'A service row needs an equipment name.');
                $equipmentId = $equipmentByName[mb_strtolower($name)] ?? null;
                if ($equipmentId === null) throw new FarmStoreError(400, 'Equipment "' . $name . '" was not found.');
                $body = $row;
                $body['equipment_id'] = $equipmentId;
                $service = $this->createEquipmentService($body);
                $equipmentServiceIds[] = (int) ($service['id'] ?? 0);
                $equipmentServiceCount += 1;
            } catch (Throwable $error) {
                $errors[] = 'Service row ' . ($index + 2) . ': ' . $error->getMessage();
            }
        }
        foreach ($fuelStockRows as $index => $row) {
            if (!is_array($row)) continue;
            try {
                $stock = $this->createFuelStock($row);
                $fuelStockIds[] = (int) ($stock['id'] ?? 0);
                $fuelStockCount += 1;
            } catch (Throwable $error) {
                $errors[] = 'Fuel stock row ' . ($index + 2) . ': ' . $error->getMessage();
            }
        }
        foreach ($animalRows as $index => $row) {
            if (!is_array($row)) {
                continue;
            }
            $eid = trim((string) ($row['eid'] ?? ''));
            try {
                if ($eid === '') {
                    throw new FarmStoreError(400, 'An animal row needs an eID.');
                }
                $areaName = trim((string) ($row['area_name'] ?? $row['area'] ?? ''));
                $areaId = $areaName === '' ? null : ($areaByName[mb_strtolower($areaName)] ?? null);
                $animalBody = [
                    'eid' => $eid,
                    'name' => (string) ($row['name'] ?? ''),
                    'species' => (string) ($row['species'] ?? 'Cattle'),
                    'sex' => (string) ($row['sex'] ?? ''),
                    'dob' => (string) ($row['dob'] ?? ''),
                    'weight_kg' => ($row['weight_kg'] ?? '') === '' ? null : $row['weight_kg'],
                    'health' => (string) ($row['health'] ?? 'healthy'),
                    'health_notes' => (string) ($row['health_notes'] ?? ''),
                    'area_id' => $areaId,
                ];
                if (isset($row['lat']) && is_numeric($row['lat'])) {
                    $animalBody['lat'] = (float) $row['lat'];
                }
                if (isset($row['lng']) && is_numeric($row['lng'])) {
                    $animalBody['lng'] = (float) $row['lng'];
                }
                $createdAnimal = $this->createAnimal($animalBody);
                $animalIds[] = (int) ($createdAnimal['id'] ?? 0);
                $animalCount += 1;
            } catch (PDOException $error) {
                $message = str_contains($error->getMessage(), 'Duplicate entry')
                    ? 'That eID is already registered.'
                    : 'The animal could not be saved.';
                $errors[] = 'Animal row ' . ($index + 2) . ': ' . $message;
            } catch (Throwable $error) {
                $errors[] = 'Animal row ' . ($index + 2) . ': ' . $error->getMessage();
            }
        }
        $animalByEid = [];
        foreach ($this->livestock() as $animal) {
            $animalByEid[mb_strtolower((string) $animal['eid'])] = (int) $animal['id'];
        }

        $recordCount = 0;
        foreach ($recordRows as $index => $row) {
            if (!is_array($row)) {
                continue;
            }
            try {
                $featureName = trim((string) ($row['feature_name'] ?? $row['area_name'] ?? ''));
                if ($featureName === '') {
                    throw new FarmStoreError(400, 'A record row needs an area name.');
                }
                $featureId = $areaByName[mb_strtolower($featureName)] ?? null;
                if ($featureId === null) {
                    throw new FarmStoreError(400, 'Area "' . $featureName . '" was not found.');
                }
                $kind = (string) ($row['kind'] ?? 'other');
                if (!in_array($kind, self::RECORD_KINDS, true)) {
                    $kind = 'other';
                }
                $createdRecord = $this->createRecord([
                    'feature_id' => $featureId,
                    'kind' => $kind,
                    'record_date' => trim((string) ($row['record_date'] ?? '')),
                    'note' => trim((string) ($row['note'] ?? '')),
                    'yield_amount' => $row['yield_amount'] ?? null,
                    'yield_unit' => $row['yield_unit'] ?? '',
                    'equipment_id' => (static function () use ($row, $equipmentByName): ?int {
                        $name = trim((string) ($row['equipment_name'] ?? ''));
                        if ($name !== '') {
                            $found = $equipmentByName[mb_strtolower($name)] ?? null;
                            if ($found === null) {
                                throw new FarmStoreError(400, 'Equipment "' . $name . '" was not found.');
                            }
                            return (int) $found;
                        }
                        return isset($row['equipment_id']) && $row['equipment_id'] !== '' ? (int) $row['equipment_id'] : null;
                    })(),
                    'operator' => $row['operator'] ?? '',
                    'hours_used' => $row['hours_used'] ?? null,
                ]);
                $recordIds[] = (int) ($createdRecord['id'] ?? 0);
                $recordCount += 1;
            } catch (Throwable $error) {
                $errors[] = 'Record row ' . ($index + 2) . ': ' . $error->getMessage();
            }
        }

        $animalRecordCount = 0;
        foreach ($animalRecordRows as $index => $row) {
            if (!is_array($row)) {
                continue;
            }
            try {
                $eid = trim((string) ($row['animal_eid'] ?? $row['eid'] ?? ''));
                if ($eid === '') {
                    throw new FarmStoreError(400, 'An animal record row needs an eID.');
                }
                $animalId = $animalByEid[mb_strtolower($eid)] ?? null;
                if ($animalId === null) {
                    throw new FarmStoreError(400, 'Animal "' . $eid . '" was not found.');
                }
                $kind = (string) ($row['kind'] ?? 'treatment');
                if (!in_array($kind, self::ANIMAL_RECORD_KINDS, true)) {
                    $kind = 'treatment';
                }
                $weight = $row['weight_kg'] ?? null;
                if ($weight === '') {
                    $weight = null;
                }
                $createdAnimalRecord = $this->createAnimalRecord([
                    'animal_id' => $animalId,
                    'kind' => $kind,
                    'record_date' => trim((string) ($row['record_date'] ?? '')),
                    'weight_kg' => $weight,
                    'note' => trim((string) ($row['note'] ?? '')),
                    'medicine' => trim((string) ($row['medicine'] ?? '')),
                    'dose' => trim((string) ($row['dose'] ?? '')),
                    'withdrawal_until' => trim((string) ($row['withdrawal_until'] ?? '')),
                ], true);
                $animalRecordIds[] = (int) ($createdAnimalRecord['id'] ?? 0);
                $animalRecordCount += 1;
            } catch (Throwable $error) {
                $errors[] = 'Animal record row ' . ($index + 2) . ': ' . $error->getMessage();
            }
        }

        $reminderCount = 0;
        foreach ($reminderRows as $index => $row) {
            if (!is_array($row)) {
                continue;
            }
            try {
                $title = trim((string) ($row['title'] ?? ''));
                if ($title === '') {
                    throw new FarmStoreError(400, 'A reminder row needs a title.');
                }
                $entityType = (string) ($row['entity_type'] ?? '');
                $ref = trim((string) ($row['entity_ref'] ?? ''));
                $entityId = null;
                if ($entityType === 'feature' && $ref !== '') {
                    $entityId = $areaByName[mb_strtolower($ref)] ?? null;
                } elseif ($entityType === 'animal' && $ref !== '') {
                    $entityId = $animalByEid[mb_strtolower($ref)] ?? null;
                }
                if ($entityId === null) {
                    $entityType = '';
                }
                $done = in_array(strtolower(trim((string) ($row['done'] ?? ''))), ['1', 'true', 'yes', 'on'], true);
                $createdReminder = $this->createReminder([
                    'title' => $title,
                    'kind' => (string) ($row['kind'] ?? 'other'),
                    'due_on' => trim((string) ($row['due_on'] ?? '')),
                    'repeat_days' => $row['repeat_days'] ?? null,
                    'note' => trim((string) ($row['note'] ?? '')),
                    'entity_type' => $entityType,
                    'entity_id' => $entityId,
                    'done' => $done,
                ]);
                $reminderIds[] = (int) ($createdReminder['id'] ?? 0);
                $reminderCount += 1;
            } catch (Throwable $error) {
                $errors[] = 'Reminder row ' . ($index + 2) . ': ' . $error->getMessage();
            }
        }

        $importId = 0;
        if ($featureCount || $animalCount || $recordCount || $animalRecordCount || $reminderCount || $equipmentCount || $equipmentServiceCount || $fuelStockCount) {
            $details = json_encode([
                'feature_ids' => array_values(array_filter($featureIds)),
                'animal_ids' => array_values(array_filter($animalIds)),
                'record_ids' => array_values(array_filter($recordIds)),
                'animal_record_ids' => array_values(array_filter($animalRecordIds)),
                'reminder_ids' => array_values(array_filter($reminderIds)),
                'equipment_ids' => array_values(array_filter($equipmentIds)),
                'equipment_service_ids' => array_values(array_filter($equipmentServiceIds)),
                'fuel_stock_ids' => array_values(array_filter($fuelStockIds)),
            ], JSON_UNESCAPED_SLASHES);
            $this->log(
                'farm',
                $this->farmId,
                'csv-import',
                sprintf(
                    'Imported %d %s, %d %s, %d records, %d animal records, %d reminders, %d equipment, %d service records and %d fuel stock items from CSV.',
                    $featureCount,
                    $featureCount === 1 ? 'area' : 'areas',
                    $animalCount,
                    $animalCount === 1 ? 'animal' : 'animals',
                    $recordCount,
                    $animalRecordCount,
                    $reminderCount,
                    $equipmentCount,
                    $equipmentServiceCount,
                    $fuelStockCount,
                ),
                $details === false ? null : $details,
            );
            $importId = $this->lastHistoryId;
        }
        $this->endHistoryBatch();
        return [
            'features' => $featureCount,
            'animals' => $animalCount,
            'records' => $recordCount,
            'animal_records' => $animalRecordCount,
            'reminders' => $reminderCount,
            'equipment' => $equipmentCount,
            'equipment_service' => $equipmentServiceCount,
            'fuel_stock' => $fuelStockCount,
            'errors' => $errors,
            'batch_id' => $batchId,
            'import_id' => $importId,
        ];
    }

    /** One calendar file with every open, dated reminder. */
    public function exportIcs(): array
    {
        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//AgronomyTas//Reminders//EN',
            'CALSCALE:GREGORIAN',
            'X-WR-CALNAME:' . $this->icsText($this->farmName()),
        ];
        foreach ($this->reminders() as $row) {
            $due = trim((string) ($row['due_on'] ?? ''));
            if ($due === '' || $row['done']) {
                continue;
            }
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $due);
            if (!$date || $date->format('Y-m-d') !== $due) {
                continue;
            }
            $note = trim((string) ($row['note'] ?? ''));
            $lines[] = 'BEGIN:VEVENT';
            $lines[] = 'UID:reminder-' . $row['id'] . '@farm-map-editor';
            $lines[] = 'DTSTAMP:' . gmdate('Ymd\\THis\\Z');
            $lines[] = 'DTSTART;VALUE=DATE:' . $date->format('Ymd');
            $lines[] = 'SUMMARY:' . $this->icsText((string) $row['title']);
            if ($note !== '') {
                $lines[] = 'DESCRIPTION:' . $this->icsText($note);
            }
            if ((int) ($row['repeat_days'] ?? 0) > 0) {
                $lines[] = 'RRULE:FREQ=DAILY;INTERVAL=' . (int) $row['repeat_days'];
            }
            $lines[] = 'END:VEVENT';
        }
        foreach ($this->animalRecords() as $record) {
            if (($record['kind'] ?? '') !== 'treatment') {
                continue;
            }
            $until = trim((string) ($record['withdrawal_until'] ?? ''));
            if ($until === '') {
                continue;
            }
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $until);
            if (!$date || $date->format('Y-m-d') !== $until) {
                continue;
            }
            $animalLabel = trim((string) ($record['animal_name'] ?? '')) !== ''
                ? (string) $record['animal_name']
                : (string) ($record['animal_eid'] ?? 'animal');
            $medicine = trim((string) ($record['medicine'] ?? ''));
            $lines[] = 'BEGIN:VEVENT';
            $lines[] = 'UID:withdrawal-' . $record['id'] . '@farm-map-editor';
            $lines[] = 'DTSTAMP:' . gmdate('Ymd\\THis\\Z');
            $lines[] = 'DTSTART;VALUE=DATE:' . $date->format('Ymd');
            $lines[] = 'SUMMARY:' . $this->icsText('Withdrawal ends: ' . $animalLabel . ($medicine !== '' ? ' (' . $medicine . ')' : ''));
            $lines[] = 'DESCRIPTION:' . $this->icsText((string) ($record['note'] ?? ''));
            $lines[] = 'END:VEVENT';
        }
        $lines[] = 'END:VCALENDAR';
        return [
            'filename' => 'farm-reminders-' . gmdate('Y-m-d') . '.ics',
            'ics' => implode("\r\n", $lines) . "\r\n",
        ];
    }

    private function icsText(string $text): string
    {
        $flat = (string) preg_replace('/\s+/', ' ', trim($text));
        return str_replace(['\\', ',', ';'], ['\\\\', '\\,', '\\;'], $flat);
    }

    /* -------------------------------- backup ------------------------------- */

    public function backup(): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT p.*, CASE
                WHEN p.entity_type = 'feature' THEN (SELECT name FROM `{$this->features}` WHERE id = p.entity_id)
                WHEN p.entity_type = 'animal' THEN (SELECT eid FROM `{$this->livestock}` WHERE id = p.entity_id)
                WHEN p.entity_type = 'reminder' THEN (SELECT title FROM `{$this->reminders}` WHERE id = p.entity_id)
                WHEN p.entity_type = 'record' THEN (SELECT note FROM `{$this->records}` WHERE id = p.entity_id)
                ELSE ''
             END AS entity_ref
             FROM `{$this->photos}` p WHERE p.farm_id = ? AND p.deleted_at IS NULL ORDER BY p.id"
        );
        $stmt->execute([$this->farmId]);
        $photos = array_map(function (array $row): array {
            $dataUrl = (string) $row['data_url'];
            $filePath = trim((string) ($row['file_path'] ?? ''));
            $full = $filePath !== '' ? $this->photoFile($filePath) : '';
            if ($full !== '' && is_readable($full)) {
                $binary = file_get_contents($full);
                if ($binary !== false && $binary !== '') {
                    $extension = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
                    $mime = match ($extension) {
                        'png' => 'png',
                        'webp' => 'webp',
                        default => 'jpeg',
                    };
                    $dataUrl = 'data:image/' . $mime . ';base64,' . base64_encode($binary);
                }
            }
            return [
                'id' => (int) $row['id'],
                'entity_type' => $row['entity_type'],
                'entity_id' => (int) $row['entity_id'],
                'entity_ref' => (string) ($row['entity_ref'] ?? ''),
                'caption' => $row['caption'],
                'data_url' => $dataUrl,
                'thumb_url' => (string) ($row['thumb_url'] ?? ''),
                'file_path' => $filePath,
                'taken_at' => $row['taken_at'] ?? null,
                'lat' => isset($row['lat']) && $row['lat'] !== null ? (float) $row['lat'] : null,
                'lng' => isset($row['lng']) && $row['lng'] !== null ? (float) $row['lng'] : null,
                'created_at' => $row['created_at'],
            ];
        }, $stmt->fetchAll());

        $records = array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'feature_id' => (int) $row['feature_id'],
            'feature_name' => $row['feature_name'],
            'section_id' => isset($row['section_id']) && $row['section_id'] !== null ? (int) $row['section_id'] : null,
            'kind' => $row['kind'],
            'record_date' => $row['record_date'],
            'note' => $row['note'],
            'yield_amount' => $row['yield_amount'] ?? null,
            'yield_unit' => $row['yield_unit'] ?? '',
            'product' => $row['product'] ?? '',
            'rate' => $row['rate'] ?? '',
            'reentry_until' => $row['reentry_until'] ?? null,
            'harvest_withhold_until' => $row['harvest_withhold_until'] ?? null,
            'issue_type' => $row['issue_type'] ?? '',
            'severity' => $row['severity'] ?? '',
            'issue_status' => $row['issue_status'] ?? '',
            'lat' => $row['lat'] ?? null,
            'lng' => $row['lng'] ?? null,
        ], $this->records());

        $features = array_map(static function (array $row): array {
            unset($row['svg']);
            return $row;
        }, $this->features());
        $animals = $this->livestock();
        $featureNames = [];
        foreach ($features as $feature) {
            if (isset($feature['id'])) {
                $featureNames[(int) $feature['id']] = (string) $feature['name'];
            }
        }
        $animalEids = [];
        foreach ($animals as $animal) {
            if (isset($animal['id'])) {
                $animalEids[(int) $animal['id']] = (string) $animal['eid'];
            }
        }
        $sectionNames = [];
        foreach ($this->areaSections() as $section) {
            $sectionNames[(int) $section['id']] = (string) ($section['name'] ?: ucfirst(str_replace('_', ' ', (string) $section['section_type'])));
        }

        $reminders = array_map(static function (array $row) use ($featureNames, $animalEids, $sectionNames): array {
            $type = in_array($row['entity_type'] ?? '', ['feature', 'animal', 'section'], true) ? $row['entity_type'] : '';
            $ref = '';
            if ($type === 'feature') {
                $ref = $featureNames[(int) ($row['entity_id'] ?? 0)] ?? '';
            } elseif ($type === 'animal') {
                $ref = $animalEids[(int) ($row['entity_id'] ?? 0)] ?? '';
            } elseif ($type === 'section') {
                $ref = $sectionNames[(int) ($row['entity_id'] ?? 0)] ?? '';
            }
            if ($ref === '') {
                $type = '';
            }
            return [
                'id' => (int) $row['id'],
                'title' => $row['title'],
                'kind' => $row['kind'],
                'due_on' => $row['due_on'],
                'repeat_days' => $row['repeat_days'] ?? null,
                'note' => $row['note'],
                'entity_type' => $type,
                'entity_id' => $type === '' ? 0 : (int) ($row['entity_id'] ?? 0),
                'entity_ref' => $ref,
                'done' => (bool) $row['done'],
                'assignee' => (string) ($row['assignee'] ?? ''),
                'done_by' => (string) ($row['done_by'] ?? ''),
                'done_at' => $row['done_at'] ?? null,
                'proof_photo_id' => isset($row['proof_photo_id']) && $row['proof_photo_id'] !== null ? (int) $row['proof_photo_id'] : null,
            ];
        }, $this->reminders());

        $animalRecords = array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'animal_id' => (int) $row['animal_id'],
            'animal_eid' => $row['animal_eid'],
            'kind' => $row['kind'],
            'record_date' => $row['record_date'],
            'weight_kg' => $row['weight_kg'],
            'note' => $row['note'],
            'medicine' => $row['medicine'] ?? '',
            'dose' => $row['dose'] ?? '',
            'withdrawal_until' => $row['withdrawal_until'] ?? null,
            'meat_withdrawal_until' => $row['meat_withdrawal_until'] ?? null,
            'milk_withdrawal_until' => $row['milk_withdrawal_until'] ?? null,
        ], $this->animalRecords());

        $farmRow = $this->farmById($this->farmId);
        $farmPayload = [
            'id' => $this->farmId,
            'name' => $this->farmName(),
        ];
        if ($farmRow !== null) {
            $farmPayload = [
                'id' => $this->farmId,
                'name' => (string) $farmRow['name'],
                'area_unit' => (string) $farmRow['area_unit'],
                'distance_unit' => (string) $farmRow['distance_unit'],
                'pic' => (string) ($farmRow['pic'] ?? ''),
                'abn' => (string) ($farmRow['abn'] ?? ''),
                'timezone' => (string) ($farmRow['timezone'] ?? 'UTC'),
                'label_mode' => (string) $farmRow['label_mode'],
                'label_names_only' => (bool) $farmRow['label_names_only'],
                'layer_labels' => $farmRow['layer_labels'],
                'saved_views' => $farmRow['saved_views'],
                'movement_destinations' => $farmRow['movement_destinations'] ?? [],
            ];
        }

        $historyStmt = $this->pdo->prepare(
            "SELECT id, entity_type, entity_id, action, summary, details, actor, target_type, target_id, batch_id, created_at
             FROM `{$this->history}` WHERE farm_id = ? ORDER BY id"
        );
        $historyStmt->execute([$this->farmId]);
        $history = array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'entity_type' => (string) $row['entity_type'],
            'entity_id' => (int) $row['entity_id'],
            'action' => (string) $row['action'],
            'summary' => (string) $row['summary'],
            'details' => $row['details'] !== null ? (string) $row['details'] : null,
            'actor' => (string) ($row['actor'] ?? ''),
            'target_type' => (string) ($row['target_type'] ?? ''),
            'target_id' => (int) ($row['target_id'] ?? 0),
            'batch_id' => (string) ($row['batch_id'] ?? ''),
            'created_at' => (string) $row['created_at'],
        ], $historyStmt->fetchAll());

        return [
            'format' => 'farm-map-backup',
            'version' => 4,
            'exported' => gmdate('c'),
            'farm' => $farmPayload,
            'features' => $features,
            'animals' => $animals,
            'records' => $records,
            'photos' => $photos,
            'reminders' => $reminders,
            'animal_records' => $animalRecords,
            'treatment_rules' => $this->treatmentRules(),
            'chemicals' => $this->chemicals(),
            'feed_stock' => $this->feedStock(),
            'animal_movements' => $this->animalMovements(),
            'rainfall' => $this->rainfall(),
            'garden_plantings' => $this->gardenPlantings(),
            'garden_harvests' => $this->gardenHarvests(),
            'area_sections' => $this->areaSections(),
            'soil_tests' => $this->soilTests(),
            'soil_applications' => $this->soilApplications(),
            'equipment' => $this->equipment(),
            'equipment_service' => $this->equipmentService(),
            'equipment_history' => $this->equipmentHistory(),
            'fuel_stock' => $this->fuelStock(),
            'fuel_records' => $this->fuelRecords(),
            'sensors' => $this->sensors(),
            'sensor_readings' => $this->sensorReadings(null, null, null, null, 0),
            'sensor_thresholds' => $this->sensorThresholds(),
            'sensor_alerts' => $this->sensorAlerts(null, 'all', 0),
            'irrigation_zones' => $this->irrigationZones(),
            'plant_types' => $this->plantTypes(),
            'plant_groups' => $this->plantGroups(),
            'history' => $history,
        ];
    }

    /** Write one automatic backup file per active farm each day, outside the database. */
    private function autoBackupIfDue(): void
    {
        $original = $this->farmId;
        try {
            $ids = $this->pdo->query(
                "SELECT id FROM `{$this->farms}` WHERE archived_at IS NULL ORDER BY id"
            )->fetchAll(PDO::FETCH_COLUMN);
            foreach ($ids as $farmId) {
                $farmId = (int) $farmId;
                if ($farmId <= 0) {
                    continue;
                }
                try {
                    $this->farmId = $farmId;
                    $this->writeAutoBackupForFarm();
                } catch (Throwable) {
                    /* a backup problem must not stop the farm request */
                }
            }
        } catch (Throwable) {
            /* a backup problem must not stop the farm request */
        } finally {
            $this->farmId = $original;
        }
    }

    private function writeAutoBackupForFarm(): void
    {
        $key = 'auto_backup_at:' . $this->farmId;
        $errorKey = 'auto_backup_error:' . $this->farmId;
        $last = (int) ($this->metaGet($key) ?? 0);
        if ($last > time() - 86400) {
            return;
        }
        try {
            $backups = is_array($this->settings['backups'] ?? null) ? $this->settings['backups'] : [];
            $dir = $this->autoBackupDir();
            if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new RuntimeException('Could not make the backup folder.');
            }
            $payload = (string) json_encode($this->backup(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $content = $this->backupKey() !== '' ? $this->encryptBackupPayload($payload) : $payload;
            $name = 'farm-' . $this->farmId . '-' . gmdate('Ymd-His') . '.json';
            $target = $dir . '/' . $name;
            $this->writeFileAtomic($target, $content);
            $keep = max(1, min(100, (int) ($backups['keep'] ?? 7)));
            $files = glob($dir . '/farm-' . $this->farmId . '-*.json') ?: [];
            usort($files, static fn (string $a, string $b): int => filemtime($b) <=> filemtime($a));
            foreach (array_slice($files, $keep) as $old) {
                @unlink($old);
            }
            $this->metaDelete($errorKey);
            $remoteUrl = trim((string) ($backups['remote_url'] ?? ''));
            if ($remoteUrl !== '') {
                [$status, $remoteError] = $this->httpRequest(
                    'PUT',
                    $remoteUrl,
                    $content,
                    [
                        'Content-Type: application/octet-stream',
                        'X-Farm-Backup-Name: ' . $name,
                        'X-Farm-Backup-Key: ' . ($this->backupKey() !== '' ? 'encrypted' : 'plain'),
                        'X-Farm-Backup-Farm: ' . $this->farmId,
                        'X-Farm-Backup-Sha256: ' . hash('sha256', $content),
                        'Authorization: Bearer ' . trim((string) ($backups['remote_token'] ?? '')),
                    ],
                    10,
                );
                if ($status < 200 || $status >= 300) {
                    $this->metaSet('auto_backup_remote_error:' . $this->farmId, $remoteError !== '' ? $remoteError : 'Remote backup returned HTTP ' . $status);
                } else {
                    $this->metaDelete('auto_backup_remote_error:' . $this->farmId);
                    $this->metaSet('auto_backup_remote_at:' . $this->farmId, (string) time());
                }
            }
            $this->metaSet($key, (string) time());
        } catch (Throwable $error) {
            $this->metaSet($errorKey, mb_substr($error->getMessage(), 0, 255));
        }
    }

    /** Keep automatic backups outside the served site folder unless a folder is set. */
    private function autoBackupDir(): string
    {
        $backups = is_array($this->settings['backups'] ?? null) ? $this->settings['backups'] : [];
        $configured = trim((string) ($backups['dir'] ?? ''));
        if ($configured !== '') {
            return rtrim($configured, '/');
        }
        $root = dirname(__DIR__);
        $parent = dirname($root);
        if (strtolower(basename($root)) === 'dist') {
            $parent = dirname($parent);
        }
        $candidate = $parent . '/aurora-maps-backups';
        $usable = is_dir($candidate) ? is_writable($candidate) : is_writable($parent);
        return $usable ? $candidate : rtrim(sys_get_temp_dir(), '/') . '/aurora-maps-backups';
    }

    /** Details of the newest automatic backup file for this farm. */
    public function autoBackupInfo(): array
    {
        $files = glob($this->autoBackupDir() . '/farm-' . $this->farmId . '-*.json') ?: [];
        $drillRaw = $this->metaGet('backup_drill_ok:' . $this->farmId);
        $remoteCheckRaw = $this->metaGet('backup_remote_check_ok:' . $this->farmId);
        $info = [
            'available' => false,
            'created_at' => null,
            'filename' => '',
            'encrypted' => $this->backupKey() !== '',
            'remote_configured' => trim((string) ($this->settings['backups']['remote_url'] ?? '')) !== '',
            'remote_uploaded_at' => $this->metaGet('auto_backup_remote_at:' . $this->farmId),
            'last_error' => $this->metaGet('auto_backup_error:' . $this->farmId) ?? '',
            'remote_error' => $this->metaGet('auto_backup_remote_error:' . $this->farmId) ?? '',
            'remote_checked_at' => $this->metaGet('backup_remote_checked_at:' . $this->farmId),
            'remote_check_ok' => $remoteCheckRaw === null ? null : $remoteCheckRaw === '1',
            'remote_check_error' => $this->metaGet('backup_remote_check_error:' . $this->farmId) ?? '',
            'remote_checksum' => $this->metaGet('backup_remote_checksum:' . $this->farmId) ?? '',
            'last_verified_at' => $this->metaGet('backup_verified_at:' . $this->farmId) ?? '',
            'last_drill_at' => $this->metaGet('backup_drill_at:' . $this->farmId) ?? '',
            'drill_ok' => $drillRaw === null ? null : $drillRaw === '1',
            'drill_error' => $this->metaGet('backup_drill_error:' . $this->farmId) ?? '',
            'legacy_files' => count($this->legacyBackupFiles()),
            'needs_attention' => false,
            'warning' => '',
        ];
        $warnings = [];
        if ($info['last_error'] !== '') {
            $warnings[] = 'The last automatic backup failed.';
        }
        if ($info['remote_configured'] && $info['remote_error'] !== '') {
            $warnings[] = 'The last remote backup upload failed.';
        }
        if ($info['remote_configured'] && $info['remote_uploaded_at'] === null && $info['remote_error'] === '' && $files) {
            $warnings[] = 'No remote backup has been uploaded yet.';
        }
        if ($info['remote_configured'] && $info['remote_check_ok'] === false) {
            $warnings[] = 'The last remote backup check failed.';
        }
        if (!$files) {
            $warnings[] = 'No automatic backup is ready yet.';
        } else {
            usort($files, static fn (string $a, string $b): int => filemtime($b) <=> filemtime($a));
            $latest = $files[0];
            $info['available'] = true;
            $info['created_at'] = gmdate('c', (int) filemtime($latest));
            $info['filename'] = basename($latest);
            if ((int) filemtime($latest) < time() - 36 * 3600) {
                $warnings[] = 'The newest automatic backup is more than 36 hours old.';
            }
        }
        if ($info['drill_ok'] === false) {
            $warnings[] = 'The last restore drill failed.';
        }
        $info['warning'] = implode(' ', $warnings);
        $info['needs_attention'] = $info['warning'] !== '';
        return $info;
    }

    /** The newest automatic backup file as backup data. */
    public function latestAutoBackup(): array
    {
        $files = glob($this->autoBackupDir() . '/farm-' . $this->farmId . '-*.json') ?: [];
        if (!$files) {
            throw new FarmStoreError(404, 'No automatic backup is ready yet.');
        }
        usort($files, static fn (string $a, string $b): int => filemtime($b) <=> filemtime($a));
        $raw = @file_get_contents($files[0]);
        if (!is_string($raw)) {
            throw new FarmStoreError(500, 'The automatic backup file could not be read.');
        }
        if (str_starts_with($raw, 'FARMENC1:')) {
            $raw = $this->decryptBackupPayload($raw);
        }
        $payload = json_decode($raw, true);
        if (!is_array($payload)) {
            throw new FarmStoreError(500, 'The automatic backup file could not be read. Check the backup key.');
        }
        return $payload;
    }

    public function backupSnapshots(): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, reason, created_by, created_at FROM `{$this->backupSnapshots}`
             WHERE farm_id = ? ORDER BY id DESC LIMIT 10"
        );
        $stmt->execute([$this->farmId]);
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'reason' => (string) $row['reason'],
            'created_by' => (string) $row['created_by'],
            'created_at' => $row['created_at'],
        ], $stmt->fetchAll());
    }

    public function createBackupSnapshot(string $reason, string $createdBy = ''): int
    {
        $payload = (string) json_encode($this->backup(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$this->backupSnapshots}` (farm_id, reason, created_by, payload)
             VALUES (?, ?, ?, ?)"
        );
        $stmt->execute([
            $this->farmId,
            mb_substr(trim($reason), 0, 120),
            mb_substr(trim($createdBy), 0, 120),
            $payload,
        ]);
        $id = (int) $this->pdo->lastInsertId();
        $this->trimBackupSnapshots($this->farmId);
        return $id;
    }

    private function trimBackupSnapshots(int $farmId): int
    {
        $keepStmt = $this->pdo->prepare(
            "SELECT id FROM `{$this->backupSnapshots}` WHERE farm_id = ? ORDER BY id DESC LIMIT 10"
        );
        $keepStmt->execute([$farmId]);
        $keep = array_map('intval', $keepStmt->fetchAll(PDO::FETCH_COLUMN));
        if (!$keep) {
            return 0;
        }
        $marks = implode(',', array_fill(0, count($keep), '?'));
        $del = $this->pdo->prepare(
            "DELETE FROM `{$this->backupSnapshots}` WHERE farm_id = ? AND id NOT IN ({$marks})"
        );
        $del->execute(array_merge([$farmId], $keep));
        return $del->rowCount();
    }

    private function backupSnapshotPayload(int $id): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT payload FROM `{$this->backupSnapshots}` WHERE id = ? AND farm_id = ?"
        );
        $stmt->execute([$id, $this->farmId]);
        $raw = $stmt->fetchColumn();
        if ($raw === false) {
            throw new FarmStoreError(404, 'Backup snapshot not found.');
        }
        $payload = json_decode((string) $raw, true);
        if (!is_array($payload)) {
            throw new FarmStoreError(400, 'The backup snapshot is not valid.');
        }
        return $payload;
    }

    public function restoreBackupSnapshot(int $id): array
    {
        return $this->restoreBackup($this->backupSnapshotPayload($id));
    }

    public function deleteBackupSnapshot(int $id): void
    {
        $stmt = $this->pdo->prepare(
            "DELETE FROM `{$this->backupSnapshots}` WHERE id = ? AND farm_id = ?"
        );
        $stmt->execute([$id, $this->farmId]);
        if ($stmt->rowCount() === 0) {
            throw new FarmStoreError(404, 'Backup snapshot not found.');
        }
    }

    /** Counts of the live rows for this farm, for a restore preview. */
    private function backupCounts(): array
    {
        $count = function (string $table, bool $softDelete) : int {
            $sql = "SELECT COUNT(*) FROM `{$table}` WHERE farm_id = ?";
            if ($softDelete) {
                $sql .= ' AND deleted_at IS NULL';
            }
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([$this->farmId]);
            return (int) $stmt->fetchColumn();
        };
        $farmRow = $this->farmById($this->farmId);
        $rawViews = $farmRow !== null ? ($farmRow['saved_views'] ?? []) : [];
        $savedViews = is_array($rawViews) ? $rawViews : json_decode((string) $rawViews, true);
        return [
            'features' => $count($this->features, true),
            'animals' => $count($this->livestock, true),
            'records' => $count($this->records, true),
            'photos' => $count($this->photos, true),
            'reminders' => $count($this->reminders, true),
            'animal_records' => $count($this->animalRecords, true),
            'animal_movements' => $count($this->animalMovements, false),
            'rainfall' => $count($this->rainfall, false),
            'garden_plantings' => $count($this->plantings, false),
            'garden_harvests' => $count($this->gardenHarvests, false),
            'area_sections' => $count($this->areaSections, false),
            'soil_tests' => $count($this->soilTests, false),
            'soil_applications' => $count($this->soilApplications, false),
            'irrigation_zones' => $count($this->irrigationZones, false),
            'plant_types' => $count($this->plantTypes, false),
            'plant_groups' => $count($this->plantGroups, false),
            'treatment_rules' => $count($this->treatmentRules, false),
            'chemicals' => $count($this->chemicals, false),
            'feed_stock' => $count($this->feedStock, false),
            'equipment' => $count($this->equipment, false),
            'equipment_service' => $count($this->equipmentService, false),
            'equipment_history' => $count($this->equipmentHistory, false),
            'fuel_stock' => $count($this->fuelStock, false),
            'fuel_records' => $count($this->fuelRecords, false),
            'sensors' => $count($this->sensors, false),
            'sensor_readings' => $count($this->sensorReadings, false),
            'sensor_thresholds' => $count($this->sensorThresholds, false),
            'sensor_alerts' => $count($this->sensorAlerts, false),
            'saved_views' => is_array($savedViews) ? count($savedViews) : 0,
            'history' => $count($this->history, false),
        ];
    }

    public function previewBackup(array $payload): array
    {
        $features = $payload['features'] ?? null;
        $animals = $payload['animals'] ?? null;
        if (!is_array($features) || !is_array($animals)) {
            throw new FarmStoreError(400, 'The backup must contain a features list and an animals list.');
        }
        $farm = is_array($payload['farm'] ?? null) ? $payload['farm'] : [];
        $hasSettings = false;
        foreach (self::BACKUP_FARM_KEYS as $key) {
            if (array_key_exists($key, $farm)) {
                $hasSettings = true;
                break;
            }
        }
        $backupCounts = [
            'features' => count($features),
            'animals' => count($animals),
            'records' => is_array($payload['records'] ?? null) ? count($payload['records']) : 0,
            'photos' => is_array($payload['photos'] ?? null) ? count($payload['photos']) : 0,
            'reminders' => is_array($payload['reminders'] ?? null) ? count($payload['reminders']) : 0,
            'animal_records' => is_array($payload['animal_records'] ?? null) ? count($payload['animal_records']) : 0,
            'animal_movements' => is_array($payload['animal_movements'] ?? null) ? count($payload['animal_movements']) : 0,
            'rainfall' => is_array($payload['rainfall'] ?? null) ? count($payload['rainfall']) : 0,
            'garden_plantings' => is_array($payload['garden_plantings'] ?? null) ? count($payload['garden_plantings']) : 0,
            'garden_harvests' => is_array($payload['garden_harvests'] ?? null) ? count($payload['garden_harvests']) : 0,
            'area_sections' => is_array($payload['area_sections'] ?? null) ? count($payload['area_sections']) : 0,
            'soil_tests' => is_array($payload['soil_tests'] ?? null) ? count($payload['soil_tests']) : 0,
            'soil_applications' => is_array($payload['soil_applications'] ?? null) ? count($payload['soil_applications']) : 0,
            'irrigation_zones' => is_array($payload['irrigation_zones'] ?? null) ? count($payload['irrigation_zones']) : 0,
            'plant_types' => is_array($payload['plant_types'] ?? null) ? count($payload['plant_types']) : 0,
            'plant_groups' => is_array($payload['plant_groups'] ?? null) ? count($payload['plant_groups']) : 0,
            'treatment_rules' => is_array($payload['treatment_rules'] ?? null) ? count($payload['treatment_rules']) : 0,
            'chemicals' => is_array($payload['chemicals'] ?? null) ? count($payload['chemicals']) : 0,
            'feed_stock' => is_array($payload['feed_stock'] ?? null) ? count($payload['feed_stock']) : 0,
            'equipment' => is_array($payload['equipment'] ?? null) ? count($payload['equipment']) : 0,
            'equipment_service' => is_array($payload['equipment_service'] ?? null) ? count($payload['equipment_service']) : 0,
            'equipment_history' => is_array($payload['equipment_history'] ?? null) ? count($payload['equipment_history']) : 0,
            'fuel_stock' => is_array($payload['fuel_stock'] ?? null) ? count($payload['fuel_stock']) : 0,
            'fuel_records' => is_array($payload['fuel_records'] ?? null) ? count($payload['fuel_records']) : 0,
            'sensors' => is_array($payload['sensors'] ?? null) ? count($payload['sensors']) : 0,
            'sensor_readings' => is_array($payload['sensor_readings'] ?? null) ? count($payload['sensor_readings']) : 0,
            'sensor_thresholds' => is_array($payload['sensor_thresholds'] ?? null) ? count($payload['sensor_thresholds']) : 0,
            'sensor_alerts' => is_array($payload['sensor_alerts'] ?? null) ? count($payload['sensor_alerts']) : 0,
            'saved_views' => is_array($farm['saved_views'] ?? null) ? count($farm['saved_views']) : 0,
            'history' => is_array($payload['history'] ?? null) ? count($payload['history']) : 0,
        ];
        $current = $this->backupCounts();
        $changes = [];
        $removed = [];
        foreach ($backupCounts as $key => $count) {
            $live = $current[$key] ?? 0;
            $changes[$key] = ['backup' => $count, 'current' => $live, 'delta' => $count - $live];
            if ($live > $count) {
                $removed[$key] = $live - $count;
            }
        }
        return array_merge($backupCounts, [
            'has_farm_settings' => $hasSettings,
            'name' => (string) ($farm['name'] ?? ''),
            'version' => (int) ($payload['version'] ?? 1),
            'current' => $current,
            'changes' => $changes,
            'removed' => $removed,
        ]);
    }

    public function restoreBackup(array $payload): array
    {
        $features = $payload['features'] ?? null;
        $animals = $payload['animals'] ?? null;
        if (!is_array($features) || !is_array($animals)) {
            throw new FarmStoreError(400, 'The backup must contain a features list and an animals list.');
        }
        if (!$features && !$animals) {
            throw new FarmStoreError(400, 'The backup has no features or animals.');
        }
        $records = is_array($payload['records'] ?? null) ? $payload['records'] : [];
        $photos = is_array($payload['photos'] ?? null) ? $payload['photos'] : [];
        $reminders = is_array($payload['reminders'] ?? null) ? $payload['reminders'] : [];
        $animalRecords = is_array($payload['animal_records'] ?? null) ? $payload['animal_records'] : [];
        $treatmentRules = is_array($payload['treatment_rules'] ?? null) ? $payload['treatment_rules'] : [];
        $chemicals = is_array($payload['chemicals'] ?? null) ? $payload['chemicals'] : [];
        $feedStock = is_array($payload['feed_stock'] ?? null) ? $payload['feed_stock'] : [];
        $equipmentRows = is_array($payload['equipment'] ?? null) ? $payload['equipment'] : [];
        $equipmentServiceRows = is_array($payload['equipment_service'] ?? null) ? $payload['equipment_service'] : [];
        $equipmentHistoryRows = is_array($payload['equipment_history'] ?? null) ? $payload['equipment_history'] : [];
        $fuelStockRows = is_array($payload['fuel_stock'] ?? null) ? $payload['fuel_stock'] : [];
        $fuelRecordRows = is_array($payload['fuel_records'] ?? null) ? $payload['fuel_records'] : [];
        $sensorRows = is_array($payload['sensors'] ?? null) ? $payload['sensors'] : [];
        $sensorReadingRows = is_array($payload['sensor_readings'] ?? null) ? $payload['sensor_readings'] : [];
        $sensorThresholdRows = is_array($payload['sensor_thresholds'] ?? null) ? $payload['sensor_thresholds'] : [];
        $sensorAlertRows = is_array($payload['sensor_alerts'] ?? null) ? $payload['sensor_alerts'] : [];
        $movements = is_array($payload['animal_movements'] ?? null) ? $payload['animal_movements'] : [];
        $rainfall = is_array($payload['rainfall'] ?? null) ? $payload['rainfall'] : [];
        $plantings = is_array($payload['garden_plantings'] ?? null) ? $payload['garden_plantings'] : [];
        $gardenHarvests = is_array($payload['garden_harvests'] ?? null) ? $payload['garden_harvests'] : [];
        $areaSections = is_array($payload['area_sections'] ?? null) ? $payload['area_sections'] : [];
        $soilTests = is_array($payload['soil_tests'] ?? null) ? $payload['soil_tests'] : [];
        $soilApplications = is_array($payload['soil_applications'] ?? null) ? $payload['soil_applications'] : [];
        $irrigationZones = is_array($payload['irrigation_zones'] ?? null) ? $payload['irrigation_zones'] : [];
        $plantTypes = is_array($payload['plant_types'] ?? null) ? $payload['plant_types'] : [];
        $plantGroups = is_array($payload['plant_groups'] ?? null) ? $payload['plant_groups'] : [];
        $historyRows = is_array($payload['history'] ?? null) ? $payload['history'] : [];
        $farmSettings = [];
        if (is_array($payload['farm'] ?? null)) {
            foreach (self::BACKUP_FARM_KEYS as $key) {
                if (array_key_exists($key, $payload['farm'])) {
                    $farmSettings[$key] = $payload['farm'][$key];
                }
            }
        }
        $snapshotId = $this->createBackupSnapshot('Before backup restore', $this->actor);

        $this->pdo->beginTransaction();
        try {
            if ($farmSettings) {
                $this->updateFarm($this->farmId, $farmSettings);
            }
            foreach ([$this->animalRecords, $this->treatmentRules, $this->chemicals, $this->feedStock, $this->fuelRecords, $this->equipmentService, $this->equipmentHistory, $this->equipment, $this->fuelStock, $this->sensorAlerts, $this->sensorThresholds, $this->sensorReadings, $this->sensors, $this->sensorBatches, $this->animalMovements, $this->rainfall, $this->gardenHarvests, $this->plantings, $this->areaSectionHistory, $this->areaSections, $this->soilDepths, $this->soilTests, $this->soilApplications, $this->irrigationZones, $this->plantTypes, $this->plantGroups, $this->plantTypeChanges, $this->notificationDeliveries] as $clearTable) {
                $clear = $this->pdo->prepare("DELETE FROM `{$clearTable}` WHERE farm_id = ?");
                $clear->execute([$this->farmId]);
            }
            $stmt = $this->pdo->prepare("DELETE FROM `{$this->reminders}` WHERE farm_id = ?");
            $stmt->execute([$this->farmId]);
            $oldPhotos = $this->pdo->prepare("SELECT data_url, file_path FROM `{$this->photos}` WHERE farm_id = ?");
            $oldPhotos->execute([$this->farmId]);
            foreach ($oldPhotos->fetchAll() as $oldPhoto) {
                $oldFile = trim((string) ($oldPhoto['file_path'] ?? '')) ?: (string) ($oldPhoto['data_url'] ?? '');
                $this->removePhotoFile($oldFile);
            }
            $stmt = $this->pdo->prepare("DELETE FROM `{$this->photos}` WHERE farm_id = ?");
            $stmt->execute([$this->farmId]);
            $stmt = $this->pdo->prepare("DELETE FROM `{$this->records}` WHERE farm_id = ?");
            $stmt->execute([$this->farmId]);
            $stmt = $this->pdo->prepare("DELETE FROM `{$this->history}` WHERE farm_id = ?");
            $stmt->execute([$this->farmId]);
            $stmt = $this->pdo->prepare("DELETE FROM `{$this->livestock}` WHERE farm_id = ?");
            $stmt->execute([$this->farmId]);
            $stmt = $this->pdo->prepare("DELETE FROM `{$this->features}` WHERE farm_id = ?");
            $stmt->execute([$this->farmId]);

            $areaByName = [];
            $oldIdToName = [];
            $featureIdByOld = [];
            $recordIdByOld = [];
            $photoIdByOld = [];
            $reminderIdByOld = [];
            $reminderProofByOld = [];
            $animalRecordIdByOld = [];
            $plantingIdByOld = [];
            $featureCount = 0;
            foreach ($features as $feature) {
                if (!is_array($feature)) {
                    continue;
                }
                $body = [
                    'name' => (string) ($feature['name'] ?? ''),
                    'category' => $feature['category'] ?? 'other',
                    'crop_type' => $feature['crop_type'] ?? '',
                    'planted_on' => $feature['planted_on'] ?? null,
                    'harvest_on' => $feature['harvest_on'] ?? null,
                    'fence_type' => $feature['fence_type'] ?? '',
                    'asset_type' => $feature['asset_type'] ?? '',
                    'irrigation_type' => $feature['irrigation_type'] ?? '',
                    'water_supply_type' => $feature['water_supply_type'] ?? '',
                    'color' => $feature['color'] ?? null,
                    'notes' => $feature['notes'] ?? '',
                    'points' => $feature['points'] ?? [],
                    'gates' => $feature['gates'] ?? [],
                    'grazing_days' => $feature['grazing_days'] ?? null,
                    'rest_days' => $feature['rest_days'] ?? null,
                    'pasture_cover' => $feature['pasture_cover'] ?? null,
                    'cover_date' => $feature['cover_date'] ?? null,
                ];
                $newId = $this->insertFeature($this->featurePayload($body));
                $restSince = trim((string) ($feature['rest_since'] ?? ''));
                if ($restSince !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $restSince)) {
                    $setRest = $this->pdo->prepare("UPDATE `{$this->features}` SET rest_since = ? WHERE id = ? AND farm_id = ?");
                    $setRest->execute([$restSince, $newId, $this->farmId]);
                }
                $name = (string) $feature['name'];
                $areaByName[mb_strtolower($name)] = $newId;
                if (isset($feature['id'])) {
                    $oldIdToName[(int) $feature['id']] = $name;
                    if ((int) $feature['id'] > 0) {
                        $featureIdByOld[(int) $feature['id']] = $newId;
                    }
                }
                $featureCount += 1;
            }

            $restoreFeatureId = static function (mixed $rawId, string $name = '') use ($featureIdByOld, $areaByName): ?int {
                if (is_numeric($rawId) && isset($featureIdByOld[(int) $rawId])) {
                    return $featureIdByOld[(int) $rawId];
                }
                if ($name !== '') {
                    return $areaByName[mb_strtolower($name)] ?? null;
                }
                return null;
            };
            $sectionCount = 0;
            $sectionIdByOld = [];
            $sectionIdByName = [];
            foreach ($areaSections as $section) {
                if (!is_array($section)) {
                    continue;
                }
                $newFeatureId = $restoreFeatureId($section['feature_id'] ?? null, (string) ($section['feature_name'] ?? ''));
                if ($newFeatureId === null) {
                    throw new FarmStoreError(400, 'A backup section links to an area that is not in the backup.');
                }
                $createdSection = $this->createAreaSection([
                    'feature_id' => $newFeatureId, 'name' => $section['name'] ?? '',
                    'section_type' => $section['section_type'] ?? 'pest', 'severity' => $section['severity'] ?? 3,
                    'lat' => $section['lat'] ?? null, 'lng' => $section['lng'] ?? null,
                    'width_m' => $section['width_m'] ?? 12, 'height_m' => $section['height_m'] ?? 12,
                    'rotation_deg' => $section['rotation_deg'] ?? 0, 'notes' => $section['notes'] ?? '',
                    'next_check_on' => $section['next_check_on'] ?? null,
                    'last_checked_on' => $section['last_checked_on'] ?? null,
                ]);
                $historyRowsForSection = is_array($section['history'] ?? null) ? $section['history'] : [];
                if ($historyRowsForSection) {
                    $clearHistory = $this->pdo->prepare("DELETE FROM `{$this->areaSectionHistory}` WHERE farm_id = ? AND section_id = ?");
                    $clearHistory->execute([$this->farmId, (int) $createdSection['id']]);
                    $insertHistory = $this->pdo->prepare(
                        "INSERT INTO `{$this->areaSectionHistory}` (farm_id, section_id, feature_id, action, name, section_type, severity, width_m, height_m, notes, created_at)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
                    );
                    foreach ($historyRowsForSection as $historyRow) {
                        if (!is_array($historyRow)) {
                            continue;
                        }
                        $createdAt = trim((string) ($historyRow['created_at'] ?? ''));
                        $insertHistory->execute([
                            $this->farmId, (int) $createdSection['id'], (int) $newFeatureId,
                            (string) ($historyRow['action'] ?? 'update'),
                            (string) ($historyRow['name'] ?? ''),
                            (string) ($historyRow['section_type'] ?? 'pest'),
                            (int) ($historyRow['severity'] ?? 3),
                            (float) ($historyRow['width_m'] ?? 12),
                            (float) ($historyRow['height_m'] ?? 12),
                            (string) ($historyRow['notes'] ?? ''),
                            $createdAt !== '' ? $createdAt : date('Y-m-d H:i:s'),
                        ]);
                    }
                }
                if (isset($section['id'])) {
                    $sectionIdByOld[(int) $section['id']] = (int) $createdSection['id'];
                }
                $sectionNameKey = mb_strtolower(trim((string) ($section['name'] ?? '')));
                if ($sectionNameKey !== '') {
                    $sectionIdByName[$sectionNameKey] = (int) $createdSection['id'];
                }
                $sectionCount += 1;
            }
            $soilTestCount = 0;
            foreach ($soilTests as $soilTest) {
                if (!is_array($soilTest)) {
                    continue;
                }
                $newFeatureId = null;
                if (($soilTest['feature_id'] ?? null) !== null) {
                    $newFeatureId = $restoreFeatureId($soilTest['feature_id'], (string) ($soilTest['feature_name'] ?? ''));
                    if ($newFeatureId === null) {
                        throw new FarmStoreError(400, 'A backup soil test links to an area that is not in the backup.');
                    }
                }
                $this->createSoilTest([
                    'feature_id' => $newFeatureId, 'section_id' => $sectionIdByOld[(int) ($soilTest['section_id'] ?? 0)] ?? null,
                    'lat' => $soilTest['lat'] ?? null, 'lng' => $soilTest['lng'] ?? null,
                    'lab_name' => $soilTest['lab_name'] ?? '',
                    'sample_ref' => $soilTest['sample_ref'] ?? '', 'sampled_on' => $soilTest['sampled_on'] ?? null,
                    'received_on' => $soilTest['received_on'] ?? null,
                    'next_due_on' => $soilTest['next_due_on'] ?? null,
                    'notes' => $soilTest['notes'] ?? '',
                    'depths' => is_array($soilTest['depths'] ?? null) ? $soilTest['depths'] : [],
                ]);
                $soilTestCount += 1;
            }
            $soilApplicationCount = 0;
            foreach ($soilApplications as $application) {
                if (!is_array($application)) {
                    continue;
                }
                $newFeatureId = $restoreFeatureId($application['feature_id'] ?? null, (string) ($application['feature_name'] ?? ''));
                if ($newFeatureId === null) {
                    throw new FarmStoreError(400, 'A backup soil input links to an area that is not in the backup.');
                }
                $this->createSoilApplication([
                    'feature_id' => $newFeatureId, 'section_id' => $sectionIdByOld[(int) ($application['section_id'] ?? 0)] ?? null,
                    'applied_on' => $application['applied_on'] ?? null,
                    'kind' => $application['kind'] ?? 'fertiliser', 'product' => $application['product'] ?? '',
                    'quantity' => $application['quantity'] ?? null, 'unit' => $application['unit'] ?? 'kg',
                    'n_pct' => $application['n_pct'] ?? null, 'p_pct' => $application['p_pct'] ?? null,
                    'k_pct' => $application['k_pct'] ?? null, 's_pct' => $application['s_pct'] ?? null,
                    'lime_equivalent_pct' => $application['lime_equivalent_pct'] ?? null, 'notes' => $application['notes'] ?? '',
                ]);
                $soilApplicationCount += 1;
            }

            $animalCount = 0;
            $animalByEid = [];
            $animalIdByOld = [];
            $batchId = $this->beginHistoryBatch();
            foreach ($animals as $animal) {
                if (!is_array($animal) || trim((string) ($animal['eid'] ?? '')) === '') {
                    continue;
                }
                $areaId = null;
                if (isset($animal['area_id']) && isset($featureIdByOld[(int) $animal['area_id']])) {
                    $areaId = $featureIdByOld[(int) $animal['area_id']];
                } else {
                    $areaName = '';
                    if (isset($animal['area_id']) && isset($oldIdToName[(int) $animal['area_id']])) {
                        $areaName = $oldIdToName[(int) $animal['area_id']];
                    }
                    $areaId = $areaName !== '' ? ($areaByName[mb_strtolower($areaName)] ?? null) : null;
                }
                $payload = $this->animalPayload([
                    'eid' => (string) $animal['eid'],
                    'name' => $animal['name'] ?? '',
                    'species' => $animal['species'] ?? 'Cattle',
                    'sex' => $animal['sex'] ?? '',
                    'dob' => $animal['dob'] ?? '',
                    'weight_kg' => $animal['weight_kg'] ?? null,
                    'target_weight_kg' => $animal['target_weight_kg'] ?? null,
                    'health' => $animal['health'] ?? 'healthy',
                    'health_notes' => $animal['health_notes'] ?? '',
                    'area_id' => $areaId,
                    'area_since' => $animal['area_since'] ?? null,
                    'move_on' => $animal['move_on'] ?? null,
                    'status' => $animal['status'] ?? 'active',
                    'status_date' => $animal['status_date'] ?? null,
                    'status_note' => $animal['status_note'] ?? '',
                    'tag_history' => is_array($animal['tag_history'] ?? null) ? $animal['tag_history'] : [],
                ]);
                $newId = $this->insertAnimal([
                    ...$payload,
                    'lat' => is_numeric($animal['lat'] ?? null) ? (float) $animal['lat'] : null,
                    'lng' => is_numeric($animal['lng'] ?? null) ? (float) $animal['lng'] : null,
                ]);
                $animalByEid[mb_strtolower((string) $animal['eid'])] = $newId;
                if (isset($animal['id'])) {
                    $animalIdByOld[(int) $animal['id']] = $newId;
                }
                $animalCount += 1;
            }
            if ($animalIdByOld) {
                $linkParent = $this->pdo->prepare(
                    "UPDATE `{$this->livestock}` SET dam_id = ?, sire_id = ? WHERE id = ? AND farm_id = ?"
                );
                foreach ($animals as $animal) {
                    if (!is_array($animal)) {
                        continue;
                    }
                    $newId = $animalIdByOld[(int) ($animal['id'] ?? 0)] ?? null;
                    if ($newId === null) {
                        continue;
                    }
                    $damId = $animalIdByOld[(int) ($animal['dam_id'] ?? 0)] ?? null;
                    $sireId = $animalIdByOld[(int) ($animal['sire_id'] ?? 0)] ?? null;
                    if ($damId === $newId) {
                        $damId = null;
                    }
                    if ($sireId === $newId) {
                        $sireId = null;
                    }
                    if ($damId !== null || $sireId !== null) {
                        $linkParent->execute([$damId, $sireId, $newId, $this->farmId]);
                    }
                }
            }

            $recordCount = 0;
            foreach ($records as $record) {
                if (!is_array($record)) {
                    continue;
                }
                $featureId = null;
                if (isset($record['feature_id']) && isset($featureIdByOld[(int) $record['feature_id']])) {
                    $featureId = $featureIdByOld[(int) $record['feature_id']];
                }
                if ($featureId === null) {
                    $featureId = $areaByName[mb_strtolower((string) ($record['feature_name'] ?? ''))] ?? null;
                }
                if ($featureId === null) {
                    continue;
                }
                $kind = in_array($record['kind'] ?? '', self::RECORD_KINDS, true) ? $record['kind'] : 'other';
                $date = trim((string) ($record['record_date'] ?? '')) ?: null;
                $rawYield = $record['yield_amount'] ?? null;
                $yieldAmount = $kind === 'harvest' && $rawYield !== null && $rawYield !== '' && is_numeric($rawYield)
                    ? max(0.0, round((float) $rawYield, 2)) : null;
                $rawUnit = trim((string) ($record['yield_unit'] ?? ''));
                $yieldUnit = $yieldAmount === null ? ''
                    : (in_array($rawUnit, self::YIELD_UNITS, true) ? $rawUnit : 'kg');
                $extra = $this->recordExtras($record, (string) $kind);
                $stmt = $this->pdo->prepare(
                    "INSERT INTO `{$this->records}` (farm_id, feature_id, section_id, kind, record_date, note, yield_amount, yield_unit, product, rate, reentry_until, harvest_withhold_until, issue_type, severity, issue_status, lat, lng) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
                );
                $stmt->execute([
                    $this->farmId, $featureId, $sectionIdByOld[(int) ($record['section_id'] ?? 0)] ?? null,
                    $kind, $date, mb_substr((string) ($record['note'] ?? ''), 0, 2000),
                    $yieldAmount, $yieldUnit,
                    $extra['product'], $extra['rate'], $extra['reentry_until'], $extra['harvest_withhold_until'],
                    $extra['issue_type'], $extra['severity'], $extra['issue_status'], $extra['lat'], $extra['lng'],
                ]);
                if (isset($record['id'])) {
                    $recordIdByOld[(int) $record['id']] = (int) $this->pdo->lastInsertId();
                }
                $recordCount += 1;
            }

            $animalRecordCount = 0;
            foreach ($animalRecords as $record) {
                if (!is_array($record)) {
                    continue;
                }
                $newAnimalId = null;
                if (isset($record['animal_id']) && isset($animalIdByOld[(int) $record['animal_id']])) {
                    $newAnimalId = $animalIdByOld[(int) $record['animal_id']];
                }
                if ($newAnimalId === null) {
                    $ref = mb_strtolower((string) ($record['animal_eid'] ?? ''));
                    $newAnimalId = $animalByEid[$ref] ?? null;
                }
                if ($newAnimalId === null) {
                    continue;
                }
                $entry = $record;
                $entry['animal_id'] = $newAnimalId;
                unset($entry['animal_eid']);
                try {
                    $createdRecord = $this->createAnimalRecord($entry, false);
                    if (isset($record['id'])) {
                        $animalRecordIdByOld[(int) $record['id']] = (int) ($createdRecord['id'] ?? 0);
                    }
                    $animalRecordCount += 1;
                } catch (FarmStoreError) {
                    continue;
                }
            }

            $reminderCount = 0;
            foreach ($reminders as $reminder) {
                if (!is_array($reminder)) {
                    continue;
                }
                $entry = $reminder;
                $type = in_array($entry['entity_type'] ?? '', ['feature', 'animal', 'section'], true) ? $entry['entity_type'] : '';
                $linkedId = null;
                if ($type !== '' && isset($entry['entity_id']) && (int) $entry['entity_id'] > 0) {
                    if ($type === 'section') {
                        $linkedId = $sectionIdByOld[(int) $entry['entity_id']] ?? null;
                    } elseif ($type === 'animal') {
                        $linkedId = $animalIdByOld[(int) $entry['entity_id']] ?? null;
                    } else {
                        $linkedId = $featureIdByOld[(int) $entry['entity_id']] ?? null;
                    }
                }
                if ($linkedId === null) {
                    $ref = mb_strtolower(trim((string) ($entry['entity_ref'] ?? '')));
                    if ($type === 'animal') {
                        $linkedId = $animalByEid[$ref] ?? null;
                    } elseif ($type === 'section') {
                        $linkedId = $sectionIdByName[$ref] ?? null;
                    } elseif ($type === 'feature') {
                        $linkedId = $areaByName[$ref] ?? null;
                    }
                }
                $entry['entity_type'] = $linkedId !== null ? $type : '';
                $entry['entity_id'] = $linkedId;
                $proofOldId = isset($entry['proof_photo_id']) ? (int) $entry['proof_photo_id'] : 0;
                unset($entry['entity_ref'], $entry['proof_photo_id']);
                try {
                    $createdReminder = $this->createReminder($entry);
                    $newReminderId = (int) ($createdReminder['id'] ?? 0);
                    if (isset($reminder['id'])) {
                        $reminderIdByOld[(int) $reminder['id']] = $newReminderId;
                    }
                    if ($newReminderId > 0 && $proofOldId > 0) {
                        $reminderProofByOld[$newReminderId] = $proofOldId;
                    }
                    $reminderCount += 1;
                } catch (FarmStoreError) {
                    continue;
                }
            }

            $photoCount = 0;
            foreach ($photos as $photo) {
                if (!is_array($photo)) {
                    continue;
                }
                $photoType = (string) ($photo['entity_type'] ?? '');
                if (!in_array($photoType, ['feature', 'animal', 'reminder', 'record'], true)) {
                    continue;
                }
                $type = $photoType;
                $oldEntityId = isset($photo['entity_id']) ? (int) $photo['entity_id'] : 0;
                $entityId = null;
                if ($oldEntityId > 0) {
                    $entityId = match ($type) {
                        'animal' => $animalIdByOld[$oldEntityId] ?? null,
                        'reminder' => $reminderIdByOld[$oldEntityId] ?? null,
                        'record' => $recordIdByOld[$oldEntityId] ?? null,
                        default => $featureIdByOld[$oldEntityId] ?? null,
                    };
                }
                if ($entityId === null) {
                    $ref = mb_strtolower((string) ($photo['entity_ref'] ?? ''));
                    $entityId = match ($type) {
                        'animal' => $animalByEid[$ref] ?? null,
                        'feature' => $areaByName[$ref] ?? null,
                        default => null,
                    };
                }
                if ($entityId === null) {
                    continue;
                }
                $dataUrl = (string) ($photo['data_url'] ?? '');
                $storedPath = '';
                if (preg_match('#^data:image/(png|jpe?g|webp);base64,([A-Za-z0-9+/=\r\n]+)$#', $dataUrl, $photoMatch) && strlen($dataUrl) <= 3_000_000) {
                    $binary = base64_decode(preg_replace('/\s+/', '', $photoMatch[2]), true);
                    if ($binary === false || strlen($binary) < 20) {
                        continue;
                    }
                    $storedPath = $this->storePhotoFile($binary, $photoMatch[1]);
                } elseif ($this->photoFile($dataUrl) !== '') {
                    $storedPath = $dataUrl;
                } else {
                    continue;
                }
                $thumbUrl = trim((string) ($photo['thumb_url'] ?? ''));
                if (!preg_match('#^data:image/(png|jpe?g|webp);base64,#', $thumbUrl) || strlen($thumbUrl) > 400000) {
                    $thumbUrl = '';
                }
                if ($thumbUrl === '' && function_exists('imagecreatefromstring')) {
                    $thumbImage = @imagecreatefromstring($binary);
                    if ($thumbImage) {
                        $thumbUrl = 'data:image/jpeg;base64,' . base64_encode($this->renderPhotoImage($thumbImage, 360, 70));
                        imagedestroy($thumbImage);
                    }
                }
                try {
                    $takenAt = $this->normalizePhotoTakenAt($photo['taken_at'] ?? null);
                } catch (Throwable) {
                    $takenAt = null;
                }
                $photoLat = null;
                $photoLng = null;
                try {
                    [$photoLat, $photoLng] = $this->normalizePhotoPlace($photo['lat'] ?? null, $photo['lng'] ?? null);
                } catch (Throwable) {
                    $photoLat = null;
                    $photoLng = null;
                }
                $stmt = $this->pdo->prepare(
                    "INSERT INTO `{$this->photos}` (farm_id, entity_type, entity_id, caption, data_url, thumb_url, file_path, taken_at, lat, lng) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
                );
                $stmt->execute([$this->farmId, $type, $entityId, mb_substr((string) ($photo['caption'] ?? ''), 0, 120), $storedPath, $thumbUrl, $storedPath, $takenAt, $photoLat, $photoLng]);
                if (isset($photo['id'])) {
                    $photoIdByOld[(int) $photo['id']] = (int) $this->pdo->lastInsertId();
                }
                $photoCount += 1;
            }
            if ($reminderProofByOld) {
                $linkProof = $this->pdo->prepare(
                    "UPDATE `{$this->reminders}` SET proof_photo_id = ? WHERE id = ? AND farm_id = ?"
                );
                foreach ($reminderProofByOld as $newReminderId => $oldProofId) {
                    if (isset($photoIdByOld[$oldProofId])) {
                        $linkProof->execute([$photoIdByOld[$oldProofId], $newReminderId, $this->farmId]);
                    }
                }
            }

            $ruleCount = 0;
            foreach ($treatmentRules as $rule) {
                if (!is_array($rule)) {
                    continue;
                }
                try {
                    $this->createTreatmentRule($rule);
                    $ruleCount += 1;
                } catch (Throwable) {
                    continue;
                }
            }
            $chemicalCount = 0;
            foreach ($chemicals as $chemical) {
                if (!is_array($chemical)) {
                    continue;
                }
                try {
                    $this->insertStock('chemical', $this->stockInput('chemical', $chemical));
                    $chemicalCount += 1;
                } catch (Throwable) {
                    continue;
                }
            }
            $feedCount = 0;
            foreach ($feedStock as $feed) {
                if (!is_array($feed)) {
                    continue;
                }
                try {
                    $this->insertStock('feed', $this->stockInput('feed', $feed));
                    $feedCount += 1;
                } catch (Throwable) {
                    continue;
                }
            }
            $equipmentIdByOld = [];
            foreach ($equipmentRows as $item) {
                if (!is_array($item)) continue;
                try {
                    $input = $item;
                    unset($input['id'], $input['farm_id'], $input['version'], $input['created_at'], $input['updated_at']);
                    if (!empty($input['assigned_area_id'])) {
                        $input['assigned_area_id'] = $featureIdByOld[(int) $input['assigned_area_id']] ?? null;
                    }
                    $data = $this->equipmentInput($input);
                    $newId = $this->insertEquipmentData($data);
                    $equipmentIdByOld[(int) ($item['id'] ?? 0)] = $newId;
                } catch (Throwable) { continue; }
            }
            foreach ($equipmentServiceRows as $item) {
                if (!is_array($item)) continue;
                $newId = $equipmentIdByOld[(int) ($item['equipment_id'] ?? 0)] ?? 0;
                if ($newId <= 0) continue;
                try {
                    $data = $this->equipmentServiceInput($item);
                    $this->insertEquipmentServiceData($newId, $data);
                } catch (Throwable) { continue; }
            }
            foreach ($equipmentHistoryRows as $item) {
                if (!is_array($item)) continue;
                $newId = $equipmentIdByOld[(int) ($item['equipment_id'] ?? 0)] ?? 0;
                if ($newId <= 0) continue;
                try {
                    $action = (string) ($item['action'] ?? 'note');
                    if (!in_array($action, ['created','service','updated','status','location','note','use','fuel','move','inspection','other'], true)) {
                        $action = 'note';
                    }
                    $eventOn = $this->equipmentDate($item['event_on'] ?? null, 'Use a valid history date.');
                    $meter = $this->equipmentNumber($item['meter_reading'] ?? null, 'Enter a meter reading of 0 or more.');
                    $notes = mb_substr(trim((string) ($item['notes'] ?? '')), 0, 500);
                    $status = mb_substr(trim((string) ($item['status'] ?? '')), 0, 24);
                    $this->insertEquipmentHistoryRow($newId, $eventOn, $action, $meter, $notes, $status);
                } catch (Throwable) { continue; }
            }
            $fuelStockIdByOld = [];
            foreach ($fuelStockRows as $item) {
                if (!is_array($item)) continue;
                try {
                    $input = $item;
                    unset($input['id'], $input['farm_id'], $input['version'], $input['created_at'], $input['updated_at']);
                    $newId = $this->insertFuelStockData($this->fuelStockInput($input));
                    if (isset($item['id'])) $fuelStockIdByOld[(int) $item['id']] = $newId;
                } catch (Throwable) { continue; }
            }
            foreach ($fuelRecordRows as $item) {
                if (!is_array($item)) continue;
                try {
                    $stockId = $fuelStockIdByOld[(int) ($item['fuel_stock_id'] ?? 0)] ?? 0;
                    if ($stockId <= 0) continue;
                    $equipmentId = $equipmentIdByOld[(int) ($item['equipment_id'] ?? 0)] ?? null;
                    $featureId = $featureIdByOld[(int) ($item['feature_id'] ?? 0)] ?? null;
                    $recordType = in_array((string) ($item['record_type'] ?? ''), ['delivery', 'use'], true) ? (string) $item['record_type'] : 'delivery';
                    $occurredOn = $this->equipmentDate($item['occurred_on'] ?? null, 'Use a valid fuel date.');
                    if ($occurredOn === null) continue;
                    $qty = $this->equipmentNumber($item['quantity'] ?? null, 'Enter a quantity of 0 or more.');
                    if ($qty === null || $qty <= 0) continue;
                    $price = $this->equipmentNumber($item['unit_price'] ?? null, 'Enter a price of 0 or more.');
                    $total = isset($item['total_cost']) && $item['total_cost'] !== null ? (float) $item['total_cost'] : ($price !== null ? round($qty * $price, 2) : null);
                    $meter = $this->equipmentNumber($item['meter_reading'] ?? null, 'Enter a meter reading of 0 or more.');
                    $stmt = $this->pdo->prepare(
                        "INSERT INTO `{$this->fuelRecords}` (farm_id, fuel_stock_id, equipment_id, record_type, occurred_on, quantity, unit, unit_price, total_cost, meter_reading, feature_id, reference, notes) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
                    );
                    $stmt->execute([
                        $this->farmId, $stockId, $equipmentId ?: null, $recordType, $occurredOn, $qty,
                        mb_substr((string) ($item['unit'] ?? 'L'), 0, 20) ?: 'L', $price, $total, $meter,
                        $featureId ?: null, mb_substr(trim((string) ($item['reference'] ?? '')), 0, 120),
                        mb_substr(trim((string) ($item['notes'] ?? '')), 0, 500),
                    ]);
                } catch (Throwable) { continue; }
            }
            $sensorIdByOld = [];
            foreach ($sensorRows as $item) {
                if (!is_array($item)) continue;
                try {
                    $input = $item;
                    unset($input['id'], $input['farm_id'], $input['version'], $input['created_at'], $input['updated_at'], $input['last_seen_at'], $input['last_reading_at'], $input['latest'], $input['open_alerts'], $input['feature_name'], $input['health'], $input['health_status']);
                    $oldFeature = (int) ($item['feature_id'] ?? 0);
                    $input['feature_id'] = $oldFeature > 0 ? ($featureIdByOld[$oldFeature] ?? null) : null;
                    $data = $this->sensorInput($input);
                    $newId = $this->insertSensorData($data);
                    $oldId = (int) ($item['id'] ?? 0);
                    if ($oldId > 0) {
                        $sensorIdByOld[$oldId] = $newId;
                    }
                    $seen = trim((string) ($item['last_seen_at'] ?? ''));
                    if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $seen)) {
                        $seenStmt = $this->pdo->prepare("UPDATE `{$this->sensors}` SET last_seen_at = ? WHERE id = ? AND farm_id = ?");
                        $seenStmt->execute([$seen, $newId, $this->farmId]);
                    }
                } catch (Throwable) { continue; }
            }
            foreach ($sensorThresholdRows as $item) {
                if (!is_array($item)) continue;
                $newSensorId = $sensorIdByOld[(int) ($item['sensor_id'] ?? 0)] ?? 0;
                if ($newSensorId <= 0) continue;
                try {
                    $metric = $this->sensorMetricName($item['metric'] ?? null);
                    $low = $this->sensorThresholdLimit($item['low_limit'] ?? null, 'Enter a low limit number.');
                    $high = $this->sensorThresholdLimit($item['high_limit'] ?? null, 'Enter a high limit number.');
                    if ($low === null && $high === null) continue;
                    if ($low !== null && $high !== null && $low > $high) continue;
                    $enabled = !empty($item['enabled']) ? 1 : 0;
                    $stmt = $this->pdo->prepare(
                        "INSERT INTO `{$this->sensorThresholds}` (farm_id, sensor_id, metric, low_limit, high_limit, enabled) VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE low_limit = VALUES(low_limit), high_limit = VALUES(high_limit), enabled = VALUES(enabled)"
                    );
                    $stmt->execute([$this->farmId, $newSensorId, $metric, $low, $high, $enabled]);
                } catch (Throwable) { continue; }
            }
            $sensorReadingIdByOld = [];
            foreach ($sensorReadingRows as $item) {
                if (!is_array($item)) continue;
                $newSensorId = $sensorIdByOld[(int) ($item['sensor_id'] ?? 0)] ?? 0;
                if ($newSensorId <= 0) continue;
                try {
                    $data = $this->sensorReadingInput($item);
                    $newReadingId = $this->insertSensorReading($newSensorId, $data);
                    $oldReadingId = (int) ($item['id'] ?? 0);
                    if ($oldReadingId > 0) {
                        $sensorReadingIdByOld[$oldReadingId] = $newReadingId;
                    }
                } catch (Throwable) { continue; }
            }
            foreach ($sensorAlertRows as $item) {
                if (!is_array($item)) continue;
                $newSensorId = $sensorIdByOld[(int) ($item['sensor_id'] ?? 0)] ?? 0;
                if ($newSensorId <= 0) continue;
                try {
                    $metric = $this->sensorMetricName($item['metric'] ?? null);
                    $level = in_array((string) ($item['level'] ?? ''), ['low', 'high'], true) ? (string) $item['level'] : 'low';
                    $status = in_array((string) ($item['status'] ?? ''), ['open', 'resolved'], true) ? (string) $item['status'] : 'open';
                    $value = is_numeric($item['value'] ?? null) ? (float) $item['value'] : 0.0;
                    $thresholdValue = is_numeric($item['threshold_value'] ?? null) ? (float) $item['threshold_value'] : 0.0;
                    $triggeredAt = $this->sensorTimestamp($item['triggered_at'] ?? null, false, 'Use a valid alert time.');
                    $resolvedAt = null;
                    if ($status === 'resolved' && !empty($item['resolved_at'])) {
                        $resolvedAt = $this->sensorTimestamp($item['resolved_at'], false, 'Use a valid alert time.');
                    }
                    $oldReading = (int) ($item['reading_id'] ?? 0);
                    $newReadingId = $oldReading > 0 ? ($sensorReadingIdByOld[$oldReading] ?? null) : null;
                    $acknowledgedAt = !empty($item['acknowledged_at'])
                        ? $this->sensorTimestamp($item['acknowledged_at'], false, 'Use a valid alert time.') : null;
                    $acknowledgedBy = mb_substr(trim((string) ($item['acknowledged_by'] ?? '')), 0, 120);
                    $snoozedUntil = !empty($item['snoozed_until']) && $status === 'open'
                        ? $this->sensorTimestamp($item['snoozed_until'], false, 'Use a valid alert time.') : null;
                    $note = mb_substr(trim((string) ($item['note'] ?? '')), 0, 240);
                    $message = mb_substr(trim((string) ($item['message'] ?? '')), 0, 300);
                    $stmt = $this->pdo->prepare(
                        "INSERT INTO `{$this->sensorAlerts}` (farm_id, sensor_id, metric, reading_id, level, value, threshold_value, status, message, triggered_at, resolved_at, acknowledged_at, acknowledged_by, snoozed_until, note) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
                    );
                    $stmt->execute([
                        $this->farmId, $newSensorId, $metric, $newReadingId, $level, $value, $thresholdValue, $status, $message, $triggeredAt, $resolvedAt,
                        $acknowledgedAt, $acknowledgedBy, $snoozedUntil, $note,
                    ]);
                } catch (Throwable) { continue; }
            }
            $rainCount = 0;
            foreach ($rainfall as $rain) {
                if (!is_array($rain)) {
                    continue;
                }
                $areaId = null;
                if (!empty($rain['area_id']) && isset($featureIdByOld[(int) $rain['area_id']])) {
                    $areaId = $featureIdByOld[(int) $rain['area_id']];
                } elseif (!empty($rain['area_id']) && isset($oldIdToName[(int) $rain['area_id']])) {
                    $areaId = $areaByName[mb_strtolower($oldIdToName[(int) $rain['area_id']])] ?? null;
                }
                try {
                    $this->createRainfall([
                        'rain_date' => $rain['rain_date'] ?? '',
                        'amount_mm' => $rain['amount_mm'] ?? 0,
                        'area_id' => $areaId,
                        'note' => $rain['note'] ?? '',
                    ]);
                    $rainCount += 1;
                } catch (Throwable) {
                    continue;
                }
            }
            $mapArea = static function ($oldId) use ($featureIdByOld, $oldIdToName, $areaByName): ?int {
                if ($oldId === null || $oldId === '' || !is_numeric($oldId)) {
                    return null;
                }
                $oldId = (int) $oldId;
                if (isset($featureIdByOld[$oldId])) {
                    return $featureIdByOld[$oldId];
                }
                if (isset($oldIdToName[$oldId])) {
                    return $areaByName[mb_strtolower($oldIdToName[$oldId])] ?? null;
                }
                return null;
            };
            $plantingCount = 0;
            foreach ($plantings as $planting) {
                if (!is_array($planting)) {
                    continue;
                }
                $featureId = $mapArea($planting['feature_id'] ?? null);
                if ($featureId === null) {
                    continue;
                }
                try {
                    $created = $this->createGardenPlanting([
                        'feature_id' => $featureId,
                        'crop_type' => $planting['crop_type'] ?? '',
                        'variety' => $planting['variety'] ?? '',
                        'quantity' => $planting['quantity'] ?? null,
                        'planted_on' => $planting['planted_on'] ?? null,
                        'expected_harvest_on' => $planting['expected_harvest_on'] ?? null,
                        'harvested_on' => $planting['harvested_on'] ?? null,
                        'status' => $planting['status'] ?? 'planted',
                        'spacing_cm' => $planting['spacing_cm'] ?? null,
                        'harvest_interval_days' => $planting['harvest_interval_days'] ?? null,
                        'notes' => $planting['notes'] ?? '',
                    ]);
                    $plantingIdByOld[(int) ($planting['id'] ?? 0)] = (int) ($created['id'] ?? 0);
                    $plantingCount += 1;
                } catch (Throwable) {
                    continue;
                }
            }
            $harvestCount = 0;
            foreach ($gardenHarvests as $harvest) {
                if (!is_array($harvest)) {
                    continue;
                }
                $newPlantingId = $plantingIdByOld[(int) ($harvest['planting_id'] ?? 0)] ?? 0;
                if ($newPlantingId <= 0) {
                    continue;
                }
                try {
                    $this->createGardenHarvest([
                        'planting_id' => $newPlantingId,
                        'harvested_on' => $harvest['harvested_on'] ?? null,
                        'quantity' => $harvest['quantity'] ?? null,
                        'weight_kg' => $harvest['weight_kg'] ?? null,
                        'notes' => $harvest['notes'] ?? '',
                    ]);
                    $harvestCount += 1;
                } catch (Throwable) {
                    continue;
                }
            }
            $zoneCount = 0;
            foreach ($irrigationZones as $zone) {
                if (!is_array($zone)) {
                    continue;
                }
                try {
                    $this->createIrrigationZone([
                        'name' => $zone['name'] ?? '',
                        'feature_id' => $mapArea($zone['feature_id'] ?? null),
                        'water_asset_id' => $mapArea($zone['water_asset_id'] ?? null),
                        'irrigation_type' => $zone['irrigation_type'] ?? '',
                        'emitter_rate_lph' => $zone['emitter_rate_lph'] ?? null,
                        'run_minutes' => $zone['run_minutes'] ?? null,
                        'interval_days' => $zone['interval_days'] ?? null,
                        'start_time' => $zone['start_time'] ?? '',
                        'active' => $zone['active'] ?? true,
                        'last_run_on' => $zone['last_run_on'] ?? null,
                        'notes' => $zone['notes'] ?? '',
                    ]);
                    $zoneCount += 1;
                } catch (Throwable) {
                    continue;
                }
            }
            $plantGroupCount = 0;
            foreach ($plantGroups as $plantGroup) {
                if (!is_array($plantGroup)) {
                    continue;
                }
                try {
                    $this->createPlantGroup($plantGroup);
                    $plantGroupCount += 1;
                } catch (Throwable) {
                    continue;
                }
            }
            $plantTypeCount = 0;
            foreach ($plantTypes as $plantType) {
                if (!is_array($plantType)) {
                    continue;
                }
                try {
                    $this->createPlantType($plantType);
                    $plantTypeCount += 1;
                } catch (Throwable) {
                    continue;
                }
            }
            $movementCount = 0;
            foreach ($movements as $move) {
                if (!is_array($move)) {
                    continue;
                }
                $newAnimalId = null;
                if (isset($move['animal_id']) && isset($animalIdByOld[(int) $move['animal_id']])) {
                    $newAnimalId = $animalIdByOld[(int) $move['animal_id']];
                }
                if ($newAnimalId === null) {
                    $newAnimalId = $animalByEid[mb_strtolower((string) ($move['animal_eid'] ?? ''))] ?? null;
                }
                if ($newAnimalId === null) {
                    continue;
                }
                $fromId = null;
                if (isset($move['from_area_id']) && isset($featureIdByOld[(int) $move['from_area_id']])) {
                    $fromId = $featureIdByOld[(int) $move['from_area_id']];
                } elseif (trim((string) ($move['from_area_name'] ?? '')) !== '') {
                    $fromId = $areaByName[mb_strtolower((string) $move['from_area_name'])] ?? null;
                }
                $toId = null;
                if (isset($move['to_area_id']) && isset($featureIdByOld[(int) $move['to_area_id']])) {
                    $toId = $featureIdByOld[(int) $move['to_area_id']];
                } elseif (trim((string) ($move['to_area_name'] ?? '')) !== '') {
                    $toId = $areaByName[mb_strtolower((string) $move['to_area_name'])] ?? null;
                }
                $this->insertMovement($newAnimalId, [
                    'move_date' => $move['move_date'] ?? null,
                    'kind' => in_array($move['kind'] ?? '', self::MOVEMENT_KINDS, true) ? $move['kind'] : 'move',
                    'from_area_id' => $fromId,
                    'to_area_id' => $toId,
                    'note' => $move['note'] ?? '',
                    'waybill' => $move['waybill'] ?? '',
                    'truck' => $move['truck'] ?? '',
                    'driver' => $move['driver'] ?? '',
                ]);
                $movementCount += 1;
            }
            $historyCount = $this->importHistoryRows($historyRows, [
                'feature' => $featureIdByOld,
                'animal' => $animalIdByOld,
                'record' => $recordIdByOld,
                'photo' => $photoIdByOld,
                'reminder' => $reminderIdByOld,
                'animal_record' => $animalRecordIdByOld,
            ]);
            $this->log('farm', $this->farmId, 'restore', "Restored a backup: {$featureCount} features, {$animalCount} animals, {$animalRecordCount} animal records, {$reminderCount} reminders, {$ruleCount} rules, {$rainCount} rain records, {$plantingCount} plantings, {$sectionCount} sections, {$soilTestCount} soil tests, {$soilApplicationCount} soil inputs, {$zoneCount} irrigation zones, {$plantTypeCount} plant types, {$plantGroupCount} plant groups, {$movementCount} movements, {$historyCount} history changes.");
            $this->pdo->commit();
            $this->endHistoryBatch();
        } catch (Throwable $error) {
            $this->endHistoryBatch();
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }

        return [
            'features' => $this->features(),
            'animals' => $this->livestock(),
            'records' => $this->records(),
            'reminders' => $this->reminders(),
            'animal_records' => $this->animalRecords(),
            'batch_id' => $batchId,
            'snapshot_id' => $snapshotId,
        ];
    }
    private function historyMappedId(array $maps, string $type, int $id): int
    {
        if ($id <= 0) {
            return 0;
        }
        if ($type === 'farm') {
            return $this->farmId;
        }
        return (int) ($maps[$type][$id] ?? 0);
    }

    private function remapHistoryEntity(mixed $value, string $type, array $maps): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (isset($value['id']) && is_numeric($value['id'])) {
            $value['id'] = $this->historyMappedId($maps, $type, (int) $value['id']);
        }
        foreach (['feature_id' => 'feature', 'area_id' => 'feature', 'from_area_id' => 'feature', 'to_area_id' => 'feature', 'animal_id' => 'animal', 'dam_id' => 'animal', 'sire_id' => 'animal'] as $field => $kind) {
            if (isset($value[$field]) && is_numeric($value[$field])) {
                $value[$field] = $this->historyMappedId($maps, $kind, (int) $value[$field]);
            }
        }
        $entityType = (string) ($value['entity_type'] ?? '');
        if (in_array($entityType, ['feature', 'animal'], true) && isset($value['entity_id']) && is_numeric($value['entity_id'])) {
            $value['entity_id'] = $this->historyMappedId($maps, $entityType, (int) $value['entity_id']);
        }
        return $value;
    }

    private function remapHistoryDetails(mixed $raw, string $entityType, string $action, array $maps): ?string
    {
        if (is_array($raw)) {
            $raw = json_encode($raw, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return $raw;
        }
        $beforeType = $entityType === 'animal' && in_array($action, ['record', 'record-update'], true)
            ? 'animal_record' : $entityType;
        if (is_array($decoded['before'] ?? null)) {
            $decoded['before'] = $this->remapHistoryEntity($decoded['before'], $beforeType, $maps);
        }
        if (is_array($decoded['record'] ?? null)) {
            $decoded['record'] = $this->remapHistoryEntity($decoded['record'], 'animal_record', $maps);
        }
        foreach (['feature_ids' => 'feature', 'animal_ids' => 'animal', 'record_ids' => 'record', 'animal_record_ids' => 'animal_record', 'reminder_ids' => 'reminder'] as $key => $kind) {
            if (!is_array($decoded[$key] ?? null)) {
                continue;
            }
            $decoded[$key] = array_values(array_map(
                fn ($id): int => $this->historyMappedId($maps, $kind, (int) $id),
                $decoded[$key]
            ));
        }
        $encoded = json_encode($decoded, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return is_string($encoded) ? $encoded : null;
    }

    private function importHistoryRows(array $rows, array $maps): int
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$this->history}` (farm_id, entity_type, entity_id, action, summary, details, actor, target_type, target_id, batch_id, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $count = 0;
        $now = date('Y-m-d H:i:s');
        $allowed = ['feature', 'animal', 'farm', 'record', 'reminder', 'photo'];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $type = (string) ($row['entity_type'] ?? '');
            if (!in_array($type, $allowed, true)) {
                continue;
            }
            $action = trim((string) ($row['action'] ?? ''));
            $summary = trim((string) ($row['summary'] ?? ''));
            if ($action === '' || $summary === '') {
                continue;
            }
            $oldId = (int) ($row['entity_id'] ?? 0);
            $entityId = $type === 'farm' ? $this->farmId : $this->historyMappedId($maps, $type, $oldId);
            $targetType = (string) ($row['target_type'] ?? '');
            if (!in_array($targetType, ['feature', 'animal'], true)) {
                $targetType = '';
            }
            $targetId = $targetType === ''
                ? 0
                : $this->historyMappedId($maps, $targetType, (int) ($row['target_id'] ?? 0));
            if ($targetType !== '' && $targetId <= 0) {
                $targetType = '';
                $targetId = 0;
            }
            $details = $this->remapHistoryDetails($row['details'] ?? null, $type, $action, $maps);
            $batch = (string) ($row['batch_id'] ?? '');
            if (!preg_match('/^[A-Za-z0-9_.:-]{1,40}$/', $batch)) {
                $batch = '';
            }
            $createdAt = (string) ($row['created_at'] ?? '');
            if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $createdAt)) {
                $createdAt = $now;
            }
            $stmt->execute([
                $this->farmId,
                $type,
                $entityId,
                mb_substr($action, 0, 24),
                mb_substr($summary, 0, 240),
                $details === null ? null : mb_substr($details, 0, 60000),
                mb_substr((string) ($row['actor'] ?? ''), 0, 120),
                $targetType,
                $targetId,
                $batch,
                $createdAt,
            ]);
            $count += 1;
        }
        return $count;
    }

    /* ------------------------- backup safety and updates ------------------- */

    /* ------------------------------- weather -------------------------------- */

    private function configWeatherKey(): string
    {
        $weather = $this->settings['weather'] ?? [];
        return is_array($weather) ? trim((string) ($weather['openweather_api_key'] ?? '')) : '';
    }

    private function weatherKeySecret(): string
    {
        $weather = is_array($this->settings['weather'] ?? null) ? $this->settings['weather'] : [];
        $secret = trim((string) ($weather['key_secret'] ?? ''));
        if ($secret === '') {
            $auth = is_array($this->settings['auth'] ?? null) ? $this->settings['auth'] : [];
            $secret = trim((string) ($auth['share_secret'] ?? ''));
        }
        if ($secret === '') {
            $secret = $this->backupKey();
        }
        return $secret;
    }

    /** Seal text with AES-256-GCM in the same FARMENC1 envelope as backups. */
    private function encryptEnvelope(string $plain, string $secret, string $error): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', hash('sha256', $secret, true), OPENSSL_RAW_DATA, $iv, $tag);
        if ($cipher === false) {
            throw new RuntimeException($error);
        }
        return 'FARMENC1:' . base64_encode($iv . $tag . $cipher);
    }

    private function decryptEnvelope(string $raw, string $secret): ?string
    {
        $binary = base64_decode(substr($raw, 9), true);
        if ($binary === false || strlen($binary) < 29) {
            return null;
        }
        $plain = openssl_decrypt(substr($binary, 28), 'aes-256-gcm', hash('sha256', $secret, true), OPENSSL_RAW_DATA, substr($binary, 0, 12), substr($binary, 12, 16));
        return $plain === false ? null : $plain;
    }

    private function encryptWeatherKey(string $key): string
    {
        $secret = $this->weatherKeySecret();
        return $secret === '' ? $key : $this->encryptEnvelope($key, $secret, 'Could not encrypt the weather key.');
    }

    private function decryptWeatherKey(string $raw): string
    {
        $secret = $this->weatherKeySecret();
        return $secret === '' ? '' : ($this->decryptEnvelope($raw, $secret) ?? '');
    }

    private function savedWeatherKey(): string
    {
        $raw = trim((string) ($this->metaGet('openweather_api_key') ?? ''));
        if (str_starts_with($raw, 'FARMENC1:')) {
            return $this->decryptWeatherKey($raw);
        }
        return $raw;
    }

    private function weatherCacheSeconds(): int
    {
        $weather = is_array($this->settings['weather'] ?? null) ? $this->settings['weather'] : [];
        $value = array_key_exists('cache_seconds', $weather) ? (int) $weather['cache_seconds'] : 600;
        return max(0, min(86400, $value));
    }

    private function weatherStaleSeconds(): int
    {
        $weather = is_array($this->settings['weather'] ?? null) ? $this->settings['weather'] : [];
        $value = array_key_exists('stale_seconds', $weather) ? (int) $weather['stale_seconds'] : 86400;
        return max(0, min(604800, $value));
    }

    private function weatherProvider(): string
    {
        $saved = strtolower(trim((string) ($this->metaGet('weather_provider') ?? '')));
        if (in_array($saved, ['forecast', 'onecall'], true)) {
            return $saved;
        }
        $weather = is_array($this->settings['weather'] ?? null) ? $this->settings['weather'] : [];
        $value = strtolower(trim((string) ($weather['provider'] ?? 'forecast')));
        return in_array($value, ['forecast', 'onecall'], true) ? $value : 'forecast';
    }

    /** Limit provider calls for the site and one action. A value of 0 turns it off. */
    private function weatherRateLimit(string $action): void
    {
        $weather = is_array($this->settings['weather'] ?? null) ? $this->settings['weather'] : [];
        $max = array_key_exists('request_limit', $weather) ? (int) $weather['request_limit'] : 10;
        if ($max <= 0) {
            return;
        }
        $now = time();
        $key = 'weather_rate:' . $action;
        $raw = json_decode((string) ($this->metaGet($key) ?? '[]'), true);
        $hits = [];
        foreach (is_array($raw) ? $raw : [] as $hit) {
            if (is_int($hit) && $hit > $now - 60) {
                $hits[] = $hit;
            }
        }
        if (count($hits) >= $max) {
            $wait = max(1, min($hits) + 60 - $now);
            throw new FarmStoreError(
                429,
                'Too many weather requests. Try again in ' . $wait . ' seconds.',
                'weather_rate_limited',
                ['retry_after' => $wait]
            );
        }
        $hits[] = $now;
        $this->metaSet($key, (string) json_encode($hits));
    }

    private function weatherCacheKey(float $lat, float $lng): string
    {
        return 'weather_cache:' . $this->weatherProvider() . ':' . sprintf('%.3f,%.3f', $lat, $lng);
    }

    /** Saved forecast and its fetch time for one position, or [null, 0]. */
    private function weatherSavedForecast(float $lat, float $lng): array
    {
        $cached = json_decode((string) ($this->metaGet($this->weatherCacheKey($lat, $lng)) ?? ''), true);
        $forecast = is_array($cached['forecast'] ?? null) ? $cached['forecast'] : null;
        return [$forecast, (int) ($cached['fetched_at'] ?? 0)];
    }

    /** Remove all saved forecasts after a key or forecast source change. */
    private function clearWeatherCache(): void
    {
        $this->pdo->exec("DELETE FROM `{$this->meta}` WHERE LEFT(name, 14) = 'weather_cache:'");
    }

    /** Saved weather location for this farm, or null to use the farm centre. */
    public function weatherLocation(): ?array
    {
        $raw = json_decode((string) ($this->metaGet('weather_location:' . $this->farmId) ?? ''), true);
        if (!is_array($raw) || !isset($raw['lat'], $raw['lng'])
            || !is_numeric($raw['lat']) || !is_numeric($raw['lng'])) {
            return null;
        }
        return [
            'label' => (string) ($raw['label'] ?? ''),
            'lat' => round((float) $raw['lat'], 5),
            'lng' => round((float) $raw['lng'], 5),
        ];
    }

    /** Find up to 5 weather locations for a town, postcode or lat,lng pair. */
    public function searchWeatherLocations(string $query): array
    {
        $query = trim($query);
        if ($query === '') {
            throw new FarmStoreError(400, 'Enter a town, postcode or lat,lng coordinates.');
        }
        if (preg_match('/^\s*(-?\d{1,2}(?:\.\d+)?)\s*,\s*(-?\d{1,3}(?:\.\d+)?)\s*$/', $query, $match)) {
            return ['matches' => [self::weatherLocationMatch(
                sprintf('%.4f, %.4f', (float) $match[1], (float) $match[2]),
                (float) $match[1],
                (float) $match[2],
            )]];
        }
        if (mb_strlen($query) < 2 || mb_strlen($query) > 120) {
            throw new FarmStoreError(400, 'Enter a town, postcode or lat,lng coordinates.');
        }
        $key = $this->weatherKey();
        if ($key === '') {
            throw new FarmStoreError(400, 'Add an OpenWeatherMap API key before searching for a town.');
        }
        $this->weatherRateLimit('search');
        $results = $this->fetchWeatherUrl('/geo/1.0/direct', ['q' => $query, 'limit' => 5], $key);
        $matches = [];
        foreach (is_array($results) ? $results : [] as $place) {
            if (!is_array($place) || !isset($place['lat'], $place['lon'])) {
                continue;
            }
            $label = implode(', ', array_values(array_filter([
                trim((string) ($place['name'] ?? '')),
                trim((string) ($place['state'] ?? '')),
                trim((string) ($place['country'] ?? '')),
            ], static fn (string $part): bool => $part !== '')));
            if ($label === '') {
                continue;
            }
            try {
                $matches[] = self::weatherLocationMatch($label, (float) $place['lat'], (float) $place['lon']);
            } catch (FarmStoreError) {
                continue;
            }
        }
        if (!$matches) {
            throw new FarmStoreError(400, 'Town not found. Check the spelling or enter lat,lng coordinates.');
        }
        return ['matches' => $matches];
    }

    private static function weatherLocationMatch(string $label, float $lat, float $lng): array
    {
        if (!is_finite($lat) || !is_finite($lng) || abs($lat) > 90 || abs($lng) > 180) {
            throw new FarmStoreError(400, 'Enter a valid latitude and longitude.');
        }
        return ['label' => $label, 'lat' => round($lat, 5), 'lng' => round($lng, 5)];
    }

    /** Save a town, postcode or lat,lng pair for the weather forecast. */
    public function setWeatherLocation(string $query = '', ?float $lat = null, ?float $lng = null): array
    {
        $metaKey = 'weather_location:' . $this->farmId;
        $query = trim($query);
        if ($query === '' && $lat === null && $lng === null) {
            $this->metaDelete($metaKey);
            return $this->weatherSettings();
        }
        if (($lat === null) !== ($lng === null)) {
            throw new FarmStoreError(400, 'Enter both latitude and longitude.');
        }
        if ($lat !== null && $lng !== null) {
            $match = self::weatherLocationMatch($query !== '' ? mb_substr($query, 0, 120) : sprintf('%.4f, %.4f', $lat, $lng), $lat, $lng);
        } else {
            $match = $this->searchWeatherLocations($query)['matches'][0];
        }
        $this->metaSet($metaKey, json_encode($match, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return $this->weatherSettings();
    }

    public function weatherSettings(): array
    {
        $saved = $this->savedWeatherKey();
        $config = $this->configWeatherKey();
        return [
            'configured' => $saved !== '' || $config !== '',
            'source' => $saved !== '' ? 'saved' : ($config !== '' ? 'config' : ''),
            'provider' => 'OpenWeatherMap',
            'mode' => $this->weatherProvider(),
            'location' => $this->weatherLocation(),
            'last_test' => $this->weatherKeyTest(),
        ];
    }

    /** Last key test result: ok, message and time in UTC. */
    private function weatherKeyTest(): ?array
    {
        $raw = json_decode((string) ($this->metaGet('weather_key_test') ?? ''), true);
        if (!is_array($raw) || !isset($raw['at'])) {
            return null;
        }
        return [
            'ok' => !empty($raw['ok']),
            'message' => (string) ($raw['message'] ?? ''),
            'at' => (string) $raw['at'],
        ];
    }

    /** Save the result of the last weather key test for the Settings page. */
    public function recordWeatherKeyTest(bool $ok, string $message): void
    {
        $this->metaSet('weather_key_test', json_encode([
            'ok' => $ok,
            'message' => mb_substr(trim($message), 0, 240),
            'at' => gmdate('c'),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    private function weatherKey(): string
    {
        $saved = $this->savedWeatherKey();
        return $saved !== '' ? $saved : $this->configWeatherKey();
    }

    /** Forecast position: saved weather location first, then the farm centre. */
    private function weatherCoordinates(): array
    {
        $location = $this->weatherLocation();
        if ($location !== null) {
            return [$location['lat'], $location['lng']];
        }
        $center = $this->farmCenter();
        if ($center === null) {
            throw new FarmStoreError(400, 'Set a weather location or draw an area first.');
        }
        return $center;
    }

    /** Check a pasted or saved OpenWeatherMap key without saving it. */
    public function testWeatherKey(string $key = ''): array
    {
        $key = trim($key);
        if ($key === '') {
            $key = $this->weatherKey();
        }
        if ($key === '') {
            throw new FarmStoreError(400, 'Paste or save an OpenWeatherMap API key first.');
        }
        if (!preg_match('/^[A-Za-z0-9_-]{8,100}$/', $key)) {
            throw new FarmStoreError(400, 'Paste a valid OpenWeatherMap API key.');
        }
        $this->weatherRateLimit('test');
        return $this->probeWeatherKey($key);
    }

    /** Call the current weather endpoint and, in One Call mode, the One Call endpoint too. */
    private function probeWeatherKey(string $key): array
    {
        [$lat, $lng] = $this->weatherCoordinates();
        $current = self::normalizeOpenWeatherCurrent($this->fetchWeatherJson('/data/2.5/weather', $lat, $lng, $key));
        if ($this->weatherProvider() === 'onecall') {
            $this->fetchWeatherUrl('/data/3.0/onecall', [
                'lat' => $lat, 'lon' => $lng, 'units' => 'metric', 'exclude' => 'minutely',
            ], $key, true);
        }
        $place = trim((string) ($current['name'] ?? ''));
        return [
            'ok' => true,
            'place' => $place,
            'message' => $place !== '' ? "OpenWeatherMap accepted the key for {$place}." : 'OpenWeatherMap accepted the key.',
        ];
    }

    /** Save or clear the OpenWeatherMap API key. The key is never sent back to the browser. */
    public function setWeatherApiKey(string $key): array
    {
        $key = trim($key);
        $metaKey = 'openweather_api_key';
        if ($key === '') {
            $this->metaDelete($metaKey);
            $this->clearWeatherCache();
            return $this->weatherSettings();
        }
        if (!preg_match('/^[A-Za-z0-9_-]{8,100}$/', $key)) {
            throw new FarmStoreError(400, 'Paste a valid OpenWeatherMap API key.');
        }
        $this->metaSet($metaKey, $this->encryptWeatherKey($key));
        $this->clearWeatherCache();
        $settings = $this->weatherSettings();
        if ($this->weatherProvider() === 'onecall') {
            try {
                $this->probeWeatherKey($key);
            } catch (FarmStoreError $error) {
                if (str_contains($error->getMessage(), 'rejected the API key')) {
                    $settings['warning'] = $error->getMessage();
                }
            }
        }
        return $settings;
    }

    /** Save the forecast source for the site. */
    public function setWeatherProvider(string $provider): array
    {
        $provider = strtolower(trim($provider));
        if (!in_array($provider, ['forecast', 'onecall'], true)) {
            throw new FarmStoreError(400, 'Choose 5-day forecast or One Call 3.0.');
        }
        $this->metaSet('weather_provider', $provider);
        $this->clearWeatherCache();
        return $this->weatherSettings();
    }

    /** Centre point of the farm areas, used when the request has no position. */
    private function farmCenter(): ?array
    {
        $lats = [];
        $lngs = [];
        foreach ($this->features() as $feature) {
            foreach (($feature['points'] ?? []) as $point) {
                if (!is_array($point) || count($point) < 2) {
                    continue;
                }
                $lats[] = (float) $point[0];
                $lngs[] = (float) $point[1];
            }
        }
        if (!$lats) {
            return null;
        }
        return [
            round((min($lats) + max($lats)) / 2, 5),
            round((min($lngs) + max($lngs)) / 2, 5),
        ];
    }

    public function weatherForecast(?float $lat = null, ?float $lng = null, bool $force = false): array
    {
        $key = $this->weatherKey();
        if ($key === '') {
            throw new FarmStoreError(400, 'Add an OpenWeatherMap API key in Settings > Weather API key first.');
        }
        if ($lat === null || $lng === null) {
            [$lat, $lng] = $this->weatherCoordinates();
        }
        if (!is_finite($lat) || !is_finite($lng) || abs($lat) > 90 || abs($lng) > 180) {
            throw new FarmStoreError(400, 'Enter a valid latitude and longitude.');
        }
        if ($force) {
            $this->weatherRateLimit('refresh');
        }
        $cacheKey = $this->weatherCacheKey($lat, $lng);
        [$cachedForecast, $cachedAt] = $this->weatherSavedForecast($lat, $lng);
        if (!$force && $cachedForecast && $cachedAt > 0 && $cachedAt + $this->weatherCacheSeconds() > time()) {
            return $this->withWeatherPlace(array_merge($cachedForecast, ['cached' => true, 'stale' => false]));
        }
        try {
            $forecast = $this->fetchWeatherForecast($lat, $lng, $key);
        } catch (FarmStoreError $error) {
            if ($cachedForecast && $cachedAt > 0 && $cachedAt + $this->weatherStaleSeconds() > time()) {
                return $this->withWeatherPlace(array_merge($cachedForecast, [
                    'cached' => true,
                    'stale' => true,
                    'warning' => $error->getMessage() . ' Showing the last saved forecast.',
                ]));
            }
            throw $error;
        }
        $this->metaSet($cacheKey, json_encode([
            'fetched_at' => time(),
            'forecast' => $forecast,
        ], JSON_UNESCAPED_SLASHES));
        return $this->withWeatherPlace(array_merge($forecast, ['cached' => false, 'stale' => false]));
    }

    /** Add the current farm place label to One Call data without storing it in the shared cache. */
    private function withWeatherPlace(array $forecast): array
    {
        if ((string) ($forecast['current']['name'] ?? '') !== '') {
            return $forecast;
        }
        $location = $this->weatherLocation();
        $name = $location === null ? '' : trim(explode(',', (string) $location['label'])[0]);
        if ($name !== '') {
            $forecast['current']['name'] = $name;
        }
        return $forecast;
    }

    private function weatherBaseUrl(): string
    {
        $weather = $this->settings['weather'] ?? [];
        $base = is_array($weather) ? trim((string) ($weather['base_url'] ?? '')) : '';
        return $base === '' ? 'https://api.openweathermap.org' : $base;
    }

    private function fetchWeatherUrl(string $path, array $query, string $key, bool $oneCall = false): array
    {
        $url = rtrim($this->weatherBaseUrl(), '/') . $path . '?' . http_build_query(array_merge($query, ['appid' => $key]));
        $context = stream_context_create(['http' => ['timeout' => 10, 'ignore_errors' => true]]);
        $raw = @file_get_contents($url, false, $context);
        $status = 0;
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $match)) {
                $status = (int) $match[1];
                break;
            }
        }
        if ($raw === false || trim($raw) === '') {
            throw new FarmStoreError(502, 'Could not reach OpenWeatherMap. Check the internet connection and try again.');
        }
        if ($status === 401 || $status === 403) {
            if ($oneCall) {
                throw new FarmStoreError(502, 'OpenWeatherMap rejected the API key for One Call 3.0. A 5-day key cannot call One Call 3.0. Check the key in Settings > Weather API key, or switch the forecast source to 5-day forecast.');
            }
            throw new FarmStoreError(502, 'OpenWeatherMap rejected the API key. Check the key in Settings > Weather API key.');
        }
        if ($status === 429) {
            throw new FarmStoreError(502, 'OpenWeatherMap rate limit reached. Try again in a few minutes.');
        }
        $data = json_decode($raw, true);
        if ($status >= 400 || !is_array($data)) {
            throw new FarmStoreError(502, 'OpenWeatherMap did not answer. Check the API key and internet connection.');
        }
        return $data;
    }

    private function fetchWeatherJson(string $path, float $lat, float $lng, string $key): array
    {
        return $this->fetchWeatherUrl($path, ['lat' => $lat, 'lon' => $lng, 'units' => 'metric'], $key);
    }

    private function fetchWeatherForecast(float $lat, float $lng, string $key): array
    {
        if ($this->weatherProvider() === 'onecall') {
            $data = $this->fetchWeatherUrl('/data/3.0/onecall', [
                'lat' => $lat, 'lon' => $lng, 'units' => 'metric', 'exclude' => 'minutely',
            ], $key, true);
            $forecast = self::normalizeOpenWeatherOneCall($data, $lat, $lng);
            $forecast['current'] = self::normalizeOneCallCurrent($data);
            return $forecast;
        }
        $data = $this->fetchWeatherJson('/data/2.5/forecast', $lat, $lng, $key);
        if (!is_array($data['list'] ?? null)) {
            throw new FarmStoreError(502, 'OpenWeatherMap did not answer. Check the API key and internet connection.');
        }
        $forecast = self::normalizeOpenWeather($data, $lat, $lng);
        $forecast['current'] = self::normalizeForecastCurrent($data);
        return $forecast;
    }

    /** Build current conditions from the first 3-hour forecast row and the city data. */
    private static function normalizeForecastCurrent(array $data): array
    {
        $first = is_array($data['list'][0] ?? null) ? $data['list'][0] : [];
        $city = is_array($data['city'] ?? null) ? $data['city'] : [];
        return self::normalizeOpenWeatherCurrent([
            'dt' => $first['dt'] ?? null,
            'name' => (string) ($city['name'] ?? ''),
            'main' => $first['main'] ?? [],
            'weather' => $first['weather'] ?? [],
            'wind' => $first['wind'] ?? [],
            'rain' => $first['rain'] ?? [],
            'clouds' => $first['clouds'] ?? [],
            'visibility' => $first['visibility'] ?? null,
            'sys' => ['sunrise' => $city['sunrise'] ?? null, 'sunset' => $city['sunset'] ?? null],
        ]);
    }

    /** Turn the One Call current block into the same shape as the 5-day current weather. */
    private static function normalizeOneCallCurrent(array $data): ?array
    {
        $current = $data['current'] ?? null;
        if (!is_array($current)) {
            return null;
        }
        return self::normalizeOpenWeatherCurrent([
            'dt' => $current['dt'] ?? null,
            'name' => '',
            'main' => [
                'temp' => $current['temp'] ?? null,
                'feels_like' => $current['feels_like'] ?? null,
                'humidity' => $current['humidity'] ?? null,
                'pressure' => $current['pressure'] ?? null,
            ],
            'weather' => $current['weather'] ?? [],
            'wind' => $current['wind'] ?? [],
            'rain' => $current['rain'] ?? [],
            'clouds' => $current['clouds'] ?? [],
            'visibility' => $current['visibility'] ?? null,
            'sys' => ['sunrise' => $current['sunrise'] ?? null, 'sunset' => $current['sunset'] ?? null],
        ]);
    }

    /** Turn an OpenWeatherMap current weather response into display values. */
    public static function normalizeOpenWeatherCurrent(array $data): array
    {
        $main = is_array($data['main'] ?? null) ? $data['main'] : [];
        $weather = is_array($data['weather'][0] ?? null) ? $data['weather'][0] : [];
        $wind = is_array($data['wind'] ?? null) ? $data['wind'] : [];
        $rain = is_array($data['rain'] ?? null) ? $data['rain'] : [];
        $clouds = is_array($data['clouds'] ?? null) ? $data['clouds'] : [];
        $sys = is_array($data['sys'] ?? null) ? $data['sys'] : [];
        $windSpeed = round((float) ($wind['speed'] ?? 0), 1);
        $gust = round((float) ($wind['gust'] ?? 0), 1);
        return [
            'at' => isset($data['dt']) ? gmdate('c', (int) $data['dt']) : gmdate('c'),
            'name' => (string) ($data['name'] ?? ''),
            'temp_c' => isset($main['temp']) ? round((float) $main['temp'], 1) : null,
            'feels_like_c' => isset($main['feels_like']) ? round((float) $main['feels_like'], 1) : null,
            'description' => (string) ($weather['description'] ?? ''),
            'icon' => (string) ($weather['icon'] ?? ''),
            'humidity' => isset($main['humidity']) ? (int) $main['humidity'] : null,
            'pressure_hpa' => isset($main['pressure']) ? (int) $main['pressure'] : null,
            'wind_kmh' => (int) round($windSpeed * 3.6),
            'gust_kmh' => $gust > 0 ? (int) round($gust * 3.6) : null,
            'clouds' => isset($clouds['all']) ? (int) $clouds['all'] : null,
            'rain_mm' => round((float) ($rain['1h'] ?? $rain['3h'] ?? 0), 1),
            'visibility_km' => isset($data['visibility']) ? round((float) $data['visibility'] / 1000, 1) : null,
            'sunrise' => isset($sys['sunrise']) ? gmdate('c', (int) $sys['sunrise']) : null,
            'sunset' => isset($sys['sunset']) ? gmdate('c', (int) $sys['sunset']) : null,
        ];
    }

    /** Group rain and wind samples by type and local day, and keep the strongest values. */
    private static function weatherAlertGroups(array $samples, int $offset): array
    {
        $groups = [];
        foreach ($samples as $sample) {
            if ($sample['rain'] >= 10 || ($sample['pop'] >= 70 && $sample['rain'] >= 1)) {
                $key = 'rain:' . gmdate('Y-m-d', (int) $sample['at'] + $offset);
                $groups[$key]['type'] = 'rain';
                $groups[$key]['slots'][] = $sample;
            }
            if ($sample['wind'] >= 10 || $sample['gust'] >= 15) {
                $key = 'wind:' . gmdate('Y-m-d', (int) $sample['at'] + $offset);
                $groups[$key]['type'] = 'wind';
                $groups[$key]['slots'][] = $sample;
            }
        }
        $alerts = [];
        foreach ($groups as $group) {
            $slots = $group['slots'];
            usort($slots, static fn (array $a, array $b): int => $a['at'] <=> $b['at']);
            $first = $slots[0];
            $last = $slots[count($slots) - 1];
            $count = count($slots);
            $maxRain = 0.0;
            $maxPop = 0;
            $maxWind = 0.0;
            $maxGust = 0.0;
            foreach ($slots as $slot) {
                $maxRain = max($maxRain, (float) $slot['rain']);
                $maxPop = max($maxPop, (int) $slot['pop']);
                $maxWind = max($maxWind, (float) $slot['wind']);
                $maxGust = max($maxGust, (float) $slot['gust']);
            }
            if ($group['type'] === 'rain') {
                $high = $maxRain >= 25;
                $alerts[] = [
                    'type' => 'rain',
                    'level' => $high ? 'high' : 'watch',
                    'official' => false,
                    'at' => gmdate('c', (int) $first['at']),
                    'until' => gmdate('c', (int) $last['at'] + 10800),
                    'title' => $high ? 'Heavy rain likely' : 'Rain likely',
                    'periods' => $count,
                    'detail' => $count === 1
                        ? 'Rain ' . $maxRain . ' mm, ' . $maxPop . '% chance.'
                        : 'Up to ' . $maxRain . ' mm over ' . $count . ' periods, ' . $maxPop . '% chance.',
                ];
            } else {
                $high = $maxWind >= 15 || $maxGust >= 22;
                $alerts[] = [
                    'type' => 'wind',
                    'level' => $high ? 'high' : 'watch',
                    'official' => false,
                    'at' => gmdate('c', (int) $first['at']),
                    'until' => gmdate('c', (int) $last['at'] + 10800),
                    'title' => $high ? 'Strong wind' : 'Wind watch',
                    'periods' => $count,
                    'detail' => $count === 1
                        ? 'Wind ' . round($maxWind * 3.6) . ' km/h, gust ' . round($maxGust * 3.6) . ' km/h.'
                        : 'Up to ' . round($maxWind * 3.6) . ' km/h with gusts to ' . round($maxGust * 3.6) . ' km/h over ' . $count . ' periods.',
                ];
            }
        }
        return $alerts;
    }

    /** Keep official alerts first, then sort by time, and report the full count. */
    private static function weatherAlertPriority(array $alerts): array
    {
        $total = count($alerts);
        usort($alerts, static function (array $a, array $b): int {
            $official = (empty($a['official']) ? 1 : 0) <=> (empty($b['official']) ? 1 : 0);
            $at = (int) strtotime((string) ($a['at'] ?? '')) <=> (int) strtotime((string) ($b['at'] ?? ''));
            return $official ?: ($at ?: strcmp((string) ($a['type'] ?? ''), (string) ($b['type'] ?? '')));
        });
        return [array_slice($alerts, 0, 8), $total];
    }

    /** Add frost, heat stress and poor spray window advice from forecast samples. */
    private static function weatherFarmAdvisories(array $samples, array $alerts): array
    {
        $advisories = [];
        $cold = [];
        $hot = [];
        foreach ($samples as $sample) {
            if (!is_numeric($sample['temp'] ?? null)) {
                continue;
            }
            $temp = (float) $sample['temp'];
            if ($temp <= 2) {
                $cold[] = $sample;
            }
            if ($temp >= 30) {
                $hot[] = $sample;
            }
        }
        $add = static function (string $type, bool $high, array $slots, string $title, string $detail) use (&$advisories): void {
            $advisories[] = [
                'type' => $type,
                'level' => $high ? 'high' : 'watch',
                'official' => false,
                'at' => gmdate('c', (int) $slots[0]['at']),
                'until' => gmdate('c', (int) $slots[count($slots) - 1]['at'] + 10800),
                'title' => $title,
                'detail' => $detail,
            ];
        };
        if ($cold) {
            $min = min(array_map(static fn (array $slot): float => (float) $slot['temp'], $cold));
            $add('frost', $min <= 0, $cold, 'Frost risk', 'Low of ' . round($min) . ' °C. Protect seedlings and stock.');
        }
        if ($hot) {
            $max = max(array_map(static fn (array $slot): float => (float) $slot['temp'], $hot));
            $add('heat', $max >= 35, $hot, 'Heat stress', 'High of ' . round($max) . ' °C. Give stock shade and water.');
        }
        $slots = [];
        $start = null;
        foreach ($samples as $sample) {
            $start ??= (int) $sample['at'];
            if ((int) $sample['at'] - $start >= 86400) {
                break;
            }
            $slots[] = $sample;
        }
        if ($slots) {
            $end = $start + 86400;
            $good = 0;
            foreach ($slots as $sample) {
                if ((float) $sample['wind'] <= 4.5 && (float) $sample['gust'] <= 8.0
                    && (float) $sample['rain'] < 1.0 && (int) $sample['pop'] < 50) {
                    $good += 1;
                }
            }
            $nearAlert = false;
            foreach ($alerts as $alert) {
                $at = strtotime((string) ($alert['at'] ?? ''));
                if ($at === false) {
                    continue;
                }
                $until = strtotime((string) ($alert['until'] ?? '')) ?: $at;
                if ($at < $end && $until > $start) {
                    $nearAlert = true;
                    break;
                }
            }
            if ($good < 2 && !$nearAlert) {
                $add('spray', false, $slots, 'Poor spray window', 'Fewer than 2 calm 3-hour slots in the next 24 hours.');
            }
        }
        usort($advisories, static fn (array $a, array $b): int => (int) strtotime($a['at']) <=> (int) strtotime($b['at']));
        return $advisories;
    }

    /** Turn an OpenWeatherMap 5-day forecast into items and grouped rain or wind alerts. */
    public static function normalizeOpenWeather(array $data, float $lat, float $lng): array
    {
        $offset = isset($data['city']['timezone']) && is_numeric($data['city']['timezone'])
            ? (int) $data['city']['timezone'] : null;
        $items = [];
        $samples = [];
        foreach (array_slice($data['list'] ?? [], 0, 40) as $entry) {
            if (!is_array($entry) || !isset($entry['dt'])) {
                continue;
            }
            $dt = (int) $entry['dt'];
            $rain = round((float) ($entry['rain']['3h'] ?? 0), 1);
            $wind = round((float) ($entry['wind']['speed'] ?? 0), 1);
            $gust = round((float) ($entry['wind']['gust'] ?? 0), 1);
            $pop = (int) round(100 * max(0, min(1, (float) ($entry['pop'] ?? 0))));
            $description = (string) ($entry['weather'][0]['description'] ?? '');
            $temp = isset($entry['main']['temp']) ? round((float) $entry['main']['temp'], 1) : null;
            $items[] = [
                'at' => gmdate('c', $dt),
                'temp_c' => $temp,
                'description' => $description,
                'icon' => (string) ($entry['weather'][0]['icon'] ?? ''),
                'wind_ms' => $wind,
                'wind_kmh' => round($wind * 3.6, 0),
                'gust_ms' => $gust,
                'gust_kmh' => round($gust * 3.6, 0),
                'rain_mm' => $rain,
                'pop' => $pop,
            ];
            $samples[] = ['at' => $dt, 'temp' => $temp, 'rain' => $rain, 'pop' => $pop, 'wind' => $wind, 'gust' => $gust];
        }
        $alerts = self::weatherAlertGroups($samples, $offset ?? 0);
        $alerts = array_merge($alerts, self::weatherFarmAdvisories($samples, $alerts));
        [$visibleAlerts, $alertTotal] = self::weatherAlertPriority($alerts);
        return [
            'provider' => 'OpenWeatherMap',
            'lat' => $lat,
            'lng' => $lng,
            'updated_at' => gmdate('c'),
            'timezone' => null,
            'timezone_offset' => $offset,
            'items' => $items,
            'alerts' => $visibleAlerts,
            'alert_total' => $alertTotal,
        ];
    }

    /** Turn an OpenWeatherMap One Call response into up to 8 days, 3-hour items and official alerts. */
    public static function normalizeOpenWeatherOneCall(array $data, float $lat, float $lng): array
    {
        $offset = isset($data['timezone_offset']) && is_numeric($data['timezone_offset'])
            ? (int) $data['timezone_offset']
            : null;
        $timezone = trim((string) ($data['timezone'] ?? ''));
        $items = [];
        $samples = [];
        $hourly = is_array($data['hourly'] ?? null) ? $data['hourly'] : [];
        foreach ($hourly as $index => $entry) {
            if ($index % 3 !== 0 || !is_array($entry) || !isset($entry['dt'])) {
                continue;
            }
            $dt = (int) $entry['dt'];
            $window = [];
            foreach ([0, 1, 2] as $step) {
                if (is_array($hourly[$index + $step] ?? null)) {
                    $window[] = $hourly[$index + $step];
                }
            }
            $rain = 0.0;
            $windMax = 0.0;
            $gustMax = 0.0;
            $popMax = 0.0;
            foreach ($window as $hour) {
                $rain += (float) ($hour['rain']['1h'] ?? $hour['rain']['3h'] ?? 0);
                $windMax = max($windMax, (float) ($hour['wind']['speed'] ?? 0));
                $gustMax = max($gustMax, (float) ($hour['wind']['gust'] ?? 0));
                $popMax = max($popMax, (float) ($hour['pop'] ?? 0));
            }
            $rain = round($rain, 1);
            $wind = round($windMax, 1);
            $gust = round($gustMax, 1);
            $pop = (int) round(100 * max(0, min(1, $popMax)));
            $temp = isset($entry['temp']) ? round((float) $entry['temp'], 1) : null;
            $items[] = [
                'at' => gmdate('c', $dt),
                'temp_c' => $temp,
                'description' => (string) ($entry['weather'][0]['description'] ?? ''),
                'icon' => (string) ($entry['weather'][0]['icon'] ?? ''),
                'wind_ms' => $wind,
                'wind_kmh' => round($wind * 3.6, 0),
                'gust_ms' => $gust,
                'gust_kmh' => round($gust * 3.6, 0),
                'rain_mm' => $rain,
                'pop' => $pop,
            ];
            $samples[] = ['at' => $dt, 'temp' => $temp, 'rain' => $rain, 'pop' => $pop, 'wind' => $wind, 'gust' => $gust];
        }
        $days = [];
        foreach (array_slice(is_array($data['daily'] ?? null) ? $data['daily'] : [], 0, 8) as $day) {
            if (!is_array($day) || !isset($day['dt'])) {
                continue;
            }
            $temps = is_array($day['temp'] ?? null) ? $day['temp'] : [];
            if (!isset($temps['max'], $temps['min'])) {
                continue;
            }
            $wind = is_array($day['wind'] ?? null) ? $day['wind'] : [];
            $windSpeed = (float) ($wind['speed'] ?? 0);
            $gustSpeed = (float) ($wind['gust'] ?? 0);
            $rainRaw = $day['rain'] ?? 0;
            $rain = round((float) (is_array($rainRaw) ? ($rainRaw['3h'] ?? $rainRaw['1h'] ?? 0) : $rainRaw), 1);
            $pop = (int) round(100 * max(0, min(1, (float) ($day['pop'] ?? 0))));
            $days[] = [
                'at' => gmdate('c', (int) $day['dt']),
                'high_c' => round((float) $temps['max'], 1),
                'low_c' => round((float) $temps['min'], 1),
                'description' => (string) ($day['weather'][0]['description'] ?? ''),
                'icon' => (string) ($day['weather'][0]['icon'] ?? ''),
                'rain_mm' => $rain,
                'pop' => $pop,
                'wind_kmh' => round($windSpeed * 3.6, 0),
                'gust_kmh' => $gustSpeed > 0 ? round($gustSpeed * 3.6, 0) : null,
            ];
        }
        $alerts = [];
        foreach (array_slice(is_array($data['alerts'] ?? null) ? $data['alerts'] : [], 0, 4) as $alert) {
            if (!is_array($alert) || !isset($alert['start'])) {
                continue;
            }
            $title = trim((string) ($alert['event'] ?? ''));
            if ($title === '') {
                $title = trim((string) ($alert['sender_name'] ?? '')) ?: 'Official weather alert';
            }
            $detail = trim((string) ($alert['description'] ?? ''));
            if ($detail === '') {
                $detail = trim((string) ($alert['sender_name'] ?? '')) ?: 'Official weather alert from OpenWeatherMap.';
            }
            $detail = (string) preg_replace('/\s+/', ' ', $detail);
            if (mb_strlen($detail) > 400) {
                $detail = mb_substr($detail, 0, 397) . '...';
            }
            $alerts[] = [
                'type' => 'official',
                'level' => 'high',
                'official' => true,
                'at' => gmdate('c', (int) $alert['start']),
                'until' => isset($alert['end']) ? gmdate('c', (int) $alert['end']) : null,
                'title' => mb_substr($title, 0, 120),
                'detail' => $detail,
            ];
        }
        $alerts = array_merge($alerts, self::weatherAlertGroups($samples, $offset ?? 0));
        $alerts = array_merge($alerts, self::weatherFarmAdvisories($samples, $alerts));
        [$visibleAlerts, $alertTotal] = self::weatherAlertPriority($alerts);
        return [
            'provider' => 'OpenWeatherMap',
            'lat' => $lat,
            'lng' => $lng,
            'updated_at' => gmdate('c'),
            'timezone' => $timezone !== '' ? mb_substr($timezone, 0, 64) : null,
            'timezone_offset' => $offset,
            'days' => $days,
            'items' => $items,
            'alerts' => $visibleAlerts,
            'alert_total' => $alertTotal,
        ];
    }

    private function backupKey(): string
    {
        $backups = is_array($this->settings['backups'] ?? null) ? $this->settings['backups'] : [];
        return trim((string) ($backups['key'] ?? ''));
    }

    private function encryptBackupPayload(string $payload): string
    {
        return $this->encryptEnvelope($payload, $this->backupKey(), 'Could not encrypt the backup.');
    }

    private function decryptBackupPayload(string $raw): string
    {
        if ($this->backupKey() === '') {
            throw new RuntimeException('This backup is encrypted. Set the backup key first.');
        }
        $binary = base64_decode(substr($raw, 9), true);
        if ($binary === false || strlen($binary) < 29) {
            throw new RuntimeException('The encrypted backup is damaged.');
        }
        $plain = $this->decryptEnvelope($raw, $this->backupKey());
        if ($plain === null) {
            throw new RuntimeException('The backup key is wrong or the file is damaged.');
        }
        return $plain;
    }

    private function writeFileAtomic(string $target, string $content): void
    {
        $temp = $target . '.tmp';
        if (file_put_contents($temp, $content) === false || !rename($temp, $target)) {
            @unlink($temp);
            throw new RuntimeException('Could not write ' . basename($target) . '.');
        }
    }

    /** Check that backup photos carry readable image data. */
    private function validateBackupPhotos(array $payload, bool $remote): int
    {
        $photos = $payload['photos'] ?? [];
        if (!is_array($photos)) {
            throw new FarmStoreError(400, 'The backup photo list is not valid.');
        }
        $checked = 0;
        foreach ($photos as $index => $photo) {
            if (!is_array($photo)) {
                throw new FarmStoreError(400, 'Photo ' . ($index + 1) . ' in the backup is not valid.');
            }
            $dataUrl = (string) ($photo['data_url'] ?? '');
            if (preg_match('#^data:image/(png|jpe?g|webp);base64,([A-Za-z0-9+/=\r\n]+)$#', $dataUrl, $match)) {
                if (strlen($dataUrl) > 3_000_000) {
                    throw new FarmStoreError(400, 'Photo ' . ($index + 1) . ' in the backup is too large.');
                }
                $binary = base64_decode(preg_replace('/\s+/', '', $match[2]), true);
                if ($binary === false || strlen($binary) < 20) {
                    throw new FarmStoreError(400, 'Photo ' . ($index + 1) . ' in the backup has damaged image data.');
                }
                $info = @getimagesizefromstring($binary);
                if (!is_array($info) || ($info[0] ?? 0) < 1 || ($info[1] ?? 0) < 1
                    || $info[0] > 10000 || $info[1] > 10000
                    || !in_array((int) ($info[2] ?? 0), [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP], true)) {
                    throw new FarmStoreError(400, 'Photo ' . ($index + 1) . ' in the backup has damaged image data.');
                }
            } elseif (!$remote && ($full = $this->photoFile($dataUrl)) !== '') {
                if (!is_readable($full) || filesize($full) < 20) {
                    throw new FarmStoreError(400, 'Photo ' . ($index + 1) . ' in the backup file is missing.');
                }
            } else {
                throw new FarmStoreError(400, 'Photo ' . ($index + 1) . ' in the backup has no image data.');
            }
            $checked += 1;
        }
        return $checked;
    }

    /** Validate backup shape, row counts and photo data, and return the preview. */
    private function validateBackupPayload(array $payload, bool $remote): array
    {
        if (($payload['format'] ?? '') !== 'farm-map-backup') {
            throw new FarmStoreError(400, 'The backup file format is not valid.');
        }
        if (!is_array($payload['features'] ?? null) || !is_array($payload['animals'] ?? null)) {
            throw new FarmStoreError(400, 'The backup must contain a features list and an animals list.');
        }
        foreach (['photos', 'records', 'reminders', 'history'] as $key) {
            if (isset($payload[$key]) && !is_array($payload[$key])) {
                throw new FarmStoreError(400, 'The backup ' . $key . ' list is not valid.');
            }
        }
        $this->validateBackupPhotos($payload, $remote);
        return $this->previewBackup($payload);
    }

    /** Read settings for the remote backup copy. */
    private function remoteBackupConfig(): array
    {
        $backups = is_array($this->settings['backups'] ?? null) ? $this->settings['backups'] : [];
        return [trim((string) ($backups['remote_url'] ?? '')), trim((string) ($backups['remote_token'] ?? ''))];
    }

    private function remoteBackupFilename(array $headers, string $fallback): string
    {
        $name = trim((string) ($headers['x-farm-backup-name'] ?? ''));
        $name = basename(str_replace('\\', '/', $name));
        $name = (string) preg_replace('/[^A-Za-z0-9._-]/', '_', $name);
        return $name !== '' && $name !== '.' && $name !== '..' ? $name : $fallback;
    }

    /** Download and decode the newest remote backup copy for this farm. */
    private function fetchRemoteBackup(): array
    {
        [$remoteUrl, $token] = $this->remoteBackupConfig();
        if ($remoteUrl === '') {
            throw new FarmStoreError(400, 'Add a remote backup address in core/config.php first.');
        }
        $headers = [
            'X-Farm-Backup-Request: latest',
            'X-Farm-Backup-Farm: ' . $this->farmId,
        ];
        if ($token !== '') {
            $headers[] = 'Authorization: Bearer ' . $token;
        }
        [$status, $error, $raw, $responseHeaders] = $this->httpRequest('GET', $remoteUrl, null, $headers, 10);
        if ($status < 200 || $status >= 300) {
            $detail = $error !== '' ? $error : 'HTTP ' . $status;
            throw new FarmStoreError(502, 'Could not download the remote backup: ' . $detail);
        }
        if (!is_string($raw) || $raw === '') {
            throw new FarmStoreError(422, 'The remote backup file is empty.');
        }
        $checksum = hash('sha256', $raw);
        $headerChecksum = strtolower(trim((string) ($responseHeaders['x-farm-backup-sha256'] ?? '')));
        if ($headerChecksum !== '' && !hash_equals($headerChecksum, $checksum)) {
            throw new FarmStoreError(422, 'The remote backup checksum does not match.');
        }
        $encrypted = str_starts_with($raw, 'FARMENC1:');
        $plain = $raw;
        if ($encrypted) {
            try {
                $plain = $this->decryptBackupPayload($raw);
            } catch (Throwable $error) {
                throw new FarmStoreError(422, 'The remote backup could not be decrypted: ' . $error->getMessage());
            }
        }
        $payload = json_decode($plain, true);
        if (!is_array($payload)) {
            throw new FarmStoreError(422, 'The remote backup is not valid JSON.');
        }
        $filename = $this->remoteBackupFilename($responseHeaders, 'remote-backup-' . $this->farmId . '.json');
        return [$payload, $filename, $checksum, $encrypted];
    }

    /** Save the result of a remote backup check for the backup safety panel. */
    private function recordRemoteBackupCheck(bool $ok, string $error, string $checksum): void
    {
        $this->metaSet('backup_remote_checked_at:' . $this->farmId, gmdate('c'));
        $this->metaSet('backup_remote_check_ok:' . $this->farmId, $ok ? '1' : '0');
        $this->metaSet('backup_remote_check_error:' . $this->farmId, $ok ? '' : mb_substr($error, 0, 255));
        if ($checksum !== '') {
            $this->metaSet('backup_remote_checksum:' . $this->farmId, $checksum);
        }
    }

    /** Check the newest remote backup without changing live data. */
    public function remoteBackupCheck(): array
    {
        $checkedAt = gmdate('c');
        $filename = '';
        $checksum = '';
        try {
            [$payload, $filename, $checksum, $encrypted] = $this->fetchRemoteBackup();
            $summary = $this->validateBackupPayload($payload, true);
            $this->recordRemoteBackupCheck(true, '', $checksum);
            return [
                'ok' => true,
                'checked_at' => $checkedAt,
                'filename' => $filename,
                'error' => '',
                'summary' => $summary,
                'checksum' => $checksum,
                'encrypted' => $encrypted,
            ];
        } catch (Throwable $error) {
            $message = $error->getMessage();
            $this->recordRemoteBackupCheck(false, $message, $checksum);
            return [
                'ok' => false,
                'checked_at' => $checkedAt,
                'filename' => $filename,
                'error' => $message,
                'summary' => null,
                'checksum' => $checksum,
                'encrypted' => false,
            ];
        }
    }

    /** Restore the farm from the newest remote backup after a safety snapshot. */
    public function restoreRemoteBackup(): array
    {
        $checksum = '';
        try {
            [$payload, $filename, $checksum, $encrypted] = $this->fetchRemoteBackup();
            $this->validateBackupPayload($payload, true);
            $result = $this->restoreBackup($payload);
        } catch (Throwable $error) {
            $this->recordRemoteBackupCheck(false, $error->getMessage(), $checksum);
            throw $error;
        }
        $this->recordRemoteBackupCheck(true, '', $checksum);
        $this->audit(
            $this->actor !== '' ? $this->actor : 'system',
            'backup_restore_remote',
            'Restored a backup from the remote copy ' . $filename,
            $this->farmId,
        );
        return array_merge($result, [
            'remote' => true,
            'filename' => $filename,
            'checksum' => $checksum,
            'encrypted' => $encrypted,
        ]);
    }

    /** Check the newest automatic backup can be read and has the expected shape. */
    public function verifyAutoBackup(): array
    {
        $checkedAt = gmdate('c');
        try {
            $payload = $this->latestAutoBackup();
            $preview = $this->validateBackupPayload($payload, false);
            $checksum = hash('sha256', (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            $this->metaSet('backup_verified_at:' . $this->farmId, $checkedAt);
            return [
                'ok' => true,
                'checked_at' => $checkedAt,
                'filename' => $this->autoBackupInfo()['filename'],
                'error' => '',
                'summary' => $preview,
                'checksum' => $checksum,
            ];
        } catch (Throwable $error) {
            return ['ok' => false, 'checked_at' => $checkedAt, 'filename' => '', 'error' => $error->getMessage(), 'summary' => null, 'checksum' => ''];
        }
    }

    /** Practice a restore from the newest automatic backup without changing live data. */
    public function runBackupDrill(): array
    {
        $checkedAt = gmdate('c');
        $filename = '';
        try {
            $payload = $this->latestAutoBackup();
            $filename = (string) ($this->autoBackupInfo()['filename'] ?? '');
            $preview = $this->validateBackupPayload($payload, false);
            $this->metaSet('backup_drill_at:' . $this->farmId, $checkedAt);
            $this->metaSet('backup_drill_ok:' . $this->farmId, '1');
            $this->metaSet('backup_drill_error:' . $this->farmId, '');
            return [
                'ok' => true,
                'checked_at' => $checkedAt,
                'filename' => $filename,
                'error' => '',
                'summary' => $preview,
            ];
        } catch (Throwable $error) {
            $message = $error->getMessage();
            $this->metaSet('backup_drill_at:' . $this->farmId, $checkedAt);
            $this->metaSet('backup_drill_ok:' . $this->farmId, '0');
            $this->metaSet('backup_drill_error:' . $this->farmId, $message);
            return [
                'ok' => false,
                'checked_at' => $checkedAt,
                'filename' => $filename,
                'error' => $message,
                'summary' => null,
            ];
        }
    }

    /** Old backups under the public site folder, if any remain. */
    private function legacyBackupFiles(): array
    {
        return glob(dirname(__DIR__) . '/backups/farm-*.json') ?: [];
    }

    /** Move old public backup files to the private backup folder after owner confirmation. */
    public function moveLegacyBackups(): int
    {
        $files = $this->legacyBackupFiles();
        if (!$files) {
            return 0;
        }
        $source = dirname(__DIR__) . '/backups';
        $destination = rtrim($this->autoBackupDir(), '/') . '/legacy';
        if (realpath($source) !== false && realpath($source) === realpath($destination)) {
            throw new FarmStoreError(400, 'The backup folder already points at the old folder.');
        }
        if (!is_dir($destination) && !mkdir($destination, 0775, true) && !is_dir($destination)) {
            throw new FarmStoreError(500, 'Could not make the private backup folder.');
        }
        $moved = 0;
        foreach ($files as $file) {
            $target = $destination . '/' . basename($file);
            if (@rename($file, $target)) {
                $moved += 1;
            }
        }
        if ($moved > 0) {
            $this->audit($this->actor !== '' ? $this->actor : 'system', 'backup_move', 'Moved ' . $moved . ' old backup files out of the public folder');
        }
        return $moved;
    }

    /** Save a full table copy before the schema changes, then stop if it fails. */
    private function writePreUpgradeBackup(int $fromVersion): void
    {
        $tables = [];
        $prefix = $this->farms;
        $prefix = substr($prefix, 0, strrpos($prefix, 'farms'));
        $rows = $this->pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        foreach ($rows as $table) {
            if (!str_starts_with((string) $table, $prefix)) {
                continue;
            }
            if ($table === $this->meta) {
                continue;
            }
            $tables[$table] = $this->pdo->query("SELECT * FROM `{$table}`")->fetchAll();
        }
        $payload = (string) json_encode([
            'format' => 'aurora-schema-backup',
            'from_version' => $fromVersion,
            'to_version' => self::SCHEMA_VERSION,
            'created_at' => gmdate('c'),
            'tables' => $tables,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $dir = $this->autoBackupDir();
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('Could not save a safety backup before the database update. Check the backup folder permissions.');
        }
        $target = $dir . '/pre-upgrade-v' . $fromVersion . '-' . gmdate('Ymd-His') . '.json';
        $content = $this->backupKey() !== '' ? $this->encryptBackupPayload($payload) : $payload;
        try {
            $this->writeFileAtomic($target, $content);
        } catch (Throwable $error) {
            throw new RuntimeException('Could not save a safety backup before the database update: ' . $error->getMessage());
        }
        $this->metaSet('schema_backup_at', gmdate('c'));
        $this->metaSet('schema_backup_file', basename($target));
    }

    public function migrationStatus(): array
    {
        return [
            'schema_version' => (int) ($this->metaGet('schema_version') ?? 0),
            'target_version' => self::SCHEMA_VERSION,
            'last_backup_at' => $this->metaGet('schema_backup_at'),
            'last_backup_file' => $this->metaGet('schema_backup_file'),
        ];
    }

    /* --------------------------- chemicals and feed -------------------------- */

    private function stockConfig(string $kind): array
    {
        if ($kind === 'chemical') {
            return [
                'table' => $this->chemicals, 'alt' => 'active_ingredient', 'altLength' => 120,
                'unit' => 'L', 'label' => 'chemical',
                'nameError' => 'Add a chemical name.', 'expiryError' => 'Use a valid expiry date.',
                'notFound' => 'Chemical not found.',
            ];
        }
        return [
            'table' => $this->feedStock, 'alt' => 'feed_type', 'altLength' => 80,
            'unit' => 'kg', 'label' => 'feed stock',
            'nameError' => 'Add a feed name.', 'expiryError' => 'Use a valid best before date.',
            'notFound' => 'Feed stock not found.',
        ];
    }

    private function stockRows(string $kind): array
    {
        $config = $this->stockConfig($kind);
        $alt = $config['alt'];
        $extraCols = $kind === 'chemical' ? ', default_rate, reentry_days, withhold_days' : '';
        $stmt = $this->pdo->prepare(
            "SELECT id, farm_id, name, {$alt}, batch, quantity, unit, low_level, expiry_on, note{$extraCols}, version, created_at
             FROM `{$config['table']}` WHERE farm_id = ? ORDER BY name, id"
        );
        $stmt->execute([$this->farmId]);
        return array_map(fn (array $row): array => $this->stockOut($kind, $row), $stmt->fetchAll());
    }

    private function stockOut(string $kind, array $row): array
    {
        $alt = $this->stockConfig($kind)['alt'];
        return [
            'id' => (int) $row['id'],
            'farm_id' => (int) $row['farm_id'],
            'name' => (string) $row['name'],
            $alt => (string) $row[$alt],
            'batch' => (string) $row['batch'],
            'quantity' => (float) $row['quantity'],
            'unit' => (string) $row['unit'],
            'low_level' => (float) $row['low_level'],
            'expiry_on' => $row['expiry_on'] === null ? null : (string) $row['expiry_on'],
            'note' => (string) $row['note'],
            'version' => (int) $row['version'],
            'created_at' => $row['created_at'],
        ] + ($kind === 'chemical' ? [
            'default_rate' => (string) ($row['default_rate'] ?? ''),
            'reentry_days' => isset($row['reentry_days']) && $row['reentry_days'] !== null ? (int) $row['reentry_days'] : null,
            'withhold_days' => isset($row['withhold_days']) && $row['withhold_days'] !== null ? (int) $row['withhold_days'] : null,
        ] : []);
    }

    private function stockInput(string $kind, array $body, ?array $existing = null): array
    {
        $config = $this->stockConfig($kind);
        $alt = $config['alt'];
        $name = mb_substr(trim((string) ($body['name'] ?? $existing['name'] ?? '')), 0, 120);
        if ($name === '') {
            throw new FarmStoreError(400, $config['nameError']);
        }
        $number = static function (string $key, float $default) use ($body, $existing): float {
            $raw = array_key_exists($key, $body) ? $body[$key] : ($existing[$key] ?? $default);
            if ($raw === null || $raw === '') {
                return 0.0;
            }
            if (!is_numeric($raw) || (float) $raw < 0) {
                throw new FarmStoreError(400, 'Enter a number of 0 or more.');
            }
            return round((float) $raw, 3);
        };
        $expiryRaw = array_key_exists('expiry_on', $body) ? $body['expiry_on'] : ($existing['expiry_on'] ?? null);
        $expiry = null;
        if ($expiryRaw !== null && trim((string) $expiryRaw) !== '') {
            $expiryText = trim((string) $expiryRaw);
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $expiryText);
            if (!$parsed || $parsed->format('Y-m-d') !== $expiryText) {
                throw new FarmStoreError(400, $config['expiryError']);
            }
            $expiry = $expiryText;
        }
        $days = static function (string $key) use ($body, $existing): ?int {
            $raw = array_key_exists($key, $body) ? $body[$key] : ($existing[$key] ?? null);
            if ($raw === null || trim((string) $raw) === '') {
                return null;
            }
            if (!is_numeric($raw) || (int) $raw < 0 || (int) $raw > 3650) {
                throw new FarmStoreError(400, 'Enter 0 to 3650 days.');
            }
            return (int) $raw;
        };
        $data = [
            'name' => $name,
            $alt => mb_substr(trim((string) ($body[$alt] ?? $existing[$alt] ?? '')), 0, $config['altLength']),
            'batch' => mb_substr(trim((string) ($body['batch'] ?? $existing['batch'] ?? '')), 0, 80),
            'quantity' => $number('quantity', 0),
            'unit' => mb_substr(trim((string) ($body['unit'] ?? $existing['unit'] ?? $config['unit'])) ?: $config['unit'], 0, 20),
            'low_level' => $number('low_level', 0),
            'expiry_on' => $expiry,
            'note' => mb_substr(trim((string) ($body['note'] ?? $existing['note'] ?? '')), 0, 240),
        ];
        if ($kind === 'chemical') {
            $data['default_rate'] = mb_substr(trim((string) ($body['default_rate'] ?? $existing['default_rate'] ?? '')), 0, 120);
            $data['reentry_days'] = $days('reentry_days');
            $data['withhold_days'] = $days('withhold_days');
        }
        return $data;
    }

    private function insertStock(string $kind, array $data): int
    {
        $config = $this->stockConfig($kind);
        $alt = $config['alt'];
        $columns = ['farm_id', 'name', $alt, 'batch', 'quantity', 'unit', 'low_level', 'expiry_on'];
        $values = [$this->farmId, $data['name'], $data[$alt], $data['batch'], $data['quantity'], $data['unit'], $data['low_level'], $data['expiry_on']];
        if ($kind === 'chemical') {
            array_push($columns, 'default_rate', 'reentry_days', 'withhold_days');
            array_push($values, $data['default_rate'], $data['reentry_days'], $data['withhold_days']);
        }
        $columns[] = 'note';
        $values[] = $data['note'];
        $marks = implode(', ', array_fill(0, count($columns), '?'));
        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$config['table']}` (`" . implode('`, `', $columns) . "`) VALUES ({$marks})"
        );
        $stmt->execute($values);
        return (int) $this->pdo->lastInsertId();
    }

    private function stockById(string $kind, int $id): array
    {
        $config = $this->stockConfig($kind);
        $alt = $config['alt'];
        $extraCols = $kind === 'chemical' ? ', default_rate, reentry_days, withhold_days' : '';
        $stmt = $this->pdo->prepare(
            "SELECT id, farm_id, name, {$alt}, batch, quantity, unit, low_level, expiry_on, note{$extraCols}, version, created_at
             FROM `{$config['table']}` WHERE id = ? AND farm_id = ?"
        );
        $stmt->execute([$id, $this->farmId]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            throw new FarmStoreError(404, $config['notFound']);
        }
        return $this->stockOut($kind, $row);
    }

    private function createStock(string $kind, array $body): array
    {
        $config = $this->stockConfig($kind);
        $data = $this->stockInput($kind, $body);
        $id = $this->insertStock($kind, $data);
        $this->log('farm', $this->farmId, 'create', 'Added ' . $config['label'] . ' ' . $data['name'] . '.');
        return $this->stockById($kind, $id);
    }

    private function updateStock(string $kind, int $id, array $body): array
    {
        $config = $this->stockConfig($kind);
        $alt = $config['alt'];
        $existing = $this->stockById($kind, $id);
        $this->assertFresh($existing, $body);
        $data = $this->stockInput($kind, $body, $existing);
        $columns = ['name', $alt, 'batch', 'quantity', 'unit', 'low_level', 'expiry_on'];
        $values = [$data['name'], $data[$alt], $data['batch'], $data['quantity'], $data['unit'], $data['low_level'], $data['expiry_on']];
        if ($kind === 'chemical') {
            array_push($columns, 'default_rate', 'reentry_days', 'withhold_days');
            array_push($values, $data['default_rate'], $data['reentry_days'], $data['withhold_days']);
        }
        $columns[] = 'note';
        $values[] = $data['note'];
        $sets = implode(', ', array_map(static fn (string $column): string => "`{$column}` = ?", $columns));
        $stmt = $this->pdo->prepare(
            "UPDATE `{$config['table']}` SET {$sets}, version = version + 1 WHERE id = ? AND farm_id = ?"
        );
        $stmt->execute([...$values, $id, $this->farmId]);
        $this->log('farm', $this->farmId, 'update', 'Changed ' . $config['label'] . ' ' . $data['name'] . '.');
        return $this->stockById($kind, $id);
    }

    private function deleteStock(string $kind, int $id): void
    {
        $config = $this->stockConfig($kind);
        $existing = $this->stockById($kind, $id);
        $stmt = $this->pdo->prepare("DELETE FROM `{$config['table']}` WHERE id = ? AND farm_id = ?");
        $stmt->execute([$id, $this->farmId]);
        $this->log('farm', $this->farmId, 'delete', 'Removed ' . $config['label'] . ' ' . $existing['name'] . '.');
    }

    public function chemicals(): array
    {
        return $this->stockRows('chemical');
    }

    public function createChemical(array $body): array
    {
        return $this->createStock('chemical', $body);
    }

    public function updateChemical(int $id, array $body): array
    {
        return $this->updateStock('chemical', $id, $body);
    }

    public function deleteChemical(int $id): void
    {
        $this->deleteStock('chemical', $id);
    }

    public function feedStock(): array
    {
        return $this->stockRows('feed');
    }

    public function createFeedStock(array $body): array
    {
        return $this->createStock('feed', $body);
    }

    public function updateFeedStock(int $id, array $body): array
    {
        return $this->updateStock('feed', $id, $body);
    }

    public function deleteFeedStock(int $id): void
    {
        $this->deleteStock('feed', $id);
    }

    /* --------------------------- treatment rules --------------------------- */

    public function treatmentRules(): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, farm_id, species, medicine, meat_days, milk_days, dose_days, note, version, created_at
             FROM `{$this->treatmentRules}` WHERE farm_id = ? ORDER BY species, medicine, id"
        );
        $stmt->execute([$this->farmId]);
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'farm_id' => (int) $row['farm_id'],
            'species' => (string) $row['species'],
            'medicine' => (string) $row['medicine'],
            'meat_days' => $row['meat_days'] === null ? null : (int) $row['meat_days'],
            'milk_days' => $row['milk_days'] === null ? null : (int) $row['milk_days'],
            'dose_days' => $row['dose_days'] === null ? null : (int) $row['dose_days'],
            'note' => (string) $row['note'],
            'version' => (int) $row['version'],
            'created_at' => $row['created_at'],
        ], $stmt->fetchAll());
    }

    public function createTreatmentRule(array $body): array
    {
        $species = mb_substr(trim((string) ($body['species'] ?? '')), 0, 40);
        $medicine = mb_substr(trim((string) ($body['medicine'] ?? '')), 0, 120);
        if ($species === '' && $medicine === '') {
            throw new FarmStoreError(400, 'Add a species or a medicine to the rule.');
        }
        $days = static function (mixed $value): ?int {
            if ($value === null || $value === '') {
                return null;
            }
            if (!is_numeric($value) || (int) $value < 0 || (int) $value > 3650) {
                throw new FarmStoreError(400, 'Enter 0 to 3650 withdrawal days.');
            }
            return (int) $value;
        };
        $meat = $days($body['meat_days'] ?? null);
        $milk = $days($body['milk_days'] ?? null);
        $dose = $days($body['dose_days'] ?? null);
        $note = mb_substr(trim((string) ($body['note'] ?? '')), 0, 240);
        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$this->treatmentRules}` (farm_id, species, medicine, meat_days, milk_days, dose_days, note) VALUES (?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([$this->farmId, $species, $medicine, $meat, $milk, $dose, $note]);
        $id = (int) $this->pdo->lastInsertId();
        foreach ($this->treatmentRules() as $rule) {
            if ($rule['id'] === $id) {
                return $rule;
            }
        }
        throw new FarmStoreError(500, 'The rule could not be read back.');
    }

    public function deleteTreatmentRule(int $id): void
    {
        $stmt = $this->pdo->prepare("DELETE FROM `{$this->treatmentRules}` WHERE id = ? AND farm_id = ?");
        $stmt->execute([$id, $this->farmId]);
        if ($stmt->rowCount() === 0) {
            throw new FarmStoreError(404, 'Treatment rule not found.');
        }
    }

    /** Fill meat and milk withdrawal dates, using a matching rule when none are sent. */
    private function withdrawalFields(array $animal, string $recordDate, string $medicine, array $body, ?array $existing = null): array
    {
        $validDate = function (string $value): ?string {
            $value = trim($value);
            if ($value === '') {
                return null;
            }
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
            if (!$date || $date->format('Y-m-d') !== $value) {
                throw new FarmStoreError(400, 'Use a valid withdrawal end date.');
            }
            return $value;
        };
        $rawWithdrawal = array_key_exists('withdrawal_until', $body)
            ? trim((string) $body['withdrawal_until'])
            : (string) ($existing['withdrawal_until'] ?? '');
        $withdrawal = $validDate($rawWithdrawal);
        $meatGiven = array_key_exists('meat_withdrawal_until', $body);
        $milkGiven = array_key_exists('milk_withdrawal_until', $body);
        $meat = $validDate($meatGiven ? (string) $body['meat_withdrawal_until'] : (string) ($existing['meat_withdrawal_until'] ?? ''));
        $milk = $validDate($milkGiven ? (string) $body['milk_withdrawal_until'] : (string) ($existing['milk_withdrawal_until'] ?? ''));
        if ($medicine !== '' && (!$meatGiven || !$milkGiven || $withdrawal === null)) {
            $species = mb_strtolower(trim((string) ($animal['species'] ?? '')));
            $drug = mb_strtolower($medicine);
            $maxMeat = null;
            $maxMilk = null;
            foreach ($this->treatmentRules() as $rule) {
                $ruleSpecies = mb_strtolower($rule['species']);
                $ruleMedicine = mb_strtolower($rule['medicine']);
                if ($ruleSpecies !== '' && $ruleSpecies !== $species) {
                    continue;
                }
                if ($ruleMedicine !== '' && $ruleMedicine !== $drug) {
                    continue;
                }
                if ($ruleSpecies === '' && $ruleMedicine === '') {
                    continue;
                }
                if ($rule['meat_days'] !== null) {
                    $maxMeat = max($maxMeat ?? 0, $rule['meat_days']);
                }
                if ($rule['milk_days'] !== null) {
                    $maxMilk = max($maxMilk ?? 0, $rule['milk_days']);
                }
            }
            $addDays = static function (int $days) use ($recordDate): string {
                return (new DateTimeImmutable($recordDate))->modify('+' . $days . ' days')->format('Y-m-d');
            };
            if (!$meatGiven && $maxMeat !== null) {
                $meat = $addDays($maxMeat);
            }
            if (!$milkGiven && $maxMilk !== null) {
                $milk = $addDays($maxMilk);
            }
        }
        if ($withdrawal === null && ($meat !== null || $milk !== null)) {
            $withdrawal = max($meat ?? '', $milk ?? '');
        }
        return [$withdrawal, $meat, $milk];
    }

    /** Treatment counts and withdrawal dates grouped by medicine and species. */
    public function medicineReport(?string $from = null, ?string $to = null, ?string $species = null, ?string $medicine = null): array
    {
        $dateCheck = static function (?string $value, string $label): ?string {
            $value = $value === null ? '' : trim($value);
            if ($value === '') {
                return null;
            }
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
            if (!$parsed || $parsed->format('Y-m-d') !== $value) {
                throw new FarmStoreError(400, 'Use a valid ' . $label . ' date in YYYY-MM-DD form.');
            }
            return $value;
        };
        $from = $dateCheck($from, 'start');
        $to = $dateCheck($to, 'end');
        $speciesFilter = $species !== null ? mb_strtolower(trim($species)) : '';
        $medicineFilter = $medicine !== null ? mb_strtolower(trim($medicine)) : '';
        $sql = "SELECT r.animal_id, r.record_date, r.note, r.medicine, r.dose, r.version,
                    r.withdrawal_until, r.meat_withdrawal_until, r.milk_withdrawal_until,
                    a.eid AS animal_eid, a.name AS animal_name, a.species AS animal_species
                FROM `{$this->animalRecords}` r
                JOIN `{$this->livestock}` a ON a.id = r.animal_id
                WHERE r.farm_id = ? AND r.deleted_at IS NULL AND a.deleted_at IS NULL AND r.kind = 'treatment'";
        $params = [$this->farmId];
        if ($from !== null) {
            $sql .= ' AND COALESCE(r.record_date, DATE(r.created_at)) >= ?';
            $params[] = $from;
        }
        if ($to !== null) {
            $sql .= ' AND COALESCE(r.record_date, DATE(r.created_at)) <= ?';
            $params[] = $to;
        }
        if ($speciesFilter !== '') {
            $sql .= ' AND LOWER(a.species) = ?';
            $params[] = $speciesFilter;
        }
        $sql .= ' ORDER BY COALESCE(r.record_date, DATE(r.created_at)) DESC, r.id DESC';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $groups = [];
        $total = 0;
        $hideNotes = $this->shareHideNotes;
        foreach ($stmt->fetchAll() as $row) {
            $medicineName = trim((string) $row['medicine']);
            if ($medicineFilter !== '' && mb_stripos($medicineName, $medicineFilter) === false) {
                continue;
            }
            $speciesName = (string) $row['animal_species'];
            $key = mb_strtolower($medicineName !== '' ? $medicineName : 'Unspecified') . '|' . mb_strtolower($speciesName);
            $general = $row['withdrawal_until'] ?? null;
            $meat = $row['meat_withdrawal_until'] ?? $general;
            $milk = $row['milk_withdrawal_until'] ?? $general;
            $meat = $meat === '' ? null : $meat;
            $milk = $milk === '' ? null : $milk;
            $withdrawal = $general !== null && $general !== ''
                ? (string) $general
                : (($meat !== null || $milk !== null) ? max((string) ($meat ?? ''), (string) ($milk ?? '')) : null);
            if ($withdrawal === '') {
                $withdrawal = null;
            }
            $date = $row['record_date'] ?? null;
            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'medicine' => $medicineName !== '' ? $medicineName : 'Unspecified',
                    'species' => $speciesName,
                    'treatment_count' => 0,
                    'animals' => [],
                    'first_date' => null,
                    'last_date' => null,
                    'latest_meat_withdrawal' => null,
                    'latest_milk_withdrawal' => null,
                    'latest_withdrawal' => null,
                    'treatments' => [],
                ];
            }
            $groups[$key]['treatment_count'] += 1;
            $groups[$key]['animals'][(int) $row['animal_id']] = true;
            if ($date !== null) {
                if ($groups[$key]['first_date'] === null || $date < $groups[$key]['first_date']) {
                    $groups[$key]['first_date'] = $date;
                }
                if ($groups[$key]['last_date'] === null || $date > $groups[$key]['last_date']) {
                    $groups[$key]['last_date'] = $date;
                }
            }
            foreach (['latest_meat_withdrawal' => $meat, 'latest_milk_withdrawal' => $milk, 'latest_withdrawal' => $withdrawal] as $field => $value) {
                if ($value !== null && $value !== '' && ($groups[$key][$field] === null || $value > $groups[$key][$field])) {
                    $groups[$key][$field] = $value;
                }
            }
            $groups[$key]['treatments'][] = [
                'animal_id' => (int) $row['animal_id'],
                'animal_eid' => (string) $row['animal_eid'],
                'animal_name' => (string) $row['animal_name'],
                'record_date' => $date,
                'dose' => (string) ($row['dose'] ?? ''),
                'note' => $hideNotes ? '' : (string) ($row['note'] ?? ''),
                'withdrawal_until' => $withdrawal,
                'meat_withdrawal_until' => $meat,
                'milk_withdrawal_until' => $milk,
                'version' => (int) ($row['version'] ?? 1),
            ];
            $total += 1;
        }
        $result = [];
        foreach ($groups as $group) {
            $group['animals_treated'] = count($group['animals']);
            unset($group['animals']);
            $result[] = $group;
        }
        usort($result, static fn (array $a, array $b): int => [$b['treatment_count'], $a['medicine']] <=> [$a['treatment_count'], $b['medicine']]);
        return [
            'from' => $from,
            'to' => $to,
            'species' => (string) ($species ?? ''),
            'medicine' => (string) ($medicine ?? ''),
            'total_treatments' => $total,
            'groups' => $result,
        ];
    }

    /* ------------------------- livestock lifecycle ------------------------- */

    public function animalMovements(?int $animalId = null, ?int $page = null, ?int $perPage = null): array
    {
        $where = "FROM `{$this->animalMovements}` m JOIN `{$this->livestock}` a ON a.id = m.animal_id WHERE m.farm_id = ?";
        $params = [$this->farmId];
        if ($animalId !== null) {
            $where .= ' AND m.animal_id = ?';
            $params[] = $animalId;
        }
        $order = ' ORDER BY COALESCE(m.move_date, DATE(m.created_at)) DESC, m.id DESC';
        $window = $this->pageWindow($page, $perPage);
        $sql = "SELECT m.id, m.farm_id, m.animal_id, m.move_date, m.kind, m.from_area_id, m.to_area_id, m.note, m.waybill, m.truck, m.driver, m.created_at,
                    a.eid AS animal_eid, a.name AS animal_name, a.status AS animal_status,
                    f1.name AS from_area_name, f2.name AS to_area_name
                FROM `{$this->animalMovements}` m
                JOIN `{$this->livestock}` a ON a.id = m.animal_id
                LEFT JOIN `{$this->features}` f1 ON f1.id = m.from_area_id
                LEFT JOIN `{$this->features}` f2 ON f2.id = m.to_area_id
                WHERE m.farm_id = ?";
        $selectParams = $params;
        if ($animalId !== null) {
            $sql .= ' AND m.animal_id = ?';
        }
        $total = 0;
        if ($window !== null) {
            $total = $this->countRows('SELECT COUNT(*) ' . $where, $params);
            $sql .= $order . ' LIMIT ' . $window[1] . ' OFFSET ' . $window[2];
        } else {
            $sql .= $order;
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($selectParams);
        $rows = array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'farm_id' => (int) $row['farm_id'],
            'animal_id' => (int) $row['animal_id'],
            'animal_eid' => $row['animal_eid'],
            'animal_name' => $row['animal_name'],
            'animal_status' => $row['animal_status'],
            'move_date' => $row['move_date'],
            'kind' => $row['kind'],
            'from_area_id' => $row['from_area_id'] === null ? null : (int) $row['from_area_id'],
            'to_area_id' => $row['to_area_id'] === null ? null : (int) $row['to_area_id'],
            'from_area_name' => $row['from_area_name'],
            'to_area_name' => $row['to_area_name'],
            'note' => (string) $row['note'],
            'waybill' => (string) ($row['waybill'] ?? ''),
            'truck' => (string) ($row['truck'] ?? ''),
            'driver' => (string) ($row['driver'] ?? ''),
            'created_at' => $row['created_at'],
        ], $stmt->fetchAll());
        return $window !== null ? $this->pagedFromSql($rows, $total, $window) : $rows;
    }

    private function insertMovement(int $animalId, array $data): int
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$this->animalMovements}` (farm_id, animal_id, move_date, kind, from_area_id, to_area_id, note, waybill, truck, driver) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([
            $this->farmId,
            $animalId,
            $data['move_date'] ?? $this->farmToday(),
            $data['kind'] ?? 'move',
            $data['from_area_id'] ?? null,
            $data['to_area_id'] ?? null,
            mb_substr(trim((string) ($data['note'] ?? '')), 0, 240),
            mb_substr(trim((string) ($data['waybill'] ?? '')), 0, 80),
            mb_substr(trim((string) ($data['truck'] ?? '')), 0, 80),
            mb_substr(trim((string) ($data['driver'] ?? '')), 0, 80),
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    /** Check the fields of a movement and return clean values. */
    private function movementInput(array $body, array $animal, ?array $existing = null): array
    {
        $kind = (string) ($body['kind'] ?? $existing['kind'] ?? 'move');
        if (!in_array($kind, self::MOVEMENT_KINDS, true)) {
            throw new FarmStoreError(400, 'Unknown movement type.');
        }
        $date = trim((string) ($body['move_date'] ?? $existing['move_date'] ?? ''));
        if ($date === '') {
            $date = $this->farmToday();
        }
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (!$parsed || $parsed->format('Y-m-d') !== $date) {
            throw new FarmStoreError(400, 'Use a valid movement date.');
        }
        $areaId = static function (mixed $value): ?int {
            if ($value === null || $value === '') {
                return null;
            }
            if (!is_numeric($value) || (int) $value <= 0) {
                throw new FarmStoreError(400, 'Choose a valid area.');
            }
            return (int) $value;
        };
        if (array_key_exists('from_area_id', $body)) {
            $from = $areaId($body['from_area_id']);
        } elseif ($existing !== null) {
            $from = $existing['from_area_id'] === null ? null : (int) $existing['from_area_id'];
        } else {
            $from = $animal['area_id'];
        }
        if (array_key_exists('to_area_id', $body)) {
            $to = $areaId($body['to_area_id']);
        } else {
            $to = $existing !== null && $existing['to_area_id'] !== null ? (int) $existing['to_area_id'] : null;
        }
        foreach ([$from, $to] as $areaRef) {
            if ($areaRef !== null && !$this->feature($areaRef, true)) {
                throw new FarmStoreError(400, 'Choose an area from this farm.');
            }
        }
        if ($kind === 'move' && $to !== null) {
            $toArea = $this->feature($to);
            if (!$toArea || !$this->isAnimalArea($toArea)) {
                throw new FarmStoreError(400, 'Animals can only go in a pasture, crop, garden or other area.');
            }
        }
        $note = mb_substr(trim((string) ($body['note'] ?? $existing['note'] ?? '')), 0, 240);
        $transport = static fn (string $key): string => mb_substr(trim((string) ($body[$key] ?? $existing[$key] ?? '')), 0, 80);
        return [
            'kind' => $kind,
            'move_date' => $date,
            'from_area_id' => $from,
            'to_area_id' => $to,
            'note' => $note,
            'waybill' => $transport('waybill'),
            'truck' => $transport('truck'),
            'driver' => $transport('driver'),
        ];
    }

    /** Stop a sale, death or transfer while a meat or milk withdrawal is active. */
    private function assertWithdrawalClear(array $animal, string $kind, string $date, array $body): void
    {
        if (!in_array($kind, ['sale', 'death', 'transfer'], true) || !empty($body['confirm_withdrawal'])) {
            return;
        }
        $withdrawal = $this->activeWithdrawal((int) $animal['id'], max($this->farmToday(), $date));
        if ($withdrawal === null) {
            return;
        }
        $dates = [];
        if (($withdrawal['meat_until'] ?? null) !== null) {
            $dates[] = 'meat withdrawal until ' . $withdrawal['meat_until'];
        }
        if (($withdrawal['milk_until'] ?? null) !== null) {
            $dates[] = 'milk withdrawal until ' . $withdrawal['milk_until'];
        }
        throw new FarmStoreError(
            409,
            'This animal is still in a ' . implode(' and ', $dates) . '. Confirm to record the ' . $kind . ' anyway.',
            'withdrawal_active',
            ['withdrawal' => $withdrawal]
        );
    }

    private function movementRow(int $animalId, int $id): array
    {
        foreach ($this->animalMovements($animalId) as $row) {
            if ($row['id'] === $id) {
                return $row;
            }
        }
        throw new FarmStoreError(500, 'The movement could not be read back.');
    }

    public function createAnimalMovement(array $body): array
    {
        $animalId = (int) ($body['animal_id'] ?? 0);
        $animal = $this->animal($animalId);
        if (!$animal) {
            throw new FarmStoreError(404, 'Animal not found.');
        }
        $data = $this->movementInput($body, $animal);
        $kind = $data['kind'];
        $date = $data['move_date'];
        $to = $data['to_area_id'];
        $this->assertWithdrawalClear($animal, $kind, $date, $body);
        $moveArea = $kind === 'move' && $to !== null && $to !== $animal['area_id'];
        $this->pdo->beginTransaction();
        try {
            $id = $this->insertMovement($animalId, $data);
            if ($moveArea) {
                [$lat, $lng] = $this->placementInArea($this->feature($to), $animalId);
                $update = $this->pdo->prepare(
                    "UPDATE `{$this->livestock}` SET area_id = ?, lat = ?, lng = ?, area_since = ?, version = version + 1 WHERE id = ? AND farm_id = ?"
                );
                $update->execute([$to, $lat, $lng, $date, $animalId, $this->farmId]);
                $this->clearAreaRest($to);
                if ($animal['area_id'] !== null) {
                    $this->markAreaLeft((int) $animal['area_id']);
                }
            }
            $newStatus = match ($kind) {
                'sale' => 'sold',
                'death' => 'dead',
                'transfer' => 'transferred',
                default => null,
            };
            if ($newStatus !== null) {
                $update = $this->pdo->prepare(
                    "UPDATE `{$this->livestock}` SET status = ?, status_date = ?, status_note = ?, version = version + 1 WHERE id = ? AND farm_id = ?"
                );
                $update->execute([$newStatus, $date, $data['note'], $animalId, $this->farmId]);
            }
            $summary = $moveArea
                ? 'Moved ' . $this->animalLabel($animal) . ' from ' . $this->areaLabel($animal['area_id']) . ' to ' . $this->areaLabel($to) . '.'
                : 'Recorded a ' . $kind . ' movement for ' . $this->animalLabel($animal) . '.';
            $this->log('animal', $animalId, $moveArea ? 'move' : 'movement', $summary, null, 'animal', $animalId);
            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }
        return $this->movementRow($animalId, $id);
    }

    /** Change a movement and rebuild the animal area and status from history. */
    public function updateAnimalMovement(int $id, array $body): array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM `{$this->animalMovements}` WHERE id = ? AND farm_id = ?");
        $stmt->execute([$id, $this->farmId]);
        $existing = $stmt->fetch();
        if (!is_array($existing)) {
            throw new FarmStoreError(404, 'Movement not found.');
        }
        $animalId = (int) $existing['animal_id'];
        $animal = $this->animal($animalId);
        if (!$animal) {
            throw new FarmStoreError(404, 'Animal not found.');
        }
        $data = $this->movementInput($body, $animal, $existing);
        $this->assertWithdrawalClear($animal, $data['kind'], $data['move_date'], $body);
        $this->pdo->beginTransaction();
        try {
            $update = $this->pdo->prepare(
                "UPDATE `{$this->animalMovements}` SET move_date = ?, kind = ?, from_area_id = ?, to_area_id = ?, note = ?, waybill = ?, truck = ?, driver = ? WHERE id = ? AND farm_id = ?"
            );
            $update->execute([
                $data['move_date'], $data['kind'], $data['from_area_id'], $data['to_area_id'], $data['note'],
                $data['waybill'], $data['truck'], $data['driver'], $id, $this->farmId,
            ]);
            $this->recomputeAnimalFromMovements($animalId, $existing);
            $this->log('animal', $animalId, 'movement', 'Changed a movement for ' . $this->animalLabel($animal) . '.', null, 'animal', $animalId);
            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }
        return $this->movementRow($animalId, $id);
    }

    /** Rebuild the animal area and status from its remaining movements. */
    private function recomputeAnimalFromMovements(int $animalId, ?array $fallback = null): void
    {
        $animal = $this->animal($animalId);
        if (!$animal) {
            return;
        }
        $stmt = $this->pdo->prepare(
            "SELECT * FROM `{$this->animalMovements}` WHERE farm_id = ? AND animal_id = ?
             ORDER BY COALESCE(move_date, DATE(created_at)) ASC, id ASC"
        );
        $stmt->execute([$this->farmId, $animalId]);
        $moves = $stmt->fetchAll();
        $lastMove = null;
        foreach ($moves as $move) {
            if ($move['kind'] === 'move' && $move['to_area_id'] !== null && $this->feature((int) $move['to_area_id'], true)) {
                $lastMove = $move;
            }
        }
        $fallbackApplies = $lastMove === null && $fallback !== null
            && ($fallback['kind'] === 'move' || $fallback['to_area_id'] !== null);
        if ($lastMove !== null) {
            $areaId = (int) $lastMove['to_area_id'];
            $since = $lastMove['move_date'] ?? $this->farmToday();
        } elseif ($fallbackApplies) {
            $fromId = $fallback['from_area_id'] === null ? null : (int) $fallback['from_area_id'];
            $areaId = $fromId !== null && $this->feature($fromId, true) ? $fromId : null;
            $since = $fallback['move_date'] ?? $animal['area_since'];
        } else {
            $areaId = $animal['area_id'];
            $since = $animal['area_since'];
        }
        $status = 'active';
        $statusDate = null;
        $statusNote = '';
        foreach ($moves as $move) {
            $mapped = match ($move['kind']) {
                'sale' => 'sold',
                'death' => 'dead',
                'transfer' => 'transferred',
                'birth', 'purchase' => 'active',
                default => null,
            };
            if ($mapped === null) {
                continue;
            }
            $status = $mapped;
            $statusDate = $move['move_date'];
            $statusNote = (string) $move['note'];
        }
        $currentArea = $animal['area_id'];
        $areaChanged = $areaId !== $currentArea;
        $statusChanged = $status !== $animal['status']
            || $statusDate !== ($animal['status_date'] ?? null)
            || $statusNote !== (string) ($animal['status_note'] ?? '');
        if (!$areaChanged && !$statusChanged && $since === ($animal['area_since'] ?? null)) {
            return;
        }
        $lat = $animal['lat'];
        $lng = $animal['lng'];
        if ($areaChanged) {
            if ($areaId !== null) {
                [$lat, $lng] = $this->placementInArea($this->feature($areaId), $animalId);
            }
        }
        $update = $this->pdo->prepare(
            "UPDATE `{$this->livestock}` SET area_id = ?, lat = ?, lng = ?, area_since = ?, status = ?, status_date = ?, status_note = ?, version = version + 1
             WHERE id = ? AND farm_id = ?"
        );
        $update->execute([$areaId, $lat, $lng, $since, $status, $statusDate, $statusNote, $animalId, $this->farmId]);
        if ($areaChanged) {
            if ($areaId !== null) {
                $this->clearAreaRest($areaId);
            }
            if ($currentArea !== null) {
                $this->markAreaLeft((int) $currentArea);
            }
        }
    }

    public function deleteAnimalMovement(int $id): void
    {
        $stmt = $this->pdo->prepare("SELECT * FROM `{$this->animalMovements}` WHERE id = ? AND farm_id = ?");
        $stmt->execute([$id, $this->farmId]);
        $movement = $stmt->fetch();
        if (!is_array($movement)) {
            throw new FarmStoreError(404, 'Movement not found.');
        }
        $animalId = (int) $movement['animal_id'];
        $animal = $this->animal($animalId);
        $this->pdo->beginTransaction();
        try {
            $delete = $this->pdo->prepare("DELETE FROM `{$this->animalMovements}` WHERE id = ? AND farm_id = ?");
            $delete->execute([$id, $this->farmId]);
            $this->recomputeAnimalFromMovements($animalId, $movement);
            if ($animal !== null) {
                $this->log('animal', (int) $animalId, 'movement', 'Removed a movement for ' . $this->animalLabel($animal) . '.', null, 'animal', (int) $animalId);
            }
            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }
    }

    /* ------------------------------- rainfall ------------------------------ */

    public function rainfall(?int $areaId = null, ?string $from = null, ?string $to = null, ?int $page = null, ?int $perPage = null): array
    {
        $where = "FROM `{$this->rainfall}` r LEFT JOIN `{$this->features}` f ON f.id = r.area_id WHERE r.farm_id = ?";
        $params = [$this->farmId];
        if ($areaId !== null && $areaId > 0) {
            $where .= ' AND (r.area_id IS NULL OR r.area_id = ?)';
            $params[] = $areaId;
        }
        if ($from !== null && $from !== '') {
            $where .= ' AND r.rain_date >= ?';
            $params[] = $from;
        }
        if ($to !== null && $to !== '') {
            $where .= ' AND r.rain_date <= ?';
            $params[] = $to;
        }
        $order = ' ORDER BY COALESCE(r.rain_date, DATE(r.created_at)) DESC, r.id DESC';
        $window = $this->pageWindow($page, $perPage);
        $sql = "SELECT r.id, r.farm_id, r.rain_date, r.amount_mm, r.area_id, r.note, r.version, r.created_at, f.name AS area_name " . $where;
        $total = 0;
        if ($window !== null) {
            $total = $this->countRows("SELECT COUNT(*) FROM `{$this->rainfall}` r WHERE r.farm_id = ?"
                . ($areaId !== null && $areaId > 0 ? ' AND (r.area_id IS NULL OR r.area_id = ?)' : '')
                . ($from !== null && $from !== '' ? ' AND r.rain_date >= ?' : '')
                . ($to !== null && $to !== '' ? ' AND r.rain_date <= ?' : ''), $params);
            $sql .= $order . ' LIMIT ' . $window[1] . ' OFFSET ' . $window[2];
        } else {
            $sql .= $order;
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'farm_id' => (int) $row['farm_id'],
            'rain_date' => $row['rain_date'],
            'amount_mm' => (float) $row['amount_mm'],
            'area_id' => $row['area_id'] === null ? null : (int) $row['area_id'],
            'area_name' => $row['area_name'],
            'note' => (string) $row['note'],
            'version' => (int) $row['version'],
            'created_at' => $row['created_at'],
        ], $stmt->fetchAll());
        return $window !== null ? $this->pagedFromSql($rows, $total, $window) : $rows;
    }

    private function rainfallById(int $id): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT r.id, r.farm_id, r.rain_date, r.amount_mm, r.area_id, r.note, r.version, r.created_at, f.name AS area_name
             FROM `{$this->rainfall}` r LEFT JOIN `{$this->features}` f ON f.id = r.area_id
             WHERE r.id = ? AND r.farm_id = ?"
        );
        $stmt->execute([$id, $this->farmId]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            throw new FarmStoreError(404, 'Rain record not found.');
        }
        return [
            'id' => (int) $row['id'],
            'farm_id' => (int) $row['farm_id'],
            'rain_date' => $row['rain_date'],
            'amount_mm' => (float) $row['amount_mm'],
            'area_id' => $row['area_id'] === null ? null : (int) $row['area_id'],
            'area_name' => $row['area_name'],
            'note' => (string) $row['note'],
            'version' => (int) $row['version'],
            'created_at' => $row['created_at'],
        ];
    }

    private function rainfallInput(array $body, ?array $existing = null): array
    {
        $dateRaw = array_key_exists('rain_date', $body)
            ? trim((string) ($body['rain_date'] ?? '')) : (string) ($existing['rain_date'] ?? '');
        if ($dateRaw === '') {
            $dateRaw = $existing === null ? $this->farmToday() : (string) $existing['rain_date'];
        }
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $dateRaw);
        if (!$parsed || $parsed->format('Y-m-d') !== $dateRaw) {
            throw new FarmStoreError(400, 'Use a valid rain date.');
        }
        $amount = array_key_exists('amount_mm', $body)
            ? $body['amount_mm'] : ($existing['amount_mm'] ?? null);
        if (!is_numeric($amount) || (float) $amount < 0 || (float) $amount > 2000) {
            throw new FarmStoreError(400, 'Enter rain from 0 to 2000 mm.');
        }
        $areaRaw = array_key_exists('area_id', $body) ? $body['area_id'] : ($existing['area_id'] ?? null);
        $areaId = null;
        if ($areaRaw !== null && $areaRaw !== '') {
            if (!is_numeric($areaRaw)) {
                throw new FarmStoreError(400, 'Choose a valid area.');
            }
            $areaId = (int) $areaRaw;
            if (!$this->feature($areaId)) {
                throw new FarmStoreError(400, 'Choose an area from this farm.');
            }
        }
        $note = mb_substr(trim((string) (array_key_exists('note', $body) ? $body['note'] : ($existing['note'] ?? ''))), 0, 240);
        return [
            'rain_date' => $dateRaw,
            'amount_mm' => round((float) $amount, 2),
            'area_id' => $areaId,
            'note' => $note,
        ];
    }

    public function createRainfall(array $body): array
    {
        $data = $this->rainfallInput($body);
        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$this->rainfall}` (farm_id, rain_date, amount_mm, area_id, note) VALUES (?, ?, ?, ?, ?)"
        );
        $stmt->execute([$this->farmId, $data['rain_date'], $data['amount_mm'], $data['area_id'], $data['note']]);
        $id = (int) $this->pdo->lastInsertId();
        return $this->rainfallById($id);
    }

    public function updateRainfall(int $id, array $body): array
    {
        $existing = $this->rainfallById($id);
        $this->assertFresh($existing, $body);
        $data = $this->rainfallInput($body, $existing);
        $stmt = $this->pdo->prepare(
            "UPDATE `{$this->rainfall}` SET rain_date = ?, amount_mm = ?, area_id = ?, note = ?, version = version + 1
             WHERE id = ? AND farm_id = ?"
        );
        $stmt->execute([$data['rain_date'], $data['amount_mm'], $data['area_id'], $data['note'], $id, $this->farmId]);
        return $this->rainfallById($id);
    }

    public function deleteRainfall(int $id): void
    {
        $stmt = $this->pdo->prepare("DELETE FROM `{$this->rainfall}` WHERE id = ? AND farm_id = ?");
        $stmt->execute([$id, $this->farmId]);
        if ($stmt->rowCount() === 0) {
            throw new FarmStoreError(404, 'Rain record not found.');
        }
    }

    public function rainfallSummary(?int $areaId = null, ?string $since = null): array
    {
        $sql = "SELECT COALESCE(SUM(amount_mm), 0) AS mm, COUNT(DISTINCT rain_date) AS days FROM `{$this->rainfall}` WHERE farm_id = ?";
        $params = [$this->farmId];
        if ($areaId !== null && $areaId > 0) {
            $sql .= ' AND (area_id IS NULL OR area_id = ?)';
            $params[] = $areaId;
        }
        if ($since !== null && $since !== '') {
            $sql .= ' AND rain_date >= ?';
            $params[] = $since;
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch() ?: [];
        return ['mm' => round((float) ($row['mm'] ?? 0), 1), 'days' => (int) ($row['days'] ?? 0), 'since' => $since];
    }

    /** Monthly rain totals for the whole farm and each area. */
    public function rainReport(?string $from = null, ?string $to = null): array
    {
        $dateCheck = static function (?string $value, string $label): ?string {
            $value = $value === null ? '' : trim($value);
            if ($value === '') {
                return null;
            }
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
            if (!$parsed || $parsed->format('Y-m-d') !== $value) {
                throw new FarmStoreError(400, 'Use a valid ' . $label . ' date in YYYY-MM-DD form.');
            }
            return $value;
        };
        $from = $dateCheck($from, 'start');
        $to = $dateCheck($to, 'end');
        $today = $this->farmToday();
        if ($to === null) {
            $to = $today;
        }
        if ($from === null) {
            $from = (new DateTimeImmutable($to))
                ->modify('first day of this month')
                ->modify('-11 months')
                ->format('Y-m-d');
        }
        if ($from > $to) {
            throw new FarmStoreError(400, 'The start date must be on or before the end date.');
        }
        $sql = "SELECT COALESCE(r.rain_date, DATE(r.created_at)) AS day, r.area_id, SUM(r.amount_mm) AS mm
                FROM `{$this->rainfall}` r
                WHERE r.farm_id = ?
                    AND COALESCE(r.rain_date, DATE(r.created_at)) >= ?
                    AND COALESCE(r.rain_date, DATE(r.created_at)) <= ?
                GROUP BY day, r.area_id ORDER BY day ASC";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$this->farmId, $from, $to]);
        $areaInfo = [];
        foreach ($this->features() as $featureRow) {
            if ($this->shareLayers === null && ($featureRow['geometry_type'] ?? '') === 'line') {
                continue;
            }
            $areaInfo[(int) $featureRow['id']] = (string) $featureRow['name'];
        }
        $farmMonthly = [];
        $wideMonthly = [];
        $areaMonthly = [];
        foreach ($stmt->fetchAll() as $row) {
            $day = (string) $row['day'];
            $month = substr($day, 0, 7);
            $amount = (float) $row['mm'];
            $farmMonthly[$month]['mm'] = ($farmMonthly[$month]['mm'] ?? 0.0) + $amount;
            $farmMonthly[$month]['days'][$day] = true;
            if ($row['area_id'] === null) {
                $wideMonthly[$month]['mm'] = ($wideMonthly[$month]['mm'] ?? 0.0) + $amount;
                $wideMonthly[$month]['days'][$day] = true;
                continue;
            }
            $areaId = (int) $row['area_id'];
            if (!isset($areaInfo[$areaId])) {
                continue;
            }
            $areaMonthly[$month][$areaId]['mm'] = ($areaMonthly[$month][$areaId]['mm'] ?? 0.0) + $amount;
            $areaMonthly[$month][$areaId]['days'][$day] = true;
        }
        $months = [];
        $cursor = new DateTimeImmutable(substr($from, 0, 7) . '-01');
        $last = new DateTimeImmutable(substr($to, 0, 7) . '-01');
        while ($cursor <= $last) {
            $months[] = $cursor->format('Y-m');
            $cursor = $cursor->modify('+1 month');
        }
        $areaTotals = [];
        foreach ($areaInfo as $areaId => $areaName) {
            $areaTotals[$areaId] = ['area_id' => $areaId, 'area_name' => $areaName, 'mm' => 0.0, 'days' => []];
        }
        $monthRows = [];
        foreach ($months as $month) {
            $wide = $wideMonthly[$month] ?? ['mm' => 0.0, 'days' => []];
            $monthAreas = [];
            foreach ($areaTotals as $areaId => &$total) {
                $own = $areaMonthly[$month][$areaId] ?? ['mm' => 0.0, 'days' => []];
                $mm = round(((float) $wide['mm']) + ((float) $own['mm']), 1);
                $days = $wide['days'] + $own['days'];
                $monthAreas[] = [
                    'area_id' => $areaId,
                    'area_name' => $total['area_name'],
                    'mm' => $mm,
                    'days' => count($days),
                ];
                $total['mm'] = round(((float) $total['mm']) + $mm, 1);
                $total['days'] = $total['days'] + $days;
            }
            unset($total);
            $monthRows[] = [
                'month' => $month,
                'farm_mm' => round((float) ($farmMonthly[$month]['mm'] ?? 0.0), 1),
                'farm_days' => count($farmMonthly[$month]['days'] ?? []),
                'areas' => $monthAreas,
            ];
        }
        $areaList = [];
        foreach ($areaTotals as $total) {
            $areaList[] = [
                'area_id' => $total['area_id'],
                'area_name' => $total['area_name'],
                'mm' => round((float) $total['mm'], 1),
                'days' => count($total['days']),
            ];
        }
        usort($areaList, static fn (array $a, array $b): int => $b['mm'] <=> $a['mm'] ?: strcmp($a['area_name'], $b['area_name']));
        $allDays = [];
        foreach ($farmMonthly as $entry) {
            $allDays += $entry['days'];
        }
        return [
            'from' => $from,
            'to' => $to,
            'months' => $monthRows,
            'areas' => $areaList,
            'totals' => [
                'farm_mm' => round(array_sum(array_column($monthRows, 'farm_mm')), 1),
                'farm_days' => count($allDays),
            ],
        ];
    }

    /* ------------------------- API tokens and webhooks ---------------------- */

    public function apiTokens(): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, label, created_by, scope, expires_at, last_used_at, last_used_ip, revoked_at, created_at
             FROM `{$this->apiTokens}` WHERE farm_id = ? ORDER BY id DESC"
        );
        $stmt->execute([$this->farmId]);
        $now = gmdate('Y-m-d H:i:s');
        return array_map(static function (array $row) use ($now): array {
            $expired = $row['expires_at'] !== null && (string) $row['expires_at'] < $now;
            return [
                'id' => (int) $row['id'],
                'label' => (string) $row['label'],
                'created_by' => (string) $row['created_by'],
                'scope' => (string) ($row['scope'] ?? 'read'),
                'expires_at' => $row['expires_at'],
                'last_used_at' => $row['last_used_at'],
                'last_used_ip' => (string) ($row['last_used_ip'] ?? ''),
                'revoked_at' => $row['revoked_at'],
                'expired' => $expired,
                'active' => $row['revoked_at'] === null && !$expired,
                'created_at' => $row['created_at'],
            ];
        }, $stmt->fetchAll());
    }

    public function createApiToken(string $label, string $createdBy = '', string $scope = 'read', ?string $expiresAt = null): array
    {
        $label = mb_substr(trim($label), 0, 120);
        if ($label === '') {
            $label = 'API token';
        }
        $scope = strtolower(trim($scope));
        if (!in_array($scope, ['read', 'write'], true)) {
            throw new FarmStoreError(400, 'Choose read or write for the token scope.');
        }
        $expires = null;
        if ($expiresAt !== null && trim($expiresAt) !== '') {
            $date = trim($expiresAt);
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
            if (!$parsed || $parsed->format('Y-m-d') !== $date) {
                throw new FarmStoreError(400, 'Use a valid expiry date in YYYY-MM-DD form.');
            }
            if ($date < $this->farmToday()) {
                throw new FarmStoreError(400, 'The expiry date must be today or later.');
            }
            $expires = $date . ' 23:59:59';
        }
        $token = 'farm_' . bin2hex(random_bytes(24));
        $hash = hash('sha256', $token);
        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$this->apiTokens}` (farm_id, label, token_hash, created_by, scope, expires_at) VALUES (?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([$this->farmId, $label, $hash, mb_substr(trim($createdBy), 0, 120), $scope, $expires]);
        return [
            'id' => (int) $this->pdo->lastInsertId(),
            'label' => $label,
            'token' => $token,
            'scope' => $scope,
            'expires_at' => $expires,
            'active' => true,
        ];
    }

    public function revokeApiToken(int $id): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE `{$this->apiTokens}` SET revoked_at = NOW() WHERE id = ? AND farm_id = ? AND revoked_at IS NULL"
        );
        $stmt->execute([$id, $this->farmId]);
        if ($stmt->rowCount() === 0) {
            throw new FarmStoreError(404, 'API token not found.');
        }
    }

    public function authenticateApiToken(string $token): ?array
    {
        if ($token === '' || strlen($token) > 200) {
            return null;
        }
        $hash = hash('sha256', $token);
        $stmt = $this->pdo->prepare(
            "SELECT id, farm_id, label, scope, expires_at FROM `{$this->apiTokens}` WHERE token_hash = ? AND revoked_at IS NULL"
        );
        $stmt->execute([$hash]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            return null;
        }
        if ($row['expires_at'] !== null && (string) $row['expires_at'] < gmdate('Y-m-d H:i:s')) {
            return null;
        }
        $farmId = (int) $row['farm_id'];
        $farmStmt = $this->pdo->prepare("SELECT COUNT(*) FROM `{$this->farms}` WHERE id = ? AND archived_at IS NULL");
        $farmStmt->execute([$farmId]);
        if ((int) $farmStmt->fetchColumn() === 0) {
            return null;
        }
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $touch = $this->pdo->prepare("UPDATE `{$this->apiTokens}` SET last_used_at = NOW(), last_used_ip = ? WHERE id = ?");
        $touch->execute([mb_substr($ip, 0, 64), (int) $row['id']]);
        return [
            'id' => (int) $row['id'],
            'farm_id' => $farmId,
            'label' => (string) $row['label'],
            'scope' => (string) ($row['scope'] ?? 'read'),
        ];
    }

    public function webhooks(): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, label, url, secret, secret_rotated_at, active, last_status, last_called_at, created_at
             FROM `{$this->webhooks}` WHERE farm_id = ? ORDER BY id DESC"
        );
        $stmt->execute([$this->farmId]);
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'label' => (string) $row['label'],
            'url' => (string) $row['url'],
            'secret' => (string) $row['secret'],
            'secret_rotated_at' => $row['secret_rotated_at'] ?? null,
            'active' => (bool) $row['active'],
            'last_status' => (int) $row['last_status'],
            'last_called_at' => $row['last_called_at'],
            'created_at' => $row['created_at'],
        ], $stmt->fetchAll());
    }

    private function webhookUrl(mixed $url): string
    {
        $url = trim((string) $url);
        $parts = parse_url($url);
        if ($url === '' || strlen($url) > 500 || !is_array($parts)
            || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            || trim((string) ($parts['host'] ?? '')) === '') {
            throw new FarmStoreError(400, 'Enter a full http or https webhook URL.');
        }
        return $url;
    }

    private function privateWebhookIp(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    /** Refuse webhook links that point at this server, local names or private networks. */
    private function assertSafeWebhookUrl(mixed $url): string
    {
        $url = $this->webhookUrl($url);
        // Local checks start their own webhook receiver on 127.0.0.1. Production
        // leaves this unset so only public links are allowed.
        if (getenv('FARM_WEBHOOK_ALLOW_PRIVATE') === '1') {
            return $url;
        }
        $host = strtolower(trim((string) parse_url($url, PHP_URL_HOST), '[]'));
        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            throw new FarmStoreError(400, 'Enter a public webhook link. Links to this server or a private network are not allowed.');
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            if ($this->privateWebhookIp($host)) {
                throw new FarmStoreError(400, 'Enter a public webhook link. Links to this server or a private network are not allowed.');
            }
            return $url;
        }
        $addresses = [];
        $v4 = @gethostbynamel($host);
        if (is_array($v4)) {
            $addresses = array_merge($addresses, $v4);
        }
        if (function_exists('dns_get_record')) {
            $records = @dns_get_record($host, DNS_A | DNS_AAAA);
            if (is_array($records)) {
                foreach ($records as $record) {
                    if (!empty($record['ip'])) {
                        $addresses[] = (string) $record['ip'];
                    }
                    if (!empty($record['ipv6'])) {
                        $addresses[] = (string) $record['ipv6'];
                    }
                }
            }
        }
        foreach (array_unique($addresses) as $address) {
            if ($this->privateWebhookIp((string) $address)) {
                throw new FarmStoreError(400, 'Enter a public webhook link. Links to this server or a private network are not allowed.');
            }
        }
        return $url;
    }

    public function createWebhook(array $body): array
    {
        $label = mb_substr(trim((string) ($body['label'] ?? '')), 0, 120) ?: 'Webhook';
        $url = $this->assertSafeWebhookUrl($body['url'] ?? '');
        $secret = bin2hex(random_bytes(20));
        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$this->webhooks}` (farm_id, label, url, secret) VALUES (?, ?, ?, ?)"
        );
        $stmt->execute([$this->farmId, $label, $url, $secret]);
        $id = (int) $this->pdo->lastInsertId();
        foreach ($this->webhooks() as $hook) {
            if ($hook['id'] === $id) {
                return $hook;
            }
        }
        throw new FarmStoreError(500, 'The webhook could not be read back.');
    }

    public function updateWebhook(int $id, array $body): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, active, label, url FROM `{$this->webhooks}` WHERE id = ? AND farm_id = ?"
        );
        $stmt->execute([$id, $this->farmId]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            throw new FarmStoreError(404, 'Webhook not found.');
        }
        $label = array_key_exists('label', $body) ? (mb_substr(trim((string) $body['label']), 0, 120) ?: 'Webhook') : (string) $row['label'];
        $url = array_key_exists('url', $body) ? $this->assertSafeWebhookUrl($body['url']) : (string) $row['url'];
        $active = array_key_exists('active', $body) ? (!empty($body['active']) ? 1 : 0) : (int) $row['active'];
        if (!empty($body['rotate_secret'])) {
            $secret = bin2hex(random_bytes(20));
            $update = $this->pdo->prepare(
                "UPDATE `{$this->webhooks}` SET label = ?, url = ?, active = ?, secret = ?, secret_rotated_at = NOW() WHERE id = ? AND farm_id = ?"
            );
            $update->execute([$label, $url, $active, $secret, $id, $this->farmId]);
        } else {
            $update = $this->pdo->prepare(
                "UPDATE `{$this->webhooks}` SET label = ?, url = ?, active = ? WHERE id = ? AND farm_id = ?"
            );
            $update->execute([$label, $url, $active, $id, $this->farmId]);
        }
        foreach ($this->webhooks() as $hook) {
            if ($hook['id'] === $id) {
                return $hook;
            }
        }
        throw new FarmStoreError(500, 'The webhook could not be read back.');
    }

    public function deleteWebhook(int $id): void
    {
        $stmt = $this->pdo->prepare("DELETE FROM `{$this->webhooks}` WHERE id = ? AND farm_id = ?");
        $stmt->execute([$id, $this->farmId]);
        if ($stmt->rowCount() === 0) {
            throw new FarmStoreError(404, 'Webhook not found.');
        }
    }

    /** Send a signed change event to every active webhook for this farm. */
    public function fireWebhooks(string $resource, string $method): void
    {
        if ($this->farmId <= 0 || $resource === 'webhooks' || $resource === 'api-tokens') {
            return;
        }
        $stmt = $this->pdo->prepare("SELECT id, url, secret FROM `{$this->webhooks}` WHERE farm_id = ? AND active = 1");
        $stmt->execute([$this->farmId]);
        $hooks = $stmt->fetchAll();
        if (!$hooks) {
            return;
        }
        $payload = [
            'event' => $resource . '.' . strtolower($method),
            'resource' => $resource,
            'method' => $method,
            'farm_id' => $this->farmId,
            'actor' => $this->actor,
            'at' => gmdate('c'),
        ];
        $body = (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $mark = $this->pdo->prepare(
            "UPDATE `{$this->webhooks}` SET last_status = ?, last_called_at = NOW() WHERE id = ?"
        );
        foreach ($hooks as $hook) {
            $headers = [
                'Content-Type: application/json',
                'User-Agent: AgronomyTas-Webhook/1',
                'X-Farm-Event: ' . $payload['event'],
                'X-Farm-Signature: sha256=' . hash_hmac('sha256', $body, (string) $hook['secret']),
            ];
            try {
                $safeUrl = $this->assertSafeWebhookUrl((string) $hook['url']);
            } catch (Throwable) {
                $mark->execute([0, (int) $hook['id']]);
                continue;
            }
            [$status, $error] = $this->httpRequest('POST', $safeUrl, $body, $headers, 2);
            $mark->execute([$status > 0 ? $status : 0, (int) $hook['id']]);
        }
    }

    /* -------------------------- notification alerts ------------------------ */

    private function stockDigestItems(string $kind, string $today, string $soon): array
    {
        $rows = $kind === 'chemical' ? $this->chemicals() : $this->feedStock();
        $items = [];
        $feed = $kind === 'feed';
        foreach ($rows as $row) {
            $expiry = $row['expiry_on'];
            if ($expiry !== null && $expiry <= $soon) {
                $items[] = [
                    'kind' => $kind,
                    'title' => $row['name'] . ($feed
                        ? ($expiry < $today ? ' is past its best before date' : ' best before ' . $expiry)
                        : ($expiry < $today ? ' is expired' : ' expires ' . $expiry)),
                    'detail' => 'Batch ' . ($row['batch'] !== '' ? $row['batch'] : 'not set') . ' · ' . ($feed ? 'best before ' : 'expiry ') . $expiry,
                    'date' => max($expiry, $today),
                ];
            }
            if ($row['low_level'] > 0 && $row['quantity'] <= $row['low_level']) {
                $items[] = [
                    'kind' => $kind,
                    'title' => $row['name'] . ' is low on stock',
                    'detail' => rtrim(rtrim(number_format($row['quantity'], 2, '.', ''), '0'), '.') . ' ' . $row['unit'] . ' left · low level ' . rtrim(rtrim(number_format($row['low_level'], 2, '.', ''), '0'), '.') . ' ' . $row['unit'],
                    'date' => $today,
                ];
            }
        }
        return $items;
    }

    /** Open sensor alerts and sensor health warnings for the worklist and digest. */
    public function sensorDigestItems(?string $today = null): array
    {
        $today = $today ?? gmdate('Y-m-d');
        $items = [];
        foreach ($this->sensorAlerts(null, 'open', 0) as $alert) {
            if (!empty($alert['snoozed'])) {
                continue;
            }
            $items[] = [
                'kind' => 'sensor',
                'sensor_id' => (int) $alert['sensor_id'],
                'title' => 'Sensor alert: ' . $alert['sensor_name'] . ' ' . $alert['metric'],
                'detail' => trim($alert['message'] . ' · ' . $alert['device_id'], ' ·'),
                'date' => substr((string) ($alert['triggered_at'] ?? $today), 0, 10) ?: $today,
            ];
        }
        foreach ($this->sensors() as $sensor) {
            foreach (is_array($sensor['health'] ?? null) ? $sensor['health'] : [] as $warning) {
                $items[] = [
                    'kind' => 'sensor',
                    'sensor_id' => (int) $sensor['id'],
                    'title' => 'Sensor ' . $sensor['name'] . ': ' . $warning['label'],
                    'detail' => 'Device ' . $sensor['device_id'],
                    'date' => $today,
                ];
            }
        }
        return $items;
    }

    /** Due items. $weather is 'none', 'cache' for a fresh saved forecast, or 'fetch'. */
    public function notificationDigest(?string $today = null, string $weather = 'none'): array
    {
        $today = $today ?? $this->farmToday();
        $soon = (new DateTimeImmutable($today))->modify('+7 days')->format('Y-m-d');
        $tomorrow = (new DateTimeImmutable($today))->modify('+1 day')->format('Y-m-d');
        $items = [];
        foreach ($this->reminders() as $reminder) {
            if (!empty($reminder['done']) || empty($reminder['due_on']) || $reminder['due_on'] > $tomorrow) {
                continue;
            }
            $items[] = [
                'kind' => 'reminder',
                'title' => (string) $reminder['title'],
                'detail' => 'Due ' . $reminder['due_on'],
                'date' => $reminder['due_on'],
            ];
        }
        $animalNames = [];
        foreach ($this->livestock() as $animal) {
            $animalNames[(int) $animal['id']] = $this->animalLabel($animal);
        }
        foreach ($this->animalRecords() as $record) {
            if ($record['kind'] !== 'treatment') {
                continue;
            }
            $dates = [
                'All' => $record['withdrawal_until'] ?? null,
                'Meat' => $record['meat_withdrawal_until'] ?? null,
                'Milk' => $record['milk_withdrawal_until'] ?? null,
            ];
            $byDate = [];
            foreach ($dates as $label => $date) {
                if ($date === null || $date < $today || $date > $soon) {
                    continue;
                }
                $byDate[$date][] = $label;
            }
            $animalName = $animalNames[(int) $record['animal_id']] ?? (string) $record['animal_eid'];
            foreach ($byDate as $date => $labels) {
                $scopes = array_values(array_diff(array_unique($labels), ['All']));
                $items[] = [
                    'kind' => 'withdrawal',
                    'title' => $animalName . ' withdrawal ends ' . $date,
                    'detail' => trim(($scopes ? implode(' and ', $scopes) . ' · ' : '') . $record['medicine'] . ' · until ' . $date, ' ·'),
                    'date' => $date,
                ];
            }
        }
        foreach ($this->features() as $area) {
            if (empty($area['rest_since']) || empty($area['rest_days'])) {
                continue;
            }
            $until = (new DateTimeImmutable((string) $area['rest_since']))->modify('+' . (int) $area['rest_days'] . ' days')->format('Y-m-d');
            if ($until < $today || $until > $soon) {
                continue;
            }
            $items[] = [
                'kind' => 'rest',
                'title' => $area['name'] . ' rest ends ' . $until,
                'detail' => 'Resting since ' . $area['rest_since'] . ' · rest until ' . $until,
                'date' => $until,
            ];
        }
        foreach ($this->livestock() as $animal) {
            if (($animal['status'] ?? 'active') !== 'active' || $animal['area_id'] === null || empty($animal['area_since'])) {
                continue;
            }
            $area = $this->feature((int) $animal['area_id']);
            if (!$area || empty($area['grazing_days'])) {
                continue;
            }
            $days = (int) (new DateTimeImmutable($today))->diff(new DateTimeImmutable((string) $animal['area_since']))->days;
            if ($days < (int) $area['grazing_days']) {
                continue;
            }
            $items[] = [
                'kind' => 'grazing',
                'title' => $this->animalLabel($animal) . ' is over grazing days',
                'detail' => $area['name'] . ' · ' . $days . ' of ' . (int) $area['grazing_days'] . ' days',
                'date' => $today,
            ];
        }
        $backupError = (string) ($this->metaGet('auto_backup_error:' . $this->farmId) ?? '');
        $remoteError = (string) ($this->metaGet('auto_backup_remote_error:' . $this->farmId) ?? '');
        if ($backupError !== '' || $remoteError !== '') {
            $items[] = [
                'kind' => 'backup',
                'title' => 'Backup problem needs attention',
                'detail' => trim($backupError !== '' ? $backupError : $remoteError),
                'date' => $today,
            ];
        }
        foreach ($this->openIssues() as $issue) {
            $date = (string) ($issue['record_date'] ?? $today);
            $items[] = [
                'kind' => 'issue',
                'title' => 'Open issue: ' . (string) ($issue['feature_name'] ?? 'Area'),
                'detail' => trim(($issue['issue_type'] ?? 'Issue') . ' · ' . ($issue['severity'] ?? '') . ' · ' . ($issue['note'] ?? ''), ' ·'),
                'date' => $date,
            ];
        }
        $items = array_merge(
            $items,
            $this->stockDigestItems('chemical', $today, $soon),
            $this->stockDigestItems('feed', $today, $soon),
            $this->equipmentAlerts($today),
            $this->sensorDigestItems($today),
        );
        foreach ($this->weatherNotificationItems($today, $weather) as $item) {
            $items[] = $item;
        }
        return $items;
    }

    /** Read a fresh saved forecast for this farm without calling the provider. */
    private function freshCachedWeatherForecast(): ?array
    {
        try {
            [$lat, $lng] = $this->weatherCoordinates();
        } catch (FarmStoreError) {
            return null;
        }
        [$forecast, $cachedAt] = $this->weatherSavedForecast($lat, $lng);
        if ($forecast === null || $cachedAt <= 0 || $cachedAt + $this->weatherCacheSeconds() <= time()) {
            return null;
        }
        return $forecast;
    }

    /** High weather alerts and farm advice for the reminder digest. */
    private function weatherNotificationItems(string $today, string $weather): array
    {
        if ($weather === 'none' || $this->weatherKey() === '') {
            return [];
        }
        if ($weather === 'cache') {
            $forecast = $this->freshCachedWeatherForecast();
            if ($forecast === null) {
                return [];
            }
        } else {
            try {
                $forecast = $this->weatherForecast();
            } catch (Throwable) {
                return [];
            }
        }
        $items = [];
        foreach (is_array($forecast['alerts'] ?? null) ? $forecast['alerts'] : [] as $alert) {
            if (!is_array($alert) || ($alert['level'] ?? '') !== 'high') {
                continue;
            }
            $title = trim((string) ($alert['title'] ?? ''));
            if ($title === '') {
                continue;
            }
            $detail = trim((string) ($alert['detail'] ?? ''));
            $official = !empty($alert['official']);
            $items[] = [
                'kind' => 'weather',
                'title' => ($official ? 'Official weather warning: ' : 'Weather advice: ') . $title,
                'detail' => $official ? $detail : trim($detail . ' Forecast advice, not an official warning.'),
                'date' => $today,
            ];
        }
        return $items;
    }

    /** Save one channel result for the alert log. */
    private function recordNotificationDelivery(string $channel, string $status, string $error, int $count): void
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$this->notificationDeliveries}` (farm_id, channel, status, error, item_count) VALUES (?, ?, ?, ?, ?)"
        );
        $stmt->execute([
            $this->farmId,
            mb_substr($channel, 0, 16),
            mb_substr($status, 0, 16),
            mb_substr($error, 0, 500),
            max(0, $count),
        ]);
    }

    private function recordNotificationRun(bool $ok, string $error = ''): void
    {
        $this->metaSet('notify_run_at:' . $this->farmId, gmdate('c'));
        $this->metaSet('notify_run_ok:' . $this->farmId, $ok ? '1' : '0');
        if ($ok) {
            $this->metaDelete('notify_run_error:' . $this->farmId);
        } else {
            $this->metaSet('notify_run_error:' . $this->farmId, mb_substr($error !== '' ? $error : 'The reminder alert run failed.', 0, 255));
        }
    }

    /** Active users with an email or webhook alert option for this farm. */
    private function notificationUserRecipients(): array
    {
        $result = ['email' => [], 'webhook' => []];
        $stmt = $this->pdo->query(
            "SELECT `id`, `username`, `name`, `email`, `farms`, `notify`, `webhook_url`
             FROM `{$this->users}` WHERE `active` = 1 ORDER BY `id`"
        );
        foreach ($stmt->fetchAll() as $row) {
            $rawFarms = trim((string) ($row['farms'] ?? ''));
            if ($rawFarms !== '*') {
                $decoded = json_decode($rawFarms, true);
                $farms = is_array($decoded) ? array_map('intval', $decoded) : [];
                if (!in_array($this->farmId, $farms, true)) {
                    continue;
                }
            }
            $map = json_decode((string) ($row['notify'] ?? ''), true);
            if (!is_array($map)) {
                continue;
            }
            $channels = $map[(string) $this->farmId] ?? $map[$this->farmId] ?? null;
            if (!is_array($channels)) {
                continue;
            }
            $wantsEmail = in_array('email', $channels, true) || !empty($channels['email']);
            $wantsWebhook = in_array('webhook', $channels, true) || !empty($channels['webhook']);
            $name = trim((string) ($row['name'] ?? ''));
            if ($name === '') {
                $name = (string) ($row['username'] ?? '');
            }
            $email = trim((string) ($row['email'] ?? ''));
            if ($wantsEmail && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
                $result['email'][] = ['email' => $email, 'name' => $name];
            }
            $url = trim((string) ($row['webhook_url'] ?? ''));
            if ($wantsWebhook && filter_var($url, FILTER_VALIDATE_URL) !== false
                && in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)) {
                $result['webhook'][] = ['url' => $url, 'name' => $name];
            }
        }
        return $result;
    }

    public function notificationStatus(): array
    {
        $settings = is_array($this->settings['notifications'] ?? null) ? $this->settings['notifications'] : [];
        $email = trim((string) ($settings['email_to'] ?? ''));
        $webhook = trim((string) ($settings['webhook_url'] ?? ''));
        $userRecipients = $this->notificationUserRecipients();
        $emailReady = $email !== '' || $userRecipients['email'] !== [];
        $webhookReady = $webhook !== '' || $userRecipients['webhook'] !== [];
        $items = $this->notificationDigest(null, 'cache');
        $deliveries = $this->pdo->prepare(
            "SELECT id, channel, status, error, item_count, created_at FROM `{$this->notificationDeliveries}`
             WHERE farm_id = ? ORDER BY id DESC LIMIT 10"
        );
        $deliveries->execute([$this->farmId]);
        $recent = array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'channel' => (string) $row['channel'],
            'status' => (string) $row['status'],
            'error' => (string) $row['error'],
            'item_count' => (int) $row['item_count'],
            'created_at' => $row['created_at'],
        ], $deliveries->fetchAll());
        $channels = [
            'webhook' => ['status' => 'none', 'error' => '', 'at' => null],
            'email' => ['status' => 'none', 'error' => '', 'at' => null],
        ];
        foreach ($recent as $row) {
            $name = $row['channel'];
            if (!isset($channels[$name]) || $channels[$name]['status'] !== 'none') {
                continue;
            }
            $channels[$name] = ['status' => $row['status'], 'error' => $row['error'], 'at' => $row['created_at']];
        }
        $configured = $emailReady || $webhookReady;
        $lastRunAt = $this->metaGet('notify_run_at:' . $this->farmId);
        $lastRunOkRaw = $this->metaGet('notify_run_ok:' . $this->farmId);
        $lastRunOk = $lastRunOkRaw === null ? null : $lastRunOkRaw === '1';
        $warnings = [];
        if ($configured) {
            $runTime = $lastRunAt !== null ? strtotime($lastRunAt) : false;
            if ($lastRunAt === null || $runTime === false || $runTime < time() - 36 * 3600) {
                $warnings[] = 'The reminder alert job has not run in the last 36 hours.';
            }
            if ($lastRunOk === false) {
                $warnings[] = 'The last reminder alert run failed.';
            }
        }
        $warning = implode(' ', $warnings);
        $emailKeys = [];
        if ($email !== '') {
            $emailKeys[strtolower($email)] = true;
        }
        foreach ($userRecipients['email'] as $recipient) {
            $emailKeys[strtolower((string) $recipient['email'])] = true;
        }
        $webhookKeys = [];
        if ($webhook !== '') {
            $webhookKeys[$webhook] = true;
        }
        foreach ($userRecipients['webhook'] as $recipient) {
            $webhookKeys[(string) $recipient['url']] = true;
        }
        return [
            'configured' => $configured,
            'email' => $emailReady,
            'webhook' => $webhookReady,
            'email_recipients' => count($emailKeys),
            'webhook_recipients' => count($webhookKeys),
            'last_sent_at' => $this->metaGet('notify_sent_at:' . $this->farmId),
            'last_error' => $this->metaGet('notify_error:' . $this->farmId) ?? '',
            'last_run_at' => $lastRunAt,
            'last_run_ok' => $lastRunOk,
            'last_run_error' => $this->metaGet('notify_run_error:' . $this->farmId) ?? '',
            'warning' => $warning,
            'digest' => $items,
            'count' => count($items),
            'channels' => $channels,
            'recent_deliveries' => $recent,
        ];
    }

    /** Channels whose latest attempt failed, or both channels when none did. */
    private function failedNotificationChannels(): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT channel, status FROM `{$this->notificationDeliveries}` WHERE farm_id = ? ORDER BY id DESC LIMIT 10"
        );
        $stmt->execute([$this->farmId]);
        $latest = [];
        foreach ($stmt->fetchAll() as $row) {
            $name = (string) $row['channel'];
            if (!isset($latest[$name])) {
                $latest[$name] = (string) $row['status'];
            }
        }
        $failed = [];
        foreach (['webhook', 'email'] as $name) {
            if (($latest[$name] ?? '') === 'failed') {
                $failed[] = $name;
            }
        }
        return $failed ?: ['webhook', 'email'];
    }

    public function sendNotifications(bool $force = false, ?array $channels = null, bool $retryFailed = false): array
    {
        $settings = is_array($this->settings['notifications'] ?? null) ? $this->settings['notifications'] : [];
        $email = trim((string) ($settings['email_to'] ?? ''));
        $webhook = trim((string) ($settings['webhook_url'] ?? ''));
        $userRecipients = $this->notificationUserRecipients();
        $emailReady = $email !== '' || $userRecipients['email'] !== [];
        $webhookReady = $webhook !== '' || $userRecipients['webhook'] !== [];
        if (!$emailReady && !$webhookReady) {
            throw new FarmStoreError(400, 'Add a notification email or webhook, or turn on alerts in a user account, first.');
        }
        if ($retryFailed && $channels === null) {
            $channels = $this->failedNotificationChannels();
        }
        $requested = null;
        if ($channels !== null) {
            $requested = [];
            foreach ($channels as $name) {
                if (is_string($name) && in_array($name, ['webhook', 'email'], true) && !in_array($name, $requested, true)) {
                    $requested[] = $name;
                }
            }
            if (!$requested) {
                throw new FarmStoreError(400, 'Choose webhook or email for the alert.');
            }
        }
        // Only a valid request counts as a run. A rejected request leaves the last run state.
        $this->recordNotificationRun(false, 'The reminder alert run did not finish.');
        $sentOn = $this->metaGet('notify_sent_on:' . $this->farmId);
        if (!$force && $requested === null && $sentOn === $this->farmToday()) {
            $this->recordNotificationRun(true);
            return ['sent' => false, 'skipped' => true, 'reason' => 'Already sent today', 'count' => 0];
        }
        $items = $this->notificationDigest(null, 'fetch');
        if (!$items && !$force && $requested === null) {
            $this->recordNotificationRun(true);
            return ['sent' => false, 'skipped' => true, 'reason' => 'No due items', 'count' => 0];
        }
        $lines = [];
        foreach ($items as $item) {
            $lines[] = '- ' . $item['title'] . ($item['detail'] !== '' ? ': ' . $item['detail'] : '');
        }
        if (!$lines) {
            $lines[] = '- Test message from ' . $this->farmName();
        }
        $text = $this->farmName() . " daily farm digest\n\n" . implode("\n", $lines);
        $errors = [];
        $sentAny = false;
        $results = [
            'webhook' => ['status' => 'skipped', 'error' => ''],
            'email' => ['status' => 'skipped', 'error' => ''],
        ];
        $wanted = static fn (string $name): bool => $requested === null || in_array($name, $requested, true);
        if ($wanted('webhook')) {
            $endpoints = [];
            $seenUrls = [];
            if ($webhook !== '') {
                $endpoints[] = ['url' => $webhook, 'name' => '', 'check' => false];
                $seenUrls[$webhook] = true;
            }
            foreach ($userRecipients['webhook'] as $recipient) {
                $url = (string) $recipient['url'];
                if (isset($seenUrls[$url])) {
                    continue;
                }
                $seenUrls[$url] = true;
                $endpoints[] = ['url' => $url, 'name' => (string) $recipient['name'], 'check' => true];
            }
            if ($endpoints === []) {
                $results['webhook'] = ['status' => 'skipped', 'error' => 'Webhook address is not set.'];
                if ($requested !== null) {
                    $errors[] = 'Webhook failed: address is not set.';
                }
            } else {
                $headers = ['Content-Type: application/json', 'User-Agent: AgronomyTas-Notify/1'];
                $token = trim((string) ($settings['webhook_token'] ?? ''));
                if ($token !== '') {
                    $headers[] = 'Authorization: Bearer ' . $token;
                }
                $failures = [];
                $okCount = 0;
                foreach ($endpoints as $endpoint) {
                    try {
                        $url = $endpoint['check'] ? $this->assertSafeWebhookUrl($endpoint['url']) : $endpoint['url'];
                    } catch (Throwable $error) {
                        $label = $endpoint['name'] !== '' ? $endpoint['name'] . ': ' : '';
                        $failures[] = $label . $error->getMessage();
                        continue;
                    }
                    $body = (string) json_encode([
                        'farm_id' => $this->farmId,
                        'farm_name' => $this->farmName(),
                        'recipient' => $endpoint['name'],
                        'text' => $text,
                        'items' => $items,
                        'at' => gmdate('c'),
                    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                    [$status, $error] = $this->httpRequest('POST', $url, $body, $headers, 5);
                    if ($status >= 200 && $status < 300) {
                        $okCount++;
                    } else {
                        $message = $error !== '' ? $error : 'HTTP ' . $status;
                        $label = $endpoint['name'] !== '' ? $endpoint['name'] . ': ' : '';
                        $failures[] = $label . $message;
                    }
                }
                if ($failures) {
                    $message = implode('; ', $failures);
                    $errors[] = 'Webhook failed: ' . $message;
                    $results['webhook'] = ['status' => 'failed', 'error' => $message];
                    $this->recordNotificationDelivery('webhook', 'failed', $message, count($items));
                    if ($okCount > 0) {
                        $sentAny = true;
                    }
                } else {
                    $sentAny = true;
                    $results['webhook'] = ['status' => 'sent', 'error' => ''];
                    $this->recordNotificationDelivery('webhook', 'sent', '', count($items));
                }
            }
        }
        if ($wanted('email')) {
            $emailRecipients = [];
            $seenEmails = [];
            if ($email !== '') {
                $emailRecipients[] = ['email' => $email, 'name' => ''];
                $seenEmails[strtolower($email)] = true;
            }
            foreach ($userRecipients['email'] as $recipient) {
                $key = strtolower((string) $recipient['email']);
                if (isset($seenEmails[$key])) {
                    continue;
                }
                $seenEmails[$key] = true;
                $emailRecipients[] = $recipient;
            }
            if ($emailRecipients === []) {
                $results['email'] = ['status' => 'skipped', 'error' => 'Email address is not set.'];
                if ($requested !== null) {
                    $errors[] = 'Email failed: address is not set.';
                }
            } else {
                $subject = $this->farmName() . ' daily farm digest';
                $failures = [];
                $okCount = 0;
                foreach ($emailRecipients as $recipient) {
                    $ok = FarmMail::send($this->settings, (string) $recipient['email'], $subject, $text);
                    if ($ok) {
                        $okCount++;
                    } else {
                        $failures[] = $recipient['name'] !== ''
                            ? $recipient['name'] . ' (' . $recipient['email'] . ')'
                            : (string) $recipient['email'];
                    }
                }
                if ($failures) {
                    $message = 'Email could not be sent to ' . implode(', ', $failures) . '. Check the mail setup.';
                    $errors[] = $message;
                    $results['email'] = ['status' => 'failed', 'error' => $message];
                    $this->recordNotificationDelivery('email', 'failed', $message, count($items));
                    if ($okCount > 0) {
                        $sentAny = true;
                    }
                } else {
                    $sentAny = true;
                    $results['email'] = ['status' => 'sent', 'error' => ''];
                    $this->recordNotificationDelivery('email', 'sent', '', count($items));
                }
            }
        }
        if (!$sentAny) {
            $message = implode(' ', $errors) ?: 'No alert could be sent.';
            $this->metaSet('notify_error:' . $this->farmId, mb_substr($message, 0, 255));
            $this->recordNotificationRun(false, $message);
            throw new FarmStoreError(502, $message, 'notify_failed', ['channels' => $results]);
        }
        $this->recordNotificationRun(true);
        $this->metaSet('notify_sent_on:' . $this->farmId, $this->farmToday());
        $this->metaSet('notify_sent_at:' . $this->farmId, gmdate('c'));
        if ($errors) {
            $this->metaSet('notify_error:' . $this->farmId, mb_substr(implode(' ', $errors), 0, 255));
        } else {
            $this->metaDelete('notify_error:' . $this->farmId);
        }
        $this->audit('system', 'notify_sent', 'Sent ' . count($items) . ' alert(s) for ' . $this->farmName(), $this->farmId);
        return [
            'sent' => true,
            'skipped' => false,
            'count' => count($items),
            'errors' => $errors,
            'channels' => $results,
        ];
    }

    /** Small HTTP client with no redirects and a short timeout. */
    private function httpRequest(string $method, string $url, ?string $body = null, array $headers = [], int $timeout = 3): array
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)) {
            return [0, 'The URL is not valid.', '', []];
        }
        $options = [
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $headers) . "\r\n",
                'timeout' => max(1, $timeout),
                'ignore_errors' => true,
                'follow_location' => 0,
                'max_redirects' => 1,
            ],
        ];
        if ($body !== null) {
            $options['http']['content'] = $body;
        }
        $context = stream_context_create($options);
        $result = @file_get_contents($url, false, $context);
        $status = 0;
        $responseHeaders = [];
        if (isset($http_response_header) && is_array($http_response_header)) {
            foreach ($http_response_header as $line) {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $match)) {
                    $status = (int) $match[1];
                } elseif (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $responseHeaders[strtolower(trim($name))] = trim($value);
                }
            }
        }
        if ($result === false && $status === 0) {
            $last = error_get_last();
            return [0, $last['message'] ?? 'Could not reach the URL.', '', []];
        }
        return [$status, $result === false && $status >= 400 ? 'HTTP ' . $status : '', is_string($result) ? $result : '', $responseHeaders];
    }

    /* ---------------------- archived farm export and delete ---------------- */

    public function exportFarm(int $id, bool $allowArchived = false): array
    {
        $farm = $this->farmById($id);
        if (!$farm) {
            throw new FarmStoreError(404, 'Farm not found.');
        }
        if ($allowArchived && $farm['archived_at'] === null) {
            throw new FarmStoreError(400, 'Only an archived farm can be exported this way.');
        }
        $previous = $this->farmId;
        try {
            $this->setFarm($id, true);
            $payload = $this->backup();
            $payload['farm']['archived_at'] = $farm['archived_at'];
            return $payload;
        } finally {
            $this->farmId = $previous;
        }
    }

    public function deleteArchivedFarm(int $id, string $confirmName): array
    {
        $farm = $this->farmById($id);
        if (!$farm) {
            throw new FarmStoreError(404, 'Farm not found.');
        }
        if ($farm['archived_at'] === null) {
            throw new FarmStoreError(400, 'Archive the farm before you delete it.');
        }
        if (trim($confirmName) !== (string) $farm['name']) {
            throw new FarmStoreError(400, 'Type the farm name to delete it.');
        }
        $total = (int) $this->pdo->query("SELECT COUNT(*) FROM `{$this->farms}`")->fetchColumn();
        if ($total <= 1) {
            throw new FarmStoreError(400, 'Keep at least one farm.');
        }
        $previous = $this->farmId;
        try {
            $this->farmId = $id;
            $photoStmt = $this->pdo->prepare("SELECT data_url, file_path FROM `{$this->photos}` WHERE farm_id = ?");
            $photoStmt->execute([$id]);
            foreach ($photoStmt->fetchAll() as $photo) {
                $file = trim((string) ($photo['file_path'] ?? '')) ?: (string) ($photo['data_url'] ?? '');
                $this->removePhotoFile($file);
            }
            $tables = [
                $this->features, $this->livestock, $this->records, $this->photos, $this->history,
                $this->reminders, $this->animalRecords, $this->clientOps, $this->authLog,
                $this->shareLinks, $this->backupSnapshots, $this->presence,
                $this->treatmentRules, $this->chemicals, $this->feedStock, $this->fuelRecords, $this->equipmentService, $this->equipmentHistory, $this->equipment, $this->fuelStock, $this->animalMovements, $this->rainfall,
                $this->areaSections, $this->soilDepths, $this->soilTests, $this->soilApplications,
                $this->apiTokens, $this->webhooks, $this->notificationDeliveries,
            ];
            $this->pdo->beginTransaction();
            try {
                foreach ($tables as $table) {
                    $stmt = $this->pdo->prepare("DELETE FROM `{$table}` WHERE farm_id = ?");
                    $stmt->execute([$id]);
                }
                $stmt = $this->pdo->prepare("DELETE FROM `{$this->farms}` WHERE id = ?");
                $stmt->execute([$id]);
                $metaNames = [
                    'auto_backup_at:', 'auto_backup_error:', 'auto_backup_remote_at:', 'auto_backup_remote_error:',
                    'backup_verified_at:', 'backup_remote_checked_at:', 'backup_remote_check_ok:',
                    'backup_remote_check_error:', 'backup_remote_checksum:', 'backup_drill_at:',
                    'backup_drill_ok:', 'backup_drill_error:', 'notify_sent_on:', 'notify_sent_at:',
                    'notify_run_at:', 'notify_run_ok:', 'notify_run_error:',
                ];
                $meta = $this->pdo->prepare(
                    "DELETE FROM `{$this->meta}` WHERE name IN (" . implode(', ', array_fill(0, count($metaNames), '?')) . ')'
                );
                $meta->execute(array_map(static fn (string $name): string => $name . $id, $metaNames));
                $this->pdo->commit();
            } catch (Throwable $error) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                throw $error;
            }
            foreach (glob($this->autoBackupDir() . '/farm-' . $id . '-*.json') ?: [] as $backupFile) {
                @unlink($backupFile);
            }
            return ['deleted' => true, 'farm_id' => $id];
        } finally {
            $this->farmId = $previous;
        }
    }

    /* ----------------------------- plant types ----------------------------- */

    private function plantTypeRow(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'farm_id' => (int) $row['farm_id'],
            'name' => (string) $row['name'],
            'sub_species' => (string) ($row['sub_species'] ?? ''),
            'group_name' => (string) $row['group_name'],
            'growing_season' => (string) $row['growing_season'],
            'regions' => (string) $row['regions'],
            'soil_types' => (string) $row['soil_types'],
            'soil_ph_min' => $row['soil_ph_min'] === null ? null : (float) $row['soil_ph_min'],
            'soil_ph_max' => $row['soil_ph_max'] === null ? null : (float) $row['soil_ph_max'],
            'water_needs' => (string) $row['water_needs'],
            'sun_needs' => (string) $row['sun_needs'],
            'spacing_cm' => $row['spacing_cm'] === null ? null : (int) $row['spacing_cm'],
            'row_spacing_cm' => $row['row_spacing_cm'] === null ? null : (int) $row['row_spacing_cm'],
            'days_to_harvest' => $row['days_to_harvest'] === null ? null : (int) $row['days_to_harvest'],
            'companions' => (string) $row['companions'],
            'avoid_plants' => (string) $row['avoid_plants'],
            'notes' => (string) $row['notes'],
            'image_url' => (string) ($row['image_url'] ?? ''),
            'mature_height_m' => ($row['mature_height_m'] ?? null) === null ? null : (float) $row['mature_height_m'],
            'years_to_fruit' => ($row['years_to_fruit'] ?? null) === null ? null : (int) $row['years_to_fruit'],
            'years_to_maturity' => ($row['years_to_maturity'] ?? null) === null ? null : (int) $row['years_to_maturity'],
            'lifespan_years' => ($row['lifespan_years'] ?? null) === null ? null : (int) $row['lifespan_years'],
            'cut_and_come_again' => (bool) ($row['cut_and_come_again'] ?? false),
            'harvest_interval_days' => ($row['harvest_interval_days'] ?? null) === null ? null : (int) $row['harvest_interval_days'],
            'version' => (int) $row['version'],
            'created_at' => $row['created_at'],
            'updated_at' => $row['updated_at'],
        ];
    }

    public function plantTypes(): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT * FROM `{$this->plantTypes}` WHERE farm_id = ? ORDER BY group_name ASC, name ASC, id ASC"
        );
        $stmt->execute([$this->farmId]);
        return array_map(fn (array $row): array => $this->plantTypeRow($row), $stmt->fetchAll());
    }

    private function plantTypeById(int $id): array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM `{$this->plantTypes}` WHERE id = ? AND farm_id = ?");
        $stmt->execute([$id, $this->farmId]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            throw new FarmStoreError(404, 'Plant type not found.');
        }
        return $this->plantTypeRow($row);
    }

    private function plantNameList(mixed $value, int $maxLength): string
    {
        $parts = preg_split('/[,\n]+/', (string) ($value ?? '')) ?: [];
        $seen = [];
        $out = [];
        foreach ($parts as $part) {
            $text = trim((string) preg_replace('/\s+/', ' ', $part));
            if ($text === '') {
                continue;
            }
            $key = mb_strtolower($text);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = mb_substr($text, 0, 80);
            if (count($out) >= 30) {
                break;
            }
        }
        return mb_substr(implode(', ', $out), 0, $maxLength);
    }

    /** Store a plant image as a small JPEG data URL, or return an empty string. */
    private function plantImageField(mixed $value): string
    {
        $text = trim((string) ($value ?? ''));
        if ($text === '') {
            return '';
        }
        if (strlen($text) > 1_500_000) {
            throw new FarmStoreError(400, 'The plant image is too large. Choose a smaller image.');
        }
        try {
            $decoded = $this->decodePhotoDataUrl($text);
            $binary = $this->renderPhotoImage($decoded['image'], 640, 80);
            imagedestroy($decoded['image']);
            return 'data:image/jpeg;base64,' . base64_encode($binary);
        } catch (Throwable) {
            throw new FarmStoreError(400, 'Choose a JPEG, PNG or WebP image for the plant.');
        }
    }

    private function plantTypeInput(array $body, ?array $existing = null): array
    {
        $pick = static fn (string $key) => array_key_exists($key, $body) ? $body[$key] : ($existing[$key] ?? null);
        $name = mb_substr(trim((string) preg_replace('/\s+/', ' ', (string) $pick('name'))), 0, 80);
        if ($name === '') {
            throw new FarmStoreError(400, 'Enter the plant name.');
        }
        $check = $this->pdo->prepare(
            "SELECT id FROM `{$this->plantTypes}` WHERE farm_id = ? AND LOWER(name) = LOWER(?) AND id <> ? LIMIT 1"
        );
        $check->execute([$this->farmId, $name, $existing['id'] ?? 0]);
        if ($check->fetchColumn() !== false) {
            throw new FarmStoreError(400, 'A plant with that name already exists on the Plants page.');
        }
        $group = mb_substr(trim((string) $pick('group_name')), 0, 60);
        if ($group === '') {
            $group = 'Other';
        }
        $phValue = static function (mixed $value, string $label): ?float {
            $text = trim((string) ($value ?? ''));
            if ($text === '') {
                return null;
            }
            if (!is_numeric($text) || (float) $text < 0 || (float) $text > 14) {
                throw new FarmStoreError(400, 'Enter a soil pH from 0 to 14.');
            }
            return round((float) $text, 1);
        };
        $phMin = $phValue($pick('soil_ph_min'), 'minimum');
        $phMax = $phValue($pick('soil_ph_max'), 'maximum');
        if ($phMin !== null && $phMax !== null && $phMin > $phMax) {
            throw new FarmStoreError(400, 'The lowest soil pH must not be higher than the highest soil pH.');
        }
        $wholeNumber = static function (mixed $value, int $min, int $max, string $message): ?int {
            $text = trim((string) ($value ?? ''));
            if ($text === '') {
                return null;
            }
            if (!is_numeric($text) || (float) $text < $min || (float) $text > $max) {
                throw new FarmStoreError(400, $message);
            }
            return (int) round((float) $text);
        };
        $choice = static function (mixed $value, array $allowed, string $label): string {
            $text = trim((string) ($value ?? ''));
            if ($text === '') {
                return '';
            }
            if (!in_array($text, $allowed, true)) {
                throw new FarmStoreError(400, 'Choose a valid ' . $label . '.');
            }
            return $text;
        };
        $rawImage = trim((string) ($pick('image_url') ?? ''));
        $existingImage = (string) ($existing['image_url'] ?? '');
        $imageUrl = $rawImage === $existingImage
            ? $existingImage
            : $this->plantImageField($rawImage);
        $rawHeight = trim((string) ($pick('mature_height_m') ?? ''));
        if ($rawHeight === '') {
            $height = null;
        } elseif (!is_numeric($rawHeight) || (float) $rawHeight < 0.1 || (float) $rawHeight > 100) {
            throw new FarmStoreError(400, 'Enter a full height from 0.1 to 100 metres.');
        } else {
            $height = round((float) $rawHeight, 1);
        }
        $cutAndComeAgain = in_array(strtolower(trim((string) ($pick('cut_and_come_again') ?? ''))), ['1', 'true', 'on', 'yes'], true);
        $harvestIntervalDays = $wholeNumber($pick('harvest_interval_days'), 1, 365, 'Enter days between harvests from 1 to 365.');
        if ($cutAndComeAgain && $harvestIntervalDays === null) {
            throw new FarmStoreError(400, 'Enter days between harvests for cut and come again plants.');
        }
        return [
            'name' => $name,
            'sub_species' => mb_substr(trim((string) preg_replace('/\s+/', ' ', (string) $pick('sub_species'))), 0, 80),
            'group_name' => $group,
            'growing_season' => mb_substr(trim((string) $pick('growing_season')), 0, 120),
            'regions' => $this->plantNameList($pick('regions'), 200),
            'soil_types' => $this->plantNameList($pick('soil_types'), 200),
            'soil_ph_min' => $phMin,
            'soil_ph_max' => $phMax,
            'water_needs' => $choice($pick('water_needs'), ['Low', 'Medium', 'High', 'Very high', ''], 'water need'),
            'sun_needs' => $choice($pick('sun_needs'), ['Full sun', 'Part shade', 'Full shade', 'Filtered light', ''], 'shade need'),
            'spacing_cm' => $wholeNumber($pick('spacing_cm'), 1, 1000, 'Enter plant spacing from 1 to 1000 cm.'),
            'row_spacing_cm' => $wholeNumber($pick('row_spacing_cm'), 1, 1000, 'Enter row spacing from 1 to 1000 cm.'),
            'days_to_harvest' => $wholeNumber($pick('days_to_harvest'), 1, 3650, 'Enter days to harvest from 1 to 3650.'),
            'companions' => $this->plantNameList($pick('companions'), 500),
            'avoid_plants' => $this->plantNameList($pick('avoid_plants'), 500),
            'notes' => mb_substr(trim((string) $pick('notes')), 0, 1000),
            'image_url' => $imageUrl,
            'mature_height_m' => $height,
            'years_to_fruit' => $wholeNumber($pick('years_to_fruit'), 1, 200, 'Enter years to fruit from 1 to 200.'),
            'years_to_maturity' => $wholeNumber($pick('years_to_maturity'), 1, 500, 'Enter years to full size from 1 to 500.'),
            'lifespan_years' => $wholeNumber($pick('lifespan_years'), 1, 5000, 'Enter a life span from 1 to 5000 years.'),
            'cut_and_come_again' => $cutAndComeAgain,
            'harvest_interval_days' => $harvestIntervalDays,
        ];
    }

    public function createPlantType(array $body): array
    {
        $data = $this->plantTypeInput($body);
        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$this->plantTypes}` (farm_id, name, sub_species, group_name, growing_season, regions, soil_types, soil_ph_min, soil_ph_max, water_needs, sun_needs, spacing_cm, row_spacing_cm, days_to_harvest, companions, avoid_plants, notes, image_url, mature_height_m, years_to_fruit, years_to_maturity, lifespan_years, cut_and_come_again, harvest_interval_days)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([
            $this->farmId, $data['name'], $data['sub_species'], $data['group_name'], $data['growing_season'], $data['regions'],
            $data['soil_types'], $data['soil_ph_min'], $data['soil_ph_max'], $data['water_needs'], $data['sun_needs'],
            $data['spacing_cm'], $data['row_spacing_cm'], $data['days_to_harvest'], $data['companions'],
            $data['avoid_plants'], $data['notes'], $data['image_url'],
            $data['mature_height_m'], $data['years_to_fruit'], $data['years_to_maturity'], $data['lifespan_years'],
            $data['cut_and_come_again'] ? 1 : 0, $data['harvest_interval_days'],
        ]);
        return $this->plantTypeById((int) $this->pdo->lastInsertId());
    }

    public function updatePlantType(int $id, array $body): array
    {
        $existing = $this->plantTypeById($id);
        $this->assertFresh($existing, $body);
        $data = $this->plantTypeInput($body, $existing);
        $stmt = $this->pdo->prepare(
            "UPDATE `{$this->plantTypes}` SET name = ?, sub_species = ?, group_name = ?, growing_season = ?, regions = ?, soil_types = ?,
             soil_ph_min = ?, soil_ph_max = ?, water_needs = ?, sun_needs = ?, spacing_cm = ?, row_spacing_cm = ?,
             days_to_harvest = ?, companions = ?, avoid_plants = ?, notes = ?, image_url = ?,
             mature_height_m = ?, years_to_fruit = ?, years_to_maturity = ?, lifespan_years = ?,
             cut_and_come_again = ?, harvest_interval_days = ?, version = version + 1
             WHERE id = ? AND farm_id = ?"
        );
        $stmt->execute([
            $data['name'], $data['sub_species'], $data['group_name'], $data['growing_season'], $data['regions'], $data['soil_types'],
            $data['soil_ph_min'], $data['soil_ph_max'], $data['water_needs'], $data['sun_needs'],
            $data['spacing_cm'], $data['row_spacing_cm'], $data['days_to_harvest'], $data['companions'],
            $data['avoid_plants'], $data['notes'], $data['image_url'],
            $data['mature_height_m'], $data['years_to_fruit'], $data['years_to_maturity'], $data['lifespan_years'],
            $data['cut_and_come_again'] ? 1 : 0, $data['harvest_interval_days'],
            $id, $this->farmId,
        ]);
        return $this->plantTypeById($id);
    }

    public function deletePlantType(int $id): void
    {
        $this->plantTypeById($id);
        $stmt = $this->pdo->prepare("DELETE FROM `{$this->plantTypes}` WHERE id = ? AND farm_id = ?");
        $stmt->execute([$id, $this->farmId]);
    }

    private function plantGroupRow(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'farm_id' => (int) $row['farm_id'],
            'name' => (string) $row['name'],
            'builtin_key' => (string) $row['builtin_key'],
            'version' => (int) $row['version'],
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
        ];
    }

    public function plantGroups(): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT * FROM `{$this->plantGroups}` WHERE farm_id = ? ORDER BY name ASC, id ASC"
        );
        $stmt->execute([$this->farmId]);
        return array_map(fn (array $row): array => $this->plantGroupRow($row), $stmt->fetchAll());
    }

    private function plantGroupById(int $id): array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM `{$this->plantGroups}` WHERE id = ? AND farm_id = ?");
        $stmt->execute([$id, $this->farmId]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            throw new FarmStoreError(404, 'Plant group not found.');
        }
        return $this->plantGroupRow($row);
    }

    private function plantGroupInput(array $body, ?array $existing = null): array
    {
        $pick = static fn (string $key) => array_key_exists($key, $body) ? $body[$key] : ($existing[$key] ?? null);
        $name = mb_substr(trim((string) preg_replace('/\s+/', ' ', (string) $pick('name'))), 0, 60);
        if ($name === '') {
            throw new FarmStoreError(400, 'Enter the plant group name.');
        }
        if (mb_strtolower($name) === 'other') {
            throw new FarmStoreError(400, 'Other is a fixed group name.');
        }
        $check = $this->pdo->prepare(
            "SELECT id FROM `{$this->plantGroups}` WHERE farm_id = ? AND LOWER(name) = LOWER(?) AND id <> ? LIMIT 1"
        );
        $check->execute([$this->farmId, $name, $existing['id'] ?? 0]);
        if ($check->fetchColumn() !== false) {
            throw new FarmStoreError(400, 'A plant group with that name already exists.');
        }
        $builtinKey = mb_strtolower(trim((string) $pick('builtin_key')));
        if ($builtinKey !== '' && !preg_match('/^[a-z0-9-]{1,40}$/', $builtinKey)) {
            throw new FarmStoreError(400, 'Choose a valid plant group key.');
        }
        return ['name' => $name, 'builtin_key' => $builtinKey];
    }

    public function createPlantGroup(array $body): array
    {
        $data = $this->plantGroupInput($body);
        $previous = mb_substr(trim((string) preg_replace('/\s+/', ' ', (string) ($body['previous_name'] ?? ''))), 0, 60);
        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$this->plantGroups}` (farm_id, name, builtin_key) VALUES (?, ?, ?)"
        );
        $stmt->execute([$this->farmId, $data['name'], $data['builtin_key']]);
        $id = (int) $this->pdo->lastInsertId();
        if ($previous !== '' && $previous !== $data['name']) {
            $rename = $this->pdo->prepare(
                "UPDATE `{$this->plantTypes}` SET group_name = ? WHERE farm_id = ? AND group_name = ?"
            );
            $rename->execute([$data['name'], $this->farmId, $previous]);
        }
        return $this->plantGroupById($id);
    }

    public function updatePlantGroup(int $id, array $body): array
    {
        $existing = $this->plantGroupById($id);
        $this->assertFresh($existing, $body);
        $data = $this->plantGroupInput($body, $existing);
        $stmt = $this->pdo->prepare(
            "UPDATE `{$this->plantGroups}` SET name = ?, builtin_key = ?, version = version + 1 WHERE id = ? AND farm_id = ?"
        );
        $stmt->execute([$data['name'], $data['builtin_key'], $id, $this->farmId]);
        if ($existing['name'] !== $data['name']) {
            $rename = $this->pdo->prepare(
                "UPDATE `{$this->plantTypes}` SET group_name = ? WHERE farm_id = ? AND group_name = ?"
            );
            $rename->execute([$data['name'], $this->farmId, $existing['name']]);
        }
        return $this->plantGroupById($id);
    }

    public function deletePlantGroup(int $id): void
    {
        $existing = $this->plantGroupById($id);
        $stmt = $this->pdo->prepare("DELETE FROM `{$this->plantGroups}` WHERE id = ? AND farm_id = ?");
        $stmt->execute([$id, $this->farmId]);
        if ($existing['name'] !== 'Other') {
            $move = $this->pdo->prepare(
                "UPDATE `{$this->plantTypes}` SET group_name = 'Other' WHERE farm_id = ? AND group_name = ?"
            );
            $move->execute([$this->farmId, $existing['name']]);
        }
    }

    public function submitPlantGroupChange(string $action, int $groupId, array $body, string $submittedBy): array
    {
        $action = strtolower(trim($action));
        if ($action === 'create') {
            $data = $this->plantGroupInput($body);
            $previous = mb_substr(trim((string) preg_replace('/\s+/', ' ', (string) ($body['previous_name'] ?? ''))), 0, 60);
            if ($previous !== '') {
                $data['previous_name'] = $previous;
            }
            return $this->queuePlantTypeChange(0, 'group-create', $data['name'], $data, null, $submittedBy);
        }
        $existing = $this->plantGroupById($groupId);
        if ($action === 'update') {
            $this->assertFresh($existing, $body);
            $data = $this->plantGroupInput($body, $existing);
            return $this->queuePlantTypeChange(
                $groupId, 'group-update', $data['name'], $data, (int) $existing['version'], $submittedBy
            );
        }
        if ($action === 'delete') {
            return $this->queuePlantTypeChange(
                $groupId, 'group-delete', (string) $existing['name'], null, (int) $existing['version'], $submittedBy
            );
        }
        throw new FarmStoreError(400, 'Choose a plant group change action.');
    }

    private function plantTypeChangeRow(array $row): array
    {
        $payload = [];
        if (isset($row['payload']) && $row['payload'] !== null && $row['payload'] !== '') {
            $decoded = json_decode((string) $row['payload'], true);
            $payload = is_array($decoded) ? $decoded : [];
        }
        return [
            'id' => (int) $row['id'],
            'farm_id' => (int) $row['farm_id'],
            'plant_id' => (int) $row['plant_id'],
            'action' => (string) $row['action'],
            'plant_name' => (string) $row['plant_name'],
            'payload' => $payload,
            'base_version' => $row['base_version'] === null ? null : (int) $row['base_version'],
            'submitted_by' => (string) $row['submitted_by'],
            'submitted_at' => (string) $row['submitted_at'],
        ];
    }

    public function plantTypeChanges(): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT * FROM `{$this->plantTypeChanges}` WHERE farm_id = ? ORDER BY id ASC"
        );
        $stmt->execute([$this->farmId]);
        return array_map(fn (array $row): array => $this->plantTypeChangeRow($row), $stmt->fetchAll());
    }

    private function plantTypeChangeById(int $id): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT * FROM `{$this->plantTypeChanges}` WHERE id = ? AND farm_id = ?"
        );
        $stmt->execute([$id, $this->farmId]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            throw new FarmStoreError(404, 'Plant change not found.');
        }
        return $this->plantTypeChangeRow($row);
    }

    private function queuePlantTypeChange(
        int $plantId, string $action, string $plantName, ?array $payload, ?int $baseVersion, string $submittedBy
    ): array {
        $name = trim($submittedBy) !== '' ? trim($submittedBy) : 'Local user';
        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$this->plantTypeChanges}` (farm_id, plant_id, action, plant_name, payload, base_version, submitted_by)
             VALUES (?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([
            $this->farmId, $plantId, $action, mb_substr($plantName, 0, 80),
            $payload === null ? null : json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            $baseVersion, mb_substr($name, 0, 120),
        ]);
        return $this->plantTypeChangeById((int) $this->pdo->lastInsertId());
    }

    public function submitPlantTypeChange(string $action, int $plantId, array $body, string $submittedBy): array
    {
        $action = strtolower(trim($action));
        if ($action === 'create') {
            $data = $this->plantTypeInput($body);
            return $this->queuePlantTypeChange(0, 'create', $data['name'], $data, null, $submittedBy);
        }
        $existing = $this->plantTypeById($plantId);
        if ($action === 'update') {
            $this->assertFresh($existing, $body);
            $data = $this->plantTypeInput($body, $existing);
            return $this->queuePlantTypeChange(
                $plantId, 'update', $data['name'], $data, (int) $existing['version'], $submittedBy
            );
        }
        if ($action === 'delete') {
            return $this->queuePlantTypeChange(
                $plantId, 'delete', (string) $existing['name'], null, (int) $existing['version'], $submittedBy
            );
        }
        throw new FarmStoreError(400, 'Choose a plant change action.');
    }

    public function approvePlantTypeChange(int $id): array
    {
        $change = $this->plantTypeChangeById($id);
        $plant = null;
        $group = null;
        $this->pdo->beginTransaction();
        try {
            if ($change['action'] === 'create') {
                $plant = $this->createPlantType($change['payload']);
            } elseif ($change['action'] === 'update') {
                $body = $change['payload'];
                if ($change['base_version'] !== null) {
                    $body['base_version'] = $change['base_version'];
                }
                $plant = $this->updatePlantType((int) $change['plant_id'], $body);
            } elseif ($change['action'] === 'delete') {
                $this->deletePlantType((int) $change['plant_id']);
            } elseif ($change['action'] === 'group-create') {
                $group = $this->createPlantGroup($change['payload']);
            } elseif ($change['action'] === 'group-update') {
                $body = $change['payload'];
                if ($change['base_version'] !== null) {
                    $body['base_version'] = $change['base_version'];
                }
                $group = $this->updatePlantGroup((int) $change['plant_id'], $body);
            } elseif ($change['action'] === 'group-delete') {
                $this->deletePlantGroup((int) $change['plant_id']);
            } else {
                throw new FarmStoreError(400, 'Choose a plant change action.');
            }
            $stmt = $this->pdo->prepare("DELETE FROM `{$this->plantTypeChanges}` WHERE id = ? AND farm_id = ?");
            $stmt->execute([$id, $this->farmId]);
            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }
        return [
            'approved' => true,
            'id' => $id,
            'action' => $change['action'],
            'plant_id' => (int) $change['plant_id'],
            'plant_name' => (string) $change['plant_name'],
            'plant' => $plant,
            'group' => $group,
            'change' => $change,
        ];
    }

    public function rejectPlantTypeChange(int $id): array
    {
        $change = $this->plantTypeChangeById($id);
        $stmt = $this->pdo->prepare("DELETE FROM `{$this->plantTypeChanges}` WHERE id = ? AND farm_id = ?");
        $stmt->execute([$id, $this->farmId]);
        return [
            'rejected' => true,
            'id' => $id,
            'action' => $change['action'],
            'plant_name' => (string) $change['plant_name'],
        ];
    }

    /* ------------------------------ edit locks ----------------------------- */

    private const EDIT_LOCK_SECONDS = 900;

    /** Lock the farm row so lock edits and feature saves run one at a time. */
    private function lockFarmRow(): void
    {
        $stmt = $this->pdo->prepare("SELECT id FROM `{$this->farms}` WHERE id = ? FOR UPDATE");
        $stmt->execute([$this->farmId]);
        if ($stmt->fetchColumn() === false) {
            throw new FarmStoreError(404, 'Farm not found.');
        }
    }

    /** Run a callback in a transaction that holds the farm row lock. */
    private function withFarmLock(callable $callback): mixed
    {
        $ownTransaction = !$this->pdo->inTransaction();
        if ($ownTransaction) {
            $this->pdo->beginTransaction();
        }
        try {
            $this->lockFarmRow();
            $result = $callback();
            if ($ownTransaction) {
                $this->pdo->commit();
            }
            return $result;
        } catch (Throwable $error) {
            if ($ownTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }
    }

    private function lockList(): array
    {
        $raw = $this->metaGet('edit_locks:' . $this->farmId);
        $list = $raw !== null ? json_decode($raw, true) : [];
        $now = time();
        $clean = [];
        $seen = [];
        $changed = $raw !== null && !is_array($list);
        foreach (is_array($list) ? $list : [] as $lock) {
            if (!is_array($lock)) {
                $changed = true;
                continue;
            }
            $featureId = (int) ($lock['feature_id'] ?? 0);
            $expiresAt = (int) ($lock['expires_at'] ?? 0);
            if ($featureId <= 0 || $expiresAt <= $now || isset($seen[$featureId])) {
                $changed = true;
                continue;
            }
            $seen[$featureId] = true;
            $clean[] = [
                'feature_id' => $featureId,
                'owner' => (string) ($lock['owner'] ?? ''),
                'name' => (string) ($lock['name'] ?? ''),
                'locked_at' => (int) ($lock['locked_at'] ?? 0),
                'expires_at' => $expiresAt,
            ];
        }
        if ($changed || ($raw !== null && $clean === [])) {
            $this->saveLocks($clean);
        }
        return array_map(
            fn (array $lock): array => $lock + ['mine' => $lock['owner'] !== '' && $lock['owner'] === $this->actor],
            $clean,
        );
    }

    private function removeFeatureLock(int $featureId): void
    {
        $locks = $this->lockList();
        $remaining = array_values(array_filter(
            $locks,
            static fn (array $lock): bool => (int) $lock['feature_id'] !== $featureId,
        ));
        if (count($remaining) !== count($locks)) {
            $this->saveLocks($remaining);
        }
    }

    private function saveLocks(array $locks): void
    {
        $key = 'edit_locks:' . $this->farmId;
        if (!$locks) {
            $this->metaDelete($key);
            return;
        }
        $clean = array_map(static fn (array $lock): array => [
            'feature_id' => (int) $lock['feature_id'],
            'owner' => (string) $lock['owner'],
            'name' => (string) $lock['name'],
            'locked_at' => (int) $lock['locked_at'],
            'expires_at' => (int) $lock['expires_at'],
        ], array_values($locks));
        $this->metaSet($key, json_encode($clean, JSON_UNESCAPED_SLASHES));
    }

    private function activeLockFor(int $featureId): ?array
    {
        foreach ($this->lockList() as $lock) {
            if ($lock['feature_id'] === $featureId) {
                return $lock;
            }
        }
        return null;
    }

    private function assertFeatureUnlocked(int $featureId): void
    {
        if ($this->actor === '') {
            return;
        }
        $lock = $this->activeLockFor($featureId);
        if ($lock && $lock['owner'] !== $this->actor) {
            throw new FarmStoreError(
                409,
                'This area is locked for editing by ' . ($lock['owner'] !== '' ? $lock['owner'] : 'another user') . '.',
                'edit_locked',
                ['lock' => $lock]
            );
        }
    }

    public function editLocks(): array
    {
        return $this->withFarmLock(fn (): array => $this->lockList());
    }

    public function acquireEditLock(int $featureId): array
    {
        return $this->withFarmLock(function () use ($featureId): array {
            $feature = $this->feature($featureId);
            if (!$feature) {
                throw new FarmStoreError(404, 'Area or feature not found.');
            }
            $owner = $this->actor !== '' ? $this->actor : 'Local user';
            $locks = $this->lockList();
            foreach ($locks as $lock) {
                if ($lock['feature_id'] === $featureId && $lock['owner'] !== $owner) {
                    throw new FarmStoreError(
                        409,
                        'This area is locked for editing by ' . $lock['owner'] . '.',
                        'edit_locked',
                        ['lock' => $lock]
                    );
                }
            }
            $locks = array_values(array_filter($locks, static fn (array $lock): bool => $lock['feature_id'] !== $featureId));
            $now = time();
            $locks[] = [
                'feature_id' => $featureId,
                'owner' => $owner,
                'name' => (string) $feature['name'],
                'locked_at' => $now,
                'expires_at' => $now + self::EDIT_LOCK_SECONDS,
            ];
            $this->saveLocks($locks);
            return $this->activeLockFor($featureId) ?? [];
        });
    }

    public function releaseEditLock(int $featureId, bool $force = false): array
    {
        return $this->withFarmLock(function () use ($featureId, $force): array {
            $lock = $this->activeLockFor($featureId);
            if (!$lock) {
                return ['released' => false, 'feature_id' => $featureId];
            }
            if (!$force && $this->actor !== '' && $lock['owner'] !== $this->actor) {
                throw new FarmStoreError(403, 'Only the person who locked this area or a manager can unlock it.', 'edit_locked');
            }
            $locks = array_values(array_filter($this->lockList(), static fn (array $item): bool => $item['feature_id'] !== $featureId));
            $this->saveLocks($locks);
            $this->log('feature', $featureId, 'update', 'Unlocked editing' . ($lock['owner'] !== '' ? ' from ' . $lock['owner'] : '') . '.');
            return ['released' => true, 'feature_id' => $featureId];
        });
    }

    /* --------------------------- garden plantings -------------------------- */

    private function recordDate(mixed $value, string $label): ?string
    {
        $text = trim((string) ($value ?? ''));
        if ($text === '') {
            return null;
        }
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $text);
        if (!$parsed || $parsed->format('Y-m-d') !== $text) {
            throw new FarmStoreError(400, 'Use a valid ' . $label . ' date in YYYY-MM-DD form.');
        }
        return $text;
    }

    private function plantingRow(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'farm_id' => (int) $row['farm_id'],
            'feature_id' => (int) $row['feature_id'],
            'feature_name' => (string) ($row['feature_name'] ?? ''),
            'crop_type' => (string) $row['crop_type'],
            'variety' => (string) $row['variety'],
            'quantity' => $row['quantity'] === null ? null : (int) $row['quantity'],
            'planted_on' => $row['planted_on'],
            'expected_harvest_on' => $row['expected_harvest_on'],
            'harvested_on' => $row['harvested_on'],
            'status' => (string) $row['status'],
            'spacing_cm' => $row['spacing_cm'] === null ? null : (int) $row['spacing_cm'],
            'harvest_interval_days' => ($row['harvest_interval_days'] ?? null) === null ? null : (int) $row['harvest_interval_days'],
            'notes' => (string) $row['notes'],
            'version' => (int) $row['version'],
            'created_at' => $row['created_at'],
            'updated_at' => $row['updated_at'],
        ];
    }

    public function gardenPlantings(?int $featureId = null, ?string $status = null): array
    {
        $sql = "SELECT p.*, f.name AS feature_name FROM `{$this->plantings}` p
                LEFT JOIN `{$this->features}` f ON f.id = p.feature_id AND f.farm_id = p.farm_id
                WHERE p.farm_id = ?";
        $params = [$this->farmId];
        if ($featureId !== null && $featureId > 0) {
            $sql .= ' AND p.feature_id = ?';
            $params[] = $featureId;
        }
        if ($status !== null && $status !== '') {
            $sql .= ' AND p.status = ?';
            $params[] = $status;
        }
        $sql .= ' ORDER BY COALESCE(p.planted_on, DATE(p.created_at)) DESC, p.id DESC';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return array_map(fn (array $row): array => $this->plantingRow($row), $stmt->fetchAll());
    }

    private function gardenPlantingById(int $id): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT p.*, f.name AS feature_name FROM `{$this->plantings}` p
             LEFT JOIN `{$this->features}` f ON f.id = p.feature_id AND f.farm_id = p.farm_id
             WHERE p.id = ? AND p.farm_id = ?"
        );
        $stmt->execute([$id, $this->farmId]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            throw new FarmStoreError(404, 'Planting not found.');
        }
        return $this->plantingRow($row);
    }

    private function gardenPlantingInput(array $body, ?array $existing = null): array
    {
        $pick = static fn (string $key) => array_key_exists($key, $body) ? $body[$key] : ($existing[$key] ?? null);
        $featureRaw = $pick('feature_id');
        if (!is_numeric($featureRaw) || (int) $featureRaw <= 0) {
            throw new FarmStoreError(400, 'Choose the area for this planting.');
        }
        $feature = $this->feature((int) $featureRaw);
        if (!$feature || ($feature['geometry_type'] ?? 'polygon') === 'line') {
            throw new FarmStoreError(400, 'Choose a garden or crop area from this farm.');
        }
        $cropType = mb_substr(trim((string) $pick('crop_type')), 0, 60);
        if ($cropType === '') {
            throw new FarmStoreError(400, 'Enter the crop or plant name.');
        }
        $variety = mb_substr(trim((string) $pick('variety')), 0, 80);
        $quantity = null;
        $quantityRaw = $pick('quantity');
        if ($quantityRaw !== null && $quantityRaw !== '') {
            if (!is_numeric($quantityRaw) || (float) $quantityRaw < 1 || (float) $quantityRaw > 100000) {
                throw new FarmStoreError(400, 'Enter a plant count from 1 to 100000.');
            }
            $quantity = (int) round((float) $quantityRaw);
        }
        $status = trim((string) $pick('status'));
        if ($status === '') {
            $status = $existing['status'] ?? 'planted';
        }
        if (!in_array($status, ['planned', 'planted', 'growing', 'harvested', 'removed'], true)) {
            throw new FarmStoreError(400, 'Choose a valid planting status.');
        }
        $spacing = null;
        $spacingRaw = $pick('spacing_cm');
        if ($spacingRaw !== null && $spacingRaw !== '') {
            if (!is_numeric($spacingRaw) || (float) $spacingRaw < 1 || (float) $spacingRaw > 1000) {
                throw new FarmStoreError(400, 'Enter plant spacing from 1 to 1000 cm.');
            }
            $spacing = (int) round((float) $spacingRaw);
        }
        $interval = null;
        $intervalRaw = $pick('harvest_interval_days');
        if ($intervalRaw !== null && $intervalRaw !== '') {
            if (!is_numeric($intervalRaw) || (float) $intervalRaw < 1 || (float) $intervalRaw > 365) {
                throw new FarmStoreError(400, 'Enter days between picks from 1 to 365.');
            }
            $interval = (int) round((float) $intervalRaw);
        }
        return [
            'feature_id' => (int) $featureRaw,
            'crop_type' => $cropType,
            'variety' => $variety,
            'quantity' => $quantity,
            'planted_on' => $this->recordDate($pick('planted_on'), 'planted'),
            'expected_harvest_on' => $this->recordDate($pick('expected_harvest_on'), 'expected harvest'),
            'harvested_on' => $this->recordDate($pick('harvested_on'), 'harvested'),
            'status' => $status,
            'spacing_cm' => $spacing,
            'harvest_interval_days' => $interval,
            'notes' => mb_substr(trim((string) $pick('notes')), 0, 500),
        ];
    }

    public function createGardenPlanting(array $body): array
    {
        $data = $this->gardenPlantingInput($body);
        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$this->plantings}` (farm_id, feature_id, crop_type, variety, quantity, planted_on, expected_harvest_on, harvested_on, status, spacing_cm, harvest_interval_days, notes)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([
            $this->farmId, $data['feature_id'], $data['crop_type'], $data['variety'], $data['quantity'],
            $data['planted_on'], $data['expected_harvest_on'], $data['harvested_on'], $data['status'],
            $data['spacing_cm'], $data['harvest_interval_days'], $data['notes'],
        ]);
        $created = $this->gardenPlantingById((int) $this->pdo->lastInsertId());
        $this->log('feature', $data['feature_id'], 'update', 'Added planting ' . $data['crop_type'] . '.');
        return $created;
    }

    public function updateGardenPlanting(int $id, array $body): array
    {
        $existing = $this->gardenPlantingById($id);
        $this->assertFresh($existing, $body);
        $data = $this->gardenPlantingInput($body, $existing);
        $stmt = $this->pdo->prepare(
            "UPDATE `{$this->plantings}` SET feature_id = ?, crop_type = ?, variety = ?, quantity = ?, planted_on = ?,
             expected_harvest_on = ?, harvested_on = ?, status = ?, spacing_cm = ?, harvest_interval_days = ?, notes = ?, version = version + 1
             WHERE id = ? AND farm_id = ?"
        );
        $stmt->execute([
            $data['feature_id'], $data['crop_type'], $data['variety'], $data['quantity'],
            $data['planted_on'], $data['expected_harvest_on'], $data['harvested_on'], $data['status'],
            $data['spacing_cm'], $data['harvest_interval_days'], $data['notes'], $id, $this->farmId,
        ]);
        if ((int) $existing['feature_id'] !== (int) $data['feature_id']) {
            $stmt = $this->pdo->prepare("UPDATE `{$this->gardenHarvests}` SET feature_id = ? WHERE farm_id = ? AND planting_id = ?");
            $stmt->execute([$data['feature_id'], $this->farmId, $id]);
        }
        return $this->gardenPlantingById($id);
    }

    public function deleteGardenPlanting(int $id): void
    {
        $existing = $this->gardenPlantingById($id);
        $stmt = $this->pdo->prepare("DELETE FROM `{$this->gardenHarvests}` WHERE farm_id = ? AND planting_id = ?");
        $stmt->execute([$this->farmId, $id]);
        $stmt = $this->pdo->prepare("DELETE FROM `{$this->plantings}` WHERE id = ? AND farm_id = ?");
        $stmt->execute([$id, $this->farmId]);
        $this->log('feature', $existing['feature_id'], 'update', 'Deleted planting ' . $existing['crop_type'] . '.');
    }

    /* ------------------------- garden harvest log ------------------------- */

    private function gardenHarvestRow(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'farm_id' => (int) $row['farm_id'],
            'planting_id' => (int) $row['planting_id'],
            'feature_id' => (int) $row['feature_id'],
            'crop_type' => (string) ($row['crop_type'] ?? ''),
            'variety' => (string) ($row['variety'] ?? ''),
            'feature_name' => (string) ($row['feature_name'] ?? ''),
            'harvested_on' => (string) $row['harvested_on'],
            'quantity' => $row['quantity'] === null ? null : (int) $row['quantity'],
            'weight_kg' => $row['weight_kg'] === null ? null : (float) $row['weight_kg'],
            'notes' => (string) $row['notes'],
            'version' => (int) $row['version'],
            'created_at' => $row['created_at'],
            'updated_at' => $row['updated_at'],
        ];
    }

    public function gardenHarvests(?int $plantingId = null, ?int $featureId = null, ?string $from = null, ?string $to = null): array
    {
        $sql = "SELECT h.*, p.crop_type, p.variety, f.name AS feature_name FROM `{$this->gardenHarvests}` h
                LEFT JOIN `{$this->plantings}` p ON p.id = h.planting_id AND p.farm_id = h.farm_id
                LEFT JOIN `{$this->features}` f ON f.id = h.feature_id AND f.farm_id = h.farm_id
                WHERE h.farm_id = ?";
        $params = [$this->farmId];
        if ($plantingId !== null && $plantingId > 0) {
            $sql .= ' AND h.planting_id = ?';
            $params[] = $plantingId;
        }
        if ($featureId !== null && $featureId > 0) {
            $sql .= ' AND h.feature_id = ?';
            $params[] = $featureId;
        }
        $fromDate = $this->recordDate($from, 'start');
        if ($fromDate !== null) {
            $sql .= ' AND h.harvested_on >= ?';
            $params[] = $fromDate;
        }
        $toDate = $this->recordDate($to, 'end');
        if ($toDate !== null) {
            $sql .= ' AND h.harvested_on <= ?';
            $params[] = $toDate;
        }
        $sql .= ' ORDER BY h.harvested_on DESC, h.id DESC';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return array_map(fn (array $row): array => $this->gardenHarvestRow($row), $stmt->fetchAll());
    }

    private function gardenHarvestById(int $id): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT h.*, p.crop_type, p.variety, f.name AS feature_name FROM `{$this->gardenHarvests}` h
             LEFT JOIN `{$this->plantings}` p ON p.id = h.planting_id AND p.farm_id = h.farm_id
             LEFT JOIN `{$this->features}` f ON f.id = h.feature_id AND f.farm_id = h.farm_id
             WHERE h.id = ? AND h.farm_id = ?"
        );
        $stmt->execute([$id, $this->farmId]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            throw new FarmStoreError(404, 'Harvest log entry not found.');
        }
        return $this->gardenHarvestRow($row);
    }

    private function gardenHarvestInput(array $body, ?array $existing = null): array
    {
        $pick = static fn (string $key) => array_key_exists($key, $body) ? $body[$key] : ($existing[$key] ?? null);
        $plantingRaw = $pick('planting_id');
        if (!is_numeric($plantingRaw) || (int) $plantingRaw <= 0) {
            throw new FarmStoreError(400, 'Choose the planting for this harvest.');
        }
        $planting = $this->gardenPlantingById((int) $plantingRaw);
        $date = $this->recordDate($pick('harvested_on'), 'harvest');
        if ($date === null) {
            throw new FarmStoreError(400, 'Choose the harvest date.');
        }
        $quantity = null;
        $quantityRaw = $pick('quantity');
        if ($quantityRaw !== null && $quantityRaw !== '') {
            if (!is_numeric($quantityRaw) || (float) $quantityRaw < 1 || (float) $quantityRaw > 1000000) {
                throw new FarmStoreError(400, 'Enter a picked count from 1 to 1000000.');
            }
            $quantity = (int) round((float) $quantityRaw);
        }
        $weight = null;
        $weightRaw = $pick('weight_kg');
        if ($weightRaw !== null && $weightRaw !== '') {
            if (!is_numeric($weightRaw) || (float) $weightRaw < 0.01 || (float) $weightRaw > 1000000) {
                throw new FarmStoreError(400, 'Enter a weight from 0.01 to 1000000 kg.');
            }
            $weight = round((float) $weightRaw, 2);
        }
        return [
            'planting_id' => (int) $plantingRaw,
            'feature_id' => (int) $planting['feature_id'],
            'harvested_on' => $date,
            'quantity' => $quantity,
            'weight_kg' => $weight,
            'notes' => mb_substr(trim((string) $pick('notes')), 0, 240),
        ];
    }

    public function createGardenHarvest(array $body): array
    {
        $data = $this->gardenHarvestInput($body);
        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$this->gardenHarvests}` (farm_id, planting_id, feature_id, harvested_on, quantity, weight_kg, notes)
             VALUES (?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([
            $this->farmId, $data['planting_id'], $data['feature_id'], $data['harvested_on'],
            $data['quantity'], $data['weight_kg'], $data['notes'],
        ]);
        $created = $this->gardenHarvestById((int) $this->pdo->lastInsertId());
        $this->log('feature', $data['feature_id'], 'update', 'Logged a harvest of ' . $created['crop_type'] . '.');
        return $created;
    }

    public function updateGardenHarvest(int $id, array $body): array
    {
        $existing = $this->gardenHarvestById($id);
        $this->assertFresh($existing, $body);
        $data = $this->gardenHarvestInput($body, $existing);
        $stmt = $this->pdo->prepare(
            "UPDATE `{$this->gardenHarvests}` SET planting_id = ?, feature_id = ?, harvested_on = ?, quantity = ?, weight_kg = ?, notes = ?, version = version + 1
             WHERE id = ? AND farm_id = ?"
        );
        $stmt->execute([
            $data['planting_id'], $data['feature_id'], $data['harvested_on'], $data['quantity'],
            $data['weight_kg'], $data['notes'], $id, $this->farmId,
        ]);
        return $this->gardenHarvestById($id);
    }

    public function deleteGardenHarvest(int $id): void
    {
        $existing = $this->gardenHarvestById($id);
        $stmt = $this->pdo->prepare("DELETE FROM `{$this->gardenHarvests}` WHERE id = ? AND farm_id = ?");
        $stmt->execute([$id, $this->farmId]);
        $this->log('feature', $existing['feature_id'], 'update', 'Deleted a harvest log for ' . $existing['crop_type'] . '.');
    }

    /* --------------------------- irrigation zones -------------------------- */

    private function zoneRow(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'farm_id' => (int) $row['farm_id'],
            'name' => (string) $row['name'],
            'feature_id' => $row['feature_id'] === null ? null : (int) $row['feature_id'],
            'feature_name' => (string) ($row['feature_name'] ?? ''),
            'water_asset_id' => $row['water_asset_id'] === null ? null : (int) $row['water_asset_id'],
            'water_asset_name' => (string) ($row['water_asset_name'] ?? ''),
            'irrigation_type' => (string) $row['irrigation_type'],
            'emitter_rate_lph' => $row['emitter_rate_lph'] === null ? null : (float) $row['emitter_rate_lph'],
            'run_minutes' => $row['run_minutes'] === null ? null : (int) $row['run_minutes'],
            'interval_days' => $row['interval_days'] === null ? null : (int) $row['interval_days'],
            'start_time' => (string) $row['start_time'],
            'active' => (bool) $row['active'],
            'last_run_on' => $row['last_run_on'],
            'notes' => (string) $row['notes'],
            'version' => (int) $row['version'],
            'created_at' => $row['created_at'],
            'updated_at' => $row['updated_at'],
        ];
    }

    public function irrigationZones(?int $featureId = null): array
    {
        $sql = "SELECT z.*, f.name AS feature_name, w.name AS water_asset_name FROM `{$this->irrigationZones}` z
                LEFT JOIN `{$this->features}` f ON f.id = z.feature_id AND f.farm_id = z.farm_id
                LEFT JOIN `{$this->features}` w ON w.id = z.water_asset_id AND w.farm_id = z.farm_id
                WHERE z.farm_id = ?";
        $params = [$this->farmId];
        if ($featureId !== null && $featureId > 0) {
            $sql .= ' AND z.feature_id = ?';
            $params[] = $featureId;
        }
        $sql .= ' ORDER BY z.active DESC, z.name ASC, z.id ASC';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return array_map(fn (array $row): array => $this->zoneRow($row), $stmt->fetchAll());
    }

    private function irrigationZoneById(int $id): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT z.*, f.name AS feature_name, w.name AS water_asset_name FROM `{$this->irrigationZones}` z
             LEFT JOIN `{$this->features}` f ON f.id = z.feature_id AND f.farm_id = z.farm_id
             LEFT JOIN `{$this->features}` w ON w.id = z.water_asset_id AND w.farm_id = z.farm_id
             WHERE z.id = ? AND z.farm_id = ?"
        );
        $stmt->execute([$id, $this->farmId]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            throw new FarmStoreError(404, 'Irrigation zone not found.');
        }
        return $this->zoneRow($row);
    }

    private function irrigationZoneInput(array $body, ?array $existing = null): array
    {
        $pick = static fn (string $key) => array_key_exists($key, $body) ? $body[$key] : ($existing[$key] ?? null);
        $name = mb_substr(trim((string) $pick('name')), 0, 120);
        if ($name === '') {
            throw new FarmStoreError(400, 'Give the irrigation zone a name.');
        }
        $featureId = null;
        $featureRaw = $pick('feature_id');
        if ($featureRaw !== null && $featureRaw !== '') {
            if (!is_numeric($featureRaw)) {
                throw new FarmStoreError(400, 'Choose a valid area.');
            }
            $feature = $this->feature((int) $featureRaw);
            if (!$feature || ($feature['geometry_type'] ?? 'polygon') === 'line') {
                throw new FarmStoreError(400, 'Choose a garden or crop area from this farm.');
            }
            $featureId = (int) $featureRaw;
        }
        $waterId = null;
        $waterRaw = $pick('water_asset_id');
        if ($waterRaw !== null && $waterRaw !== '') {
            if (!is_numeric($waterRaw) || !$this->feature((int) $waterRaw)) {
                throw new FarmStoreError(400, 'Choose a water asset from this farm.');
            }
            $waterId = (int) $waterRaw;
        }
        $numberOrNull = function (mixed $value, float $min, float $max, string $message): ?float {
            if ($value === null || $value === '') {
                return null;
            }
            if (!is_numeric($value) || (float) $value < $min || (float) $value > $max) {
                throw new FarmStoreError(400, $message);
            }
            return (float) $value;
        };
        $rate = $numberOrNull($pick('emitter_rate_lph'), 0, 10000, 'Enter an emitter rate from 0 to 10000 L/h.');
        $run = $numberOrNull($pick('run_minutes'), 1, 1440, 'Enter a run time from 1 to 1440 minutes.');
        $interval = $numberOrNull($pick('interval_days'), 1, 365, 'Enter an interval from 1 to 365 days.');
        $startTime = trim((string) $pick('start_time'));
        if ($startTime !== '' && !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $startTime)) {
            throw new FarmStoreError(400, 'Use a valid start time in HH:MM form.');
        }
        $activeRaw = $pick('active');
        $active = $activeRaw === null ? true : !in_array($activeRaw, [false, 0, '0', 'false', 'off', ''], true);
        return [
            'name' => $name,
            'feature_id' => $featureId,
            'water_asset_id' => $waterId,
            'irrigation_type' => mb_substr(trim((string) $pick('irrigation_type')), 0, 40),
            'emitter_rate_lph' => $rate === null ? null : round($rate, 2),
            'run_minutes' => $run === null ? null : (int) round($run),
            'interval_days' => $interval === null ? null : (int) round($interval),
            'start_time' => $startTime,
            'active' => $active ? 1 : 0,
            'last_run_on' => $this->recordDate($pick('last_run_on'), 'last run'),
            'notes' => mb_substr(trim((string) $pick('notes')), 0, 500),
        ];
    }

    public function createIrrigationZone(array $body): array
    {
        $data = $this->irrigationZoneInput($body);
        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$this->irrigationZones}` (farm_id, name, feature_id, water_asset_id, irrigation_type, emitter_rate_lph, run_minutes, interval_days, start_time, active, last_run_on, notes)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([
            $this->farmId, $data['name'], $data['feature_id'], $data['water_asset_id'], $data['irrigation_type'],
            $data['emitter_rate_lph'], $data['run_minutes'], $data['interval_days'], $data['start_time'],
            $data['active'], $data['last_run_on'], $data['notes'],
        ]);
        $created = $this->irrigationZoneById((int) $this->pdo->lastInsertId());
        if ($data['feature_id'] !== null) {
            $this->log('feature', $data['feature_id'], 'update', 'Added irrigation zone ' . $data['name'] . '.');
        }
        return $created;
    }

    public function updateIrrigationZone(int $id, array $body): array
    {
        $existing = $this->irrigationZoneById($id);
        $this->assertFresh($existing, $body);
        $data = $this->irrigationZoneInput($body, $existing);
        $stmt = $this->pdo->prepare(
            "UPDATE `{$this->irrigationZones}` SET name = ?, feature_id = ?, water_asset_id = ?, irrigation_type = ?,
             emitter_rate_lph = ?, run_minutes = ?, interval_days = ?, start_time = ?, active = ?, last_run_on = ?, notes = ?, version = version + 1
             WHERE id = ? AND farm_id = ?"
        );
        $stmt->execute([
            $data['name'], $data['feature_id'], $data['water_asset_id'], $data['irrigation_type'],
            $data['emitter_rate_lph'], $data['run_minutes'], $data['interval_days'], $data['start_time'],
            $data['active'], $data['last_run_on'], $data['notes'], $id, $this->farmId,
        ]);
        return $this->irrigationZoneById($id);
    }

    public function deleteIrrigationZone(int $id): void
    {
        $existing = $this->irrigationZoneById($id);
        $stmt = $this->pdo->prepare("DELETE FROM `{$this->irrigationZones}` WHERE id = ? AND farm_id = ?");
        $stmt->execute([$id, $this->farmId]);
        if ($existing['feature_id'] !== null) {
            $this->log('feature', $existing['feature_id'], 'update', 'Deleted irrigation zone ' . $existing['name'] . '.');
        }
    }

    /* --------------------------- area sections --------------------------- */

    private function sectionPoints(float $lat, float $lng, float $width, float $height, float $rotation): array
    {
        $angle = deg2rad($rotation);
        $cos = cos($angle);
        $sin = sin($angle);
        $metresLng = 111320 * max(0.01, cos(deg2rad($lat)));
        $corners = [[-$width / 2, -$height / 2], [$width / 2, -$height / 2], [$width / 2, $height / 2], [-$width / 2, $height / 2]];
        $points = [];
        foreach ($corners as [$x, $y]) {
            $east = $x * $cos - $y * $sin;
            $north = $x * $sin + $y * $cos;
            $points[] = [round($lat + $north / 110574, 7), round($lng + $east / $metresLng, 7)];
        }
        return $points;
    }

    private function sectionOut(array $row): array
    {
        $lat = (float) $row['lat'];
        $lng = (float) $row['lng'];
        $width = (float) $row['width_m'];
        $height = (float) $row['height_m'];
        $rotation = (float) $row['rotation_deg'];
        return [
            'id' => (int) $row['id'],
            'farm_id' => (int) $row['farm_id'],
            'feature_id' => (int) $row['feature_id'],
            'feature_name' => (string) ($row['feature_name'] ?? ''),
            'name' => (string) $row['name'],
            'section_type' => (string) $row['section_type'],
            'severity' => (int) $row['severity'],
            'lat' => $lat,
            'lng' => $lng,
            'width_m' => $width,
            'height_m' => $height,
            'rotation_deg' => $rotation,
            'notes' => (string) $row['notes'],
            'next_check_on' => ($row['next_check_on'] ?? null) === null ? null : (string) $row['next_check_on'],
            'last_checked_on' => ($row['last_checked_on'] ?? null) === null ? null : (string) $row['last_checked_on'],
            'points' => $this->sectionPoints($lat, $lng, $width, $height, $rotation),
            'version' => (int) $row['version'],
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
        ];
    }

    private function sectionHistoryOut(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'action' => (string) $row['action'],
            'name' => (string) $row['name'],
            'section_type' => (string) $row['section_type'],
            'severity' => (int) $row['severity'],
            'width_m' => (float) $row['width_m'],
            'height_m' => (float) $row['height_m'],
            'notes' => (string) $row['notes'],
            'created_at' => (string) $row['created_at'],
        ];
    }

    private function sectionHistoryFor(int $sectionId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT * FROM `{$this->areaSectionHistory}` WHERE farm_id = ? AND section_id = ? ORDER BY created_at DESC, id DESC LIMIT 50"
        );
        $stmt->execute([$this->farmId, $sectionId]);
        return array_map(fn (array $row): array => $this->sectionHistoryOut($row), $stmt->fetchAll());
    }

    /** All section history rows for a farm, grouped by section and capped at 50 each. */
    private function sectionHistoryByFarm(): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT * FROM `{$this->areaSectionHistory}` WHERE farm_id = ? ORDER BY section_id, created_at DESC, id DESC"
        );
        $stmt->execute([$this->farmId]);
        $grouped = [];
        foreach ($stmt->fetchAll() as $row) {
            $sectionId = (int) $row['section_id'];
            if (count($grouped[$sectionId] ?? []) >= 50) {
                continue;
            }
            $grouped[$sectionId][] = $this->sectionHistoryOut($row);
        }
        return $grouped;
    }

    private function recordSectionHistory(int $sectionId, array $section, string $action): void
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$this->areaSectionHistory}` (farm_id, section_id, feature_id, action, name, section_type, severity, width_m, height_m, notes)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([
            $this->farmId, $sectionId, (int) $section['feature_id'], $action, (string) $section['name'],
            (string) $section['section_type'], (int) $section['severity'], (float) $section['width_m'],
            (float) $section['height_m'], (string) $section['notes'],
        ]);
    }

    public function areaSections(?int $featureId = null): array
    {
        $sql = "SELECT s.*, f.name AS feature_name FROM `{$this->areaSections}` s
                INNER JOIN `{$this->features}` f ON f.id = s.feature_id AND f.farm_id = s.farm_id AND f.deleted_at IS NULL
                WHERE s.farm_id = ?";
        $values = [$this->farmId];
        if ($featureId !== null) {
            $sql .= ' AND s.feature_id = ?';
            $values[] = $featureId;
        }
        $sql .= ' ORDER BY s.feature_id, s.id';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($values);
        $history = $this->tableExists($this->areaSectionHistory) ? $this->sectionHistoryByFarm() : [];
        return array_map(function (array $row) use ($history): array {
            $out = $this->sectionOut($row);
            $out['history'] = $history[$out['id']] ?? [];
            return $out;
        }, $stmt->fetchAll());
    }

    private function sectionById(int $id): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT s.*, f.name AS feature_name FROM `{$this->areaSections}` s
             LEFT JOIN `{$this->features}` f ON f.id = s.feature_id AND f.farm_id = s.farm_id
             WHERE s.id = ? AND s.farm_id = ?"
        );
        $stmt->execute([$id, $this->farmId]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            throw new FarmStoreError(404, 'Area section not found.');
        }
        $out = $this->sectionOut($row);
        $out['history'] = $this->sectionHistoryFor($out['id']);
        return $out;
    }

    private function sectionInput(array $body, ?array $existing = null): array
    {
        $pick = static fn (string $key) => array_key_exists($key, $body) ? $body[$key] : ($existing[$key] ?? null);
        $featureId = (int) $pick('feature_id');
        $feature = $featureId > 0 ? $this->feature($featureId) : null;
        if (!$feature || ($feature['geometry_type'] ?? 'polygon') === 'line') {
            throw new FarmStoreError(400, 'Choose an area for this section.');
        }
        if (in_array((string) ($feature['category'] ?? ''), ['tree', 'building', 'road'], true)) {
            throw new FarmStoreError(400, 'Choose a pasture, crop, garden or other open area for this section.');
        }
        $name = mb_substr(trim((string) $pick('name')), 0, 120);
        $type = strtolower(trim((string) $pick('section_type')));
        if (!in_array($type, self::SECTION_TYPES, true)) {
            throw new FarmStoreError(400, 'Choose pest, bad soil or problem weed for the section type.');
        }
        $severity = (int) $pick('severity');
        if ($severity < 1 || $severity > 5) {
            throw new FarmStoreError(400, 'Choose a section grade from 1 to 5.');
        }
        $lat = filter_var($pick('lat'), FILTER_VALIDATE_FLOAT);
        $lng = filter_var($pick('lng'), FILTER_VALIDATE_FLOAT);
        if ($lat === false || $lng === false || abs($lat) > 85 || abs($lng) > 180) {
            throw new FarmStoreError(400, 'Choose a place on the map inside the area.');
        }
        $width = filter_var($pick('width_m'), FILTER_VALIDATE_FLOAT);
        $height = filter_var($pick('height_m'), FILTER_VALIDATE_FLOAT);
        if ($width === false || $height === false || $width < 0.5 || $height < 0.5 || $width > 5000 || $height > 5000) {
            throw new FarmStoreError(400, 'Enter a section width and height from 0.5 to 5000 metres.');
        }
        $rotation = filter_var($pick('rotation_deg') === null || $pick('rotation_deg') === '' ? 0 : $pick('rotation_deg'), FILTER_VALIDATE_FLOAT);
        if ($rotation === false || $rotation < -360 || $rotation > 360) {
            throw new FarmStoreError(400, 'Enter a rotation from -360 to 360 degrees.');
        }
        if (!point_in_polygon((float) $lat, (float) $lng, $feature['points'])) {
            throw new FarmStoreError(400, 'Place the section inside the selected area.');
        }
        $points = $this->sectionPoints((float) $lat, (float) $lng, (float) $width, (float) $height, (float) $rotation);
        foreach ($points as $point) {
            if (!point_in_polygon((float) $point[0], (float) $point[1], $feature['points'])) {
                throw new FarmStoreError(400, 'Keep the whole section inside the area. Make it smaller or move it from the edge.');
            }
        }
        return [
            'feature_id' => $featureId,
            'name' => $name,
            'section_type' => $type,
            'severity' => $severity,
            'lat' => round((float) $lat, 7),
            'lng' => round((float) $lng, 7),
            'width_m' => round((float) $width, 2),
            'height_m' => round((float) $height, 2),
            'rotation_deg' => round((float) $rotation, 1),
            'notes' => mb_substr(trim((string) $pick('notes')), 0, 500),
            'next_check_on' => $this->optionalDate($body, 'next_check_on', $existing),
            'last_checked_on' => $this->optionalDate($body, 'last_checked_on', $existing),
        ];
    }

    public function createAreaSection(array $body): array
    {
        $data = $this->sectionInput($body);
        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$this->areaSections}` (farm_id, feature_id, name, section_type, severity, lat, lng, width_m, height_m, rotation_deg, notes, next_check_on, last_checked_on)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([
            $this->farmId, $data['feature_id'], $data['name'], $data['section_type'], $data['severity'],
            $data['lat'], $data['lng'], $data['width_m'], $data['height_m'], $data['rotation_deg'], $data['notes'],
            $data['next_check_on'], $data['last_checked_on'],
        ]);
        $created = $this->sectionById((int) $this->pdo->lastInsertId());
        $this->recordSectionHistory($created['id'], $created, 'created');
        $this->log('feature', $data['feature_id'], 'update', 'Added monitoring section ' . ($data['name'] ?: ucfirst(str_replace('_', ' ', $data['section_type']))) . '.');
        return $this->sectionById($created['id']);
    }

    public function updateAreaSection(int $id, array $body): array
    {
        $existing = $this->sectionById($id);
        $this->assertFresh($existing, $body);
        $data = $this->sectionInput($body, $existing);
        $stmt = $this->pdo->prepare(
            "UPDATE `{$this->areaSections}` SET feature_id = ?, name = ?, section_type = ?, severity = ?, lat = ?, lng = ?,
             width_m = ?, height_m = ?, rotation_deg = ?, notes = ?, next_check_on = ?, last_checked_on = ?, version = version + 1 WHERE id = ? AND farm_id = ?"
        );
        $stmt->execute([
            $data['feature_id'], $data['name'], $data['section_type'], $data['severity'], $data['lat'], $data['lng'],
            $data['width_m'], $data['height_m'], $data['rotation_deg'], $data['notes'],
            $data['next_check_on'], $data['last_checked_on'], $id, $this->farmId,
        ]);
        $updated = $this->sectionById($id);
        $this->recordSectionHistory($id, $updated, 'updated');
        $this->log('feature', $data['feature_id'], 'update', 'Changed monitoring section ' . ($data['name'] ?: ucfirst(str_replace('_', ' ', $data['section_type']))) . '.');
        $updated['history'] = $this->sectionHistoryFor($id);
        return $updated;
    }

    public function deleteAreaSection(int $id): void
    {
        $existing = $this->sectionById($id);
        $stmt = $this->pdo->prepare("DELETE FROM `{$this->areaSections}` WHERE id = ? AND farm_id = ?");
        $stmt->execute([$id, $this->farmId]);
        if ($this->tableExists($this->areaSectionHistory)) {
            $del = $this->pdo->prepare("DELETE FROM `{$this->areaSectionHistory}` WHERE farm_id = ? AND section_id = ?");
            $del->execute([$this->farmId, $id]);
        }
        foreach ([$this->records, $this->soilTests, $this->soilApplications] as $table) {
            if ($this->tableExists($table)) {
                $unlink = $this->pdo->prepare("UPDATE `{$table}` SET section_id = NULL WHERE farm_id = ? AND section_id = ?");
                $unlink->execute([$this->farmId, $id]);
            }
        }
        $this->log('feature', $existing['feature_id'], 'update', 'Deleted monitoring section ' . ($existing['name'] ?: ucfirst(str_replace('_', ' ', $existing['section_type']))) . '.');
    }

    /* ------------------------------ soil tests ------------------------------ */

    public function soilTests(?int $featureId = null): array
    {
        $sql = "SELECT t.*, f.name AS feature_name, s.name AS section_name FROM `{$this->soilTests}` t
                LEFT JOIN `{$this->features}` f ON f.id = t.feature_id AND f.farm_id = t.farm_id
                LEFT JOIN `{$this->areaSections}` s ON s.id = t.section_id AND s.farm_id = t.farm_id
                WHERE t.farm_id = ? AND (t.feature_id IS NULL OR (f.id IS NOT NULL AND f.deleted_at IS NULL))";
        $values = [$this->farmId];
        if ($featureId !== null) {
            $sql .= ' AND t.feature_id = ?';
            $values[] = $featureId;
        }
        $sql .= ' ORDER BY (t.sampled_on IS NULL), t.sampled_on DESC, t.id DESC';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($values);
        $rows = $stmt->fetchAll();
        $depths = [];
        $depthStmt = $this->pdo->prepare(
            "SELECT * FROM `{$this->soilDepths}` WHERE farm_id = ? ORDER BY test_id, sort_order, depth_from_cm, id"
        );
        $depthStmt->execute([$this->farmId]);
        foreach ($depthStmt->fetchAll() as $depth) {
            $depths[(int) $depth['test_id']][] = $this->soilDepthOut($depth);
        }
        return array_map(function (array $row) use ($depths): array {
            $out = $this->soilTestOut($row);
            $out['depths'] = $depths[$out['id']] ?? [];
            return $out;
        }, $rows);
    }

    private function soilDepthOut(array $row): array
    {
        $number = static fn (mixed $value): ?float => $value === null ? null : (float) $value;
        return [
            'id' => (int) $row['id'],
            'test_id' => (int) $row['test_id'],
            'depth_from_cm' => (int) $row['depth_from_cm'],
            'depth_to_cm' => (int) $row['depth_to_cm'],
            'ph' => $number($row['ph']),
            'organic_carbon_pct' => $number($row['organic_carbon_pct']),
            'nitrogen' => $number($row['nitrogen']),
            'phosphorus' => $number($row['phosphorus']),
            'potassium' => $number($row['potassium']),
            'sulfur' => $number($row['sulfur']),
            'calcium' => $number($row['calcium']),
            'magnesium' => $number($row['magnesium']),
            'lime_requirement_t_ha' => $number($row['lime_requirement_t_ha']),
            'note' => (string) $row['note'],
            'sort_order' => (int) $row['sort_order'],
        ];
    }

    private function soilTestOut(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'farm_id' => (int) $row['farm_id'],
            'feature_id' => $row['feature_id'] === null ? null : (int) $row['feature_id'],
            'feature_name' => (string) ($row['feature_name'] ?? ''),
            'section_id' => ($row['section_id'] ?? null) === null ? null : (int) $row['section_id'],
            'section_name' => (string) ($row['section_name'] ?? ''),
            'lat' => ($row['lat'] ?? null) === null ? null : (float) $row['lat'],
            'lng' => ($row['lng'] ?? null) === null ? null : (float) $row['lng'],
            'lab_name' => (string) $row['lab_name'],
            'sample_ref' => (string) $row['sample_ref'],
            'sampled_on' => $row['sampled_on'] === null ? null : (string) $row['sampled_on'],
            'received_on' => $row['received_on'] === null ? null : (string) $row['received_on'],
            'next_due_on' => ($row['next_due_on'] ?? null) === null ? null : (string) $row['next_due_on'],
            'notes' => (string) $row['notes'],
            'version' => (int) $row['version'],
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
        ];
    }

    private function soilTestById(int $id): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT t.*, f.name AS feature_name, s.name AS section_name FROM `{$this->soilTests}` t
             LEFT JOIN `{$this->features}` f ON f.id = t.feature_id AND f.farm_id = t.farm_id
             LEFT JOIN `{$this->areaSections}` s ON s.id = t.section_id AND s.farm_id = t.farm_id
             WHERE t.id = ? AND t.farm_id = ?"
        );
        $stmt->execute([$id, $this->farmId]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            throw new FarmStoreError(404, 'Soil test not found.');
        }
        $out = $this->soilTestOut($row);
        $depthStmt = $this->pdo->prepare(
            "SELECT * FROM `{$this->soilDepths}` WHERE test_id = ? AND farm_id = ? ORDER BY sort_order, depth_from_cm, id"
        );
        $depthStmt->execute([$id, $this->farmId]);
        $out['depths'] = array_map(fn (array $depth): array => $this->soilDepthOut($depth), $depthStmt->fetchAll());
        return $out;
    }

    private function soilTestInput(array $body, ?array $existing = null): array
    {
        $pick = static fn (string $key) => array_key_exists($key, $body) ? $body[$key] : ($existing[$key] ?? null);
        $featureId = null;
        $featureRaw = $pick('feature_id');
        if ($featureRaw !== null && $featureRaw !== '') {
            $feature = is_numeric($featureRaw) ? $this->feature((int) $featureRaw) : null;
            if (!$feature || ($feature['geometry_type'] ?? 'polygon') === 'line') {
                throw new FarmStoreError(400, 'Choose an area for this soil test.');
            }
            $featureId = (int) $featureRaw;
        }
        $sectionId = null;
        $sectionRaw = $pick('section_id');
        if ($sectionRaw !== null && $sectionRaw !== '' && (int) $sectionRaw > 0) {
            $section = $this->sectionById((int) $sectionRaw);
            if ($featureId !== null && (int) $section['feature_id'] !== $featureId) {
                throw new FarmStoreError(400, 'Choose a section in the selected area.');
            }
            $sectionId = (int) $section['id'];
            $featureId = (int) $section['feature_id'];
        }
        $lat = filter_var($pick('lat'), FILTER_VALIDATE_FLOAT);
        $lng = filter_var($pick('lng'), FILTER_VALIDATE_FLOAT);
        if ($lat === false || $lng === false || abs((float) $lat) > 85 || abs((float) $lng) > 180) {
            $lat = null;
            $lng = null;
        }
        if (($pick('lat') === null || $pick('lat') === '') && ($pick('lng') === null || $pick('lng') === '')) {
            $lat = null;
            $lng = null;
        } elseif ($lat === null || $lng === null) {
            throw new FarmStoreError(400, 'Enter both a latitude and longitude for the sample point.');
        }
        $labName = mb_substr(trim((string) $pick('lab_name')), 0, 120);
        if ($labName === '') {
            throw new FarmStoreError(400, 'Add the lab name.');
        }
        $depthsRaw = array_key_exists('depths', $body) ? $body['depths'] : null;
        if (!is_array($depthsRaw) || count($depthsRaw) < 1) {
            throw new FarmStoreError(400, 'Add at least one depth row to the soil test.');
        }
        if (count($depthsRaw) > 20) {
            throw new FarmStoreError(400, 'A soil test can have 20 depth rows or fewer.');
        }
        $number = static function (mixed $value, float $min, float $max, string $message): ?float {
            if ($value === null || $value === '') {
                return null;
            }
            if (!is_numeric($value) || (float) $value < $min || (float) $value > $max) {
                throw new FarmStoreError(400, $message);
            }
            return (float) $value;
        };
        $depths = [];
        foreach (array_values($depthsRaw) as $index => $row) {
            if (!is_array($row)) {
                throw new FarmStoreError(400, 'Each depth row must have depths and results.');
            }
            $from = $number($row['depth_from_cm'] ?? null, 0, 500, 'Enter a depth start from 0 to 500 cm.');
            $to = $number($row['depth_to_cm'] ?? null, 0, 500, 'Enter a depth end from 0 to 500 cm.');
            if ($from === null || $to === null || $to <= $from) {
                throw new FarmStoreError(400, 'Each depth row needs an end deeper than its start.');
            }
            $depths[] = [
                'depth_from_cm' => (int) round($from),
                'depth_to_cm' => (int) round($to),
                'ph' => $number($row['ph'] ?? null, 0, 14, 'Enter a pH from 0 to 14.'),
                'organic_carbon_pct' => $number($row['organic_carbon_pct'] ?? null, 0, 100, 'Enter organic carbon from 0 to 100 percent.'),
                'nitrogen' => $number($row['nitrogen'] ?? null, 0, 100000, 'Enter nitrogen from 0 to 100000.'),
                'phosphorus' => $number($row['phosphorus'] ?? null, 0, 100000, 'Enter phosphorus from 0 to 100000.'),
                'potassium' => $number($row['potassium'] ?? null, 0, 100000, 'Enter potassium from 0 to 100000.'),
                'sulfur' => $number($row['sulfur'] ?? null, 0, 100000, 'Enter sulfur from 0 to 100000.'),
                'calcium' => $number($row['calcium'] ?? null, 0, 100000, 'Enter calcium from 0 to 100000.'),
                'magnesium' => $number($row['magnesium'] ?? null, 0, 100000, 'Enter magnesium from 0 to 100000.'),
                'lime_requirement_t_ha' => $number($row['lime_requirement_t_ha'] ?? null, 0, 100, 'Enter lime requirement from 0 to 100 t/ha.'),
                'note' => mb_substr(trim((string) ($row['note'] ?? '')), 0, 240),
                'sort_order' => $index,
            ];
        }
        usort($depths, static fn (array $a, array $b): int => [$a['depth_from_cm'], $a['depth_to_cm']] <=> [$b['depth_from_cm'], $b['depth_to_cm']]);
        foreach ($depths as $index => &$depthRow) {
            $depthRow['sort_order'] = $index;
        }
        unset($depthRow);
        $sampled = $this->dateField($body, 'sampled_on', $existing);
        $received = $this->dateField($body, 'received_on', $existing);
        return [
            'feature_id' => $featureId,
            'section_id' => $sectionId,
            'lat' => $lat === null ? null : round((float) $lat, 7),
            'lng' => $lng === null ? null : round((float) $lng, 7),
            'lab_name' => $labName,
            'sample_ref' => mb_substr(trim((string) $pick('sample_ref')), 0, 80),
            'sampled_on' => $sampled,
            'received_on' => $received,
            'next_due_on' => $this->optionalDate($body, 'next_due_on', $existing),
            'notes' => mb_substr(trim((string) $pick('notes')), 0, 500),
            'depths' => $depths,
        ];
    }

    private function insertSoilDepths(int $testId, array $depths): void
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$this->soilDepths}` (farm_id, test_id, depth_from_cm, depth_to_cm, ph, organic_carbon_pct, nitrogen, phosphorus, potassium, sulfur, calcium, magnesium, lime_requirement_t_ha, note, sort_order)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        foreach ($depths as $depth) {
            $stmt->execute([
                $this->farmId, $testId, $depth['depth_from_cm'], $depth['depth_to_cm'], $depth['ph'],
                $depth['organic_carbon_pct'], $depth['nitrogen'], $depth['phosphorus'], $depth['potassium'],
                $depth['sulfur'], $depth['calcium'], $depth['magnesium'], $depth['lime_requirement_t_ha'],
                $depth['note'], $depth['sort_order'],
            ]);
        }
    }

    public function createSoilTest(array $body): array
    {
        $data = $this->soilTestInput($body);
        $ownTransaction = !$this->pdo->inTransaction();
        if ($ownTransaction) {
            $this->pdo->beginTransaction();
        }
        try {
            $stmt = $this->pdo->prepare(
                "INSERT INTO `{$this->soilTests}` (farm_id, feature_id, section_id, lat, lng, lab_name, sample_ref, sampled_on, received_on, next_due_on, notes) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $stmt->execute([
                $this->farmId, $data['feature_id'], $data['section_id'], $data['lat'], $data['lng'],
                $data['lab_name'], $data['sample_ref'], $data['sampled_on'], $data['received_on'],
                $data['next_due_on'], $data['notes'],
            ]);
            $id = (int) $this->pdo->lastInsertId();
            $this->insertSoilDepths($id, $data['depths']);
            if ($ownTransaction) {
                $this->pdo->commit();
            }
        } catch (Throwable $error) {
            if ($ownTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }
        $this->log('farm', $this->farmId, 'create', 'Added soil test ' . $data['lab_name'] . '.');
        return $this->soilTestById($id);
    }

    public function updateSoilTest(int $id, array $body): array
    {
        $existing = $this->soilTestById($id);
        $this->assertFresh($existing, $body);
        $data = $this->soilTestInput($body, $existing);
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare(
                "UPDATE `{$this->soilTests}` SET feature_id = ?, section_id = ?, lat = ?, lng = ?, lab_name = ?, sample_ref = ?, sampled_on = ?, received_on = ?, next_due_on = ?, notes = ?, version = version + 1
                 WHERE id = ? AND farm_id = ?"
            );
            $stmt->execute([
                $data['feature_id'], $data['section_id'], $data['lat'], $data['lng'], $data['lab_name'],
                $data['sample_ref'], $data['sampled_on'], $data['received_on'], $data['next_due_on'],
                $data['notes'], $id, $this->farmId,
            ]);
            $delete = $this->pdo->prepare("DELETE FROM `{$this->soilDepths}` WHERE test_id = ? AND farm_id = ?");
            $delete->execute([$id, $this->farmId]);
            $this->insertSoilDepths($id, $data['depths']);
            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }
        $this->log('farm', $this->farmId, 'update', 'Changed soil test ' . $data['lab_name'] . '.');
        return $this->soilTestById($id);
    }

    public function deleteSoilTest(int $id): void
    {
        $existing = $this->soilTestById($id);
        $stmt = $this->pdo->prepare("DELETE FROM `{$this->soilDepths}` WHERE test_id = ? AND farm_id = ?");
        $stmt->execute([$id, $this->farmId]);
        $stmt = $this->pdo->prepare("DELETE FROM `{$this->soilTests}` WHERE id = ? AND farm_id = ?");
        $stmt->execute([$id, $this->farmId]);
        $this->log('farm', $this->farmId, 'delete', 'Removed soil test ' . $existing['lab_name'] . '.');
    }

    /* -------------------------- soil applications -------------------------- */

    public function soilApplications(?int $featureId = null): array
    {
        $sql = "SELECT a.*, f.name AS feature_name, s.name AS section_name FROM `{$this->soilApplications}` a
                INNER JOIN `{$this->features}` f ON f.id = a.feature_id AND f.farm_id = a.farm_id AND f.deleted_at IS NULL
                LEFT JOIN `{$this->areaSections}` s ON s.id = a.section_id AND s.farm_id = a.farm_id
                WHERE a.farm_id = ?";
        $values = [$this->farmId];
        if ($featureId !== null) {
            $sql .= ' AND a.feature_id = ?';
            $values[] = $featureId;
        }
        $sql .= ' ORDER BY (a.applied_on IS NULL), a.applied_on DESC, a.id DESC';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($values);
        return array_map(fn (array $row): array => $this->soilApplicationOut($row), $stmt->fetchAll());
    }

    private function soilApplicationOut(array $row): array
    {
        $number = static fn (mixed $value): ?float => $value === null ? null : (float) $value;
        return [
            'id' => (int) $row['id'],
            'farm_id' => (int) $row['farm_id'],
            'feature_id' => $row['feature_id'] === null ? null : (int) $row['feature_id'],
            'feature_name' => (string) ($row['feature_name'] ?? ''),
            'section_id' => ($row['section_id'] ?? null) === null ? null : (int) $row['section_id'],
            'section_name' => (string) ($row['section_name'] ?? ''),
            'applied_on' => $row['applied_on'] === null ? null : (string) $row['applied_on'],
            'kind' => (string) $row['kind'],
            'product' => (string) $row['product'],
            'quantity' => (float) $row['quantity'],
            'unit' => (string) $row['unit'],
            'n_pct' => $number($row['n_pct']),
            'p_pct' => $number($row['p_pct']),
            'k_pct' => $number($row['k_pct']),
            's_pct' => $number($row['s_pct']),
            'lime_equivalent_pct' => $number($row['lime_equivalent_pct']),
            'notes' => (string) $row['notes'],
            'version' => (int) $row['version'],
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
        ];
    }

    private function soilApplicationById(int $id): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT a.*, f.name AS feature_name, s.name AS section_name FROM `{$this->soilApplications}` a
             LEFT JOIN `{$this->features}` f ON f.id = a.feature_id AND f.farm_id = a.farm_id
             LEFT JOIN `{$this->areaSections}` s ON s.id = a.section_id AND s.farm_id = a.farm_id
             WHERE a.id = ? AND a.farm_id = ?"
        );
        $stmt->execute([$id, $this->farmId]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            throw new FarmStoreError(404, 'Soil application not found.');
        }
        return $this->soilApplicationOut($row);
    }

    private function soilApplicationInput(array $body, ?array $existing = null): array
    {
        $pick = static fn (string $key) => array_key_exists($key, $body) ? $body[$key] : ($existing[$key] ?? null);
        $feature = is_numeric($pick('feature_id')) ? $this->feature((int) $pick('feature_id')) : null;
        if (!$feature || ($feature['geometry_type'] ?? 'polygon') === 'line') {
            throw new FarmStoreError(400, 'Choose the area for this application.');
        }
        $sectionId = null;
        $sectionRaw = $pick('section_id');
        if ($sectionRaw !== null && $sectionRaw !== '' && (int) $sectionRaw > 0) {
            $section = $this->sectionById((int) $sectionRaw);
            if ((int) $section['feature_id'] !== (int) $feature['id']) {
                throw new FarmStoreError(400, 'Choose a section in the selected area.');
            }
            $sectionId = (int) $section['id'];
        }
        $kind = strtolower(trim((string) $pick('kind')));
        if (!in_array($kind, self::SOIL_APPLICATION_KINDS, true)) {
            throw new FarmStoreError(400, 'Choose lime or fertiliser for the application.');
        }
        $product = mb_substr(trim((string) $pick('product')), 0, 120);
        if ($product === '') {
            throw new FarmStoreError(400, 'Add the lime or fertiliser product name.');
        }
        $quantity = filter_var($pick('quantity'), FILTER_VALIDATE_FLOAT);
        if ($quantity === false || $quantity <= 0 || $quantity > 1000000000) {
            throw new FarmStoreError(400, 'Enter a quantity greater than 0.');
        }
        $unit = trim((string) $pick('unit'));
        if (!in_array($unit, self::SOIL_APPLICATION_UNITS, true)) {
            throw new FarmStoreError(400, 'Choose kg, t, L or g for the quantity unit.');
        }
        $appliedOn = $this->dateField($body, 'applied_on', $existing);
        if ($appliedOn === null) {
            throw new FarmStoreError(400, 'Choose the application date.');
        }
        $pct = static function (mixed $value, string $message): ?float {
            if ($value === null || $value === '') {
                return null;
            }
            if (!is_numeric($value) || (float) $value < 0 || (float) $value > 100) {
                throw new FarmStoreError(400, $message);
            }
            return round((float) $value, 2);
        };
        return [
            'feature_id' => (int) $feature['id'],
            'applied_on' => $appliedOn,
            'kind' => $kind,
            'product' => $product,
            'quantity' => round((float) $quantity, 3),
            'unit' => $unit,
            'n_pct' => $pct($pick('n_pct'), 'Enter nitrogen percent from 0 to 100.'),
            'p_pct' => $pct($pick('p_pct'), 'Enter phosphorus percent from 0 to 100.'),
            'k_pct' => $pct($pick('k_pct'), 'Enter potassium percent from 0 to 100.'),
            's_pct' => $pct($pick('s_pct'), 'Enter sulfur percent from 0 to 100.'),
            'lime_equivalent_pct' => $pct($pick('lime_equivalent_pct'), 'Enter lime equivalent percent from 0 to 100.'),
            'section_id' => $sectionId,
            'notes' => mb_substr(trim((string) $pick('notes')), 0, 500),
        ];
    }

    public function createSoilApplication(array $body): array
    {
        $data = $this->soilApplicationInput($body);
        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$this->soilApplications}` (farm_id, feature_id, section_id, applied_on, kind, product, quantity, unit, n_pct, p_pct, k_pct, s_pct, lime_equivalent_pct, notes)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([
            $this->farmId, $data['feature_id'], $data['section_id'], $data['applied_on'], $data['kind'], $data['product'],
            $data['quantity'], $data['unit'], $data['n_pct'], $data['p_pct'], $data['k_pct'], $data['s_pct'],
            $data['lime_equivalent_pct'], $data['notes'],
        ]);
        $created = $this->soilApplicationById((int) $this->pdo->lastInsertId());
        $this->log('feature', $data['feature_id'], 'update', 'Added ' . $data['kind'] . ' application ' . $data['product'] . '.');
        return $created;
    }

    public function updateSoilApplication(int $id, array $body): array
    {
        $existing = $this->soilApplicationById($id);
        $this->assertFresh($existing, $body);
        $data = $this->soilApplicationInput($body, $existing);
        $stmt = $this->pdo->prepare(
            "UPDATE `{$this->soilApplications}` SET feature_id = ?, section_id = ?, applied_on = ?, kind = ?, product = ?, quantity = ?, unit = ?, n_pct = ?, p_pct = ?, k_pct = ?, s_pct = ?, lime_equivalent_pct = ?, notes = ?, version = version + 1
             WHERE id = ? AND farm_id = ?"
        );
        $stmt->execute([
            $data['feature_id'], $data['section_id'], $data['applied_on'], $data['kind'], $data['product'], $data['quantity'], $data['unit'],
            $data['n_pct'], $data['p_pct'], $data['k_pct'], $data['s_pct'], $data['lime_equivalent_pct'], $data['notes'],
            $id, $this->farmId,
        ]);
        $this->log('feature', $data['feature_id'], 'update', 'Changed ' . $data['kind'] . ' application ' . $data['product'] . '.');
        return $this->soilApplicationById($id);
    }

    public function deleteSoilApplication(int $id): void
    {
        $existing = $this->soilApplicationById($id);
        $stmt = $this->pdo->prepare("DELETE FROM `{$this->soilApplications}` WHERE id = ? AND farm_id = ?");
        $stmt->execute([$id, $this->farmId]);
        $this->log('feature', (int) $existing['feature_id'], 'update', 'Deleted ' . $existing['kind'] . ' application ' . $existing['product'] . '.');
    }

    /** Lime and nutrient balances by area, plus harvest yield and input rows by year. */
    public function soilNutritionSummary(): array
    {
        $areas = array_values(array_filter($this->features(), static fn (array $feature): bool => ($feature['geometry_type'] ?? 'polygon') !== 'line'));
        $areaById = [];
        $balances = [];
        foreach ($areas as $area) {
            $id = (int) $area['id'];
            $areaById[$id] = $area;
            $balances[$id] = [
                'feature_id' => $id,
                'feature_name' => (string) $area['name'],
                'area_ha' => round(((float) ($area['area_sqm'] ?? 0)) / 10000, 4),
                'lime_recommended_t' => 0.0,
                'lime_suggested_rate_t_ha' => null,
                'lime_applied_t' => 0.0,
                'lime_equivalent_t' => 0.0,
                'lime_balance_t' => 0.0,
                'lime_gap_t' => 0.0,
                'lime_explanation' => 'Add a soil test to calculate the lime need for this area.',
                'fertiliser_kg' => 0.0,
                'lime_kg' => 0.0,
                'total_input_kg' => 0.0,
                'n_kg' => 0.0,
                'p_kg' => 0.0,
                'k_kg' => 0.0,
                's_kg' => 0.0,
            ];
        }
        $latestTest = [];
        foreach ($this->soilTests() as $test) {
            $areaId = (int) ($test['feature_id'] ?? 0);
            if ($areaId <= 0 || isset($latestTest[$areaId])) {
                continue;
            }
            $latestTest[$areaId] = $test;
        }
        foreach ($latestTest as $areaId => $test) {
            if (!isset($balances[$areaId])) {
                continue;
            }
            $depths = $test['depths'] ?? [];
            usort($depths, static fn (array $a, array $b): int => $a['depth_from_cm'] <=> $b['depth_from_cm']);
            $limeRate = null;
            foreach ($depths as $depth) {
                if ($depth['lime_requirement_t_ha'] !== null) {
                    $limeRate = (float) $depth['lime_requirement_t_ha'];
                    break;
                }
            }
            if ($limeRate !== null) {
                $balances[$areaId]['lime_suggested_rate_t_ha'] = round($limeRate, 2);
                $balances[$areaId]['lime_recommended_t'] = round($limeRate * $balances[$areaId]['area_ha'], 3);
                $balances[$areaId]['lime_balance_t'] = $balances[$areaId]['lime_recommended_t'];
            }
        }
        $yearRows = [];
        $unitToKg = static function (string $unit): float {
            return match ($unit) {
                't' => 1000.0,
                'g' => 0.001,
                default => 1.0,
            };
        };
        foreach ($this->soilApplications() as $app) {
            $areaId = (int) ($app['feature_id'] ?? 0);
            if (!isset($balances[$areaId])) {
                continue;
            }
            $kg = (float) $app['quantity'] * $unitToKg((string) $app['unit']);
            if ($app['kind'] === 'lime') {
                $eqPct = $app['lime_equivalent_pct'] === null ? 100.0 : (float) $app['lime_equivalent_pct'];
                $balances[$areaId]['lime_kg'] += $kg;
                $balances[$areaId]['lime_applied_t'] += $kg / 1000;
                $balances[$areaId]['lime_equivalent_t'] += ($kg * $eqPct / 100) / 1000;
            } else {
                $balances[$areaId]['fertiliser_kg'] += $kg;
            }
            $balances[$areaId]['total_input_kg'] += $kg;
            foreach (['n', 'p', 'k', 's'] as $nutrient) {
                $pct = (float) ($app[$nutrient . '_pct'] ?? 0);
                $balances[$areaId][$nutrient . '_kg'] += $kg * $pct / 100;
            }
            $year = substr((string) ($app['applied_on'] ?? ''), 0, 4);
            if ($year === '') {
                continue;
            }
            $key = $areaId . ':' . $year;
            if (!isset($yearRows[$key])) {
                $yearRows[$key] = [
                    'feature_id' => $areaId, 'feature_name' => (string) $areaById[$areaId]['name'], 'year' => $year,
                    'yield_total' => 0.0, 'yield_unit' => '', 'yield_summary' => '', 'yield_by_unit' => [], 'harvest_count' => 0,
                    'input_kg' => 0.0, 'fertiliser_kg' => 0.0, 'lime_t' => 0.0,
                    'n_kg' => 0.0, 'p_kg' => 0.0, 'k_kg' => 0.0, 's_kg' => 0.0,
                ];
            }
            $yearRows[$key]['input_kg'] += $kg;
            if ($app['kind'] === 'lime') {
                $eqPct = $app['lime_equivalent_pct'] === null ? 100.0 : (float) $app['lime_equivalent_pct'];
                $yearRows[$key]['lime_t'] += ($kg * $eqPct / 100) / 1000;
            } else {
                $yearRows[$key]['fertiliser_kg'] += $kg;
            }
            foreach (['n', 'p', 'k', 's'] as $nutrient) {
                $pct = (float) ($app[$nutrient . '_pct'] ?? 0);
                $yearRows[$key][$nutrient . '_kg'] += $kg * $pct / 100;
            }
        }
        foreach ($balances as &$balance) {
            $balance['lime_balance_t'] = round($balance['lime_recommended_t'] - $balance['lime_equivalent_t'], 3);
            $balance['lime_gap_t'] = round(max(0.0, $balance['lime_balance_t']), 3);
            if ($balance['lime_suggested_rate_t_ha'] !== null) {
                $balance['lime_explanation'] = $balance['lime_gap_t'] > 0
                    ? 'Latest test suggests ' . $balance['lime_suggested_rate_t_ha'] . ' t/ha lime. Spread about ' . $balance['lime_gap_t'] . ' t lime equivalent over ' . $balance['area_ha'] . ' ha to cover the gap.'
                    : 'Applied lime equivalent covers the latest test recommendation for this area.';
            }
            foreach (['lime_recommended_t', 'lime_applied_t', 'lime_equivalent_t', 'lime_gap_t', 'fertiliser_kg', 'lime_kg', 'total_input_kg', 'n_kg', 'p_kg', 'k_kg', 's_kg'] as $field) {
                $balance[$field] = round($balance[$field], 3);
            }
        }
        unset($balance);
        $recordStmt = $this->pdo->prepare(
            "SELECT feature_id, record_date, yield_amount, yield_unit FROM `{$this->records}`
             WHERE farm_id = ? AND deleted_at IS NULL AND kind = 'harvest' AND record_date IS NOT NULL"
        );
        $recordStmt->execute([$this->farmId]);
        foreach ($recordStmt->fetchAll() as $record) {
            $areaId = (int) $record['feature_id'];
            $year = substr((string) $record['record_date'], 0, 4);
            if (!isset($areaById[$areaId]) || $year === '') {
                continue;
            }
            $key = $areaId . ':' . $year;
            if (!isset($yearRows[$key])) {
                $yearRows[$key] = [
                    'feature_id' => $areaId, 'feature_name' => (string) $areaById[$areaId]['name'], 'year' => $year,
                    'yield_total' => 0.0, 'yield_unit' => '', 'yield_summary' => '', 'yield_by_unit' => [], 'harvest_count' => 0,
                    'input_kg' => 0.0, 'fertiliser_kg' => 0.0, 'lime_t' => 0.0,
                    'n_kg' => 0.0, 'p_kg' => 0.0, 'k_kg' => 0.0, 's_kg' => 0.0,
                ];
            }
            if ($record['yield_amount'] !== null) {
                $unit = trim((string) $record['yield_unit']);
                $unit = $unit !== '' ? $unit : 'kg';
                $yearRows[$key]['yield_by_unit'][$unit] = ($yearRows[$key]['yield_by_unit'][$unit] ?? 0.0)
                    + (float) $record['yield_amount'];
            }
            $yearRows[$key]['harvest_count'] += 1;
        }
        $yieldInputs = [];
        foreach ($yearRows as $row) {
            $units = $row['yield_by_unit'];
            $row['yield_by_unit'] = [];
            if (count($units) === 1) {
                $unit = (string) array_key_first($units);
                $row['yield_total'] = round((float) $units[$unit], 2);
                $row['yield_unit'] = $unit;
                $row['yield_summary'] = rtrim(rtrim(number_format((float) $units[$unit], 2, '.', ''), '0'), '.') . ' ' . $unit;
            } elseif (count($units) > 1) {
                $row['yield_total'] = null;
                $row['yield_unit'] = '';
                $parts = [];
                foreach ($units as $unit => $amount) {
                    $parts[] = rtrim(rtrim(number_format((float) $amount, 2, '.', ''), '0'), '.') . ' ' . $unit;
                }
                $row['yield_summary'] = implode(' + ', $parts);
            } else {
                $row['yield_total'] = 0.0;
                $row['yield_unit'] = '';
                $row['yield_summary'] = '';
            }
            foreach (['input_kg', 'fertiliser_kg', 'lime_t', 'n_kg', 'p_kg', 'k_kg', 's_kg'] as $field) {
                $row[$field] = round($row[$field], 3);
            }
            $row['yield_per_input'] = $row['yield_total'] !== null && $row['input_kg'] > 0
                ? round((float) $row['yield_total'] / $row['input_kg'], 4) : null;
            $row['yield_per_n'] = $row['yield_total'] !== null && $row['n_kg'] > 0
                ? round((float) $row['yield_total'] / $row['n_kg'], 4) : null;
            $yieldInputs[] = $row;
        }
        usort($yieldInputs, static fn (array $a, array $b): int => [$a['feature_name'], $a['year']] <=> [$b['feature_name'], $b['year']]);
        return ['balances' => array_values($balances), 'yield_inputs' => $yieldInputs];
    }
    /* ------------------------------- equipment ------------------------------- */

    private function equipmentDate(mixed $raw, string $message): ?string
    {
        if ($raw === null) return null;
        if (!is_string($raw)) throw new FarmStoreError(400, $message);
        $text = trim($raw);
        if ($text === '') return null;
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $text);
        if (!$parsed || $parsed->format('Y-m-d') !== $text) {
            throw new FarmStoreError(400, $message);
        }
        return $text;
    }

    private function equipmentNumber(mixed $raw, string $message, ?float $min = 0): ?float
    {
        if ($raw === null) return null;
        if (is_string($raw) && trim($raw) === '') return null;
        if (!is_numeric($raw)) {
            throw new FarmStoreError(400, $message);
        }
        $value = (float) $raw;
        if (!is_finite($value) || ($min !== null && $value < $min)) {
            throw new FarmStoreError(400, $message);
        }
        return round($value, 3);
    }

    private function equipmentCoordinate(mixed $raw, float $limit, string $message): ?float
    {
        if ($raw === null || (is_string($raw) && trim($raw) === '')) return null;
        if (!is_numeric($raw)) throw new FarmStoreError(400, $message);
        $value = (float) $raw;
        if (!is_finite($value) || $value < -$limit || $value > $limit) throw new FarmStoreError(400, $message);
        return round($value, 7);
    }

    private function equipmentInput(array $body, ?array $existing = null): array
    {
        $get = static fn (string $key, mixed $default = '') => array_key_exists($key, $body)
            ? $body[$key]
            : ($existing !== null && array_key_exists($key, $existing) ? $existing[$key] : $default);
        $name = mb_substr(trim((string) $get('name')), 0, 120);
        if ($name === '') throw new FarmStoreError(400, 'Add an equipment name.');
        $types = ['tractor','implement','loader','telehandler','skid_steer','forklift','excavator','dozer','grader','backhoe','backhoe_attachment','vehicle','atv','trailer','slasher','mower','mulcher','plough','cultivator','harrow','rotary_hoe','ripper','roller','seeder','spreader','post_hole_digger','post_driver','carry_all','irrigator','sprayer','harvester','baler','bale_wrapper','hay_rake','feed_mixer','water_cart','mobile_yards','auger','chipper','log_splitter','stump_grinder','lucas_mill','bandsaw_mill','sawmill','other'];
        $type = (string) $get('equipment_type', 'tractor');
        if (!in_array($type, $types, true)) {
            throw new FarmStoreError(400, 'Choose a valid equipment type.');
        }
        $statuses = ['active','maintenance','out_of_service','sold','retired'];
        $status = (string) $get('status', 'active');
        if (!in_array($status, $statuses, true)) $status = $existing['status'] ?? 'active';
        $ownership = (string) $get('ownership', 'owned');
        if (!in_array($ownership, ['owned','leased','hired'], true)) $ownership = $existing['ownership'] ?? 'owned';
        $meterType = (string) $get('meter_type', 'hours');
        if (!in_array($meterType, ['hours','km'], true)) $meterType = $existing['meter_type'] ?? 'hours';
        $fuels = ['diesel','petrol','adblue','lpg','electric','manual','none','other'];
        $fuelType = (string) $get('fuel_type', 'diesel');
        if (!in_array($fuelType, $fuels, true)) $fuelType = $existing['fuel_type'] ?? 'diesel';
        $lat = $this->equipmentCoordinate($get('lat', null), 90, 'Latitude must be between -90 and 90.');
        $lng = $this->equipmentCoordinate($get('lng', null), 180, 'Longitude must be between -180 and 180.');
        if (($lat === null) !== ($lng === null)) {
            throw new FarmStoreError(400, 'Enter both latitude and longitude.');
        }
        $width = $this->equipmentNumber($get('width_m', 6), 'Enter a size of 0.5 to 500 metres.', null) ?? 6.0;
        $height = $this->equipmentNumber($get('height_m', 3), 'Enter a size of 0.5 to 500 metres.', null) ?? 3.0;
        if ($width < 0.5 || $width > 500 || $height < 0.5 || $height > 500) {
            throw new FarmStoreError(400, 'Enter a size of 0.5 to 500 metres.');
        }
        $rotation = $this->equipmentNumber($get('rotation_deg', 0), 'Enter a valid rotation.', null) ?? 0.0;
        $rotation = fmod($rotation, 360.0);
        if ($rotation > 180) $rotation -= 360;
        if ($rotation < -180) $rotation += 360;
        $year = $this->equipmentNumber($get('year', null), 'Enter a valid year.', null);
        if ($year !== null && ($year < 1900 || $year > 2200 || (float) (int) $year !== $year)) {
            throw new FarmStoreError(400, 'Enter a valid year.');
        }
        $areaId = null;
        $areaRaw = $get('assigned_area_id', null);
        if ($areaRaw !== null && !(is_string($areaRaw) && trim($areaRaw) === '')) {
            if (!is_numeric($areaRaw) || (float) (int) $areaRaw !== (float) $areaRaw || (int) $areaRaw <= 0) {
                throw new FarmStoreError(400, 'Choose a valid area.');
            }
            $areaId = (int) $areaRaw;
            $areaCheck = $this->pdo->prepare("SELECT id FROM `{$this->features}` WHERE id = ? AND farm_id = ?");
            $areaCheck->execute([$areaId, $this->farmId]);
            if (!$areaCheck->fetchColumn()) throw new FarmStoreError(400, 'Choose a valid area.');
        }
        return [
            'name' => $name,
            'equipment_type' => $type,
            'brand' => mb_substr(trim((string) $get('brand')), 0, 80),
            'model' => mb_substr(trim((string) $get('model')), 0, 80),
            'serial_number' => mb_substr(trim((string) $get('serial_number')), 0, 80),
            'registration' => mb_substr(trim((string) $get('registration')), 0, 40),
            'year' => $year === null ? null : (int) $year,
            'status' => $status,
            'ownership' => $ownership,
            'meter_type' => $meterType,
            'meter_reading' => $this->equipmentNumber($get('meter_reading', null), 'Enter a meter reading of 0 or more.'),
            'fuel_type' => $fuelType,
            'tank_capacity' => $this->equipmentNumber($get('tank_capacity', null), 'Enter a tank capacity of 0 or more.'),
            'service_interval_hours' => $this->equipmentNumber($get('service_interval_hours', null), 'Enter service hours of 0 or more.'),
            'service_interval_days' => ($v = $this->equipmentNumber($get('service_interval_days', null), 'Enter service days of 0 or more.')) === null ? null : (int) $v,
            'last_service_hours' => $this->equipmentNumber($get('last_service_hours', null), 'Enter service hours of 0 or more.'),
            'last_service_on' => $this->equipmentDate($get('last_service_on', null), 'Use a valid last service date.'),
            'next_service_hours' => $this->equipmentNumber($get('next_service_hours', null), 'Enter next service hours of 0 or more.'),
            'next_service_on' => $this->equipmentDate($get('next_service_on', null), 'Use a valid next service date.'),
            'purchase_on' => $this->equipmentDate($get('purchase_on', null), 'Use a valid purchase date.'),
            'purchase_price' => $this->equipmentNumber($get('purchase_price', null), 'Enter a price of 0 or more.'),
            'warranty_until' => $this->equipmentDate($get('warranty_until', null), 'Use a valid warranty date.'),
            'insurance_policy' => mb_substr(trim((string) $get('insurance_policy')), 0, 80),
            'insurance_until' => $this->equipmentDate($get('insurance_until', null), 'Use a valid insurance date.'),
            'registration_until' => $this->equipmentDate($get('registration_until', null), 'Use a valid registration date.'),
            'assigned_area_id' => $areaId,
            'lat' => $lat,
            'lng' => $lng,
            'width_m' => round($width, 2),
            'height_m' => round($height, 2),
            'rotation_deg' => round($rotation, 1),
            'notes' => mb_substr(trim((string) $get('notes')), 0, 500),
        ];
    }

    private function equipmentOut(array $row): array
    {
        $num = static fn (string $k): ?float => isset($row[$k]) && $row[$k] !== null ? (float) $row[$k] : null;
        $int = static fn (string $k): ?int => isset($row[$k]) && $row[$k] !== null ? (int) $row[$k] : null;
        return [
            'id' => (int) $row['id'], 'farm_id' => (int) $row['farm_id'],
            'name' => (string) $row['name'], 'equipment_type' => (string) $row['equipment_type'],
            'brand' => (string) $row['brand'], 'model' => (string) $row['model'],
            'serial_number' => (string) $row['serial_number'], 'registration' => (string) $row['registration'],
            'year' => $int('year'), 'status' => (string) $row['status'], 'ownership' => (string) $row['ownership'],
            'meter_type' => (string) $row['meter_type'], 'meter_reading' => $num('meter_reading'),
            'fuel_type' => (string) $row['fuel_type'], 'tank_capacity' => $num('tank_capacity'),
            'service_interval_hours' => $num('service_interval_hours'), 'service_interval_days' => $int('service_interval_days'),
            'last_service_hours' => $num('last_service_hours'),
            'last_service_on' => $row['last_service_on'] === null ? null : (string) $row['last_service_on'],
            'next_service_hours' => $num('next_service_hours'),
            'next_service_on' => $row['next_service_on'] === null ? null : (string) $row['next_service_on'],
            'purchase_on' => $row['purchase_on'] === null ? null : (string) $row['purchase_on'],
            'purchase_price' => $num('purchase_price'),
            'warranty_until' => $row['warranty_until'] === null ? null : (string) $row['warranty_until'],
            'insurance_policy' => (string) $row['insurance_policy'],
            'insurance_until' => $row['insurance_until'] === null ? null : (string) $row['insurance_until'],
            'registration_until' => ($row['registration_until'] ?? null) === null ? null : (string) $row['registration_until'],
            'assigned_area_id' => $int('assigned_area_id'),
            'lat' => $num('lat'), 'lng' => $num('lng'),
            'width_m' => (float) $row['width_m'], 'height_m' => (float) $row['height_m'],
            'rotation_deg' => (float) $row['rotation_deg'], 'notes' => (string) $row['notes'],
            'version' => (int) $row['version'], 'created_at' => $row['created_at'], 'updated_at' => $row['updated_at'],
        ];
    }

    public function equipment(): array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM `{$this->equipment}` WHERE farm_id = ? ORDER BY name, id");
        $stmt->execute([$this->farmId]);
        return array_map(fn (array $row): array => $this->equipmentOut($row), $stmt->fetchAll());
    }

    private function equipmentById(int $id): array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM `{$this->equipment}` WHERE id = ? AND farm_id = ?");
        $stmt->execute([$id, $this->farmId]);
        $row = $stmt->fetch();
        if (!is_array($row)) throw new FarmStoreError(404, 'Equipment not found.');
        return $this->equipmentOut($row);
    }

    private function insertEquipmentData(array $data): int
    {
        $cols = array_keys($data);
        $stmt = $this->pdo->prepare("INSERT INTO `{$this->equipment}` (farm_id, `" . implode('`, `', $cols) . "`) VALUES (?" . str_repeat(', ?', count($cols)) . ")");
        $stmt->execute([$this->farmId, ...array_values($data)]);
        return (int) $this->pdo->lastInsertId();
    }

    private function insertEquipmentServiceData(int $equipmentId, array $data): int
    {
        $cols = array_keys($data);
        $stmt = $this->pdo->prepare("INSERT INTO `{$this->equipmentService}` (farm_id, equipment_id, `" . implode('`, `', $cols) . "`) VALUES (?, ?" . str_repeat(', ?', count($cols)) . ")");
        $stmt->execute([$this->farmId, $equipmentId, ...array_values($data)]);
        return (int) $this->pdo->lastInsertId();
    }

    private function insertEquipmentHistoryRow(int $equipmentId, ?string $eventOn, string $action, ?float $meterReading, string $notes, string $status = ''): int
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$this->equipmentHistory}` (farm_id, equipment_id, event_on, action, status, meter_reading, notes) VALUES (?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([
            $this->farmId, $equipmentId, $eventOn, $action, mb_substr($status, 0, 24), $meterReading,
            mb_substr($notes, 0, 500),
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    private function addEquipmentHistory(int $equipmentId, string $action, array $extra = []): void
    {
        $meter = isset($extra['meter_reading']) && is_numeric($extra['meter_reading']) ? (float) $extra['meter_reading'] : null;
        $this->insertEquipmentHistoryRow(
            $equipmentId, (string) ($extra['event_on'] ?? gmdate('Y-m-d')), $action,
            $meter, (string) ($extra['notes'] ?? ''), (string) ($extra['status'] ?? '')
        );
    }

    /** Keep the machine service fields in line with its newest service record. */
    private function syncEquipmentFromServices(int $equipmentId): void
    {
        $equipment = $this->equipmentById($equipmentId);
        $stmt = $this->pdo->prepare("SELECT * FROM `{$this->equipmentService}` WHERE farm_id = ? AND equipment_id = ? ORDER BY service_on DESC, id DESC LIMIT 1");
        $stmt->execute([$this->farmId, $equipmentId]);
        $latest = $stmt->fetch();
        if (is_array($latest)) {
            $meter = $latest['meter_reading'] !== null ? (float) $latest['meter_reading'] : null;
            $nextHours = $latest['next_due_hours'] !== null ? (float) $latest['next_due_hours'] : null;
            if ($nextHours === null && $equipment['service_interval_hours'] !== null && $meter !== null) {
                $nextHours = $meter + (float) $equipment['service_interval_hours'];
            }
            $nextDate = $latest['next_due_on'] !== null ? (string) $latest['next_due_on'] : null;
            if ($nextDate === null && $equipment['service_interval_days'] !== null) {
                $nextDate = (new DateTimeImmutable((string) $latest['service_on']))->modify('+' . (int) $equipment['service_interval_days'] . ' days')->format('Y-m-d');
            }
            $lastOn = (string) $latest['service_on'];
            $lastHours = $meter ?? $equipment['last_service_hours'];
            $meterReading = $meter ?? $equipment['meter_reading'];
        } else {
            $lastOn = null;
            $lastHours = null;
            $nextDate = null;
            $nextHours = null;
            $meterReading = $equipment['meter_reading'];
        }
        $same = $equipment['last_service_on'] === $lastOn
            && ($equipment['last_service_hours'] === null ? $lastHours === null : ($lastHours !== null && (float) $equipment['last_service_hours'] === (float) $lastHours))
            && $equipment['next_service_on'] === $nextDate
            && ($equipment['next_service_hours'] === null ? $nextHours === null : ($nextHours !== null && (float) $equipment['next_service_hours'] === (float) $nextHours))
            && ($equipment['meter_reading'] === null ? $meterReading === null : ($meterReading !== null && (float) $equipment['meter_reading'] === (float) $meterReading));
        if ($same) return;
        $upd = $this->pdo->prepare("UPDATE `{$this->equipment}` SET last_service_on = ?, last_service_hours = ?, next_service_on = ?, next_service_hours = ?, meter_reading = ?, version = version + 1 WHERE id = ? AND farm_id = ?");
        $upd->execute([$lastOn, $lastHours, $nextDate, $nextHours, $meterReading, $equipmentId, $this->farmId]);
    }

    public function createEquipment(array $body): array
    {
        $data = $this->equipmentInput($body);
        $id = $this->insertEquipmentData($data);
        $this->addEquipmentHistory($id, 'created', ['notes' => 'Equipment added to inventory.', 'status' => $data['status']]);
        $this->log('farm', $this->farmId, 'create', 'Added equipment ' . $data['name'] . '.');
        return $this->equipmentById($id);
    }

    public function updateEquipment(int $id, array $body): array
    {
        $existing = $this->equipmentById($id);
        $this->assertFresh($existing, $body);
        $data = $this->equipmentInput($body, $existing);
        $sets = implode(', ', array_map(static fn (string $col): string => "`{$col}` = ?", array_keys($data)));
        $stmt = $this->pdo->prepare("UPDATE `{$this->equipment}` SET {$sets}, version = version + 1 WHERE id = ? AND farm_id = ?");
        $stmt->execute([...array_values($data), $id, $this->farmId]);
        $changed = [];
        foreach ($data as $key => $value) {
            if ((string) ($existing[$key] ?? '') !== (string) ($value ?? '')) $changed[] = $key;
        }
        if ($changed) {
            $statusChanged = in_array('status', $changed, true);
            $action = in_array('lat', $changed, true) || in_array('lng', $changed, true) ? 'location' : ($statusChanged ? 'status' : 'updated');
            $this->addEquipmentHistory($id, $action, [
                'meter_reading' => $data['meter_reading'],
                'status' => $statusChanged ? $data['status'] : '',
                'notes' => $statusChanged
                    ? 'Status changed from ' . $existing['status'] . ' to ' . $data['status'] . '.'
                    : 'Changed ' . implode(', ', array_map(static fn ($k) => str_replace('_', ' ', $k), array_slice($changed, 0, 6))) . '.',
            ]);
        }
        $this->log('farm', $this->farmId, 'update', 'Changed equipment ' . $data['name'] . '.');
        return $this->equipmentById($id);
    }

    public function deleteEquipment(int $id): void
    {
        $existing = $this->equipmentById($id);
        foreach ([$this->equipmentService, $this->equipmentHistory, $this->fuelRecords] as $table) {
            $stmt = $this->pdo->prepare("DELETE FROM `{$table}` WHERE farm_id = ? AND equipment_id = ?");
            $stmt->execute([$this->farmId, $id]);
        }
        $clearRecords = $this->pdo->prepare("UPDATE `{$this->records}` SET equipment_id = NULL, operator = '', hours_used = NULL WHERE farm_id = ? AND equipment_id = ?");
        $clearRecords->execute([$this->farmId, $id]);
        $stmt = $this->pdo->prepare("DELETE FROM `{$this->equipment}` WHERE id = ? AND farm_id = ?");
        $stmt->execute([$id, $this->farmId]);
        $this->log('farm', $this->farmId, 'delete', 'Removed equipment ' . $existing['name'] . '.');
    }

    private function equipmentServiceOut(array $row): array
    {
        $num = static fn (string $k): ?float => isset($row[$k]) && $row[$k] !== null ? (float) $row[$k] : null;
        return [
            'id' => (int) $row['id'], 'farm_id' => (int) $row['farm_id'], 'equipment_id' => (int) $row['equipment_id'],
            'service_on' => (string) $row['service_on'], 'service_type' => (string) $row['service_type'],
            'meter_reading' => $num('meter_reading'), 'description' => (string) $row['description'],
            'parts_cost' => $num('parts_cost'), 'labour_cost' => $num('labour_cost'), 'mechanic' => (string) $row['mechanic'],
            'next_due_hours' => $num('next_due_hours'),
            'next_due_on' => $row['next_due_on'] === null ? null : (string) $row['next_due_on'],
            'notes' => (string) $row['notes'], 'created_at' => $row['created_at'],
        ];
    }

    public function equipmentService(?int $equipmentId = null): array
    {
        $sql = "SELECT * FROM `{$this->equipmentService}` WHERE farm_id = ?";
        $args = [$this->farmId];
        if ($equipmentId !== null) { $sql .= ' AND equipment_id = ?'; $args[] = $equipmentId; }
        $sql .= ' ORDER BY service_on DESC, id DESC';
        $stmt = $this->pdo->prepare($sql); $stmt->execute($args);
        return array_map(fn (array $row): array => $this->equipmentServiceOut($row), $stmt->fetchAll());
    }

    private function equipmentServiceInput(array $body, ?array $existing = null): array
    {
        $get = static fn (string $key, mixed $default = '') => array_key_exists($key, $body)
            ? $body[$key]
            : ($existing !== null && array_key_exists($key, $existing) ? $existing[$key] : $default);
        $date = $this->equipmentDate($get('service_on', null), 'Use a valid service date.');
        if ($date === null) throw new FarmStoreError(400, 'Add a service date.');
        $type = (string) $get('service_type', 'service');
        if (!in_array($type, ['service','repair','inspection','fuel','other'], true)) {
            $type = $existing['service_type'] ?? 'service';
        }
        return [
            'service_on' => $date, 'service_type' => $type,
            'meter_reading' => $this->equipmentNumber($get('meter_reading', null), 'Enter a meter reading of 0 or more.'),
            'description' => mb_substr(trim((string) $get('description', '')), 0, 300),
            'parts_cost' => $this->equipmentNumber($get('parts_cost', null), 'Enter a cost of 0 or more.'),
            'labour_cost' => $this->equipmentNumber($get('labour_cost', null), 'Enter a cost of 0 or more.'),
            'mechanic' => mb_substr(trim((string) $get('mechanic', '')), 0, 80),
            'next_due_hours' => $this->equipmentNumber($get('next_due_hours', null), 'Enter next due hours of 0 or more.'),
            'next_due_on' => $this->equipmentDate($get('next_due_on', null), 'Use a valid next due date.'),
            'notes' => mb_substr(trim((string) $get('notes', '')), 0, 500),
        ];
    }

    public function createEquipmentService(array $body): array
    {
        $equipmentId = (int) ($body['equipment_id'] ?? 0);
        $equipment = $this->equipmentById($equipmentId);
        $data = $this->equipmentServiceInput($body);
        $id = $this->insertEquipmentServiceData($equipmentId, $data);
        $this->syncEquipmentFromServices($equipmentId);
        $this->addEquipmentHistory($equipmentId, 'service', ['event_on' => $data['service_on'], 'meter_reading' => $data['meter_reading'], 'notes' => ($data['description'] ?: ucfirst($data['service_type']))]);
        $this->log('farm', $this->farmId, 'create', 'Added service record for ' . $equipment['name'] . '.');
        $stmt = $this->pdo->prepare("SELECT * FROM `{$this->equipmentService}` WHERE id = ? AND farm_id = ?");
        $stmt->execute([$id, $this->farmId]);
        return $this->equipmentServiceOut($stmt->fetch());
    }

    public function updateEquipmentService(int $id, array $body): array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM `{$this->equipmentService}` WHERE id = ? AND farm_id = ?");
        $stmt->execute([$id, $this->farmId]);
        $existing = $stmt->fetch();
        if (!is_array($existing)) throw new FarmStoreError(404, 'Service record not found.');
        $data = $this->equipmentServiceInput($body, $existing);
        $sets = implode(', ', array_map(static fn (string $col): string => "`{$col}` = ?", array_keys($data)));
        $stmt = $this->pdo->prepare("UPDATE `{$this->equipmentService}` SET {$sets} WHERE id = ? AND farm_id = ?");
        $stmt->execute([...array_values($data), $id, $this->farmId]);
        $this->syncEquipmentFromServices((int) $existing['equipment_id']);
        $stmt = $this->pdo->prepare("SELECT * FROM `{$this->equipmentService}` WHERE id = ? AND farm_id = ?");
        $stmt->execute([$id, $this->farmId]);
        return $this->equipmentServiceOut($stmt->fetch());
    }

    public function deleteEquipmentService(int $id): void
    {
        $stmt = $this->pdo->prepare("SELECT equipment_id FROM `{$this->equipmentService}` WHERE id = ? AND farm_id = ?");
        $stmt->execute([$id, $this->farmId]);
        $equipmentId = $stmt->fetchColumn();
        if ($equipmentId === false) throw new FarmStoreError(404, 'Service record not found.');
        $stmt = $this->pdo->prepare("DELETE FROM `{$this->equipmentService}` WHERE id = ? AND farm_id = ?");
        $stmt->execute([$id, $this->farmId]);
        $this->syncEquipmentFromServices((int) $equipmentId);
    }

    private function equipmentHistoryOut(array $row): array
    {
        return [
            'id' => (int) $row['id'], 'farm_id' => (int) $row['farm_id'], 'equipment_id' => (int) $row['equipment_id'],
            'event_on' => $row['event_on'] === null ? null : (string) $row['event_on'], 'action' => (string) $row['action'],
            'status' => (string) ($row['status'] ?? ''),
            'meter_reading' => $row['meter_reading'] === null ? null : (float) $row['meter_reading'],
            'notes' => (string) $row['notes'], 'created_at' => $row['created_at'],
        ];
    }

    public function equipmentHistory(?int $equipmentId = null): array
    {
        $sql = "SELECT * FROM `{$this->equipmentHistory}` WHERE farm_id = ?";
        $args = [$this->farmId];
        if ($equipmentId !== null) { $sql .= ' AND equipment_id = ?'; $args[] = $equipmentId; }
        $sql .= ' ORDER BY COALESCE(event_on, DATE(created_at)) DESC, id DESC';
        $stmt = $this->pdo->prepare($sql); $stmt->execute($args);
        return array_map(fn (array $row): array => $this->equipmentHistoryOut($row), $stmt->fetchAll());
    }

    public function createEquipmentHistory(array $body): array
    {
        $equipmentId = (int) ($body['equipment_id'] ?? 0);
        $this->equipmentById($equipmentId);
        $action = (string) ($body['action'] ?? 'note');
        if (!in_array($action, ['note','use','fuel','meter','move','inspection','other'], true)) $action = 'note';
        $eventOn = $this->equipmentDate($body['event_on'] ?? gmdate('Y-m-d'), 'Use a valid history date.');
        $meter = $this->equipmentNumber($body['meter_reading'] ?? null, 'Enter a meter reading of 0 or more.');
        $notes = mb_substr(trim((string) ($body['notes'] ?? '')), 0, 500);
        $id = $this->insertEquipmentHistoryRow($equipmentId, $eventOn, $action, $meter, $notes);
        $stmt = $this->pdo->prepare("SELECT * FROM `{$this->equipmentHistory}` WHERE id = ? AND farm_id = ?");
        $stmt->execute([$id, $this->farmId]);
        return $this->equipmentHistoryOut($stmt->fetch());
    }

    public function deleteEquipmentHistory(int $id): void
    {
        $stmt = $this->pdo->prepare("DELETE FROM `{$this->equipmentHistory}` WHERE id = ? AND farm_id = ?");
        $stmt->execute([$id, $this->farmId]);
        if ($stmt->rowCount() === 0) throw new FarmStoreError(404, 'History entry not found.');
    }

    private function fuelStockOut(array $row): array
    {
        $num = static fn (string $k): ?float => isset($row[$k]) && $row[$k] !== null ? (float) $row[$k] : null;
        return [
            'id' => (int) $row['id'], 'farm_id' => (int) $row['farm_id'], 'name' => (string) $row['name'],
            'fuel_type' => (string) $row['fuel_type'], 'quantity' => (float) $row['quantity'],
            'unit' => (string) $row['unit'], 'capacity' => $num('capacity'), 'low_level' => (float) $row['low_level'],
            'supplier' => (string) $row['supplier'],
            'last_delivery_on' => $row['last_delivery_on'] === null ? null : (string) $row['last_delivery_on'],
            'unit_price' => $num('unit_price'), 'notes' => (string) $row['notes'],
            'version' => (int) $row['version'], 'created_at' => $row['created_at'],
        ];
    }

    public function fuelStock(): array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM `{$this->fuelStock}` WHERE farm_id = ? ORDER BY name, id");
        $stmt->execute([$this->farmId]);
        return array_map(fn (array $row): array => $this->fuelStockOut($row), $stmt->fetchAll());
    }

    private function fuelStockById(int $id): array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM `{$this->fuelStock}` WHERE id = ? AND farm_id = ?");
        $stmt->execute([$id, $this->farmId]);
        $row = $stmt->fetch();
        if (!is_array($row)) throw new FarmStoreError(404, 'Fuel stock not found.');
        return $this->fuelStockOut($row);
    }

    private function fuelStockInput(array $body, ?array $existing = null): array
    {
        $get = static fn (string $key, mixed $default = '') => array_key_exists($key, $body)
            ? $body[$key]
            : ($existing !== null && array_key_exists($key, $existing) ? $existing[$key] : $default);
        $name = mb_substr(trim((string) $get('name')), 0, 120);
        if ($name === '') throw new FarmStoreError(400, 'Add a fuel stock name.');
        $type = (string) $get('fuel_type', 'diesel');
        if (!in_array($type, ['diesel','petrol','adblue','oil','lpg','other'], true)) $type = 'diesel';
        $quantity = $this->equipmentNumber($get('quantity', 0), 'Enter a quantity of 0 or more.') ?? 0.0;
        return [
            'name' => $name, 'fuel_type' => $type, 'quantity' => $quantity,
            'unit' => mb_substr(trim((string) $get('unit', 'L')) ?: 'L', 0, 20),
            'capacity' => $this->equipmentNumber($get('capacity', null), 'Enter a capacity of 0 or more.'),
            'low_level' => $this->equipmentNumber($get('low_level', 0), 'Enter a low level of 0 or more.') ?? 0.0,
            'supplier' => mb_substr(trim((string) $get('supplier')), 0, 120),
            'last_delivery_on' => $this->equipmentDate($get('last_delivery_on', null), 'Use a valid delivery date.'),
            'unit_price' => $this->equipmentNumber($get('unit_price', null), 'Enter a price of 0 or more.'),
            'notes' => mb_substr(trim((string) $get('notes')), 0, 300),
        ];
    }

    private function insertFuelStockData(array $data): int
    {
        $cols = array_keys($data);
        $stmt = $this->pdo->prepare("INSERT INTO `{$this->fuelStock}` (farm_id, `" . implode('`, `', $cols) . "`) VALUES (?" . str_repeat(', ?', count($cols)) . ")");
        $stmt->execute([$this->farmId, ...array_values($data)]);
        return (int) $this->pdo->lastInsertId();
    }

    public function createFuelStock(array $body): array
    {
        $data = $this->fuelStockInput($body);
        $id = $this->insertFuelStockData($data);
        $this->log('farm', $this->farmId, 'create', 'Added fuel stock ' . $data['name'] . '.');
        return $this->fuelStockById($id);
    }

    public function updateFuelStock(int $id, array $body): array
    {
        $existing = $this->fuelStockById($id);
        $this->assertFresh($existing, $body);
        $data = $this->fuelStockInput($body, $existing);
        $sets = implode(', ', array_map(static fn (string $col): string => "`{$col}` = ?", array_keys($data)));
        $stmt = $this->pdo->prepare("UPDATE `{$this->fuelStock}` SET {$sets}, version = version + 1 WHERE id = ? AND farm_id = ?");
        $stmt->execute([...array_values($data), $id, $this->farmId]);
        $this->log('farm', $this->farmId, 'update', 'Changed fuel stock ' . $data['name'] . '.');
        return $this->fuelStockById($id);
    }

    public function deleteFuelStock(int $id): void
    {
        $existing = $this->fuelStockById($id);
        $records = $this->pdo->prepare("DELETE FROM `{$this->fuelRecords}` WHERE farm_id = ? AND fuel_stock_id = ?");
        $records->execute([$this->farmId, $id]);
        $stmt = $this->pdo->prepare("DELETE FROM `{$this->fuelStock}` WHERE id = ? AND farm_id = ?");
        $stmt->execute([$id, $this->farmId]);
        $this->log('farm', $this->farmId, 'delete', 'Removed fuel stock ' . $existing['name'] . '.');
    }

    /* ------------------------ fuel ledger and machine reports -------------- */

    private function fuelRecordOut(array $row): array
    {
        $num = static fn (string $k): ?float => isset($row[$k]) && $row[$k] !== null ? (float) $row[$k] : null;
        return [
            'id' => (int) $row['id'],
            'farm_id' => (int) $row['farm_id'],
            'fuel_stock_id' => (int) $row['fuel_stock_id'],
            'fuel_stock_name' => (string) ($row['fuel_stock_name'] ?? ''),
            'equipment_id' => isset($row['equipment_id']) && $row['equipment_id'] !== null ? (int) $row['equipment_id'] : null,
            'equipment_name' => (string) ($row['equipment_name'] ?? ''),
            'record_type' => (string) $row['record_type'],
            'occurred_on' => (string) $row['occurred_on'],
            'quantity' => (float) $row['quantity'],
            'unit' => (string) $row['unit'],
            'unit_price' => $num('unit_price'),
            'total_cost' => $num('total_cost'),
            'meter_reading' => $num('meter_reading'),
            'feature_id' => isset($row['feature_id']) && $row['feature_id'] !== null ? (int) $row['feature_id'] : null,
            'feature_name' => (string) ($row['feature_name'] ?? ''),
            'reference' => (string) $row['reference'],
            'notes' => (string) $row['notes'],
            'version' => 1,
            'created_at' => $row['created_at'],
        ];
    }

    /** Fuel in and out records, newest first. */
    public function fuelRecords(?int $equipmentId = null, ?int $fuelStockId = null, ?string $from = null, ?string $to = null): array
    {
        $sql = "SELECT fr.*, fs.name AS fuel_stock_name, e.name AS equipment_name, f.name AS feature_name
                FROM `{$this->fuelRecords}` fr
                LEFT JOIN `{$this->fuelStock}` fs ON fs.id = fr.fuel_stock_id AND fs.farm_id = fr.farm_id
                LEFT JOIN `{$this->equipment}` e ON e.id = fr.equipment_id AND e.farm_id = fr.farm_id
                LEFT JOIN `{$this->features}` f ON f.id = fr.feature_id AND f.farm_id = fr.farm_id
                WHERE fr.farm_id = ?";
        $params = [$this->farmId];
        if ($equipmentId !== null && $equipmentId > 0) {
            $sql .= ' AND fr.equipment_id = ?';
            $params[] = $equipmentId;
        }
        if ($fuelStockId !== null && $fuelStockId > 0) {
            $sql .= ' AND fr.fuel_stock_id = ?';
            $params[] = $fuelStockId;
        }
        if ($from !== null) {
            $sql .= ' AND fr.occurred_on >= ?';
            $params[] = $from;
        }
        if ($to !== null) {
            $sql .= ' AND fr.occurred_on <= ?';
            $params[] = $to;
        }
        $sql .= ' ORDER BY fr.occurred_on DESC, fr.id DESC';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return array_map(fn (array $row): array => $this->fuelRecordOut($row), $stmt->fetchAll());
    }

    private function fuelRecordById(int $id): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT fr.*, fs.name AS fuel_stock_name, e.name AS equipment_name, f.name AS feature_name
             FROM `{$this->fuelRecords}` fr
             LEFT JOIN `{$this->fuelStock}` fs ON fs.id = fr.fuel_stock_id AND fs.farm_id = fr.farm_id
             LEFT JOIN `{$this->equipment}` e ON e.id = fr.equipment_id AND e.farm_id = fr.farm_id
             LEFT JOIN `{$this->features}` f ON f.id = fr.feature_id AND f.farm_id = fr.farm_id
             WHERE fr.id = ? AND fr.farm_id = ?"
        );
        $stmt->execute([$id, $this->farmId]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            throw new FarmStoreError(404, 'Fuel record not found.');
        }
        return $this->fuelRecordOut($row);
    }

    /** Add a fuel delivery or a fuel use record and adjust the linked stock. */
    public function createFuelRecord(array $body): array
    {
        $recordType = (string) ($body['record_type'] ?? 'delivery');
        if (!in_array($recordType, ['delivery', 'use'], true)) {
            throw new FarmStoreError(400, 'Choose delivery or use for the fuel record.');
        }
        $stockId = (int) ($body['fuel_stock_id'] ?? 0);
        if ($stockId <= 0) {
            throw new FarmStoreError(400, 'Choose a fuel stock.');
        }
        $stock = $this->fuelStockById($stockId);
        $occurredOn = $this->equipmentDate($body['occurred_on'] ?? gmdate('Y-m-d'), 'Use a valid fuel date.');
        if ($occurredOn === null) {
            $occurredOn = gmdate('Y-m-d');
        }
        $quantity = $this->equipmentNumber($body['quantity'] ?? null, 'Enter a quantity of 0 or more.');
        if ($quantity === null || $quantity <= 0) {
            throw new FarmStoreError(400, 'Enter a fuel quantity above 0.');
        }
        $equipmentId = isset($body['equipment_id']) && $body['equipment_id'] !== '' && $body['equipment_id'] !== null ? (int) $body['equipment_id'] : null;
        $equipment = null;
        if ($equipmentId !== null) {
            if ($equipmentId <= 0) {
                throw new FarmStoreError(400, 'Choose a machine from the equipment list.');
            }
            $equipment = $this->equipmentById($equipmentId);
        } elseif ($recordType === 'use') {
            throw new FarmStoreError(400, 'Choose equipment for fuel use.');
        }
        $featureId = isset($body['feature_id']) && $body['feature_id'] !== '' && $body['feature_id'] !== null ? (int) $body['feature_id'] : null;
        if ($featureId !== null) {
            try {
                $this->feature($featureId);
            } catch (FarmStoreError) {
                throw new FarmStoreError(400, 'Choose a valid area.');
            }
        }
        $unitPrice = $this->equipmentNumber($body['unit_price'] ?? null, 'Enter a price of 0 or more.');
        if ($unitPrice === null) {
            $unitPrice = $stock['unit_price'];
        }
        $meter = $this->equipmentNumber($body['meter_reading'] ?? null, 'Enter a meter reading of 0 or more.');
        if ($equipment !== null && $meter !== null && $equipment['meter_reading'] !== null && $meter < $equipment['meter_reading']) {
            throw new FarmStoreError(400, 'Meter reading cannot be lower than the current reading.');
        }
        $reference = mb_substr(trim((string) ($body['reference'] ?? '')), 0, 120);
        $notes = mb_substr(trim((string) ($body['notes'] ?? '')), 0, 500);
        $unit = (string) $stock['unit'];
        $totalCost = $unitPrice !== null ? round($quantity * $unitPrice, 2) : null;
        $newQuantity = $recordType === 'delivery' ? $stock['quantity'] + $quantity : $stock['quantity'] - $quantity;
        if ($recordType === 'use' && $newQuantity < 0) {
            throw new FarmStoreError(400, 'Not enough fuel stock for this use.');
        }
        if ($recordType === 'delivery' && $stock['capacity'] !== null && $stock['capacity'] > 0 && $newQuantity > $stock['capacity']) {
            throw new FarmStoreError(400, 'That delivery is more than the tank capacity.');
        }
        $own = !$this->pdo->inTransaction();
        if ($own) {
            $this->pdo->beginTransaction();
        }
        try {
            if ($recordType === 'delivery') {
                $update = $this->pdo->prepare(
                    "UPDATE `{$this->fuelStock}` SET quantity = ?, unit_price = COALESCE(?, unit_price), last_delivery_on = CASE WHEN last_delivery_on IS NULL OR last_delivery_on < ? THEN ? ELSE last_delivery_on END, version = version + 1 WHERE id = ? AND farm_id = ?"
                );
                $update->execute([$newQuantity, $unitPrice, $occurredOn, $occurredOn, $stockId, $this->farmId]);
            } else {
                $update = $this->pdo->prepare("UPDATE `{$this->fuelStock}` SET quantity = ?, version = version + 1 WHERE id = ? AND farm_id = ?");
                $update->execute([$newQuantity, $stockId, $this->farmId]);
            }
            $stmt = $this->pdo->prepare(
                "INSERT INTO `{$this->fuelRecords}` (farm_id, fuel_stock_id, equipment_id, record_type, occurred_on, quantity, unit, unit_price, total_cost, meter_reading, feature_id, reference, notes) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $stmt->execute([
                $this->farmId, $stockId, $equipmentId, $recordType, $occurredOn, $quantity, $unit,
                $unitPrice, $totalCost, $meter, $featureId ?: null, $reference, $notes,
            ]);
            $id = (int) $this->pdo->lastInsertId();
            if ($equipment !== null) {
                if ($meter !== null) {
                    $meterStmt = $this->pdo->prepare("UPDATE `{$this->equipment}` SET meter_reading = ?, version = version + 1 WHERE id = ? AND farm_id = ?");
                    $meterStmt->execute([$meter, $equipmentId, $this->farmId]);
                }
                $label = $recordType === 'delivery' ? 'Fuel delivery ' : 'Used ';
                $historyNotes = $label . rtrim(rtrim(number_format($quantity, 2, '.', ''), '0'), '.') . ' ' . $unit . ' of ' . $stock['name'];
                if ($reference !== '') {
                    $historyNotes .= ' · ' . $reference;
                }
                $this->addEquipmentHistory((int) $equipmentId, 'fuel', [
                    'event_on' => $occurredOn,
                    'meter_reading' => $meter,
                    'notes' => $historyNotes,
                ]);
            }
            if ($own) {
                $this->pdo->commit();
            }
        } catch (Throwable $error) {
            if ($own && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }
        $this->log('farm', $this->farmId, 'create', 'Added fuel ' . $recordType . ' of ' . $quantity . ' ' . $unit . ' for ' . $stock['name'] . '.');
        return $this->fuelRecordById($id);
    }

    /** Remove a fuel record and reverse its stock change. */
    public function deleteFuelRecord(int $id): void
    {
        $record = $this->fuelRecordById($id);
        $stock = $this->fuelStockById($record['fuel_stock_id']);
        $newQuantity = $record['record_type'] === 'delivery'
            ? $stock['quantity'] - $record['quantity']
            : $stock['quantity'] + $record['quantity'];
        if ($newQuantity < 0) {
            throw new FarmStoreError(400, 'The stock is too low to remove this delivery.');
        }
        if ($record['record_type'] === 'use' && $stock['capacity'] !== null && $stock['capacity'] > 0 && $newQuantity > $stock['capacity']) {
            throw new FarmStoreError(400, 'The tank capacity would be exceeded by removing this use.');
        }
        $own = !$this->pdo->inTransaction();
        if ($own) {
            $this->pdo->beginTransaction();
        }
        try {
            $update = $this->pdo->prepare("UPDATE `{$this->fuelStock}` SET quantity = ?, version = version + 1 WHERE id = ? AND farm_id = ?");
            $update->execute([$newQuantity, (int) $stock['id'], $this->farmId]);
            $stmt = $this->pdo->prepare("DELETE FROM `{$this->fuelRecords}` WHERE id = ? AND farm_id = ?");
            $stmt->execute([$id, $this->farmId]);
            if ($own) {
                $this->pdo->commit();
            }
        } catch (Throwable $error) {
            if ($own && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }
        $this->log('farm', $this->farmId, 'delete', 'Removed fuel ' . $record['record_type'] . ' record for ' . $stock['name'] . '.');
    }

    private static function equipmentAlertNumber(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    /** Service, expiry, meter and fuel warnings for the worklist and digest. */
    public function equipmentAlerts(?string $today = null): array
    {
        $today = $today ?? $this->farmToday();
        $serviceSoon = (new DateTimeImmutable($today))->modify('+14 days')->format('Y-m-d');
        $expirySoon = (new DateTimeImmutable($today))->modify('+30 days')->format('Y-m-d');
        $items = [];
        foreach ($this->equipment() as $row) {
            $id = (int) $row['id'];
            $name = (string) $row['name'];
            if (!empty($row['next_service_on']) && $row['next_service_on'] <= $serviceSoon) {
                $due = (string) $row['next_service_on'];
                $items[] = [
                    'kind' => 'equipment',
                    'equipment_id' => $id,
                    'title' => $name . ($due < $today ? ' service is overdue' : ' service due ' . $due),
                    'detail' => 'Next service ' . $due,
                    'date' => max($due, $today),
                ];
            }
            if ($row['next_service_hours'] !== null && $row['meter_reading'] !== null && $row['next_service_hours'] <= $row['meter_reading'] + 50) {
                $dueHours = (float) $row['next_service_hours'];
                $meter = (float) $row['meter_reading'];
                $items[] = [
                    'kind' => 'equipment',
                    'equipment_id' => $id,
                    'title' => $name . ($meter >= $dueHours ? ' service is due by meter' : ' service due soon by meter'),
                    'detail' => self::equipmentAlertNumber($meter) . ' ' . $row['meter_type'] . ' now · next service at ' . self::equipmentAlertNumber($dueHours) . ' ' . $row['meter_type'],
                    'date' => $today,
                ];
            }
            $expiries = [
                'warranty_until' => 'Warranty',
                'insurance_until' => 'Insurance',
                'registration_until' => 'Registration',
            ];
            foreach ($expiries as $field => $label) {
                $date = $row[$field] ?? null;
                if ($date === null || $date === '' || $date > $expirySoon) {
                    continue;
                }
                $items[] = [
                    'kind' => 'equipment',
                    'equipment_id' => $id,
                    'title' => $name . ' ' . strtolower($label) . ($date < $today ? ' has expired' : ' expires ' . $date),
                    'detail' => $label . ' until ' . $date,
                    'date' => max((string) $date, $today),
                ];
            }
        }
        foreach ($this->fuelStock() as $row) {
            $id = (int) $row['id'];
            $name = (string) $row['name'];
            $unit = (string) $row['unit'];
            if ($row['low_level'] > 0 && $row['quantity'] <= $row['low_level']) {
                $items[] = [
                    'kind' => 'fuel',
                    'fuel_stock_id' => $id,
                    'title' => $name . ' is low on fuel',
                    'detail' => self::equipmentAlertNumber((float) $row['quantity']) . ' ' . $unit . ' left · low level ' . self::equipmentAlertNumber((float) $row['low_level']) . ' ' . $unit,
                    'date' => $today,
                ];
            }
            if ($row['capacity'] !== null && $row['capacity'] > 0 && $row['quantity'] > $row['capacity']) {
                $items[] = [
                    'kind' => 'fuel',
                    'fuel_stock_id' => $id,
                    'title' => $name . ' is over tank capacity',
                    'detail' => self::equipmentAlertNumber((float) $row['quantity']) . ' ' . $unit . ' in stock · capacity ' . self::equipmentAlertNumber((float) $row['capacity']) . ' ' . $unit,
                    'date' => $today,
                ];
            }
        }
        return $items;
    }

    /** Cost and usage totals for each machine, with optional date range. */
    public function equipmentReport(?string $from = null, ?string $to = null): array
    {
        $from = $from !== null && trim($from) !== '' ? $this->equipmentDate($from, 'Use a valid start date.') : null;
        $to = $to !== null && trim($to) !== '' ? $this->equipmentDate($to, 'Use a valid end date.') : null;
        if ($from !== null && $to !== null && $from > $to) {
            throw new FarmStoreError(400, 'The start date must be before or on the end date.');
        }
        $equipment = $this->equipment();
        $services = $this->equipmentService();
        $fuelRecords = $this->fuelRecords();
        $recordHours = [];
        $stmt = $this->pdo->prepare(
            "SELECT equipment_id, COALESCE(SUM(hours_used), 0) AS hours_used FROM `{$this->records}`
             WHERE farm_id = ? AND deleted_at IS NULL AND equipment_id IS NOT NULL GROUP BY equipment_id"
        );
        $stmt->execute([$this->farmId]);
        foreach ($stmt->fetchAll() as $row) {
            $recordHours[(int) $row['equipment_id']] = (float) $row['hours_used'];
        }
        $historyByEquipment = [];
        $hist = $this->pdo->prepare(
            "SELECT equipment_id, event_on, status FROM `{$this->equipmentHistory}`
             WHERE farm_id = ? AND status <> '' ORDER BY equipment_id, COALESCE(event_on, '9999-12-31'), id"
        );
        $hist->execute([$this->farmId]);
        foreach ($hist->fetchAll() as $row) {
            $day = $row['event_on'] !== null ? (string) $row['event_on'] : null;
            if ($day !== null && (($from !== null && $day < $from) || ($to !== null && $day > $to))) {
                continue;
            }
            $historyByEquipment[(int) $row['equipment_id']][] = ['date' => $day, 'status' => (string) $row['status']];
        }
        $reportEnd = $to ?? $this->farmToday();
        $items = [];
        $totals = [
            'service_cost' => 0.0, 'parts_cost' => 0.0, 'labour_cost' => 0.0,
            'fuel_quantity' => 0.0, 'fuel_cost' => 0.0, 'hours_used' => 0.0, 'downtime_days' => 0, 'total_cost' => 0.0,
        ];
        foreach ($equipment as $machine) {
            $id = (int) $machine['id'];
            $parts = 0.0;
            $labour = 0.0;
            $serviceCount = 0;
            foreach ($services as $service) {
                if ((int) $service['equipment_id'] !== $id) {
                    continue;
                }
                $day = (string) $service['service_on'];
                if (($from !== null && $day < $from) || ($to !== null && $day > $to)) {
                    continue;
                }
                $serviceCount += 1;
                $parts += (float) ($service['parts_cost'] ?? 0);
                $labour += (float) ($service['labour_cost'] ?? 0);
            }
            $fuelQuantity = 0.0;
            $fuelCost = 0.0;
            foreach ($fuelRecords as $record) {
                if ((int) ($record['equipment_id'] ?? 0) !== $id || $record['record_type'] !== 'use') {
                    continue;
                }
                $day = (string) $record['occurred_on'];
                if (($from !== null && $day < $from) || ($to !== null && $day > $to)) {
                    continue;
                }
                $fuelQuantity += (float) $record['quantity'];
                $fuelCost += (float) ($record['total_cost'] ?? 0);
            }
            $daysDown = 0;
            $downSince = null;
            foreach ($historyByEquipment[$id] ?? [] as $event) {
                $isDown = in_array($event['status'], ['maintenance', 'out_of_service'], true);
                if ($isDown && $downSince === null) {
                    $downSince = $event['date'] ?? $reportEnd;
                } elseif (!$isDown && $downSince !== null) {
                    $endDate = $event['date'] ?? $reportEnd;
                    $start = $from !== null && $downSince < $from ? $from : $downSince;
                    $end = $endDate > $reportEnd ? $reportEnd : $endDate;
                    if ($end > $start) {
                        $daysDown += (int) (new DateTimeImmutable($start))->diff(new DateTimeImmutable($end))->days;
                    }
                    $downSince = null;
                }
            }
            if ($downSince !== null) {
                $start = $from !== null && $downSince < $from ? $from : $downSince;
                if ($reportEnd > $start) {
                    $daysDown += (int) (new DateTimeImmutable($start))->diff(new DateTimeImmutable($reportEnd))->days;
                }
            }
            $hoursUsed = round((float) ($recordHours[$id] ?? 0), 2);
            $serviceCost = round($parts + $labour, 2);
            $totalCost = round($serviceCost + $fuelCost, 2);
            $usageUnits = $machine['meter_type'] === 'km'
                ? (float) ($machine['meter_reading'] ?? 0)
                : ($hoursUsed > 0 ? $hoursUsed : (float) ($machine['meter_reading'] ?? 0));
            $item = [
                'id' => $id,
                'name' => (string) $machine['name'],
                'equipment_type' => (string) $machine['equipment_type'],
                'status' => (string) $machine['status'],
                'meter_type' => (string) $machine['meter_type'],
                'meter_reading' => $machine['meter_reading'],
                'service_count' => $serviceCount,
                'parts_cost' => round($parts, 2),
                'labour_cost' => round($labour, 2),
                'service_cost' => $serviceCost,
                'fuel_quantity' => round($fuelQuantity, 2),
                'fuel_cost' => round($fuelCost, 2),
                'hours_used' => $hoursUsed,
                'total_cost' => $totalCost,
                'usage_units' => round($usageUnits, 2),
                'cost_per_unit' => $usageUnits > 0 ? round($totalCost / $usageUnits, 2) : null,
                'downtime_days' => $daysDown,
            ];
            $items[] = $item;
            $totals['parts_cost'] += $item['parts_cost'];
            $totals['labour_cost'] += $item['labour_cost'];
            $totals['service_cost'] += $item['service_cost'];
            $totals['fuel_quantity'] += $item['fuel_quantity'];
            $totals['fuel_cost'] += $item['fuel_cost'];
            $totals['hours_used'] += $item['hours_used'];
            $totals['downtime_days'] += $item['downtime_days'];
            $totals['total_cost'] += $item['total_cost'];
        }
        foreach ($totals as $key => $value) {
            $totals[$key] = in_array($key, ['downtime_days'], true) ? (int) $value : round((float) $value, 2);
        }
        return [
            'from' => $from,
            'to' => $to,
            'items' => $items,
            'totals' => $totals,
        ];
    }

    /** Meter readings from history, newest first. */
    public function equipmentMeterHistory(?int $equipmentId = null): array
    {
        $history = $this->equipmentHistory($equipmentId);
        return array_values(array_filter($history, static fn (array $row): bool => $row['meter_reading'] !== null));
    }

    /** Record a quick meter reading and update the machine meter. */
    public function recordEquipmentMeter(array $body): array
    {
        $equipmentId = (int) ($body['equipment_id'] ?? 0);
        if ($equipmentId <= 0) {
            throw new FarmStoreError(400, 'Choose a machine.');
        }
        $equipment = $this->equipmentById($equipmentId);
        $meter = $this->equipmentNumber($body['meter_reading'] ?? null, 'Enter a meter reading of 0 or more.');
        if ($meter === null) {
            throw new FarmStoreError(400, 'Enter a meter reading of 0 or more.');
        }
        if ($equipment['meter_reading'] !== null && $meter < $equipment['meter_reading']) {
            throw new FarmStoreError(400, 'Meter reading cannot be lower than the current reading.');
        }
        $eventOn = $this->equipmentDate($body['event_on'] ?? gmdate('Y-m-d'), 'Use a valid reading date.');
        if ($eventOn === null) {
            $eventOn = gmdate('Y-m-d');
        }
        $notes = mb_substr(trim((string) ($body['notes'] ?? '')), 0, 500);
        $own = !$this->pdo->inTransaction();
        if ($own) {
            $this->pdo->beginTransaction();
        }
        try {
            $update = $this->pdo->prepare("UPDATE `{$this->equipment}` SET meter_reading = ?, version = version + 1 WHERE id = ? AND farm_id = ?");
            $update->execute([$meter, $equipmentId, $this->farmId]);
            $historyId = $this->insertEquipmentHistoryRow(
                $equipmentId, $eventOn, 'meter', $meter,
                $notes !== '' ? $notes : 'Meter reading logged.'
            );
            if ($own) {
                $this->pdo->commit();
            }
        } catch (Throwable $error) {
            if ($own && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }
        $this->log('farm', $this->farmId, 'update', 'Recorded meter reading ' . self::equipmentAlertNumber($meter) . ' for ' . $equipment['name'] . '.');
        $stmt = $this->pdo->prepare("SELECT * FROM `{$this->equipmentHistory}` WHERE id = ? AND farm_id = ?");
        $stmt->execute([$historyId, $this->farmId]);
        $row = $stmt->fetch();
        return [
            'equipment' => $this->equipmentById($equipmentId),
            'history' => is_array($row) ? $this->equipmentHistoryOut($row) : null,
        ];
    }

    /* ------------------------- sensors and readings ------------------------ */

    private static function sensorNumberText(float $value): string
    {
        $text = rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.');
        return $text === '-0' ? '0' : $text;
    }

    private static function sensorIso(?string $db): ?string
    {
        if ($db === null || trim($db) === '') {
            return null;
        }
        return str_replace(' ', 'T', substr(trim($db), 0, 19)) . 'Z';
    }

    private function sensorDateTimeValue(mixed $raw, string $message): string
    {
        if (!is_string($raw)) {
            throw new FarmStoreError(400, $message);
        }
        $text = trim($raw);
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(?:\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/', $text, $match)) {
            throw new FarmStoreError(400, $message);
        }
        $year = (int) $match[1];
        $month = (int) $match[2];
        $day = (int) $match[3];
        $hour = (int) $match[4];
        $minute = (int) $match[5];
        $second = (int) $match[6];
        if (!checkdate($month, $day, $year) || $hour > 23 || $minute > 59 || $second > 59) {
            throw new FarmStoreError(400, $message);
        }
        $zone = $match[7];
        if ($zone !== 'Z') {
            $offsetHour = (int) substr($zone, 1, 2);
            $offsetMinute = (int) substr($zone, 4, 2);
            if ($offsetHour > 14 || $offsetMinute > 59) {
                throw new FarmStoreError(400, $message);
            }
        }
        try {
            $date = new DateTimeImmutable($text);
            return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        } catch (Throwable) {
            throw new FarmStoreError(400, $message);
        }
    }

    private function sensorTimestamp(mixed $raw, bool $endOfDay, string $message): string
    {
        if (!is_string($raw)) {
            throw new FarmStoreError(400, $message);
        }
        $text = trim($raw);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $text, $match)) {
            if (!checkdate((int) $match[2], (int) $match[3], (int) $match[1])) {
                throw new FarmStoreError(400, $message);
            }
            return $text . ($endOfDay ? ' 23:59:59' : ' 00:00:00');
        }
        return $this->sensorDateTimeValue($text, $message);
    }

    private function sensorMetricName(mixed $raw): string
    {
        if (!is_string($raw) && !is_int($raw)) {
            throw new FarmStoreError(400, 'Use a valid metric name: letters, numbers, dots, dashes or underscores, up to 60 characters.');
        }
        $metric = trim((string) $raw);
        if (!preg_match('/^[A-Za-z][A-Za-z0-9_.-]{0,59}$/', $metric)) {
            throw new FarmStoreError(400, 'Use a valid metric name: letters, numbers, dots, dashes or underscores, up to 60 characters.');
        }
        return $metric;
    }

    private static function sensorPositiveId(mixed $raw): ?int
    {
        if (is_int($raw)) {
            return $raw > 0 ? $raw : null;
        }
        if (is_string($raw)) {
            $text = trim($raw);
            if ($text !== '' && ctype_digit($text) && (int) $text > 0) {
                return (int) $text;
            }
        }
        return null;
    }

    private static function sensorText(mixed $raw, int $max, string $message): string
    {
        if ($raw === null) {
            return '';
        }
        if (!is_string($raw) && !is_int($raw) && !is_float($raw)) {
            throw new FarmStoreError(400, $message);
        }
        return mb_substr(trim((string) $raw), 0, $max);
    }

    private function sensorReadingOut(array $row): array
    {
        $values = json_decode((string) ($row['values_json'] ?? ''), true);
        if (!is_array($values)) {
            $values = [];
        }
        return [
            'id' => (int) $row['id'],
            'farm_id' => (int) $row['farm_id'],
            'sensor_id' => (int) $row['sensor_id'],
            'sensor_name' => (string) ($row['sensor_name'] ?? ''),
            'device_id' => (string) ($row['device_id'] ?? ''),
            'recorded_at' => self::sensorIso((string) $row['recorded_at']),
            'values' => $values,
            'battery_pct' => $row['battery_pct'] === null ? null : (float) $row['battery_pct'],
            'signal' => $row['signal'] === null ? null : (float) $row['signal'],
            'created_at' => $row['created_at'],
        ];
    }

    private function sensorHealth(array $row, ?array $latestRow): array
    {
        $warnings = [];
        if ((string) ($row['status'] ?? 'active') !== 'active') {
            return $warnings;
        }
        $staleMinutes = (int) ($row['stale_after_minutes'] ?? 1440);
        if ($staleMinutes > 0) {
            $reference = null;
            if ($latestRow !== null && !empty($latestRow['recorded_at'])) {
                $reference = strtotime((string) $latestRow['recorded_at'] . ' UTC');
            } elseif (!empty($row['last_seen_at'])) {
                $reference = strtotime((string) $row['last_seen_at'] . ' UTC');
            } elseif (!empty($row['created_at'])) {
                $reference = strtotime((string) $row['created_at'] . ' UTC');
            }
            if ($reference !== false && $reference !== null && time() - $reference > $staleMinutes * 60) {
                $warnings[] = ['code' => 'stale', 'label' => 'No reading for ' . $staleMinutes . ' minutes'];
            }
        }
        if ($latestRow !== null) {
            if ($latestRow['battery_pct'] !== null && (float) $latestRow['battery_pct'] < 20) {
                $warnings[] = ['code' => 'low_battery', 'label' => 'Battery low (' . self::sensorNumberText((float) $latestRow['battery_pct']) . '%)'];
            }
            if ($latestRow['signal'] !== null && (float) $latestRow['signal'] < -100) {
                $warnings[] = ['code' => 'weak_signal', 'label' => 'Signal weak (' . self::sensorNumberText((float) $latestRow['signal']) . ')'];
            }
        }
        return $warnings;
    }

    private function sensorOut(array $row, ?array $latestRow, int $openAlerts): array
    {
        $units = json_decode((string) ($row['units_json'] ?? ''), true);
        if (!is_array($units)) {
            $units = [];
        }
        $conversions = json_decode((string) ($row['calibration_json'] ?? ''), true);
        if (!is_array($conversions)) {
            $conversions = [];
        }
        $latest = $latestRow === null ? null : $this->sensorReadingOut($latestRow);
        $health = $this->sensorHealth($row, $latestRow);
        $healthCodes = array_column($health, 'code');
        return [
            'id' => (int) $row['id'],
            'farm_id' => (int) $row['farm_id'],
            'device_id' => (string) $row['device_id'],
            'name' => (string) $row['name'],
            'sensor_type' => (string) $row['sensor_type'],
            'feature_id' => $row['feature_id'] === null ? null : (int) $row['feature_id'],
            'feature_name' => isset($row['feature_name']) && $row['feature_name'] !== null ? (string) $row['feature_name'] : null,
            'location' => (string) $row['location'],
            'status' => (string) $row['status'],
            'units' => $units,
            'lat' => $row['lat'] === null ? null : (float) $row['lat'],
            'lng' => $row['lng'] === null ? null : (float) $row['lng'],
            'stale_after_minutes' => (int) ($row['stale_after_minutes'] ?? 1440),
            'conversions' => $conversions,
            'notes' => (string) $row['notes'],
            'last_seen_at' => $row['last_seen_at'],
            'last_reading_at' => $latest['recorded_at'] ?? null,
            'latest' => $latest,
            'open_alerts' => $openAlerts,
            'health' => $health,
            'health_status' => $health === [] ? 'ok' : (in_array('stale', $healthCodes, true) ? 'stale' : 'warning'),
            'version' => (int) $row['version'],
            'created_at' => $row['created_at'],
            'updated_at' => $row['updated_at'],
        ];
    }

    private function sensorRawRow(int $id): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT s.*, f.name AS feature_name FROM `{$this->sensors}` s
             LEFT JOIN `{$this->features}` f ON f.id = s.feature_id AND f.farm_id = s.farm_id
             WHERE s.id = ? AND s.farm_id = ?"
        );
        $stmt->execute([$id, $this->farmId]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new FarmStoreError(404, 'Sensor not found.');
        }
        return $row;
    }

    private function sensorById(int $id): array
    {
        $row = $this->sensorRawRow($id);
        $latestStmt = $this->pdo->prepare(
            "SELECT * FROM `{$this->sensorReadings}` WHERE farm_id = ? AND sensor_id = ? ORDER BY recorded_at DESC, id DESC LIMIT 1"
        );
        $latestStmt->execute([$this->farmId, $id]);
        $latest = $latestStmt->fetch() ?: null;
        $alertStmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM `{$this->sensorAlerts}` WHERE farm_id = ? AND sensor_id = ? AND status = 'open'"
        );
        $alertStmt->execute([$this->farmId, $id]);
        return $this->sensorOut($row, $latest, (int) $alertStmt->fetchColumn());
    }

    private function sensorByDeviceId(string $deviceId): array
    {
        $stmt = $this->pdo->prepare("SELECT id FROM `{$this->sensors}` WHERE farm_id = ? AND device_id = ?");
        $stmt->execute([$this->farmId, $deviceId]);
        $id = $stmt->fetchColumn();
        if ($id === false) {
            throw new FarmStoreError(404, 'Sensor not found.');
        }
        return $this->sensorById((int) $id);
    }

    private function sensorForBody(array $body, string $missingMessage = 'Add a sensor_id or device_id.'): array
    {
        $sensorId = 0;
        if (array_key_exists('sensor_id', $body) && $body['sensor_id'] !== null && $body['sensor_id'] !== '') {
            $sensorId = self::sensorPositiveId($body['sensor_id']) ?? 0;
            if ($sensorId <= 0) {
                throw new FarmStoreError(400, 'Sensor id is required.');
            }
        }
        $deviceId = '';
        if (array_key_exists('device_id', $body) && $body['device_id'] !== null && $body['device_id'] !== '') {
            if (!is_string($body['device_id'])) {
                throw new FarmStoreError(400, 'Use a valid device ID.');
            }
            $deviceId = trim($body['device_id']);
        }
        if ($sensorId > 0) {
            $sensor = $this->sensorById($sensorId);
            if ($deviceId !== '' && strcasecmp($deviceId, (string) $sensor['device_id']) !== 0) {
                throw new FarmStoreError(400, 'The sensor_id and device_id do not match.');
            }
            return $sensor;
        }
        if ($deviceId !== '') {
            return $this->sensorByDeviceId($deviceId);
        }
        throw new FarmStoreError(400, $missingMessage);
    }

    private function sensorInput(array $body, ?array $existing = null): array
    {
        $get = static function (string $key, mixed $default = null) use ($body, $existing): mixed {
            if (array_key_exists($key, $body)) {
                return $body[$key];
            }
            return $existing !== null && array_key_exists($key, $existing) ? $existing[$key] : $default;
        };
        $deviceRaw = $get('device_id', '');
        if (!is_string($deviceRaw) && !is_int($deviceRaw)) {
            throw new FarmStoreError(400, 'Add a device ID.');
        }
        $deviceId = trim((string) $deviceRaw);
        if ($deviceId === '') {
            throw new FarmStoreError(400, 'Add a device ID.');
        }
        if (!preg_match('/^[A-Za-z0-9._:-]{1,80}$/', $deviceId)) {
            throw new FarmStoreError(400, 'Use letters, numbers, dots, dashes, underscores or colons for the device ID.');
        }
        $name = self::sensorText($get('name', ''), 120, 'Use a name up to 120 characters.');
        if ($name === '') {
            $name = $deviceId;
        }
        $typeRaw = $get('sensor_type', 'general');
        $types = ['soil', 'weather', 'water', 'fuel', 'equipment', 'tank', 'general', 'other'];
        if (!is_string($typeRaw) || !in_array($typeRaw, $types, true)) {
            throw new FarmStoreError(400, 'Use a valid sensor type: ' . implode(', ', $types) . '.');
        }
        $type = $typeRaw;
        $statusRaw = $get('status', 'active');
        if (!is_string($statusRaw) || !in_array($statusRaw, ['active', 'inactive'], true)) {
            throw new FarmStoreError(400, 'Use status active or inactive.');
        }
        $status = $statusRaw;
        $location = self::sensorText($get('location', ''), 160, 'Use a location up to 160 characters.');
        $notes = self::sensorText($get('notes', ''), 500, 'Use notes up to 500 characters.');
        $featureId = null;
        $featureRaw = $get('feature_id', null);
        if ($featureRaw !== null && !(is_string($featureRaw) && trim($featureRaw) === '')) {
            $featureId = self::sensorPositiveId($featureRaw);
            if ($featureId === null) {
                throw new FarmStoreError(400, 'Choose a valid area.');
            }
            $stmt = $this->pdo->prepare("SELECT id FROM `{$this->features}` WHERE id = ? AND farm_id = ?");
            $stmt->execute([$featureId, $this->farmId]);
            if ($stmt->fetchColumn() === false) {
                throw new FarmStoreError(400, 'Choose a valid area.');
            }
        }
        $rawUnits = $get('units', []);
        if ($rawUnits === null || $rawUnits === '') {
            $rawUnits = [];
        }
        if (!is_array($rawUnits) || ($rawUnits !== [] && array_is_list($rawUnits))) {
            throw new FarmStoreError(400, 'Units must be an object of metric names and units.');
        }
        if (count($rawUnits) > 50) {
            throw new FarmStoreError(400, 'Add no more than 50 units.');
        }
        $units = [];
        foreach ($rawUnits as $metric => $unit) {
            $metric = $this->sensorMetricName($metric);
            $unit = self::sensorText($unit, 20, 'Each unit must be text.');
            if ($unit !== '') {
                $units[$metric] = $unit;
            }
        }
        $latRaw = $get('lat', null);
        $lngRaw = $get('lng', null);
        $lat = null;
        $lng = null;
        if (($latRaw !== null && $latRaw !== '') || ($lngRaw !== null && $lngRaw !== '')) {
            if (!is_numeric($latRaw) || !is_numeric($lngRaw)) {
                throw new FarmStoreError(400, 'Enter a valid latitude and longitude.');
            }
            $lat = (float) $latRaw;
            $lng = (float) $lngRaw;
            if (!is_finite($lat) || !is_finite($lng) || abs($lat) > 90 || abs($lng) > 180) {
                throw new FarmStoreError(400, 'Enter a valid latitude and longitude.');
            }
        }
        $staleRaw = $get('stale_after_minutes', 1440);
        if (is_string($staleRaw) && trim($staleRaw) === '') {
            $staleRaw = 1440;
        }
        if (!is_int($staleRaw) && !(is_string($staleRaw) && ctype_digit(trim($staleRaw)))) {
            throw new FarmStoreError(400, 'Use stale minutes from 0 to 10080.');
        }
        $staleMinutes = (int) $staleRaw;
        if ($staleMinutes < 0 || $staleMinutes > 10080) {
            throw new FarmStoreError(400, 'Use stale minutes from 0 to 10080.');
        }
        $rawConversions = $get('conversions', []);
        if ($rawConversions === null || $rawConversions === '') {
            $rawConversions = [];
        }
        if (!is_array($rawConversions) || ($rawConversions !== [] && array_is_list($rawConversions))) {
            throw new FarmStoreError(400, 'Conversions must be an object of metric conversions.');
        }
        if (count($rawConversions) > 20) {
            throw new FarmStoreError(400, 'Add no more than 20 conversions.');
        }
        $conversions = [];
        foreach ($rawConversions as $metric => $conversion) {
            $metric = $this->sensorMetricName($metric);
            if (!is_array($conversion) || ($conversion !== [] && array_is_list($conversion))) {
                throw new FarmStoreError(400, 'Each conversion must be an object.');
            }
            $target = array_key_exists('target', $conversion) && $conversion['target'] !== null && $conversion['target'] !== ''
                ? $this->sensorMetricName($conversion['target']) : $metric;
            $scale = array_key_exists('scale', $conversion) && $conversion['scale'] !== null && $conversion['scale'] !== '' ? $conversion['scale'] : 1;
            $offset = array_key_exists('offset', $conversion) && $conversion['offset'] !== null && $conversion['offset'] !== '' ? $conversion['offset'] : 0;
            if ((!is_int($scale) && !is_float($scale)) || !is_finite((float) $scale)) {
                throw new FarmStoreError(400, 'Use a number for the conversion scale.');
            }
            if ((!is_int($offset) && !is_float($offset)) || !is_finite((float) $offset)) {
                throw new FarmStoreError(400, 'Use a number for the conversion offset.');
            }
            $unit = self::sensorText($conversion['unit'] ?? '', 20, 'Each unit must be text.');
            if ($unit !== '' && !array_key_exists($target, $units)) {
                $units[$target] = $unit;
            }
            $conversions[$metric] = ['target' => $target, 'scale' => (float) $scale, 'offset' => (float) $offset, 'unit' => $unit];
        }
        return [
            'device_id' => $deviceId,
            'name' => $name,
            'sensor_type' => $type,
            'feature_id' => $featureId,
            'location' => $location,
            'status' => $status,
            'units_json' => $units ? json_encode($units, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null,
            'lat' => $lat,
            'lng' => $lng,
            'stale_after_minutes' => $staleMinutes,
            'calibration_json' => $conversions ? json_encode($conversions, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null,
            'notes' => $notes,
        ];
    }

    private function insertSensorData(array $data): int
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$this->sensors}` (`farm_id`, `device_id`, `name`, `sensor_type`, `feature_id`, `location`, `status`, `units_json`, `lat`, `lng`, `stale_after_minutes`, `calibration_json`, `notes`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([
            $this->farmId,
            $data['device_id'],
            $data['name'],
            $data['sensor_type'],
            $data['feature_id'],
            $data['location'],
            $data['status'],
            $data['units_json'],
            $data['lat'],
            $data['lng'],
            $data['stale_after_minutes'],
            $data['calibration_json'],
            $data['notes'],
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    public function sensors(): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT s.*, f.name AS feature_name FROM `{$this->sensors}` s
             LEFT JOIN `{$this->features}` f ON f.id = s.feature_id AND f.farm_id = s.farm_id
             WHERE s.farm_id = ? ORDER BY s.name ASC, s.id ASC"
        );
        $stmt->execute([$this->farmId]);
        $rows = $stmt->fetchAll();
        $latestStmt = $this->pdo->prepare(
            "SELECT * FROM `{$this->sensorReadings}` WHERE farm_id = ? AND sensor_id = ? ORDER BY recorded_at DESC, id DESC LIMIT 1"
        );
        $alertStmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM `{$this->sensorAlerts}` WHERE farm_id = ? AND sensor_id = ? AND status = 'open'"
        );
        $result = [];
        foreach ($rows as $row) {
            $latestStmt->execute([$this->farmId, (int) $row['id']]);
            $latest = $latestStmt->fetch() ?: null;
            $alertStmt->execute([$this->farmId, (int) $row['id']]);
            $result[] = $this->sensorOut($row, $latest, (int) $alertStmt->fetchColumn());
        }
        return $result;
    }

    public function createSensor(array $body): array
    {
        $data = $this->sensorInput($body);
        $stmt = $this->pdo->prepare("SELECT id FROM `{$this->sensors}` WHERE farm_id = ? AND device_id = ?");
        $stmt->execute([$this->farmId, $data['device_id']]);
        if ($stmt->fetchColumn() !== false) {
            throw new FarmStoreError(409, 'A sensor with that device ID already exists.', 'device_exists');
        }
        $id = $this->insertSensorData($data);
        $this->log('farm', $this->farmId, 'create', 'Added sensor ' . $data['name'] . '.');
        return $this->sensorById($id);
    }

    public function updateSensor(int $id, array $body): array
    {
        $existing = $this->sensorById($id);
        $this->assertFresh($existing, $body);
        $data = $this->sensorInput($body, $existing);
        $stmt = $this->pdo->prepare("SELECT id FROM `{$this->sensors}` WHERE farm_id = ? AND device_id = ? AND id <> ?");
        $stmt->execute([$this->farmId, $data['device_id'], $id]);
        if ($stmt->fetchColumn() !== false) {
            throw new FarmStoreError(409, 'A sensor with that device ID already exists.', 'device_exists');
        }
        $stmt = $this->pdo->prepare(
            "UPDATE `{$this->sensors}` SET device_id = ?, name = ?, sensor_type = ?, feature_id = ?, location = ?, status = ?, units_json = ?, lat = ?, lng = ?, stale_after_minutes = ?, calibration_json = ?, notes = ?, version = version + 1 WHERE id = ? AND farm_id = ?"
        );
        $stmt->execute([
            $data['device_id'], $data['name'], $data['sensor_type'], $data['feature_id'],
            $data['location'], $data['status'], $data['units_json'], $data['lat'], $data['lng'],
            $data['stale_after_minutes'], $data['calibration_json'], $data['notes'], $id, $this->farmId,
        ]);
        $this->log('farm', $this->farmId, 'update', 'Changed sensor ' . $data['name'] . '.');
        return $this->sensorById($id);
    }

    public function deleteSensor(int $id): void
    {
        $existing = $this->sensorById($id);
        foreach ([$this->sensorAlerts, $this->sensorThresholds, $this->sensorReadings] as $table) {
            $stmt = $this->pdo->prepare("DELETE FROM `{$table}` WHERE farm_id = ? AND sensor_id = ?");
            $stmt->execute([$this->farmId, $id]);
        }
        $stmt = $this->pdo->prepare("DELETE FROM `{$this->sensors}` WHERE id = ? AND farm_id = ?");
        $stmt->execute([$id, $this->farmId]);
        $this->log('farm', $this->farmId, 'delete', 'Removed sensor ' . $existing['name'] . '.');
    }

    private function sensorBoundedNumber(mixed $raw, float $min, float $max, string $message): ?float
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (!is_int($raw) && !is_float($raw)) {
            throw new FarmStoreError(400, $message);
        }
        $number = (float) $raw;
        if (!is_finite($number) || $number < $min || $number > $max) {
            throw new FarmStoreError(400, $message);
        }
        return round($number, 2);
    }

    private function sensorReadingInput(array $reading): array
    {
        if (!array_key_exists('recorded_at', $reading) || $reading['recorded_at'] === null || $reading['recorded_at'] === '') {
            throw new FarmStoreError(400, 'Add a recorded_at date and time in UTC, such as 2026-12-29T02:30:00Z.');
        }
        $recordedAt = $this->sensorDateTimeValue(
            $reading['recorded_at'],
            'Use an ISO 8601 date and time in UTC, such as 2026-12-29T02:30:00Z.'
        );
        $values = $reading['values'] ?? null;
        if (!is_array($values) || $values === [] || array_is_list($values)) {
            throw new FarmStoreError(400, 'Add one or more named numeric values.');
        }
        if (count($values) > 50) {
            throw new FarmStoreError(400, 'Send no more than 50 values in one reading.');
        }
        $clean = [];
        foreach ($values as $metric => $value) {
            $metric = $this->sensorMetricName($metric);
            if (!is_int($value) && !is_float($value)) {
                throw new FarmStoreError(400, 'Value for ' . $metric . ' must be a number.');
            }
            $number = (float) $value;
            if (!is_finite($number)) {
                throw new FarmStoreError(400, 'Value for ' . $metric . ' must be a number.');
            }
            $clean[$metric] = round($number, 6);
        }
        $battery = $this->sensorBoundedNumber($reading['battery_pct'] ?? null, 0, 100, 'Battery percent must be between 0 and 100.');
        $signal = $this->sensorBoundedNumber($reading['signal'] ?? null, -200, 100, 'Signal must be between -200 and 100.');
        return [
            'recorded_at' => $recordedAt,
            'values_json' => json_encode($clean, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'values' => $clean,
            'battery_pct' => $battery,
            'signal' => $signal,
        ];
    }

    private function insertSensorReading(int $sensorId, array $data): int
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$this->sensorReadings}` (`farm_id`, `sensor_id`, `recorded_at`, `values_json`, `battery_pct`, `signal`) VALUES (?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([
            $this->farmId, $sensorId, $data['recorded_at'], $data['values_json'], $data['battery_pct'], $data['signal'],
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    private function sensorReadingById(int $id): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT r.*, s.name AS sensor_name, s.device_id FROM `{$this->sensorReadings}` r
             JOIN `{$this->sensors}` s ON s.id = r.sensor_id AND s.farm_id = r.farm_id
             WHERE r.id = ? AND r.farm_id = ?"
        );
        $stmt->execute([$id, $this->farmId]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new FarmStoreError(404, 'Sensor reading not found.');
        }
        return $this->sensorReadingOut($row);
    }

    private function resolveSensorMetricAlerts(int $sensorId, string $metric): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE `{$this->sensorAlerts}` SET status = 'resolved', resolved_at = UTC_TIMESTAMP() WHERE farm_id = ? AND sensor_id = ? AND metric = ? AND status = 'open'"
        );
        $stmt->execute([$this->farmId, $sensorId, $metric]);
    }

    private function evaluateSensorAlerts(int $sensorId, int $readingId, array $values, string $recordedAt): int
    {
        $stmt = $this->pdo->prepare(
            "SELECT * FROM `{$this->sensorThresholds}` WHERE farm_id = ? AND sensor_id = ? AND enabled = 1 ORDER BY metric ASC"
        );
        $stmt->execute([$this->farmId, $sensorId]);
        $thresholds = $stmt->fetchAll();
        if (!$thresholds) {
            return 0;
        }
        $openStmt = $this->pdo->prepare(
            "SELECT * FROM `{$this->sensorAlerts}` WHERE farm_id = ? AND sensor_id = ? AND status = 'open' ORDER BY id ASC"
        );
        $openStmt->execute([$this->farmId, $sensorId]);
        $openByMetric = [];
        foreach ($openStmt->fetchAll() as $alert) {
            $openByMetric[(string) $alert['metric']][] = $alert;
        }
        $resolve = $this->pdo->prepare(
            "UPDATE `{$this->sensorAlerts}` SET status = 'resolved', resolved_at = ? WHERE farm_id = ? AND sensor_id = ? AND id = ?"
        );
        $insert = $this->pdo->prepare(
            "INSERT INTO `{$this->sensorAlerts}` (farm_id, sensor_id, metric, reading_id, level, value, threshold_value, status, message, triggered_at) VALUES (?, ?, ?, ?, ?, ?, ?, 'open', ?, ?)"
        );
        $created = 0;
        foreach ($thresholds as $threshold) {
            $metric = (string) $threshold['metric'];
            if (!array_key_exists($metric, $values)) {
                continue;
            }
            $value = (float) $values[$metric];
            $level = '';
            $limit = null;
            if ($threshold['low_limit'] !== null && $value < (float) $threshold['low_limit']) {
                $level = 'low';
                $limit = (float) $threshold['low_limit'];
            } elseif ($threshold['high_limit'] !== null && $value > (float) $threshold['high_limit']) {
                $level = 'high';
                $limit = (float) $threshold['high_limit'];
            }
            $open = $openByMetric[$metric] ?? [];
            if ($level === '') {
                foreach ($open as $alert) {
                    $resolve->execute([$recordedAt, $this->farmId, $sensorId, (int) $alert['id']]);
                }
                unset($openByMetric[$metric]);
                continue;
            }
            $sameLevelOpen = false;
            foreach ($open as $alert) {
                if ((string) $alert['level'] === $level) {
                    $sameLevelOpen = true;
                } else {
                    $resolve->execute([$recordedAt, $this->farmId, $sensorId, (int) $alert['id']]);
                }
            }
            if ($sameLevelOpen) {
                continue;
            }
            $where = $level === 'low' ? 'below the low limit' : 'above the high limit';
            $message = $metric . ' ' . self::sensorNumberText($value) . ' is ' . $where . ' ' . self::sensorNumberText($limit) . '.';
            $insert->execute([
                $this->farmId, $sensorId, $metric, $readingId, $level, $value, $limit, mb_substr($message, 0, 300), $recordedAt,
            ]);
            $openByMetric[$metric][] = [
                'id' => (int) $this->pdo->lastInsertId(),
                'metric' => $metric,
                'level' => $level,
            ];
            $created += 1;
        }
        return $created;
    }

    private function sensorDerivedValues(array $values, array $conversions): array
    {
        foreach ($conversions as $metric => $conversion) {
            if (!is_array($conversion) || !array_key_exists($metric, $values)) {
                continue;
            }
            $target = (string) ($conversion['target'] ?? $metric);
            $scale = (float) ($conversion['scale'] ?? 1);
            $offset = (float) ($conversion['offset'] ?? 0);
            $derived = round(((float) $values[$metric]) * $scale + $offset, 6);
            if (is_finite($derived) && preg_match('/^[A-Za-z][A-Za-z0-9_.-]{0,59}$/', $target)) {
                $values[$target] = $derived;
            }
        }
        if (isset($values['temperature'], $values['humidity']) && (float) $values['humidity'] > 0) {
            $temp = (float) $values['temperature'];
            $humidity = (float) $values['humidity'];
            if (is_finite($temp) && is_finite($humidity) && $temp > -100 && $temp < 100 && $humidity <= 100) {
                $gamma = log($humidity / 100) + (17.62 * $temp) / (243.12 + $temp);
                $dew = (243.12 * $gamma) / (17.62 - $gamma);
                if (is_finite($dew) && !array_key_exists('dew_point_c', $values)) {
                    $values['dew_point_c'] = round($dew, 2);
                }
            }
        }
        return $values;
    }

    public function createSensorReadings(array $body, ?string $idempotencyKey = null): array
    {
        if ($idempotencyKey !== null) {
            $cached = $this->sensorBatchResult($idempotencyKey);
            if ($cached !== null) {
                $cached['duplicate'] = true;
                return $cached;
            }
        }
        $isBatch = array_key_exists('readings', $body);
        $sensor = $this->sensorForBody($body, $isBatch ? 'Add a device_id or sensor_id for the batch.' : 'Add a sensor_id or device_id.');
        $sensorId = (int) $sensor['id'];
        $readings = $isBatch ? $body['readings'] : [$body];
        if ($isBatch) {
            if (!is_array($readings) || !array_is_list($readings)) {
                throw new FarmStoreError(400, 'Readings must be a list.');
            }
            if ($readings === []) {
                throw new FarmStoreError(400, 'Add at least one reading.');
            }
            if (count($readings) > 500) {
                throw new FarmStoreError(400, 'Send no more than 500 readings in one batch.');
            }
        }
        $conversions = is_array($sensor['conversions'] ?? null) ? $sensor['conversions'] : [];
        $prepared = [];
        foreach ($readings as $index => $reading) {
            if (!is_array($reading) || ($reading !== [] && array_is_list($reading))) {
                throw new FarmStoreError(400, 'Reading ' . ($index + 1) . ' must be an object.');
            }
            $data = $this->sensorReadingInput($reading);
            $data['values'] = $this->sensorDerivedValues($data['values'], $conversions);
            $data['values_json'] = json_encode($data['values'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $prepared[] = ['order' => $index, 'data' => $data];
        }
        usort($prepared, static function (array $a, array $b): int {
            return strcmp($a['data']['recorded_at'], $b['data']['recorded_at']) ?: $a['order'] <=> $b['order'];
        });
        $this->pdo->beginTransaction();
        try {
            if ($idempotencyKey !== null) {
                $reserve = $this->pdo->prepare(
                    "INSERT INTO `{$this->sensorBatches}` (farm_id, idempotency_key, result_json) VALUES (?, ?, '{}')"
                );
                try {
                    $reserve->execute([$this->farmId, $idempotencyKey]);
                } catch (PDOException $error) {
                    if ((int) ($error->errorInfo[1] ?? 0) !== 1062) {
                        throw $error;
                    }
                    if ($this->pdo->inTransaction()) {
                        $this->pdo->rollBack();
                    }
                    $cached = $this->sensorBatchResult($idempotencyKey);
                    if ($cached === null) {
                        throw $error;
                    }
                    $cached['duplicate'] = true;
                    return $cached;
                }
            }
            $latestStmt = $this->pdo->prepare(
                "SELECT MAX(recorded_at) FROM `{$this->sensorReadings}` WHERE farm_id = ? AND sensor_id = ?"
            );
            $latestStmt->execute([$this->farmId, $sensorId]);
            $latestAt = (string) ($latestStmt->fetchColumn() ?? '');
            $readingIds = [];
            $alertsCreated = 0;
            foreach ($prepared as $item) {
                $data = $item['data'];
                $readingId = $this->insertSensorReading($sensorId, $data);
                if ($latestAt === '' || strcmp($data['recorded_at'], $latestAt) >= 0) {
                    $alertsCreated += $this->evaluateSensorAlerts($sensorId, $readingId, $data['values'], $data['recorded_at']);
                    if (strcmp($data['recorded_at'], $latestAt) > 0) {
                        $latestAt = $data['recorded_at'];
                    }
                }
                $readingIds[] = $readingId;
            }
            $seenStmt = $this->pdo->prepare("UPDATE `{$this->sensors}` SET last_seen_at = ? WHERE id = ? AND farm_id = ?");
            $seenStmt->execute([gmdate('Y-m-d H:i:s'), $sensorId, $this->farmId]);
            if ($isBatch) {
                $result = [
                    'created' => count($readingIds),
                    'sensor_id' => $sensorId,
                    'device_id' => (string) $sensor['device_id'],
                    'sensor_name' => (string) $sensor['name'],
                    'reading_ids' => $readingIds,
                    'alerts_created' => $alertsCreated,
                ];
            } else {
                $result = $this->sensorReadingById($readingIds[0]);
                $result['sensor_name'] = (string) $sensor['name'];
                $result['device_id'] = (string) $sensor['device_id'];
                $result['alerts_created'] = $alertsCreated;
            }
            if ($idempotencyKey !== null) {
                $save = $this->pdo->prepare(
                    "UPDATE `{$this->sensorBatches}` SET result_json = ? WHERE farm_id = ? AND idempotency_key = ?"
                );
                $save->execute([
                    json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    $this->farmId,
                    $idempotencyKey,
                ]);
            }
            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }
        return $result;
    }

    public function sensorReadings(?int $sensorId = null, ?string $deviceId = null, ?string $from = null, ?string $to = null, int $limit = 200): array
    {
        $sql = "SELECT r.*, s.name AS sensor_name, s.device_id FROM `{$this->sensorReadings}` r
                JOIN `{$this->sensors}` s ON s.id = r.sensor_id AND s.farm_id = r.farm_id
                WHERE r.farm_id = ?";
        $params = [$this->farmId];
        if ($sensorId !== null && $sensorId > 0) {
            $sql .= ' AND r.sensor_id = ?';
            $params[] = $sensorId;
        }
        if ($deviceId !== null && trim($deviceId) !== '') {
            $sql .= ' AND s.device_id = ?';
            $params[] = trim($deviceId);
        }
        if ($from !== null && trim($from) !== '') {
            $sql .= ' AND r.recorded_at >= ?';
            $params[] = $this->sensorTimestamp($from, false, 'Use a valid from date and time.');
        }
        if ($to !== null && trim($to) !== '') {
            $sql .= ' AND r.recorded_at <= ?';
            $params[] = $this->sensorTimestamp($to, true, 'Use a valid to date and time.');
        }
        $sql .= ' ORDER BY r.recorded_at DESC, r.id DESC';
        if ($limit > 0) {
            $sql .= ' LIMIT ' . max(1, min(1000, $limit));
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return array_map(fn (array $row): array => $this->sensorReadingOut($row), $stmt->fetchAll());
    }

    private function sensorThresholdOut(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'farm_id' => (int) $row['farm_id'],
            'sensor_id' => (int) $row['sensor_id'],
            'sensor_name' => (string) ($row['sensor_name'] ?? ''),
            'device_id' => (string) ($row['device_id'] ?? ''),
            'metric' => (string) $row['metric'],
            'low_limit' => $row['low_limit'] === null ? null : (float) $row['low_limit'],
            'high_limit' => $row['high_limit'] === null ? null : (float) $row['high_limit'],
            'enabled' => (bool) (int) $row['enabled'],
            'version' => (int) $row['version'],
            'created_at' => $row['created_at'],
            'updated_at' => $row['updated_at'],
        ];
    }

    private function sensorThresholdById(int $id): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT t.*, s.name AS sensor_name, s.device_id FROM `{$this->sensorThresholds}` t
             JOIN `{$this->sensors}` s ON s.id = t.sensor_id AND s.farm_id = t.farm_id
             WHERE t.id = ? AND t.farm_id = ?"
        );
        $stmt->execute([$id, $this->farmId]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new FarmStoreError(404, 'Alert threshold not found.');
        }
        return $this->sensorThresholdOut($row);
    }

    private function sensorThresholdLimit(mixed $raw, string $message): ?float
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (!is_int($raw) && !is_float($raw)) {
            throw new FarmStoreError(400, $message);
        }
        $number = (float) $raw;
        if (!is_finite($number)) {
            throw new FarmStoreError(400, $message);
        }
        return round($number, 6);
    }

    public function sensorThresholds(?int $sensorId = null): array
    {
        $sql = "SELECT t.*, s.name AS sensor_name, s.device_id FROM `{$this->sensorThresholds}` t
                JOIN `{$this->sensors}` s ON s.id = t.sensor_id AND s.farm_id = t.farm_id
                WHERE t.farm_id = ?";
        $params = [$this->farmId];
        if ($sensorId !== null && $sensorId > 0) {
            $sql .= ' AND t.sensor_id = ?';
            $params[] = $sensorId;
        }
        $sql .= ' ORDER BY s.name ASC, t.metric ASC, t.id ASC';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return array_map(fn (array $row): array => $this->sensorThresholdOut($row), $stmt->fetchAll());
    }

    public function saveSensorThreshold(array $body): array
    {
        $sensor = $this->sensorForBody($body, 'Sensor id is required.');
        $sensorId = (int) $sensor['id'];
        if (!array_key_exists('metric', $body) || $body['metric'] === null
            || (is_string($body['metric']) && trim($body['metric']) === '')) {
            throw new FarmStoreError(400, 'Add a metric name.');
        }
        $metric = $this->sensorMetricName($body['metric']);
        $stmt = $this->pdo->prepare(
            "SELECT t.*, s.name AS sensor_name, s.device_id FROM `{$this->sensorThresholds}` t
             JOIN `{$this->sensors}` s ON s.id = t.sensor_id AND s.farm_id = t.farm_id
             WHERE t.farm_id = ? AND t.sensor_id = ? AND t.metric = ?"
        );
        $stmt->execute([$this->farmId, $sensorId, $metric]);
        $existingRow = $stmt->fetch() ?: null;
        $existing = $existingRow ? $this->sensorThresholdOut($existingRow) : null;
        if ($existing !== null) {
            $this->assertFresh($existing, $body);
        }
        $get = static function (string $key, mixed $default = null) use ($body, $existing): mixed {
            if (array_key_exists($key, $body)) {
                return $body[$key];
            }
            return $existing !== null && array_key_exists($key, $existing) ? $existing[$key] : $default;
        };
        $low = $this->sensorThresholdLimit($get('low_limit', null), 'Enter a low limit number.');
        $high = $this->sensorThresholdLimit($get('high_limit', null), 'Enter a high limit number.');
        if ($low === null && $high === null) {
            throw new FarmStoreError(400, 'Add a low or high alert limit.');
        }
        if ($low !== null && $high !== null && $low > $high) {
            throw new FarmStoreError(400, 'Low limit must not be higher than high limit.');
        }
        $enabledRaw = $get('enabled', true);
        if (!is_bool($enabledRaw) && !is_int($enabledRaw) && !is_string($enabledRaw)) {
            throw new FarmStoreError(400, 'Use true or false to enable or disable the threshold.');
        }
        $enabled = in_array($enabledRaw, [false, 0, '0', 'false', 'off'], true) ? 0 : 1;
        if ($existingRow !== null) {
            $stmt = $this->pdo->prepare(
                "UPDATE `{$this->sensorThresholds}` SET low_limit = ?, high_limit = ?, enabled = ?, version = version + 1 WHERE id = ? AND farm_id = ?"
            );
            $stmt->execute([$low, $high, $enabled, (int) $existingRow['id'], $this->farmId]);
            $id = (int) $existingRow['id'];
            $created = false;
        } else {
            $stmt = $this->pdo->prepare(
                "INSERT INTO `{$this->sensorThresholds}` (farm_id, sensor_id, metric, low_limit, high_limit, enabled) VALUES (?, ?, ?, ?, ?, ?)"
            );
            $stmt->execute([$this->farmId, $sensorId, $metric, $low, $high, $enabled]);
            $id = (int) $this->pdo->lastInsertId();
            $created = true;
        }
        if ($enabled === 0) {
            $this->resolveSensorMetricAlerts($sensorId, $metric);
        }
        $this->log('farm', $this->farmId, $created ? 'create' : 'update', 'Set alert threshold for ' . $sensor['name'] . ' ' . $metric . '.');
        return ['threshold' => $this->sensorThresholdById($id), 'created' => $created];
    }

    public function deleteSensorThreshold(int $id): void
    {
        $existing = $this->sensorThresholdById($id);
        $stmt = $this->pdo->prepare("DELETE FROM `{$this->sensorThresholds}` WHERE id = ? AND farm_id = ?");
        $stmt->execute([$id, $this->farmId]);
        $this->resolveSensorMetricAlerts((int) $existing['sensor_id'], (string) $existing['metric']);
        $this->log('farm', $this->farmId, 'delete', 'Removed alert threshold for ' . $existing['sensor_name'] . ' ' . $existing['metric'] . '.');
    }

    private function sensorAlertOut(array $row): array
    {
        $status = (string) $row['status'];
        $snoozedUntil = isset($row['snoozed_until']) && $row['snoozed_until'] !== null && $row['snoozed_until'] !== ''
            ? (string) $row['snoozed_until'] : null;
        return [
            'id' => (int) $row['id'],
            'farm_id' => (int) $row['farm_id'],
            'sensor_id' => (int) $row['sensor_id'],
            'sensor_name' => (string) ($row['sensor_name'] ?? ''),
            'device_id' => (string) ($row['device_id'] ?? ''),
            'metric' => (string) $row['metric'],
            'reading_id' => $row['reading_id'] === null ? null : (int) $row['reading_id'],
            'level' => (string) $row['level'],
            'value' => (float) $row['value'],
            'threshold_value' => (float) $row['threshold_value'],
            'status' => $status,
            'message' => (string) $row['message'],
            'triggered_at' => self::sensorIso((string) $row['triggered_at']),
            'resolved_at' => self::sensorIso($row['resolved_at'] === null ? null : (string) $row['resolved_at']),
            'acknowledged_at' => self::sensorIso(isset($row['acknowledged_at']) && $row['acknowledged_at'] !== null ? (string) $row['acknowledged_at'] : null),
            'acknowledged_by' => (string) ($row['acknowledged_by'] ?? ''),
            'snoozed_until' => self::sensorIso($snoozedUntil),
            'snoozed' => $status === 'open' && $snoozedUntil !== null && strtotime($snoozedUntil . ' UTC') > time(),
            'note' => (string) ($row['note'] ?? ''),
            'created_at' => $row['created_at'],
        ];
    }

    private function sensorAlertById(int $id): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT a.*, s.name AS sensor_name, s.device_id FROM `{$this->sensorAlerts}` a
             JOIN `{$this->sensors}` s ON s.id = a.sensor_id AND s.farm_id = a.farm_id
             WHERE a.id = ? AND a.farm_id = ?"
        );
        $stmt->execute([$id, $this->farmId]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new FarmStoreError(404, 'Sensor alert not found.');
        }
        return $this->sensorAlertOut($row);
    }

    public function updateSensorAlert(int $id, array $body): array
    {
        $existing = $this->sensorAlertById($id);
        $action = strtolower(trim((string) ($body['action'] ?? '')));
        if (!in_array($action, ['acknowledge', 'snooze', 'resolve'], true)) {
            throw new FarmStoreError(400, 'Choose acknowledge, snooze or resolve.');
        }
        $note = array_key_exists('note', $body)
            ? self::sensorText($body['note'], 240, 'Use a note up to 240 characters.')
            : (string) $existing['note'];
        $actor = $this->actor !== '' ? $this->actor : 'API';
        $now = gmdate('Y-m-d H:i:s');
        if ($action === 'acknowledge') {
            $stmt = $this->pdo->prepare(
                "UPDATE `{$this->sensorAlerts}` SET acknowledged_at = COALESCE(acknowledged_at, ?), acknowledged_by = ?, note = ? WHERE id = ? AND farm_id = ?"
            );
            $stmt->execute([$now, $actor, $note, $id, $this->farmId]);
        } elseif ($action === 'snooze') {
            $hoursRaw = $body['hours'] ?? 24;
            if (!is_int($hoursRaw) && !(is_string($hoursRaw) && ctype_digit(trim($hoursRaw)))) {
                throw new FarmStoreError(400, 'Use snooze hours from 1 to 720.');
            }
            $hours = (int) $hoursRaw;
            if ($hours < 1 || $hours > 720) {
                throw new FarmStoreError(400, 'Use snooze hours from 1 to 720.');
            }
            $until = gmdate('Y-m-d H:i:s', time() + $hours * 3600);
            $stmt = $this->pdo->prepare(
                "UPDATE `{$this->sensorAlerts}` SET acknowledged_at = COALESCE(acknowledged_at, ?), acknowledged_by = ?, snoozed_until = ?, note = ? WHERE id = ? AND farm_id = ?"
            );
            $stmt->execute([$now, $actor, $until, $note, $id, $this->farmId]);
        } else {
            $stmt = $this->pdo->prepare(
                "UPDATE `{$this->sensorAlerts}` SET status = 'resolved', resolved_at = ?, snoozed_until = NULL, note = ? WHERE id = ? AND farm_id = ?"
            );
            $stmt->execute([$now, $note, $id, $this->farmId]);
        }
        $this->log('farm', $this->farmId, 'update', 'Sensor alert ' . $action . ' for ' . $existing['sensor_name'] . ' ' . $existing['metric'] . '.');
        return $this->sensorAlertById($id);
    }

    public function sensorAlerts(?int $sensorId = null, string $status = 'open', int $limit = 200): array
    {
        if (!in_array($status, ['open', 'resolved', 'all'], true)) {
            $status = 'open';
        }
        $sql = "SELECT a.*, s.name AS sensor_name, s.device_id FROM `{$this->sensorAlerts}` a
                JOIN `{$this->sensors}` s ON s.id = a.sensor_id AND s.farm_id = a.farm_id
                WHERE a.farm_id = ?";
        $params = [$this->farmId];
        if ($sensorId !== null && $sensorId > 0) {
            $sql .= ' AND a.sensor_id = ?';
            $params[] = $sensorId;
        }
        if ($status !== 'all') {
            $sql .= ' AND a.status = ?';
            $params[] = $status;
        }
        $sql .= ' ORDER BY a.triggered_at DESC, a.id DESC';
        if ($limit > 0) {
            $sql .= ' LIMIT ' . max(1, min(1000, $limit));
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return array_map(fn (array $row): array => $this->sensorAlertOut($row), $stmt->fetchAll());
    }

    public function sensorBatchResult(string $key): ?array
    {
        $stmt = $this->pdo->prepare("SELECT result_json FROM `{$this->sensorBatches}` WHERE farm_id = ? AND idempotency_key = ?");
        $stmt->execute([$this->farmId, $key]);
        $raw = $stmt->fetchColumn();
        if ($raw === false) {
            return null;
        }
        $data = json_decode((string) $raw, true);
        return is_array($data) ? $data : null;
    }

    /** Saved settings and due state for the scheduled external sensor import. */
    public function sensorSourceSettings(): array
    {
        $defaults = [
            'enabled' => false,
            'provider' => 'sensor-community',
            'country' => 'DE',
            'limit' => 3,
            'lat' => null,
            'lng' => null,
            'interval_minutes' => 60,
            'last_run_at' => null,
            'last_status' => '',
            'last_message' => '',
            'last_created' => 0,
        ];
        $raw = $this->metaGet('sensor_source:' . $this->farmId);
        $saved = $raw !== null ? json_decode((string) $raw, true) : null;
        $settings = array_merge($defaults, is_array($saved) ? $saved : []);
        $settings['enabled'] = (bool) $settings['enabled'];
        $settings['limit'] = (int) $settings['limit'];
        $settings['interval_minutes'] = (int) $settings['interval_minutes'];
        $settings['last_created'] = (int) $settings['last_created'];
        $last = $settings['last_run_at'] !== null && $settings['last_run_at'] !== ''
            ? strtotime((string) $settings['last_run_at'] . ' UTC') : null;
        $interval = max(1, (int) $settings['interval_minutes']);
        $settings['due'] = $settings['enabled'] && ($last === false || $last === null || time() - $last >= $interval * 60);
        return $settings;
    }

    public function saveSensorSourceSettings(array $body): array
    {
        $provider = strtolower(trim((string) ($body['provider'] ?? 'sensor-community')));
        if (!in_array($provider, ['sensor-community', 'open-meteo'], true)) {
            throw new FarmStoreError(400, 'Choose Sensor.Community or Open-Meteo as the sensor source.');
        }
        $country = strtoupper(trim((string) ($body['country'] ?? 'DE')));
        if ($country === '') {
            $country = 'DE';
        }
        if (!preg_match('/^[A-Z]{2}$/', $country)) {
            throw new FarmStoreError(400, 'Use a two-letter country code, such as DE.');
        }
        $limitRaw = $body['limit'] ?? 3;
        if (!is_int($limitRaw) && !(is_string($limitRaw) && ctype_digit(trim($limitRaw)))) {
            throw new FarmStoreError(400, 'Use a limit from 1 to 20.');
        }
        $limit = (int) $limitRaw;
        if ($limit < 1 || $limit > 20) {
            throw new FarmStoreError(400, 'Use a limit from 1 to 20.');
        }
        $intervalRaw = $body['interval_minutes'] ?? 60;
        if (!is_int($intervalRaw) && !(is_string($intervalRaw) && ctype_digit(trim($intervalRaw)))) {
            throw new FarmStoreError(400, 'Use an interval from 15 to 1440 minutes.');
        }
        $interval = (int) $intervalRaw;
        if ($interval < 15 || $interval > 1440) {
            throw new FarmStoreError(400, 'Use an interval from 15 to 1440 minutes.');
        }
        $lat = null;
        $lng = null;
        $latRaw = $body['lat'] ?? null;
        $lngRaw = $body['lng'] ?? null;
        if (($latRaw !== null && $latRaw !== '') || ($lngRaw !== null && $lngRaw !== '')) {
            if (!is_numeric($latRaw) || !is_numeric($lngRaw)) {
                throw new FarmStoreError(400, 'Enter a valid latitude and longitude.');
            }
            $lat = (float) $latRaw;
            $lng = (float) $lngRaw;
            if (!is_finite($lat) || !is_finite($lng) || abs($lat) > 90 || abs($lng) > 180) {
                throw new FarmStoreError(400, 'Enter a valid latitude and longitude.');
            }
        }
        if ($provider === 'open-meteo' && ($lat === null || $lng === null)) {
            throw new FarmStoreError(400, 'Open-Meteo needs a latitude and longitude.');
        }
        $enabledRaw = $body['enabled'] ?? false;
        $enabled = !in_array($enabledRaw, [false, 0, '0', 'false', 'off', '', null], true);
        $existing = $this->sensorSourceSettings();
        $saved = array_merge($existing, [
            'enabled' => $enabled,
            'provider' => $provider,
            'country' => $country,
            'limit' => $limit,
            'lat' => $lat,
            'lng' => $lng,
            'interval_minutes' => $interval,
        ]);
        unset($saved['due']);
        $this->metaSet('sensor_source:' . $this->farmId, (string) json_encode($saved, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $this->log('farm', $this->farmId, 'update', 'Changed sensor import settings.');
        return $this->sensorSourceSettings();
    }

    private function sensorFetchJson(string $url): array
    {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_USERAGENT => 'AgronomyTas sensor import',
                CURLOPT_FOLLOWLOCATION => true,
            ]);
            $raw = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $error = curl_error($ch);
            curl_close($ch);
            if ($raw === false) {
                throw new FarmStoreError(502, 'Could not reach the sensor source: ' . $error);
            }
            if ($status !== 200) {
                throw new FarmStoreError(502, 'The sensor source returned HTTP ' . $status . '.');
            }
        } else {
            $context = stream_context_create(['http' => [
                'timeout' => 15,
                'ignore_errors' => true,
                'header' => "User-Agent: AgronomyTas sensor import\r\n",
            ]]);
            $raw = @file_get_contents($url, false, $context);
            if ($raw === false) {
                throw new FarmStoreError(502, 'Could not reach the sensor source.');
            }
            $status = 0;
            foreach ($http_response_header ?? [] as $line) {
                if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $match)) {
                    $status = (int) $match[1];
                    break;
                }
            }
            if ($status !== 0 && $status !== 200) {
                throw new FarmStoreError(502, 'The sensor source returned HTTP ' . $status . '.');
            }
        }
        $data = json_decode((string) $raw, true);
        if (!is_array($data)) {
            throw new FarmStoreError(502, 'The sensor source returned invalid JSON.');
        }
        return $data;
    }

    private function ensureSourceSensor(string $deviceId, string $name, string $location, ?float $lat, ?float $lng, array $units): array
    {
        $stmt = $this->pdo->prepare("SELECT id FROM `{$this->sensors}` WHERE farm_id = ? AND device_id = ?");
        $stmt->execute([$this->farmId, $deviceId]);
        $id = $stmt->fetchColumn();
        if ($id !== false) {
            return $this->sensorById((int) $id);
        }
        $data = $this->sensorInput([
            'device_id' => $deviceId,
            'name' => $name,
            'sensor_type' => 'general',
            'location' => $location,
            'status' => 'active',
            'lat' => $lat,
            'lng' => $lng,
            'units' => $units,
            'notes' => 'Imported from an external sensor source.',
        ]);
        $newId = $this->insertSensorData($data);
        return $this->sensorById($newId);
    }

    /** Pull one live reading per device from the saved source, when enabled and due or forced. */
    public function importSensorSource(bool $force = false): array
    {
        $settings = $this->sensorSourceSettings();
        if (!$settings['enabled']) {
            return ['ok' => true, 'skipped' => true, 'created' => 0, 'duplicates' => 0, 'message' => 'Scheduled sensor import is off.'];
        }
        if (!$force && !$settings['due']) {
            return ['ok' => true, 'skipped' => true, 'created' => 0, 'duplicates' => 0, 'message' => 'The sensor import is not due yet.'];
        }
        $created = 0;
        $duplicates = 0;
        $errors = [];
        try {
            if ((string) $settings['provider'] === 'open-meteo') {
                $lat = (float) $settings['lat'];
                $lng = (float) $settings['lng'];
                $url = 'https://air-quality-api.open-meteo.com/v1/air-quality?latitude=' . rawurlencode((string) $lat)
                    . '&longitude=' . rawurlencode((string) $lng)
                    . '&current=pm10,pm2_5,carbon_monoxide,nitrogen_dioxide,ozone,sulphur_dioxide&timezone=UTC';
                $payload = $this->sensorFetchJson($url);
                $current = is_array($payload['current'] ?? null) ? $payload['current'] : [];
                $timeText = trim((string) ($current['time'] ?? ''));
                if ($timeText !== '' && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:Z|[+-]\d{2}:\d{2})?$/', $timeText)) {
                    try {
                        $timeText = (new DateTimeImmutable($timeText, new DateTimeZone('UTC')))
                            ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
                    } catch (Throwable) {
                        $timeText = '';
                    }
                } else {
                    $timeText = '';
                }
                if ($timeText !== '') {
                    $values = [];
                    foreach (['pm10', 'pm2_5', 'carbon_monoxide', 'nitrogen_dioxide', 'ozone', 'sulphur_dioxide'] as $metric) {
                        if (isset($current[$metric]) && is_numeric($current[$metric])) {
                            $values[$metric] = round((float) $current[$metric], 6);
                        }
                    }
                    if ($values !== []) {
                        $suffix = preg_replace('/[^A-Za-z0-9._:-]/', '_', number_format($lat, 4, '.', '') . '_' . number_format($lng, 4, '.', ''));
                        $deviceId = 'om-' . $suffix;
                        $sensor = $this->ensureSourceSensor(
                            $deviceId,
                            'Open-Meteo air quality',
                            'Open-Meteo ' . number_format($lat, 4, '.', '') . ',' . number_format($lng, 4, '.', ''),
                            $lat,
                            $lng,
                            ['pm10' => 'ug/m3', 'pm2_5' => 'ug/m3', 'carbon_monoxide' => 'ug/m3', 'nitrogen_dioxide' => 'ug/m3', 'ozone' => 'ug/m3', 'sulphur_dioxide' => 'ug/m3']
                        );
                        $result = $this->createSensorReadings(
                            ['sensor_id' => (int) $sensor['id'], 'recorded_at' => $timeText, 'values' => $values],
                            'om-' . sha1($deviceId . '|' . $timeText)
                        );
                        if (($result['duplicate'] ?? false) === true) {
                            $duplicates += 1;
                        } else {
                            $created += 1;
                        }
                    }
                }
            } else {
                $country = (string) $settings['country'];
                $items = $this->sensorFetchJson('https://data.sensor.community/airrohr/v1/filter/country=' . rawurlencode($country));
                $knownUnits = ['P0' => 'ug/m3', 'P1' => 'ug/m3', 'P2' => 'ug/m3', 'temperature' => 'C', 'humidity' => '%'];
                $handled = 0;
                $limit = max(1, (int) $settings['limit']);
                foreach ($items as $item) {
                    if ($handled >= $limit) {
                        break;
                    }
                    if (!is_array($item) || !is_array($item['sensor'] ?? null) || !is_array($item['sensordatavalues'] ?? null)) {
                        continue;
                    }
                    $sourceSensorId = (int) ($item['sensor']['id'] ?? 0);
                    $readingId = (int) ($item['id'] ?? 0);
                    if ($sourceSensorId <= 0 || $readingId <= 0) {
                        continue;
                    }
                    $timestamp = trim((string) ($item['timestamp'] ?? ''));
                    $time = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $timestamp, new DateTimeZone('UTC'));
                    if ($time === false || $time->format('Y-m-d H:i:s') !== $timestamp) {
                        continue;
                    }
                    $values = [];
                    foreach ($item['sensordatavalues'] as $entry) {
                        if (!is_array($entry)) {
                            continue;
                        }
                        $metric = trim((string) ($entry['value_type'] ?? ''));
                        $rawValue = $entry['value'] ?? null;
                        if (!preg_match('/^[A-Za-z][A-Za-z0-9_.-]{0,59}$/', $metric) || !is_numeric($rawValue)) {
                            continue;
                        }
                        $number = (float) $rawValue;
                        if (is_finite($number)) {
                            $values[$metric] = round($number, 6);
                        }
                    }
                    if ($values === []) {
                        continue;
                    }
                    $deviceId = 'sc-' . $sourceSensorId;
                    $location = is_array($item['location'] ?? null) ? $item['location'] : [];
                    $latRaw = $location['latitude'] ?? null;
                    $lngRaw = $location['longitude'] ?? null;
                    $lat = is_numeric($latRaw) && abs((float) $latRaw) <= 90 ? (float) $latRaw : null;
                    $lng = is_numeric($lngRaw) && abs((float) $lngRaw) <= 180 ? (float) $lngRaw : null;
                    try {
                        $sensor = $this->ensureSourceSensor(
                            $deviceId,
                            'Sensor.Community ' . $sourceSensorId,
                            'Sensor.Community ' . $country,
                            $lat,
                            $lng,
                            array_intersect_key($knownUnits, $values)
                        );
                        $result = $this->createSensorReadings(
                            ['sensor_id' => (int) $sensor['id'], 'recorded_at' => $time->format('Y-m-d\TH:i:s\Z'), 'values' => $values],
                            'sc-' . $sourceSensorId . '-' . $readingId
                        );
                        if (($result['duplicate'] ?? false) === true) {
                            $duplicates += 1;
                        } else {
                            $created += 1;
                        }
                        $handled += 1;
                    } catch (Throwable $error) {
                        $errors[] = $deviceId . ': ' . $error->getMessage();
                    }
                }
            }
        } catch (Throwable $error) {
            $errors[] = $error->getMessage();
        }
        if ($errors === [] && $created + $duplicates === 0) {
            $errors[] = 'The sensor source returned no usable readings.';
        }
        $ok = $errors === [];
        $message = $ok
            ? 'Imported ' . $created . ' new reading(s) and ' . $duplicates . ' duplicate(s).'
            : mb_substr(implode(' ', $errors), 0, 500);
        $settings['last_run_at'] = gmdate('Y-m-d H:i:s');
        $settings['last_status'] = $ok ? 'ok' : 'error';
        $settings['last_message'] = $message;
        $settings['last_created'] = $created;
        unset($settings['due']);
        $this->metaSet('sensor_source:' . $this->farmId, (string) json_encode($settings, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $this->log('farm', $this->farmId, 'update', 'Ran sensor source import: ' . $message . '.');
        return ['ok' => $ok, 'skipped' => false, 'created' => $created, 'duplicates' => $duplicates, 'errors' => $errors, 'message' => $message];
    }

}

final class FarmStoreError extends RuntimeException
{
    public function __construct(
        public readonly int $status,
        string $message,
        public readonly string $reason = '',
        public readonly array $details = [],
    ) {
        parent::__construct($message);
    }


}
