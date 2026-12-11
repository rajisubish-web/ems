<?php

date_default_timezone_set('Asia/Kolkata');
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');

/* ================= DB ================= */
$conn = new mysqli('localhost', 'u944310928_ems', '9pv6A@xv4U*V8a2', 'u944310928_ems');

if ($conn->connect_error) {
    echo json_encode([
        'status' => false,
        'error' => 'DB connection failed: ' . $conn->connect_error
    ]);
    exit;
}

$conn->set_charset('utf8mb4');

/* ================= GET TOKEN & VALIDATE USER ================= */
$token = null;
$headers = getallheaders();

if (isset($headers['Authorization'])) {
    $parts = explode(' ', $headers['Authorization']);
    if (count($parts) === 2 && $parts[0] === 'Bearer') {
        $token = $parts[1];
    }
}

if (!$token) {
    echo json_encode([
        'status' => false,
        'error' => 'Unauthorized: No token provided'
    ]);
    exit;
}

// Validate token and get user context
$userContext = validateTokenAndGetUser($token);

if (!$userContext) {
    echo json_encode([
        'status' => false,
        'error' => 'Unauthorized: Invalid token'
    ]);
    exit;
}

/* ================= INPUT ================= */
$page     = isset($_GET['page']) ? max(1, intval($_GET['page'])) : 1;
$limit    = isset($_GET['limit']) ? max(1, intval($_GET['limit'])) : 15;
$search   = isset($_GET['search']) ? trim($_GET['search']) : '';
$offset   = ($page - 1) * $limit;

$dateFrom = isset($_GET['from_date']) ? trim($_GET['from_date']) : null;
$dateTo   = isset($_GET['to_date']) ? trim($_GET['to_date']) : null;
$fingerprint_id = isset($_GET['fingerprint_id']) ? trim($_GET['fingerprint_id']) : null;

/* ================= AUTO-SCOPE BASED ON ROLE ================= */
$scopeCompany = null;
$scopeBranch = null;
$scopeDept = null;
$scopeFpId = null;

$userRole = $userContext['user_types_id'] ?? 5;
$userCompanyId = $userContext['company_id'] ?? null;
$userBranchId = $userContext['branch_id'] ?? null;
$userDeptId = $userContext['department_id'] ?? null;
$userFpId = $userContext['fingerprint_id'] ?? null;

// Auto-scope based on user role
switch($userRole) {
    case 1: // Super Admin
        $scopeCompany = isset($_GET['company_id']) && $_GET['company_id'] !== '' ? intval($_GET['company_id']) : null;
        $scopeBranch = isset($_GET['branch_id']) && $_GET['branch_id'] !== '' ? intval($_GET['branch_id']) : null;
        $scopeDept = isset($_GET['department_id']) && $_GET['department_id'] !== '' ? intval($_GET['department_id']) : null;
        break;

    case 2: // Company Admin
        $scopeCompany = $userCompanyId;
        $reqBranch = isset($_GET['branch_id']) && $_GET['branch_id'] !== '' ? intval($_GET['branch_id']) : null;
        if ($reqBranch) {
            $checkBranch = $conn->query("SELECT id FROM branches WHERE id = $reqBranch AND company_id = $userCompanyId");
            if ($checkBranch && $checkBranch->num_rows > 0) {
                $scopeBranch = $reqBranch;
            }
        }
        break;

    case 3: // Branch Admin
        $scopeBranch = $userBranchId;
        $scopeCompany = $userCompanyId;
        break;

    case 4: // Department Admin
        $scopeDept = $userDeptId;
        $scopeBranch = $userBranchId;
        $scopeCompany = $userCompanyId;
        break;

    case 5: // Employee
        $scopeFpId = $userFpId;
        break;

    default:
        $scopeFpId = $userFpId;
}

// Override with fingerprint_id filter if provided
if ($fingerprint_id !== null) {
    $scopeFpId = $fingerprint_id;
}

/* ================= WHERE ================= */
$whereParts = [];
$bindTypes = "";
$bindValues = [];

$needJoin = false;

/* ================= DATE ================= */
if ($dateFrom && $dateTo) {
    $whereParts[] = "ul.checkindate BETWEEN ? AND ?";
    $bindTypes .= "ss";
    $bindValues[] = $dateFrom;
    $bindValues[] = $dateTo;
} elseif ($dateFrom) {
    $whereParts[] = "ul.checkindate >= ?";
    $bindTypes .= "s";
    $bindValues[] = $dateFrom;
} elseif ($dateTo) {
    $whereParts[] = "ul.checkindate <= ?";
    $bindTypes .= "s";
    $bindValues[] = $dateTo;
}

/* ================= SEARCH ================= */
if ($search !== '') {
    $whereParts[] = "ul.username LIKE ?";
    $bindTypes .= "s";
    $bindValues[] = "%$search%";
}

/* ================= ROLE FILTER ================= */
if ($scopeFpId !== null) {
    $whereParts[] = "ul.fingerprint_id = ?";
    $bindTypes .= "s";
    $bindValues[] = $scopeFpId;

} elseif ($scopeDept !== null) {
    $needJoin = true;
    $whereParts[] = "u.department_id = ?";
    $bindTypes .= "i";
    $bindValues[] = $scopeDept;

} elseif ($scopeBranch !== null) {
    $needJoin = true;
    $whereParts[] = "u.branch_id = ?";
    $bindTypes .= "i";
    $bindValues[] = $scopeBranch;

} elseif ($scopeCompany !== null) {
    $needJoin = true;
    $whereParts[] = "u.company_id = ?";
    $bindTypes .= "i";
    $bindValues[] = $scopeCompany;
}

/* ================= JOIN ================= */
$joinSQL = $needJoin
    ? "LEFT JOIN users u ON u.fingerprint_id = ul.fingerprint_id AND u.del_fingerid = 0"
    : "";

/* ================= WHERE SQL ================= */
$whereSQL = count($whereParts)
    ? "WHERE " . implode(" AND ", $whereParts)
    : "";

/* ================= COUNT TOTAL RECORDS ================= */
$countSQL = "
    SELECT COUNT(DISTINCT CONCAT(ul.fingerprint_id, '_', ul.checkindate)) AS total
    FROM users_logs ul
    $joinSQL
    $whereSQL
";

$stmt = $conn->prepare($countSQL);
if ($bindTypes) $stmt->bind_param($bindTypes, ...$bindValues);
$stmt->execute();
$totalRecords = $stmt->get_result()->fetch_assoc()['total'] ?? 0;
$stmt->close();

/* ================= FETCH DATA (CONSOLIDATED DAILY RECORDS) ================= */
$dataSQL = "
    SELECT
        ul.fingerprint_id,
        ul.username AS name,
        ul.device_dep AS department,
        ul.checkindate AS date,
        MIN(ul.timein) AS first_in,
        MAX(CASE WHEN ul.timeout != '00:00:00' THEN ul.timeout END) AS last_out,
        COUNT(*) AS punch_count,
        MAX(CASE WHEN ul.timeout != '00:00:00' THEN 1 ELSE 0 END) AS has_out
    FROM users_logs ul
    $joinSQL
    $whereSQL
    GROUP BY ul.fingerprint_id, ul.checkindate
    ORDER BY ul.checkindate DESC, ul.username ASC
    LIMIT ? OFFSET ?
";

$dataBindTypes = $bindTypes . "ii";
$dataBindValues = array_merge($bindValues, [$limit, $offset]);

$stmt = $conn->prepare($dataSQL);
$stmt->bind_param($dataBindTypes, ...$dataBindValues);
$stmt->execute();
$result = $stmt->get_result();

$rows = [];

while ($row = $result->fetch_assoc()) {
    $rows[] = [
        'fingerprint_id' => $row['fingerprint_id'],
        'name'           => $row['name'] ?? '—',
        'department'     => $row['department'] ?? '—',
        'date'           => $row['date'],
        'first_in'       => $row['first_in'],
        'last_out'       => $row['last_out'],
        'punch_count'    => (int)$row['punch_count'],
        'is_complete'    => (int)$row['has_out'] === 1,
    ];
}

$stmt->close();

/* ================= RESPONSE ================= */
echo json_encode([
    'status' => true,
    'from_date' => $dateFrom,
    'to_date' => $dateTo,
    'page' => $page,
    'limit' => $limit,
    'rows' => $rows,
    'pagination' => [
        'total' => (int)$totalRecords,
        'page' => $page,
        'limit' => $limit,
        'pages' => (int)ceil($totalRecords / $limit)
    ],
    'stats' => [
        'total_records' => (int)$totalRecords,
        'showing' => count($rows),
        'has_more' => ($offset + count($rows)) < $totalRecords
    ]
]);

$conn->close();

/* ================= HELPER FUNCTION ================= */
function validateTokenAndGetUser($token) {
    // Call your Laravel API to validate token and get user
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => 'https://emsapi.disagglobal.com/api/user',
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $token,
            'Accept: application/json'
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 5,
        CURLOPT_SSL_VERIFYPEER => false // Remove in production
    ]);
    
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);
    
    if ($httpCode !== 200) {
        error_log("Token validation failed: HTTP $httpCode, $curlError");
        return null;
    }
    
    $data = json_decode($response, true);
    
    if (!isset($data['user'])) {
        return null;
    }
    
    return $data['user']; // Returns user with all scope fields
}
?>