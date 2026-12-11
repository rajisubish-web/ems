(function () {

  const SIDEBAR_API_URL = "https://emsapis.disagglobal.com/api"; // ⚠️ confirm this matches your actual API domain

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

  /* ── AVATAR + DROPDOWN ── */
  .ems-avatar-wrap {
    position: relative;
  }

  .ems-avatar-top {
    width: 36px; height: 36px; border-radius: 50%;
    background: var(--blue-main);
    display: flex; align-items: center; justify-content: center;
    font-size: 13px; font-weight: 700; color: #fff; cursor: pointer; flex-shrink: 0;
    border: 2px solid transparent; transition: border-color .2s;
  }

  .ems-avatar-wrap.open .ems-avatar-top { border-color: var(--blue-light); }

  .ems-avatar-dropdown {
    position: absolute; top: calc(100% + 10px); right: 0;
    width: 220px; background: var(--white);
    border: 1px solid var(--border); border-radius: 14px;
    box-shadow: 0 12px 32px rgba(16,24,64,.14);
    padding: 8px; display: none; z-index: 200;
  }

  .ems-avatar-wrap.open .ems-avatar-dropdown { display: block; }

  .ems-avatar-dropdown-header {
    padding: 10px 12px 8px; border-bottom: 1px solid var(--border); margin-bottom: 6px;
  }

  .ems-avatar-dropdown-header .name { font-size: 13.5px; font-weight: 700; color: var(--text-main); }
  .ems-avatar-dropdown-header .role { font-size: 11.5px; color: var(--text-muted); margin-top: 1px; }

  .ems-avatar-dropdown-item {
    display: flex; align-items: center; gap: 10px;
    width: 100%; padding: 10px 12px; border-radius: 9px;
    border: none; background: transparent; text-align: left;
    font-family: inherit; font-size: 13px; font-weight: 600;
    color: var(--text-main); cursor: pointer; transition: background .15s;
    text-decoration: none;
  }

  .ems-avatar-dropdown-item:hover { background: var(--blue-light); color: var(--blue-main); }
  .ems-avatar-dropdown-item i { font-size: 15px; width: 18px; text-align: center; flex-shrink: 0; }

  .ems-avatar-dropdown-item.danger:hover { background: var(--red-light); color: var(--red); }

  .ems-avatar-dropdown-divider { height: 1px; background: var(--border); margin: 6px 4px; }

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
    .ems-avatar-dropdown { right: -8px; width: 200px; }
  }

  /* ── SHARED MODAL (Update Profile / Change Password) ── */
  .ems-modal-overlay {
    display: none; position: fixed; inset: 0; z-index: 300;
    background: rgba(15,23,42,.45); align-items: center; justify-content: center;
  }
  .ems-modal-overlay.show { display: flex; }
  .ems-modal-box {
    width: 380px; max-width: 92vw; background: #fff; border-radius: 16px;
    padding: 22px; box-shadow: 0 20px 50px rgba(0,0,0,.2);
  }
  .ems-modal-box h5 { margin: 0 0 16px; font-size: 16px; font-weight: 800; color: var(--text-main); }
  .ems-modal-field { margin-bottom: 14px; }
  .ems-modal-field label { display:block; font-size:12.5px; font-weight:600; color: var(--text-main); margin-bottom:5px; }
  .ems-modal-field input {
    width: 100%; padding: 9px 12px; border-radius: 9px;
    border: 1.5px solid var(--border); font-family: inherit; font-size: 13.5px; outline: none;
  }
  .ems-modal-field input:focus { border-color: var(--blue-main); }
  .ems-modal-actions { display: flex; justify-content: flex-end; gap: 8px; margin-top: 6px; }
  .ems-modal-btn { padding: 9px 16px; border-radius: 9px; font-size: 13px; font-weight: 700; border: none; cursor: pointer; font-family: inherit; }
  .ems-modal-btn.cancel { background: #f3f4f6; color: var(--text-main); }
  .ems-modal-btn.save   { background: var(--blue-main); color: #fff; }
  .ems-modal-btn:disabled { opacity: .6; cursor: not-allowed; }
  .ems-modal-alert { font-size: 12.5px; padding: 8px 12px; border-radius: 8px; margin-bottom: 12px; }
  .ems-modal-alert.err { background: var(--red-light); color: var(--red); }
  .ems-modal-alert.ok  { background: var(--green-light); color: var(--green); }

  /* ── SHARED LEAVE/WFH + DOCUMENTS LIST MODALS ── */
  .ems-lm-box { width: 900px; max-width: 95vw; max-height: 88vh; display:flex; flex-direction:column; }
  .ems-lm-tools { display:flex; gap:8px; align-items:center; justify-content:space-between; margin-bottom:12px; flex-wrap:wrap; }
  .ems-lm-tools select { padding:6px 10px; border:1.5px solid var(--border); border-radius:8px; font-family:inherit; font-size:13px; }
  .ems-lm-body { overflow:auto; flex:1; }
  .ems-lm-table { width:100%; border-collapse:collapse; font-size:13px; }
  .ems-lm-table th { text-align:left; padding:9px 12px; font-size:11.5px; text-transform:uppercase; color:var(--text-muted); background:#f9fafb; border-bottom:1px solid var(--border); white-space:nowrap; }
  .ems-lm-table td { padding:10px 12px; border-bottom:1px solid #f3f4f6; vertical-align:middle; }
  .ems-lm-table tbody tr { cursor:pointer; }
  .ems-lm-table tbody tr:hover { background:#f8f9ff; }
  .ems-lm-badge { display:inline-block; padding:3px 9px; border-radius:20px; font-size:11.5px; font-weight:700; }
  .ems-lm-badge.Approved { background:var(--green-light); color:var(--green); }
  .ems-lm-badge.Pending  { background:var(--amber-light); color:var(--amber); }
  .ems-lm-badge.Rejected { background:var(--red-light);   color:var(--red); }
  .ems-lm-pager { display:flex; justify-content:space-between; align-items:center; margin-top:12px; font-size:12.5px; color:var(--text-muted); }
  .ems-lm-pager button { border:1.5px solid var(--border); background:#fff; border-radius:8px; width:32px; height:32px; cursor:pointer; }
  .ems-lm-pager button:disabled { opacity:.4; cursor:not-allowed; }
  .ems-lm-detail { background:#f9fafb; border-radius:12px; padding:14px 16px; font-size:13px; }
  .ems-lm-detail .ems-modal-btn { margin-right:6px; }
  .ems-lm-approve { background:var(--green-light); color:var(--green); }
  .ems-lm-reject  { background:var(--red-light);   color:var(--red); }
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

  /* ── SweetAlert2 (used for popups) ── */
  if (!window.Swal && !document.querySelector('script[src*="sweetalert2"]')) {
    const swalScript = document.createElement("script");
    swalScript.src = "https://cdn.jsdelivr.net/npm/sweetalert2@11";
    document.head.appendChild(swalScript);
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
   *  visibleTo: array of role IDs that can see this item.
   *             null  = all roles see it.
   *  hidden:    true   = item is fully hidden for EVERYONE.
   * ─────────────────────────────────────────────────────────────── */
  const NAV = [
    { section: "Main" },
    {
      id: "dashboard",
      label: "Dashboard",
      icon: "bi-grid-1x2-fill",
      href: "Dashboard.html",
      visibleTo: null,
    },
    {
      id: "companies",
      label: "Companies",
      icon: "bi-building-fill",
      href: "companies.html",
      visibleTo: [1],
    },
    {
      id: "branches",
      label: "Branches",
      icon: "bi-diagram-3-fill",
      href: "branches.html",
      visibleTo: [1, 2],
    },
    {
      id: "devices",
      label: "Devices",
      icon: "bi-cpu-fill",
      href: "firebase_devices.php",
      visibleTo: [1],
    },
    {
      id: "departments",
      label: "Departments",
      icon: "bi-building",
      href: "departments.html",
      visibleTo: [1, 2, 3, 4],
    },
    {
      id: "employees",
      label: "Employees",
      icon: "bi-people-fill",
      href: "employees.html",
      visibleTo: [1, 2, 3, 4],
    },
    { section: "Attendance", hidden: true },
    {
      id: "attendance",
      label: "Attendance",
      icon: "bi-calendar-check-fill",
      href: "attendance-logs.html",
      visibleTo: null,
      hidden: true,
    },
    {
      id: "holidays",
      label: "Holidays",
      icon: "bi-calendar2-week-fill",
      href: "holidays.html",
      visibleTo: [1, 2, 3, 4],
    },
    {
      id: "reports",
      label: "Reports",
      icon: "bi-clock-history",
      href: "#",
      visibleTo: [1, 2, 3, 4],
    },
    { section: "Settings" },
    {
      id: "plans",
      label: "Plans & Pricing",
      icon: "bi-tags-fill",
      href: "add-plan.html",
      visibleTo: [1],
    },
    {
      id: "payment-orders",
      label: "Payment Orders",
      icon: "bi-credit-card-2-front-fill",
      href: "payment-orders.html",
      visibleTo: [1],
    },
    {
      id: "settings",
      label: "Settings",
      icon: "bi-gear-fill",
      href: "#",
      visibleTo: [1, 2, 3],
    },
    {
      id: "logout",
      label: "Logout",
      icon: "bi-box-arrow-left",
      href: "index.html",
      logout: true,
      visibleTo: null,
    },

    { section: "Attendance Import" },
    {
      id: "attendance-mapping",
      label: "Map Employees",
      icon: "bi-diagram-3-fill",
      href: "attendance-mapping.html",
      visibleTo: [1, 2, 3, 4],
    },
    {
      id: "attendance-upload",
      label: "Upload Attendance",
      icon: "bi-cloud-upload-fill",
      href: "attendance-upload.html",
      visibleTo: [1, 2, 3, 4],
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
    holidays:       "Holidays",
    reports:        "Reports",
    plans:          "Plans & Pricing",
    "payment-orders": "Payment Orders",
    settings:       "Settings",
    "attendance-mapping": "Map Employees",
    "attendance-upload":  "Upload Attendance",
  };

  /* ── Build nav HTML ──────────────────────────────────────────── */
  function buildNav() {
    const myRole = getUserRole();
    return NAV.map(item => {
      if (item.hidden) return "";

      if (item.section) {
        return `<span class="ems-nav-label">${item.section}</span>`;
      }

      if (item.visibleTo !== null && !item.visibleTo.includes(myRole)) return "";

      const active  = item.id === activePage ? " active" : "";
      const onclick = item.logout ? ` onclick="emsLogout()"` : "";

      let href = item.href;
      if (item.id === "dashboard" && myRole === 5) {
        href = "employee-dashboard.html";
      }

      return `
        <a class="ems-nav-item${active}" href="${href}"${onclick}>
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

  window.emsToggleAvatarMenu = function (evt) {
    if (evt) evt.stopPropagation();
    document.getElementById("emsAvatarWrap")?.classList.toggle("open");
  };

  window.emsCloseAvatarMenu = function () {
    document.getElementById("emsAvatarWrap")?.classList.remove("open");
  };

  window.emsOpenProfile = function (evt) {
    if (evt) evt.preventDefault();
    emsCloseAvatarMenu();
    if (typeof window.openProfileModal === "function") {
      window.openProfileModal();
    } else {
      console.warn("openProfileModal() is not defined on this page.");
    }
  };

  window.emsOpenPassword = function (evt) {
    if (evt) evt.preventDefault();
    emsCloseAvatarMenu();
    if (typeof window.openPasswordModal === "function") {
      window.openPasswordModal();
    } else {
      console.warn("openPasswordModal() is not defined on this page.");
    }
  };

  /* Leave & WFH / My Documents:
   * If the page defines its own modal (Dashboard.html does), use it.
   * Otherwise fall back to the shared modal defined further below,
   * so the menu works on EVERY page. */
  window.emsOpenLeaveRequests = function (evt) {
    if (evt) evt.preventDefault();
    emsCloseAvatarMenu();
    if (typeof window.openLeaveRequestsModal === "function") window.openLeaveRequestsModal();
    else window.emsOpenList("leave");
  };

  window.emsOpenMyDocuments = function (evt) {
    if (evt) evt.preventDefault();
    emsCloseAvatarMenu();
    if (typeof window.openMyDocumentsModal === "function") window.openMyDocumentsModal();
    else window.emsOpenList("docs");
  };

  /* Close dropdown on outside click / Escape */
  document.addEventListener("click", (e) => {
    const wrap = document.getElementById("emsAvatarWrap");
    if (wrap && !wrap.contains(e.target)) wrap.classList.remove("open");
  });
  document.addEventListener("keydown", (e) => {
    if (e.key === "Escape") window.emsCloseAvatarMenu();
  });

  /* ── Build topbar ────────────────────────────────────────────────
   * Search input: autocomplete off + readonly-until-focus so Chrome
   * doesn't autofill the login email and wipe every list.
   * ─────────────────────────────────────────────────────────────── */
  const topbarEl = document.createElement("header");
  topbarEl.className = "ems-topbar";
  topbarEl.innerHTML = `
    <button class="ems-menu-toggle" onclick="emsToggleSidebar()">
      <i class="bi bi-list"></i>
    </button>
    <div class="ems-topbar-title">${PAGE_TITLES[activePage] || "EMS"}</div>
    <div class="ems-topbar-search">
      <i class="bi bi-search"></i>
      <input type="text" placeholder="Search..." id="emsGlobalSearch"
             name="ems-search-q" autocomplete="off" autocorrect="off"
             autocapitalize="off" spellcheck="false"
             readonly onfocus="this.removeAttribute('readonly')">
    </div>
    <button class="ems-topbar-btn" title="Notifications">
      <i class="bi bi-bell"></i>
      <span class="ems-badge-dot"></span>
    </button>
    <div class="ems-avatar-wrap" id="emsAvatarWrap">
      <div class="ems-avatar-top" id="emsUserAvatarTop" onclick="emsToggleAvatarMenu(event)">A</div>
      <div class="ems-avatar-dropdown" id="emsAvatarDropdown">
        <div class="ems-avatar-dropdown-header">
          <div class="name" id="emsDropdownName">Admin</div>
          <div class="role" id="emsDropdownRole">Administrator</div>
        </div>
        <button type="button" class="ems-avatar-dropdown-item" onclick="emsOpenProfile(event)">
          <i class="bi bi-person-lines-fill"></i> Update Profile
        </button>
        <button type="button" class="ems-avatar-dropdown-item" onclick="emsOpenPassword(event)">
          <i class="bi bi-key"></i> Change Password
        </button>
        <button type="button" class="ems-avatar-dropdown-item" onclick="emsOpenLeaveRequests(event)">
          <i class="bi bi-calendar-check"></i> Leave &amp; WFH
        </button>
        <button type="button" class="ems-avatar-dropdown-item" onclick="emsOpenMyDocuments(event)">
          <i class="bi bi-file-earmark-arrow-up"></i> My Documents
        </button>
        <div class="ems-avatar-dropdown-divider"></div>
        <button type="button" class="ems-avatar-dropdown-item danger" onclick="emsLogout()">
          <i class="bi bi-box-arrow-left"></i> Logout
        </button>
      </div>
    </div>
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

  window.emsFilterByScope = function (items, entityType) {
    const role  = getUserRole();
    const scope = getScopeIds();
    const user  = getUser();

    if (role === 1) return items;

    if (role === 2) {
      return items.filter(i =>
        !scope.company_id || String(i.company_id) === String(scope.company_id)
      );
    }

    if (role === 3) {
      return items.filter(i =>
        !scope.branch_id || String(i.branch_id) === String(scope.branch_id)
      );
    }

    if (role === 4) {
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
    const dn = document.getElementById("emsDropdownName");
    const dr = document.getElementById("emsDropdownRole");
    if (sa) sa.textContent = initials;
    if (ta) ta.textContent = initials;
    if (sn) sn.textContent = name;
    if (sr) sr.textContent = getRoleLabel();
    if (dn) dn.textContent = name;
    if (dr) dr.textContent = getRoleLabel();

    /* Wire topbar search (only react to real typing, ignore autofill) */
    const searchEl = document.getElementById("emsGlobalSearch");
    if (searchEl) {
      searchEl.value = "";
      searchEl.addEventListener("input", () => {
        if (document.activeElement !== searchEl) return;
        if (window.emsOnSearch) window.emsOnSearch(searchEl.value);
      });
    }

    /* ── Shared Update Profile / Change Password modals ── */
    const modalHtml = document.createElement("div");
    modalHtml.innerHTML = `
      <div class="ems-modal-overlay" id="emsProfileModalOverlay">
        <div class="ems-modal-box">
          <h5>Update Profile</h5>
          <div id="emsProfileAlert"></div>
          <div class="ems-modal-field"><label>Email</label><input type="email" id="emsProfileEmail"></div>
          <div class="ems-modal-field"><label>Alternative Mobile</label><input type="text" id="emsProfileAltMobile"></div>
          <div class="ems-modal-field"><label>Bank Name</label><input type="text" id="emsProfileBankName"></div>
          <div class="ems-modal-field"><label>Account Number</label><input type="text" id="emsProfileAccountNumber"></div>
          <div class="ems-modal-field"><label>IFSC Code</label><input type="text" id="emsProfileIfsc"></div>
          <div class="ems-modal-actions">
            <button class="ems-modal-btn cancel" onclick="emsCloseModal('emsProfileModalOverlay')">Cancel</button>
            <button class="ems-modal-btn save" id="emsProfileSaveBtn" onclick="emsSubmitProfile()">Save</button>
          </div>
        </div>
      </div>
      <div class="ems-modal-overlay" id="emsPasswordModalOverlay">
        <div class="ems-modal-box">
          <h5>Change Password</h5>
          <div id="emsPasswordAlert"></div>
          <div class="ems-modal-field"><label>Current Password</label><input type="password" id="emsPwdCurrent"></div>
          <div class="ems-modal-field"><label>New Password</label><input type="password" id="emsPwdNew"></div>
          <div class="ems-modal-field"><label>Confirm New Password</label><input type="password" id="emsPwdConfirm"></div>
          <div class="ems-modal-actions">
            <button class="ems-modal-btn cancel" onclick="emsCloseModal('emsPasswordModalOverlay')">Cancel</button>
            <button class="ems-modal-btn save" id="emsPwdSaveBtn" onclick="emsSubmitPassword()">Update</button>
          </div>
        </div>
      </div>`;
    document.body.appendChild(modalHtml);
  }

  window.emsCloseModal = function (id) {
    document.getElementById(id)?.classList.remove("show");
  };

  window.openProfileModal = async function () {
    const alertEl = document.getElementById("emsProfileAlert");
    if (alertEl) alertEl.innerHTML = "";
    document.getElementById("emsProfileModalOverlay")?.classList.add("show");

    try {
      const res  = await fetch(`${SIDEBAR_API_URL}/my-profile`, {
        headers: { "Accept": "application/json", "Authorization": "Bearer " + localStorage.getItem("token") }
      });
      const data = await res.json();
      if (!data.status) throw new Error(data.message || "Failed to load profile");
      const d = data.data || {};
      document.getElementById("emsProfileEmail").value         = d.email || "";
      document.getElementById("emsProfileAltMobile").value     = d.alternative_mobile || "";
      document.getElementById("emsProfileBankName").value      = d.bank_name || "";
      document.getElementById("emsProfileAccountNumber").value = d.account_number || "";
      document.getElementById("emsProfileIfsc").value          = d.ifsc_code || "";
    } catch (e) {
      if (alertEl) alertEl.innerHTML = `<div class="ems-modal-alert err">${e.message}</div>`;
    }
  };

  window.emsSubmitProfile = async function () {
    const email         = document.getElementById("emsProfileEmail").value.trim();
    const altMobile     = document.getElementById("emsProfileAltMobile").value.trim();
    const bankName      = document.getElementById("emsProfileBankName").value.trim();
    const accountNumber = document.getElementById("emsProfileAccountNumber").value.trim();
    const ifsc          = document.getElementById("emsProfileIfsc").value.trim();
    const alertEl = document.getElementById("emsProfileAlert");
    const btn     = document.getElementById("emsProfileSaveBtn");
    if (!email) { alertEl.innerHTML = `<div class="ems-modal-alert err">Email required.</div>`; return; }

    btn.disabled = true;
    try {
      const res  = await fetch(`${SIDEBAR_API_URL}/my-profile`, {
        method: "PUT",
        headers: {
          "Content-Type": "application/json", "Accept": "application/json",
          "Authorization": "Bearer " + localStorage.getItem("token")
        },
        body: JSON.stringify({
          email, alternative_mobile: altMobile, bank_name: bankName,
          account_number: accountNumber, ifsc_code: ifsc
        })
      });
      const data = await res.json();
      if (!data.status) throw new Error(data.message || "Update failed");

      const user = getUser();
      user.email = email;
      localStorage.setItem("user", JSON.stringify(user));

      window.emsCloseModal("emsProfileModalOverlay");
      if (window.Swal) {
        Swal.fire({ icon: "success", title: "Profile updated", confirmButtonColor: "#1a5dc8" });
      }
    } catch (e) {
      if (window.Swal) {
        Swal.fire({ icon: "error", title: "Failed", text: e.message, confirmButtonColor: "#1a5dc8" });
      } else {
        alertEl.innerHTML = `<div class="ems-modal-alert err">${e.message}</div>`;
      }
    }
    btn.disabled = false;
  };

  window.openPasswordModal = function () {
    document.getElementById("emsPasswordAlert").innerHTML = "";
    document.getElementById("emsPwdCurrent").value = "";
    document.getElementById("emsPwdNew").value = "";
    document.getElementById("emsPwdConfirm").value = "";
    document.getElementById("emsPasswordModalOverlay")?.classList.add("show");
  };

  window.emsSubmitPassword = async function () {
    const current = document.getElementById("emsPwdCurrent").value;
    const next    = document.getElementById("emsPwdNew").value;
    const confirm = document.getElementById("emsPwdConfirm").value;
    const alertEl = document.getElementById("emsPasswordAlert");
    const btn     = document.getElementById("emsPwdSaveBtn");

    if (!current || !next || !confirm) { alertEl.innerHTML = `<div class="ems-modal-alert err">All fields required.</div>`; return; }
    if (next !== confirm) { alertEl.innerHTML = `<div class="ems-modal-alert err">New passwords do not match.</div>`; return; }

    btn.disabled = true;
    try {
      const res  = await fetch(`${SIDEBAR_API_URL}/change-password`, {
        method: "POST",
        headers: {
          "Content-Type": "application/json", "Accept": "application/json",
          "Authorization": "Bearer " + localStorage.getItem("token")
        },
        body: JSON.stringify({ current_password: current, new_password: next, new_password_confirmation: confirm })
      });
      const data = await res.json();
      if (!data.status) throw new Error(data.message || "Password change failed");

      window.emsCloseModal("emsPasswordModalOverlay");
      if (window.Swal) {
        Swal.fire({ icon: "success", title: "Password updated", confirmButtonColor: "#1a5dc8" });
      }
    } catch (e) {
      if (window.Swal) {
        Swal.fire({ icon: "error", title: "Failed", text: e.message, confirmButtonColor: "#1a5dc8" });
      } else {
        alertEl.innerHTML = `<div class="ems-modal-alert err">${e.message}</div>`;
      }
    }
    btn.disabled = false;
  };

  /* ════════════════════════════════════════════════════════════════
   * Shared Leave/WFH + Documents list modals (work on every page,
   * no Bootstrap JS needed). Used only when the page does not define
   * its own openLeaveRequestsModal / openMyDocumentsModal.
   * ════════════════════════════════════════════════════════════════ */
  function emsEsc(s) {
    return String(s ?? "").replace(/[&<>"']/g, c => ({"&":"&amp;","<":"&lt;",">":"&gt;",'"':"&quot;","'":"&#39;"}[c]));
  }

  // Same department-scoping rule Dashboard.html uses (matchesMyDepartment)
  function emsMine(row) {
    if (getUserRole() === 1) return true;
    const u = getUser();
    const dId = u.department_id;
    const d = row.department_id ?? row.employee?.department_id ?? null;
    if (dId != null && d != null) return String(d) === String(dId);
    const nm = (row.department_name || row.department || row.employee?.department_name || "").trim().toLowerCase();
    const mine = (u.department_name || u.company_name || "").trim().toLowerCase();
    return !!mine && nm === mine;
  }

  async function emsApi(path, method, body) {
    const res = await fetch(`${SIDEBAR_API_URL}${path}`, {
      method: method || "GET",
      headers: {
        "Accept": "application/json", "Content-Type": "application/json",
        "Authorization": "Bearer " + localStorage.getItem("token")
      },
      body: body ? JSON.stringify(body) : undefined
    });
    const data = await res.json();
    if (!data.status) throw new Error(data.message || "Request failed");
    return data;
  }

  const EMS_LISTS = {
    leave: {
      ov: "emsLeaveOv", title: "Leave / WFH Requests", icon: "bi-calendar-plus",
      url: "/admin/leave-requests?status=All",
      typeFilter: ["Leave", "WFH"],
      heads: ["Employee", "Type", "Day Type", "From", "To", "Reason", "Status"],
      cells: r => [r.username, r.type, r.day_type || "Full Day", r.from_date, r.to_date, r.reason],
      detail: r => `<b>${emsEsc(r.username)}</b><br>${emsEsc(r.type)} · ${emsEsc(r.day_type || "Full Day")} · ${emsEsc(r.from_date)} to ${emsEsc(r.to_date)}<p style="margin:8px 0 0">${emsEsc(r.reason)}</p>`,
      note: r => r.admin_reason,
      review: (id, decision, reason) => emsApi(`/admin/leave-requests/${id}/review`, "PUT", { decision, reason: reason || undefined }),
    },
    docs: {
      ov: "emsDocsOv", title: "Documents Review", icon: "bi-file-earmark-check",
      url: "/admin/documents?status=All",
      heads: ["Employee", "Type", "File", "Uploaded", "Status"],
      cells: r => [r.employee_name, r.type,
        `<a href="${emsEsc(r.file_url)}" target="_blank" rel="noopener" onclick="event.stopPropagation()">${emsEsc(r.file_name)}</a>`,
        r.uploaded_at],
      rawCol: 2,
      detail: r => `<b>${emsEsc(r.employee_name)}</b><br>${emsEsc(r.type)} · uploaded ${emsEsc(r.uploaded_at)}<p style="margin:8px 0 0"><a href="${emsEsc(r.file_url)}" target="_blank" rel="noopener">${emsEsc(r.file_name)}</a></p>`,
      note: r => r.admin_reason,
      review: (id, decision, reason) => emsApi(`/admin/documents/${id}/review`, "PUT", { status: decision, admin_reason: reason || undefined }),
    },
  };
  const EMS_LS = {}; // per-list state

  window.emsOpenList = function (key) {
    const cfg = EMS_LISTS[key];
    let ov = document.getElementById(cfg.ov);
    if (!ov) {
      ov = document.createElement("div");
      ov.className = "ems-modal-overlay";
      ov.id = cfg.ov;
      ov.innerHTML = `
        <div class="ems-modal-box ems-lm-box">
          <h5><i class="bi ${cfg.icon}"></i> ${cfg.title}</h5>
          <div class="ems-lm-tools">
            <div style="display:flex;gap:8px">
              <select id="${cfg.ov}St" onchange="emsLMFilter('${key}')">
                <option value="All">All statuses</option><option>Pending</option><option>Approved</option><option>Rejected</option>
              </select>
              ${cfg.typeFilter ? `<select id="${cfg.ov}Ty" onchange="emsLMFilter('${key}')"><option value="All">All types</option>${cfg.typeFilter.map(t => `<option>${t}</option>`).join("")}</select>` : ""}
            </div>
            <span id="${cfg.ov}Cnt" style="font-size:12.5px;color:var(--text-muted)"></span>
          </div>
          <div class="ems-lm-body" id="${cfg.ov}Body"></div>
          <div class="ems-modal-actions"><button class="ems-modal-btn cancel" onclick="emsCloseModal('${cfg.ov}')">Close</button></div>
        </div>`;
      document.body.appendChild(ov);
      ov.addEventListener("click", e => { if (e.target === ov) emsCloseModal(cfg.ov); });
    }
    EMS_LS[key] = { rows: [], page: 1, size: 10 };
    document.getElementById(cfg.ov + "St").value = "All";
    const ty = document.getElementById(cfg.ov + "Ty"); if (ty) ty.value = "All";
    ov.classList.add("show");
    emsLMLoad(key);
  };

  async function emsLMLoad(key) {
    const cfg = EMS_LISTS[key], S = EMS_LS[key];
    const body = document.getElementById(cfg.ov + "Body");
    body.innerHTML = `<div style="padding:24px;text-align:center;color:var(--text-muted)">Loading...</div>`;
    try {
      const data = await emsApi(cfg.url);
      S.rows = (data.rows || []).filter(emsMine);
      S.page = 1;
      emsLMRender(key);
    } catch (e) {
      body.innerHTML = `<div class="ems-modal-alert err">${emsEsc(e.message)}</div>`;
    }
  }

  function emsLMRender(key) {
    const cfg = EMS_LISTS[key], S = EMS_LS[key];
    const st = document.getElementById(cfg.ov + "St").value;
    const tyEl = document.getElementById(cfg.ov + "Ty");
    const ty = tyEl ? tyEl.value : "All";
    const rows = S.rows.filter(r => (st === "All" || r.status === st) && (ty === "All" || r.type === ty));
    const pages = Math.max(1, Math.ceil(rows.length / S.size));
    S.page = Math.min(S.page, pages);
    document.getElementById(cfg.ov + "Cnt").textContent = `${rows.length} found`;
    const body = document.getElementById(cfg.ov + "Body");
    if (!rows.length) { body.innerHTML = `<div style="padding:24px;text-align:center;color:var(--text-muted)">No records found.</div>`; return; }
    const slice = rows.slice((S.page - 1) * S.size, S.page * S.size);
    body.innerHTML = `
      <table class="ems-lm-table">
        <thead><tr>${cfg.heads.map(h => `<th>${h}</th>`).join("")}</tr></thead>
        <tbody>${slice.map(r => `
          <tr onclick="emsLMView('${key}', ${r.id})">
            ${cfg.cells(r).map((c, i) => `<td>${i === cfg.rawCol ? c : emsEsc(c)}</td>`).join("")}
            <td><span class="ems-lm-badge ${emsEsc(r.status)}">${emsEsc(r.status)}</span></td>
          </tr>`).join("")}
        </tbody>
      </table>
      <div class="ems-lm-pager">
        <button ${S.page <= 1 ? "disabled" : ""} onclick="emsLMPage('${key}', -1)"><i class="bi bi-chevron-left"></i></button>
        <span>Page ${S.page} of ${pages}</span>
        <button ${S.page >= pages ? "disabled" : ""} onclick="emsLMPage('${key}', 1)"><i class="bi bi-chevron-right"></i></button>
      </div>`;
  }
  window.emsLMRender = emsLMRender;

  window.emsLMFilter = key => { EMS_LS[key].page = 1; emsLMRender(key); };
  window.emsLMPage   = (key, d) => { EMS_LS[key].page += d; emsLMRender(key); };

  window.emsLMView = function (key, id) {
    const cfg = EMS_LISTS[key], S = EMS_LS[key];
    const r = S.rows.find(x => String(x.id) === String(id));
    if (!r) return;
    const canReview = r.status === "Pending" && getUserRole() <= 4;
    document.getElementById(cfg.ov + "Body").innerHTML = `
      <div class="ems-lm-detail">
        ${cfg.detail(r)}
        <p style="margin:10px 0 0"><span class="ems-lm-badge ${emsEsc(r.status)}">${emsEsc(r.status)}</span></p>
        ${cfg.note(r) ? `<p style="margin:8px 0 0;color:var(--text-muted)">Note: ${emsEsc(cfg.note(r))}</p>` : ""}
        <div id="${cfg.ov}Rej" style="display:none;margin-top:12px">
          <label style="font-size:12px;font-weight:700;color:var(--text-muted)">Reason for rejection (required)</label>
          <textarea id="${cfg.ov}RejTxt" rows="3" style="width:100%;border:1.5px solid var(--border);border-radius:9px;padding:8px 10px;font-family:inherit"></textarea>
        </div>
        <div style="margin-top:14px">
          <button class="ems-modal-btn cancel" onclick="emsLMRender('${key}')">&larr; Back</button>
          ${canReview ? `
            <button class="ems-modal-btn ems-lm-reject" onclick="emsLMDecide('${key}', ${r.id}, 'Rejected')">Reject</button>
            <button class="ems-modal-btn ems-lm-approve" onclick="emsLMDecide('${key}', ${r.id}, 'Approved')">Approve</button>` : ""}
        </div>
      </div>`;
  };

  window.emsLMDecide = async function (key, id, decision) {
    const cfg = EMS_LISTS[key];
    const rejWrap = document.getElementById(cfg.ov + "Rej");
    const rejTxt  = document.getElementById(cfg.ov + "RejTxt");
    let reason = "";
    if (decision === "Rejected") {
      if (rejWrap.style.display === "none") { rejWrap.style.display = "block"; rejTxt.focus(); return; }
      reason = rejTxt.value.trim();
      if (!reason) {
        if (window.Swal) Swal.fire({ icon: "error", title: "Reason required", confirmButtonColor: "#1a5dc8" });
        return;
      }
    }
    try {
      await cfg.review(id, decision, reason);
      if (window.Swal) Swal.fire({ icon: "success", title: decision, text: "The employee has been notified.", confirmButtonColor: "#1a5dc8" });
      emsLMLoad(key);
    } catch (e) {
      if (window.Swal) Swal.fire({ icon: "error", title: "Failed", text: e.message, confirmButtonColor: "#1a5dc8" });
    }
  };

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", init);
  } else {
    init();
  }

})();