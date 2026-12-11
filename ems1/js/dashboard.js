// js/dashboard.js — Attendance Dashboard logic
import { db } from './firebase-config.js';
import {
    ref, onValue, set, remove, onChildAdded, off
} from "https://www.gstatic.com/firebasejs/10.0.0/firebase-database.js";

// ── Device list ──
function loadDevices() {
    try { return JSON.parse(localStorage.getItem('ems_devices') || '[]'); }
    catch { return []; }
}
let devices = loadDevices();
// No hardcoded fallback — devices come from localStorage only

// ── URL params ──
const urlParams = new URLSearchParams(location.search);
let currentDevice = urlParams.get('device') || (devices[0]?.token || '');
let currentName   = urlParams.get('name')   || (devices.find(d => d.token === currentDevice)?.name || currentDevice);

// ── Build device dropdown ──
(function buildSelect() {
    const sel = document.getElementById('device-select');

    if (!devices.length) {
        const o = document.createElement('option');
        o.value = '';
        o.text  = '— No devices configured —';
        sel.appendChild(o);
        currentDevice = '';
        currentName   = '';
        return;
    }

    devices.forEach(d => {
        const o = document.createElement('option');
        o.value = d.token;
        o.text  = d.name;
        if (d.token === currentDevice) o.selected = true;
        sel.appendChild(o);
    });

    sel.onchange = e => {
        const d = devices.find(x => x.token === e.target.value);
        currentDevice = e.target.value;
        currentName   = d ? d.name : currentDevice;
        document.getElementById('dev-label').textContent = currentName;
        cleanupListeners();
        allLogs   = {};
        feedCount = 0;
        document.getElementById('live-feed').innerHTML =
            '<div style="text-align:center;opacity:.35;padding:2rem;font-size:.85rem">Waiting for punches...</div>';
        document.getElementById('feed-count').textContent = '';
        renderAttendance();
        initListeners();
    };
})();

document.getElementById('dev-label').textContent = currentName;

// ── Clock ──
function tick() {
    document.getElementById('clock').textContent =
        new Date().toLocaleTimeString('en-IN', { hour12: false });
}
setInterval(tick, 1000);
tick();

// ── Helpers ──
function todayISO() {
    const d = new Date();
    return d.getFullYear() + '-' +
        String(d.getMonth() + 1).padStart(2, '0') + '-' +
        String(d.getDate()).padStart(2, '0');
}

function escHtml(s) {
    return String(s || '')
        .replace(/&/g, '&amp;').replace(/</g, '&lt;')
        .replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}

function csvEsc(s) {
    return `"${String(s || '').replace(/"/g, '""')}"`;
}

function calcDuration(start, end) {
    const ms = end - start;
    const h  = Math.floor(ms / 3600000);
    const m  = Math.floor((ms % 3600000) / 60000);
    return h > 0 ? `${h}h ${m}m` : `${m}m`;
}

function formatDate(iso) {
    const d = new Date(iso + 'T00:00:00');
    return d.toLocaleDateString('en-IN', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
}

function download(name, content) {
    const a = document.createElement('a');
    a.href = URL.createObjectURL(new Blob([content], { type: 'text/csv;charset=utf-8;' }));
    a.download = name;
    a.click();
    URL.revokeObjectURL(a.href);
}

// ── Date picker ──
const dateInput = document.getElementById('att-date');
dateInput.value = todayISO();
dateInput.onchange = renderAttendance;

window.shiftDate = (n) => {
    const d = new Date(dateInput.value + 'T00:00:00');
    d.setDate(d.getDate() + n);
    const y   = d.getFullYear();
    const m   = String(d.getMonth() + 1).padStart(2, '0');
    const day = String(d.getDate()).padStart(2, '0');
    dateInput.value = `${y}-${m}-${day}`;
    renderAttendance();
};

// ── State ──
let allLogs   = {};   // pushId → log
let userMap   = {};   // id → { name, company }
let listeners = [];   // [[ref, fn, eventType], ...]

function cleanupListeners() {
    listeners.forEach(([r, fn, evt]) => {
        evt === 'child_added' ? off(r, 'child_added', fn) : off(r, 'value', fn);
    });
    listeners = [];
}

// ══════════════════════════════════════
// INIT LISTENERS
// ══════════════════════════════════════
function initListeners() {
    if (!currentDevice) return;

    // Mode
    const modeRef = ref(db, `devices/${currentDevice}/commands/mode`);
    const u1 = onValue(modeRef, snap => {
        const m = snap.val();
        document.getElementById('mode-btn-att').classList.toggle('active', m === 1 || m === null);
        document.getElementById('mode-btn-enr').classList.toggle('active', m === 0);
    });
    listeners.push([modeRef, u1, 'value']);

    // Status
    const statRef = ref(db, `devices/${currentDevice}/status`);
    const u2 = onValue(statRef, snap => {
        const s = snap.val() || {};
        const isOnline = s.lastSeen && (Date.now() - s.lastSeen < 90000);
        document.getElementById('conn-dot').className = 'status-dot' + (isOnline ? ' online' : '');
        document.getElementById('m-offline').textContent = s.offlineLogs ?? '—';
        document.getElementById('m-names').textContent   = s.localNames  ?? '—';
        const signal = Math.min(100, Math.max(0, 2 * ((s.rssi || -100) + 100)));
        document.getElementById('m-signal').textContent = signal + '%';
        document.getElementById('m-heap').textContent   = s.freeHeap ? (s.freeHeap / 1024).toFixed(0) + 'K' : '—';
    });
    listeners.push([statRef, u2, 'value']);

    // All logs
    const logsRef = ref(db, `devices/${currentDevice}/logs`);
    const u3 = onValue(logsRef, snap => {
        allLogs = snap.val() || {};
        renderAttendance();
        updateTodayCount();
    });
    listeners.push([logsRef, u3, 'value']);

    // Live feed (new children)
    const feedFn = snap => {
        const log = snap.val();
        if (log) prependFeedItem(log);
    };
    onChildAdded(logsRef, feedFn);
    listeners.push([logsRef, feedFn, 'child_added']);

    // Enrollment status
    const enrRef = ref(db, `devices/${currentDevice}/enrollment_status`);
    const u4 = onValue(enrRef, snap => {
        const e = snap.val();
        if (!e) return;
        const ts = e.timestamp ? new Date(e.timestamp).toLocaleTimeString('en-IN') : '';
        document.getElementById('enroll-monitor').innerHTML =
            `<span style="color:var(--success)">✅ Finger ID ${e.FingerID} — ${e.status}</span> <span style="opacity:.4">${ts}</span>`;
        document.getElementById('enroll-status').textContent =
            `Last enroll: ID ${e.FingerID} (${e.status})`;
    });
    listeners.push([enrRef, u4, 'value']);

    // Users (per-device listener)
    const usersRef = ref(db, `devices/${currentDevice}/users`);
    const u5 = onValue(usersRef, snap => {
        const raw = snap.val() || {};
        userMap = {};
        Object.entries(raw).forEach(([id, val]) => {
            if (typeof val === 'object' && val !== null) {
                userMap[id] = { name: val.name || val.username || ('User #' + id), company: val.company_name || val.company || '' };
            } else {
                userMap[id] = { name: String(val), company: '' };
            }
        });
        renderUserTable();
        renderAttendance();
        renderExportPreview();
    });
    listeners.push([usersRef, u5, 'value']);
}

// ══════════════════════════════════════
// ATTENDANCE RENDERING
// ══════════════════════════════════════
function renderAttendance() {
    const selDate = dateInput.value;
    const tbody   = document.getElementById('att-tbody');

    const dayLogs = Object.entries(allLogs)
        .filter(([, l]) => l.date === selDate)
        .map(([, l]) => l)
        .sort((a, b) => (a.timestamp || 0) - (b.timestamp || 0));

    if (!dayLogs.length) {
        tbody.innerHTML = `<tr><td colspan="8"><div class="empty-att">
      <div class="icon">📋</div><p>No records for ${formatDate(selDate)}</p>
    </div></td></tr>`;
        document.getElementById('att-summary').textContent = 'No records';
        return;
    }

    // Group by FingerID
    const grouped = {};
    dayLogs.forEach(log => {
        const id = log.FingerID;
        if (!grouped[id]) grouped[id] = [];
        grouped[id].push(log);
    });

    const rows = Object.entries(grouped).sort((a, b) =>
        (a[1][0].timestamp || 0) - (b[1][0].timestamp || 0)
    );

    let html = '';
    let presentCount = 0;

    rows.forEach(([fid, logs], idx) => {
        const user     = userMap[fid] || { name: logs[0].name || ('User #' + fid), company: logs[0].company || '' };
        const first    = logs[0];
        const last     = logs[logs.length - 1];
        const isComplete = logs.length > 1;
        const duration = isComplete ? calcDuration(first.timestamp, last.timestamp) : '—';
        if (isComplete) presentCount++;

        const fmtTime = ts => ts
            ? new Date(ts).toLocaleTimeString('en-IN', { hour: '2-digit', minute: '2-digit' })
            : '—';

        const timeline = logs.map((l, i) => {
            const t   = fmtTime(l.timestamp);
            const dir = l.direction || (i % 2 === 0 ? 'IN' : 'OUT');
            return `<div class="punch-entry">
        <span class="punch-time">${t}</span>
        <span class="badge ${dir === 'IN' ? 'badge-in' : 'badge-out'}">${dir}</span>
      </div>${i < logs.length - 1 ? '<div class="timeline-arrow">→</div>' : ''}`;
        }).join('');

        html += `
      <tr onclick="toggleExpand(${idx})" title="Click to expand all punches">
        <td style="opacity:.4">${idx + 1}</td>
        <td style="font-weight:600">${escHtml(user.name)}</td>
        <td style="opacity:.65;font-size:.82rem">${escHtml(user.company)}</td>
        <td><span class="badge badge-in">${fmtTime(first.timestamp)}</span></td>
        <td><span class="${isComplete ? 'badge badge-out' : ''}">${fmtTime(last.timestamp)}</span></td>
        <td style="font-weight:600;color:${isComplete ? 'var(--primary)' : 'rgba(255,255,255,.3)'}">${duration}</td>
        <td style="text-align:center;opacity:.7">${logs.length}</td>
        <td><span class="badge ${isComplete ? 'badge-present' : 'badge-incomplete'}">${isComplete ? 'Complete' : 'Still IN'}</span></td>
      </tr>
      <tr class="expand-row" id="expand-${idx}">
        <td class="expand-cell" colspan="8">
          <div class="punch-timeline">${timeline}</div>
        </td>
      </tr>`;
    });

    tbody.innerHTML = html;
    updateTodayCount();
    document.getElementById('att-summary').textContent =
        `${rows.length} employee(s) · ${presentCount} complete · ${rows.length - presentCount} still in · ${dayLogs.length} total punches`;
}

function updateTodayCount() {
    const today = todayISO();
    const count = Object.values(allLogs).filter(l => l.date === today).length;
    document.getElementById('m-today').textContent = count;
}

window.toggleExpand = (idx) => {
    document.getElementById(`expand-${idx}`).classList.toggle('active');
};

// ══════════════════════════════════════
// LIVE FEED
// ══════════════════════════════════════
let feedCount = 0;

function prependFeedItem(log) {
    const feed = document.getElementById('live-feed');
    feed.querySelector('div[style]')?.remove();

    const user = userMap[log.FingerID] || { name: log.name || ('User #' + log.FingerID), company: log.company || '' };
    const time = log.timestamp
        ? new Date(log.timestamp).toLocaleTimeString('en-IN', { hour: '2-digit', minute: '2-digit' })
        : 'Just now';

    const item = document.createElement('div');
    item.className = `feed-item${log.offline ? ' offline-item' : ''}`;
    item.innerHTML = `
    <div style="display:flex;justify-content:space-between;align-items:center;gap:.5rem">
      <div class="feed-name">${escHtml(user.name)}</div>
      <span class="badge ${log.direction === 'IN' ? 'badge-in' : 'badge-out'}">${log.direction || '?'}</span>
    </div>
    <div class="feed-meta">${escHtml(user.company)} · ${time}${log.offline ? ' · <span style="color:var(--accent)">OFFLINE SYNC</span>' : ''}</div>`;
    feed.prepend(item);
    feedCount++;
    document.getElementById('feed-count').textContent = `${feedCount} entries`;
}

// ══════════════════════════════════════
// UNIFIED CSV EXPORT
// ══════════════════════════════════════
document.getElementById('exp-start-date').value = todayISO();
document.getElementById('exp-end-date').value   = todayISO();

['exp-start-date', 'exp-end-date', 'exp-name', 'exp-company'].forEach(id => {
    document.getElementById(id).addEventListener('input', () => renderExportPreview());
});

window.renderExportPreview = () => {
    const startDate = document.getElementById('exp-start-date').value;
    const endDate   = document.getElementById('exp-end-date').value;
    const nameF     = document.getElementById('exp-name').value.trim().toLowerCase();
    const compF     = document.getElementById('exp-company').value.trim().toLowerCase();
    const wrap      = document.getElementById('export-preview-wrap');
    const tbody     = document.getElementById('export-preview-tbody');

    if (!startDate || !endDate || (!nameF && !compF)) {
        wrap.style.display = 'none';
        return;
    }

    const startTs = new Date(`${startDate}T00:00:00`).getTime();
    const endTs   = new Date(`${endDate}T23:59:59`).getTime();

    const filtered = Object.values(allLogs).filter(l => {
        const ts = l.timestamp || 0;
        if (ts < startTs || ts > endTs) return false;
        const user = userMap[l.FingerID] || { name: l.name || '', company: l.company || '' };
        if (nameF && !user.name.toLowerCase().includes(nameF)) return false;
        if (compF && !user.company.toLowerCase().includes(compF)) return false;
        return true;
    });

    if (!filtered.length) {
        wrap.style.display = 'none';
        return;
    }

    wrap.style.display = 'block';

    const grouped = {};
    filtered.forEach(l => {
        const key = `${l.date}__${l.FingerID}`;
        if (!grouped[key]) grouped[key] = [];
        grouped[key].push(l);
    });

    const sorted = Object.values(grouped).sort((a, b) => {
        if (a[0].date !== b[0].date) return a[0].date.localeCompare(b[0].date);
        return String(a[0].FingerID).localeCompare(String(b[0].FingerID));
    });

    tbody.innerHTML = sorted.map(entries => {
        const first = entries[0];
        const last  = entries[entries.length - 1];
        const user  = userMap[first.FingerID] || { name: first.name || ('User #' + first.FingerID), company: first.company || '' };
        const fmtT  = ts => ts ? new Date(ts).toLocaleTimeString('en-IN', { hour: '2-digit', minute: '2-digit' }) : '—';
        const durH  = entries.length > 1 ? ((last.timestamp - first.timestamp) / 3600000).toFixed(2) : '0.00';

        return `<tr>
            <td style="font-weight:600">${escHtml(user.name)}</td>
            <td style="opacity:.6">${first.date}</td>
            <td><span class="badge badge-in">${fmtT(first.timestamp)}</span></td>
            <td><span class="${entries.length > 1 ? 'badge badge-out' : ''}">${fmtT(last.timestamp)}</span></td>
            <td style="font-weight:600">${durH}h</td>
            <td style="text-align:center;opacity:.5">${entries.length}</td>
        </tr>`;
    }).join('');
};

window.unifiedExport = () => {
    const startDate = document.getElementById('exp-start-date').value;
    const endDate   = document.getElementById('exp-end-date').value;
    const nameF     = document.getElementById('exp-name').value.trim().toLowerCase();
    const compF     = document.getElementById('exp-company').value.trim().toLowerCase();

    if (!startDate || !endDate) { alert("Please select start and end dates."); return; }

    const startTs = new Date(`${startDate}T00:00:00`).getTime();
    const endTs   = new Date(`${endDate}T23:59:59`).getTime();

    let logs = Object.values(allLogs).filter(l => {
        const ts = l.timestamp || 0;
        if (ts < startTs || ts > endTs) return false;
        const user = userMap[l.FingerID] || { name: l.name || '', company: l.company || '' };
        if (nameF && !user.name.toLowerCase().includes(nameF)) return false;
        if (compF && !user.company.toLowerCase().includes(compF)) return false;
        return true;
    });

    if (!logs.length) { alert("No data found for the selected range."); return; }
    logs.sort((a, b) => (a.timestamp || 0) - (b.timestamp || 0));

    const grouped = {};
    logs.forEach(l => {
        const key = `${l.date}__${l.FingerID}`;
        if (!grouped[key]) grouped[key] = [];
        grouped[key].push(l);
    });

    const header = 'Name,Date,Work_Hours,Company,FingerID,Device_Name,First_IN,Last_OUT,Total_Punches,Status\n';
    const rows = Object.values(grouped)
        .sort((a, b) => {
            const dateA = a[0].date || "";
            const dateB = b[0].date || "";
            if (dateA !== dateB) return dateA.localeCompare(dateB);
            return String(a[0].FingerID).padStart(3, '0').localeCompare(String(b[0].FingerID).padStart(3, '0'));
        })
        .map(entries => {
            const first = entries[0];
            const last  = entries[entries.length - 1];
            const user  = userMap[first.FingerID] || { name: first.name || ('User #' + first.FingerID), company: first.company || '' };
            const fmtT  = ts => ts ? new Date(ts).toLocaleTimeString('en-IN', { hour: '2-digit', minute: '2-digit' }) : '';
            const durH  = entries.length > 1 ? ((last.timestamp - first.timestamp) / 3600000).toFixed(2) : '0.00';

            return [
                csvEsc(user.name),
                first.date || '',
                durH,
                csvEsc(user.company),
                first.FingerID || '',
                csvEsc(currentName),
                fmtT(first.timestamp),
                fmtT(last.timestamp),
                entries.length,
                entries.length > 1 ? 'Complete' : 'Incomplete'
            ].join(',');
        });

    const filename = `EMS_Report_${startDate}_to_${endDate}.csv`;
    download(filename, header + rows.join('\n'));
};

// ══════════════════════════════════════
// USER TABLE
// ══════════════════════════════════════
function renderUserTable() {
    const tbody = document.getElementById('user-tbody');
    const ids   = Object.keys(userMap).sort((a, b) => Number(a) - Number(b));
    document.getElementById('user-count').textContent = `${ids.length} users`;

    if (!ids.length) {
        tbody.innerHTML = `<tr><td colspan="4" style="text-align:center;padding:1.5rem;opacity:.4">No users yet</td></tr>`;
        return;
    }
    tbody.innerHTML = ids.map(id => {
        const u = userMap[id];
        return `<tr>
      <td style="opacity:.55;font-family:monospace">#${id}</td>
      <td style="font-weight:600">${escHtml(u.name)}</td>
      <td style="opacity:.65;font-size:.82rem">${escHtml(u.company)}</td>
      <td><button class="btn btn-danger" onclick="deleteUser(${id})">Remove</button></td>
    </tr>`;
    }).join('');
}

// ══════════════════════════════════════
// COMMAND FUNCTIONS
// ══════════════════════════════════════
window.setMode = m => {
    if (!currentDevice) { alert('ആദ്യം ഒരു device select ചെയ്യുക'); return; }
    set(ref(db, `devices/${currentDevice}/commands/mode`), m);
};

window.triggerEnroll = () => {
    // ── Device check ──
    if (!currentDevice) {
        alert('ആദ്യം ഒരു device select ചെയ്യുക');
        return;
    }

    const id      = document.getElementById('enr-id').value;
    const name    = document.getElementById('enr-name').value.trim();
    const company = document.getElementById('enr-company').value.trim();

    if (!id) { alert('Enter a Finger ID (1–127)'); return; }
    if (id < 1 || id > 127) { alert('ID must be 1–127'); return; }

    if (name) set(ref(db, `devices/${currentDevice}/users/${id}`), { name, company });
    set(ref(db, `devices/${currentDevice}/commands/enroll`), parseInt(id));

    document.getElementById('enroll-status').textContent =
        `⏳ Enroll command sent to "${currentName}" for ID ${id}. Place finger on device within 60 seconds.`;
};

window.triggerDelete = () => {
    if (!currentDevice) { alert('ആദ്യം ഒരു device select ചെയ്യുക'); return; }
    const id = document.getElementById('del-id').value;
    if (!id) { alert('Enter ID'); return; }
    if (confirm(`Delete fingerprint ID ${id}?`)) {
        set(ref(db, `devices/${currentDevice}/commands/delete`), parseInt(id));
    }
};

window.syncDeviceTime = () => {
    if (!currentDevice) { alert('ആദ്യം ഒരു device select ചെയ്യുക'); return; }
    const now     = Math.floor(Date.now() / 1000);
    set(ref(db, `devices/${currentDevice}/commands/set_time`), now);
    const monitor = document.getElementById('enroll-monitor');
    if (monitor) {
        monitor.innerHTML = `<span style="color:var(--success)">✅ Date & Time Sync Command Sent</span> <span style="opacity:.4">${new Date().toLocaleTimeString('en-IN')}</span>`;
    }
};

window.deleteUser = id => {
    if (!currentDevice) { alert('ആദ്യം ഒരു device select ചെയ്യുക'); return; }
    if (confirm(`Remove user #${id}?`)) remove(ref(db, `devices/${currentDevice}/users/${id}`));
};

// ══════════════════════════════════════
// TABS
// ══════════════════════════════════════
window.switchTab = (name, btn) => {
    document.querySelectorAll('.tab-panel').forEach(p => p.classList.remove('active'));
    document.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('active'));
    document.getElementById(`tab-${name}`).classList.add('active');
    btn.classList.add('active');
};

// ── Boot ──
initListeners();