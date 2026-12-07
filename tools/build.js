/* Baut das CSS pro Seite (Tailwind) und kopiert Schriften/Sortable nach assets/.
   Aufruf aus dem Repo-Root:  cd tools && npm install && npm run build
   Ergebnis wird committet, damit IONOS kein Node braucht. */
const fs = require("fs");
const path = require("path");
const postcss = require("postcss");
const tailwind = require("tailwindcss");
const forms = require("@tailwindcss/forms");
const containerQueries = require("@tailwindcss/container-queries");

const root = path.resolve(__dirname, "..");
const nm = path.join(__dirname, "node_modules");
// name = Ausgabedatei, config = Tailwind-Konfiguration, content = HTML-Dateien, die gescannt werden
const pages = [
  { name: "auth", config: "index", content: ["index.html", "forgot-password.html", "reset-password.html", "impressum.html", "datenschutz.html"] },
  { name: "dashboard", config: "dashboard", content: ["dashboard.html"] },
  { name: "tasks", config: "tasks", content: ["tasks.html"] },
  { name: "weeklies", config: "weeklies", content: ["weeklies.html"] },
  { name: "team", config: "tasks", content: ["team.html"] },
  { name: "dms", config: "tasks", content: ["dokumente.html", "dokument.html", "ablage-verwalten.html", "assets/js/dms.js"] }
];

function copy(from, to) {
  fs.mkdirSync(path.dirname(to), { recursive: true });
  fs.copyFileSync(from, to);
}

function minify(css) {
  return css.replace(/\/\*[\s\S]*?\*\//g, "").replace(/\s*([{}:;,>])\s*/g, "$1").replace(/;}/g, "}").trim();
}

(async () => {
  for (const page of pages) {
    const cfg = require(path.join(__dirname, "configs", page.config + ".js"));
    const config = {
      ...cfg,
      content: [...page.content.map((f) => path.join(root, f)), path.join(root, "assets/js/intraht.js")],
      plugins: [forms, containerQueries]
    };
    const out = await postcss([tailwind(config)]).process("@tailwind base;@tailwind components;@tailwind utilities;", { from: undefined });
    const file = path.join(root, "assets/css", page.name + ".css");
    fs.writeFileSync(file, minify(out.css));
    console.log(page.name + ".css", (fs.statSync(file).size / 1024).toFixed(1) + " KB");
  }

  // Schriften lokal (DSGVO: keine Anfragen an Google, funktioniert offline)
  const fonts = path.join(root, "assets/fonts");
  copy(path.join(nm, "@fontsource-variable/inter/files/inter-latin-wght-normal.woff2"), path.join(fonts, "inter-latin.woff2"));
  copy(path.join(nm, "@fontsource-variable/inter/files/inter-latin-ext-wght-normal.woff2"), path.join(fonts, "inter-latin-ext.woff2"));
  copy(path.join(nm, "material-symbols/material-symbols-outlined.woff2"), path.join(fonts, "material-symbols-outlined.woff2"));
  fs.writeFileSync(path.join(root, "assets/css/fonts.css"), `/* generiert von tools/build.js */
@font-face{font-family:"Inter";font-style:normal;font-display:swap;font-weight:100 900;src:url(../fonts/inter-latin-ext.woff2) format("woff2");unicode-range:U+0100-02BA,U+02BD-02C5,U+02C7-02CC,U+02CE-02D7,U+02DD-02FF,U+0304,U+0308,U+0329,U+1D00-1DBF,U+1E00-1E9F,U+1EF2-1EFF,U+2020,U+20A0-20AB,U+20AD-20C0,U+2113,U+2C60-2C7F,U+A720-A7FF}
@font-face{font-family:"Inter";font-style:normal;font-display:swap;font-weight:100 900;src:url(../fonts/inter-latin.woff2) format("woff2");unicode-range:U+0000-00FF,U+0131,U+0152-0153,U+02BB-02BC,U+02C6,U+02DA,U+02DC,U+0304,U+0308,U+0329,U+2000-206F,U+20AC,U+2122,U+2191,U+2193,U+2212,U+2215,U+FEFF,U+FFFD}
@font-face{font-family:"Material Symbols Outlined";font-style:normal;font-weight:100 700;font-display:block;src:url(../fonts/material-symbols-outlined.woff2) format("woff2")}
.material-symbols-outlined{font-family:"Material Symbols Outlined";font-weight:normal;font-style:normal;font-size:24px;line-height:1;letter-spacing:normal;text-transform:none;display:inline-block;white-space:nowrap;word-wrap:normal;direction:ltr;-webkit-font-feature-settings:"liga";font-feature-settings:"liga";-webkit-font-smoothing:antialiased}
`);

  copy(path.join(nm, "sortablejs/Sortable.min.js"), path.join(root, "assets/js/vendor/Sortable.min.js"));
  console.log("Schriften und Sortable kopiert.");

  // Cache-Busting: ?v=<Hash> an lokale CSS/JS-Links, damit geänderte Dateien sofort neu geladen werden
  const crypto = require("crypto");
  for (const file of fs.readdirSync(root).filter((f) => f.endsWith(".html"))) {
    const fp = path.join(root, file);
    let html = fs.readFileSync(fp, "utf8");
    html = html.replace(/((?:href|src)=")(assets\/(?:css|js)\/[^"?#]+)(?:\?v=[a-f0-9]+)?(")/g, (m, a, asset, c) => {
      const f = path.join(root, asset);
      if (!fs.existsSync(f)) return m;
      const v = crypto.createHash("md5").update(fs.readFileSync(f)).digest("hex").slice(0, 8);
      return `${a}${asset}?v=${v}${c}`;
    });
    fs.writeFileSync(fp, html);
  }
  console.log("Versionsnummern in HTML-Links gesetzt.");

})().catch((e) => { console.error(e); process.exit(1); });
