<?php
date_default_timezone_set('Asia/Kolkata');
ini_set('display_errors', 1);
error_reporting(E_ALL);

$conn = new mysqli('localhost', 'u944310928_ems', 'Disag@2026', 'u944310928_ems');
if ($conn->connect_error) {
    die(json_encode(['status' => false, 'error' => 'DB connection failed: ' . $conn->connect_error]));
}
$conn->set_charset('utf8mb4');

$firebaseUrl = 'https://disag-ams-default-rtdb.asia-southeast1.firebasedatabase.app/devices.json';
$ctx  = stream_context_create(['http' => ['timeout' => 15]]);
$json = @file_get_contents($firebaseUrl, false, $ctx);

if ($json === false) {
    die(json_encode(['status' => false, 'error' => 'Firebase fetch failed']));
}

$data = json_decode($json, true);
if (!is_array($data)) {
    die(json_encode(['status' => false, 'error' => 'Invalid Firebase response']));
}

// ✅ device_uid + fingerprint_id കൊണ്ട് correct user find ചെയ്യുക (id കൂടി എടുക്കുന്നു)
$stmtUser = $conn->prepare("
    SELECT id, username, serialnumber, device_branch, device_dep
    FROM users
    WHERE fingerprint_id = ?
      AND device_uid = ?
      AND del_fingerid = 0
    LIMIT 1
");

$stmtDupIn = $conn->prepare("
    SELECT id FROM users_logs
    WHERE fingerprint_id = ?
      AND device_uid = ?
      AND checkindate = ?
      AND timein = ?
    LIMIT 1
");

$stmtDupOut = $conn->prepare("
    SELECT id FROM users_logs
    WHERE fingerprint_id = ?
      AND device_uid = ?
      AND checkindate = ?
      AND timeout = ?
    LIMIT 1
");

$stmtMatchIn = $conn->prepare("
    SELECT id FROM users_logs
    WHERE fingerprint_id = ?
      AND device_uid = ?
      AND checkindate = ?
      AND timein != '00:00:00'
      AND (timeout = '00:00:00' OR timeout IS NULL)
    ORDER BY id DESC
    LIMIT 1
");

// ✅ user_id കൂടി insert ചെയ്യുന്നു
$stmtIn = $conn->prepare("
    INSERT INTO users_logs
    (username, user_id, serialnumber, fingerprint_id, device_uid, device_branch, device_dep, checkindate, timein, timeout, fingerout)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, '00:00:00', 0)
");

$stmtOut = $conn->prepare("
    UPDATE users_logs
    SET timeout = ?, fingerout = 1
    WHERE fingerprint_id = ?
      AND device_uid = ?
      AND checkindate = ?
    ORDER BY id DESC
    LIMIT 1
");

foreach ([$stmtUser, $stmtDupIn, $stmtDupOut, $stmtMatchIn, $stmtIn, $stmtOut] as $s) {
    if (!$s) die(json_encode(['status' => false, 'error' => 'Prepare failed: ' . $conn->error]));
}

$total   = 0;
$skipped = 0;
$errors  = [];

$conn->begin_transaction();

try {
    foreach ($data as $deviceUid => $device) {

        if (!isset($device['logs']) || !is_array($device['logs'])) continue;

        $fbBranch = $device['info']['location'] ?? $device['status']['location'] ?? '';
        $fbDep    = $device['info']['name']     ?? $device['status']['name']     ?? '';

        foreach ($device['logs'] as $firebaseKey => $log) {

            $fingerId = intval($log['FingerID'] ?? 0);
            if (!$fingerId) { $skipped++; continue; }

            $direction = strtoupper(trim($log['direction'] ?? 'IN'));
            if (!in_array($direction, ['IN', 'OUT'])) { $skipped++; continue; }

            // ✅ Firebase date നിർബന്ധം — ഇല്ലെങ്കിൽ / തെറ്റായ format ആണെങ്കിൽ skip ചെയ്യുക.
            // ഇപ്പോൾ ഇന്നത്തെ date-ലേക്ക് fallback ചെയ്യുന്നത് ഒഴിവാക്കുന്നു.
            $date = trim((string) ($log['date'] ?? ''));
            if ($date === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                $errors[] = "Skipped: missing/invalid date for fp=$fingerId dev=$deviceUid key=$firebaseKey";
                $skipped++;
                continue;
            }

            $timestamp = intval($log['timestamp'] ?? 0);
            if ($timestamp <= 0) {
                // timestamp ഇല്ലാത്ത log ന് server time വച്ച് ഊഹിക്കുന്നത് ഒഴിവാക്കുന്നു —
                // ഇത് duplicate check തെറ്റാവാനും random punch times ഉണ്ടാവാനും കാരണമാകുന്നു.
                $errors[] = "Skipped: missing timestamp for fp=$fingerId dev=$deviceUid key=$firebaseKey";
                $skipped++;
                continue;
            }
            $time = date('H:i:s', (int) floor($timestamp / 1000));

            // ✅ device_uid + fingerprint_id കൊണ്ട് correct user
            $stmtUser->bind_param("is", $fingerId, $deviceUid);
            $stmtUser->execute();
            $user = $stmtUser->get_result()->fetch_assoc();

            if (!$user) {
                // Fallback: Firebase users node നിന്ന് name എടുക്കുക
                $fbUserRaw  = $device['users'][$fingerId] ?? null;
                $fbUserName = is_array($fbUserRaw)
                    ? ($fbUserRaw['name'] ?? $fbUserRaw['username'] ?? ('User #' . $fingerId))
                    : (is_string($fbUserRaw) ? $fbUserRaw : ('User #' . $fingerId));

                $user = [
                    'id'            => 0, // local users table-ൽ match ഇല്ലാത്തതിനാൽ 0
                    'username'      => $fbUserName,
                    'serialnumber'  => 0,
                    'device_branch' => $fbBranch,
                    'device_dep'    => $fbDep,
                ];
            }

            $userId       = intval($user['id'] ?? 0);
            $serialNum    = floatval($user['serialnumber'] ?? 0);
            $deviceBranch = $user['device_branch'] ?? $fbBranch ?? '';
            $deviceDep    = $user['device_dep']    ?? $fbDep    ?? '';
            $username     = $user['username']      ?? ('User #' . $fingerId);

            // ✅ Duplicate check IN — device_uid കൂടി include
            if ($direction === 'IN') {
                $stmtDupIn->bind_param("isss", $fingerId, $deviceUid, $date, $time);
                $stmtDupIn->execute();
                if ($stmtDupIn->get_result()->num_rows > 0) { $skipped++; continue; }
            }

            // ✅ Duplicate check OUT — device_uid കൂടി include
            if ($direction === 'OUT') {
                $stmtDupOut->bind_param("isss", $fingerId, $deviceUid, $date, $time);
                $stmtDupOut->execute();
                if ($stmtDupOut->get_result()->num_rows > 0) { $skipped++; continue; }
            }

            if ($direction === 'IN') {
                $stmtIn->bind_param(
                    "sidisssss",
                    $username,
                    $userId,
                    $serialNum,
                    $fingerId,
                    $deviceUid,
                    $deviceBranch,
                    $deviceDep,
                    $date,
                    $time
                );
                if ($stmtIn->execute()) {
                    $total++;
                } else {
                    $errors[] = "IN insert failed fp=$fingerId dev=$deviceUid: " . $stmtIn->error;
                }
            }

            if ($direction === 'OUT') {
                // ✅ Match IN — device_uid കൂടി filter
                $stmtMatchIn->bind_param("iss", $fingerId, $deviceUid, $date);
                $stmtMatchIn->execute();
                $matchIn = $stmtMatchIn->get_result()->fetch_assoc();

                if (!$matchIn) {
                    $errors[] = "OUT skipped: no IN for fp=$fingerId dev=$deviceUid on $date";
                    $skipped++;
                    continue;
                }

                // ✅ Update OUT — device_uid കൂടി filter
                $stmtOut->bind_param("siss", $time, $fingerId, $deviceUid, $date);
                if ($stmtOut->execute()) {
                    $total++;
                } else {
                    $errors[] = "OUT update failed fp=$fingerId dev=$deviceUid: " . $stmtOut->error;
                }
            }
        }
    }

    $conn->commit();

} catch (Throwable $e) {
    $conn->rollback();
    die(json_encode(['status' => false, 'error' => 'Transaction failed: ' . $e->getMessage()]));
}

$stmtUser->close();
$stmtDupIn->close();
$stmtDupOut->close();
$stmtMatchIn->close();
$stmtIn->close();
$stmtOut->close();
$conn->close();

// ✅ If loaded directly in a browser tab, show a small summary card
// instead of dumping the full JSON (which can be thousands of lines of
// skipped-reason errors) as raw page text. An API/AJAX caller that asks
// for JSON explicitly still gets the full JSON response as before.
$wantsJson   = isset($_GET['format']) && $_GET['format'] === 'json';
$acceptsJson = strpos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false;

if (!$wantsJson && !$acceptsJson) {
    $errorPreview = array_slice($errors, 0, 5);
    $errorPreviewHtml = $errorPreview
        ? '<ul style="text-align:left;font-size:12px;color:#6b7280;max-width:420px;margin:14px auto 0;padding-left:18px">'
            . implode('', array_map(fn($e) => '<li style="margin-bottom:4px">' . htmlspecialchars($e) . '</li>', $errorPreview))
            . ($skipped > count($errorPreview) ? '<li>… and ' . ($skipped - count($errorPreview)) . ' more</li>' : '')
          . '</ul>'
        : '';

    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Sync Logs</title>';
    echo '<style>
        body{font-family:sans-serif;text-align:center;padding:60px 20px;background:#f0f2f8;margin:0}
        .box{max-width:440px;margin:0 auto;background:#fff;border-radius:14px;padding:28px 24px;box-shadow:0 4px 20px rgba(0,0,0,.08)}
        h3{margin:0 0 12px;color:#111827;font-size:18px}
        p{margin:0;color:#374151;font-size:15px}
        b{color:#1a5dc8}
    </style>';
    echo '</head><body><div class="box">';
    echo '<h3>✅ Sync complete</h3>';
    echo '<p>Processed: <b>' . $total . '</b> &nbsp;·&nbsp; Skipped: <b>' . $skipped . '</b></p>';
    echo $errorPreviewHtml;
    echo '</div></body></html>';
    exit;
}

echo json_encode([
    'status'    => true,
    'processed' => $total,
    'skipped'   => $skipped,
    'errors'    => $errors,
    'timestamp' => date('Y-m-d H:i:s'),
]);