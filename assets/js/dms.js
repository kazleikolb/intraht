/* Dokumentenablage: gemeinsame Hilfen für dokumente.html, dokument.html und ablage-verwalten.html */
(function (global) {
  "use strict";

  const esc = (v) => String(v ?? "").replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]));

  const CONF = {
    1: { label: "Intern", cls: "bg-green-50 text-green-700 border border-green-200", hint: "alle Mitarbeiter" },
    2: { label: "Bereich", cls: "bg-zinc-100 text-zinc-700", hint: "Mitglieder des Bereichs" },
    3: { label: "Eingeschränkt", cls: "bg-amber-50 text-amber-700 border border-amber-200", hint: "nur Benannte und Leitung" },
    4: { label: "Streng vertraulich", cls: "bg-red-50 text-red-700 border border-red-200", hint: "nur ausdrücklich Benannte" }
  };
  const LEVELS = { 1: "Ansehen", 2: "Herunterladen", 3: "Bearbeiten", 4: "Verwalten" };
  const DIRECTION = { in: "Eingang", out: "Ausgang", internal: "Intern" };
  const ACTIONS = {
    view: "angesehen", preview: "Vorschau", download: "heruntergeladen", upload: "hochgeladen", upload_version: "neue Version",
    update: "geändert", trash: "in den Papierkorb", restore: "wiederhergestellt", delete_permanent: "endgültig gelöscht",
    acl_set: "Freigabe gesetzt", acl_remove: "Freigabe entzogen", denied: "Zugriff verweigert"
  };

  function pill(text, cls) {
    return `<span class="inline-block text-[10px] font-bold uppercase rounded px-2 py-0.5 ${cls}">${esc(text)}</span>`;
  }
  function confPill(n) { const c = CONF[n] || CONF[2]; return pill(c.label, c.cls); }

  function fmtSize(n) {
    n = Number(n) || 0;
    if (n < 1024) return n + " B";
    if (n < 1048576) return (n / 1024).toFixed(0) + " KB";
    return (n / 1048576).toFixed(1).replace(".", ",") + " MB";
  }
  function fmtDate(s) {
    if (!s) return "—";
    const d = new Date(String(s).slice(0, 10) + "T00:00:00");
    return isNaN(d) ? "—" : d.toLocaleDateString("de-DE", { day: "2-digit", month: "2-digit", year: "numeric" });
  }
  function fmtDateTime(s) {
    if (!s) return "—";
    const d = new Date(Intraht.parseTs(s));
    return isNaN(d) ? "—" : d.toLocaleString("de-DE", { day: "2-digit", month: "2-digit", year: "numeric", hour: "2-digit", minute: "2-digit" });
  }
  function daysUntil(dateStr) {
    if (!dateStr) return null;
    const d = new Date(String(dateStr).slice(0, 10) + "T00:00:00");
    const t = new Date(); t.setHours(0, 0, 0, 0);
    return Math.round((d - t) / 86400000);
  }
  function expiryPill(dateStr) {
    const n = daysUntil(dateStr);
    if (n === null) return "";
    if (n < 0) return pill("abgelaufen", "bg-red-50 text-red-700 border border-red-200");
    if (n <= 30) return pill(`läuft in ${n} T ab`, "bg-orange-50 text-orange-700 border border-orange-200");
    return "";
  }
  function fileIcon(mime) {
    mime = mime || "";
    if (mime === "application/pdf") return "picture_as_pdf";
    if (mime.startsWith("image/")) return "image";
    if (mime === "message/rfc822" || mime.includes("outlook")) return "mail";
    if (mime.includes("sheet") || mime.includes("excel") || mime === "text/csv") return "table_chart";
    if (mime.includes("presentation") || mime.includes("powerpoint")) return "slideshow";
    if (mime.startsWith("text/")) return "article";
    return "description";
  }

  /** Kategorien als <option>-Liste mit Einrückung. */
  function catOptions(cats, selected, opts) {
    opts = opts || {};
    const by = {};
    cats.forEach((c) => { (by[c.parent_id || 0] = by[c.parent_id || 0] || []).push(c); });
    let html = opts.empty === undefined ? '<option value="">Ohne Kategorie</option>' : (opts.empty === null ? "" : `<option value="">${esc(opts.empty)}</option>`);
    (function walk(pid, depth) {
      (by[pid] || []).forEach((c) => {
        html += `<option value="${c.id}" ${String(selected) === String(c.id) ? "selected" : ""}>${"  ".repeat(depth)}${depth ? "› " : ""}${esc(c.name)}${c.department_id ? " (Bereich)" : ""}</option>`;
        walk(c.id, depth + 1);
      });
    })(0, 0);
    return html;
  }
  function catPath(cats, id) {
    const m = {}; cats.forEach((c) => { m[c.id] = c; });
    const out = [];
    for (let c = m[id], g = 0; c && g < 6; c = m[c.parent_id], g++) out.unshift(c.name);
    return out.join(" › ");
  }

  function toast(msg, kind) {
    let box = document.getElementById("ihToast");
    if (!box) {
      box = document.createElement("div");
      box.id = "ihToast";
      box.setAttribute("role", "status");
      box.style.cssText = "position:fixed;left:50%;transform:translateX(-50%);bottom:calc(84px + env(safe-area-inset-bottom));z-index:120;max-width:90vw;padding:10px 16px;border-radius:8px;font:600 13px Inter,system-ui,sans-serif;color:#fff;box-shadow:0 8px 24px rgba(0,0,0,.25);display:none";
      document.body.appendChild(box);
    }
    box.textContent = msg;
    box.style.background = kind === "error" ? "#b42318" : "#18181b";
    box.style.display = "block";
    clearTimeout(box._t);
    box._t = setTimeout(() => { box.style.display = "none"; }, kind === "error" ? 6000 : 3000);
  }

  /** Upload mit Fortschritt (fetch kennt keinen Upload-Fortschritt). */
  function upload(formData, onProgress) {
    return new Promise((resolve) => {
      const x = new XMLHttpRequest();
      x.open("POST", "api/document_upload.php");
      x.withCredentials = true;
      x.setRequestHeader("Accept", "application/json");
      x.upload.onprogress = (e) => { if (e.lengthComputable && onProgress) onProgress(e.loaded / e.total); };
      x.onload = () => {
        if (x.status === 401) { window.location.href = "index.html"; return; }
        let data = null; try { data = JSON.parse(x.responseText); } catch { /* leer */ }
        resolve({ ok: x.status >= 200 && x.status < 300 && data && data.success !== false, status: x.status, data: data || {} });
      };
      x.onerror = () => resolve({ ok: false, status: 0, data: { message: "Keine Verbindung zum Server." } });
      x.send(formData);
    });
  }

  /** Anmeldung, Meta-Daten und Navigation für alle Dokument-Seiten. */
  async function init() {
    const user = await Intraht.requireAuth();
    const el = document.getElementById("userInitials");
    if (el) el.textContent = Intraht.initialsOf(user.name);
    const out = document.getElementById("logoutButton");
    if (out) out.addEventListener("click", () => Intraht.logout());
    const meta = await Intraht.Api.get("api/dms.php");
    return { user, meta };
  }

  function qs() { return Object.fromEntries(new URLSearchParams(location.search)); }

  global.Dms = { esc, CONF, LEVELS, DIRECTION, ACTIONS, pill, confPill, fmtSize, fmtDate, fmtDateTime, daysUntil, expiryPill, fileIcon,
    catOptions, catPath, toast, upload, init, qs };
})(window);
