// js/home.js — Home Dashboard logic
import { db } from './firebase-config.js';
import { ref, onValue, onChildAdded, off } from "https://www.gstatic.com/firebasejs/10.0.0/firebase-database.js";

const FB_DB_URL = "https://disag-ams-default-rtdb.asia-southeast1.firebasedatabase.app";

// ── Device persistence ──
function loadDevices() {
    try { return JSON.parse(localStorage.getItem('ems_devices') || '[]'); }
    catch { return []; }
}
function saveDevices(list) {
    localStorage.setItem('ems_devices', JSON.stringify(list));
}

let devices = loadDevices();
// NOTE: hardcoded fallback token removed.
// If localStorage is empty, discoverDevices() will auto-find devices from Firebase.

// ── State ──
const deviceState   = {};  // token → { online, punchesToday, rssi, heap, offlineLogs, userCount }
const unsubscribers = {};  // token → [unsub fns]

// ── Clock ──
function updateClock() {
    const el = document.getElementById('clock');
    if (el) el.textContent = new Date().toLocaleTimeString('en-IN', { hour12: false });
}
setInterval(updateClock, 1000);
updateClock();

// ── Today date string ──
function todayStr() {
    const d = new Date();
    return d.getFullYear() + '-' +
        String(d.getMonth() + 1).padStart(2, '0') + '-' +
        String(d.getDate()).padStart(2, '0');
}

// ── Escape HTML ──
function escHtml(s) {
    return String(s || '')
        .replace(/&/g, '&amp;').replace(/</g, '&lt;')
        .replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}

// ══════════════════════════════════════
// AUTO-DISCOVER devices from Firebase
// Runs on boot if localStorage is empty.
// Saves found devices to localStorage so
// employees.html & dashboard.js pick up
// correct names without any hardcoded token.
// ══════════════════════════════════════
async function discoverDevices() {
    if (devices.length) return; // already have saved devices, skip
    try {
        const res  = await fetch(`${FB_DB_URL}/devices.json`);
        const data = await res.json();
        if (!data || typeof data !== 'object') return;

        Object.entries(data).forEach(([uid, val]) => {
            if (devices.find(d => d.token === uid)) return; // skip duplicates
            const name =
                val?.status?.name ||
                val?.info?.name   ||
                val?.device_name  ||
                val?.name         ||
                'Device · ' + uid.substring(0, 8);
            devices.push({ token: uid, name });
        });

        if (devices.length) {
            saveDevices(devices);
            devices.forEach(d => {
                if (!unsubscribers[d.token]) subscribeDevice(d);
            });
            renderAll();
        }
    } catch (err) {
        console.error('discoverDevices error:', err);
    }
}

// ── Subscribe to a single device's Firebase nodes ──
function subscribeDevice(dev) {
    if (unsubscribers[dev.token]) {
        unsubscribers[dev.token].forEach(u => u());
        delete unsubscribers[dev.token];
    }
    const unsubs = [];
    const today  = todayStr();

    // Status listener
    const u1 = onValue(ref(db, `devices/${dev.token}/status`), snap => {
        const s        = snap.val() || {};
        const isOnline = s.lastSeen && (Date.now() - s.lastSeen < 90000);
        deviceState[dev.token] = {
            ...(deviceState[dev.token] || {}),
            online:      isOnline,
            rssi:        s.rssi      || -100,
            heap:        s.freeHeap  || 0,
            offlineLogs: s.offlineLogs || 0,
        };
        renderAll();
    });
    unsubs.push(u1);

    // Today's punches
    const u2 = onValue(ref(db, `devices/${dev.token}/logs`), snap => {
        const logs  = snap.val() || {};
        const count = Object.values(logs).filter(l => l.date === today).length;
        deviceState[dev.token] = { ...(deviceState[dev.token] || {}), punchesToday: count };
        renderAll();
    });
    unsubs.push(u2);

    // Device user count
    const u3 = onValue(ref(db, `devices/${dev.token}/users`), snap => {
        const users = snap.val() || {};
        deviceState[dev.token] = {
            ...(deviceState[dev.token] || {}),
            userCount: Object.keys(users).length
        };
        renderAll();
    });
    unsubs.push(u3);

    unsubscribers[dev.token] = unsubs;
}

function subscribeAll() {
    devices.forEach(subscribeDevice);
}

// ── Render device grid + stats bar ──
function renderAll() {
    const grid  = document.getElementById('device-grid');
    const empty = document.getElementById('empty-state');
    if (!grid || !empty) return;

    empty.style.display = devices.length === 0 ? 'block' : 'none';
    grid.querySelectorAll('.device-card').forEach(c => c.remove());

    devices.forEach(dev => {
        const st       = deviceState[dev.token] || {};
        const isOnline = st.online || false;
        const punches  = st.punchesToday || 0;
        const rssi     = st.rssi || -100;
        const heap     = st.heap || 0;
        const offline  = st.offlineLogs || 0;
        const signal   = Math.min(100, Math.max(0, 2 * (rssi + 100)));

        const card     = document.createElement('div');
        card.className = `device-card ${isOnline ? 'online' : 'offline'}`;
        card.id        = `card-${dev.token}`;
        card.innerHTML = `
      <div class="card-header">
        <div class="device-info">
          <h3>${escHtml(dev.name)}</h3>
          <span style="font-size:.7rem;opacity:.4;font-family:monospace">${dev.token}</span>
        </div>
        <div class="status-badge ${isOnline ? 'online' : 'offline'}">
          <div class="status-dot"></div>
          ${isOnline ? 'ONLINE' : 'OFFLINE'}
        </div>
      </div>
      <div class="today-punches">
        <div>
          <div class="punch-count">${punches}</div>
          <div class="punch-label">Punches Today (${new Date().toLocaleDateString('en-IN', { day: 'numeric', month: 'short' })})</div>
        </div>
        <div style="font-size:2.5rem">👆</div>
      </div>
      <div class="device-metrics">
        <div class="metric">
          <div class="metric-val" style="color:var(--success)">${signal}%</div>
          <div class="metric-lbl">Signal</div>
        </div>
        <div class="metric">
          <div class="metric-val" style="color:var(--primary)">${(heap / 1024).toFixed(0)}K</div>
          <div class="metric-lbl">Free Heap</div>
        </div>
        <div class="metric">
          <div class="metric-val" style="color:${offline > 0 ? 'var(--accent)' : 'var(--success)'}">${offline}</div>
          <div class="metric-lbl">Unsync'd Logs</div>
        </div>
      </div>
      <div class="card-actions">
        <button class="btn btn-primary" onclick="openDashboard('${dev.token}','${escHtml(dev.name)}')">📊 Manage</button>
        <button class="btn btn-secondary" onclick="renameDevice('${dev.token}')" style="flex:0;padding:.7rem 1rem" title="Rename">✏️</button>
        <button class="btn btn-accent"    onclick="removeDevice('${dev.token}')" style="flex:0;padding:.7rem 1rem" title="Remove">🗑</button>
      </div>`;
        grid.appendChild(card);
    });

    // Stats bar
    const totalDevicesEl  = document.getElementById('total-devices');
    const onlineEl        = document.getElementById('online-devices');
    const totalTodayEl    = document.getElementById('total-today');
    const totalUsersEl    = document.getElementById('total-users');

    if (totalDevicesEl) totalDevicesEl.textContent = devices.length;

    const onlineCount = Object.values(deviceState).filter(s => s.online).length;
    if (onlineEl) onlineEl.textContent = onlineCount;

    const allPunches = Object.values(deviceState).reduce((a, s) => a + (s.punchesToday || 0), 0);
    if (totalTodayEl) totalTodayEl.textContent = allPunches;

    const totalUsersCount = Object.values(deviceState).reduce((a, s) => a + (s.userCount || 0), 0);
    if (totalUsersEl) totalUsersEl.textContent = totalUsersCount;
}

// ── Window-exposed functions ──
window.openDashboard = (token, name) => {
    window.location.href = `index.html?device=${token}&name=${encodeURIComponent(name)}`;
};

window.showAddModal = () =>
    document.getElementById('add-modal').classList.add('active');

window.hideAddModal = () =>
    document.getElementById('add-modal').classList.remove('active');

window.addDevice = () => {
    const nameEl  = document.getElementById('new-device-name');
    const tokenEl = document.getElementById('new-device-token');
    const name    = nameEl.value.trim();
    const token   = tokenEl.value.trim().toLowerCase();

    if (!name)  { alert('Enter a device name');  return; }
    if (!token) { alert('Enter a device token'); return; }
    if (devices.find(d => d.token === token)) { alert('Device already added'); return; }

    devices.push({ token, name });
    saveDevices(devices);
    subscribeDevice({ token, name });
    window.hideAddModal();
    nameEl.value  = '';
    tokenEl.value = '';
    renderAll();
};

window.removeDevice = (token) => {
    if (!confirm('Remove this device from dashboard?')) return;
    if (unsubscribers[token]) {
        unsubscribers[token].forEach(u => u());
        delete unsubscribers[token];
    }
    delete deviceState[token];
    devices = devices.filter(d => d.token !== token);
    saveDevices(devices);
    renderAll();
};

// Rename device — updates localStorage so employees.html & dashboard.js
// also see the new name immediately (they read from same ems_devices key).
window.renameDevice = (token) => {
    const current = devices.find(d => d.token === token);
    if (!current) return;
    const newName = prompt('Enter new device name:', current.name);
    if (!newName || !newName.trim()) return;
    current.name = newName.trim();
    saveDevices(devices);
    renderAll();
};

// ── Boot ──
renderAll();
subscribeAll();
discoverDevices(); // auto-discover if localStorage was empty