<?php
// ------------------------------------------------------------
// RDS7 CSV Replay • Single-file PHP site (upload + visualize)
// ------------------------------------------------------------
error_reporting(E_ALL);
ini_set('display_errors', 1);

$uploadDirFs = __DIR__ . '/uploads';
$uploadDirUrl = 'uploads';
if (!is_dir($uploadDirFs)) { @mkdir($uploadDirFs, 0755, true); }

function safe_name($s) {
  $s = preg_replace('/[^A-Za-z0-9._-]+/', '_', $s);
  if (!preg_match('/\.csv$/i', $s)) $s .= '.csv';
  return $s;
}
function unique_path($dir, $base) {
  $path = $dir . '/' . $base;
  if (!file_exists($path)) return $path;
  $i = 2;
  $dot = strrpos($base, '.'); if ($dot === false) $dot = strlen($base);
  $name = substr($base, 0, $dot);
  $ext  = substr($base, $dot);
  while (true) {
    $cand = $dir . '/' . $name . " ($i)" . $ext;
    if (!file_exists($cand)) return $cand;
    $i++;
  }
}

$err = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['csvfile'])) {
  $f = $_FILES['csvfile'];
  if ($f['error'] === UPLOAD_ERR_OK) {
    $name = safe_name($f['name'] ?: 'rds7.csv');
    $dest = unique_path($uploadDirFs, $name);
    if (move_uploaded_file($f['tmp_name'], $dest)) {
      $url = $uploadDirUrl . '/' . basename($dest);
      header('Location: ' . $_SERVER['PHP_SELF'] . '?file=' . rawurlencode($url));
      exit;
    } else { $err = 'Failed to move uploaded file.'; }
  } else { $err = 'Upload error code: ' . $f['error']; }
}

$fileUrl = isset($_GET['file']) ? $_GET['file'] : null;
if ($fileUrl && !preg_match('#^uploads/[^/]+\.csv$#i', $fileUrl)) { $err = 'Invalid file path.'; $fileUrl = null; }
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>RDS7 CSV Replay</title>
<meta name="viewport" content="width=device-width, initial-scale=1" />
<link rel="icon" href="data:,">
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1"></script>
<script src="https://cdn.jsdelivr.net/npm/papaparse@5.4.1/papaparse.min.js"></script>
<style>
  :root { color-scheme: dark; }
  html, body { height: 100%; margin: 0; background:#0b0b0b; color:#eaeaea; font-family: system-ui,Segoe UI,Roboto,Arial,sans-serif; }
  a { color: #9ad; }
  .wrap { max-width: 980px; margin: 32px auto; padding: 0 16px; }
  .card { background:#121212; border:1px solid #222; border-radius: 14px; padding: 18px; }
  .row { display:flex; gap:16px; align-items:center; }
  .hint { opacity:.85; font-size: 14px; }
  .err { color:#ff6666; margin-top:8px; }
  #map { width: 100%; height: 54vh; border-radius: 14px; border:1px solid #222; }
  #chartWrap { margin-top:12px; background:#101010; border:1px solid #222; border-radius: 14px; padding: 10px; }
  #chart { width: 100%; height: 30vh; }
  .hud { display:flex; flex-wrap:wrap; gap: 10px 14px; align-items:center; margin: 12px 0 10px; }
  .title { font-weight: 700; font-size: 18px; }
  .badge { display:inline-block; padding:4px 8px; border-radius: 999px; background:#1a1a1a; border:1px solid #2a2a2a; font-size: 12px; }
  .controls { display:flex; gap:10px; align-items:center; flex-wrap:wrap; }
  button, select, input[type="range"]{ background:#1c1c1c; color:#eaeaea; border:1px solid #2c2c2c; border-radius: 10px; padding: 6px 10px; }
  button:hover { background:#232323; cursor:pointer; }
  .playbackPanel { display:flex; gap:16px; align-items:stretch; flex-wrap:wrap; margin-top: 12px; }
  .speedometer {
    width: 240px;
    min-height: 170px;
    padding: 14px 14px 10px;
    background:#101010;
    border:1px solid #222;
    border-radius: 14px;
    box-sizing: border-box;
  }
  .speedometerLabel { font-size: 12px; text-transform: uppercase; letter-spacing: .08em; opacity: .72; }
  .speedometerDial {
    position: relative;
    width: 170px;
    height: 90px;
    margin: 14px auto 8px;
    overflow: hidden;
  }
  .speedometerArc {
    position: absolute;
    left: 0;
    top: 0;
    width: 170px;
    height: 170px;
    border-radius: 50%;
    background:
      radial-gradient(circle at center, #101010 0 54%, transparent 55%),
      conic-gradient(from 180deg, #188f3c 0deg, #d1b825 90deg, #c73a2a 180deg);
  }
  .speedometerNeedle {
    position: absolute;
    left: 50%;
    bottom: 0;
    width: 4px;
    height: 72px;
    margin-left: -2px;
    border-radius: 999px;
    background: #f2f2f2;
    transform-origin: 50% calc(100% - 10px);
    transform: rotate(-90deg);
    box-shadow: 0 0 10px rgba(255,255,255,.15);
  }
  .speedometerHub {
    position: absolute;
    left: 50%;
    bottom: 8px;
    width: 18px;
    height: 18px;
    margin-left: -9px;
    border-radius: 50%;
    background:#f2f2f2;
    border: 3px solid #101010;
    box-sizing: border-box;
  }
  .speedometerScale {
    display:flex;
    justify-content: space-between;
    font-size: 12px;
    opacity: .75;
    margin-top: -2px;
  }
  .speedometerValue {
    text-align: center;
    font-weight: 700;
    font-size: 28px;
    line-height: 1;
    margin-top: 2px;
  }
  .speedometerMeta {
    text-align: center;
    font-size: 12px;
    opacity: .8;
    margin-top: 6px;
  }
  .legend { margin-top: 10px; font-size: 13px; }
  .gradbar { width:240px; height: 12px; border-radius: 8px; margin-top: 6px;
             background: linear-gradient(90deg, #00a300 0%, #ffd800 50%, #d60000 100%); box-shadow: inset 0 0 2px rgba(0,0,0,.6); }
  .ticks { display:flex; justify-content: space-between; margin-top:4px; opacity:.9; font-size:12px; max-width:240px; }
</style>
</head>
<body>

<?php if (!$fileUrl) { ?>
  <div class="wrap">
    <h1>RDS7 CSV Replay</h1>
    <div class="card">
      <p>Upload a CSV exported by your RDS7 recorder. Replay shows map breadcrumbs (color by |SMA| vs limit) and a bold black ring when speed is within ±2.5 mph of target.</p>
      <form method="post" enctype="multipart/form-data">
        <div class="row">
          <input type="file" name="csvfile" accept=".csv" required>
          <button type="submit">Upload &amp; Replay</button>
        </div>
        <p class="hint" style="margin-top:8px;">Headers: timestamp_iso, angle_deg, sma_*, road, direction, approach_speed_mph, limit_deg, gps_lat, gps_lon, gps_speed_mph, gps_course_deg.</p>
        <?php if ($err) { echo '<div class="err">'.htmlspecialchars($err).'</div>'; } ?>
      </form>
    </div>
  </div>
<?php } else { ?>
  <div class="wrap">
    <div class="hud">
      <div class="title" id="runTitle">RDS7 Replay</div>
      <span class="badge" id="statsSamples">Samples: --</span>
      <span class="badge" id="statsRate">Rate: -- Hz</span>
      <span class="badge" id="statsDist">Distance: -- mi</span>
      <span class="badge" id="statsExceed">% ≥ limit: --</span>
      <span class="badge" id="maxpos">Max+: --</span>
      <span class="badge" id="maxneg">Max-: --</span>
      <span class="badge" id="last">Last: --</span>
    </div>

    <div id="map"></div>

    <div class="playbackPanel">
      <div class="hud" style="flex:1 1 520px; margin:0;">
        <div class="controls">
          <button id="btnPlay">▶ Play</button>
          <button id="btnPause" disabled>⏸ Pause</button>
          <button id="btnSkip">⏩ Draw All</button>
          <label>Speed
            <select id="speedSel">
              <option value="0.5">0.5×</option>
              <option value="1" selected>1×</option>
              <option value="2">2×</option>
              <option value="5">5×</option>
            </select>
          </label>
          <label style="min-width:260px;">Position
            <input type="range" id="pos" min="0" max="0" value="0" style="width:260px;">
          </label>
          <label><input type="checkbox" id="follow" checked> Auto-follow</label>
        </div>
      </div>
      <div class="speedometer">
        <div class="speedometerLabel">Vehicle Speed</div>
        <div class="speedometerDial" aria-hidden="true">
          <div class="speedometerArc"></div>
          <div class="speedometerNeedle" id="speedNeedle"></div>
          <div class="speedometerHub"></div>
        </div>
        <div class="speedometerScale">
          <span>0</span>
          <span id="speedMid">--</span>
          <span id="speedMax">--</span>
        </div>
        <div class="speedometerValue"><span id="speedValue">--</span> mph</div>
        <div class="speedometerMeta" id="speedMeta">Target -- mph</div>
      </div>
    </div>

    <div class="legend">
      Dot color = |SMA| ÷ limit (green → red).<br>
      ◎ <strong>Black ring</strong> = speed within ±2.5 mph of target speed.
      <div class="gradbar"></div>
      <div class="ticks"><span>0</span><span>0.5</span><span>≥1</span></div>
    </div>

    <div id="chartWrap"><canvas id="chart"></canvas></div>
  </div>

  <script>
  const FILE_URL = <?php echo json_encode($fileUrl, JSON_UNESCAPED_SLASHES); ?>;

  // --- Helpers ---
  function clamp01(x){ return Math.max(0, Math.min(1, x)); }
  function lerp(a,b,t){ return a + (b-a)*t; }
  function ratioToRGB(t){
    t = clamp01(t);
    let r,g,b;
    if (t <= 0.5){ const u = t*2; r = Math.round(lerp(0,255,u)); g = Math.round(lerp(163,216,u)); b = 0; }
    else { const u = (t-0.5)*2; r = Math.round(lerp(255,214,u)); g = Math.round(lerp(216,0,u)); b = 0; }
    return `rgb(${r},${g},${b})`;
  }
  function mutcdBallBankLimit(mph){ if (mph <= 20) return 16; if (mph <= 30) return 14; return 12; }
  function havMiles(lat1, lon1, lat2, lon2){
    const R = 3958.7613, toRad = (d)=>d*Math.PI/180;
    const dlat = toRad(lat2 - lat1), dlon = toRad(lon2 - lon1);
    const a = Math.sin(dlat/2)**2 + Math.cos(toRad(lat1))*Math.cos(toRad(lat2))*Math.sin(dlon/2)**2;
    return 2 * R * Math.asin(Math.sqrt(a));
  }
  // Treat "", null, undefined as NaN (avoids ""→0 via Number())
  function toNum(v){
    if (v === '' || v === null || v === undefined) return NaN;
    const n = (typeof v === 'number') ? v : parseFloat(v);
    return Number.isFinite(n) ? n : NaN;
  }
  // Consider 0,0 invalid for our use (prevents Atlantic jump)
  function validLL(lat, lon){
    return Number.isFinite(lat) && Number.isFinite(lon) && !(Math.abs(lat) < 1e-4 && Math.abs(lon) < 1e-4);
  }

  // --- Map ---
  const map = L.map('map', { preferCanvas:true });
  const osm = L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png',
    { attribution:'© OpenStreetMap', maxZoom: 20 }).addTo(map);
  const imagery = L.tileLayer(
    'https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}',
    { attribution:'Tiles © Esri/Maxar', maxZoom: 19 }
  );
  const labels = L.tileLayer(
    'https://services.arcgisonline.com/ArcGIS/rest/services/Reference/World_Boundaries_and_Places/MapServer/tile/{z}/{y}/{x}',
    { attribution:'Esri', maxZoom: 19 }
  );
  L.control.layers({ 'Satellite (Esri)': imagery, 'OSM': osm }, { 'Labels': labels }).addTo(map);

  const poly = L.polyline([], { weight: 2, opacity: 0.85, color: '#7aa3ff' }).addTo(map);
  const followChk = document.getElementById('follow');

  // --- Chart ---
  const ctx = document.getElementById('chart').getContext('2d');
  const labelsArr=[], angleData=[], smaData=[], plus=[], minus=[];
  const chart = new Chart(ctx, {
    type:'line',
    data:{ labels:labelsArr, datasets:[
      { label:'Angle', data:angleData, borderWidth:1.5, pointRadius:0, tension:0.1 },
      { label:'SMA',   data:smaData,   borderWidth:2.0, pointRadius:0, tension:0.15 },
      { label:'+Limit',data:plus,      borderWidth:1,   pointRadius:0, borderDash:[4,4] },
      { label:'-Limit',data:minus,     borderWidth:1,   pointRadius:0, borderDash:[4,4] },
    ]},
    options:{ animation:false, responsive:true, maintainAspectRatio:false,
      scales:{ y:{ min:-30,max:30, title:{display:true,text:'Angle (deg)'} }, x:{ display:false } },
      plugins:{ legend:{ labels:{ color:'#ddd' } } }
    }
  });
  function pushChart(ts, angle, sma, limit){
    labelsArr.push(ts); angleData.push(angle); smaData.push(sma); plus.push(limit); minus.push(-limit);
    chart.update('none');
  }

  // --- UI elements ---
  const runTitle = document.getElementById('runTitle');
  const sSamples = document.getElementById('statsSamples');
  const sRate    = document.getElementById('statsRate');
  const sDist    = document.getElementById('statsDist');
  const sExceed  = document.getElementById('statsExceed');
  const maxposEl = document.getElementById('maxpos');
  const maxnegEl = document.getElementById('maxneg');
  const lastEl   = document.getElementById('last');

  const btnPlay = document.getElementById('btnPlay');
  const btnPause= document.getElementById('btnPause');
  const btnSkip = document.getElementById('btnSkip');
  const speedSel= document.getElementById('speedSel');
  const pos     = document.getElementById('pos');
  const speedNeedle = document.getElementById('speedNeedle');
  const speedValueEl = document.getElementById('speedValue');
  const speedMetaEl = document.getElementById('speedMeta');
  const speedMidEl = document.getElementById('speedMid');
  const speedMaxEl = document.getElementById('speedMax');

  // --- Load CSV ---
  Papa.parse(FILE_URL, {
    download: true,
    header: true,
    dynamicTyping: true,
    complete: (res) => {
      const rows = res.data.filter(r => r && r.timestamp_iso);
      if (!rows.length){ alert('No rows found in CSV.'); map.setView([42.65,-83.3], 11); return; }

      const headers = res.meta.fields || [];
      const smaKey = headers.find(h => /^sma_/i.test(h)) || 'sma_15';

      const r0 = rows[0];
      const road = (r0.road || 'Unknown Road') + '';
      const direction = (r0.direction || 'NB') + '';
      const targetSpeed = toNum(r0.approach_speed_mph) || 35;
      const limitDeg = toNum(r0.limit_deg); const limitFinal = Number.isFinite(limitDeg) ? limitDeg : mutcdBallBankLimit(targetSpeed);
      runTitle.textContent = `RDS7 Replay • ${road} ${direction} ${Math.round(targetSpeed)} mph (limit ${limitFinal.toFixed(0)}°)`;

      let maxPos = null, minNeg = null, nExc = 0, coords=[], dist=0;
      const pts = rows.map((r,i) => {
        const ts = new Date(r.timestamp_iso);
        const angle = toNum(r.angle_deg);
        const sma   = toNum(r[smaKey]);
        const lat   = toNum(r.gps_lat);
        const lon   = toNum(r.gps_lon);
        const spd   = toNum(r.gps_speed_mph);

        if (Number.isFinite(angle)) {
          if (maxPos===null || angle>maxPos) maxPos = angle;
          if (minNeg===null || angle<minNeg) minNeg = angle;
        }
        const okPrev = validLL(toNum(rows[i-1]?.gps_lat), toNum(rows[i-1]?.gps_lon));
        const ok = validLL(lat, lon);
        if (ok) coords.push([lat,lon]);
        if (i>0 && ok && okPrev) {
          dist += havMiles(rows[i-1].gps_lat, rows[i-1].gps_lon, lat, lon);
        }
        if (Number.isFinite(sma) && Math.abs(sma) >= limitFinal) nExc++;
        return { ts, angle, sma, lat, lon, spd };
      });
      const maxObservedSpeed = pts.reduce((acc, p) => Number.isFinite(p.spd) ? Math.max(acc, p.spd) : acc, 0);
      const gaugeMax = Math.max(20, Math.ceil(Math.max(targetSpeed * 1.4, maxObservedSpeed, 10) / 5) * 5);
      speedMidEl.textContent = `${Math.round(gaugeMax / 2)}`;
      speedMaxEl.textContent = `${gaugeMax}`;

      function updateSpeedometer(spd){
        const hasSpeed = Number.isFinite(spd);
        const displaySpeed = hasSpeed ? Math.max(0, spd) : 0;
        const ratio = clamp01(displaySpeed / gaugeMax);
        const deg = -90 + (ratio * 180);
        speedNeedle.style.transform = `rotate(${deg}deg)`;
        speedValueEl.textContent = hasSpeed ? displaySpeed.toFixed(1) : '--';
        if (!hasSpeed) {
          speedMetaEl.textContent = `Target ${targetSpeed.toFixed(0)} mph`;
          return;
        }
        const delta = displaySpeed - targetSpeed;
        if (Math.abs(delta) <= TOL_MPH) speedMetaEl.textContent = `On target (${targetSpeed.toFixed(0)} mph)`;
        else if (delta > 0) speedMetaEl.textContent = `${delta.toFixed(1)} mph above target`;
        else speedMetaEl.textContent = `${Math.abs(delta).toFixed(1)} mph below target`;
      }

      let durationS = 0;
      if (pts.length >= 2) durationS = (pts[pts.length-1].ts - pts[0].ts) / 1000;
      const rateHz = durationS > 0 ? (pts.length / durationS) : NaN;

      sSamples.textContent = `Samples: ${pts.length}`;
      sRate.textContent    = `Rate: ${Number.isFinite(rateHz)?rateHz.toFixed(2):'--'} Hz`;
      sDist.textContent    = `Distance: ${dist.toFixed(2)} mi`;
      sExceed.textContent  = `% ≥ limit: ${(pts.length? (nExc/pts.length*100):0).toFixed(1)}%`;
      maxposEl.textContent = `Max+: ${Number.isFinite(maxPos)?maxPos.toFixed(2):'--'}`;
      maxnegEl.textContent = `Max-: ${Number.isFinite(minNeg)?minNeg.toFixed(2):'--'}`;

      // Center on first valid GPS (ignores blanks and 0,0)
      let firstLL = null;
      for (const p of pts) { if (validLL(p.lat, p.lon)) { firstLL = [p.lat, p.lon]; break; } }
      if (firstLL) map.setView(firstLL, 17); else map.setView([42.65, -83.3], 11);

      if (coords.length >= 2) {
        const b = L.latLngBounds(coords.map(c=>L.latLng(c[0],c[1])));
        map.fitBounds(b.pad(0.15));
      }

      // Player
      pos.max = Math.max(0, pts.length-1);
      const TOL_MPH = 2.5;
      let i = 0, playing = false, timer = null;

      function drawPoint(p, pushToChart=true) {
        if (validLL(p.lat, p.lon)) {
          const ratio = Math.abs(p.sma) / Math.max(1e-9, limitFinal);
          const color = ratioToRGB(ratio);
          const ll = [p.lat, p.lon];

          L.circleMarker(ll, { radius: 4, color, fillColor: color, fillOpacity: 0.95, weight: 1 }).addTo(map);
          if (Number.isFinite(p.spd) && Math.abs(p.spd - targetSpeed) <= TOL_MPH) {
            L.circleMarker(ll, { radius: 6, color: '#000', weight: 3, fillOpacity: 0 }).addTo(map);
          }
          poly.addLatLng(ll);
          if (followChk.checked) map.panTo(ll, { animate:false });
        }
        const tsLabel = p.ts.toISOString().slice(11,23);
        if (pushToChart) pushChart(tsLabel, Number.isFinite(p.angle)?p.angle:null, Number.isFinite(p.sma)?p.sma:null, limitFinal);
        lastEl.textContent = `Last: ${Number.isFinite(p.sma)?p.sma.toFixed(2):'--'}°`;
        updateSpeedometer(p.spd);
      }

      function step() {
        if (!playing) return;
        const p = pts[i];
        drawPoint(p, true);
        const speed = Number(speedSel.value) || 1;
        if (i < pts.length-1) {
          const dtMs = Math.max(10, pts[i+1].ts - p.ts);
          i++; pos.value = i;
          timer = setTimeout(step, dtMs / speed);
        } else {
          playing = false; btnPlay.disabled = false; btnPause.disabled = true;
        }
      }

      btnPlay.onclick = () => {
        if (playing) return;
        playing = true; btnPlay.disabled = true; btnPause.disabled = false;
        if (labelsArr.length === 0 && i>0) {
          const start = Math.max(0, i-600);
          for (let k=start; k<=i; k++){
            const p = pts[k];
            const tsLabel = p.ts.toISOString().slice(11,23);
            pushChart(tsLabel, Number.isFinite(p.angle)?p.angle:null, Number.isFinite(p.sma)?p.sma:null, limitFinal);
          }
        }
        step();
      };
      btnPause.onclick = () => { playing = false; btnPlay.disabled = false; btnPause.disabled = true; if (timer) { clearTimeout(timer); timer = null; } };
      btnSkip.onclick = () => {
        if (timer) { clearTimeout(timer); timer = null; }
        playing = false; btnPlay.disabled = false; btnPause.disabled = true;
        const stride = Math.ceil(pts.length/1200);
        for (let k=0; k<pts.length; k++){
          const p = pts[k];
          drawPoint(p, (k % stride === 0) || k===pts.length-1);
        }
        pos.value = pts.length-1; i = pts.length-1;
      };
      pos.oninput = (e) => {
        if (timer) { clearTimeout(timer); timer = null; }
        playing = false; btnPlay.disabled = false; btnPause.disabled = true;
        i = Number(e.target.value) || 0;
        poly.setLatLngs([]);
        labelsArr.length = 0; angleData.length = 0; smaData.length = 0; plus.length = 0; minus.length = 0;
        chart.update('none');
        const stride = Math.max(1, Math.floor(i/800));
        for (let k=0; k<=i; k++){
          const p = pts[k];
          drawPoint(p, (k % stride === 0) || k===i);
        }
      };

      if (pts.length) { drawPoint(pts[0]); pos.value = 0; }
    }
  });
  </script>
<?php } ?>
</body>
</html>
