<?php
header('Content-Type: application/json');
$conn = new mysqli('localhost', 'u944310928_ems', '9pv6A@xv4U*V8a2', 'u944310928_ems');

$data = json_decode(file_get_contents('php://input'), true);

if (empty($data['device_id']) || empty($data['company_id'])) {
    die(json_encode(["status" => false, "message" => "Missing required fields"]));
}

$stmt = $conn->prepare("
    UPDATE devices 
    SET company_id = ?, branch_code = ?, device_dep = ?, location = ?, state = ?
    WHERE id = ?
");
$stmt->bind_param(
    "issssi",
    $data['company_id'],
    $data['branch'],
    $data['dept'],
    $data['location'],
    $data['state'],
    $data['device_id']
);

if ($stmt->execute()) {
    echo json_encode(["status" => true, "message" => "Device linked successfully"]);
} else {
    echo json_encode(["status" => false, "message" => $stmt->error]);
}

$stmt->close();
$conn->close();
?>