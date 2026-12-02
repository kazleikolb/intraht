# Build-Werkzeuge (nur lokal)

Das CSS (`assets/css/*.css`), die Schriften (`assets/fonts`) und `assets/js/vendor/Sortable.min.js` werden
**gebaut und committet**, damit IONOS kein Node braucht. Nach Änderungen an HTML/JS-Klassen neu bauen:

```bash
cd tools
npm install
npm run build
```

Tailwind-Konfiguration je Seite: `tools/configs/<seite>.js`. Handgeschriebene Ergänzungen (mobil, Navigation): `assets/css/app.css`.

**Wichtig:** `npm run build` schreibt außerdem eine Versionsnummer (`?v=…`) an die CSS/JS-Links in den HTML-Dateien.
Nach **jeder** Änderung an `assets/css/*.css` oder `assets/js/*.js` neu bauen und die HTML-Dateien mit committen,
sonst laden Smartphones ggf. die alte Datei.
