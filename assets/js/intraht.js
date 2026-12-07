/* =========================================================
   IntraHT – gemeinsame Client-Schicht
   API-Zugriff, Anmeldepflicht, Personenverzeichnis, TaskStore, WeeklyStore.
   Die Stores halten einen Cache; Lesen ist synchron, Schreiben async.
========================================================= */
(function (global) {
  "use strict";

  const LOGIN_PAGE = "index.html";

  /* ---------- API ---------- */
  async function request(method, url, body) {
    let res;
    try {
      res = await fetch(url, {
        method,
        headers: { "Accept": "application/json", ...(body ? { "Content-Type": "application/json" } : {}) },
        body: body ? JSON.stringify(body) : undefined,
        credentials: "same-origin"
      });
    } catch {
      throw new Error("Keine Verbindung zum Server.");
    }
    if (res.status === 401 && !url.includes("login.php")) {
      window.location.href = LOGIN_PAGE;
      throw new Error("Nicht angemeldet");
    }
    let data = null;
    try { data = await res.json(); } catch { /* leer */ }
    if (!res.ok || !data || data.success === false) {
      throw new Error((data && data.message) || "Anfrage fehlgeschlagen (" + res.status + ")");
    }
    return data;
  }
  const Api = {
    get: (u) => request("GET", u),
    post: (u, b) => request("POST", u, b || {}),
    put: (u, b) => request("PUT", u, b || {}),
    del: (u) => request("DELETE", u)
  };

  /* ---------- Hilfen ---------- */
  function initialsOf(name) {
    const parts = String(name || "").split(/[ .@_-]+/).filter(Boolean);
    return parts.slice(0, 2).map(p => p[0].toUpperCase()).join("") || "–";
  }

  /** Lokales Datum als YYYY-MM-DD (toISOString würde in MEZ/MESZ einen Tag zurückspringen). */
  function localDateKey(d) {
    const p = (n) => String(n).padStart(2, "0");
    return d.getFullYear() + "-" + p(d.getMonth() + 1) + "-" + p(d.getDate());
  }
  function mondayOf(date) {
    const d = new Date(date);
    d.setDate(d.getDate() + (d.getDay() === 0 ? -6 : 1 - d.getDay()));
    d.setHours(0, 0, 0, 0);
    return d;
  }
  function currentWeekKey() { return localDateKey(mondayOf(new Date())); }
  /** MySQL-Zeitstempel ("YYYY-MM-DD HH:MM:SS") browserübergreifend parsbar machen. */
  function parseTs(ts) { return ts ? String(ts).replace(" ", "T") : ts; }

  /* ---------- Anmeldung ---------- */
  const Session = { user: null };

  /** Liefert den angemeldeten Nutzer oder leitet zum Login um (kein Fake-Nutzer). */
  async function requireAuth() {
    try {
      const r = await Api.get("api/me.php");
      Session.user = r.user;
      addTeamNav(r.user);
      return r.user;
    } catch (e) {
      window.location.href = LOGIN_PAGE;
      return new Promise(() => {}); // Seite wird verlassen
    }
  }

  async function logout() {
    try { await Api.post("api/logout.php"); } finally { window.location.href = LOGIN_PAGE; }
  }

  /* ---------- Personenverzeichnis ---------- */
  const Directory = {
    users: [],
    async load() {
      try { this.users = (await Api.get("api/users.php")).users; } catch { this.users = []; }
      return this.users;
    },
    byId(id) { return this.users.find(u => String(u.id) === String(id)) || null; },
    initials(id) { const u = this.byId(id); return u ? initialsOf(u.name) : ""; },
    /** Kürzel oder Namensteil -> Nutzer (oder null). */
    find(text) {
      const q = String(text || "").trim().toLowerCase();
      if (!q) return null;
      return this.users.find(u => initialsOf(u.name).toLowerCase() === q)
        || this.users.find(u => u.name.toLowerCase().includes(q)) || null;
    },
    fillSelect(select, emptyLabel, selectedId) {
      if (!select) return;
      select.innerHTML = "";
      if (emptyLabel !== null && emptyLabel !== undefined) {
        select.insertAdjacentHTML("beforeend", `<option value="">${emptyLabel}</option>`);
      }
      this.users.forEach(u => {
        const o = document.createElement("option");
        o.value = u.id;
        o.textContent = u.name;
        if (String(u.id) === String(selectedId)) o.selected = true;
        select.appendChild(o);
      });
    }
  };

  /* ---------- Tasks ---------- */
  function normalizeTask(r) {
    return {
      id: String(r.id),
      title: r.title,
      status: r.status,
      priority: r.priority,
      due_date: r.due_date || "",
      owner_id: r.owner_id ? String(r.owner_id) : "",
      assignee: r.owner_name ? initialsOf(r.owner_name) : "",
      assignee_name: r.owner_name || "",
      source: r.source || "manual",
      weekly_week: r.weekly_week || null,
      created_at: r.created_at || null,
      is_overdue: !!r.is_overdue
    };
  }

  const ACTION_LABELS = { created: "Erstellt", updated: "Aktualisiert", deleted: "Gelöscht", status_changed: "Status geändert" };

  const TaskStore = {
    cache: [],
    kpis: { open: 0, blocked: 0, review: 0, overdue: 0 },
    activity: [],

    async load() {
      const [t, a] = await Promise.all([
        Api.get("api/tasks.php?limit=200"),
        Api.get("api/tasks.php?activity=1").catch(() => ({ activity: [] }))
      ]);
      this.cache = t.tasks.map(normalizeTask);
      this.kpis = t.kpis;
      this.activity = (a.activity || []).map(e => ({
        action: ACTION_LABELS[e.action] || e.action,
        taskTitle: e.title || "",
        at: parseTs(e.created_at)
      }));
    },

    getAll() { return this.cache; },
    getActivity() { return this.activity; },

    filter({ scope, status, priority, search }) {
      const me = Session.user ? String(Session.user.id) : "";
      let tasks = this.cache;
      if (scope === "mine") tasks = tasks.filter(t => !t.owner_id || t.owner_id === me);
      if (status) tasks = tasks.filter(t => t.status === status);
      if (priority) tasks = tasks.filter(t => t.priority === priority);
      if (search) {
        const q = search.toLowerCase();
        tasks = tasks.filter(t => t.title.toLowerCase().includes(q));
      }
      return tasks;
    },

    async _run(fn) {
      try { await fn(); return true; }
      catch (e) { alert(e.message); return false; }
      finally { try { await this.load(); } catch { /* Anzeige bleibt */ } }
    },

    create(data) {
      return this._run(() => Api.post("api/tasks.php", {
        title: data.title,
        priority: data.priority || "medium",
        owner_id: data.assignee ? Number(data.assignee) : null,
        due_date: data.due_date || null,
        source: data.source || "manual",
        weekly_week: data.weekly_week || undefined
      }));
    },

    update(id, changes) {
      return this._run(() => Api.put("api/tasks.php?id=" + encodeURIComponent(id), changes));
    },

    remove(id) {
      return this._run(() => Api.del("api/tasks.php?id=" + encodeURIComponent(id)));
    }
  };

  /* ---------- Weeklies ---------- */
  const emptyWeek = (week) => ({ week, weekly: null, agenda: [], decisions: [], comments: [], participants: [] });

  const WeeklyStore = {
    cache: {},
    async load(week) {
      const r = await Api.get("api/weeklies.php?week=" + week);
      this.cache[week] = r;
      return r;
    },
    getWeek(week) { return this.cache[week] || emptyWeek(week); },
    isLocked(week) {
      const w = this.getWeek(week).weekly;
      return !!w && (w.status === "completed" || w.status === "locked");
    },
    async _run(fn, week) {
      try { this.cache[week] = await fn(); return true; }
      catch (e) { alert(e.message); try { await this.load(week); } catch { /* ignore */ } return false; }
    },
    add(week, type, payload) {
      return this._run(() => Api.post("api/weeklies.php", { week, type, ...payload }), week);
    },
    remove(week, type, id) {
      return this._run(() => Api.del(`api/weeklies.php?week=${week}&type=${type}&id=${encodeURIComponent(id)}`), week);
    },
    complete(week) { return this.add(week, "complete", {}); }
  };


  /* ---------- Mobile Navigation + PWA ---------- */
  const NAV = [
    { href: "dashboard.html", icon: "dashboard_customize", label: "Dashboard" },
    { href: "weeklies.html", icon: "event_upcoming", label: "Weeklies" },
    { href: "tasks.html", icon: "assignment_turned_in", label: "Aufgaben" },
    { href: "dokumente.html", icon: "folder_open", label: "Dokumente" }
  ];

  function mountBottomNav() {
    if (!document.querySelector("aside.fixed") || document.querySelector(".ih-bottom-nav")) return;
    const page = (location.pathname.split("/").pop() || "index.html").replace(/^dokument\.html$/, "dokumente.html").replace(/^ablage-verwalten\.html$/, "dokumente.html");
    const nav = document.createElement("nav");
    nav.className = "ih-bottom-nav";
    nav.setAttribute("aria-label", "Hauptnavigation");
    nav.innerHTML = NAV.map(n =>
      `<a href="${n.href}" class="${n.href === page ? "active" : ""}"${n.href === page ? ' aria-current="page"' : ""}>` +
      `<span class="material-symbols-outlined">${n.icon}</span>${n.label}</a>`).join("");
    document.body.appendChild(nav);
  }

  /** „Team“-Verwaltung nur für Geschäftsführung/Admins in Sidebar und mobiler Navigation anzeigen. */
  function addTeamNav(user) {
    if (!["superadmin", "executive", "admin"].includes(user.role)) return;
    const page = location.pathname.split("/").pop();
    const side = document.querySelector("aside.fixed nav");
    if (side && !side.querySelector('a[href="team.html"]')) {
      side.insertAdjacentHTML("beforeend",
        `<a class="flex items-center gap-3 px-3 py-2 text-zinc-500 hover:text-zinc-900 hover:bg-zinc-50 rounded" href="team.html">` +
        `<span class="material-symbols-outlined text-[18px]">groups</span> Team</a>`);
    }
    const bottom = document.querySelector(".ih-bottom-nav");
    if (bottom && !bottom.querySelector('a[href="team.html"]')) {
      bottom.insertAdjacentHTML("beforeend",
        `<a href="team.html" class="${page === "team.html" ? "active" : ""}"><span class="material-symbols-outlined">groups</span>Team</a>`);
    }
  }

  function registerServiceWorker() {
    const secure = location.protocol === "https:" || location.hostname === "localhost" || location.hostname === "127.0.0.1";
    if ("serviceWorker" in navigator && secure) {
      navigator.serviceWorker.register("sw.js").catch(() => { /* optional */ });
    }
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", mountBottomNav);
  } else {
    mountBottomNav();
  }
  window.addEventListener("load", registerServiceWorker);

  /* ---------- Export ---------- */
  global.Intraht = { Api, Session, Directory, TaskStore, WeeklyStore, requireAuth, logout, initialsOf, localDateKey, mondayOf, currentWeekKey, parseTs };
  global.TaskStore = TaskStore;
  global.WeeklyStore = WeeklyStore;
  global.Directory = Directory;
})(window);
