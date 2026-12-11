<?php
$conn = new mysqli('localhost', 'u944310928_ems', 'Disag@2026', 'u944310928_ems');

$firebase_url = "https://disag-ams-default-rtdb.asia-southeast1.firebasedatabase.app/devices.json";
$ch = curl_init();
curl_setopt($ch, CURLOPT_URL, $firebase_url);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
$response = curl_exec($ch);
curl_close($ch);

$firebase_devices = json_decode($response, true) ?? [];

$linked_rows = [];
$res = $conn->query("SELECT device_uid, id FROM devices");
while ($row = $res->fetch_assoc()) $linked_rows[$row['device_uid']] = $row['id'];

$total        = count($firebase_devices);
$new_count    = 0;
foreach ($firebase_devices as $token => $data)
    if (!isset($linked_rows[(string)$token])) $new_count++;
$linked_count = $total - $new_count;
$conn->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>EMS – Devices</title>

<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">

<script src="menubar.js?=v4" data-page="devices"></script>

<style>
:root {
  --blue-main:   #1a5dc8;
  --blue-light:  #e8f0fd;
  --text-main:   #111827;
  --text-muted:  #6b7280;
  --border:      #e5e7eb;
  --white:       #ffffff;
  --green:       #16a34a;
  --green-light: #f0fdf4;
  --red:         #dc2626;
  --red-light:   #fef2f2;
  --amber:       #d97706;
  --amber-light: #fffbeb;
  --bg-page:     #f0f2f8;
}
* { box-sizing: border-box; }
body { font-family: 'Plus Jakarta Sans', sans-serif; background: var(--bg-page); margin: 0; }

.page-header { display:flex; align-items:center; justify-content:space-between; margin-bottom:24px; flex-wrap:wrap; gap:12px; }
.page-header-left h1 { font-size:22px; font-weight:700; color:var(--text-main); margin:0; }
.page-header-left p  { font-size:13px; color:var(--text-muted); margin-top:2px; }

.breadcrumb-bar { display:flex; align-items:center; gap:6px; font-size:12px; color:var(--text-muted); margin-bottom:6px; }
.breadcrumb-bar a { color:var(--blue-main); text-decoration:none; }
.breadcrumb-bar i { font-size:10px; }

/* Stats */
.stats-grid { display:grid; grid-template-columns:repeat(3,1fr); gap:14px; margin-bottom:24px; }
.stat-card {
  background:var(--white); border:1px solid var(--border); border-radius:14px;
  padding:16px 20px; display:flex; align-items:center; gap:14px;
}
.stat-icon {
  width:42px; height:42px; border-radius:12px;
  display:flex; align-items:center; justify-content:center; font-size:18px; flex-shrink:0;
}
.stat-icon.total  { background:var(--blue-light);  color:var(--blue-main); }
.stat-icon.new    { background:var(--amber-light);  color:var(--amber); }
.stat-icon.linked { background:var(--green-light);  color:var(--green); }
.stat-num   { font-size:22px; font-weight:700; color:var(--text-main); line-height:1; }
.stat-label { font-size:12px; color:var(--text-muted); margin-top:2px; }

/* Panel */
.panel { background:var(--white); border-radius:14px; border:1px solid var(--border); overflow:hidden; }
.panel-header {
  display:flex; align-items:center; justify-content:space-between;
  padding:18px 22px; border-bottom:1px solid var(--border); flex-wrap:wrap; gap:12px;
}
.panel-title { font-size:15px; font-weight:700; color:var(--text-main); }

.search-wrap {
  display:flex; align-items:center;
  background:var(--bg-page); border:1px solid var(--border);
  border-radius:10px; padding:0 14px; gap:8px; height:38px; width:240px;
}
.search-wrap i { color:var(--text-muted); font-size:14px; }
.search-wrap input { border:none; background:transparent; outline:none; font-size:13px; color:var(--text-main); width:100%; font-family:inherit; }

.filter-tabs { display:flex; gap:6px; }
.filter-tab {
  padding:6px 14px; border-radius:20px; font-size:12px; font-weight:600;
  border:1px solid var(--border); background:var(--white); color:var(--text-muted);
  cursor:pointer; transition:all .15s;
}
.filter-tab.active { background:var(--blue-main); color:#fff; border-color:var(--blue-main); }

/* Table */
table { width:100%; border-collapse:collapse; }
thead th {
  padding:12px 18px; text-align:left;
  font-size:11px; font-weight:600; text-transform:uppercase;
  letter-spacing:.6px; color:var(--text-muted);
  background:var(--bg-page); border-bottom:1px solid var(--border); white-space:nowrap;
}
tbody td { padding:14px 18px; font-size:13.5px; border-bottom:1px solid var(--border); color:var(--text-main); vertical-align:middle; }
tbody tr:last-child td { border-bottom:none; }
tbody tr { transition:background .15s; }
tbody tr:hover { background:var(--blue-light); }
.empty-row td { text-align:center; padding:48px; color:var(--text-muted); font-size:14px; }

.badge-linked { display:inline-flex; align-items:center; gap:5px; padding:4px 10px; background:var(--green-light); color:var(--green); border-radius:20px; font-size:12px; font-weight:600; }
.badge-new    { display:inline-flex; align-items:center; gap:5px; padding:4px 10px; background:var(--amber-light); color:var(--amber); border-radius:20px; font-size:12px; font-weight:600; }
.badge-online  { display:inline-block; width:8px; height:8px; border-radius:50%; background:#22c55e; margin-right:4px; }
.badge-offline { display:inline-block; width:8px; height:8px; border-radius:50%; background:#d1d5db; margin-right:4px; }

.uid-mono { font-family:monospace; font-size:11px; color:var(--text-muted); }

.btn-action {
  display:inline-flex; align-items:center; gap:6px;
  padding:7px 14px; border-radius:8px;
  background:var(--blue-light); color:var(--blue-main);
  border:none; font-size:13px; font-weight:600;
  cursor:pointer; transition:all .2s; white-space:nowrap; font-family:inherit;
}
.btn-action:hover { background:var(--blue-main); color:#fff; }
.btn-action.secondary { background:var(--bg-page); color:var(--text-muted); border:1px solid var(--border); }
.btn-action.secondary:hover { background:var(--border); color:var(--text-main); }

/* ── Modal ── */
.modal-backdrop {
  position:fixed; inset:0;
  background:rgba(0,0,0,.45); backdrop-filter:blur(3px);
  display:flex; align-items:center; justify-content:center;
  z-index:1000; opacity:0; pointer-events:none; transition:opacity .25s;
}
.modal-backdrop.active { opacity:1; pointer-events:all; }
.modal-box {
  background:var(--white); border-radius:18px; padding:28px;
  width:100%; max-width:480px;
  box-shadow:0 20px 60px rgba(0,0,0,.18);
  transform:translateY(20px); transition:transform .25s;
  max-height:90vh; overflow-y:auto; margin:16px;
}
.modal-backdrop.active .modal-box { transform:translateY(0); }
.modal-title { font-size:17px; font-weight:700; color:var(--text-main); margin:0 0 4px; }
.modal-sub   { font-size:13px; color:var(--text-muted); margin:0 0 20px; }

.form-label {
  display:block; font-size:12px; font-weight:700;
  color:var(--text-muted); margin-bottom:6px;
  text-transform:uppercase; letter-spacing:.4px;
}
.form-control {
  width:100%; font-family:'Plus Jakarta Sans',sans-serif;
  font-size:13.5px; font-weight:500; color:var(--text-main);
  border:1.5px solid var(--border); border-radius:10px;
  padding:10px 13px; outline:none;
  transition:border-color .2s, box-shadow .2s;
  background:var(--white); appearance:none; -webkit-appearance:none;
}
.form-control:focus { border-color:var(--blue-main); box-shadow:0 0 0 3px rgba(26,93,200,.1); }
.form-control:disabled { background:var(--bg-page); color:var(--text-muted); cursor:not-allowed; }

.select-wrap { position:relative; }
.select-wrap::after {
  content:'\F282'; font-family:'bootstrap-icons';
  position:absolute; right:13px; top:50%; transform:translateY(-50%);
  color:var(--text-muted); font-size:13px; pointer-events:none;
}
.select-wrap.loading::after {
  content:''; width:14px; height:14px;
  border:2px solid var(--border); border-top-color:var(--blue-main);
  border-radius:50%; animation:spin .6s linear infinite;
  right:12px; top:50%; margin-top:-7px; position:absolute;
}
@keyframes spin { to{transform:rotate(360deg)} }
.select-wrap select.form-control { padding-right:34px; cursor:pointer; }

.form-group { margin-bottom:14px; }
.form-row   { display:grid; grid-template-columns:1fr 1fr; gap:14px; margin-bottom:14px; }

.modal-section-label {
  font-size:11px; font-weight:700; text-transform:uppercase;
  letter-spacing:.6px; color:var(--text-muted);
  margin:18px 0 12px; display:flex; align-items:center; gap:8px;
}
.modal-section-label::before,
.modal-section-label::after { content:''; flex:1; height:1px; background:var(--border); }

.device-info-box {
  background:var(--bg-page); border:1px solid var(--border); border-radius:12px;
  padding:12px 16px; margin-bottom:18px; display:flex; align-items:center; gap:12px;
}
.device-info-box .di-icon { width:38px; height:38px; border-radius:10px; background:var(--blue-light); color:var(--blue-main); display:flex; align-items:center; justify-content:center; font-size:17px; flex-shrink:0; }
.device-info-box .di-name { font-weight:700; font-size:14px; color:var(--text-main); }
.device-info-box .di-uid  { font-size:11px; color:var(--text-muted); font-family:monospace; margin-top:2px; }

.btn-primary-full {
  width:100%; padding:12px; border-radius:10px; background:var(--blue-main); color:#fff;
  border:none; font-family:'Plus Jakarta Sans',sans-serif; font-size:14px; font-weight:700;
  cursor:pointer; display:flex; align-items:center; justify-content:center; gap:8px;
  transition:all .2s; margin-top:6px;
}
.btn-primary-full:hover:not(:disabled) { background:#1649a8; transform:translateY(-1px); }
.btn-primary-full:disabled { opacity:.6; cursor:not-allowed; transform:none; }

.btn-cancel-modal {
  width:100%; padding:10px; border-radius:10px; background:var(--bg-page);
  color:var(--text-muted); border:1.5px solid var(--border);
  font-family:'Plus Jakarta Sans',sans-serif; font-size:13px; font-weight:600;
  cursor:pointer; margin-top:8px; transition:all .2s;
}
.btn-cancel-modal:hover { background:var(--border); color:var(--text-main); }

.status-msg { margin-top:12px; padding:11px 14px; border-radius:10px; font-size:13px; font-weight:600; display:none; }
.status-msg.success { background:var(--green-light); color:var(--green); display:block; }
.status-msg.error   { background:var(--red-light);   color:var(--red);   display:block; }

/* Mobile */
@media (max-width:640px) {
  .stats-grid { grid-template-columns:1fr 1fr; }
  .stats-grid .stat-card:first-child { grid-column:span 2; }
  .form-row { grid-template-columns:1fr; }
  .panel-header { flex-direction:column; align-items:stretch; }
  .search-wrap { width:100%; }
  .filter-tabs { flex-wrap:wrap; }
  thead th:nth-child(3),
  tbody td:nth-child(3) { display:none; }
}
</style>
</head>
<body>

<main class="ems-main" id="pageContent">

  <div class="breadcrumb-bar">
    <a href="Dashboard.html">Dashboard</a>
    <i class="bi bi-chevron-right"></i>
    <span>Devices</span>
  </div>

  <div class="page-header">
    <div class="page-header-left">
      <h1>Devices</h1>
      <p>Manage and link fingerprint scanner devices</p>
    </div>
    <button class="btn-action" onclick="location.reload()">
      <i class="bi bi-arrow-clockwise"></i> Refresh
    </button>
  </div>

  <!-- Stats -->
  <div class="stats-grid">
    <div class="stat-card">
      <div class="stat-icon total"><i class="bi bi-cpu"></i></div>
      <div><div class="stat-num"><?= $total ?></div><div class="stat-label">Total Devices</div></div>
    </div>
    <div class="stat-card">
      <div class="stat-icon new"><i class="bi bi-exclamation-circle"></i></div>
      <div><div class="stat-num"><?= $new_count ?></div><div class="stat-label">Not Linked</div></div>
    </div>
    <div class="stat-card">
      <div class="stat-icon linked"><i class="bi bi-check-circle"></i></div>
      <div><div class="stat-num"><?= $linked_count ?></div><div class="stat-label">Linked</div></div>
    </div>
  </div>

  <!-- Panel -->
  <div class="panel">
    <div class="panel-header">
      <span class="panel-title">Device List</span>
      <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
        <div class="filter-tabs">
          <button class="filter-tab active" onclick="setFilter('all',this)">All</button>
          <button class="filter-tab" onclick="setFilter('new',this)">Not Linked</button>
          <button class="filter-tab" onclick="setFilter('linked',this)">Linked</button>
        </div>
        <div class="search-wrap">
          <i class="bi bi-search"></i>
          <input type="text" id="searchInput" placeholder="Search devices...">
        </div>
      </div>
    </div>

    <div class="table-responsive">
      <table>
        <thead>
          <tr>
            <th>Device</th>
            <th>Token</th>
            <th>Last Seen</th>
            <th>Signal</th>
            <th>Status</th>
            <th>Action</th>
          </tr>
        </thead>
        <tbody id="deviceTable">
          <?php foreach ($firebase_devices as $token => $data):
            $status       = is_array($data) ? ($data['status'] ?? []) : [];
            $dev_name     = is_array($status) ? ($status['name'] ?? '') : '';
            if (!$dev_name) $dev_name = 'Device · ' . substr($token, 0, 8);
            $last_seen    = $status['lastSeen']    ?? null;
            $rssi         = $status['rssi']        ?? null;
            $offline_logs = $status['offlineLogs'] ?? 0;
            $isLinked     = isset($linked_rows[(string)$token]);
            $db_id        = $linked_rows[(string)$token] ?? null;
            $is_online    = $last_seen && ((time() * 1000 - $last_seen) < 90000);
            $signal       = $rssi ? min(100, max(0, 2 * ($rssi + 100))) : null;
            $last_seen_str = $last_seen
                ? date('d M, h:i A', intval($last_seen / 1000))
                : 'Never';
          ?>
          <tr data-status="<?= $isLinked ? 'linked' : 'new' ?>"
              data-search="<?= strtolower(htmlspecialchars($dev_name . ' ' . $token)) ?>">
            <td>
              <div style="display:flex;align-items:center;gap:10px">
                <div style="width:36px;height:36px;border-radius:10px;background:var(--blue-light);color:var(--blue-main);display:flex;align-items:center;justify-content:center;font-size:16px;flex-shrink:0">
                  <i class="bi bi-cpu-fill"></i>
                </div>
                <div>
                  <div style="font-weight:600;font-size:13.5px">
                    <?= $is_online ? '<span class="badge-online"></span>' : '<span class="badge-offline"></span>' ?>
                    <?= htmlspecialchars($dev_name) ?>
                  </div>
                  <?php if ($offline_logs): ?>
                  <div style="font-size:11px;color:var(--amber)">⚠ <?= $offline_logs ?> offline logs</div>
                  <?php endif; ?>
                </div>
              </div>
            </td>
            <td><span class="uid-mono"><?= htmlspecialchars(substr($token,0,12)) ?>…</span></td>
            <td style="font-size:12px;color:var(--text-muted)"><?= $last_seen_str ?></td>
            <td>
              <?php if ($signal !== null): ?>
              <div style="display:flex;align-items:center;gap:6px">
                <div style="width:48px;height:5px;background:var(--border);border-radius:3px;overflow:hidden">
                  <div style="width:<?= $signal ?>%;height:100%;background:<?= $signal > 60 ? 'var(--green)' : ($signal > 30 ? 'var(--amber)' : 'var(--red)') ?>;border-radius:3px"></div>
                </div>
                <span style="font-size:11px;color:var(--text-muted)"><?= $signal ?>%</span>
              </div>
              <?php else: echo '<span style="font-size:12px;color:var(--text-muted)">—</span>'; endif; ?>
            </td>
            <td>
              <?= $isLinked
                ? '<span class="badge-linked"><i class="bi bi-check-circle-fill"></i> Linked</span>'
                : '<span class="badge-new"><i class="bi bi-exclamation-circle-fill"></i> Not Linked</span>' ?>
            </td>
            <td>
              <?php if (!$isLinked): ?>
              <button class="btn-action"
                onclick="openAddModal('<?= htmlspecialchars($token) ?>', '<?= addslashes(htmlspecialchars($dev_name)) ?>')">
                <i class="bi bi-link-45deg"></i> Link Device
              </button>
              <?php else: ?>
              <a href="link_device.php?id=<?= $db_id ?>&uid=<?= urlencode($token) ?>"
                 class="btn-action secondary">
                <i class="bi bi-pencil"></i> Edit
              </a>
              <?php endif; ?>
            </td>
          </tr>
          <?php endforeach; ?>

          <?php if (!$total): ?>
          <tr class="empty-row">
            <td colspan="6">
              <i class="bi bi-cpu me-2"></i>No devices found in Firebase
            </td>
          </tr>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>

</main>

<!-- ── Link Device Modal ── -->
<div class="modal-backdrop" id="addModal">
  <div class="modal-box">
    <div class="modal-title"><i class="bi bi-link-45deg me-2" style="color:var(--blue-main)"></i>Link Device</div>
    <div class="modal-sub" id="modalSub">Assign company, branch and department</div>

    <input type="hidden" id="m_token">

    <div class="device-info-box">
      <div class="di-icon"><i class="bi bi-cpu-fill"></i></div>
      <div>
        <div class="di-name" id="m_dev_name"></div>
        <div class="di-uid"  id="m_dev_uid"></div>
      </div>
    </div>

    <div class="form-group">
      <label class="form-label">Device Name</label>
      <input type="text" class="form-control" id="m_device_name" placeholder="eg: Main Gate Scanner">
    </div>

    <div class="modal-section-label">Location</div>

    <div class="form-group">
      <label class="form-label">Company</label>
      <div class="select-wrap" id="companyWrap">
        <select class="form-control" id="m_company" onchange="onCompanyChange()">
          <option value="">Loading…</option>
        </select>
      </div>
    </div>

    <div class="form-group">
      <label class="form-label">Branch</label>
      <div class="select-wrap" id="branchWrap">
        <select class="form-control" id="m_branch" disabled onchange="onBranchChange()">
          <option value="">— Select Company first —</option>
        </select>
      </div>
    </div>

    <div class="form-group">
      <label class="form-label">Department</label>
      <div class="select-wrap" id="deptWrap">
        <select class="form-control" id="m_dept" disabled>
          <option value="">— Select Branch first —</option>
        </select>
      </div>
    </div>

    <div class="modal-section-label">Details</div>

    <div class="form-row">
      <div>
        <label class="form-label">Location</label>
        <input type="text" class="form-control" id="m_location" placeholder="eg: Gate 1">
      </div>
      <div>
        <label class="form-label">State</label>
        <input type="text" class="form-control" id="m_state" placeholder="eg: Kerala">
      </div>
    </div>

    <button class="btn-primary-full" id="saveBtn" onclick="submitAddDevice()">
      <i class="bi bi-check-circle"></i> Save & Link Device
    </button>
    <button class="btn-cancel-modal" onclick="closeModal()">Cancel</button>

    <div class="status-msg" id="modalStatus"></div>
  </div>
</div>

<script>
const API   = 'https://emsapi.disagglobal.com/api';
const token = localStorage.getItem('token') || '';

let allBranches = [], allDepts = [];
let currentFilter = 'all';

async function apiFetch(path) {
  const res = await fetch(API + path, {
    headers: { 'Accept': 'application/json', 'Authorization': 'Bearer ' + token }
  });
  if (!res.ok) throw new Error('HTTP ' + res.status);
  return res.json();
}
function toList(r) { return Array.isArray(r) ? r : (r.data || []); }

// ── Filter & Search ──
function setFilter(val, btn) {
  currentFilter = val;
  document.querySelectorAll('.filter-tab').forEach(b => b.classList.remove('active'));
  btn.classList.add('active');
  applyFilter();
}

document.getElementById('searchInput').addEventListener('input', applyFilter);

function applyFilter() {
  const q = document.getElementById('searchInput').value.toLowerCase();
  document.querySelectorAll('#deviceTable tr[data-status]').forEach(row => {
    const matchFilter = currentFilter === 'all' || row.dataset.status === currentFilter;
    const matchSearch = !q || row.dataset.search.includes(q);
    row.style.display = (matchFilter && matchSearch) ? '' : 'none';
  });
}

// ── Open Modal ──
async function openAddModal(uid, name) {
  document.getElementById('m_token').value         = uid;
  document.getElementById('m_dev_name').textContent = name;
  document.getElementById('m_dev_uid').textContent  = uid;
  document.getElementById('m_device_name').value    = name;
  document.getElementById('m_location').value       = '';
  document.getElementById('m_state').value          = '';
  document.getElementById('modalStatus').style.display = 'none';
  document.getElementById('saveBtn').disabled       = false;
  document.getElementById('saveBtn').innerHTML      = '<i class="bi bi-check-circle"></i> Save & Link Device';

  resetSelect('m_branch', '— Select Company first —', true);
  resetSelect('m_dept',   '— Select Branch first —',  true);

  document.getElementById('addModal').classList.add('active');

  // Load companies
  const wrap = document.getElementById('companyWrap');
  const sel  = document.getElementById('m_company');
  sel.innerHTML = '<option value="">Loading…</option>';
  sel.disabled  = true;
  wrap.classList.add('loading');
  try {
    const data = await apiFetch('/company');
    const list = toList(data);
    sel.innerHTML = '<option value="">— Select Company —</option>';
    list.forEach(c => {
      const o = document.createElement('option');
      o.value = c.id; o.textContent = c.name;
      sel.appendChild(o);
    });
    sel.disabled = false;
  } catch {
    sel.innerHTML = '<option value="">Failed to load</option>';
  } finally {
    wrap.classList.remove('loading');
  }
}

function closeModal() {
  document.getElementById('addModal').classList.remove('active');
}
document.getElementById('addModal').addEventListener('click', e => {
  if (e.target === document.getElementById('addModal')) closeModal();
});

// ── Company → Branch ──
async function onCompanyChange() {
  const cid = document.getElementById('m_company').value;
  resetSelect('m_branch', '— Select Branch —', true);
  resetSelect('m_dept',   '— Select Branch first —', true);
  if (!cid) return;

  const wrap = document.getElementById('branchWrap');
  const sel  = document.getElementById('m_branch');
  sel.innerHTML = '<option value="">Loading…</option>';
  wrap.classList.add('loading');
  try {
    if (!allBranches.length) {
      const data = await apiFetch('/branch');
      allBranches = toList(data);
    }
    const filtered = allBranches.filter(b => String(b.company_id) === String(cid));
    sel.innerHTML = '<option value="">— Select Branch —</option>';
    filtered.forEach(b => {
      const o = document.createElement('option');
      o.value = b.id;
      o.textContent = b.branch_name || b.name || ('Branch #' + b.id);
      o.dataset.code = b.branch_code || b.code || '';
      sel.appendChild(o);
    });
    sel.disabled = filtered.length === 0;
    if (!filtered.length) sel.innerHTML = '<option value="">No branches found</option>';
  } catch {
    sel.innerHTML = '<option value="">Failed to load</option>';
  } finally {
    wrap.classList.remove('loading');
  }
}

// ── Branch → Department ──
async function onBranchChange() {
  const bid = document.getElementById('m_branch').value;
  resetSelect('m_dept', '— Select Department —', true);
  if (!bid) return;

  const wrap = document.getElementById('deptWrap');
  const sel  = document.getElementById('m_dept');
  sel.innerHTML = '<option value="">Loading…</option>';
  wrap.classList.add('loading');
  try {
    if (!allDepts.length) {
      const data = await apiFetch('/departments');
      allDepts = toList(data);
    }
    const filtered = allDepts.filter(d => String(d.branch_id) === String(bid));
    sel.innerHTML = '<option value="">— Select Department —</option>';
    filtered.forEach(d => {
      const o = document.createElement('option');
      o.value = d.id;
      o.textContent = d.department_name || d.name || ('Dept #' + d.id);
      o.dataset.code = d.department_code || d.code || '';
      sel.appendChild(o);
    });
    sel.disabled = filtered.length === 0;
    if (!filtered.length) sel.innerHTML = '<option value="">No departments found</option>';
  } catch {
    sel.innerHTML = '<option value="">Failed to load</option>';
  } finally {
    wrap.classList.remove('loading');
  }
}

function resetSelect(id, placeholder, disabled) {
  const el = document.getElementById(id);
  el.innerHTML = `<option value="">${placeholder}</option>`;
  el.disabled  = disabled;
}

// ── Submit (uses Laravel API directly) ──
async function submitAddDevice() {
  const uid         = document.getElementById('m_token').value;
  const device_name = document.getElementById('m_device_name').value.trim();
  const company_id  = document.getElementById('m_company').value;
  const branchSel   = document.getElementById('m_branch');
  const deptSel     = document.getElementById('m_dept');
  const branch_id   = branchSel.value;
  const dept_id     = deptSel.value;
  const location    = document.getElementById('m_location').value.trim();
  const state       = document.getElementById('m_state').value.trim();

  if (!company_id) { showStatus('error', '❌ Please select a Company');    return; }
  if (!branch_id)  { showStatus('error', '❌ Please select a Branch');     return; }
  if (!dept_id)    { showStatus('error', '❌ Please select a Department'); return; }

  const branch_code = branchSel.options[branchSel.selectedIndex]?.dataset?.code || '';
  const dept_name   = deptSel.options[deptSel.selectedIndex]?.textContent?.trim() || '';

  const btn = document.getElementById('saveBtn');
  btn.disabled = true;
  btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span> Saving…';

  try {
    const res = await fetch(`${API}/devices/store`, {
      method: 'POST',
      headers: {
        'Content-Type':  'application/json',
        'Accept':        'application/json',
        'Authorization': 'Bearer ' + token
      },
      body: JSON.stringify({
        device_uid:  uid,
        device_name: device_name || ('Device · ' + uid.substring(0, 8)),
        device_dep:  dept_name,
        company_id:  parseInt(company_id),
        branch_id:   parseInt(branch_id),
        branch_code: String(branch_id),
        dept_code:   String(dept_id),
        location:    location,
        state:       state,
        device_mode: '1'
      })
    });

    const data = await res.json();

    if (res.ok) {
      showStatus('success', '✅ Device linked successfully!');
      btn.innerHTML = '<i class="bi bi-check-circle-fill"></i> Saved!';
      setTimeout(() => { closeModal(); location.reload(); }, 1500);
    } else {
      // Show validation errors if present
      let errMsg = data.message || 'Save failed';
      if (data.errors) {
        const first = Object.values(data.errors)[0];
        errMsg = Array.isArray(first) ? first[0] : first;
      }
      showStatus('error', '❌ ' + errMsg);
      btn.disabled = false;
      btn.innerHTML = '<i class="bi bi-check-circle"></i> Save & Link Device';
    }
  } catch {
    showStatus('error', '❌ Network error. Please try again.');
    btn.disabled = false;
    btn.innerHTML = '<i class="bi bi-check-circle"></i> Save & Link Device';
  }
}

function showStatus(type, msg) {
  const el = document.getElementById('modalStatus');
  el.className   = 'status-msg ' + type;
  el.textContent = msg;
}
</script>
</body>
</html>