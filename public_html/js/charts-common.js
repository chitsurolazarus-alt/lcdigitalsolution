/* ==========================================================
   charts-common.js — one place for every dashboard chart.
   - Brand colours, read live from the CSS so light / dark mode "just works"
   - Subtle animation (switched off for people who prefer reduced motion)
   - lcChart(id, factory): (re)draws a chart; all charts redraw when the theme is toggled
   - deltaHTML(): the little ▲ / ▼ % badges on the number cards
   Needs Chart.js 4 (loaded before this file).
   ========================================================== */

const LC_RM = window.matchMedia && matchMedia("(prefers-reduced-motion: reduce)").matches;

function lcTheme() {
  const cs = getComputedStyle(document.documentElement);
  const v = (n, f) => (cs.getPropertyValue(n) || "").trim() || f;
  const dark = document.documentElement.getAttribute("data-theme") !== "light";
  return {
    dark,
    text: v("--text-hi", dark ? "#f3f5fb" : "#0c1224"),
    muted: v("--text-lo", dark ? "#9aa4c0" : "#5b6478"),
    grid: dark ? "rgba(148,163,209,.14)" : "rgba(15,23,42,.08)",
    surface: v("--bg-surface", dark ? "#0b1020" : "#ffffff"),
    primary: v("--primary", "#0066ff"),
    primary2: v("--primary-2", "#3b82ff"),
    cyan: v("--cyan", "#22d3ee"),
    amber: v("--amber", "#ffb020"),
    warn: v("--amber", "#ffb020"),
    violet: v("--violet", "#7c6cff"),
    good: dark ? "#34d399" : "#10b981",
    bad: dark ? "#f87171" : "#ef4444",
    neutral: dark ? "#64708f" : "#94a3b8",
  };
}
/* categorical palette, in brand order */
const lcPalette = (t) => [t.primary2, t.cyan, t.amber, t.violet, t.good, t.bad, t.neutral];

function lcApplyDefaults() {
  if (!window.Chart || lcApplyDefaults.done) return;
  lcApplyDefaults.done = true;
  const C = Chart.defaults;
  C.font.family = "Archivo, system-ui, sans-serif";
  C.font.size = 12;
  C.maintainAspectRatio = false;
  C.responsive = true;
  C.animation = LC_RM ? false : { duration: 750, easing: "easeOutQuart" };
  C.animations = Object.assign({}, C.animations, { colors: false });   // a gradient can't be blended from a plain colour: it stopped every chart halfway
  C.plugins.legend.labels.usePointStyle = true;
  C.plugins.legend.labels.boxWidth = 8;
  C.plugins.legend.labels.boxHeight = 8;
  C.plugins.tooltip.padding = 10;
  C.plugins.tooltip.cornerRadius = 8;
  C.plugins.tooltip.displayColors = true;
  C.plugins.tooltip.boxPadding = 4;
}

const LC_CHARTS = new Map();   // canvas id -> { chart, factory }

/* Draw (or redraw) a chart. factory(theme) returns a Chart.js config. Returns the chart, or null if the canvas is missing. */
function lcChart(id, factory) {
  const canvas = document.getElementById(id);
  if (!canvas || !window.Chart) return null;
  lcApplyDefaults();
  const old = LC_CHARTS.get(id);
  if (old) old.chart.destroy();
  const t = lcTheme();
  const cfg = factory(t);
  styleScales(cfg.options, t);
  const chart = new Chart(canvas, cfg);
  LC_CHARTS.set(id, { chart, factory });
  return chart;
}
function styleScales(o, t) {
  if (!o) return;
  o.color = t.muted;
  if (o.plugins && o.plugins.legend) { o.plugins.legend.labels = Object.assign({ color: t.muted }, o.plugins.legend.labels); }
  o.plugins = o.plugins || {};
  o.plugins.tooltip = Object.assign({ backgroundColor: t.dark ? "#1b2440" : "#0c1224", titleColor: "#fff", bodyColor: "#e6ebf7", borderColor: t.grid, borderWidth: 1 }, o.plugins.tooltip);
  Object.values(o.scales || {}).forEach((s) => {
    s.grid = Object.assign({ color: t.grid, drawTicks: false }, s.grid);
    s.border = Object.assign({ display: false }, s.border);
    s.ticks = Object.assign({ color: t.muted, padding: 6 }, s.ticks);
  });
}
function lcDestroyAll() { LC_CHARTS.forEach((c) => c.chart.destroy()); LC_CHARTS.clear(); }

/* redraw everything when the user flips light / dark */
new MutationObserver(() => {
  const keep = [...LC_CHARTS.entries()];
  keep.forEach(([id, c]) => { if (document.getElementById(id)) lcChart(id, c.factory); else LC_CHARTS.delete(id); });
}).observe(document.documentElement, { attributes: true, attributeFilter: ["data-theme"] });

/* soft vertical gradient under a line */
function lcGradient(ctx, area, color, a0 = 0.32) {
  if (!area) return color + "33";
  const g = ctx.createLinearGradient(0, area.top, 0, area.bottom);
  g.addColorStop(0, hexA(color, a0)); g.addColorStop(1, hexA(color, 0));
  return g;
}
function hexA(hex, a) {
  const m = /^#?([0-9a-f]{6})$/i.exec(hex.trim());
  if (!m) return hex;
  const n = parseInt(m[1], 16);
  return `rgba(${n >> 16},${(n >> 8) & 255},${n & 255},${a})`;
}

/* axis / tooltip number formats */
const lcRand = (n) => "R " + Math.round(Number(n) || 0).toString().replace(/\B(?=(\d{3})+(?!\d))/g, " ");
const lcRandShort = (n) => { n = Number(n) || 0; return Math.abs(n) >= 1000 ? "R" + +(n / 1000).toFixed(n % 1000 ? 1 : 0) + "k" : "R" + n; };
const lcInt = (n) => (Number(n) || 0).toLocaleString("en-ZA").replace(/ /g, " ");

/* Show / hide a card's "no data" message */
function lcEmpty(id, empty, text) {
  const card = document.getElementById(id)?.closest(".chart-card");
  if (!card) return;
  card.classList.toggle("is-empty", !!empty);
  const msg = card.querySelector(".chart-empty");
  if (msg && text) msg.textContent = text;
}

/* ▲ / ▼ badge. invert=true when "down" is the good direction (e.g. outstanding balance). */
function deltaHTML(cur, prev, opts = {}) {
  cur = Number(cur) || 0; prev = Number(prev) || 0;
  const label = opts.label || "vs last period";
  if (!prev && !cur) return `<span class="kpi-delta flat">— <small>${label}</small></span>`;
  if (!prev) return `<span class="kpi-delta ${opts.invert ? "bad" : "good"}">▲ new <small>${label}</small></span>`;
  const pct = ((cur - prev) / Math.abs(prev)) * 100;
  if (Math.abs(pct) < 0.5) return `<span class="kpi-delta flat">▬ 0% <small>${label}</small></span>`;
  const up = pct > 0, good = opts.invert ? !up : up;
  const txt = Math.abs(pct) < 10 ? Math.abs(pct).toFixed(1) : Math.round(Math.abs(pct));
  return `<span class="kpi-delta ${good ? "good" : "bad"}">${up ? "▲" : "▼"} ${txt}% <small>${label}</small></span>`;
}
/* plain-text version for the PDF report */
function deltaText(cur, prev) {
  cur = Number(cur) || 0; prev = Number(prev) || 0;
  if (!prev && !cur) return { text: "no change", dir: 0 };
  if (!prev) return { text: "new", dir: 1 };
  const pct = ((cur - prev) / Math.abs(prev)) * 100;
  if (Math.abs(pct) < 0.5) return { text: "0%", dir: 0 };
  return { text: `${Math.abs(pct) < 10 ? Math.abs(pct).toFixed(1) : Math.round(Math.abs(pct))}%`, dir: pct > 0 ? 1 : -1 };
}
