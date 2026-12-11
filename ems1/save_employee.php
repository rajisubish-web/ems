<?php
header('Content-Type: application/json');

// Error reporting for debugging
ini_set('display_errors', 0);
error_reporting(E_ALL);

$conn = new mysqli("localhost", "root", "", "u944310928_ems", 3307);

if ($conn->connect_error) {
    die(json_encode([
        "status" => false,
        "message" => "Connection failed: " . $conn->connect_error
    ]));
}

$data = json_decode(file_get_contents("php://input"), true);

// Debug — ഇത് താൽക്കാലികമായി add ചെയ്യുക
error_log("Received data: " . print_r($data, true));

$finger_id  = intval($data['finger_id'] ?? 0);
$name       = $data['employee_name'] ?? 'None';
$company    = $data['company_name'] ?? '';
$today      = date('Y-m-d');

$stmt = $conn->prepare("
    INSERT INTO users 
        (username, fingerprint_id, device_branch, gender, email, user_date, device_uid, serialnumber)
    VALUES 
        (?, ?, ?, 'None', 'None', ?, '0', 0)
");

$stmt->bind_param("siss", $name, $finger_id, $company, $today);

if ($stmt->execute()) {
    echo json_encode([
        "status" => true,
        "message" => "Saved: $name (ID: $finger_id)"
    ]);
} else {
    echo json_encode([
        "status" => false,
        "message" => $stmt->error
    ]);
}

$stmt->close();
$conn->close();
?>