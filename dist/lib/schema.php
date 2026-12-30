<?php
declare(strict_types=1);

/*
 * Shared helpers for schema.sql.
 *
 * schema.sql uses {{database}} and {{prefix}} placeholders. These helpers fill
 * them in, split the file into statements, and describe a database so a check
 * can compare two setups.
 */

final class SchemaTools
{
    /** Every field, in table order. The key is the table name without a prefix. */
    public static function expectedFields(): array
    {
        return [
            'farms' => ['id', 'name', 'area_unit', 'distance_unit', 'timezone', 'label_mode', 'label_names_only', 'layer_labels', 'saved_views', 'movement_destinations', 'pic', 'abn', 'version', 'archived_at', 'created_at'],
            'meta' => ['name', 'value', 'updated_at'],
            'features' => [
                'id', 'farm_id', 'name', 'category', 'geometry_type', 'crop_type', 'planted_on',
                'harvest_on', 'fence_type', 'asset_type', 'irrigation_type', 'water_supply_type',
                'color', 'notes', 'points', 'gates', 'area_sqm', 'length_m', 'svg', 'version',
                'grazing_days', 'rest_days', 'rest_since', 'pasture_cover', 'cover_date',
                'garden_status', 'bed_type', 'bed_height_cm', 'bed_material', 'sun_exposure',
                'soil_type', 'soil_ph', 'mulch', 'enclosure_type', 'frost_protection',
                'deleted_at', 'created_at', 'updated_at',
            ],
            'livestock' => [
                'id', 'farm_id', 'eid', 'name', 'species', 'sex', 'dob', 'weight_kg', 'target_weight_kg', 'health',
                'health_notes', 'area_id', 'lat', 'lng', 'version', 'area_since', 'move_on',
                'status', 'status_date', 'status_note', 'dam_id', 'sire_id', 'tag_history',
                'deleted_at', 'created_at', 'updated_at',
            ],
            'records' => ['id', 'farm_id', 'feature_id', 'kind', 'record_date', 'note', 'yield_amount', 'yield_unit', 'product', 'rate', 'reentry_until', 'harvest_withhold_until', 'issue_type', 'severity', 'issue_status', 'lat', 'lng', 'chemical_id', 'chemical_qty', 'pest_name', 'pest_count', 'affected_pct', 'follow_up_on', 'follow_up_reminder_id', 'section_id', 'version', 'deleted_at', 'equipment_id', 'operator', 'hours_used', 'created_at'],
            'photos' => ['id', 'farm_id', 'entity_type', 'entity_id', 'caption', 'data_url', 'thumb_url', 'file_path', 'taken_at', 'lat', 'lng', 'version', 'deleted_at', 'created_at'],
            'history' => ['id', 'farm_id', 'entity_type', 'entity_id', 'action', 'summary', 'details', 'actor', 'target_type', 'target_id', 'batch_id', 'created_at'],
            'reminders' => ['id', 'farm_id', 'title', 'kind', 'due_on', 'repeat_days', 'note', 'entity_type', 'entity_id', 'done', 'assignee', 'done_by', 'done_at', 'proof_photo_id', 'version', 'deleted_at', 'created_at'],
            'animal_records' => ['id', 'farm_id', 'animal_id', 'kind', 'record_date', 'weight_kg', 'note', 'medicine', 'dose', 'withdrawal_until', 'meat_withdrawal_until', 'milk_withdrawal_until', 'version', 'deleted_at', 'created_at'],
            'client_ops' => ['id', 'farm_id', 'op_id', 'resource', 'result_status', 'result_body', 'created_at'],
            'auth_log' => ['id', 'farm_id', 'actor', 'action', 'detail', 'ip', 'created_at'],
            'share_links' => [
                'id', 'farm_id', 'label', 'view_name', 'expires_at', 'created_by', 'revoked_at',
                'layers', 'hide_notes', 'passcode_hash', 'open_count', 'first_used_at',
                'last_used_at', 'last_ip', 'created_at',
            ],
            'backup_snapshots' => ['id', 'farm_id', 'reason', 'created_by', 'payload', 'created_at'],
            'sessions' => [
                'id', 'session_key', 'username', 'name', 'ip', 'user_agent', 'auth_at', 'seen_at',
                'revoked_at', 'created_at',
            ],
            'presence' => ['farm_id', 'client_id', 'user_name', 'item_type', 'item_id', 'seen_at'],
            'treatment_rules' => ['id', 'farm_id', 'species', 'medicine', 'meat_days', 'milk_days', 'dose_days', 'note', 'version', 'created_at'],
            'animal_movements' => ['id', 'farm_id', 'animal_id', 'move_date', 'kind', 'from_area_id', 'to_area_id', 'note', 'waybill', 'truck', 'driver', 'created_at'],
            'chemicals' => ['id', 'farm_id', 'name', 'active_ingredient', 'batch', 'quantity', 'unit', 'low_level', 'expiry_on', 'default_rate', 'reentry_days', 'withhold_days', 'note', 'version', 'created_at'],
            'feed_stock' => ['id', 'farm_id', 'name', 'feed_type', 'batch', 'quantity', 'unit', 'low_level', 'expiry_on', 'note', 'version', 'created_at'],
            'rainfall' => ['id', 'farm_id', 'rain_date', 'amount_mm', 'area_id', 'note', 'version', 'created_at'],
            'garden_plantings' => ['id', 'farm_id', 'feature_id', 'crop_type', 'variety', 'quantity', 'planted_on', 'expected_harvest_on', 'harvested_on', 'status', 'spacing_cm', 'harvest_interval_days', 'notes', 'version', 'created_at', 'updated_at'],
            'garden_harvests' => ['id', 'farm_id', 'planting_id', 'feature_id', 'harvested_on', 'quantity', 'weight_kg', 'notes', 'version', 'created_at', 'updated_at'],
            'irrigation_zones' => ['id', 'farm_id', 'name', 'feature_id', 'water_asset_id', 'irrigation_type', 'emitter_rate_lph', 'run_minutes', 'interval_days', 'start_time', 'active', 'last_run_on', 'notes', 'version', 'created_at', 'updated_at'],
            'plant_types' => ['id', 'farm_id', 'name', 'sub_species', 'group_name', 'growing_season', 'regions', 'soil_types', 'soil_ph_min', 'soil_ph_max', 'water_needs', 'sun_needs', 'spacing_cm', 'row_spacing_cm', 'days_to_harvest', 'companions', 'avoid_plants', 'notes', 'image_url', 'mature_height_m', 'years_to_fruit', 'years_to_maturity', 'lifespan_years', 'cut_and_come_again', 'harvest_interval_days', 'version', 'created_at', 'updated_at'],
            'plant_groups' => ['id', 'farm_id', 'name', 'builtin_key', 'version', 'created_at', 'updated_at'],
            'plant_type_changes' => ['id', 'farm_id', 'plant_id', 'action', 'plant_name', 'payload', 'base_version', 'submitted_by', 'submitted_at'],
            'api_tokens' => ['id', 'farm_id', 'label', 'token_hash', 'created_by', 'scope', 'expires_at', 'last_used_at', 'last_used_ip', 'revoked_at', 'created_at'],
            'webhooks' => ['id', 'farm_id', 'label', 'url', 'secret', 'secret_rotated_at', 'active', 'last_status', 'last_called_at', 'created_at'],
            'notification_deliveries' => ['id', 'farm_id', 'channel', 'status', 'error', 'item_count', 'created_at'],
            'users' => ['id', 'username', 'name', 'email', 'password_hash', 'role', 'farms', 'active', 'two_factor', 'can_manage_plants', 'theme', 'webhook_url', 'notify', 'last_login_at', 'created_at', 'updated_at'],
            'password_resets' => ['id', 'user_id', 'token_hash', 'expires_at', 'used_at', 'created_at'],
            'feature_flags' => ['key', 'label', 'description', 'enabled', 'updated_at'],
            'area_sections' => ['id', 'farm_id', 'feature_id', 'name', 'section_type', 'severity', 'lat', 'lng', 'width_m', 'height_m', 'rotation_deg', 'notes', 'next_check_on', 'last_checked_on', 'version', 'created_at', 'updated_at'],
            'area_section_history' => ['id', 'farm_id', 'section_id', 'feature_id', 'action', 'name', 'section_type', 'severity', 'width_m', 'height_m', 'notes', 'created_at'],
            'soil_tests' => ['id', 'farm_id', 'feature_id', 'section_id', 'lat', 'lng', 'lab_name', 'sample_ref', 'sampled_on', 'received_on', 'next_due_on', 'notes', 'version', 'created_at', 'updated_at'],
            'soil_test_depths' => ['id', 'farm_id', 'test_id', 'depth_from_cm', 'depth_to_cm', 'ph', 'organic_carbon_pct', 'nitrogen', 'phosphorus', 'potassium', 'sulfur', 'calcium', 'magnesium', 'lime_requirement_t_ha', 'note', 'sort_order', 'created_at'],
            'soil_applications' => ['id', 'farm_id', 'feature_id', 'section_id', 'applied_on', 'kind', 'product', 'quantity', 'unit', 'n_pct', 'p_pct', 'k_pct', 's_pct', 'lime_equivalent_pct', 'notes', 'version', 'created_at', 'updated_at'],
            'equipment' => ['id', 'farm_id', 'name', 'equipment_type', 'brand', 'model', 'serial_number', 'registration', 'year', 'status', 'ownership', 'meter_type', 'meter_reading', 'fuel_type', 'tank_capacity', 'service_interval_hours', 'service_interval_days', 'last_service_hours', 'last_service_on', 'next_service_hours', 'next_service_on', 'purchase_on', 'purchase_price', 'warranty_until', 'insurance_policy', 'insurance_until', 'registration_until', 'assigned_area_id', 'lat', 'lng', 'width_m', 'height_m', 'rotation_deg', 'notes', 'version', 'created_at', 'updated_at'],
            'equipment_service' => ['id', 'farm_id', 'equipment_id', 'service_on', 'service_type', 'meter_reading', 'description', 'parts_cost', 'labour_cost', 'mechanic', 'next_due_hours', 'next_due_on', 'notes', 'created_at'],
            'equipment_history' => ['id', 'farm_id', 'equipment_id', 'event_on', 'action', 'status', 'meter_reading', 'notes', 'created_at'],
            'fuel_stock' => ['id', 'farm_id', 'name', 'fuel_type', 'quantity', 'unit', 'capacity', 'low_level', 'supplier', 'last_delivery_on', 'unit_price', 'notes', 'version', 'created_at', 'updated_at'],
            'fuel_records' => ['id', 'farm_id', 'fuel_stock_id', 'equipment_id', 'record_type', 'occurred_on', 'quantity', 'unit', 'unit_price', 'total_cost', 'meter_reading', 'feature_id', 'reference', 'notes', 'created_at'],
            'sensors' => ['id', 'farm_id', 'device_id', 'name', 'sensor_type', 'feature_id', 'location', 'status', 'units_json', 'lat', 'lng', 'stale_after_minutes', 'calibration_json', 'notes', 'last_seen_at', 'version', 'created_at', 'updated_at'],
            'sensor_readings' => ['id', 'farm_id', 'sensor_id', 'recorded_at', 'values_json', 'battery_pct', 'signal', 'created_at'],
            'sensor_thresholds' => ['id', 'farm_id', 'sensor_id', 'metric', 'low_limit', 'high_limit', 'enabled', 'version', 'created_at', 'updated_at'],
            'sensor_alerts' => ['id', 'farm_id', 'sensor_id', 'metric', 'reading_id', 'level', 'value', 'threshold_value', 'status', 'message', 'triggered_at', 'resolved_at', 'acknowledged_at', 'acknowledged_by', 'snoozed_until', 'note', 'created_at'],
            'sensor_batches' => ['id', 'farm_id', 'idempotency_key', 'result_json', 'created_at'],
        ];
    }

    public static function expectedTables(string $prefix): array
    {
        return array_map(static fn (string $suffix): string => $prefix . $suffix, array_keys(self::expectedFields()));
    }

    /** The foreign keys with the rule for a deleted parent row. */
    public static function expectedForeignKeys(string $prefix): array
    {
        $keys = [
            $prefix . 'livestock|' . $prefix . 'livestock_area_fk|area_id|' . $prefix . 'features|id|SET NULL',
            $prefix . 'records|' . $prefix . 'records_feature_fk|feature_id|' . $prefix . 'features|id|CASCADE',
            $prefix . 'animal_records|' . $prefix . 'animal_records_animal_fk|animal_id|' . $prefix . 'livestock|id|CASCADE',
        ];
        sort($keys);
        return $keys;
    }

    /** Fill the database name and the table prefix into schema.sql. */
    public static function render(string $template, string $database, string $prefix): string
    {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $database)) {
            throw new InvalidArgumentException('The database name may only contain letters, numbers and underscores.');
        }
        if (!preg_match('/^[A-Za-z0-9_]*$/', $prefix)) {
            throw new InvalidArgumentException('The table prefix may only contain letters, numbers and underscores.');
        }
        return str_replace(['{{database}}', '{{prefix}}'], [$database, $prefix], $template);
    }

    /** Split a SQL file into single statements. Line comments are dropped. */
    public static function statements(string $sql): array
    {
        $lines = array_filter(
            preg_split('/\n/', $sql) ?: [],
            static fn (string $line): bool => !str_starts_with(trim($line), '--'),
        );
        return array_values(array_filter(
            array_map('trim', explode(';', implode("\n", $lines))),
            static fn (string $statement): bool => $statement !== '',
        ));
    }

    /** Read every table, field, index and foreign key from one database. */
    public static function snapshot(PDO $db, string $schema, array $tables): array
    {
        $snapshot = ['tables' => [], 'columns' => [], 'indexes' => [], 'foreign_keys' => [], 'options' => []];

        $stmt = $db->prepare(
            'SELECT TABLE_NAME FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME'
        );
        $stmt->execute([$schema]);
        $snapshot['tables'] = $stmt->fetchAll(PDO::FETCH_COLUMN);

        $columnQuery = $db->prepare(
            'SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, COLUMN_KEY, EXTRA
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?
             ORDER BY ORDINAL_POSITION'
        );
        $indexQuery = $db->prepare(
            'SELECT INDEX_NAME, SEQ_IN_INDEX, COLUMN_NAME, NON_UNIQUE
             FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?
             ORDER BY INDEX_NAME, SEQ_IN_INDEX'
        );
        $optionQuery = $db->prepare(
            'SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?'
        );

        foreach ($tables as $table) {
            $columnQuery->execute([$schema, $table]);
            $snapshot['columns'][$table] = self::rows($columnQuery->fetchAll(PDO::FETCH_NUM));

            $indexQuery->execute([$schema, $table]);
            $snapshot['indexes'][$table] = self::rows($indexQuery->fetchAll(PDO::FETCH_NUM));

            $optionQuery->execute([$schema, $table]);
            $snapshot['options'][$table] = $optionQuery->fetch(PDO::FETCH_NUM) ?: [];
        }

        $fk = $db->prepare(
            'SELECT k.TABLE_NAME, k.CONSTRAINT_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_NAME,
                    k.REFERENCED_COLUMN_NAME, r.DELETE_RULE
             FROM information_schema.KEY_COLUMN_USAGE k
             JOIN information_schema.REFERENTIAL_CONSTRAINTS r
               ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
             WHERE k.TABLE_SCHEMA = ? AND k.REFERENCED_TABLE_NAME IS NOT NULL
             ORDER BY k.TABLE_NAME, k.CONSTRAINT_NAME'
        );
        $fk->execute([$schema]);
        $snapshot['foreign_keys'] = self::rows($fk->fetchAll(PDO::FETCH_NUM));
        sort($snapshot['foreign_keys']);

        return $snapshot;
    }

    /** Name the first table and row that differ between two snapshots. */
    public static function firstDifference(array $left, array $right): string
    {
        foreach ($left as $key => $rows) {
            if (!array_key_exists($key, $right)) {
                return "{$key}: only on the left";
            }
            $total = max(count($rows), count($right[$key]));
            for ($index = 0; $index < $total; $index += 1) {
                $mine = $rows[$index] ?? null;
                $theirs = $right[$key][$index] ?? null;
                if ($mine === $theirs) {
                    continue;
                }
                return $key . ' item ' . ($index + 1) . ': left '
                    . json_encode($mine, JSON_UNESCAPED_SLASHES) . ' / right '
                    . json_encode($theirs, JSON_UNESCAPED_SLASHES);
            }
        }
        foreach ($right as $key => $rows) {
            if (!array_key_exists($key, $left)) {
                return "{$key}: only on the right";
            }
        }
        return '';
    }

    /** Turn a list of queried rows into a list of "field|field" strings. */
    private static function rows(array $rows): array
    {
        return array_map(
            static fn (array $row): string => implode('|', array_map(
                static fn ($value): string => $value === null ? 'NULL' : (string) $value,
                $row,
            )),
            $rows,
        );
    }
}
