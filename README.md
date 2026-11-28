# Peckal - Beleuchtungsrechner

Beleuchtungsrechner der Peckal Agency (Flos Österreich): Lichtberechnung nach EN 12464-1 und
Wohnraum-Empfehlungen, Flos-Katalog, automatischer Abruf der Flos-LDT-Dateien, 2D/3D, PDF-Bericht.

**Online:** https://www.peckal.at/beleuchtungsrechner/

## Wie die Aktualisierung funktioniert
- `beleuchtungsrechner.html` ist das fertige Programm.
- Das WordPress-Plugin auf peckal.at prüft stündlich diese Datei und übernimmt neue Versionen automatisch
  (sofort: WordPress → Werkzeuge → Beleuchtungsrechner → „Jetzt von GitHub aktualisieren“).
- Die vorherige Version bleibt auf dem Server als Sicherung erhalten.

## Inhalt
- `beleuchtungsrechner.html` – fertiges Programm (wird live geschaltet)
- `src/` – Quelle: `index.html`, Flos-Katalog `catalog.txt`, `build.py`, Logo
- `plugin/peckal-lichtrechner/` – WordPress-Plugin (Bereitstellung, GitHub-Abgleich, Flos-LDT-Abruf)
