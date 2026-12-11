/**
 * EMS – Common Sidebar & Topbar
 * Usage: <script src="sidebar.js" data-page="dashboard"></script>
 *
 * data-page values:
 *   dashboard | companies | branches | devices | departments | employees | attendance | reports | settings
 *
 * user_types_id:
 *   1 = Super Admin      → sees everything
 *   2 = Company Admin    → no Companies, no Devices
 *   3 = Branch Manager   → no Companies, no Devices, no Branches (list)
 *   4 = Department Admin → Dashboard, Departments (own company), Employees (own dept), Attendance, Reports
 *   5 = Employee         → Dashboard, Attendance only
 */

(function () {

  /* ── CSS ──────────────────────────────────────────────────────── */
  const style = document.createElement("style");
  style.textContent = `
  :root {
    --sidebar-w: 240px;
    --topbar-h: 64px;
    --blue-dark:   #0a2d6e;
    --blue-main:   #1a5dc8;
    --blue-light:  #e8f0fd;
    --blue-accent: #4f8ef7;
    --text-main:   #1a1f2e;
    --text-muted:  #6b7280;
    --border:      #e5e7eb;
    --bg-page:     #f0f4fb;
    --white:       #ffffff;
    --green:       #16a34a;
    --green-light: #dcfce7;
    --amber:       #d97706;
    --amber-light: #fef3c7;
    --red:         #dc2626;
    --red-light:   #fee2e2;
  }

  * { box-sizing: border-box; }

  body {
    font-family: 'Plus Jakarta Sans', sans-serif;
    background: var(--bg-page);
    color: var(--text-main);
    min-height: 100vh;
    margin: 0; padding: 0;
  }

  /* ── SIDEBAR ── */
  .ems-sidebar {
    position: fixed; top: 0; left: 0;
    width: var(--sidebar-w); height: 100vh;
    background: var(--blue-dark);
    display: flex; flex-direction: column;
    z-index: 100; transition: transform .3s ease;
  }

  .ems-sidebar-logo {
    padding: 20px 20px 16px;
    border-bottom: 1px solid rgba(255,255,255,.1);
    display: flex; align-items: center; gap: 10px;
  }

  .ems-sidebar-logo .logo-icon {
    width: 36px; height: 36px;
    background: var(--blue-accent); border-radius: 10px;
    display: flex; align-items: center; justify-content: center;
    font-size: 18px; color: #fff; flex-shrink: 0;
  }

  .ems-sidebar-logo .logo-text { font-size: 15px; font-weight: 700; color: #fff; letter-spacing: .3px; }
  .ems-sidebar-logo .logo-sub  { display: block; font-size: 11px; color: rgba(255,255,255,.5); font-weight: 400; }

  .ems-sidebar-nav { padding: 16px 12px; flex: 1; overflow-y: auto; }

  .ems-nav-label {
    font-size: 10px; font-weight: 600;
    color: rgba(255,255,255,.35); letter-spacing: 1px;
    text-transform: uppercase; padding: 8px 8px 6px; margin-top: 8px;
    display: block;
  }

  .ems-nav-item {
    display: flex; align-items: center; gap: 10px;
    padding: 10px 12px; border-radius: 10px;
    color: rgba(255,255,255,.65); text-decoration: none;
    font-size: 13.5px; font-weight: 500; margin-bottom: 2px;
    transition: all .2s; cursor: pointer;
  }

  .ems-nav-item:hover { background: rgba(255,255,255,.08); color: #fff; }

  .ems-nav-item.active {
    background: var(--blue-accent); color: #fff;
    box-shadow: 0 4px 12px rgba(79,142,247,.4);
  }

  .ems-nav-item i { font-size: 17px; flex-shrink: 0; }

  .ems-sidebar-footer {
    padding: 16px 12px;
    border-top: 1px solid rgba(255,255,255,.1);
  }

  .ems-user-chip {
    display: flex; align-items: center; gap: 10px;
    padding: 10px 12px; border-radius: 10px;
    background: rgba(255,255,255,.08);
  }

  .ems-user-avatar {
    width: 32px; height: 32px; border-radius: 50%;
    background: var(--blue-accent);
    display: flex; align-items: center; justify-content: center;
    font-size: 13px; font-weight: 700; color: #fff; flex-shrink: 0;
  }

  .ems-user-name { font-size: 13px; font-weight: 600; color: #fff; }
  .ems-user-role { font-size: 11px; color: rgba(255,255,255,.45); }

  /* ── TOPBAR ── */
  .ems-topbar {
    position: fixed; top: 0; left: var(--sidebar-w); right: 0;
    height: var(--topbar-h); background: var(--white);
    border-bottom: 1px solid var(--border);
    display: flex; align-items: center; padding: 0 24px; gap: 16px; z-index: 90;
  }

  .ems-topbar-title { font-size: 17px; font-weight: 700; color: var(--text-main); flex: 1; }

  .ems-topbar-search {
    display: flex; align-items: center;
    background: var(--bg-page); border: 1px solid var(--border);
    border-radius: 10px; padding: 0 14px; gap: 8px; height: 38px; width: 220px;
  }

  .ems-topbar-search input {
    border: none; background: transparent; outline: none;
    font-size: 13px; color: var(--text-main); width: 100%; font-family: inherit;
  }

  .ems-topbar-search i { color: var(--text-muted); font-size: 15px; }

  .ems-topbar-btn {
    width: 38px; height: 38px; border-radius: 10px;
    border: 1px solid var(--border); background: var(--white);
    display: flex; align-items: center; justify-content: center;
    cursor: pointer; color: var(--text-muted); font-size: 17px;
    position: relative; transition: all .2s;
  }

  .ems-topbar-btn:hover { background: var(--bg-page); color: var(--blue-main); }

  .ems-badge-dot {
    position: absolute; top: 7px; right: 7px;
    width: 8px; height: 8px; border-radius: 50%;
    background: var(--red); border: 2px solid #fff;
  }

  .ems-avatar-top {
    width: 36px; height: 36px; border-radius: 50%;
    background: var(--blue-main);
    display: flex; align-items: center; justify-content: center;
    font-size: 13px; font-weight: 700; color: #fff; cursor: pointer; flex-shrink: 0;
  }

  /* ── MENU TOGGLE (mobile) ── */
  .ems-menu-toggle {
    display: none; width: 38px; height: 38px; border-radius: 10px;
    border: 1px solid var(--border); background: var(--white);
    align-items: center; justify-content: center;
    cursor: pointer; font-size: 18px; color: var(--text-main);
  }

  /* ── MAIN OFFSET ── */
  .ems-main {
    margin-left: var(--sidebar-w);
    margin-top: var(--topbar-h);
    padding: 28px 28px 40px;
    min-height: calc(100vh - var(--topbar-h));
  }

  /* ── OVERLAY (mobile) ── */
  .ems-overlay {
    display: none;
    position: fixed; inset: 0;
    background: rgba(0,0,0,.4);
    z-index: 99;
  }

  .ems-overlay.show { display: block; }

  @media (max-width: 768px) {
    .ems-sidebar { transform: translateX(-100%); }
    .ems-sidebar.open { transform: translateX(0); }
    .ems-topbar { left: 0; }
    .ems-main { margin-left: 0; padding: 20px 16px 40px; }
    .ems-menu-toggle { display: flex !important; }
    .ems-topbar-search { display: none; }
  }
  `;
  document.head.appendChild(style);

  /* ── Google Font ──────────────────────────────────────────────── */
  if (!document.querySelector('link[href*="Plus+Jakarta"]')) {
    const font = document.createElement("link");
    font.rel  = "stylesheet";
    font.href = "https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap";
    document.head.appendChild(font);
  }

  /* ── Bootstrap Icons ─────────────────────────────────────────── */
  if (!document.querySelector('link[href*="bootstrap-icons"]')) {
    const bi = document.createElement("link");
    bi.rel  = "stylesheet";
    bi.href = "https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css";
    document.head.appendChild(bi);
  }

  /* ── Role helpers ────────────────────────────────────────────── */
  function getUser() {
    try { return JSON.parse(localStorage.getItem("user") || "{}"); }
    catch (e) { return {}; }
  }

  function getUserRole() {
    return Number(getUser().user_types_id) || 99;
  }

  function getScopeIds() {
    return {
      company_id:    localStorage.getItem("company_id"),
      branch_id:     localStorage.getItem("branch_id"),
      department_id: localStorage.getItem("department_id"),
    };
  }

  const ROLE_LABELS = {
    1: "Super Admin",
    2: "Company Admin",
    3: "Branch Manager",
    4: "Department Admin",
    5: "Employee",
  };

  function getRoleLabel() {
    return ROLE_LABELS[getUserRole()] || "Employee";
  }

  /* ── Nav visibility per role ─────────────────────────────────────
   *
   *  visibleTo: array of role IDs that can see this item.
   *             null  = all roles see it.
   *
   *  Role access summary:
   *  1 (Super Admin)      → everything
   *  2 (Company Admin)    → no Companies, no Devices
   *  3 (Branch Manager)   → no Companies, no Devices, no Branches page
   *  4 (Dept Admin)       → Dashboard, Departments, Employees,
   *                         Attendance, Reports, Settings, Logout
   *  5 (Employee)         → Dashboard, Attendance, Logout only
   * ─────────────────────────────────────────────────────────────── */
  const NAV = [
    { section: "Main" },
    {
      id: "dashboard",
      label: "Dashboard",
      icon: "bi-grid-1x2-fill",
      href: "Dashboard.html",
      visibleTo: null,                  // all roles
    },
    {
      id: "companies",
      label: "Companies",
      icon: "bi-building-fill",
      href: "companies.html",
      visibleTo: [1],                   // Super Admin only
    },
    {
      id: "branches",
      label: "Branches",
      icon: "bi-diagram-3-fill",
      href: "branches.html",
      visibleTo: [1, 2],               // Super Admin + Company Admin
    },
    {
      id: "devices",
      label: "Devices",
      icon: "bi-cpu-fill",
      href: "firebase_devices.php",
      visibleTo: [1],                   // Super Admin only
    },
    {
      id: "departments",
      label: "Departments",
      icon: "bi-building",
      href: "departments.html",
      visibleTo: [1, 2, 3, 4],         // ✅ Dept Admin CAN see departments
    },
    {
      id: "employees",
      label: "Employees",
      icon: "bi-people-fill",
      href: "employees.html",
      visibleTo: [1, 2, 3, 4],         // ✅ FIXED: Role 5 (Employee) cannot see
    },
    { section: "Attendance" },
    {
      id: "attendance",
      label: "Attendance",
      icon: "bi-calendar-check-fill",
      href: "attendance-logs.html",
      visibleTo: null,                  // all roles
    },
    {
      id: "reports",
      label: "Reports",
      icon: "bi-clock-history",
      href: "#",
      visibleTo: [1, 2, 3, 4],         // not Employee
    },
    { section: "Settings" },
    {
      id: "settings",
      label: "Settings",
      icon: "bi-gear-fill",
      href: "#",
      visibleTo: [1, 2, 3],            // Admin + Company + Branch only
    },
    {
      id: "logout",
      label: "Logout",
      icon: "bi-box-arrow-left",
      href: "index.html",
      logout: true,
      visibleTo: null,                  // all roles
    },
  ];

  /* ── Active page ─────────────────────────────────────────────── */
  const scriptTag  = document.currentScript;
  const activePage = (scriptTag && scriptTag.dataset.page)
    || window.__emsPage
    || "";

  /* ── Page title map ──────────────────────────────────────────── */
  const PAGE_TITLES = {
    dashboard:      "Dashboard",
    companies:      "Companies",
    branches:       "Branches",
    devices:        "Devices",
    departments:    "Departments",
    employees:      "Employees",
    attendance:     "Attendance",
    reports:        "Reports",
    settings:       "Settings",
  };

  /* ── Build nav HTML ──────────────────────────────────────────── */
  function buildNav() {
    const myRole = getUserRole();
    return NAV.map(item => {
      if (item.section) {
        return `<span class="ems-nav-label">${item.section}</span>`;
      }

      // visibleTo null = everyone; array = only listed roles
      if (item.visibleTo !== null && !item.visibleTo.includes(myRole)) return "";

      const active  = item.id === activePage ? " active" : "";
      const onclick = item.logout ? ` onclick="emsLogout()"` : "";
      return `
        <a class="ems-nav-item${active}" href="${item.href}"${onclick}>
          <i class="bi ${item.icon}"></i> ${item.label}
        </a>`;
    }).join("");
  }

  /* ── Build sidebar ───────────────────────────────────────────── */
  const sidebarEl = document.createElement("aside");
  sidebarEl.className = "ems-sidebar";
  sidebarEl.id = "emsSidebar";
  sidebarEl.innerHTML = `
    <div class="ems-sidebar-logo">
      <div class="logo-icon"><i class="bi bi-diagram-3-fill"></i></div>
      <div>
        <span class="logo-text">EMS</span>
        <small class="logo-sub">Employee Management</small>
      </div>
    </div>
    <nav class="ems-sidebar-nav">${buildNav()}</nav>
    <div class="ems-sidebar-footer">
      <div class="ems-user-chip">
        <div class="ems-user-avatar" id="emsUserAvatarSidebar">A</div>
        <div>
          <div class="ems-user-name" id="emsUserNameSidebar">Admin</div>
          <div class="ems-user-role" id="emsUserRoleSidebar">Administrator</div>
        </div>
      </div>
    </div>
  `;

  /* ── Build topbar ────────────────────────────────────────────── */
  const topbarEl = document.createElement("header");
  topbarEl.className = "ems-topbar";
  topbarEl.innerHTML = `
    <button class="ems-menu-toggle" onclick="emsToggleSidebar()">
      <i class="bi bi-list"></i>
    </button>
    <div class="ems-topbar-title">${PAGE_TITLES[activePage] || "EMS"}</div>
    <div class="ems-topbar-search">
      <i class="bi bi-search"></i>
      <input type="text" placeholder="Search..." id="emsGlobalSearch">
    </div>
    <button class="ems-topbar-btn" title="Notifications">
      <i class="bi bi-bell"></i>
      <span class="ems-badge-dot"></span>
    </button>
    <div class="ems-avatar-top" id="emsUserAvatarTop">A</div>
  `;

  /* ── Mobile overlay ──────────────────────────────────────────── */
  const overlayEl = document.createElement("div");
  overlayEl.className = "ems-overlay";
  overlayEl.id = "emsOverlay";
  overlayEl.onclick = () => emsToggleSidebar();

  /* ── Global functions ────────────────────────────────────────── */
  window.emsToggleSidebar = function () {
    document.getElementById("emsSidebar")?.classList.toggle("open");
    document.getElementById("emsOverlay")?.classList.toggle("show");
  };

  window.emsLogout = function () {
    localStorage.clear();
    window.location.href = "index.html";
  };

  /* ── API scope filter (use in every page) ────────────────────────
   *
   *  Usage:
   *    const all      = data.users || [];
   *    const filtered = emsFilterByScope(all);
   *
   *  Filters:
   *    Role 1 → returns all items unchanged
   *    Role 2 → items where item.company_id == stored company_id
   *    Role 3 → items where item.branch_id  == stored branch_id
   *    Role 4 → items where item.department_id == stored department_id
   *             BUT for /departments endpoint, shows all depts in same company
   *    Role 5 → only the employee's own record
   * ─────────────────────────────────────────────────────────────── */
  window.emsFilterByScope = function (items, entityType) {
    const role  = getUserRole();
    const scope = getScopeIds();
    const user  = getUser();

    if (role === 1) return items; // Super Admin → all

    if (role === 2) {
      // Company Admin → filter by company_id
      return items.filter(i =>
        !scope.company_id || String(i.company_id) === String(scope.company_id)
      );
    }

    if (role === 3) {
      // Branch Manager → filter by branch_id
      return items.filter(i =>
        !scope.branch_id || String(i.branch_id) === String(scope.branch_id)
      );
    }

    if (role === 4) {
      // Dept Admin:
      //   departments page → show all depts in same company
      //   employees page   → show only their department's employees
      if (entityType === "departments") {
        return items.filter(i =>
          !scope.company_id || String(i.company_id) === String(scope.company_id)
        );
      }
      return items.filter(i =>
        !scope.department_id || String(i.department_id) === String(scope.department_id)
      );
    }

    if (role === 5) {
      // Employee → own record only
      return items.filter(i => String(i.id) === String(user.id));
    }

    return items;
  };

  /* ── Init (runs after DOM ready) ─────────────────────────────── */
  function init() {
    document.body.prepend(overlayEl);
    document.body.prepend(topbarEl);
    document.body.prepend(sidebarEl);

    /* Wrap existing page content inside ems-main */
    const existing = document.querySelector("main, .main, #pageContent, .ems-content");
    if (existing) {
      existing.classList.add("ems-main");
    } else {
      const wrapper = document.createElement("div");
      wrapper.className = "ems-main";
      Array.from(document.body.children)
        .filter(el => el !== sidebarEl && el !== topbarEl && el !== overlayEl)
        .forEach(c => wrapper.appendChild(c));
      document.body.appendChild(wrapper);
    }

    /* User info */
    const name     = localStorage.getItem("username") || "Admin";
    const initials = name.split(" ").map(w => w[0]).join("").toUpperCase().slice(0, 2);
    const sa = document.getElementById("emsUserAvatarSidebar");
    const ta = document.getElementById("emsUserAvatarTop");
    const sn = document.getElementById("emsUserNameSidebar");
    const sr = document.getElementById("emsUserRoleSidebar");
    if (sa) sa.textContent = initials;
    if (ta) ta.textContent = initials;
    if (sn) sn.textContent = name;
    if (sr) sr.textContent = getRoleLabel();

    /* Wire topbar search */
    const searchEl = document.getElementById("emsGlobalSearch");
    if (searchEl && window.emsOnSearch) {
      searchEl.addEventListener("input", () => window.emsOnSearch(searchEl.value));
    }
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", init);
  } else {
    init();
  }

})();