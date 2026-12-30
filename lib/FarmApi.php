<?php
declare(strict_types=1);

require_once __DIR__ . '/FarmStore.php';
require_once __DIR__ . '/FarmAccess.php';

final class FarmApi
{
    private const FEATURE_RESOURCES = [
        'weather' => 'weather',
        'weather-settings' => 'weather',
        'weather-test' => 'weather',
        'weather-location-search' => 'weather',
        'share' => 'sharing',
        'calendar' => 'sharing',
        'backup' => 'backup',
        'medicine-report' => 'reports',
        'harvest-report' => 'reports',
        'rain-report' => 'reports',
        'issue-report' => 'reports',
        'equipment-report' => 'reports',
        'export' => 'reports',
        'import' => 'reports',
        'geojson' => 'reports',
        'geojson-undo' => 'reports',
        'api-tokens' => 'api_tokens',
        'webhooks' => 'webhooks',
        'notifications' => 'notifications',
    ];

    private string $opId = '';
    private string $opResource = '';
    private readonly FarmAccess $access;
    private ?array $user = null;
    private ?array $bodyCache = null;
    private string $requestMethod = 'GET';
    private string $requestResource = '';
    private bool $revisionBumped = false;
    private bool $shareMode = false;
    private bool $apiTokenMode = false;
    private int $shareLinkId = 0;
    private ?array $featureMapCache = null;

    public function __construct(private readonly FarmStore $store, ?FarmAccess $access = null)
    {
        $this->access = $access ?? new FarmAccess([]);
    }

    public function handle(): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');

        try {
            $this->access->start();
            $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
            $resource = (string) ($_GET['resource'] ?? '');
            $this->requestMethod = $method;
            $this->requestResource = $resource;
            $id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
            $mode = $this->access->mode();
            $nonOpen = $mode !== 'open';
            $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
            $shareTokenRaw = trim((string) ($_GET['share'] ?? ''));
            $shareFarmId = 0;

            if ($resource === 'calendar' && $method === 'GET' && isset($_GET['token'])) {
                $this->handleCalendarFeed((string) $_GET['token']);
                return;
            }

            $apiTokenRaw = trim((string) ($_SERVER['HTTP_X_FARM_API_TOKEN'] ?? ''));
            if ($apiTokenRaw === '') {
                $authHeader = trim((string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''));
                if (preg_match('/^Bearer\s+(.+)$/i', $authHeader, $match)) {
                    $apiTokenRaw = trim($match[1]);
                }
            }
            if ($apiTokenRaw !== '') {
                $tokenInfo = $this->store->authenticateApiToken($apiTokenRaw);
                if ($tokenInfo === null) {
                    $this->fail(401, 'That API token is not valid, has expired or has been revoked.', 'invalid_token');
                }
                $scope = (string) ($tokenInfo['scope'] ?? 'read');
                if ($method !== 'GET' && $method !== 'HEAD' && $scope !== 'write') {
                    $this->fail(403, 'This API token is read-only.', 'forbidden_role');
                }
                $tokenResources = [
                    'features', 'livestock', 'records', 'animal-records', 'reminders', 'photos',
                    'rainfall', 'animal-movements', 'treatment-rules', 'chemicals', 'feed-stock', 'equipment', 'equipment-service', 'equipment-history', 'fuel-stock', 'fuel-records', 'equipment-meter',
                    'garden-plantings', 'garden-harvests', 'irrigation-zones', 'plant-types', 'plant-groups',
                    'area-sections', 'soil-tests', 'soil-applications',
                    'sensors', 'sensor-readings', 'sensor-thresholds', 'sensor-alerts',
                ];
                if ($method === 'GET' || $method === 'HEAD') {
                    $tokenResources[] = 'farms';
                    $tokenResources[] = 'weather';
                    $tokenResources[] = 'medicine-report';
                    $tokenResources[] = 'harvest-report';
                    $tokenResources[] = 'rain-report';
                    $tokenResources[] = 'issue-report';
                    $tokenResources[] = 'equipment-report';
                    $tokenResources[] = 'equipment-alerts';
                    $tokenResources[] = 'soil-summary';
                }
                if (!in_array($resource, $tokenResources, true)) {
                    $this->fail(403, 'This API token cannot use that resource.', 'forbidden_role');
                }
                $this->apiTokenMode = true;
                $shareFarmId = (int) $tokenInfo['farm_id'];
                $this->user = [
                    'username' => 'api-token-' . $tokenInfo['id'],
                    'name' => 'API token ' . $tokenInfo['label'],
                    'role' => $scope === 'write' ? 'editor' : 'viewer',
                    'farms' => [$shareFarmId],
                    'can_manage_plants' => $scope === 'write',
                ];
            }

            if (!$this->apiTokenMode && $resource === 'auth') {
                if ($nonOpen && $method !== 'GET' && !$this->hasCsrf()) {
                    $this->auditAccess('', 'csrf_failed', 'auth ' . $method, 0, $ip);
                    $this->fail(403, 'Send requests from AgronomyTas.', 'csrf_failed');
                }
                if ($nonOpen && $method === 'DELETE' && !$this->hasCsrfToken()) {
                    $this->auditAccess('', 'csrf_failed', 'auth ' . $method, 0, $ip);
                    $this->fail(403, 'Send requests from AgronomyTas.', 'csrf_failed');
                }
                $this->handleAuth($method);
                return;
            }

            if (!$this->apiTokenMode && !$nonOpen && !in_array($method, ['GET', 'HEAD'], true)) {
                $this->fail(401, 'Sign in is required to change farm data.', 'auth_required');
            }

            if (!$this->apiTokenMode && $nonOpen) {
                $user = $this->access->user();
                if (!$user && $shareTokenRaw !== '' && $method !== 'GET' && $method !== 'HEAD') {
                    if ($this->shareTokenInfo($shareTokenRaw) !== null) {
                        $this->fail(403, 'This link is read-only.', 'share_read_only');
                    }
                    $this->fail(403, 'This share link is not valid or has ended.', 'share_invalid');
                }
                if ($method !== 'GET' && $method !== 'HEAD' && !$this->hasCsrf()) {
                    $this->auditAccess($user['username'] ?? '', 'csrf_failed', $resource . ' ' . $method, 0, $ip);
                    $this->fail(403, 'Send requests from AgronomyTas.', 'csrf_failed');
                }
                if ($user) {
                    $this->checkAndTouchSession($user, $ip);
                    $this->user = $user;
                    if ($method !== 'GET' && $method !== 'HEAD' && !$this->hasCsrfToken()) {
                        $this->auditAccess($user['username'] ?? '', 'csrf_failed', $resource . ' ' . $method, 0, $ip);
                        $this->fail(403, 'Send requests from AgronomyTas.', 'csrf_failed');
                    }
                    header('X-Farm-User-Role: ' . $user['role']);
                    header('X-Farm-User-Name: ' . rawurlencode($user['name']));
                    header('X-Farm-User-Theme: ' . FarmAccounts::normalizeTheme($user['theme'] ?? 'light'));
                    header('X-Farm-User-Plants: ' . ($this->access->can('plants', $user) ? '1' : '0'));
                    header('X-Farm-CSRF: ' . $this->access->csrfToken());
                    $this->sendFeatureHeader();
                    $display = $user['name'] !== '' ? $user['name'] : $user['username'];
                    $this->store->setActor($display);
                    if ($user['role'] === 'demo' && in_array($resource, ['sessions', 'auth-log', 'api-tokens', 'webhooks'], true)) {
                        $this->auditAccess($user['username'], 'forbidden_role', 'demo ' . $resource, $this->store->farmId(), $ip);
                        $this->fail(403, 'The demo account cannot open account data.', 'forbidden_role');
                    }
                    if ($resource !== 'sessions') {
                        $actionBody = $method === 'POST' && $resource === 'animal-records' ? $this->body() : [];
                        $this->requireAction($this->actionFor($method, $resource, $actionBody));
                    }
                    if ($method === 'POST' && $resource === 'farms' && !FarmAccess::allFarms($user)) {
                        $this->auditAccess($user['username'], 'forbidden_farm', 'POST farms', 0, $ip);
                        $this->fail(403, 'You cannot create a farm.', 'forbidden_farm');
                    }
                } elseif (!$this->apiTokenMode && $shareTokenRaw !== '' && ($method === 'GET' || $method === 'HEAD')) {
                    $shareInfo = $this->shareTokenInfo($shareTokenRaw);
                    if ($shareInfo === null) {
                        $this->fail(403, 'This share link is not valid or has ended.', 'share_invalid');
                    }
                    $shareFarmId = $this->enterShareLink($shareInfo);
                } else {
                    if ($this->access->expiredReason() !== '') {
                        $this->auditAccess('', 'session_expired', $this->access->expiredReason(), 0, $ip);
                    }
                    $this->fail(401, 'Sign in is required.', 'auth_required');
                }
            } elseif (!$this->apiTokenMode && $shareTokenRaw !== '') {
                $shareInfo = $this->shareTokenInfo($shareTokenRaw);
                if ($shareInfo === null) {
                    $this->fail(403, 'This share link is not valid or has ended.', 'share_invalid');
                }
                if ($method !== 'GET' && $method !== 'HEAD') {
                    $this->fail(403, 'This link is read-only.', 'share_read_only');
                }
                $shareFarmId = $this->enterShareLink($shareInfo);
            }

            if ($this->shareMode && in_array($resource, [
                'auth-log', 'share', 'history', 'history-actors', 'backup', 'export', 'import',
                'geojson', 'geojson-undo', 'trash', 'sessions', 'calendar',
                'api-tokens', 'webhooks', 'notifications', 'chemicals', 'feed-stock', 'equipment', 'equipment-service', 'equipment-history', 'fuel-stock', 'fuel-records', 'equipment-meter', 'equipment-report', 'equipment-alerts', 'sensors', 'sensor-readings', 'sensor-thresholds', 'sensor-alerts', 'soil-tests', 'soil-applications', 'soil-summary', 'medicine-report', 'harvest-report', 'rain-report', 'issue-report',
                'weather', 'weather-settings', 'weather-test', 'weather-location-search',
            ], true)) {
                $this->fail(403, 'This link is read-only.', 'forbidden_role');
            }

            if ($this->access->mode() === 'open') {
                $this->sendOpenReadOnlyHeaders();
            }
            $this->enforceFeature($resource);

            $farm = isset($_GET['farm']) ? (int) $_GET['farm'] : 0;
            if ($shareFarmId > 0) {
                if ($farm > 0 && $farm !== $shareFarmId) {
                    $this->fail(403, 'You cannot open that farm.', 'forbidden_farm');
                }
                $this->store->setFarm($shareFarmId);
            } elseif ($resource === 'farms') {
                if ($nonOpen && $method === 'PATCH') {
                    $farmId = isset($_GET['id']) ? (int) $_GET['id'] : 0;
                    if ($farmId <= 0 || !FarmAccess::allowsFarm($this->user ?? [], $farmId)) {
                        $this->auditAccess($this->user['username'] ?? '', 'forbidden_farm', 'PATCH farm ' . $farmId, 0, $ip);
                        $this->fail(403, 'You cannot open that farm.', 'forbidden_farm');
                    }
                }
                if (!$nonOpen && $farm > 0) {
                    $this->store->setFarm($farm);
                }
            } elseif ($farm > 0) {
                if ($nonOpen && !FarmAccess::allowsFarm($this->user ?? [], $farm)) {
                    $this->auditAccess($this->user['username'] ?? '', 'forbidden_farm', 'farm ' . $farm, 0, $ip);
                    $this->fail(403, 'You cannot open that farm.', 'forbidden_farm');
                }
                $this->store->setFarm($farm);
            } elseif ($nonOpen) {
                $current = $this->store->farmId();
                if (!FarmAccess::allowsFarm($this->user ?? [], $current)) {
                    $allowed = null;
                    foreach ($this->store->farms() as $farmRow) {
                        if (FarmAccess::allowsFarm($this->user ?? [], (int) $farmRow['id'])) {
                            $allowed = (int) $farmRow['id'];
                            break;
                        }
                    }
                    if ($allowed === null) {
                        $this->auditAccess($this->user['username'] ?? '', 'forbidden_farm', 'no allowed farm', 0, $ip);
                        $this->fail(403, 'You cannot open that farm.', 'forbidden_farm');
                    }
                    $this->store->setFarm($allowed);
                }
            }

            if ($this->shareMode && $method === 'GET' && $resource === 'features' && $this->shareLinkId > 0) {
                $this->store->recordShareAccess($this->shareLinkId, $ip);
            }

            // A queued change sends its operation id again after a dropped reply.
            // Return the first result instead of applying the change twice.
            if ($method !== 'GET' && $method !== 'HEAD') {
                $this->opId = trim((string) ($_SERVER['HTTP_X_FARM_OP'] ?? ''));
                if ($this->opId !== '' && !preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $this->opId)) {
                    $this->fail(400, 'The operation id is not valid.');
                }
                if ($this->opId !== '') {
                    $this->opResource = $resource;
                    $cached = $this->store->clientOp($this->opId);
                    if ($cached !== null) {
                        $this->respondCached($cached);
                    }
                }
                $batchId = trim((string) ($_SERVER['HTTP_X_FARM_BATCH'] ?? ''));
                if ($batchId !== '' && preg_match('/^[A-Za-z0-9_.:-]{1,40}$/', $batchId)) {
                    $this->store->beginHistoryBatch($batchId);
                }
            }

            switch ($resource) {
                case 'features':
                    $this->handleFeatures($method, $id);
                    return;

                case 'area-sections':
                    $this->handleAreaSections($method, $id);
                    return;

                case 'soil-tests':
                    $this->handleSoilTests($method, $id);
                    return;

                case 'soil-applications':
                    $this->handleSoilApplications($method, $id);
                    return;

                case 'soil-summary':
                    $this->handleSoilSummary($method);
                    return;

                case 'shape-batch':
                    $this->handleShapeBatch($method);
                    return;

                case 'divide':
                    $this->handleDivide($method);
                    return;

                case 'merge':
                    $this->handleMerge($method);
                    return;

                case 'livestock':
                    $this->handleLivestock($method, $id);
                    return;

                case 'farms':
                    $this->handleFarms($method);
                    return;

                case 'share':
                    $this->handleShare($method, $id);
                    return;

                case 'auth-log':
                    $this->handleAuthLog($method);
                    return;

                case 'changes':
                    $this->handleChanges($method);
                    return;

                case 'sessions':
                    $this->handleSessions($method, $id);
                    return;

                case 'calendar':
                    $this->handleCalendar($method);
                    return;

                case 'storage':
                    $this->handleStorage($method);
                    return;

                case 'trash':
                    $this->handleTrash($method, $id);
                    return;

                case 'history':
                    $this->handleHistory($method, $id);
                    return;

                case 'history-actors':
                    $this->handleHistoryActors($method);
                    return;

                case 'reminders':
                    $this->handleReminders($method, $id);
                    return;

                case 'animal-records':
                    $this->handleAnimalRecords($method, $id);
                    return;

                case 'records':
                    $this->handleRecords($method, $id);
                    return;

                case 'photos':
                    $this->handlePhotos($method, $id);
                    return;

                case 'export':
                    $this->handleExport($method);
                    return;

                case 'import':
                    $this->handleImport($method);
                    return;

                case 'geojson':
                    $this->handleGeoJson($method);
                    return;

                case 'geojson-undo':
                    $this->handleGeoJsonUndo($method);
                    return;

                case 'backup':
                    $this->handleBackup($method);
                    return;

                case 'treatment-rules':
                    $this->handleTreatmentRules($method, $id);
                    return;

                case 'chemicals':
                    $this->handleChemicals($method, $id);
                    return;

                case 'feed-stock':
                    $this->handleFeedStock($method, $id);
                    return;

                case 'equipment':
                    $this->handleEquipment($method, $id);
                    return;

                case 'equipment-service':
                    $this->handleEquipmentService($method, $id);
                    return;

                case 'equipment-history':
                    $this->handleEquipmentHistory($method, $id);
                    return;

                case 'fuel-stock':
                    $this->handleFuelStock($method, $id);
                    return;

                case 'fuel-records':
                    $this->handleFuelRecords($method, $id);
                    return;

                case 'equipment-meter':
                    $this->handleEquipmentMeter($method, $id);
                    return;

                case 'equipment-alerts':
                    $this->handleEquipmentAlerts($method);
                    return;

                case 'equipment-report':
                    $this->handleEquipmentReport($method);
                    return;

                case 'sensors':
                    $this->handleSensors($method, $id);
                    return;

                case 'sensor-readings':
                    $this->handleSensorReadings($method, $id);
                    return;

                case 'sensor-thresholds':
                    $this->handleSensorThresholds($method, $id);
                    return;

                case 'sensor-alerts':
                    $this->handleSensorAlerts($method, $id);
                    return;

                case 'animal-movements':
                    $this->handleAnimalMovements($method, $id);
                    return;

                case 'rainfall':
                    $this->handleRainfall($method, $id);
                    return;

                case 'garden-plantings':
                    $this->handleGardenPlantings($method, $id);
                    return;

                case 'garden-harvests':
                    $this->handleGardenHarvests($method, $id);
                    return;

                case 'irrigation-zones':
                    $this->handleIrrigationZones($method, $id);
                    return;

                case 'plant-types':
                    $this->handlePlantTypes($method, $id);
                    return;

                case 'plant-groups':
                    $this->handlePlantGroups($method, $id);
                    return;

                case 'plant-type-changes':
                    $this->handlePlantTypeChanges($method, $id);
                    return;

                case 'edit-locks':
                    $this->handleEditLocks($method, $id);
                    return;

                case 'api-tokens':
                    $this->handleApiTokens($method, $id);
                    return;

                case 'webhooks':
                    $this->handleWebhooks($method, $id);
                    return;

                case 'notifications':
                    $this->handleNotifications($method);
                    return;

                case 'medicine-report':
                    $this->handleMedicineReport($method);
                    return;

                case 'harvest-report':
                    $this->handleHarvestReport($method);
                    return;

                case 'rain-report':
                    $this->handleRainReport($method);
                    return;

                case 'issue-report':
                    $this->handleIssueReport($method);
                    return;

                case 'weather':
                    $this->handleWeather($method);
                    return;

                case 'weather-settings':
                    $this->handleWeatherSettings($method);
                    return;

                case 'weather-test':
                    $this->handleWeatherTest($method);
                    return;

                case 'weather-location-search':
                    $this->handleWeatherLocationSearch($method);
                    return;
            }

            $this->fail(404, 'Unknown API route.');
        } catch (FarmStoreError $error) {
            if ($error->status === 429 && isset($error->details['retry_after'])) {
                header('Retry-After: ' . (int) $error->details['retry_after']);
            }
            $this->fail($error->status, $error->getMessage(), $error->reason, $error->details);
        } catch (PDOException $error) {
            if (str_contains($error->getMessage(), 'eid_unique') || str_contains($error->getMessage(), 'Duplicate entry')) {
                $this->fail(409, 'That eID is already registered.', 'duplicate_eid');
            }
            error_log((string) $error);
            $this->fail(500, 'The database could not complete that request.');
        } catch (Throwable $error) {
            error_log((string) $error);
            $this->fail(500, 'The server could not complete that request.');
        }
    }

    private function hasCsrf(): bool
    {
        return ($_SERVER['HTTP_X_FARM_REQUEST'] ?? '') === '1';
    }

    private function hasCsrfToken(): bool
    {
        $token = trim((string) ($_SERVER['HTTP_X_FARM_CSRF'] ?? ''));
        return $token !== '' && $this->access->csrfMatches($token);
    }

    private function clientIp(): string
    {
        return (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    }

    private function auditAccess(string $actor, string $action, string $detail = '', int $farmId = 0, string $ip = ''): void
    {
        try {
            $this->store->audit($actor, $action, $detail, $farmId, $ip);
        } catch (Throwable) {
            /* audit must not hide the real reply */
        }
    }

    private function shareSecret(): string
    {
        $secret = $this->access->shareSecret();
        return $secret !== '' ? $secret : $this->store->ensureShareSecret();
    }

    /** The farm and link behind a valid share token, or null when it has ended. */
    private function shareTokenInfo(string $token): ?array
    {
        $decoded = FarmAccess::decodeShareToken($token, $this->shareSecret());
        if (!$decoded || ($decoded['kind'] ?? 'share') !== 'share') {
            return null;
        }
        $farmId = (int) $decoded['farm_id'];
        if ($decoded['version'] !== $this->store->shareVersion($farmId)) {
            return null;
        }
        $linkId = (int) ($decoded['link_id'] ?? 0);
        $link = null;
        if ($linkId > 0) {
            $link = $this->store->shareLinkForToken($linkId, $farmId, (int) $decoded['expires_at']);
            if ($link === null) {
                return null;
            }
        }
        return ['farm_id' => $farmId, 'link_id' => $linkId, 'link' => $link];
    }

    /** Apply a valid share token and return its farm id. */
    private function enterShareLink(array $info): int
    {
        $farmId = (int) $info['farm_id'];
        $this->applyShareScope($info['link']);
        $this->shareMode = true;
        $this->shareLinkId = (int) $info['link_id'];
        $this->user = ['username' => 'share', 'name' => 'Read-only link', 'role' => 'viewer', 'farms' => [$farmId]];
        $this->store->setActor('Read-only link');
        return $farmId;
    }

    /** Apply the link passcode check and data scope, or stop the request. */
    private function applyShareScope(?array $link): void
    {
        if ($link === null) {
            $this->store->setShareScope(null, false);
            return;
        }
        $passcodeHash = trim((string) ($link['passcode_hash'] ?? ''));
        if ($passcodeHash !== '') {
            $linkId = (int) ($link['id'] ?? 0);
            $farmId = (int) ($link['farm_id'] ?? 0);
            $ip = $this->clientIp();
            $lock = $linkId > 0 ? $this->store->sharePasscodeLockSeconds($linkId, $ip) : 0;
            if ($lock > 0) {
                header('Retry-After: ' . $lock);
                $this->auditAccess('share link ' . $linkId, 'share_passcode_locked', 'Link #' . $linkId . ' locked for ' . $lock . ' seconds', $farmId, $ip);
                $this->fail(429, 'Too many passcode tries. Try again in ' . $lock . ' seconds.', 'share_passcode_locked', ['retry_after' => $lock]);
            }
            $passcode = (string) ($_SERVER['HTTP_X_FARM_SHARE_PASSCODE'] ?? '');
            if ($passcode === '') {
                $this->fail(403, 'This link needs a passcode.', 'share_passcode_required');
            }
            if (!$this->store->checkSharePasscode($link, $passcode)) {
                if ($linkId > 0) {
                    $this->store->recordSharePasscodeFailure($linkId, $ip);
                    $this->auditAccess('share link ' . $linkId, 'share_passcode_invalid', 'Wrong passcode for link #' . $linkId, $farmId, $ip);
                }
                $this->fail(403, 'That passcode is not right.', 'share_passcode_invalid');
            }
            if ($linkId > 0) {
                $this->store->clearSharePasscodeFailures($linkId, $ip);
            }
        }
        $rawLayers = array_values(array_filter(
            array_map('trim', explode(',', (string) ($link['layers'] ?? ''))),
            static fn (string $value): bool => $value !== '',
        ));
        $this->store->setShareScope(
            FarmStore::validShareLayers($rawLayers),
            (bool) ($link['hide_notes'] ?? false),
        );
    }

    /** Stop a session that was signed out from another device, else register a touch. */
    private function checkAndTouchSession(array $user, string $ip): void
    {
        $key = $this->access->sessionKey();
        if ($key === '') {
            return;
        }
        if ($this->store->sessionRevoked($key)) {
            $username = (string) ($user['username'] ?? '');
            $this->access->logout();
            $this->auditAccess($username, 'session_revoked', 'Session signed out from another device', 0, $ip);
            $this->fail(401, 'Your session was signed out from another device. Sign in again.', 'session_revoked');
        }
        $display = ($user['name'] ?? '') !== '' ? (string) $user['name'] : (string) ($user['username'] ?? '');
        $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
        $this->store->registerSession($key, (string) ($user['username'] ?? ''), $display, $ip, $ua);
    }

    private function actionFor(string $method, string $resource, array $body = []): string
    {
        if ($resource === 'share') {
            return ($method === 'GET' || $method === 'HEAD') ? 'read' : 'edit';
        }
        if ($resource === 'edit-locks') {
            return ($method === 'GET' || $method === 'HEAD') ? 'read' : 'edit';
        }
        if ($resource === 'calendar') {
            return ($method === 'GET' || $method === 'HEAD') ? 'read' : 'edit';
        }
        if ($resource === 'plant-type-changes') {
            return 'manage';
        }
        if ($resource === 'plant-types' || $resource === 'plant-groups') {
            return ($method === 'GET' || $method === 'HEAD') ? 'read' : 'plants';
        }
        if ($method === 'GET' || $method === 'HEAD') {
            if ($resource === 'export') {
                return 'manage';
            }
            if ($resource === 'backup') {
                if (($_GET['list'] ?? '') === '1') {
                    return ($this->user['role'] ?? '') === 'demo' ? 'read' : 'manage';
                }
                return 'manage';
            }
            if ($resource === 'farms' && ($_GET['export'] ?? '') === '1') {
                return 'manage';
            }
            return 'read';
        }
        if (in_array($resource, ['weather-settings', 'weather-test', 'weather-location-search'], true)) {
            return 'manage';
        }
        if ($method === 'DELETE') {
            return 'delete';
        }
        if (in_array($resource, ['backup', 'import'], true)) {
            return 'manage';
        }
        if ($resource === 'merge') {
            return 'bulk';
        }
        if (in_array($resource, ['divide', 'geojson-undo'], true)) {
            return 'delete';
        }
        if ($resource === 'animal-records' && is_array($body['animal_ids'] ?? null)
            && count($body['animal_ids']) > 1) {
            return 'bulk';
        }
        if (in_array($resource, ['records', 'animal-records', 'livestock', 'photos', 'reminders', 'garden-plantings', 'garden-harvests', 'irrigation-zones', 'area-sections', 'soil-tests', 'soil-applications'], true)) {
            return 'record';
        }
        return 'edit';
    }

    private function requireAction(string $action): void
    {
        if ($this->access->mode() === 'open') {
            return;
        }
        if ($this->user !== null && $this->access->can($action, $this->user)) {
            return;
        }
        $isDemo = ($this->user['role'] ?? '') === 'demo';
        $message = $isDemo ? 'The demo account is read-only.' : match ($action) {
            'delete' => 'Your role cannot delete farm data.',
            'bulk' => 'Your role cannot use bulk actions.',
            'edit' => 'Your role cannot edit farm data.',
            'record' => 'Your role cannot add records.',
            'plants' => 'Your role cannot manage plant information.',
            'manage' => 'Only a manager can do that.',
            default => 'Your role cannot open this farm.',
        };
        $this->auditAccess(
            (string) ($this->user['username'] ?? ''), 'forbidden_role', $action,
            $this->store->farmId(), $this->clientIp()
        );
        $this->fail(403, $message, 'forbidden_role');
    }

    /** In open mode anyone may force a weather refresh. Else only a manager may. */
    private function canRefreshWeather(): bool
    {
        if ($this->access->mode() === 'open') {
            return true;
        }
        return ($this->user['role'] ?? '') === 'manager';
    }

    private function requireManager(string $what): void
    {
        if ($this->access->mode() === 'open') {
            return;
        }
        if (($this->user['role'] ?? '') === 'manager') {
            return;
        }
        $this->auditAccess(
            (string) ($this->user['username'] ?? ''), 'forbidden_role', $what,
            $this->store->farmId(), $this->clientIp()
        );
        $this->fail(403, 'Only a manager can change ' . $what . '.', 'forbidden_role');
    }

    private function featureMap(): array
    {
        if ($this->featureMapCache !== null) {
            return $this->featureMapCache;
        }
        $accounts = $this->access->accounts();
        if ($accounts === null) {
            $map = [];
            foreach (array_keys(FarmAccounts::FEATURES) as $key) {
                $map[$key] = true;
            }
            return $this->featureMapCache = $map;
        }
        return $this->featureMapCache = $accounts->featureMap();
    }

    private function sendFeatureHeader(): void
    {
        if (headers_sent()) {
            return;
        }
        $parts = [];
        foreach ($this->featureMap() as $key => $enabled) {
            $parts[] = $key . '=' . ($enabled ? '1' : '0');
        }
        if ($parts !== []) {
            header('X-Farm-Features: ' . implode(',', $parts));
        }
    }

    /** Open mode is read-only, unless an API token sets its own role. */
    private function sendOpenReadOnlyHeaders(): void
    {
        $this->sendFeatureHeader();
        if (!$this->apiTokenMode && !headers_sent()) {
            header('X-Farm-User-Role: viewer');
        }
    }

    private function enforceFeature(string $resource): void
    {
        $feature = self::FEATURE_RESOURCES[$resource] ?? '';
        if ($feature === '' || ($this->featureMap()[$feature] ?? true)) {
            return;
        }
        $label = FarmAccounts::featureLabel($feature);
        $this->auditAccess(
            (string) ($this->user['username'] ?? ''), 'feature_disabled', $resource,
            $this->store->farmId(), $this->clientIp()
        );
        $this->fail(403, $label . ' is disabled by the administrator.', 'feature_disabled');
    }

    private function handleAuth(string $method): void
    {
        $mode = $this->access->mode();
        $ip = $this->clientIp();
        if ($method === 'GET') {
            if ($mode === 'open') {
                $this->sendOpenReadOnlyHeaders();
                $this->respond(['mode' => 'open', 'features' => $this->featureMap()]);
            }
            $user = $this->access->user();
            if (!$user) {
                if ($this->access->expiredReason() !== '') {
                    $this->auditAccess('', 'session_expired', $this->access->expiredReason(), 0, $ip);
                }
                $this->fail(401, 'Sign in is required.', 'auth_required');
            }
            $this->checkAndTouchSession($user, $ip);
            header('X-Farm-User-Role: ' . $user['role']);
            header('X-Farm-User-Name: ' . rawurlencode($user['name']));
            header('X-Farm-User-Theme: ' . FarmAccounts::normalizeTheme($user['theme'] ?? 'light'));
            header('X-Farm-User-Plants: ' . ($this->access->can('plants', $user) ? '1' : '0'));
            header('X-Farm-CSRF: ' . $this->access->csrfToken());
            $this->sendFeatureHeader();
            $this->respond([
                'mode' => $mode,
                'user' => $this->access->publicUser($user),
                'features' => $this->featureMap(),
            ]);
        }
        if ($method === 'POST') {
            if ($mode !== 'login') {
                $this->fail(400, 'Sign in is not available here.');
            }
            $body = $this->body();
            $code = trim((string) ($body['code'] ?? ''));
            $hasCredentials = array_key_exists('username', $body) || array_key_exists('password', $body);
            if ($code !== '' || (!$hasCredentials && $this->access->hasPendingTwoFactor())) {
                if (!$this->access->hasPendingTwoFactor()) {
                    $this->auditAccess('', 'login_failed', 'Email code without a pending sign-in', 0, $ip);
                    $this->fail(401, 'Sign in with your username and password first.', 'invalid_code');
                }
                $record = $this->access->verifyTwoFactorCode($code);
                if ($record === null) {
                    $this->auditAccess('', 'login_failed', 'Wrong or expired email code', 0, $ip);
                    $this->fail(401, 'That code is not right or has expired. Sign in again.', 'invalid_code');
                }
                $this->store->clearLoginFailures($record['username'], $ip);
                $this->finishLogin($record, $ip);
            }
            $username = trim((string) ($body['username'] ?? ''));
            $password = (string) ($body['password'] ?? '');
            $lock = $this->store->loginLockSeconds($username, $ip);
            $detail = 'Locked for ' . $lock . ' seconds';
            if ($lock <= 0) {
                $lock = $this->store->ipLoginLockSeconds($ip);
                $detail = 'Address locked for ' . $lock . ' seconds';
            }
            if ($lock > 0) {
                header('Retry-After: ' . $lock);
                $this->auditAccess($username, 'login_locked', $detail, 0, $ip);
                $this->fail(429, 'Too many sign-in tries. Try again in ' . $lock . ' seconds.', 'login_locked', ['retry_after' => $lock]);
            }
            $record = $this->access->authenticate($username, $password);
            if ($record === null) {
                $this->store->recordLoginFailure(
                    $username, $ip, $this->access->maxFailed(), $this->access->lockoutSeconds()
                );
                $this->store->recordIpLoginFailure(
                    $ip, $this->access->ipMaxFailed(), $this->access->ipLockoutSeconds()
                );
                $this->auditAccess($username, 'login_failed', 'Wrong username or password', 0, $ip);
                $this->fail(401, 'That username or password is not right.', 'invalid_login');
            }
            $this->store->clearLoginFailures($username, $ip);
            if (!empty($record['two_factor'])) {
                if (!$this->access->beginTwoFactor($record)) {
                    $this->auditAccess($username, 'login_failed', 'Could not send the email sign-in code', 0, $ip);
                    $this->fail(500, 'The sign-in code could not be sent. Check the mail settings.', 'mail_failed');
                }
                $this->auditAccess($username, 'two_factor_sent', 'Sent email sign-in code', 0, $ip);
                $this->sendFeatureHeader();
                $this->respond([
                    'two_factor_required' => true,
                    'message' => 'We sent a 6-digit code to your email. Enter it to finish sign-in.',
                ]);
            }
            $this->finishLogin($record, $ip);
        }
        if ($method === 'PATCH') {
            $user = $this->access->user();
            if (!$user) {
                $this->fail(401, 'Sign in is required.', 'auth_required');
            }
            $this->checkAndTouchSession($user, $ip);
            if ($mode !== 'open' && !$this->hasCsrfToken()) {
                $this->auditAccess($user['username'] ?? '', 'csrf_failed', 'auth PATCH', 0, $ip);
                $this->fail(403, 'Send requests from AgronomyTas.', 'csrf_failed');
            }
            $body = $this->body();
            $rawTheme = strtolower(trim((string) ($body['theme'] ?? '')));
            if (!in_array($rawTheme, ['light', 'dark', 'hc'], true)) {
                $this->fail(400, 'Choose Light, Dark or High contrast.', 'invalid_theme');
            }
            $theme = $this->access->setUserTheme((string) $user['username'], $rawTheme);
            $user['theme'] = $theme;
            header('X-Farm-User-Theme: ' . $theme);
            $this->respond(['theme' => $theme, 'user' => $this->access->publicUser($user)]);
        }
        if ($method === 'DELETE') {
            $current = $this->access->user();
            $key = $this->access->sessionKey();
            if ($key !== '') {
                $this->store->revokeSessionByKey($key);
            }
            $this->access->logout();
            $this->auditAccess((string) ($current['username'] ?? ''), 'logout', 'Signed out', 0, $ip);
            $this->noContent();
        }
        $this->fail(405, 'That method is not allowed.');
    }

    private function finishLogin(array $record, string $ip): never
    {
        $user = $this->access->completeLogin($record);
        $key = $this->access->sessionKey();
        $this->store->registerSession(
            $key, (string) $user['username'], (string) $user['name'], $ip,
            (string) ($_SERVER['HTTP_USER_AGENT'] ?? '')
        );
        $this->auditAccess($user['username'], 'login', 'Signed in', 0, $ip);
        header('X-Farm-User-Role: ' . $user['role']);
        header('X-Farm-User-Name: ' . rawurlencode($user['name']));
        header('X-Farm-User-Theme: ' . FarmAccounts::normalizeTheme($user['theme'] ?? 'light'));
        header('X-Farm-User-Plants: ' . ($this->access->can('plants', $user) ? '1' : '0'));
        header('X-Farm-CSRF: ' . $this->access->csrfToken());
        $this->sendFeatureHeader();
        $this->respond(['user' => $this->access->publicUser($user)]);
    }

    private function handleShare(string $method, int $id = 0): void
    {
        if ($method === 'GET') {
            $links = $this->store->shareLinks($this->store->farmId());
            if (($this->user['role'] ?? '') === 'demo') {
                // Do not show visitor IP addresses to the public demo account.
                $links = array_map(static function (array $link): array {
                    $link['last_ip'] = '';
                    return $link;
                }, $links);
            }
            $this->respond($links);
        }
        if ($method === 'POST') {
            $body = $this->body();
            $days = array_key_exists('expires_days', $body) ? (int) $body['expires_days'] : 30;
            if ($days < 0 || $days > 365) {
                $this->fail(400, 'Choose an expiry from 0 to 365 days.');
            }
            $farmId = $this->store->farmId();
            $expires = $days === 0 ? 0 : time() + $days * 86400;
            $label = trim((string) ($body['label'] ?? ''));
            $viewName = trim((string) ($body['view_name'] ?? ''));
            if (mb_strlen($label) > 120 || mb_strlen($viewName) > 120) {
                $this->fail(400, 'Keep the link label under 120 characters.');
            }
            $options = [];
            if (array_key_exists('layers', $body)) {
                $options['layers'] = FarmStore::validShareLayers($body['layers']);
            }
            $options['hide_notes'] = !empty($body['hide_notes']);
            $options['passcode'] = trim((string) ($body['passcode'] ?? ''));
            $createdBy = (string) ($this->user['name'] ?? $this->user['username'] ?? '');
            $link = $this->store->createShareLink($farmId, $label, $viewName, $expires, $createdBy, $options);
            $token = FarmAccess::encodeShareToken(
                [
                    'f' => $farmId,
                    'e' => $expires,
                    'v' => $this->store->shareVersion($farmId),
                    'l' => $link['id'],
                ],
                $this->shareSecret()
            );
            $response = ['token' => $token] + $link;
            $response['expires_at'] = $expires > 0 ? gmdate('c', $expires) : null;
            $this->auditAccess(
                (string) ($this->user['name'] ?? $this->user['username'] ?? 'Guest'), 'share_create',
                'Created link #' . $link['id'] . ($label !== '' ? ' ' . $label : ''), $farmId, $this->clientIp()
            );
            $this->respond($response, 201);
        }
        if ($method === 'PATCH') {
            if ($id <= 0) {
                $this->fail(400, 'Share link id is required.');
            }
            $farmId = $this->store->farmId();
            $link = $this->store->updateShareLink($farmId, $id, $this->body());
            $expires = $link['expires_at'] ? (int) strtotime((string) $link['expires_at'] . ' UTC') : 0;
            $token = FarmAccess::encodeShareToken(
                [
                    'f' => $farmId,
                    'e' => $expires,
                    'v' => $this->store->shareVersion($farmId),
                    'l' => $id,
                ],
                $this->shareSecret()
            );
            $link['expires_at'] = $expires > 0 ? gmdate('c', $expires) : null;
            $this->auditAccess(
                (string) ($this->user['name'] ?? $this->user['username'] ?? 'Guest'), 'share_update',
                'Changed link #' . $id, $farmId, $this->clientIp()
            );
            $this->respond(['token' => $token] + $link);
        }
        if ($method === 'DELETE') {
            $farmId = $this->store->farmId();
            $actor = (string) ($this->user['name'] ?? $this->user['username'] ?? 'Guest');
            if ($id > 0) {
                $this->store->revokeShareLink($farmId, $id);
                $this->auditAccess($actor, 'share_revoke', 'Revoked link #' . $id, $farmId, $this->clientIp());
            } else {
                $this->store->revokeShareTokens($farmId);
                $this->auditAccess($actor, 'share_revoke_all', 'Revoked every link', $farmId, $this->clientIp());
            }
            $this->noContent();
        }
        $this->fail(405, 'That method is not allowed.');
    }

    private function handleAuthLog(string $method): void
    {
        if ($method !== 'GET') {
            $this->fail(405, 'That method is not allowed.');
        }
        $filters = [
            'action' => (string) ($_GET['action'] ?? ''),
            'actor' => (string) ($_GET['actor'] ?? ''),
            'from' => (string) ($_GET['from'] ?? ''),
            'to' => (string) ($_GET['to'] ?? ''),
            'before' => (int) ($_GET['before'] ?? 0),
        ];
        $csv = ($_GET['export'] ?? '') === 'csv';
        if ($this->access->mode() === 'open') {
            if ($csv) {
                header('Content-Type: text/csv; charset=utf-8');
                header('Content-Disposition: attachment; filename="farm-auth-log-' . gmdate('Y-m-d') . '.csv"');
                echo "date,actor,action,detail,ip\r\n";
                exit;
            }
            $this->respond([]);
        }
        if (($this->user['role'] ?? '') !== 'manager') {
            $this->auditAccess(
                (string) ($this->user['username'] ?? ''), 'forbidden_role', 'read auth-log',
                $this->store->farmId(), $this->clientIp()
            );
            $this->fail(403, 'Your role cannot open the sign-in log.', 'forbidden_role');
        }
        if ($csv) {
            $export = $this->store->authLogCsv($filters);
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="' . $export['filename'] . '"');
            echo $export['csv'];
            exit;
        }
        $limit = isset($_GET['limit']) ? (int) $_GET['limit'] : 100;
        $this->respond($this->store->authLog($limit, $filters));
    }

    private function handleChanges(string $method): void
    {
        if ($method !== 'GET' && $method !== 'HEAD') {
            $this->fail(405, 'That method is not allowed.');
        }
        $since = trim((string) ($_GET['since'] ?? ''));
        $revision = $this->store->changeRevision();
        $presence = [];
        $client = trim((string) ($_GET['client'] ?? ''));
        $isDemo = ($this->user['role'] ?? '') === 'demo';
        if (!$this->shareMode && !$isDemo && $client !== '' && preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $client)) {
            $itemType = (string) ($_GET['item_type'] ?? '');
            $itemId = (int) ($_GET['item_id'] ?? 0);
            $name = 'Guest';
            if ($this->user !== null && ($this->user['username'] ?? '') !== 'share') {
                $name = ($this->user['name'] ?? '') !== '' ? (string) $this->user['name'] : (string) ($this->user['username'] ?? 'Guest');
            }
            $presence = $this->store->touchPresence($this->store->farmId(), $client, $name, $itemType, $itemId);
        }
        $this->respond([
            'revision' => $revision,
            'changed' => $since !== '' && $since !== $revision,
            'latest_history_id' => $this->store->latestHistoryId(),
            'presence' => $presence,
        ]);
    }

    private function handleSessions(string $method, int $id): void
    {
        if (($this->user['role'] ?? '') === 'demo') {
            $this->fail(403, 'The demo account cannot open account data.', 'forbidden_role');
        }
        $mode = $this->access->mode();
        if ($method === 'GET') {
            if ($mode === 'open') {
                $this->respond(['sessions' => []]);
            }
            $user = $this->user;
            if (!$user) {
                $this->fail(401, 'Sign in is required.', 'auth_required');
            }
            $key = $this->access->sessionKey();
            $this->respond([
                'sessions' => $this->store->activeSessions(
                    (string) ($user['username'] ?? ''),
                    $this->access->idleTimeout(),
                    $this->access->absoluteTimeout(),
                    $key
                ),
            ]);
        }
        if ($method === 'DELETE') {
            if ($mode === 'open') {
                $this->fail(400, 'Sessions are not used in open mode.');
            }
            $user = $this->user;
            if (!$user) {
                $this->fail(401, 'Sign in is required.', 'auth_required');
            }
            if ($id <= 0) {
                $body = $this->body();
                $id = (int) ($body['id'] ?? 0);
            }
            $revoked = $this->store->revokeSession(
                (string) ($user['username'] ?? ''),
                $id,
                $this->access->sessionKey()
            );
            $this->respond(['revoked' => $revoked]);
        }
        $this->fail(405, 'That method is not allowed.');
    }

    private function handleCalendarFeed(string $token): never
    {
        $decoded = FarmAccess::decodeShareToken(trim($token), $this->shareSecret());
        if (!$decoded || ($decoded['kind'] ?? '') !== 'calendar') {
            $this->fail(403, 'This calendar link is not valid. Turn it on again.', 'calendar_invalid');
        }
        $farmId = (int) $decoded['farm_id'];
        $version = (int) $decoded['version'];
        if ($farmId <= 0 || $version < 1 || $version !== $this->store->calendarVersion($farmId)) {
            $this->fail(403, 'This calendar link is not valid. Turn it on again.', 'calendar_invalid');
        }
        $this->store->setFarm($farmId);
        $export = $this->store->exportIcs();
        header('Content-Type: text/calendar; charset=utf-8');
        header('Content-Disposition: inline; filename="farm-reminders.ics"');
        echo $export['ics'];
        exit;
    }

    private function calendarState(int $farmId): array
    {
        $version = $this->store->calendarVersion($farmId);
        $active = $version >= 1;
        $url = '';
        if ($active) {
            $token = FarmAccess::encodeShareToken(
                ['f' => $farmId, 'e' => 0, 'v' => $version, 'k' => 'calendar'],
                $this->shareSecret()
            );
            $url = 'api.php?resource=calendar&farm=' . $farmId . '&token=' . rawurlencode($token);
        }
        return ['active' => $active, 'version' => $version, 'url' => $url];
    }

    private function handleCalendar(string $method): void
    {
        $farmId = $this->store->farmId();
        if ($method === 'GET') {
            $this->respond($this->calendarState($farmId));
        }
        if ($method === 'POST') {
            $this->store->rotateCalendarVersion($farmId);
            $this->respond($this->calendarState($farmId));
        }
        if ($method === 'DELETE') {
            $this->store->disableCalendar($farmId);
            $this->noContent();
        }
        $this->fail(405, 'That method is not allowed.');
    }

    private function handleStorage(string $method): void
    {
        if ($method !== 'GET') {
            $this->fail(405, 'That method is not allowed.');
        }
        $this->respond($this->store->storageUsage());
    }

    private function handleDivide(string $method): void
    {
        if ($method !== 'POST') {
            $this->fail(405, 'That method is not allowed.');
        }
        $body = $this->body();
        $id = (int) ($body['feature_id'] ?? 0);
        $pieces = $body['pieces'] ?? null;
        if ($id <= 0) {
            $this->fail(400, 'Choose an area to divide.');
        }
        if (!is_array($pieces)) {
            $this->fail(400, 'The parts are missing.');
        }
        $this->respond($this->store->divideFeature($id, $pieces, $body), 201);
    }

    private function handleMerge(string $method): void
    {
        if ($method !== 'POST') {
            $this->fail(405, 'That method is not allowed.');
        }
        $body = $this->body();
        $ids = $body['feature_ids'] ?? null;
        if (!is_array($ids) || count($ids) < 2) {
            $this->fail(400, 'Choose two or more areas to merge.');
        }
        $this->respond($this->store->mergeFeatures($ids, $body), 201);
    }

    private function handleShapeBatch(string $method): void
    {
        if ($method !== 'POST') {
            $this->fail(405, 'That method is not allowed.');
        }
        $body = $this->body();
        $items = $body['items'] ?? null;
        if (!is_array($items) || count($items) < 1) {
            $this->fail(400, 'Choose shape changes to save together.');
        }
        if (count($items) > 64) {
            $this->fail(400, 'Save 64 shapes or fewer at one time.');
        }
        $this->respond($this->store->updateFeaturesBatch($items));
    }

    private function handleAreaSections(string $method, int $id): void
    {
        if ($method === 'GET') {
            $feature = isset($_GET['feature']) && $_GET['feature'] !== '' ? (int) $_GET['feature'] : null;
            $this->respond($this->store->areaSections($feature));
            return;
        }
        if ($method === 'POST') {
            $this->respond($this->store->createAreaSection($this->body()), 201);
            return;
        }
        if ($method === 'PATCH') {
            if ($id <= 0) {
                $this->fail(400, 'Area section id is required.');
            }
            $this->respond($this->store->updateAreaSection($id, $this->body()));
            return;
        }
        if ($method === 'DELETE') {
            if ($id <= 0) {
                $this->fail(400, 'Area section id is required.');
            }
            $this->store->deleteAreaSection($id);
            $this->noContent();
            return;
        }
        $this->fail(405, 'That method is not allowed.');
    }

    private function handleSoilTests(string $method, int $id): void
    {
        if ($method === 'GET') {
            $feature = isset($_GET['feature']) && $_GET['feature'] !== '' ? (int) $_GET['feature'] : null;
            $this->respond($this->store->soilTests($feature));
            return;
        }
        if ($method === 'POST') {
            $this->respond($this->store->createSoilTest($this->body()), 201);
            return;
        }
        if ($method === 'PATCH') {
            if ($id <= 0) {
                $this->fail(400, 'Soil test id is required.');
            }
            $this->respond($this->store->updateSoilTest($id, $this->body()));
            return;
        }
        if ($method === 'DELETE') {
            if ($id <= 0) {
                $this->fail(400, 'Soil test id is required.');
            }
            $this->store->deleteSoilTest($id);
            $this->noContent();
            return;
        }
        $this->fail(405, 'That method is not allowed.');
    }

    private function handleSoilApplications(string $method, int $id): void
    {
        if ($method === 'GET') {
            $feature = isset($_GET['feature']) && $_GET['feature'] !== '' ? (int) $_GET['feature'] : null;
            $this->respond($this->store->soilApplications($feature));
            return;
        }
        if ($method === 'POST') {
            $this->respond($this->store->createSoilApplication($this->body()), 201);
            return;
        }
        if ($method === 'PATCH') {
            if ($id <= 0) {
                $this->fail(400, 'Soil application id is required.');
            }
            $this->respond($this->store->updateSoilApplication($id, $this->body()));
            return;
        }
        if ($method === 'DELETE') {
            if ($id <= 0) {
                $this->fail(400, 'Soil application id is required.');
            }
            $this->store->deleteSoilApplication($id);
            $this->noContent();
            return;
        }
        $this->fail(405, 'That method is not allowed.');
    }

    private function handleSoilSummary(string $method): void
    {
        if ($method !== 'GET') {
            $this->fail(405, 'That method is not allowed.');
        }
        $this->respond($this->store->soilNutritionSummary());
    }

    private function handleFeatures(string $method, int $id): void
    {
        if ($method === 'GET') {
            $this->respond($this->store->features());
            return;
        }

        if ($method === 'POST') {
            $this->respond($this->store->createFeature($this->body()), 201);
            return;
        }

        if ($method === 'PATCH') {
            if ($id <= 0) {
                $this->fail(400, 'Feature id is required.');
            }
            $this->respond($this->store->updateFeature($id, $this->body()));
            return;
        }

        if ($method === 'DELETE') {
            if ($id <= 0 || !$this->store->feature($id, true)) {
                $this->fail(404, 'Area or feature not found.');
            }
            if (($_GET['purge'] ?? '') === '1') {
                $this->store->purgeFeature(
                    $id,
                    ($_GET['quiet'] ?? '') === '1',
                    (int) ($_GET['move_to'] ?? 0),
                );
            } else {
                $this->store->deleteFeature($id);
            }
            $this->noContent();
            return;
        }

        $this->fail(405, 'That method is not allowed.');
    }

    private function handleLivestock(string $method, int $id): void
    {
        if ($method === 'GET') {
            [$page, $perPage] = $this->pageArgs();
            $this->respond($this->store->livestock($page, $perPage));
            return;
        }

        if ($method === 'POST') {
            $this->respond($this->store->createAnimal($this->body()), 201);
            return;
        }

        if ($method === 'PATCH') {
            if ($id <= 0) {
                $this->fail(400, 'Animal id is required.');
            }
            $this->respond($this->store->updateAnimal($id, $this->body()));
            return;
        }

        if ($method === 'DELETE') {
            if ($id <= 0 || !$this->store->animal($id)) {
                $this->fail(404, 'Animal not found.');
            }
            $this->store->deleteAnimal($id);
            $this->noContent();
            return;
        }

        $this->fail(405, 'That method is not allowed.');
    }

    private function handleFarms(string $method): void
    {
        if ($method === 'GET') {
            if (($_GET['export'] ?? '') === '1') {
                $farmId = isset($_GET['id']) ? (int) $_GET['id'] : 0;
                if ($farmId <= 0) {
                    $this->fail(400, 'Farm id is required.');
                }
                if ($this->access->mode() !== 'open' && $this->user !== null && !FarmAccess::allowsFarm($this->user, $farmId)) {
                    $this->fail(403, 'You cannot open that farm.', 'forbidden_farm');
                }
                $this->respond($this->store->exportFarm($farmId, true));
                return;
            }
            $farms = $this->store->farms(($_GET['archived'] ?? '') === '1');
            if ($this->user !== null && !FarmAccess::allFarms($this->user)) {
                $farms = array_values(array_filter(
                    $farms,
                    fn (array $farm): bool => FarmAccess::allowsFarm($this->user ?? [], (int) $farm['id']),
                ));
            }
            $this->respond($farms);
            return;
        }

        if ($method === 'POST') {
            if ($this->access->mode() !== 'open' && !FarmAccess::allFarms($this->user ?? [])) {
                $this->fail(403, 'You cannot create a farm.', 'forbidden_farm');
            }
            $this->respond($this->store->createFarm($this->body()), 201);
            return;
        }

        if ($method === 'PATCH') {
            $id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
            if ($id <= 0) {
                $this->fail(400, 'Farm id is required.');
            }
            if ($this->access->mode() !== 'open' && !FarmAccess::allowsFarm($this->user ?? [], $id)) {
                $this->fail(403, 'You cannot open that farm.', 'forbidden_farm');
            }
            $this->store->setFarm($id, true);
            $this->respond($this->store->updateFarm($id, $this->body()));
            return;
        }

        if ($method === 'DELETE') {
            $body = $this->body();
            $id = isset($_GET['id']) ? (int) $_GET['id'] : (int) ($body['id'] ?? 0);
            if ($id <= 0) {
                $this->fail(400, 'Farm id is required.');
            }
            if ($this->access->mode() !== 'open' && $this->user !== null && !FarmAccess::allowsFarm($this->user, $id)) {
                $this->fail(403, 'You cannot open that farm.', 'forbidden_farm');
            }
            $this->respond($this->store->deleteArchivedFarm($id, (string) ($body['confirm_name'] ?? '')));
            return;
        }

        $this->fail(405, 'That method is not allowed.');
    }

    private function handleTrash(string $method, int $id): void
    {
        if ($method === 'GET') {
            $this->respond($this->store->trash());
            return;
        }

        if ($method === 'POST') {
            $body = $this->body();
            $type = (string) ($body['entity_type'] ?? '');
            $entityId = (int) ($body['id'] ?? 0);
            if ($entityId <= 0) {
                $this->fail(400, 'Choose an item to restore.');
            }
            if ($type === 'feature') {
                $this->respond($this->store->restoreFeature($entityId));
                return;
            }
            if ($type === 'animal') {
                $this->respond($this->store->restoreAnimal($entityId));
                return;
            }
            if ($type === 'record') {
                $this->respond($this->store->restoreRecord($entityId));
                return;
            }
            if ($type === 'animal_record') {
                $this->respond($this->store->restoreAnimalRecord($entityId));
                return;
            }
            if ($type === 'reminder') {
                $this->respond($this->store->restoreReminder($entityId));
                return;
            }
            $this->fail(400, 'Choose a deleted item to restore.');
        }

        if ($method === 'DELETE') {
            $type = (string) ($_GET['entity_type'] ?? '');
            if ($id <= 0) {
                $this->fail(400, 'Item id is required.');
            }
            if ($type === 'feature') {
                $this->store->purgeFeature($id);
                $this->noContent();
                return;
            }
            if ($type === 'animal') {
                $this->store->purgeAnimal($id);
                $this->noContent();
                return;
            }
            if ($type === 'record') {
                $this->store->purgeRecord($id);
                $this->noContent();
                return;
            }
            if ($type === 'animal_record') {
                $this->store->purgeAnimalRecord($id);
                $this->noContent();
                return;
            }
            if ($type === 'reminder') {
                $this->store->purgeReminder($id);
                $this->noContent();
                return;
            }
            $this->fail(400, 'Choose a deleted item to purge.');
        }

        $this->fail(405, 'That method is not allowed.');
    }

    private function handleHistory(string $method, int $id): void
    {
        if ($method === 'GET') {
            if (($_GET['preview'] ?? '') === '1' && $id > 0) {
                $this->respond($this->store->historyPreview($id));
                return;
            }
            $gateId = isset($_GET['gate']) ? trim((string) $_GET['gate']) : '';
            $gateEntity = isset($_GET['entity']) ? (int) $_GET['entity'] : 0;
            if ($gateId !== '' && $gateEntity > 0) {
                $this->respond($this->store->gateHistory($gateEntity, $gateId));
                return;
            }
            $limit = isset($_GET['limit']) ? (int) $_GET['limit'] : 50;
            $type = isset($_GET['entity_type']) ? (string) $_GET['entity_type'] : null;
            $entity = isset($_GET['entity']) ? (int) $_GET['entity'] : null;
            $from = isset($_GET['from']) ? (string) $_GET['from'] : null;
            $to = isset($_GET['to']) ? (string) $_GET['to'] : null;
            $actor = isset($_GET['actor']) ? (string) $_GET['actor'] : null;
            $before = isset($_GET['before']) ? (int) $_GET['before'] : null;
            [$page, $perPage] = $this->pageArgs();
            $this->respond($this->store->history($limit, $type, $entity, $from, $to, $actor, $before, $page, $perPage));
            return;
        }
        if ($method === 'POST') {
            $body = $this->body();
            $batchId = trim((string) ($body['batch_id'] ?? ''));
            if ($batchId !== '') {
                $this->respond($this->store->restoreHistoryBatch($batchId));
                return;
            }
            $entryId = (int) ($body['id'] ?? $id);
            if ($entryId <= 0) {
                $this->fail(400, 'Choose a history entry to restore.');
            }
            $this->respond($this->store->restoreHistory($entryId));
            return;
        }
        $this->fail(405, 'That method is not allowed.');
    }

    private function handleHistoryActors(string $method): void
    {
        if ($method !== 'GET') {
            $this->fail(405, 'That method is not allowed.');
        }
        $this->respond($this->store->historyActors());
    }

    private function handleReminders(string $method, int $id): void
    {
        if ($method === 'GET') {
            $this->respond($this->store->reminders());
            return;
        }
        if ($method === 'POST') {
            $this->respond($this->store->createReminder($this->body()), 201);
            return;
        }
        if ($method === 'PATCH') {
            if ($id <= 0) {
                $this->fail(400, 'Reminder id is required.');
            }
            $this->respond($this->store->updateReminder($id, $this->body()));
            return;
        }
        if ($method === 'DELETE') {
            if ($id <= 0) {
                $this->fail(400, 'Reminder id is required.');
            }
            $this->store->deleteReminder($id);
            $this->noContent();
            return;
        }
        $this->fail(405, 'That method is not allowed.');
    }

    private function handleAnimalRecords(string $method, int $id): void
    {
        if ($method === 'GET') {
            $animal = isset($_GET['animal']) ? (int) $_GET['animal'] : null;
            [$page, $perPage] = $this->pageArgs();
            $this->respond($this->store->animalRecords($animal, $page, $perPage));
            return;
        }
        if ($method === 'POST') {
            $body = $this->body();
            if (isset($body['animal_ids']) && is_array($body['animal_ids'])) {
                $this->respond($this->store->createAnimalRecords($body), 201);
                return;
            }
            $this->respond($this->store->createAnimalRecord($body), 201);
            return;
        }
        if ($method === 'PATCH') {
            if ($id <= 0) {
                $this->fail(400, 'Animal record id is required.');
            }
            $this->respond($this->store->updateAnimalRecord($id, $this->body()));
            return;
        }
        if ($method === 'DELETE') {
            if ($id <= 0) {
                $this->fail(400, 'Animal record id is required.');
            }
            $this->store->deleteAnimalRecord($id);
            $this->noContent();
            return;
        }
        $this->fail(405, 'That method is not allowed.');
    }

    private function handleRecords(string $method, int $id): void
    {
        if ($method === 'GET') {
            if (($_GET['issues'] ?? '') === '1') {
                $this->respond($this->store->openIssues());
                return;
            }
            if (($_GET['suggestions'] ?? '') === '1') {
                $this->respond($this->store->pestNames());
                return;
            }
            if (($_GET['withholding'] ?? '') === '1') {
                $this->respond($this->store->activeWithholdings());
                return;
            }
            $feature = isset($_GET['feature']) ? (int) $_GET['feature'] : null;
            $section = isset($_GET['section']) && $_GET['section'] !== '' ? (int) $_GET['section'] : null;
            [$page, $perPage] = $this->pageArgs();
            $this->respond($this->store->records($feature, $page, $perPage, $section));
            return;
        }

        if ($method === 'POST') {
            $this->respond($this->store->createRecord($this->body()), 201);
            return;
        }

        if ($method === 'PATCH') {
            if ($id <= 0) {
                $this->fail(400, 'Record id is required.');
            }
            $this->respond($this->store->updateRecord($id, $this->body()));
            return;
        }

        if ($method === 'DELETE') {
            if ($id <= 0) {
                $this->fail(400, 'Record id is required.');
            }
            $this->store->deleteRecord($id);
            $this->noContent();
            return;
        }

        $this->fail(405, 'That method is not allowed.');
    }

    private function handlePhotos(string $method, int $id): void
    {
        if ($method === 'GET') {
            if ($id > 0) {
                $this->respond($this->store->photo($id));
                return;
            }
            [$page, $perPage] = $this->pageArgs();
            if (($_GET['all'] ?? '') === '1') {
                $withImages = ($_GET['images'] ?? '') === '1';
                $withThumbs = ($_GET['thumbs'] ?? '') === '1';
                $this->respond($this->store->allPhotos($page, $perPage, $withImages, $withThumbs));
                return;
            }
            $type = (string) ($_GET['entity_type'] ?? 'feature');
            $entity = (int) ($_GET['entity'] ?? 0);
            if ($entity <= 0) {
                $this->fail(400, 'Choose an area or an animal.');
            }
            $this->respond($this->store->photos($type, $entity, $page, $perPage));
            return;
        }

        if ($method === 'POST') {
            $this->respond($this->store->createPhoto($this->body()), 201);
            return;
        }

        if ($method === 'PATCH') {
            if ($id <= 0) {
                $this->fail(400, 'Photo id is required.');
            }
            $body = $this->body();
            $caption = array_key_exists('caption', $body) ? (string) $body['caption'] : null;
            $this->respond($this->store->updatePhotoCaption($id, $caption, $body));
            return;
        }

        if ($method === 'DELETE') {
            if ($id <= 0) {
                $this->fail(400, 'Photo id is required.');
            }
            $this->store->deletePhoto($id);
            $this->noContent();
            return;
        }

        $this->fail(405, 'That method is not allowed.');
    }

    private function handleGeoJson(string $method): void
    {
        if ($method === 'GET') {
            if (($_GET['format'] ?? '') === 'kml') {
                $export = $this->store->exportKml();
                header('Content-Type: application/vnd.google-earth.kml+xml; charset=utf-8');
                header('Content-Disposition: attachment; filename="' . $export['filename'] . '"');
                echo $export['kml'];
                exit;
            }
            $this->respond($this->store->exportGeoJson());
            return;
        }
        if ($method === 'POST') {
            $body = $this->body();
            if (($_GET['preview'] ?? '') === '1') {
                $this->respond($this->store->previewGeoJson($body));
                return;
            }
            $this->respond($this->store->importGeoJson($body), 201);
            return;
        }
        $this->fail(405, 'That method is not allowed.');
    }

    private function handleGeoJsonUndo(string $method): void
    {
        if ($method !== 'POST') {
            $this->fail(405, 'That method is not allowed.');
        }
        $body = $this->body();
        $historyId = (int) ($body['history_id'] ?? $body['import_id'] ?? 0);
        if ($historyId <= 0) {
            $this->fail(400, 'Choose a GeoJSON import to undo.');
        }
        $this->respond($this->store->undoGeoJsonImport($historyId));
    }

    private function handleExport(string $method): void
    {
        if ($method !== 'GET') {
            $this->fail(405, 'That method is not allowed.');
        }
        $type = (string) ($_GET['type'] ?? 'records');
        if ($type === 'calendar') {
            $export = $this->store->exportIcs();
            $contentType = 'text/calendar; charset=utf-8';
            $content = $export['ics'];
        } elseif ($type === 'history') {
            $entityType = isset($_GET['entity_type']) ? (string) $_GET['entity_type'] : null;
            $entity = isset($_GET['entity']) ? (int) $_GET['entity'] : null;
            $from = isset($_GET['from']) ? (string) $_GET['from'] : null;
            $to = isset($_GET['to']) ? (string) $_GET['to'] : null;
            $actor = isset($_GET['actor']) ? (string) $_GET['actor'] : null;
            $export = $this->store->exportHistoryCsv($entityType, $entity, $from, $to, $actor);
            $contentType = 'text/csv; charset=utf-8';
            $content = $export['csv'];
        } else {
            $export = $this->store->exportCsv($type, $_GET);
            $contentType = 'text/csv; charset=utf-8';
            $content = $export['csv'];
        }
        header('Content-Type: ' . $contentType);
        header('Content-Disposition: attachment; filename="' . $export['filename'] . '"');
        echo $content;
        exit;
    }

    private function handleImport(string $method): void
    {
        if ($method !== 'POST') {
            $this->fail(405, 'That method is not allowed.');
        }
        $this->respond($this->store->importRows($this->body()));
    }

    private function handleBackup(string $method): void
    {
        if ($method === 'GET') {
            if (($_GET['latest'] ?? '') === '1') {
                $this->respond($this->store->latestAutoBackup());
                return;
            }
            if (($_GET['list'] ?? '') === '1') {
                $this->respond([
                    'snapshots' => $this->store->backupSnapshots(),
                    'automatic' => $this->store->autoBackupInfo(),
                    'migration' => $this->store->migrationStatus(),
                ]);
                return;
            }
            $this->respond($this->store->backup());
            return;
        }

        if ($method === 'POST') {
            $body = $this->body();
            if (!empty($body['drill'])) {
                $this->requireManager('backup restore drills');
                $this->respond($this->store->runBackupDrill());
                return;
            }
            if (!empty($body['verify'])) {
                $this->respond($this->store->verifyAutoBackup());
                return;
            }
            if (!empty($body['remote_check'])) {
                $this->requireManager('remote backup checks');
                $this->respond($this->store->remoteBackupCheck());
                return;
            }
            if (!empty($body['remote_restore'])) {
                $this->requireManager('remote backup restore');
                $this->respond($this->store->restoreRemoteBackup());
                return;
            }
            if (!empty($body['move_legacy'])) {
                $this->requireManager('old backup files');
                if (empty($body['confirm'])) {
                    $this->fail(400, 'Confirm that the old backup files should move.');
                }
                $this->respond(['moved' => $this->store->moveLegacyBackups()]);
                return;
            }
            if (($_GET['preview'] ?? '') === '1') {
                $this->respond($this->store->previewBackup($body));
                return;
            }
            $snapshotId = (int) ($body['snapshot_id'] ?? 0);
            if ($snapshotId > 0) {
                $this->respond($this->store->restoreBackupSnapshot($snapshotId));
                return;
            }
            $this->respond($this->store->restoreBackup($body));
            return;
        }

        if ($method === 'DELETE') {
            $snapshotId = (int) ($_GET['snapshot'] ?? 0);
            if ($snapshotId <= 0) {
                $this->fail(400, 'Choose a backup snapshot to delete.');
            }
            $this->store->deleteBackupSnapshot($snapshotId);
            $this->noContent();
            return;
        }

        $this->fail(405, 'That method is not allowed.');
    }

    private function handleChemicals(string $method, int $id): void
    {
        if ($method === 'GET') {
            $this->respond($this->store->chemicals());
            return;
        }
        if ($method === 'POST') {
            $this->respond($this->store->createChemical($this->body()), 201);
            return;
        }
        if ($method === 'PATCH') {
            if ($id <= 0) {
                $this->fail(400, 'Chemical id is required.');
            }
            $this->respond($this->store->updateChemical($id, $this->body()));
            return;
        }
        if ($method === 'DELETE') {
            if ($id <= 0) {
                $this->fail(400, 'Chemical id is required.');
            }
            $this->store->deleteChemical($id);
            $this->noContent();
            return;
        }
        $this->fail(405, 'That method is not allowed.');
    }

    private function handleFeedStock(string $method, int $id): void
    {
        if ($method === 'GET') {
            $this->respond($this->store->feedStock());
            return;
        }
        if ($method === 'POST') {
            $this->respond($this->store->createFeedStock($this->body()), 201);
            return;
        }
        if ($method === 'PATCH') {
            if ($id <= 0) {
                $this->fail(400, 'Feed stock id is required.');
            }
            $this->respond($this->store->updateFeedStock($id, $this->body()));
            return;
        }
        if ($method === 'DELETE') {
            if ($id <= 0) {
                $this->fail(400, 'Feed stock id is required.');
            }
            $this->store->deleteFeedStock($id);
            $this->noContent();
            return;
        }
        $this->fail(405, 'That method is not allowed.');
    }


    private function handleEquipment(string $method, int $id): void
    {
        if ($method === 'GET') { $this->respond($this->store->equipment()); return; }
        if ($method === 'POST') { $this->respond($this->store->createEquipment($this->body()), 201); return; }
        if ($method === 'PATCH') {
            if ($id <= 0) $this->fail(400, 'Equipment id is required.');
            $this->respond($this->store->updateEquipment($id, $this->body())); return;
        }
        if ($method === 'DELETE') {
            if ($id <= 0) $this->fail(400, 'Equipment id is required.');
            $this->store->deleteEquipment($id); $this->noContent(); return;
        }
        $this->fail(405, 'That method is not allowed.');
    }

    private function handleEquipmentService(string $method, int $id): void
    {
        if ($method === 'GET') {
            $equipment = isset($_GET['equipment']) && $_GET['equipment'] !== '' ? (int) $_GET['equipment'] : null;
            $this->respond($this->store->equipmentService($equipment)); return;
        }
        if ($method === 'POST') { $this->respond($this->store->createEquipmentService($this->body()), 201); return; }
        if ($method === 'PATCH') {
            if ($id <= 0) $this->fail(400, 'Service record id is required.');
            $this->respond($this->store->updateEquipmentService($id, $this->body())); return;
        }
        if ($method === 'DELETE') {
            if ($id <= 0) $this->fail(400, 'Service record id is required.');
            $this->store->deleteEquipmentService($id); $this->noContent(); return;
        }
        $this->fail(405, 'That method is not allowed.');
    }

    private function handleEquipmentHistory(string $method, int $id): void
    {
        if ($method === 'GET') {
            $equipment = isset($_GET['equipment']) && $_GET['equipment'] !== '' ? (int) $_GET['equipment'] : null;
            $this->respond($this->store->equipmentHistory($equipment)); return;
        }
        if ($method === 'POST') { $this->respond($this->store->createEquipmentHistory($this->body()), 201); return; }
        if ($method === 'DELETE') {
            if ($id <= 0) $this->fail(400, 'History entry id is required.');
            $this->store->deleteEquipmentHistory($id); $this->noContent(); return;
        }
        $this->fail(405, 'That method is not allowed.');
    }

    private function handleFuelStock(string $method, int $id): void
    {
        if ($method === 'GET') { $this->respond($this->store->fuelStock()); return; }
        if ($method === 'POST') { $this->respond($this->store->createFuelStock($this->body()), 201); return; }
        if ($method === 'PATCH') {
            if ($id <= 0) $this->fail(400, 'Fuel stock id is required.');
            $this->respond($this->store->updateFuelStock($id, $this->body())); return;
        }
        if ($method === 'DELETE') {
            if ($id <= 0) $this->fail(400, 'Fuel stock id is required.');
            $this->store->deleteFuelStock($id); $this->noContent(); return;
        }
        $this->fail(405, 'That method is not allowed.');
    }

    private function handleFuelRecords(string $method, int $id): void
    {
        if ($method === 'GET') {
            $equipment = isset($_GET['equipment']) && $_GET['equipment'] !== '' ? (int) $_GET['equipment'] : null;
            $stock = isset($_GET['fuel_stock']) && $_GET['fuel_stock'] !== '' ? (int) $_GET['fuel_stock'] : null;
            $from = isset($_GET['from']) && trim((string) $_GET['from']) !== '' ? trim((string) $_GET['from']) : null;
            $to = isset($_GET['to']) && trim((string) $_GET['to']) !== '' ? trim((string) $_GET['to']) : null;
            $this->respond($this->store->fuelRecords($equipment, $stock, $from, $to));
            return;
        }
        if ($method === 'POST') {
            $this->respond($this->store->createFuelRecord($this->body()), 201);
            return;
        }
        if ($method === 'DELETE') {
            if ($id <= 0) $this->fail(400, 'Fuel record id is required.');
            $this->store->deleteFuelRecord($id);
            $this->noContent();
            return;
        }
        $this->fail(405, 'That method is not allowed.');
    }

    private function handleEquipmentMeter(string $method, int $id): void
    {
        if ($method === 'GET') {
            $equipment = isset($_GET['equipment']) && $_GET['equipment'] !== '' ? (int) $_GET['equipment'] : null;
            $this->respond($this->store->equipmentMeterHistory($equipment));
            return;
        }
        if ($method === 'POST') {
            $this->respond($this->store->recordEquipmentMeter($this->body()), 201);
            return;
        }
        $this->fail(405, 'That method is not allowed.');
    }

    private function handleEquipmentAlerts(string $method): void
    {
        if ($method !== 'GET') {
            $this->fail(405, 'That method is not allowed.');
        }
        $today = isset($_GET['today']) && trim((string) $_GET['today']) !== '' ? trim((string) $_GET['today']) : null;
        $this->respond($this->store->equipmentAlerts($today));
    }

    private function handleEquipmentReport(string $method): void
    {
        if ($method !== 'GET') {
            $this->fail(405, 'That method is not allowed.');
        }
        $from = isset($_GET['from']) && trim((string) $_GET['from']) !== '' ? trim((string) $_GET['from']) : null;
        $to = isset($_GET['to']) && trim((string) $_GET['to']) !== '' ? trim((string) $_GET['to']) : null;
        $this->respond($this->store->equipmentReport($from, $to));
    }

    private function sensorQueryText(string $key): ?string
    {
        $value = $_GET[$key] ?? null;
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_scalar($value)) {
            $this->fail(400, 'Use a valid query value.');
        }
        $text = trim((string) $value);
        return $text === '' ? null : $text;
    }

    private function sensorQueryLimit(int $default = 200): int
    {
        $raw = $this->sensorQueryText('limit');
        if ($raw === null) {
            return $default;
        }
        if (!ctype_digit($raw) || (int) $raw < 1 || (int) $raw > 1000) {
            $this->fail(400, 'Use a limit from 1 to 1000.');
        }
        return (int) $raw;
    }

    private function sensorQueryId(): ?int
    {
        $raw = $_GET['sensor'] ?? null;
        if ($raw === null || $raw === '') {
            $raw = $_GET['sensor_id'] ?? null;
        }
        if ($raw === null || $raw === '') {
            return null;
        }
        if (!is_scalar($raw) || !ctype_digit(trim((string) $raw)) || (int) $raw <= 0) {
            $this->fail(400, 'Sensor id must be a positive number.');
        }
        return (int) $raw;
    }

    private function handleSensors(string $method, int $id): void
    {
        if ($method === 'GET') { $this->respond($this->store->sensors()); return; }
        if ($method === 'POST') { $this->respond($this->store->createSensor($this->body()), 201); return; }
        if ($method === 'PATCH') {
            if ($id <= 0) $this->fail(400, 'Sensor id is required.');
            $this->respond($this->store->updateSensor($id, $this->body())); return;
        }
        if ($method === 'DELETE') {
            if ($id <= 0) $this->fail(400, 'Sensor id is required.');
            $this->store->deleteSensor($id); $this->noContent(); return;
        }
        $this->fail(405, 'That method is not allowed.');
    }

    private function handleSensorReadings(string $method, int $id): void
    {
        if ($method === 'GET') {
            $sensorId = $this->sensorQueryId();
            $deviceId = $this->sensorQueryText('device_id');
            $from = $this->sensorQueryText('from');
            $to = $this->sensorQueryText('to');
            $limit = $this->sensorQueryLimit();
            $this->respond($this->store->sensorReadings($sensorId, $deviceId, $from, $to, $limit)); return;
        }
        if ($method === 'POST') {
            $body = $this->body();
            $key = trim((string) ($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? $_SERVER['HTTP_X_IDEMPOTENCY_KEY'] ?? ''));
            if ($key === '' && array_key_exists('idempotency_key', $body) && $body['idempotency_key'] !== null) {
                if (!is_string($body['idempotency_key'])) {
                    $this->fail(400, 'Use letters, numbers, dots, dashes, colons or underscores for the idempotency key.');
                }
                $key = trim($body['idempotency_key']);
            }
            if ($key !== '' && !preg_match('/^[A-Za-z0-9._:-]{1,120}$/', $key)) {
                $this->fail(400, 'Use letters, numbers, dots, dashes, colons or underscores for the idempotency key.');
            }
            $result = $this->store->createSensorReadings($body, $key === '' ? null : $key);
            $this->respond($result, ($result['duplicate'] ?? false) === true ? 200 : 201);
            return;
        }
        $this->fail(405, 'That method is not allowed.');
    }

    private function handleSensorThresholds(string $method, int $id): void
    {
        if ($method === 'GET') {
            $sensorId = $this->sensorQueryId();
            $this->respond($this->store->sensorThresholds($sensorId)); return;
        }
        if ($method === 'POST') {
            $result = $this->store->saveSensorThreshold($this->body());
            $this->respond($result['threshold'], $result['created'] ? 201 : 200);
            return;
        }
        if ($method === 'DELETE') {
            if ($id <= 0) $this->fail(400, 'Threshold id is required.');
            $this->store->deleteSensorThreshold($id); $this->noContent(); return;
        }
        $this->fail(405, 'That method is not allowed.');
    }

    private function handleSensorAlerts(string $method, int $id): void
    {
        if ($method === 'PATCH') {
            if ($id <= 0) {
                $this->fail(400, 'Sensor alert id is required.');
            }
            $this->respond($this->store->updateSensorAlert($id, $this->body()));
            return;
        }
        if ($method !== 'GET') {
            $this->fail(405, 'That method is not allowed.');
        }
        $sensorId = $this->sensorQueryId();
        $statusRaw = $this->sensorQueryText('status');
        $status = $statusRaw === null ? 'open' : strtolower($statusRaw);
        if (!in_array($status, ['open', 'resolved', 'all'], true)) {
            $this->fail(400, 'Use status open, resolved or all.');
        }
        $limit = $this->sensorQueryLimit();
        $this->respond($this->store->sensorAlerts($sensorId, $status, $limit));
    }

    private function handleTreatmentRules(string $method, int $id): void
    {
        if ($method === 'GET') {
            $this->respond($this->store->treatmentRules());
            return;
        }
        if ($method === 'POST') {
            $this->respond($this->store->createTreatmentRule($this->body()), 201);
            return;
        }
        if ($method === 'DELETE') {
            if ($id <= 0) {
                $this->fail(400, 'Rule id is required.');
            }
            $this->store->deleteTreatmentRule($id);
            $this->noContent();
            return;
        }
        $this->fail(405, 'That method is not allowed.');
    }

    private function handleAnimalMovements(string $method, int $id): void
    {
        if ($method === 'GET') {
            $animal = isset($_GET['animal']) ? (int) $_GET['animal'] : null;
            [$page, $perPage] = $this->pageArgs();
            $this->respond($this->store->animalMovements($animal, $page, $perPage));
            return;
        }
        if ($method === 'POST') {
            $this->respond($this->store->createAnimalMovement($this->body()), 201);
            return;
        }
        if ($method === 'PATCH') {
            if ($id <= 0) {
                $this->fail(400, 'Movement id is required.');
            }
            $this->respond($this->store->updateAnimalMovement($id, $this->body()));
            return;
        }
        if ($method === 'DELETE') {
            if ($id <= 0) {
                $this->fail(400, 'Movement id is required.');
            }
            $this->store->deleteAnimalMovement($id);
            $this->noContent();
            return;
        }
        $this->fail(405, 'That method is not allowed.');
    }

    private function handleRainfall(string $method, int $id): void
    {
        if ($method === 'GET') {
            $area = isset($_GET['area']) && $_GET['area'] !== '' ? (int) $_GET['area'] : null;
            if (($_GET['summary'] ?? '') === '1') {
                $since = isset($_GET['since']) ? (string) $_GET['since'] : null;
                $this->respond($this->store->rainfallSummary($area, $since));
                return;
            }
            [$page, $perPage] = $this->pageArgs();
            $this->respond($this->store->rainfall(
                $area,
                isset($_GET['from']) ? (string) $_GET['from'] : null,
                isset($_GET['to']) ? (string) $_GET['to'] : null,
                $page,
                $perPage,
            ));
            return;
        }
        if ($method === 'POST') {
            $this->respond($this->store->createRainfall($this->body()), 201);
            return;
        }
        if ($method === 'PATCH') {
            if ($id <= 0) {
                $this->fail(400, 'Rain record id is required.');
            }
            $this->respond($this->store->updateRainfall($id, $this->body()));
            return;
        }
        if ($method === 'DELETE') {
            if ($id <= 0) {
                $this->fail(400, 'Rain record id is required.');
            }
            $this->store->deleteRainfall($id);
            $this->noContent();
            return;
        }
        $this->fail(405, 'That method is not allowed.');
    }

    private function handleEditLocks(string $method, int $id): void
    {
        if ($method === 'GET') {
            $this->respond($this->store->editLocks());
            return;
        }
        if ($method === 'POST') {
            $body = $this->body();
            $featureId = (int) ($body['feature_id'] ?? 0);
            if ($featureId <= 0) {
                $this->fail(400, 'Area id is required.');
            }
            $this->respond($this->store->acquireEditLock($featureId), 201);
            return;
        }
        if ($method === 'DELETE') {
            $body = $this->body();
            $featureId = $id > 0 ? $id : (int) ($body['feature_id'] ?? 0);
            if ($featureId <= 0) {
                $this->fail(400, 'Area id is required.');
            }
            $force = ($body['force'] ?? false) === true || ($_GET['force'] ?? '') === '1';
            $role = (string) ($this->user['role'] ?? '');
            if ($force && !in_array($role, ['manager', 'owner', 'admin'], true)) {
                $this->fail(403, 'Only a manager can unlock an area locked by another person.', 'forbidden_role');
            }
            $this->respond($this->store->releaseEditLock($featureId, $force));
            return;
        }
        $this->fail(405, 'That method is not allowed.');
    }

    private function handleGardenPlantings(string $method, int $id): void
    {
        if ($method === 'GET') {
            $feature = isset($_GET['feature']) && $_GET['feature'] !== '' ? (int) $_GET['feature'] : null;
            $status = isset($_GET['status']) ? (string) $_GET['status'] : null;
            $this->respond($this->store->gardenPlantings($feature, $status));
            return;
        }
        if ($method === 'POST') {
            $this->respond($this->store->createGardenPlanting($this->body()), 201);
            return;
        }
        if ($method === 'PATCH') {
            if ($id <= 0) {
                $this->fail(400, 'Planting id is required.');
            }
            $this->respond($this->store->updateGardenPlanting($id, $this->body()));
            return;
        }
        if ($method === 'DELETE') {
            if ($id <= 0) {
                $this->fail(400, 'Planting id is required.');
            }
            $this->store->deleteGardenPlanting($id);
            $this->noContent();
            return;
        }
        $this->fail(405, 'That method is not allowed.');
    }

    private function handleGardenHarvests(string $method, int $id): void
    {
        if ($method === 'GET') {
            $planting = isset($_GET['planting']) && $_GET['planting'] !== '' ? (int) $_GET['planting'] : null;
            $feature = isset($_GET['feature']) && $_GET['feature'] !== '' ? (int) $_GET['feature'] : null;
            $from = isset($_GET['from']) ? (string) $_GET['from'] : null;
            $to = isset($_GET['to']) ? (string) $_GET['to'] : null;
            $this->respond($this->store->gardenHarvests($planting, $feature, $from, $to));
            return;
        }
        if ($method === 'POST') {
            $this->respond($this->store->createGardenHarvest($this->body()), 201);
            return;
        }
        if ($method === 'PATCH') {
            if ($id <= 0) {
                $this->fail(400, 'Harvest log id is required.');
            }
            $this->respond($this->store->updateGardenHarvest($id, $this->body()));
            return;
        }
        if ($method === 'DELETE') {
            if ($id <= 0) {
                $this->fail(400, 'Harvest log id is required.');
            }
            $this->store->deleteGardenHarvest($id);
            $this->noContent();
            return;
        }
        $this->fail(405, 'That method is not allowed.');
    }

    private function handlePlantTypes(string $method, int $id): void
    {
        if ($method === 'GET') {
            $this->respond($this->store->plantTypes());
            return;
        }
        $isManager = $this->access->mode() === 'open' || ($this->user['role'] ?? '') === 'manager';
        $actor = trim((string) ($this->user['name'] ?? $this->user['username'] ?? ''));
        if ($method === 'POST') {
            if ($isManager) {
                $this->respond($this->store->createPlantType($this->body()), 201);
                return;
            }
            $change = $this->store->submitPlantTypeChange('create', 0, $this->body(), $actor);
            $this->respond(['pending' => true, 'change' => $change], 202);
            return;
        }
        if ($method === 'PATCH') {
            if ($id <= 0) {
                $this->fail(400, 'Plant type id is required.');
            }
            if ($isManager) {
                $this->respond($this->store->updatePlantType($id, $this->body()));
                return;
            }
            $change = $this->store->submitPlantTypeChange('update', $id, $this->body(), $actor);
            $this->respond(['pending' => true, 'change' => $change], 202);
            return;
        }
        if ($method === 'DELETE') {
            if ($id <= 0) {
                $this->fail(400, 'Plant type id is required.');
            }
            if ($isManager) {
                $this->store->deletePlantType($id);
                $this->noContent();
                return;
            }
            $change = $this->store->submitPlantTypeChange('delete', $id, [], $actor);
            $this->respond(['pending' => true, 'change' => $change], 202);
            return;
        }
        $this->fail(405, 'That method is not allowed.');
    }

    private function handlePlantGroups(string $method, int $id): void
    {
        if ($method === 'GET') {
            $this->respond($this->store->plantGroups());
            return;
        }
        $isManager = $this->access->mode() === 'open' || ($this->user['role'] ?? '') === 'manager';
        $actor = trim((string) ($this->user['name'] ?? $this->user['username'] ?? ''));
        if ($method === 'POST') {
            if ($isManager) {
                $this->respond($this->store->createPlantGroup($this->body()), 201);
                return;
            }
            $change = $this->store->submitPlantGroupChange('create', 0, $this->body(), $actor);
            $this->respond(['pending' => true, 'change' => $change], 202);
            return;
        }
        if ($method === 'PATCH') {
            if ($id <= 0) {
                $this->fail(400, 'Plant group id is required.');
            }
            if ($isManager) {
                $this->respond($this->store->updatePlantGroup($id, $this->body()));
                return;
            }
            $change = $this->store->submitPlantGroupChange('update', $id, $this->body(), $actor);
            $this->respond(['pending' => true, 'change' => $change], 202);
            return;
        }
        if ($method === 'DELETE') {
            if ($id <= 0) {
                $this->fail(400, 'Plant group id is required.');
            }
            if ($isManager) {
                $this->store->deletePlantGroup($id);
                $this->noContent();
                return;
            }
            $change = $this->store->submitPlantGroupChange('delete', $id, [], $actor);
            $this->respond(['pending' => true, 'change' => $change], 202);
            return;
        }
        $this->fail(405, 'That method is not allowed.');
    }

    private function handlePlantTypeChanges(string $method, int $id): void
    {
        $this->requireManager('Plants page');
        if ($method === 'GET') {
            $this->respond($this->store->plantTypeChanges());
            return;
        }
        if ($method === 'POST') {
            $body = $this->body();
            $changeId = $id > 0 ? $id : (int) ($body['id'] ?? 0);
            if ($changeId <= 0) {
                $this->fail(400, 'Plant change id is required.');
            }
            $decision = strtolower(trim((string) ($body['decision'] ?? 'approve')));
            if ($decision === 'reject') {
                $this->respond($this->store->rejectPlantTypeChange($changeId));
                return;
            }
            if ($decision !== 'approve') {
                $this->fail(400, 'Choose approve or reject.');
            }
            $this->respond($this->store->approvePlantTypeChange($changeId));
            return;
        }
        $this->fail(405, 'That method is not allowed.');
    }

    private function handleIrrigationZones(string $method, int $id): void
    {
        if ($method === 'GET') {
            $feature = isset($_GET['feature']) && $_GET['feature'] !== '' ? (int) $_GET['feature'] : null;
            $this->respond($this->store->irrigationZones($feature));
            return;
        }
        if ($method === 'POST') {
            $this->respond($this->store->createIrrigationZone($this->body()), 201);
            return;
        }
        if ($method === 'PATCH') {
            if ($id <= 0) {
                $this->fail(400, 'Irrigation zone id is required.');
            }
            $this->respond($this->store->updateIrrigationZone($id, $this->body()));
            return;
        }
        if ($method === 'DELETE') {
            if ($id <= 0) {
                $this->fail(400, 'Irrigation zone id is required.');
            }
            $this->store->deleteIrrigationZone($id);
            $this->noContent();
            return;
        }
        $this->fail(405, 'That method is not allowed.');
    }

    private function handleApiTokens(string $method, int $id): void
    {
        $this->requireManager('API tokens');
        if ($method === 'GET') {
            $this->respond($this->store->apiTokens());
            return;
        }
        if ($method === 'POST') {
            $body = $this->body();
            $createdBy = (string) ($this->user['name'] ?? $this->user['username'] ?? 'Manager');
            $expiresAt = isset($body['expires_at']) && $body['expires_at'] !== null ? (string) $body['expires_at'] : null;
            $this->respond($this->store->createApiToken(
                (string) ($body['label'] ?? ''),
                $createdBy,
                (string) ($body['scope'] ?? 'read'),
                $expiresAt
            ), 201);
            return;
        }
        if ($method === 'DELETE') {
            if ($id <= 0) {
                $body = $this->body();
                $id = (int) ($body['id'] ?? 0);
            }
            if ($id <= 0) {
                $this->fail(400, 'API token id is required.');
            }
            $this->store->revokeApiToken($id);
            $this->noContent();
            return;
        }
        $this->fail(405, 'That method is not allowed.');
    }

    private function handleWebhooks(string $method, int $id): void
    {
        $this->requireManager('webhooks');
        if ($method === 'GET') {
            $this->respond($this->store->webhooks());
            return;
        }
        if ($method === 'POST') {
            $this->respond($this->store->createWebhook($this->body()), 201);
            return;
        }
        if ($method === 'PATCH') {
            if ($id <= 0) {
                $this->fail(400, 'Webhook id is required.');
            }
            $this->respond($this->store->updateWebhook($id, $this->body()));
            return;
        }
        if ($method === 'DELETE') {
            if ($id <= 0) {
                $this->fail(400, 'Webhook id is required.');
            }
            $this->store->deleteWebhook($id);
            $this->noContent();
            return;
        }
        $this->fail(405, 'That method is not allowed.');
    }

    private function handleNotifications(string $method): void
    {
        if ($method === 'GET') {
            $this->respond($this->store->notificationStatus());
            return;
        }
        if ($method === 'POST') {
            $this->requireManager('notification alerts');
            $body = $this->body();
            $retry = !empty($body['retry_failed']);
            $channels = array_key_exists('channels', $body) ? $body['channels'] : null;
            if ($channels !== null && !is_array($channels)) {
                $this->fail(400, 'Choose webhook or email for the alert.');
            }
            $this->respond($this->store->sendNotifications(!empty($body['force']) || $retry, $channels, $retry));
            return;
        }
        $this->fail(405, 'That method is not allowed.');
    }

    private function handleMedicineReport(string $method): void
    {
        if ($method !== 'GET') {
            $this->fail(405, 'That method is not allowed.');
        }
        $this->respond($this->store->medicineReport(
            isset($_GET['from']) ? (string) $_GET['from'] : null,
            isset($_GET['to']) ? (string) $_GET['to'] : null,
            isset($_GET['species']) ? (string) $_GET['species'] : null,
            isset($_GET['medicine']) ? (string) $_GET['medicine'] : null,
        ));
    }

    private function handleHarvestReport(string $method): void
    {
        if ($method !== 'GET') {
            $this->fail(405, 'That method is not allowed.');
        }
        $this->respond($this->store->harvestReport(
            isset($_GET['from']) ? (string) $_GET['from'] : null,
            isset($_GET['to']) ? (string) $_GET['to'] : null,
            isset($_GET['crop']) ? (string) $_GET['crop'] : null,
            isset($_GET['season']) ? (string) $_GET['season'] : null,
            isset($_GET['compare']) ? (string) $_GET['compare'] : null,
        ));
    }

    private function handleRainReport(string $method): void
    {
        if ($method !== 'GET') {
            $this->fail(405, 'That method is not allowed.');
        }
        $this->respond($this->store->rainReport(
            isset($_GET['from']) ? (string) $_GET['from'] : null,
            isset($_GET['to']) ? (string) $_GET['to'] : null,
        ));
    }

    private function handleIssueReport(string $method): void
    {
        if ($method !== 'GET') {
            $this->fail(405, 'That method is not allowed.');
        }
        $this->respond($this->store->issueReport(
            isset($_GET['from']) ? (string) $_GET['from'] : null,
            isset($_GET['to']) ? (string) $_GET['to'] : null,
            isset($_GET['type']) ? (string) $_GET['type'] : null,
            isset($_GET['severity']) ? (string) $_GET['severity'] : null,
            isset($_GET['status']) ? (string) $_GET['status'] : null,
            isset($_GET['area']) && $_GET['area'] !== '' ? (int) $_GET['area'] : null,
        ));
    }

    private function handleWeather(string $method): void
    {
        if ($method !== 'GET') {
            $this->fail(405, 'That method is not allowed.');
        }
        $force = (string) ($_GET['refresh'] ?? '') === '1';
        if ($force && !$this->canRefreshWeather()) {
            $this->auditAccess(
                (string) ($this->user['username'] ?? ''), 'forbidden_role', 'weather refresh',
                $this->store->farmId(), $this->clientIp()
            );
            $this->fail(403, 'Only a manager can refresh the weather forecast.', 'forbidden_role');
        }
        $rawLat = isset($_GET['lat']) ? trim((string) $_GET['lat']) : '';
        $rawLng = isset($_GET['lng']) ? trim((string) $_GET['lng']) : '';
        if ($rawLat === '' && $rawLng === '') {
            $this->respond($this->store->weatherForecast(null, null, $force));
            return;
        }
        if ($rawLat === '' || $rawLng === '' || !is_numeric($rawLat) || !is_numeric($rawLng)) {
            $this->fail(400, 'Enter a valid latitude and longitude.');
        }
        $lat = (float) $rawLat;
        $lng = (float) $rawLng;
        if (!is_finite($lat) || !is_finite($lng) || abs($lat) > 90 || abs($lng) > 180) {
            $this->fail(400, 'Enter a valid latitude and longitude.');
        }
        $this->respond($this->store->weatherForecast($lat, $lng, $force));
    }

    private function handleWeatherSettings(string $method): void
    {
        if ($method === 'GET') {
            $this->respond($this->store->weatherSettings());
            return;
        }
        if ($method === 'POST' || $method === 'PATCH') {
            $body = $this->body();
            $settings = null;
            if (array_key_exists('provider', $body)) {
                $settings = $this->store->setWeatherProvider((string) $body['provider']);
            }
            if (array_key_exists('api_key', $body)) {
                $settings = $this->store->setWeatherApiKey((string) $body['api_key']);
            }
            if (array_key_exists('location', $body)) {
                $lat = isset($body['lat']) && is_numeric($body['lat']) ? (float) $body['lat'] : null;
                $lng = isset($body['lng']) && is_numeric($body['lng']) ? (float) $body['lng'] : null;
                $settings = $this->store->setWeatherLocation((string) $body['location'], $lat, $lng);
            }
            $this->respond($settings ?? $this->store->weatherSettings());
        }
        if ($method === 'DELETE') {
            $this->respond($this->store->setWeatherApiKey(''));
        }
        $this->fail(405, 'That method is not allowed.');
    }

    private function handleWeatherTest(string $method): void
    {
        if ($method !== 'POST') {
            $this->fail(405, 'That method is not allowed.');
        }
        $body = $this->body();
        $this->respond($this->store->testWeatherKey((string) ($body['api_key'] ?? '')));
    }

    private function handleWeatherLocationSearch(string $method): void
    {
        if ($method !== 'POST') {
            $this->fail(405, 'That method is not allowed.');
        }
        $body = $this->body();
        $this->respond($this->store->searchWeatherLocations((string) ($body['query'] ?? '')));
    }

    /** Page number and page size from the request, or null when not paged. */
    private function pageArgs(): array
    {
        $page = isset($_GET['page']) && $_GET['page'] !== '' ? max(1, (int) $_GET['page']) : null;
        $perPage = isset($_GET['per_page']) && $_GET['per_page'] !== '' ? (int) $_GET['per_page'] : null;
        if ($page === null && $perPage !== null) {
            $page = 1;
        }
        return [$page, $perPage];
    }

    private function body(): array
    {
        if ($this->bodyCache !== null) {
            return $this->bodyCache;
        }
        $raw = file_get_contents('php://input');
        if ($raw === false || trim($raw) === '') {
            return $this->bodyCache = [];
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new FarmStoreError(400, 'The request body must be JSON.');
        }
        return $this->bodyCache = $data;
    }

    private function respond(mixed $data, int $status = 200): never
    {
        $body = (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($this->opId !== '' && $status < 400 && ($_GET['preview'] ?? '') !== '1') {
            $this->store->saveClientOp($this->opId, $this->opResource, $status, $body);
        }
        if ($status < 400) {
            $this->finishWrite();
        }
        http_response_code($status);
        echo $body;
        exit;
    }

    private function finishWrite(): void
    {
        if (in_array($this->requestMethod, ['GET', 'HEAD'], true) || $this->revisionBumped) {
            return;
        }
        if (($_GET['preview'] ?? '') === '1') {
            return;
        }
        if (in_array($this->requestResource, [
            'auth', 'share', 'changes', 'storage', 'auth-log', 'sessions', 'calendar',
            'api-tokens', 'webhooks', 'notifications', 'weather-settings', 'weather-test', 'weather-location-search',
        ], true)) {
            return;
        }
        $this->revisionBumped = true;
        try {
            $this->store->bumpChangeRevision($this->store->farmId());
        } catch (Throwable) {
            /* the saved change still stands when the feed counter fails */
        }
        try {
            $this->store->fireWebhooks($this->requestResource, $this->requestMethod);
        } catch (Throwable) {
            /* a webhook failure must not undo a saved change */
        }
    }

    private function respondCached(array $cached): never
    {
        $status = (int) ($cached['status'] ?? 200);
        http_response_code($status);
        if ($status !== 204) {
            echo (string) ($cached['body'] ?? '');
        }
        exit;
    }

    private function fail(int $status, string $message, string $code = '', array $details = []): never
    {
        http_response_code($status);
        $body = array_merge($details, ['error' => $message]);
        if ($code !== '') {
            $body['code'] = $code;
        }
        echo json_encode($body, JSON_UNESCAPED_SLASHES);
        exit;
    }

    private function noContent(): never
    {
        if ($this->opId !== '') {
            $this->store->saveClientOp($this->opId, $this->opResource, 204, '');
        }
        $this->finishWrite();
        http_response_code(204);
        exit;
    }
}
