<?php
/*
|==========================================================================
| EMS — Attendance API  (Role-scoped + Device-scoped + Date-filtered)
|
| Scope params (sent by Dashboard.html based on logged-in user role):
|   company_id    → Role 2 (Company Admin)
|   branch_id     → Role 3 (Branch Manager)
|   department_id → Role 4 (Department Admin)
|   fingerprint_id→ Role 5 (Employee — own record only)
|   device_uid    → Non-super-admin roles (filter by device)
|   from_date     → Start date (YYYY-MM-DD) for attendance history
|   to_date       → End date (YYYY-MM-DD) for attendance history
|
| If none of these are sent → Super Admin mode → all records returned.
|==========================================================================
*/

date_default_timezone_set('Asia/Kolkata');
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');

/*
|--------------------------------------------------------------------------
| DB Connection
|--------------------------------------------------------------------------
*/
$conn = new mysqli('localhost', 'u944310928_ems', 'Disag@2026', 'u944310928_ems');
if ($conn->connect_error) {
    echo json_encode(['status' => false, 'error' => 'DB connection failed: ' . $conn->connect_error]);
    exit;
}
$conn->set_charset('utf8mb4');

/*
|--------------------------------------------------------------------------
| Input Parameters
|--------------------------------------------------------------------------
*/
$date          = isset($_GET['date'])           ? trim($_GET['date'])               : date('Y-m-d');
$page          = isset($_GET['page'])           ? max(1, intval($_GET['page']))      : 1;
$limit         = isset($_GET['limit'])          ? max(1, intval($_GET['limit']))     : 15;
$search        = isset($_GET['search'])         ? trim($_GET['search'])              : '';
$offset        = ($page - 1) * $limit;

// ── Date Range Filtering (for attendance history) ──────────────────────
$dateFrom      = isset($_GET['from_date'])      ? trim($_GET['from_date'])          : null;
$dateTo        = isset($_GET['to_date'])        ? trim($_GET['to_date'])            : null;

// ── Role scope params ──────────────────────────────────────────────────
$scopeCompany   = isset($_GET['company_id'])     ? intval($_GET['company_id'])       : null;
$scopeBranch    = isset($_GET['branch_id'])      ? intval($_GET['branch_id'])        : null;
$scopeDept      = isset($_GET['department_id'])  ? intval($_GET['department_id'])    : null;
$scopeFpId      = isset($_GET['fingerprint_id']) ? intval($_GET['fingerprint_id'])   : null;
// Device scope — sent by non-super-admin roles only
// Super Admin sends no device_uid → no device filter → sees all devices
$scopeDeviceUid = isset($_GET['device_uid'])     ? trim($_GET['device_uid'])         : null;

// Validate date format
if (isset($_GET['date']) && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
    echo json_encode(['status' => false, 'error' => 'Invalid date format for date. Use YYYY-MM-DD']);
    exit;
}

if ($dateFrom !== null && $dateFrom !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
    echo json_encode(['status' => false, 'error' => 'Invalid date format for from_date. Use YYYY-MM-DD']);
    exit;
}

if ($dateTo !== null && $dateTo !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
    echo json_encode(['status' => false, 'error' => 'Invalid date format for to_date. Use YYYY-MM-DD']);
    exit;
}

/*
|--------------------------------------------------------------------------
| Build WHERE clause dynamically
|
| users_logs columns used:
|   checkindate, username, fingerprint_id, timein, timeout,
|   device_uid, device_branch, device_dep
|
| For company / branch / department scoping we JOIN users table
| which holds: company_id, branch_id, department_id, fingerprint_id
|--------------------------------------------------------------------------
*/
$needJoin   = ($scopeCompany !== null || $scopeBranch !== null || $scopeDept !== null);

$whereParts = [];
$bindTypes  = "";
$bindValues = [];

// ── Specific Date filter (only when date param is used, not from_date/to_date) ──
if (isset($_GET['date'])) {
    $whereParts[] = "ul.checkindate = ?";
    $bindTypes   .= "s";
    $bindValues[] = $date;
}

// ── Date Range Filtering (from_date to to_date) ──
// ✅ उपयोगकर्ता द्वारा निर्दिष्ट तारीख रेंज के लिए
if ($dateFrom !== null && $dateFrom !== '') {
    $whereParts[] = "ul.checkindate >= ?";
    $bindTypes   .= "s";
    $bindValues[] = $dateFrom;
}

if ($dateTo !== null && $dateTo !== '') {
    $whereParts[] = "ul.checkindate <= ?";
    $bindTypes   .= "s";
    $bindValues[] = $dateTo;
}

// Search filter
if ($search !== '') {
    $whereParts[] = "ul.username LIKE ?";
    $bindTypes   .= "s";
    $bindValues[] = '%' . $search . '%';
}

// Device scope — non-super-admin only
// Super Admin does not send device_uid → this block is skipped → all devices visible
if ($scopeDeviceUid !== null && $scopeDeviceUid !== '') {
    $whereParts[] = "ul.device_uid = ?";
    $bindTypes   .= "s";
    $bindValues[] = $scopeDeviceUid;
}

// Role-based scope filters
if ($scopeFpId !== null) {
    // Employee — own record only
    $whereParts[] = "ul.fingerprint_id = ?";
    $bindTypes   .= "i";
    $bindValues[] = $scopeFpId;

    // ✅ Also filter by device_uid if provided alongside fingerprint_id
    // Prevents cross-device data leakage when same fingerprint_id
    // exists on multiple devices (device_uid already added above if sent,
    // but we double-check here for the employee-specific case)

} elseif ($scopeDept !== null) {
    // Department Admin — filter by department_id on users table
    $needJoin     = true;
    $whereParts[] = "u.department_id = ?";
    $bindTypes   .= "i";
    $bindValues[] = $scopeDept;

} elseif ($scopeBranch !== null) {
    // Branch Manager — filter by branch_id on users table
    $needJoin     = true;
    $whereParts[] = "u.branch_id = ?";
    $bindTypes   .= "i";
    $bindValues[] = $scopeBranch;

} elseif ($scopeCompany !== null) {
    // Company Admin — filter by company_id on users table
    $needJoin     = true;
    $whereParts[] = "u.company_id = ?";
    $bindTypes   .= "i";
    $bindValues[] = $scopeCompany;
}

$whereSQL = count($whereParts)
    ? "WHERE " . implode(" AND ", $whereParts)
    : "";

// JOIN clause (only when needed for company/branch/dept scope)
$joinSQL = $needJoin
    ? "JOIN users u ON u.fingerprint_id = ul.fingerprint_id AND u.del_fingerid = 0"
    : "";

/*
|--------------------------------------------------------------------------
| Count total distinct employees matching the filter
|--------------------------------------------------------------------------
*/
$countSQL = "
    SELECT COUNT(DISTINCT ul.fingerprint_id) AS total
    FROM users_logs ul
    $joinSQL
    $whereSQL
";
$stmtCount = $conn->prepare($countSQL);
if (!$stmtCount) {
    echo json_encode(['status' => false, 'error' => 'Count prepare failed: ' . $conn->error]);
    exit;
}
if ($bindTypes) {
    $stmtCount->bind_param($bindTypes, ...$bindValues);
}
$stmtCount->execute();
$totalEmployees = $stmtCount->get_result()->fetch_assoc()['total'] ?? 0;
$stmtCount->close();

/*
|--------------------------------------------------------------------------
| Count total punches for stats
|--------------------------------------------------------------------------
*/
$punchSQL = "
    SELECT COUNT(*) AS total
    FROM users_logs ul
    $joinSQL
    $whereSQL
";
$stmtPunch = $conn->prepare($punchSQL);
if (!$stmtPunch) {
    echo json_encode(['status' => false, 'error' => 'Punch count prepare failed: ' . $conn->error]);
    exit;
}
if ($bindTypes) {
    $stmtPunch->bind_param($bindTypes, ...$bindValues);
}
$stmtPunch->execute();
$totalPunches = $stmtPunch->get_result()->fetch_assoc()['total'] ?? 0;
$stmtPunch->close();

/*
|--------------------------------------------------------------------------
| Fetch paginated grouped rows
| One row per employee per day:
|   first_in    = earliest timein
|   last_out    = latest non-zero timeout
|   punch_count = total logs for that day
|--------------------------------------------------------------------------
*/
$extraSelect = $needJoin
    ? ", u.department_id, u.branch_id, u.company_id"
    : "";

$dataSQL = "
    SELECT
        ul.fingerprint_id,
        ul.username,
        ul.serialnumber,
        ul.device_uid,
        ul.device_branch,
        ul.device_dep,
        ul.checkindate,
        MIN(ul.timein)  AS first_in,
        MAX(CASE WHEN ul.timeout != '00:00:00' AND ul.timeout IS NOT NULL THEN ul.timeout END) AS last_out,
        COUNT(*)        AS punch_count,
        MAX(CASE WHEN ul.timeout != '00:00:00' AND ul.timeout IS NOT NULL THEN 1 ELSE 0 END) AS has_out
        $extraSelect
    FROM users_logs ul
    $joinSQL
    $whereSQL
    GROUP BY ul.fingerprint_id, ul.checkindate
    ORDER BY ul.checkindate DESC, MIN(ul.timein) ASC
    LIMIT ? OFFSET ?
";

$dataBindTypes  = $bindTypes . "ii";
$dataBindValues = array_merge($bindValues, [$limit, $offset]);

$stmtData = $conn->prepare($dataSQL);
if (!$stmtData) {
    echo json_encode(['status' => false, 'error' => 'Data prepare failed: ' . $conn->error]);
    exit;
}
$stmtData->bind_param($dataBindTypes, ...$dataBindValues);
$stmtData->execute();
$result = $stmtData->get_result();

$rows = [];
while ($row = $result->fetch_assoc()) {
    $rows[] = [
        'fingerprint_id' => $row['fingerprint_id'],
        'name'           => $row['username'],
        'company'        => $row['device_branch'] ?? '',
        'department'     => $row['device_dep']    ?? '',
        'serial'         => $row['serialnumber']  ?? '',
        'device_uid'     => $row['device_uid']    ?? '',
        'date'           => $row['checkindate'],
        'first_in'       => $row['first_in'],
        'last_out'       => $row['last_out'],
        'punch_count'    => intval($row['punch_count']),
        'is_complete'    => intval($row['has_out']) === 1,
        'department_id'  => isset($row['department_id']) ? intval($row['department_id']) : null,
        'branch_id'      => isset($row['branch_id'])     ? intval($row['branch_id'])     : null,
        'company_id'     => isset($row['company_id'])    ? intval($row['company_id'])    : null,
    ];
}
$stmtData->close();

/*
|--------------------------------------------------------------------------
| Per-employee first/last for Role 5 (Employee) stats
|--------------------------------------------------------------------------
*/
$empFirstIn  = null;
$empLastOut  = null;
$empDuration = null;

if ($scopeFpId !== null && count($rows) > 0) {
    // Find first check-in and last check-out across all days in date range
    $firstCheckIn = null;
    $lastCheckOut = null;
    
    foreach ($rows as $log) {
        if ($log['first_in'] && (!$firstCheckIn || $log['first_in'] < $firstCheckIn)) {
            $firstCheckIn = $log['first_in'];
        }
        if ($log['last_out'] && (!$lastCheckOut || $log['last_out'] > $lastCheckOut)) {
            $lastCheckOut = $log['last_out'];
        }
    }
    
    $empFirstIn  = $firstCheckIn;
    $empLastOut  = $lastCheckOut;
}

/*
|--------------------------------------------------------------------------
| Stats summary
|--------------------------------------------------------------------------
*/
$complete  = array_filter($rows, fn($r) => $r['is_complete']);
$stillIn   = array_filter($rows, fn($r) => !$r['is_complete']);
$hasMore   = ($offset + count($rows)) < $totalEmployees;
$remaining = max(0, $totalEmployees - ($offset + count($rows)));

$conn->close();

/*
|--------------------------------------------------------------------------
| Response
|--------------------------------------------------------------------------
*/
echo json_encode([
    'status'    => true,
    'date'      => $date,
    'from_date' => $dateFrom,
    'to_date'   => $dateTo,
    'page'      => $page,
    'limit'     => $limit,
    'rows'      => $rows,
    'has_more'  => $hasMore,
    'remaining' => $remaining,
    'stats'     => [
        'total_punches'   => intval($totalPunches),
        'total_employees' => intval($totalEmployees),
        'complete'        => count($complete),
        'still_inside'    => count($stillIn),
        'first_in'        => $empFirstIn,
        'last_out'        => $empLastOut,
    ],
    '_scope' => [
        'company_id'     => $scopeCompany,
        'branch_id'      => $scopeBranch,
        'department_id'  => $scopeDept,
        'fingerprint_id' => $scopeFpId,
        'device_uid'     => $scopeDeviceUid,
    ],
]);