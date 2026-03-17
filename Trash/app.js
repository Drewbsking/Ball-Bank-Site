// --- Helpers -------------------------------------------------
function clamp01(x){ return Math.max(0, Math.min(1, x)); }
function lerp(a,b,t){ return a + (b-a)*t; }
function ratioToRGB(t){
  t = clamp01(t);
  let r,g,b;
  if (t <= 0.5){ const u = t*2; r = Math.round(lerp(0,255,u)); g = Math.round(lerp(163,216,u)); b = 0; }
  else { const u = (t-0.5)*2; r = Math.round(lerp(255,214,u)); g = Math.round(lerp(216,0,u)); b = 0; }
  return `rgb(${r},${g},${b})`;
}

// MUTCD-ish convenience (matches your Python)
function mutcdBallBankLimit(mph){
  if (mph <= 20) return 16.0;
  if (mph <= 30) return 14.0;
  return 12.0;
}

// --- Map setup (imagery w/ OSM fallback) ---------------------
const map = L.map('map', { preferCanvas:true, zoomControl:true }).setView([42.4, -83.3], 15);

const osm = L.tileLayer(
  'https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png',
  { attribution: '© OpenStreetMap contributors', maxZoom: 20 }
);

const imagery = L.tileLayer(
  'https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}',
  { attribution:'Tiles © Esri — Source: Esri, Maxar, Earthstar Geographics', maxZoom:19 }
);
const labels = L.tileLayer(
  'https://services.arcgisonline.com/ArcGIS/rest/services/Reference/World_Boundaries_and_Places/MapServer/tile/{z}/{y}/{x}',
  { attribution: 'Esri', maxZoom: 19 }
);
let baseActive = imagery.addTo(map);
imagery.on('tileerror', () => {
  if (map.hasLayer(imagery)) {
    map.removeLayer(imagery);
    baseActive = osm.addTo(map);
    if (map.hasLayer(labels)) map.removeLayer(labels);
    console.warn('[MAP] Esri imagery blocked/unavailable — fell back to OSM.');
  }
});
L.control.layers({ 'Satellite (Esri)': imagery, 'OSM': osm }, { 'Labels (Esri)': labels }).addTo(map);

const poly = L.polyline([], { weight: 2, opacity: 0.8, color: '#7aa3ff' }).addTo(map);
const followChk = document.getElementById('follow');
const maxposEl = document.getElementById('maxpos');
const maxnegEl = document.getElementById('maxneg');
const lastEl   = document.getElementById('last');
const gpsEl    = document.getElementById('gps');
const statusEl = document.getElementById('status');
const titleEl  = document.getElementById('title');
const limitEl  = document.getElementById('limitDeg');

let firstFix = true;

// --- Chart ---------------------------------------------------
const ctx = document.getElementById('chart').getContext('2d');
const dataLenMax = 600, labelsArr=[], angleData=[], smaData=[], plus=[], minus=[];
const chart = new Chart(ctx, {
  type: 'line',
  data: { labels: labelsArr, datasets:[
    { label:'Angle', data:angleData, borderWidth:1.5, pointRadius:0, tension:0.1 },
    { label:'SMA',   data:smaData,   borderWidth:2.0, pointRadius:0, tension:0.15 },
    { label:'+Limit',data:plus,      borderWidth:1,   pointRadius:0, borderDash:[4,4] },
    { label:'-Limit',data:minus,     borderWidth:1,   pointRadius:0, borderDash:[4,4] },
  ]},
  options:{ animation:false, responsive:true, maintainAspectRatio:false,
    scales:{ y:{ min:-30,max:30, title:{display:true,text:'Angle (deg)'} }, x:{ display:false } },
    plugins:{ legend:{ labels:{ color:'#ddd' } } }
  }
);
function pushChart(ts, angle, sma, limit){
  labelsArr.push(ts); angleData.push(angle); smaData.push(sma); plus.push(limit); minus.push(-limit);
  if (labelsArr.length > dataLenMax){ labelsArr.shift(); angleData.shift(); smaData.shift(); plus.shift(); minus.shift(); }
  chart.update('none');
}

// --- Playback State ------------------------------------------
let rows = [];             // parsed rows
let idx  = 0;              // current index
let timer = null;
let playing = false;
let speed = 1.0;

let meta = {
  road: 'Unknown Road',
  direction: 'NB',
  approach: 35,
  limit: 14,
  smaKey: null
};

// UI controls
const btnPlay  = document.getElementById('play');
const btnPause = document.getElementById('pause');
const btnStop  = document.getElementById('stop');
const rngSpeed = document.getElementById('speed');
const speedVal = document.getElementById('speedVal');
const btnLoadURL = document.getElementById('loadDemo');
const fileInput  = document.getElementById('fileInput');

rngSpeed.addEventListener('input', () => {
  speed = parseFloat(rngSpeed.value);
  speedVal.textContent = `${speed.toFixed(1)}×`;
});

btnLoadURL.addEventListener('click', () => {
  const csvParam = new URLSearchParams(location.search).get('csv');
  if (!csvParam){ statusEl.textContent = 'No ?csv=... param found'; return; }
  loadCSV(csvParam);
});
fileInput.addEventListener('change', (e) => {
  const f = e.target.files?.[0];
  if (!f){ return; }
  loadCSV(f);
});

btnPlay.addEventListener('click', () => start());
btnPause.addEventListener('click', () => pause());
btnStop.addEventListener('click', () => stopPlayback());

function setControls({canPlay, canPause, canStop}){
  btnPlay.disabled  = !canPlay;
  btnPause.disabled = !canPause;
  btnStop.disabled  = !canStop;
}

function resetUI(){
  // chart
  labelsArr.length = angleData.length = smaData.length = plus.length = minus.length = 0;
  chart.update('none');
  // map
  poly.setLatLngs([]);
  firstFix = true;
  // text
  maxposEl.textContent = 'Max+: --';
  maxnegEl.textContent = 'Max-: --';
  lastEl.textContent   = 'Last: --';
  gpsEl.textContent    = 'GPS: waiting…';
}

// --- CSV load & parse ----------------------------------------
function loadCSV(src){
  statusEl.textContent = 'Loading CSV…';
  resetUI();
  rows = []; idx = 0; stopTimer();

  Papa.parse(src, {
    header: true,
    skipEmptyLines: true,
    dynamicTyping: false,
    download: !(src instanceof File), // true if URL; false if File
    complete: (res) => {
      if (res.errors?.length){
        console.error(res.errors);
        statusEl.textContent = 'CSV parse warnings (see console)';
      } else {
        statusEl.textContent = 'CSV loaded';
      }
      rows = res.data;

      // Detect SMA column (first header starting with "sma_")
      const fields = res.meta?.fields || [];
      meta.smaKey = fields.find(k => k && k.toLowerCase().startsWith('sma_')) || 'sma_15';

      // Extract meta from first row (fallbacks mirror your Python)
      const r0 = rows[0] || {};
      meta.road      = r0.road || 'Unknown Road';
      meta.direction = (r0.direction || 'NB').toUpperCase();
      meta.approach  = parseFloat(r0.approach_speed_mph || '35') || 35;
      meta.limit     = parseFloat(r0.limit_deg || '') || mutcdBallBankLimit(meta.approach);

      titleEl.textContent = `RDS7 Replay • ${meta.road} ${meta.direction} ${Math.round(meta.approach)} mph`;
      limitEl.textContent = `${meta.limit.toFixed(1)}°`;

      setControls({canPlay:true, canPause:false, canStop:false});
      statusEl.textContent = `Ready (${rows.length.toLocaleString()} samples)`;
    },
    error: (err) => {
      console.error(err);
      statusEl.textContent = 'CSV load error';
    }
  });
}

// --- Playback loop -------------------------------------------
function start(){
  if (!rows.length){ statusEl.textContent = 'Load a CSV first'; return; }
  if (playing) return;
  playing = true;
  setControls({canPlay:false, canPause:true, canStop:true});
  statusEl.textContent = 'Playing…';
  loop();
}

function pause(){
  if (!playing) return;
  playing = false;
  stopTimer();
  setControls({canPlay:true, canPause:false, canStop:true});
  statusEl.textContent = 'Paused';
}

function stopPlayback(){
  playing = false;
  stopTimer();
  idx = 0;
  resetUI();
  setControls({canPlay:true, canPause:false, canStop:false});
  statusEl.textContent = 'Stopped';
}

function stopTimer(){
  if (timer){ clearTimeout(timer); timer = null; }
}

function loop(){
  if (!playing) return;
  if (idx >= rows.length){
    playing = false;
    setControls({canPlay:true, canPause:false, canStop:false});
    statusEl.textContent = 'Done';
    return;
  }

  const row = rows[idx++];
  const ts = (row.timestamp_iso || '').toString();
  const angle = parseFloat(row.angle_deg || 'NaN');
  const sma   = parseFloat(row[meta.smaKey] || 'NaN');
  const lat   = parseFloat(row.gps_lat || 'NaN');
  const lon   = parseFloat(row.gps_lon || 'NaN');
  const spd   = parseFloat(row.gps_speed_mph || 'NaN');

  // update chart
  const label = ts ? ts.slice(11, 23) : String(idx);
  if (Number.isFinite(angle) || Number.isFinite(sma)){
    pushChart(label, angle, sma, meta.limit);
    lastEl.textContent = Number.isFinite(sma) ? `Last: ${sma.toFixed(2)}°` : 'Last: --';
  }

  // map drawing (just like live)
  if (Number.isFinite(lat) && Number.isFinite(lon)){
    const ll = [lat, lon];
    const limitSafe = Math.max((meta.limit || 0), 1e-9);
    const angleRatio = clamp01(Math.abs(sma) / limitSafe);
    const color = ratioToRGB(angleRatio);

    L.circleMarker(ll, {
      radius: 4, color: color, fillColor: color, fillOpacity: 0.95, weight: 1
    }).addTo(map);

    // Black ring when within ±2.5 mph of approach speed
    const TOL_MPH = 2.5;
    if (Number.isFinite(spd) && Math.abs(spd - meta.approach) <= TOL_MPH){
      L.circleMarker(ll, { radius: 6, color:'#000', weight:3, fillOpacity:0 }).addTo(map);
    }

    poly.addLatLng(ll);
    gpsEl.textContent = "GPS: fix";
    if (firstFix){ firstFix = false; map.setView(ll, 17); }
    else if (followChk.checked){ map.panTo(ll, { animate:false }); }
  } else {
    gpsEl.textContent = "GPS: waiting…";
  }

  // update max/min badges
  // track max pos / min neg using chart arrays (or compute on the fly)
  if (Number.isFinite(angle)){
    const currMax = angleData.reduce((m,v)=>Number.isFinite(v)?Math.max(m,v):m, -Infinity);
    const currMin = angleData.reduce((m,v)=>Number.isFinite(v)?Math.min(m,v):m, +Infinity);
    if (Number.isFinite(currMax)) maxposEl.textContent = `Max+: ${currMax.toFixed(2)}`;
    if (Number.isFinite(currMin)) maxnegEl.textContent = `Max-: ${currMin.toFixed(2)}`;
  }

  // pacing: try to honor original timing if possible, else 50ms/frame
  // If timestamps are ISO and monotonic, compute delta; otherwise default
  let delay = 50; // default ~20 fps feel
  if (idx < rows.length){
    const curr = Date.parse(row.timestamp_iso || '');
    const next = Date.parse(rows[idx].timestamp_iso || '');
    if (!Number.isNaN(curr) && !Number.isNaN(next)){
      const dt = Math.max(0, next - curr);   // ms
      delay = Math.min(1000, Math.max(10, dt)); // clamp for comfort
    }
  }
  delay = delay / speed;

  timer = setTimeout(loop, delay);
}

// --- Auto-load if ?csv= is present ---------------------------
(function autoLoad(){
  const csvParam = new URLSearchParams(location.search).get('csv');
  if (csvParam){ loadCSV(csvParam); }
})();
