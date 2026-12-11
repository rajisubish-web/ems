<?php
header('Content-Type: application/json');

// ── MySQL connection ──
$conn = new mysqli("localhost", "root", "", "u944310928_ems", 3307);
if ($conn->connect_error) {
    die(json_encode(["status" => false, "message" => $conn->connect_error]));
}

// ── Firebase REST API വഴി users fetch ചെയ്യുക ──
// നിങ്ങളുടെ Firebase project URL ഇവിടെ ഇടൂ
$firebase_url = "https://disag-ams-default-rtdb.firebaseio.com/users.json";

$ch = curl_init();
curl_setopt($ch, CURLOPT_URL, $firebase_url);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
$response = curl_exec($ch);
curl_close($ch);

if (!$response) {
    die(json_encode(["status" => false, "message" => "Firebase fetch failed"]));
}

$users = json_decode($response, true);

if (!$users) {
    die(json_encode(["status" => false, "message" => "No users in Firebase"]));
}

// ── MySQL-ലേക്ക് insert ──
$stmt = $conn->prepare("
    INSERT IGNORE INTO users 
        (username, fingerprint_id, device_branch, gender, email, user_date, device_uid, serialnumber)
    VALUES 
        (?, ?, ?, 'None', 'None', ?, '0', 0)
");

$success = 0;
$failed  = 0;
$today   = date('Y-m-d');
$results = [];

foreach ($users as $finger_id => $val) {
    // Firebase-ൽ string format (5: "Meghna") അല്ലെങ്കിൽ object format ({name, company})
    if (is_array($val)) {
        $name    = $val['name']    ?? ('User #' . $finger_id);
        $company = $val['company'] ?? '';
    } else {
        $name    = (string)$val;
        $company = '';
    }

    $fid = intval($finger_id);
    $stmt->bind_param("siss", $name, $fid, $company, $today);

    if ($stmt->execute()) {
        $success++;
        $results[] = "✅ ID $fid — $name";
    } else {
        $failed++;
        $results[] = "❌ ID $fid — " . $stmt->error;
    }
}

$stmt->close();
$conn->close();

echo json_encode([
    "status"  => true,
    "success" => $success,
    "failed"  => $failed,
    "details" => $results
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
?>