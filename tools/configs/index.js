// Tailwind-Konfiguration für index.html (früher inline im HTML)
module.exports = {
      darkMode: "class",
      theme: {
        extend: {
          colors: {
            "surface-variant": "#e5e2e1",
            "outline-variant": "#c4c7c7",
            "on-surface": "#1c1b1b",
            "surface-bright": "#fdf8f8",
            "surface-container": "#f1edec",
            "surface-container-low": "#f7f3f2",
            "secondary": "#5d5f5f",
            "primary": "#000000",
            "background": "#fdf8f8",
            "on-background": "#1c1b1b",
            "outline": "#747878",
            "accent-orange": "#FF6A00",
            "error": "#ba1a1a"
          },
          borderRadius: {
            DEFAULT: "0.125rem",
            lg: "0.25rem",
            xl: "0.5rem",
            full: "0.75rem"
          },
          spacing: {
            gutter: "16px",
            "section-margin": "32px"
          },
          fontFamily: {
            sans: ["Inter", "sans-serif"]
          }
        }
      }
    };
