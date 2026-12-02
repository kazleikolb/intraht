# Build-Werkzeuge (nur lokal)

Das CSS (`assets/css/*.css`), die Schriften (`assets/fonts`) und `assets/js/vendor/Sortable.min.js` werden
**gebaut und committet**, damit IONOS kein Node braucht. Nach Änderungen an HTML/JS-Klassen neu bauen:

```bash
cd tools
npm install
npm run build
```

Tailwind-Konfiguration je Seite: `tools/configs/<seite>.js`. Handgeschriebene Ergänzungen (mobil, Navigation): `assets/css/app.css`.
