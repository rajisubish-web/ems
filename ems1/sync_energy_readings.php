<?php
/**
 * sync_energy_readings.php
 * Filename must stay exactly this — lowercase, underscores.
 *
 * Sync behaviour (auto, no params needed):
 *   - For each registered device, checks the latest `recorded_at`
 *     already stored in energy_readings for it.
 *   - If none exist yet (first run), pulls ALL logs from Firebase
 *     for that device (full backfill).
 *   - If some already exist, only pulls logs newer than the latest
 *     stored one (fast incremental sync — safe to run every few
 *     minutes via cron).
 *   - ?since=YYYY-MM-DD forces a manual override (ignore what's
 *     already in the DB, pull from that date onward instead).
 */

date_default_timezone_set('Asia/Kolkata');
ini_set('display_errors', 1);
error_reporting(E_ALL);
header('Content-Type: application/json');

const SYNC_SECRET_KEY = 'disagenergy2026';

$isCli = (php_sapi_name() === 'cli');
if (!$isCli) {
    $providedKey = $_GET['key'] ?? '';
    if (!hash_equals(SYNC_SECRET_KEY, $providedKey)) {
        http_response_code(403);
        die(json_encode(['status' => false, 'error' => 'Forbidden']));
    }
}

$conn = new mysqli('localhost', 'u944310928_ems', '9pv6A@xv4U*V8a2', 'u944310928_ems');
if ($conn->connect_error) {
    die(json_encode(['status' => false, 'error' => 'DB connection failed: ' . $conn->connect_error]));
}
$conn->set_charset('utf8mb4');

const FIREBASE_BASE_URL = 'https://disag-energy-default-rtdb.asia-southeast1.firebasedatabase.app';

// Manual override only — if not passed, each device figures out its
// own "since" from what's already in the DB (see below).
$sinceParamMs = null;
if (isset($_GET['since']) && $_GET['since'] !== '') {
    $sinceParamMs = strtotime($_GET['since'] . ' 00:00:00') * 1000;
}

$onlyUid = $_GET['device'] ?? ($argv[1] ?? null);

function normalizeEpoch($ts) {
    if ($ts === null || $ts === '') return null;
    if (!is_numeric($ts)) return null;
    $n = (float) $ts;
    if ($n <= 0) return null;
    return $n < 10000000000 ? (int) ($n * 1000) : (int) $n;
}

function numOrNull($v) {
    return is_numeric($v) ? (float) $v : null;
}

function fetchJson($url) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_FOLLOWLOCATION => true,
    ]);
    $raw = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($raw === false) {
        return ['data' => null, 'debug' => "cURL error: {$curlError}"];
    }
    if ($httpCode < 200 || $httpCode >= 300) {
        return ['data' => null, 'debug' => "HTTP {$httpCode} from Firebase. Body: " . substr($raw, 0, 300)];
    }
    $data = json_decode($raw, true);
    if ($data === null && json_last_error() !== JSON_ERROR_NONE) {
        return ['data' => null, 'debug' => 'JSON decode failed: ' . json_last_error_msg() . '. Raw: ' . substr($raw, 0, 300)];
    }
    if ($data === null) {
        return ['data' => null, 'debug' => 'Firebase returned null (no logs at this path yet).'];
    }
    return ['data' => $data, 'debug' => null];
}

$devicesResult = $onlyUid
    ? mysqli_query($conn, "SELECT id, device_uid, name FROM energy_devices WHERE device_uid = '" . $conn->real_escape_string($onlyUid) . "'")
    : mysqli_query($conn, "SELECT id, device_uid, name FROM energy_devices");

if (!$devicesResult) {
    die(json_encode(['status' => false, 'error' => 'Query failed: ' . $conn->error]));
}

$devices = [];
while ($row = $devicesResult->fetch_assoc()) {
    $devices[] = $row;
}

if (empty($devices)) {
    die(json_encode([
        'status'         => true,
        'message'        => 'No registered devices found.',
        'devices_synced' => 0,
        'total_inserted' => 0,
    ]));
}

$insertStmt = $conn->prepare(
    "INSERT IGNORE INTO energy_readings
        (energy_device_id, voltage, current, power, energy, recorded_at, source, created_at, updated_at)
     VALUES (?, ?, ?, ?, ?, ?, 'firebase_sync', NOW(), NOW())"
);
if (!$insertStmt) {
    die(json_encode(['status' => false, 'error' => 'Prepare failed: ' . $conn->error]));
}

$maxStmt = $conn->prepare(
    "SELECT MAX(recorded_at) AS max_ts FROM energy_readings WHERE energy_device_id = ?"
);

$summary = [];
$totalInserted = 0;

foreach ($devices as $device) {
    $uid = $device['device_uid'];

    // Work out this device's "since" cutoff.
    if ($sinceParamMs !== null) {
        $sinceMs   = $sinceParamMs;
        $sinceMode = 'manual override';
    } else {
        $maxStmt->bind_param('i', $device['id']);
        $maxStmt->execute();
        $maxRow = $maxStmt->get_result()->fetch_assoc();
        if (!empty($maxRow['max_ts'])) {
            $sinceMs   = strtotime($maxRow['max_ts']) * 1000;
            $sinceMode = 'incremental (after last stored reading)';
        } else {
            $sinceMs   = 0; // no readings yet → full backfill
            $sinceMode = 'full backfill (first sync for this device)';
        }
    }

    $url = FIREBASE_BASE_URL . '/devices/' . rawurlencode($uid) . '/logs.json';
    $fetch = fetchJson($url);
    $logs = $fetch['data'];

    $inserted = 0;
    $scanned  = 0;

    if (is_array($logs)) {
        foreach ($logs as $log) {
            if (!is_array($log)) continue;
            $scanned++;

            $tsRaw = $log['ts'] ?? $log['timestamp'] ?? $log['lastSeen'] ?? null;
            $tsMs  = normalizeEpoch($tsRaw);
            if (!$tsMs || $tsMs <= $sinceMs) continue;

            $voltage = numOrNull($log['voltage'] ?? $log['v'] ?? null);
            $current = numOrNull($log['current'] ?? $log['c'] ?? null);
            $power   = numOrNull($log['power']   ?? $log['p'] ?? null);
            $energy  = numOrNull($log['energy']  ?? $log['e'] ?? null);
            $recordedAt = date('Y-m-d H:i:s', (int) ($tsMs / 1000));

            $insertStmt->bind_param(
                'idddds',
                $device['id'], $voltage, $current, $power, $energy, $recordedAt
            );
            if ($insertStmt->execute() && $conn->affected_rows > 0) {
                $inserted++;
            }
        }
    }

    $summary[] = [
        'device_uid'   => $uid,
        'name'         => $device['name'],
        'since_mode'   => $sinceMode,
        'since'        => date('Y-m-d H:i:s', (int) ($sinceMs / 1000)),
        'logs_scanned' => $scanned,
        'inserted'     => $inserted,
        'debug'        => $fetch['debug'],
    ];
    $totalInserted += $inserted;
}

$insertStmt->close();
$maxStmt->close();
$conn->close();

echo json_encode([
    'status'         => true,
    'devices_synced' => count($devices),
    'total_inserted' => $totalInserted,
    'details'        => $summary,
], JSON_PRETTY_PRINT);