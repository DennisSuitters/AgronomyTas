<?php
declare(strict_types=1);

/*
 * Fetch live readings from Sensor.Community and post them to the sensor API.
 * Run: php bin/sensor-community-test.php --url=http://127.0.0.1:8790 --token=TOKEN
 * Set FARM_URL and FARM_SENSOR_TOKEN instead of --url and --token.
 * Optional: --country=DE --limit=3
 * The token needs write scope. The script registers each device with POST sensors
 * when it is new, then posts one reading with an Idempotency-Key made from the
 * Sensor.Community reading id. Run it again to check that no new rows are added.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Run this check from the command line.\n");
}

$options = getopt('', ['url:', 'token:', 'country:', 'limit:']);
$base = rtrim(trim((string) ($options['url'] ?? getenv('FARM_URL') ?: 'http://127.0.0.1:8790')), '/');
$token = trim((string) ($options['token'] ?? getenv('FARM_SENSOR_TOKEN') ?: ''));
$country = strtoupper(trim((string) ($options['country'] ?? getenv('FARM_SENSOR_COUNTRY') ?: 'DE')));
$limitRaw = trim((string) ($options['limit'] ?? getenv('FARM_SENSOR_LIMIT') ?: '3'));

if ($token === '') {
    fwrite(STDERR, "Set --token or FARM_SENSOR_TOKEN to a write API token.\n");
    exit(1);
}
if (!preg_match('/^[A-Z]{2}$/', $country)) {
    fwrite(STDERR, "Use a two-letter country code, such as DE.\n");
    exit(1);
}
if (!ctype_digit($limitRaw) || (int) $limitRaw < 1 || (int) $limitRaw > 20) {
    fwrite(STDERR, "Use a limit from 1 to 20.\n");
    exit(1);
}
$limit = (int) $limitRaw;

/**
 * Send one HTTP request and return [status, decoded body or null, raw body].
 */
function sensorTestRequest(string $method, string $url, array $headers = [], ?array $body = null): array
{
    if (!function_exists('curl_init')) {
        throw new RuntimeException('The PHP curl extension is needed for this check.');
    }
    $ch = curl_init($url);
    $headerList = $headers;
    if ($body !== null) {
        $headerList[] = 'Content-Type: application/json';
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headerList,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_USERAGENT => 'AgronomyTas sensor test',
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
    $raw = curl_exec($ch);
    $error = curl_error($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($raw === false) {
        throw new RuntimeException('Request failed: ' . $error);
    }
    $decoded = json_decode((string) $raw, true);
    return [$status, is_array($decoded) ? $decoded : null, (string) $raw];
}

try {
    $source = 'https://data.sensor.community/airrohr/v1/filter/country=' . rawurlencode($country);
    [$sourceStatus, $items, $rawSource] = sensorTestRequest('GET', $source);
    if ($sourceStatus !== 200 || !is_array($items)) {
        throw new RuntimeException('Sensor.Community returned HTTP ' . $sourceStatus . '. ' . substr($rawSource, 0, 200));
    }

    $unitsByMetric = [
        'P0' => 'ug/m3',
        'P1' => 'ug/m3',
        'P2' => 'ug/m3',
        'temperature' => 'C',
        'humidity' => '%',
    ];
    $api = $base . '/api.php?resource=';
    $auth = ['X-Farm-API-Token: ' . $token];
    $sent = 0;
    $failed = 0;

    foreach ($items as $item) {
        if ($sent >= $limit) {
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
        $time = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', trim((string) ($item['timestamp'] ?? '')), new DateTimeZone('UTC'));
        if ($time === false) {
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
        $units = array_intersect_key($unitsByMetric, $values);
        $sensorBody = [
            'device_id' => $deviceId,
            'name' => 'Sensor.Community ' . $sourceSensorId,
            'sensor_type' => 'general',
            'location' => 'Sensor.Community ' . $country,
            'units' => $units,
            'notes' => 'Imported from Sensor.Community by bin/sensor-community-test.php.',
        ];
        [$sensorStatus, $sensorData, $rawSensor] = sensorTestRequest('POST', $api . 'sensors', $auth, $sensorBody);
        if ($sensorStatus !== 201 && !($sensorStatus === 409 && ($sensorData['code'] ?? '') === 'device_exists')) {
            throw new RuntimeException('Could not register sensor ' . $deviceId . ': HTTP ' . $sensorStatus . '. ' . substr($rawSensor, 0, 200));
        }

        $readingBody = [
            'device_id' => $deviceId,
            'recorded_at' => $time->format('Y-m-d\TH:i:s\Z'),
            'values' => $values,
        ];
        $headers = array_merge($auth, ['Idempotency-Key: sc-' . $sourceSensorId . '-' . $readingId]);
        [$readStatus, $readData, $rawRead] = sensorTestRequest('POST', $api . 'sensor-readings', $headers, $readingBody);
        if ($readStatus === 201 || $readStatus === 200) {
            $sent += 1;
            $kind = ($readData['duplicate'] ?? false) === true ? 'duplicate' : 'created';
            echo $deviceId . ' ' . $time->format('Y-m-d\TH:i:s\Z') . ': ' . $kind . "\n";
            continue;
        }
        $failed += 1;
        fwrite(STDERR, $deviceId . ': HTTP ' . $readStatus . '. ' . substr($rawRead, 0, 200) . "\n");
    }

    if ($sent === 0) {
        throw new RuntimeException('No usable readings were found in the Sensor.Community response.');
    }
    echo 'Done: ' . $sent . ' reading(s) sent, ' . $failed . " failed.\n";
    exit($failed > 0 ? 1 : 0);
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
