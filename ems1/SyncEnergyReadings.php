<?php


date_default_timezone_set('Asia/Kolkata');
ini_set('display_errors', 1);
error_reporting(E_ALL);
header('Content-Type: application/json');

// ── Guard: only allow this to run from CLI (cron), or over the web
// with the correct ?key=... — change this to your own secret. ──
const SYNC_SECRET_KEY = 'CHANGE_ME_TO_A_LONG_RANDOM_STRING';

$isCli = (php_sapi_name() === 'cli');
if (!$isCli) {
    $providedKey = $_GET['key'] ?? '';
    if (!hash_equals(SYNC_SECRET_KEY, $providedKey)) {
        http_response_code(403);
        die(json_encode(['status' => false, 'error' => 'Forbidden']));
    }
}

// ── DB connection ──
$conn = new mysqli('localhost', 'u944310928_ems', '9pv6A@xv4U*V8a2', 'u944310928_ems');
if ($conn->connect_error) {
    die(json_encode(['status' => false, 'error' => 'DB connection failed: ' . $conn->connect_error]));
}
$conn->set_charset('utf8mb4');

// ── Config ──
const FIREBASE_BASE_URL = 'https://disag-energy-default-rtdb.asia-southeast1.firebasedatabase.app';

// Only pull logs from this point onward (defaults to start of today,
// UTC-vs-local doesn't matter much here since we compare ms epoch).
// Pass ?since=2026-01-01 to backfill older history manually.
$sinceParam = $_GET['since'] ?? null;
$sinceMs = $sinceParam
    ? strtotime($sinceParam . ' 00:00:00') * 1000
    : strtotime(date('Y-m-d') . ' 00:00:00') * 1000;

// Optionally sync just one device: ?device=D8BCC1B43F70
$onlyUid = $_GET['device'] ?? ($argv[1] ?? null);

// ── Helpers ──
function normalizeEpoch($ts) {
    if ($ts === null || $ts === '') return null;
    if (!is_numeric($ts)) return null;
    $n = (float) $ts;
    if ($n <= 0) return null;
    // Some devices send seconds instead of milliseconds.
    return $n < 10000000000 ? (int) ($n * 1000) : (int) $n;
}

function numOrNull($v) {
    return is_numeric($v) ? (float) $v : null;
}

function fetchJson($url) {
    $ctx = stream_context_create(['http' => ['timeout' => 20]]);
    $raw = @file_get_contents($url, false, $ctx);
    if ($raw === false) return null;
    $data = json_decode($raw, true);
    return $data;
}

// ── Load registered devices ──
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
    die(json_encode(['status' => true, 'message' => 'No registered devices to sync.', 'devices_synced' => 0, 'total_inserted' => 0]));
}

$insertStmt = $conn->prepare(
    "INSERT IGNORE INTO energy_readings
        (energy_device_id, voltage, current, power, energy, recorded_at, source, created_at, updated_at)
     VALUES (?, ?, ?, ?, ?, ?, 'firebase_sync', NOW(), NOW())"
);
if (!$insertStmt) {
    die(json_encode(['status' => false, 'error' => 'Prepare failed: ' . $conn->error]));
}

$summary = [];
$totalInserted = 0;

foreach ($devices as $device) {
    $uid = $device['device_uid'];
    $url = FIREBASE_BASE_URL . '/devices/' . rawurlencode($uid) . '/logs.json';
    $logs = fetchJson($url);

    $inserted = 0;

    if (is_array($logs)) {
        foreach ($logs as $log) {
            if (!is_array($log)) continue;

            $tsRaw = $log['ts'] ?? $log['timestamp'] ?? $log['lastSeen'] ?? null;
            $tsMs  = normalizeEpoch($tsRaw);
            if (!$tsMs || $tsMs < $sinceMs) continue;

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

    $summary[] = ['device_uid' => $uid, 'name' => $device['name'], 'inserted' => $inserted];
    $totalInserted += $inserted;
}

$insertStmt->close();
$conn->close();

echo json_encode([
    'status'         => true,
    'devices_synced' => count($devices),
    'total_inserted' => $totalInserted,
    'details'        => $summary,
], JSON_PRETTY_PRINT);