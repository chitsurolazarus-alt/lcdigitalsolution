/* ==========================================================
   analytics.js — "Site Analytics" page + monthly client PDF report.
   All numbers come from one database function, analytics_summary(), so the browser only ever
   receives totals — never raw visitor rows. South African time (no daylight saving, always +02:00).
   Exposes pure helpers (rangeFor, drawAnalytics, buildReportPDF) so they can be tested with sample data.
   ========================================================== */
(function () {
  const SA = "+02:00";
  const MONTHS = ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"];
  const FULL = ["January", "February", "March", "April", "May", "June", "July", "August", "September", "October", "November", "December"];
  const saToday = () => new Date(Date.now() + 2 * 3600 * 1000).toISOString().slice(0, 10);
  const addDays = (iso, n) => new Date(Date.parse(iso + "T12:00:00Z") + n * 86400000).toISOString().slice(0, 10);
  const addMonths = (ym, n) => new Date(Date.UTC(+ym.slice(0, 4), +ym.slice(5, 7) - 1 + n, 1)).toISOString().slice(0, 7);
  const at = (iso) => iso + "T00:00:00" + SA;
  const esc2 = (s) => String(s ?? "").replace(/[&<>"']/g, (m) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[m]));
  const int = (n) => (Number(n) || 0).toLocaleString("en-ZA").replace(/ /g, " ");

  const SOURCE_LABEL = { whatsapp: "WhatsApp", call: "Phone calls", quote: "Quote requests", email: "Emails", book: "Bookings" };
  const AN = { sites: [], siteId: null, range: "30d", data: null, prev: null, loading: false };

  /* ---------- date ranges ---------- */
  /* Returns {from,to,bucket, pfrom,pto} (to exclusive, ISO strings) for 7d / 30d / 12m, plus the previous period of equal length. */
  function rangeFor(r, todayIso) {
    const t = todayIso || saToday(), tomorrow = addDays(t, 1);
    if (r === "12m") {
      const start = addMonths(t.slice(0, 7), -11) + "-01";
      return { from: at(start), to: at(tomorrow), pfrom: at(addMonths(t.slice(0, 7), -23) + "-01"), pto: at(start), bucket: "month", label: "Last 12 months" };
    }
    const n = r === "7d" ? 7 : 30, start = addDays(tomorrow, -n);
    return { from: at(start), to: at(tomorrow), pfrom: at(addDays(start, -n)), pto: at(start), bucket: "day", label: `Last ${n} days` };
  }
  function monthRange(ym) {
    return { from: at(ym + "-01"), to: at(addMonths(ym, 1) + "-01"), pfrom: at(addMonths(ym, -1) + "-01"), pto: at(ym + "-01"), bucket: "day", label: `${FULL[+ym.slice(5, 7) - 1]} ${ym.slice(0, 4)}` };
  }

  /* ---------- data ---------- */
  async function fetchSummary(site, from, to, bucket) {
    const { data, error } = await supabase.rpc("analytics_summary", { p_site: site, p_from: from, p_to: to, p_bucket: bucket });
    if (error) throw error;
    return data;
  }

  /* ---------- drawing ---------- */
  const tickLabel = (iso, bucket) => {
    const m = +iso.slice(5, 7) - 1, d = +iso.slice(8, 10);
    return bucket === "month" ? MONTHS[m] + " " + iso.slice(2, 4) : d + " " + MONTHS[m];
  };
  const el = (id) => document.getElementById(id);
  const cardHTML = (label, cur, prev, extra) => `<div class="kpi-card"><div class="kpi-num">${int(cur)}</div><div class="kpi-label">${label}</div><div class="kpi-delta-row">${deltaHTML(cur, prev, { label: "vs previous period" })}</div>${extra || ""}</div>`;

  function drawAnalytics(d, prev, bucket, ids) {
    ids = Object.assign({ cards: "anCards", visits: "anVisits", sources: "anSources", devices: "anDevices", clicks: "anClicks", pages: "anPages", countries: "anCountries" }, ids || {});
    const tt = d.totals || {}, pt = (prev && prev.totals) || {};
    const cards = el(ids.cards);
    if (cards) cards.innerHTML =
      cardHTML("Page views", tt.views, pt.views) + cardHTML("Unique visitors", tt.visitors, pt.visitors) +
      cardHTML("Enquiry clicks", tt.clicks, pt.clicks) +
      `<div class="kpi-card"><div class="kpi-num">${tt.visitors ? (tt.views / tt.visitors).toFixed(1) : "0"}</div><div class="kpi-label">Pages per visitor</div><div class="kpi-delta-row">${deltaHTML(tt.visitors ? tt.views / tt.visitors : 0, pt.visitors ? pt.views / pt.visitors : 0, { label: "vs previous period" })}</div></div>`;

    const series = d.series || [];
    const labels = series.map((s) => tickLabel(s.t, bucket));
    const noTraffic = !(tt.views > 0);
    lcEmpty(ids.visits, noTraffic, "No visits recorded in this period yet");
    lcChart(ids.visits, (t) => ({
      type: "line",
      data: { labels, datasets: [
        { label: "Page views", data: series.map((s) => s.views), borderColor: t.primary2, borderWidth: 2.5, tension: 0.35, fill: true, pointRadius: series.length > 40 ? 0 : 3, pointHoverRadius: 5, pointBackgroundColor: t.primary2, backgroundColor: (c) => lcGradient(c.chart.ctx, c.chart.chartArea, t.primary2) },
        { label: "Unique visitors", data: series.map((s) => s.visitors), borderColor: t.cyan, borderWidth: 2.5, tension: 0.35, fill: false, pointRadius: series.length > 40 ? 0 : 3, pointHoverRadius: 5, pointBackgroundColor: t.cyan },
      ] },
      options: { interaction: { intersect: false, mode: "index" }, plugins: { legend: { position: "top", align: "end" } },
        scales: { x: { grid: { display: false }, ticks: { maxRotation: 0, autoSkip: true, maxTicksLimit: 8 } }, y: { beginAtZero: true, ticks: { precision: 0, maxTicksLimit: 5 } } } },
    }));

    const srcs = d.sources || [];
    lcEmpty(ids.sources, !srcs.length, "No traffic sources yet");
    lcChart(ids.sources, (t) => ({
      type: "bar",
      data: { labels: srcs.map((s) => s.src || "Direct"), datasets: [{ data: srcs.map((s) => s.views), borderRadius: 6, borderSkipped: false, maxBarThickness: 20, backgroundColor: srcs.map((_, i) => lcPalette(t)[i % 7]) }] },
      options: { indexAxis: "y", plugins: { legend: { display: false }, tooltip: { callbacks: { label: (c) => " " + int(c.parsed.x) + " visits" } } }, scales: { x: { beginAtZero: true, ticks: { precision: 0, maxTicksLimit: 5 } }, y: { grid: { display: false } } } },
    }));

    const dev = d.devices || [], DEVNAME = { mobile: "Mobile", desktop: "Desktop", tablet: "Tablet" };
    lcEmpty(ids.devices, !dev.length, "No device data yet");
    lcChart(ids.devices, (t) => ({
      type: "doughnut",
      data: { labels: dev.map((x) => DEVNAME[x.device] || x.device), datasets: [{ data: dev.map((x) => x.views), backgroundColor: dev.map((x) => ({ mobile: t.cyan, desktop: t.primary2, tablet: t.violet }[x.device] || t.neutral)), borderColor: t.surface, borderWidth: 3, hoverOffset: 6 }] },
      options: { cutout: "66%", plugins: { legend: { position: "bottom" }, tooltip: { callbacks: { label: (c) => { const tot = c.dataset.data.reduce((a, b) => a + b, 0); return ` ${c.label}: ${int(c.parsed)} (${Math.round((c.parsed / tot) * 100)}%)`; } } } } },
    }));

    const clk = d.clicks || [];
    lcEmpty(ids.clicks, !clk.length, "No clicks tracked yet");
    lcChart(ids.clicks, (t) => ({
      type: "bar",
      data: { labels: clk.map((c) => SOURCE_LABEL[c.type] || c.type), datasets: [{ data: clk.map((c) => c.n), borderRadius: 6, borderSkipped: false, maxBarThickness: 36, backgroundColor: clk.map((c) => ({ whatsapp: t.good, call: t.primary2, quote: t.amber, email: t.violet, book: t.cyan }[c.type] || t.neutral)) }] },
      options: { plugins: { legend: { display: false }, tooltip: { callbacks: { label: (c) => " " + int(c.parsed.y) + " clicks" } } }, scales: { x: { grid: { display: false } }, y: { beginAtZero: true, ticks: { precision: 0, maxTicksLimit: 5 } } } },
    }));

    // top pages: a table with inline bars reads better than a chart
    const pg = el(ids.pages);
    if (pg) {
      const rows = d.pages || [], max = Math.max(1, ...rows.map((r) => r.views));
      pg.innerHTML = rows.length ? rows.map((r) => `<div class="pg-row"><div class="pg-path" title="${esc2(r.path)}">${esc2(r.path)}</div><div class="pg-bar"><i style="width:${Math.max(3, (r.views / max) * 100)}%"></i></div><div class="pg-n">${int(r.views)}</div></div>`).join("")
        : `<p class="up-none">No page views in this period yet.</p>`;
    }
    const co = el(ids.countries);
    if (co) {
      const rows = d.countries || [];
      let nm = (c) => c;
      try { const dn = new Intl.DisplayNames(["en"], { type: "region" }); nm = (c) => { try { return dn.of(c) || c; } catch (e) { return c; } }; } catch (e) {}
      co.innerHTML = rows.length ? rows.map((r) => `<div class="pg-row"><div class="pg-path">${esc2(nm(r.country))}</div><div class="pg-n">${int(r.visitors)}</div></div>`).join("") : `<p class="up-none">Country isn’t available on this setup yet.</p>`;
    }
  }

  /* ---------- page logic ---------- */
  async function load() {
    if (!AN.siteId || AN.loading) return;
    AN.loading = true;
    const note = el("anNote");
    try {
      const r = rangeFor(AN.range);
      const [d, p] = await Promise.all([fetchSummary(AN.siteId, r.from, r.to, r.bucket), fetchSummary(AN.siteId, r.pfrom, r.pto, "month")]);
      AN.data = d; AN.prev = p;
      drawAnalytics(d, p, r.bucket);
      note.textContent = "";
    } catch (e) {
      note.innerHTML = `<span class="pill pill-bad">Couldn't load analytics</span> <span class="muted">${esc2(e.message || e)} — has migration 17 been applied?</span>`;
    } finally { AN.loading = false; }
  }

  async function loadSites() {
    const sel = el("anSite");
    if (!sel) return;
    const { data, error } = await supabase.from("sites").select("*").order("created_at");
    if (error) { el("anNote").innerHTML = `<span class="pill pill-bad">Couldn't load sites</span> <span class="muted">${esc2(error.message)}</span>`; return; }
    AN.sites = data || [];
    const keep = AN.siteId;
    sel.innerHTML = AN.sites.map((s) => `<option value="${esc2(s.site_id)}">${esc2(s.name)}</option>`).join("") || `<option value="">No sites yet</option>`;
    AN.siteId = AN.sites.find((s) => s.site_id === keep) ? keep : AN.sites[0]?.site_id || null;
    sel.value = AN.siteId || "";
    const rm = el("anReportMonth"); if (rm && !rm.value) rm.value = addMonths(saToday().slice(0, 7), -1);
    if (!AN.sites.length) { el("anNote").innerHTML = `<span class="muted">Add a website under <strong>Sites</strong> first.</span>`; return; }
    load();
  }
  window.refreshAnalyticsSites = loadSites;

  /* ---------- the monthly PDF report ---------- */
  /* Draws one chart to a PNG using a light, print-friendly palette (never animated). */
  function chartPNG(config, w, h) {
    const c = document.createElement("canvas"); c.width = w * 2; c.height = h * 2; c.style.width = w + "px"; c.style.height = h + "px";
    const prev = Chart.defaults.animation;
    config.options = Object.assign({ responsive: false, animation: false, devicePixelRatio: 1, maintainAspectRatio: false }, config.options);
    const ch = new Chart(c, config);
    const url = c.toDataURL("image/png"); ch.destroy(); Chart.defaults.animation = prev; return url;
  }
  const PR = { blue: "#3b82ff", cyan: "#22d3ee", amber: "#ffb020", violet: "#7c6cff", green: "#10b981", grey: "#94a3b8", ink: "#0c1224", mut: "#5b6478", grid: "rgba(15,23,42,.08)" };
  const axis = (o) => Object.assign({ grid: { color: PR.grid }, border: { display: false }, ticks: { color: PR.mut, font: { size: 22 } } }, o);

  async function buildReportPDF(site, ym, cur, prev, settings) {
    const { jsPDF } = window.jspdf, doc = new jsPDF({ unit: "pt", format: "a4", compress: true });
    const W = doc.internal.pageSize.getWidth(), H = doc.internal.pageSize.getHeight(), M = 40, CW = W - M * 2;
    const BLUE = [27, 117, 188], INK = [12, 18, 36], MUT = [91, 100, 120], LINE = [221, 226, 238];
    const r = monthRange(ym), t = cur.totals || {}, pt = (prev && prev.totals) || {};
    const company = (settings && settings.company_name) || "L.C Digital Solution";

    // ---- header band ----
    doc.setFillColor(...BLUE); doc.rect(0, 0, W, 96, "F");
    try {
      const info = typeof loadImageInfo === "function" ? await loadImageInfo((settings && settings.logo_url) || "assets/lc-global-holdings-logo.jpg") : null;
      if (info && info.dataUrl) { doc.setFillColor(255, 255, 255); doc.roundedRect(M, 22, 66, 52, 6, 6, "F"); const ar = info.w / info.h; let w = 58, h = w / ar; if (h > 44) { h = 44; w = h * ar; } doc.addImage(info.dataUrl, info.format, M + (66 - w) / 2, 22 + (52 - h) / 2, w, h); }
    } catch (e) {}
    doc.setTextColor(255, 255, 255); doc.setFont("helvetica", "bold"); doc.setFontSize(20); doc.text("Website Performance Report", M + 82, 46);
    doc.setFont("helvetica", "normal"); doc.setFontSize(10.5); doc.text(`${site.name}${site.url ? "  ·  " + site.url.replace(/^https?:\/\//, "") : ""}`, M + 82, 64);
    doc.text(r.label, M + 82, 80);
    doc.setFontSize(9); doc.text(company, W - M, 46, { align: "right" }); doc.text("Prepared " + new Date().toLocaleDateString("en-ZA", { day: "numeric", month: "long", year: "numeric" }), W - M, 60, { align: "right" });

    // ---- KPI boxes ----
    let y = 118;
    const kp = [["Page views", t.views, pt.views], ["Unique visitors", t.visitors, pt.visitors], ["Enquiry clicks", t.clicks, pt.clicks]];
    const days = (cur.series || []).length || 1;
    const prevDays = new Date(Date.UTC(+ym.slice(0, 4), +ym.slice(5, 7) - 1, 0)).getUTCDate();
    kp.push(["Views per day", +(t.views / days).toFixed(1), +((pt.views || 0) / prevDays).toFixed(1)]);
    const bw = (CW - 3 * 10) / 4;
    kp.forEach((k, i) => {
      const x = M + i * (bw + 10);
      doc.setDrawColor(...LINE); doc.setFillColor(248, 250, 253); doc.roundedRect(x, y, bw, 70, 8, 8, "FD");
      doc.setTextColor(...MUT); doc.setFont("helvetica", "normal"); doc.setFontSize(8.5); doc.text(k[0].toUpperCase(), x + 12, y + 18);
      doc.setTextColor(...INK); doc.setFont("helvetica", "bold"); doc.setFontSize(22); doc.text(int(k[1]), x + 12, y + 44);
      const dl = deltaText(k[1], k[2]);
      doc.setFontSize(8.5); doc.setFont("helvetica", "bold");
      if (dl.dir > 0) doc.setTextColor(16, 150, 100); else if (dl.dir < 0) doc.setTextColor(220, 60, 60); else doc.setTextColor(...MUT);
      const sign = dl.text === "new" ? "New" : (dl.dir > 0 ? "+" : dl.dir < 0 ? "-" : "") + dl.text;
      doc.text(sign + " vs last month", x + 12, y + 60);
    });
    y += 94;

    const sect = (title) => { doc.setTextColor(...INK); doc.setFont("helvetica", "bold"); doc.setFontSize(12); doc.text(title, M, y); doc.setDrawColor(...BLUE); doc.setLineWidth(1.5); doc.line(M, y + 5, M + 28, y + 5); y += 18; };
    const series = cur.series || [];
    const labels = series.map((s) => tickLabel(s.t, "day"));

    // ---- visits over time ----
    sect("Visits over time");
    const vimg = chartPNG({ type: "line", data: { labels, datasets: [
      { label: "Page views", data: series.map((s) => s.views), borderColor: PR.blue, backgroundColor: "rgba(59,130,255,.14)", fill: true, tension: 0.35, borderWidth: 4, pointRadius: 0 },
      { label: "Unique visitors", data: series.map((s) => s.visitors), borderColor: PR.cyan, tension: 0.35, borderWidth: 4, pointRadius: 0 }] },
      options: { plugins: { legend: { position: "top", align: "end", labels: { color: PR.mut, font: { size: 22 }, usePointStyle: true } } }, scales: { x: axis({ grid: { display: false }, ticks: { color: PR.mut, font: { size: 22 }, maxTicksLimit: 10, maxRotation: 0 } }), y: axis({ beginAtZero: true, ticks: { color: PR.mut, font: { size: 22 }, precision: 0, maxTicksLimit: 5 } }) } } }, 900, 330);
    doc.addImage(vimg, "PNG", M, y, CW, CW * 330 / 900); y += CW * 330 / 900 + 18;

    // ---- sources + devices side by side ----
    sect("Where visitors come from");
    const half = (CW - 14) / 2, hh = half * 0.78;
    const srcs = cur.sources || [], dev = cur.devices || [], DEVNAME = { mobile: "Mobile", desktop: "Desktop", tablet: "Tablet" };
    const simg = chartPNG({ type: "bar", data: { labels: srcs.map((s) => s.src || "Direct"), datasets: [{ data: srcs.map((s) => s.views), borderRadius: 8, backgroundColor: srcs.map((_, i) => [PR.blue, PR.cyan, PR.amber, PR.violet, PR.green, PR.grey, PR.blue, PR.cyan][i % 8]) }] },
      options: { indexAxis: "y", plugins: { legend: { display: false } }, scales: { x: axis({ beginAtZero: true, ticks: { color: PR.mut, font: { size: 30 }, precision: 0, maxTicksLimit: 4 } }), y: axis({ grid: { display: false }, ticks: { color: PR.ink, font: { size: 34 } } }) } } }, 640, 500);
    const dimg = chartPNG({ type: "doughnut", data: { labels: dev.map((x) => DEVNAME[x.device] || x.device), datasets: [{ data: dev.map((x) => x.views), backgroundColor: dev.map((x) => ({ mobile: PR.cyan, desktop: PR.blue, tablet: PR.violet }[x.device] || PR.grey)), borderColor: "#fff", borderWidth: 6 }] },
      options: { cutout: "62%", plugins: { legend: { position: "bottom", labels: { color: PR.ink, font: { size: 36 }, usePointStyle: true, padding: 24 } } } } }, 640, 500);
    doc.setTextColor(...MUT); doc.setFont("helvetica", "normal"); doc.setFontSize(8.5);
    doc.text("Traffic sources (page views)", M, y); doc.text("Mobile vs desktop", M + half + 14, y);
    y += 8;
    if (srcs.length) doc.addImage(simg, "PNG", M, y, half, hh); else { doc.text("No traffic sources recorded yet.", M, y + 20); }
    if (dev.length) doc.addImage(dimg, "PNG", M + half + 14, y, half, hh);
    y += hh + 16;

    // ---- page 2: clicks + top pages ----
    doc.addPage(); y = 50;
    sect("Enquiry clicks");
    const clk = cur.clicks || [];
    if (clk.length) {
      const cimg = chartPNG({ type: "bar", data: { labels: clk.map((c) => SOURCE_LABEL[c.type] || c.type), datasets: [{ data: clk.map((c) => c.n), borderRadius: 8, backgroundColor: clk.map((c) => ({ whatsapp: PR.green, call: PR.blue, quote: PR.amber, email: PR.violet, book: PR.cyan }[c.type] || PR.grey)) }] },
        options: { plugins: { legend: { display: false } }, scales: { x: axis({ grid: { display: false }, ticks: { color: PR.ink, font: { size: 24 } } }), y: axis({ beginAtZero: true, ticks: { color: PR.mut, font: { size: 22 }, precision: 0, maxTicksLimit: 4 } }) } } }, 900, 300);
      doc.addImage(cimg, "PNG", M, y, CW, CW * 300 / 900); y += CW * 300 / 900 + 6;
      doc.setTextColor(...MUT); doc.setFont("helvetica", "normal"); doc.setFontSize(8.5);
      doc.text("Clicks on WhatsApp, call, e-mail, quote and booking buttons and links — people who took the next step.", M, y + 8); y += 26;
    } else { doc.setTextColor(...MUT); doc.setFontSize(10); doc.text("No enquiry clicks were recorded this month.", M, y + 6); y += 30; }

    sect("Most viewed pages");
    const tableOpts = { theme: "grid", styles: { font: "helvetica", fontSize: 9, cellPadding: 6, lineColor: LINE, lineWidth: 0.5, textColor: INK }, headStyles: { fillColor: BLUE, textColor: 255, fontStyle: "bold" }, alternateRowStyles: { fillColor: [248, 250, 253] }, margin: { left: M, right: M } };
    if (doc.autoTable) {
      doc.autoTable(Object.assign({ startY: y, head: [["Page", "Views", "Visitors"]], body: (cur.pages || []).map((p) => [p.path, int(p.views), int(p.visitors)]), columnStyles: { 1: { halign: "right", cellWidth: 70 }, 2: { halign: "right", cellWidth: 70 } } }, tableOpts));
      y = doc.lastAutoTable.finalY + 22;
    }
    const cs = cur.countries || [];
    if (cs.length && doc.autoTable) {
      if (y > H - 200) { doc.addPage(); y = 50; }
      sect("Visitors by country");
      let nm = (c) => c; try { const dn = new Intl.DisplayNames(["en"], { type: "region" }); nm = (c) => dn.of(c) || c; } catch (e) {}
      doc.autoTable(Object.assign({ startY: y, head: [["Country", "Visitors"]], body: cs.map((c) => [nm(c.country), int(c.visitors)]), columnStyles: { 1: { halign: "right", cellWidth: 90 } } }, tableOpts));
    }

    // ---- footer on every page ----
    const n = doc.internal.getNumberOfPages();
    for (let i = 1; i <= n; i++) {
      doc.setPage(i); doc.setDrawColor(...LINE); doc.setLineWidth(0.5); doc.line(M, H - 44, W - M, H - 44);
      doc.setFont("helvetica", "normal"); doc.setFontSize(7.5); doc.setTextColor(...MUT);
      doc.text("Privacy-friendly analytics: no cookies and no personal information are collected (POPIA friendly). Unique visitors are counted per day.", M, H - 32);
      doc.text(`${company}  ·  Page ${i} of ${n}`, W - M, H - 20, { align: "right" });
    }
    return doc;
  }

  async function downloadReport() {
    const btn = el("anReportBtn"), ym = el("anReportMonth")?.value;
    const site = AN.sites.find((s) => s.site_id === AN.siteId);
    if (!site || !/^\d{4}-\d{2}$/.test(ym || "")) { toast("Pick a website and a month first."); return; }
    const old = btn.innerHTML; btn.disabled = true; btn.innerHTML = '<span class="spinner"></span> Building…';
    try {
      const r = monthRange(ym);
      const [cur, prev] = await Promise.all([fetchSummary(site.site_id, r.from, r.to, "day"), fetchSummary(site.site_id, r.pfrom, r.pto, "month")]);
      const settings = typeof getBusinessSettings === "function" ? await getBusinessSettings() : {};
      const doc = await buildReportPDF(site, ym, cur, prev, settings);
      const slug = (site.name || "site").replace(/\(.*?\)/g, "").replace(/[^a-z0-9]+/gi, "-").replace(/^-|-$/g, "");
      await savePdf(doc, `Website-Report_${slug}_${ym}.pdf`);
    } catch (e) { alert("Couldn't build the report: " + (e.message || e)); }
    finally { btn.disabled = false; btn.innerHTML = old; }
  }

  window.LCAnalytics = { rangeFor, monthRange, drawAnalytics, buildReportPDF, AN };

  document.addEventListener("DOMContentLoaded", async () => {
    if (!document.querySelector('[data-tab-panel="analytics"]') || typeof requireAuth !== "function") return;
    const session = await requireAuth(); if (!session) return;
    document.querySelector('[data-tab-target="analytics"]')?.addEventListener("click", () => setTimeout(loadSites, 30));
    el("anSite")?.addEventListener("change", (e) => { AN.siteId = e.target.value; load(); });
    document.querySelectorAll("#anRange button").forEach((b) => b.addEventListener("click", () => {
      AN.range = b.dataset.r; document.querySelectorAll("#anRange button").forEach((x) => x.classList.toggle("active", x === b)); load();
    }));
    el("anRefresh")?.addEventListener("click", load);
    el("anReportBtn")?.addEventListener("click", downloadReport);
  });
})();
