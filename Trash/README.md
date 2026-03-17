# RDS7 CSV Replay (Static Site)

A self-contained, static website to **replay** RDS7 CSV logs in a browser, mirroring the live UI:

- Leaflet map with **dot color by |SMA|/limit** (green → red)  
- **Black ring** around dots when **within ±2.5 mph** of the approach/target speed  
- Chart.js line chart showing **Angle, SMA, ±Limit**  
- Controls: Play / Pause / Stop and **speed** slider  
- **Auto-follow** checkbox like the live viewer

## Files

- `index.html` – page layout and control panel
- `styles.css` – dark theme to match the live app
- `app.js` – CSV parsing, playback loop, Leaflet + Chart.js rendering
- *(optional)* your CSV files (e.g., `Clarkston_Rd_WB_40mph.csv`)

## CSV Format

Matches your logger’s output (first row = header). Required columns:


- The script **auto-detects** the SMA column by the first header starting with `sma_`.
- If `limit_deg` is blank, it will compute a MUTCD-style limit from `approach_speed_mph`:
  - ≤20 mph → 16°, ≤30 mph → 14°, otherwise 12°.

## Hosting on A2

1. Upload the four files (`index.html`, `styles.css`, `app.js`, `README.md`) to your desired web directory.
2. Upload your CSV(s) to the **same directory** (e.g., `Clarkston_Rd_WB_40mph.csv`).
3. Open:
   - `https://yourdomain/path/index.html?csv=Clarkston_Rd_WB_40mph.csv` **or**
   - Load via the **file picker** in the HUD.

> Tip: If the CSV is in a different folder or domain, make sure CORS is allowed, or just keep it adjacent to the HTML.

## Controls

- **Load URL CSV**: pulls the CSV provided via the `?csv=...` query string.
- **File picker**: browse and load
