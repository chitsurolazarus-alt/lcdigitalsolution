/* ==========================================================
   health.js — "Site Health Check" page.
   The scan itself runs on the server (edge function `site-scan`); this file only starts it, then draws the result:
   overall gauge, score-by-area bars, "what to fix", PageSpeed, all checks, visitors, score history, and the PDF report.
   drawHealth(result, ctx) is pure (no network) so it can be tested with sample data.
   ========================================================== */
(function () {
  const WA = "27760950954";
  const SEC = { performance: "Speed", seo: "SEO", security: "Security", reliability: "Reliability", accessibility: "Accessibility & quality" };
  const SEC_ORDER = ["reliability", "security", "seo", "performance", "accessibility"];
  const STEPS = ["Checking the site is online…", "Checking SSL and security headers…", "Reading the SEO basics…", "Checking links and images…", "Running Google PageSpeed (mobile and desktop)…", "Putting your report together…"];
  const H = { result: null, ctx: {}, sites: [], busy: false, hostChosen: null };
  const $ = (id) => document.getElementById(id);
  const e2 = (s) => String(s ?? "").replace(/[&<>"']/g, (m) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[m]));
  const band = (v) => (v >= 80 ? "good" : v >= 50 ? "warn" : "bad");
  const grade = (v) => (v >= 90 ? "Excellent" : v >= 80 ? "Good" : v >= 65 ? "Needs some work" : v >= 50 ? "Poor" : "Critical");
  const when = (s) => new Date(s).toLocaleString("en-ZA", { day: "numeric", month: "short", year: "numeric", hour: "2-digit", minute: "2-digit", timeZone: "Africa/Johannesburg" });
  const ICON = { good: "fa-circle-check", warn: "fa-triangle-exclamation", bad: "fa-circle-xmark" };
  const bare = (h) => String(h || "").toLowerCase().replace(/^www\./, "");

  /* ---------------- drawing ---------------- */
  const centerText = {
    id: "centerText",
    afterDatasetsDraw(chart, _a, o) {
      const arc = chart.getDatasetMeta(0).data[0]; if (!arc) return;
      const { ctx } = chart, t = lcTheme();
      ctx.save(); ctx.textAlign = "center";
      ctx.fillStyle = t.text; ctx.font = `700 ${Math.max(34, arc.outerRadius * 0.62)}px 'Space Grotesk', Inter, sans-serif`; ctx.textBaseline = "alphabetic";
      ctx.fillText(String(o.value), arc.x, arc.y - 6);
      ctx.fillStyle = t.muted; ctx.font = "500 13px Inter, sans-serif"; ctx.fillText("out of 100", arc.x, arc.y + 18);
      ctx.restore();
    },
  };

  function drawHealth(r, ctx = {}) {
    H.result = r; H.ctx = ctx;
    $("hcResult").hidden = false;
    $("hcHost").textContent = r.host;
    $("hcWhen").textContent = "Scanned " + when(r.scannedAt) + " · " + (r.url || "");
    const score = r.overall, b = band(score);
    $("hcGrade").textContent = grade(score);
    lcChart("hcGauge", (t) => ({
      type: "doughnut",
      data: { datasets: [{ data: [score, 100 - score], backgroundColor: [t[b], t.dark ? "rgba(148,163,209,.16)" : "rgba(15,23,42,.08)"], borderWidth: 0, borderRadius: 8 }] },
      options: { rotation: -90, circumference: 180, cutout: "76%", layout: { padding: { top: 6, bottom: 22 } }, plugins: { legend: { display: false }, tooltip: { enabled: false }, centerText: { value: score } } },
      plugins: [centerText],
    }));

    const secs = SEC_ORDER.filter((k) => r.sections && r.sections[k] != null);
    lcChart("hcSections", (t) => ({
      type: "bar",
      data: { labels: secs.map((k) => SEC[k]), datasets: [{ data: secs.map((k) => r.sections[k]), borderRadius: 8, borderSkipped: false, maxBarThickness: 26, backgroundColor: secs.map((k) => t[band(r.sections[k])]) }] },
      options: { indexAxis: "y", plugins: { legend: { display: false }, tooltip: { callbacks: { label: (c) => ` ${c.parsed.x} / 100 — ${grade(c.parsed.x)}` } } },
        scales: { x: { min: 0, max: 100, ticks: { stepSize: 25 } }, y: { grid: { display: false } } } },
    }));

    // notes
    const notes = [];
    if (r.blockedByRobots) notes.push(["warn", "This site's robots.txt asks automated tools to stay away, so page content checks were skipped (we respect that)."]);
    if (r.partial && r.psiErrors && r.psiErrors.length) notes.push(["warn", "Google PageSpeed wasn't available for this scan (" + e2(r.psiErrors[0].replace(/^\w+: /, "").slice(0, 140)) + "). Speed and accessibility scores are left out, so the overall score covers the other areas only."]);
    else if (r.partial) notes.push(["warn", "PageSpeed was skipped, so the overall score covers the other areas only."]);
    if ((r.alerts || []).length) (r.alerts).forEach((a) => notes.push(["bad", e2(a.text)]));
    $("hcNotes").innerHTML = notes.map(([k, t]) => `<div class="hc-note ${k}"><i class="fas ${ICON[k]}"></i><span>${t}</span></div>`).join("");

    // fixes
    const fixes = (r.fixes || []).filter((f) => !String(f.id).startsWith("psi-"));
    $("hcFixCount").textContent = fixes.length ? `${fixes.length} thing${fixes.length === 1 ? "" : "s"} to improve` : "";
    $("hcFixes").innerHTML = fixes.length ? fixes.slice(0, 12).map((f, i) => `<div class="fix-row"><span class="fix-n">${i + 1}</span><div><div class="fix-t"><span class="hc-chip ${f.status}">${f.status === "bad" ? "Fix now" : "Worth fixing"}</span> <strong>${e2(f.label)}</strong> <span class="muted">· ${e2(SEC[f.section] || f.section)}</span></div><div class="fix-d">${e2(f.fix)}</div></div></div>`).join("")
      + (fixes.length > 12 ? `<p class="up-none">+ ${fixes.length - 12} smaller items in the full list below.</p>` : "")
      : `<p class="up-none"><i class="fas fa-circle-check" style="color:var(--hc-good)"></i> Nothing urgent — this site is in great shape.</p>`;

    // pagespeed
    const ps = r.psi || {};
    const tile = (label, v) => `<div class="ps-tile ${v == null ? "na" : band(v)}"><b>${v == null ? "–" : v}</b><span>${label}</span></div>`;
    const vit = (name, c, unit) => (!c || c.ms == null && c.value == null ? "" : `<span class="hc-chip ${c.rating || "neutral"}">${name} ${e2(c.shown || (c.ms != null ? Math.round(c.ms) + " ms" : c.value))}</span>`);
    const col = (p, title) => !p ? `<div class="ps-col"><h5>${title}</h5><p class="up-none">Not available for this scan.</p></div>` : !p.ok ? `<div class="ps-col"><h5>${title}</h5><p class="up-none">${e2(p.error || "Not available")}</p></div>` : `<div class="ps-col"><h5><i class="fas ${title === "Mobile" ? "fa-mobile-screen" : "fa-desktop"}"></i> ${title}</h5>
      <div class="ps-tiles">${tile("Speed", p.scores.performance)}${tile("Access.", p.scores.accessibility)}${tile("Practice", p.scores.bestPractices)}${tile("SEO", p.scores.seo)}</div>
      <div class="ps-vitals">${vit("Loads in (LCP)", p.cwv.lcp)}${vit("Layout shift (CLS)", p.cwv.cls)}${vit("Blocking (TBT)", p.cwv.tbt)}${p.cwv.inp ? `<span class="hc-chip ${p.cwv.inp.rating || "neutral"}">Response (INP) ${Math.round(p.cwv.inp.ms)} ms</span>` : ""}</div></div>`;
    const topFixes = ((ps.mobile && ps.mobile.ok ? ps.mobile.fixes : null) || (ps.desktop && ps.desktop.ok ? ps.desktop.fixes : null) || []);
    $("hcPsi").innerHTML = `<div class="ps-grid">${col(ps.mobile, "Mobile")}${col(ps.desktop, "Desktop")}</div>` +
      (topFixes.length ? `<h5 class="ps-h">Top ${topFixes.length} speed fixes</h5><div class="fix-list">${topFixes.map((f, i) => `<div class="fix-row"><span class="fix-n">${i + 1}</span><div><div class="fix-t"><strong>${e2(f.title || f.id)}</strong>${f.shown ? ` <span class="muted">· ${e2(f.shown)}</span>` : ""}</div><div class="fix-d">${e2(f.plain || "")}</div></div></div>`).join("")}</div>` : "");

    // all checks, grouped
    const real = (r.checks || []).filter((c) => !String(c.id).startsWith("psi-"));
    $("hcCheckCount").textContent = `${real.filter((c) => c.status === "good").length} passed · ${real.filter((c) => c.status === "warn").length} to improve · ${real.filter((c) => c.status === "bad").length} failing`;
    $("hcChecks").innerHTML = SEC_ORDER.map((k) => {
      const rows = real.filter((c) => c.section === k); if (!rows.length) return "";
      return `<div class="chk-group"><div class="chk-title">${SEC[k]}${r.sections[k] != null ? ` <span class="hc-chip ${band(r.sections[k])}">${r.sections[k]}</span>` : ""}</div>${rows.map((c) => `<div class="chk-row"><i class="fas ${ICON[c.status]} ${c.status}"></i><div><strong>${e2(c.label)}</strong><div class="chk-d">${e2(c.detail)}</div></div></div>`).join("")}</div>`;
    }).join("");

    renderVisitors(r, ctx.visitors);
  }

  /* ---------------- visitors box ---------------- */
  function renderVisitors(r, v) {
    const box = $("hcVisitors"); if (!box) return;
    if (!v) { box.innerHTML = `<p class="up-none">Loading…</p>`; return; }
    const snip = (r.snippet && r.snippet.found) ? `<span class="hc-chip good">Tracking snippet found on the page</span>` : `<span class="hc-chip warn">Tracking snippet not found on the page</span>`;
    if (v.state === "data") {
      const t = v.totals || {};
      box.innerHTML = `<div class="kpi-grid" style="margin:0 0 10px"><div class="kpi-card"><div class="kpi-num">${lcInt(t.views)}</div><div class="kpi-label">Page views</div></div><div class="kpi-card"><div class="kpi-num">${lcInt(t.visitors)}</div><div class="kpi-label">Unique visitors</div></div><div class="kpi-card"><div class="kpi-num">${lcInt(t.clicks)}</div><div class="kpi-label">Enquiry clicks</div></div></div><div>${snip}</div>`;
      return;
    }
    const msg = v.state === "nosite" ? `This site isn't in your Sites list yet.` : (r.snippet && r.snippet.found) ? `The snippet is on the page, but no visits have been recorded yet — data appears after the next visits.` : `No visitor data yet.`;
    box.innerHTML = `<div class="vis-empty"><div><strong>Add the snippet to see visitors</strong><br><span class="muted">${msg}</span><div style="margin-top:8px">${snip}</div></div>
      <button class="btn btn-primary btn-sm" id="hcCopySnippet">${v.state === "nosite" ? '<i class="fas fa-plus"></i> Add to Sites &amp; copy snippet' : '<i class="fas fa-copy"></i> Copy snippet'}</button></div>`;
    $("hcCopySnippet").onclick = async (e) => {
      const btn = e.currentTarget, old = btn.innerHTML;
      let siteId = v.siteId;
      try {
        if (v.state === "nosite") {
          const { data, error } = await supabase.from("sites").insert({ name: r.host.replace(/^www\./, ""), url: "https://" + r.host }).select().single();
          if (error) throw error; siteId = data.site_id; await loadSites(); window.refreshAnalyticsSites && window.refreshAnalyticsSites();
        }
        const text = `<script defer src="https://www.lcdigitalsolution.co.za/a.js" data-site="${siteId}"></script>`;
        try { await navigator.clipboard.writeText(text); } catch (x) { prompt("Copy this snippet:", text); }
        btn.innerHTML = '<i class="fas fa-check"></i> Copied — paste before &lt;/body&gt;'; setTimeout(() => (btn.innerHTML = old), 2500);
      } catch (x) { alert("Couldn't add the site: " + (x.message || x)); }
    };
  }

  async function loadVisitors(r) {
    const site = H.sites.find((s) => { try { return s.url && bare(new URL(s.url).hostname) === bare(r.host); } catch (e) { return false; } }) || (r.site_id && H.sites.find((s) => s.site_id === r.site_id));
    if (!site) return { state: "nosite" };
    try {
      const to = new Date(Date.now() + 2 * 3600 * 1000 + 86400000).toISOString().slice(0, 10), from = new Date(Date.now() + 2 * 3600 * 1000 - 29 * 86400000).toISOString().slice(0, 10);
      const { data, error } = await supabase.rpc("analytics_summary", { p_site: site.site_id, p_from: from + "T00:00:00+02:00", p_to: to + "T00:00:00+02:00", p_bucket: "day" });
      if (error) throw error;
      const t = data.totals || {};
      return (t.views > 0 || t.clicks > 0) ? { state: "data", totals: t, siteId: site.site_id } : { state: "empty", siteId: site.site_id };
    } catch (e) { return { state: "empty", siteId: site.site_id }; }
  }

  /* ---------------- data ---------------- */
  async function loadSites() {
    const { data } = await supabase.from("sites").select("*").order("created_at");
    H.sites = data || [];
    const pick = $("hcPick");
    pick.innerHTML = '<option value="">…or pick one of your sites</option>' + H.sites.filter((s) => s.url).map((s) => `<option value="${e2(s.url)}">${e2(s.name)}</option>`).join("");
  }

  async function startScan(e) {
    e && e.preventDefault();
    if (H.busy) return;
    const url = $("hcUrl").value.trim(), err = $("hcError");
    err.style.display = "none";
    if (!url) { err.textContent = "Type or paste a website address first."; err.style.display = "block"; return; }
    H.busy = true; $("hcScan").disabled = true; $("hcProgress").hidden = false;
    let i = 0; $("hcStep").textContent = STEPS[0];
    const timer = setInterval(() => { i = Math.min(i + 1, STEPS.length - 1); $("hcStep").textContent = STEPS[i]; }, 7000);
    try {
      const res = await callFn("site-scan", { url });
      const ctx = { visitors: null }; drawHealth(res, ctx);
      $("hcResult").scrollIntoView({ behavior: "smooth", block: "start" });
      loadVisitors(res).then((v) => { H.ctx.visitors = v; renderVisitors(res, v); });
      H.hostChosen = res.host; await loadHistoryHosts(res.host); loadAlerts();
    } catch (x) {
      err.textContent = x.message === "Failed to fetch" ? "Couldn't reach the scanner. Has the site-scan function been deployed?" : x.message;
      err.style.display = "block";
    } finally { clearInterval(timer); H.busy = false; $("hcScan").disabled = false; $("hcProgress").hidden = true; }
  }

  async function loadKeyNote() {
    const el = $("hcKeyNote"); if (!el) return;
    try {
      const s = await callFn("site-scan", { status: true });
      el.innerHTML = s.pagespeed_key_set ? '<span class="pill pill-on">PageSpeed key set</span>' : `<details class="hc-help"><summary><span class="pill pill-soon">PageSpeed key missing — set up</span></summary>
        <ol><li>Go to <strong>console.cloud.google.com</strong> and create a project (free).</li><li>Open <strong>APIs &amp; Services → Library</strong>, search <strong>PageSpeed Insights API</strong>, press <strong>Enable</strong>.</li><li>Open <strong>Credentials → Create credentials → API key</strong> and copy it.</li><li>Paste it into <code>lc-app/config.php</code> on your cPanel as <code>pagespeed_api_key</code>.</li></ol><p class="form-note" style="margin:0">Free for up to 25,000 checks a day. Without it, Google blocks most speed tests (the rest of the scan still works).</p></details>`;
    } catch (e) { el.innerHTML = '<span class="pill pill-off">Scanner not deployed yet</span>'; }
  }

  /* ---------------- history + alerts ---------------- */
  let histRows = [];
  async function loadHistoryHosts(select) {
    const { data } = await supabase.from("site_scans").select("host,created_at").order("created_at", { ascending: false }).limit(400);
    const hosts = [...new Set((data || []).map((r) => r.host))];
    const sel = $("hcHistSite");
    sel.innerHTML = hosts.map((h) => `<option value="${e2(h)}">${e2(h)}</option>`).join("") || '<option value="">No scans yet</option>';
    const want = select && hosts.includes(select) ? select : hosts[0];
    if (want) { sel.value = want; await drawHistory(want); } else drawHistory(null);
  }
  async function drawHistory(host) {
    const empty = $("hcHistEmpty"), body = $("hcHistBody");
    if (!host) { histRows = []; empty.hidden = false; body.innerHTML = ""; lcChart("hcHistory", (t) => ({ type: "line", data: { labels: [], datasets: [] }, options: {} })); return; }
    const { data } = await supabase.from("site_scans").select("id,created_at,overall,sections,trigger,partial").eq("host", host).order("created_at", { ascending: true }).limit(120);
    histRows = data || [];
    drawHistoryChart(histRows);
    body.innerHTML = [...histRows].reverse().slice(0, 15).map((r) => `<tr><td>${e2(when(r.created_at))}</td><td><span class="hc-chip ${band(r.overall)}">${r.overall}</span></td><td class="muted">${r.trigger === "weekly" ? "Weekly" : "Manual"}${r.partial ? " · no PageSpeed" : ""}</td><td style="text-align:right"><button class="btn btn-ghost btn-sm" data-scan="${r.id}">View</button></td></tr>`).join("");
  }
  function drawHistoryChart(rows) {
    const empty = $("hcHistEmpty"); empty.hidden = rows.length > 0;
    const labels = rows.map((r) => new Date(r.created_at).toLocaleDateString("en-ZA", { day: "numeric", month: "short", timeZone: "Africa/Johannesburg" }));
    lcChart("hcHistory", (t) => ({
      type: "line",
      data: { labels, datasets: [
        { label: "Overall", data: rows.map((r) => r.overall), borderColor: t.primary2, borderWidth: 3, tension: 0.3, pointRadius: 4, pointHoverRadius: 6, pointBackgroundColor: t.primary2, fill: true, backgroundColor: (c) => lcGradient(c.chart.ctx, c.chart.chartArea, t.primary2, 0.22) },
        ...SEC_ORDER.map((k, i) => ({ label: SEC[k], data: rows.map((r) => (r.sections ? r.sections[k] : null)), borderColor: lcPalette(t)[(i + 1) % 7], borderWidth: 1.6, tension: 0.3, pointRadius: 2, hidden: true, spanGaps: true })),
      ] },
      options: { interaction: { intersect: false, mode: "index" }, plugins: { legend: { position: "top", align: "end" } }, scales: { x: { grid: { display: false }, ticks: { maxRotation: 0, autoSkip: true, maxTicksLimit: 8 } }, y: { min: 0, max: 100, ticks: { stepSize: 25 } } } },
    }));
  }

  async function loadAlerts() {
    const el = $("hcAlerts"); if (!el) return;
    const since = new Date(Date.now() - 14 * 86400000).toISOString();
    const { data } = await supabase.from("site_scans").select("host,created_at,alerts,trigger").gte("created_at", since).order("created_at", { ascending: false }).limit(120);
    const latest = new Map();
    (data || []).forEach((r) => { if (!latest.has(r.host)) latest.set(r.host, r); });
    const hot = [...latest.values()].filter((r) => (r.alerts || []).length);
    const badge = $("healthBadge"); if (badge) { badge.hidden = !hot.length; badge.textContent = hot.length; }
    el.innerHTML = hot.length ? `<div class="billing-banner red show"><div class="bb-head"><div class="bb-title"><i class="fas fa-triangle-exclamation"></i> ${hot.length} site${hot.length === 1 ? "" : "s"} need${hot.length === 1 ? "s" : ""} attention</div></div>${hot.map((r) => r.alerts.map((a) => `<div style="margin-top:6px;font-size:.88rem">${e2(a.text)} <span class="muted">(${e2(when(r.created_at))})</span></div>`).join("")).join("")}</div>` : "";
  }

  /* ---------------- PDF report ---------------- */
  function chartPNG(config, w, h) {
    const c = document.createElement("canvas"); c.width = w * 2; c.height = h * 2;
    config.options = Object.assign({ responsive: false, animation: false, devicePixelRatio: 1, maintainAspectRatio: false }, config.options);
    const ch = new Chart(c, config); const url = c.toDataURL("image/png"); ch.destroy(); return url;
  }
  const COL = { good: [16, 185, 129], warn: [245, 158, 11], bad: [239, 68, 68] };
  const HEX = { good: "#10b981", warn: "#f59e0b", bad: "#ef4444" };

  async function buildHealthPDF(r, ctx, settings) {
    const { jsPDF } = window.jspdf, doc = new jsPDF({ unit: "pt", format: "a4", compress: true });
    const W = doc.internal.pageSize.getWidth(), PH = doc.internal.pageSize.getHeight(), M = 40, CW = W - M * 2;
    const BLUE = [27, 117, 188], INK = [12, 18, 36], MUT = [91, 100, 120], LINE = [221, 226, 238];
    const company = (settings && settings.company_name) || "L.C Digital Solution";
    let y = 0;
    const room = (n) => { if (y + n > PH - 70) { doc.addPage(); y = 48; } };

    // header band
    doc.setFillColor(...BLUE); doc.rect(0, 0, W, 96, "F");
    try {
      const info = typeof loadImageInfo === "function" ? await loadImageInfo((settings && settings.logo_url) || "assets/lc-global-holdings-logo.jpg") : null;
      if (info && info.dataUrl) { doc.setFillColor(255, 255, 255); doc.roundedRect(M, 22, 66, 52, 6, 6, "F"); const ar = info.w / info.h; let w = 58, h = w / ar; if (h > 44) { h = 44; w = h * ar; } doc.addImage(info.dataUrl, info.format, M + (66 - w) / 2, 22 + (52 - h) / 2, w, h); }
    } catch (e) {}
    doc.setTextColor(255, 255, 255); doc.setFont("helvetica", "bold"); doc.setFontSize(20); doc.text("Website Health Report", M + 82, 46);
    doc.setFont("helvetica", "normal"); doc.setFontSize(10.5); doc.text(r.host, M + 82, 64);
    doc.text("Scanned " + new Date(r.scannedAt).toLocaleDateString("en-ZA", { day: "numeric", month: "long", year: "numeric" }), M + 82, 80);
    doc.setFontSize(9); doc.text(company, W - M, 46, { align: "right" }); doc.text("Independent public-page check", W - M, 60, { align: "right" });

    // gauge + section bars
    y = 116;
    const gimg = chartPNG({ type: "doughnut", data: { datasets: [{ data: [r.overall, 100 - r.overall], backgroundColor: [HEX[band(r.overall)], "#e8ecf4"], borderWidth: 0, borderRadius: 14 }] },
      options: { rotation: -90, circumference: 180, cutout: "76%", layout: { padding: { bottom: 40 } }, plugins: { legend: { display: false }, tooltip: { enabled: false } } },
      plugins: [{ id: "c", afterDatasetsDraw(ch) { const a = ch.getDatasetMeta(0).data[0], c = ch.ctx; c.save(); c.textAlign = "center"; c.fillStyle = "#0c1224"; c.font = "700 130px Helvetica, Arial, sans-serif"; c.fillText(String(r.overall), a.x, a.y - 8); c.fillStyle = "#5b6478"; c.font = "500 36px Helvetica, Arial, sans-serif"; c.fillText("out of 100", a.x, a.y + 46); c.restore(); } }] }, 520, 330);
    doc.addImage(gimg, "PNG", M, y, 215, 215 * 330 / 520);
    doc.setTextColor(...COL[band(r.overall)]); doc.setFont("helvetica", "bold"); doc.setFontSize(15); doc.text(grade(r.overall), M + 107, y + 148, { align: "center" });
    const bx = M + 245, bw = CW - 245;
    doc.setTextColor(...INK); doc.setFontSize(11); doc.text("Score by area", bx, y + 14);
    let by = y + 30;
    SEC_ORDER.filter((k) => r.sections[k] != null).forEach((k) => {
      const v = r.sections[k];
      doc.setFont("helvetica", "normal"); doc.setFontSize(9.5); doc.setTextColor(...INK); doc.text(SEC[k], bx, by + 9);
      doc.setFillColor(232, 236, 244); doc.roundedRect(bx + 118, by, bw - 150, 11, 5.5, 5.5, "F");
      doc.setFillColor(...COL[band(v)]); doc.roundedRect(bx + 118, by, Math.max(10, (bw - 150) * v / 100), 11, 5.5, 5.5, "F");
      doc.setFont("helvetica", "bold"); doc.text(String(v), bx + bw, by + 9, { align: "right" }); by += 25;
    });
    y += 172;

    // quick facts
    const facts = [["Online", r.uptime && r.uptime.ok ? "Yes" : "No", r.uptime && r.uptime.ok ? "good" : "bad"], ["Response time", r.uptime && r.uptime.ms != null ? r.uptime.ms + " ms" : "–", r.uptime && r.uptime.ms < 800 ? "good" : r.uptime && r.uptime.ms < 2000 ? "warn" : "bad"],
      ["SSL expires", r.ssl && r.ssl.daysLeft != null ? r.ssl.daysLeft + " days" : "Unknown", r.ssl && r.ssl.daysLeft != null ? (r.ssl.daysLeft < 14 ? "bad" : r.ssl.daysLeft < 30 ? "warn" : "good") : "warn"],
      ["Mobile speed", r.psi && r.psi.mobile && r.psi.mobile.ok ? r.psi.mobile.scores.performance + "/100" : "n/a", r.psi && r.psi.mobile && r.psi.mobile.ok ? band(r.psi.mobile.scores.performance) : "warn"]];
    const fw = (CW - 30) / 4;
    facts.forEach((f, i) => { const x = M + i * (fw + 10); doc.setDrawColor(...LINE); doc.setFillColor(248, 250, 253); doc.roundedRect(x, y, fw, 52, 8, 8, "FD"); doc.setFont("helvetica", "normal"); doc.setFontSize(8); doc.setTextColor(...MUT); doc.text(f[0].toUpperCase(), x + 11, y + 16); doc.setFont("helvetica", "bold"); doc.setFontSize(15); doc.setTextColor(...COL[f[2]]); doc.text(f[1], x + 11, y + 38); });
    y += 76;

    const head = (t) => { room(50); doc.setTextColor(...INK); doc.setFont("helvetica", "bold"); doc.setFontSize(12.5); doc.text(t, M, y); doc.setDrawColor(...BLUE); doc.setLineWidth(1.5); doc.line(M, y + 5, M + 28, y + 5); y += 22; };

    // what to fix
    const fixes = (r.fixes || []).filter((f) => !String(f.id).startsWith("psi-")).slice(0, 10);
    head(fixes.length ? "What to fix first" : "What to fix");
    if (!fixes.length) { doc.setFont("helvetica", "normal"); doc.setFontSize(10); doc.setTextColor(...MUT); doc.text("Nothing urgent. This website is in great shape.", M, y); y += 22; }
    fixes.forEach((f, i) => {
      const lines = doc.splitTextToSize(f.fix, CW - 34); room(22 + lines.length * 12);
      doc.setFillColor(...COL[f.status]); doc.circle(M + 7, y - 3, 7, "F"); doc.setTextColor(255, 255, 255); doc.setFont("helvetica", "bold"); doc.setFontSize(8.5); doc.text(String(i + 1), M + 7, y, { align: "center" });
      doc.setTextColor(...INK); doc.setFontSize(10.5); doc.text(f.label, M + 22, y); doc.setFont("helvetica", "normal"); doc.setFontSize(9.5); doc.setTextColor(...MUT); doc.text(lines, M + 22, y + 13); y += 22 + lines.length * 12;
    });
    y += 6;

    // pagespeed
    const ps = r.psi || {}, p = (ps.mobile && ps.mobile.ok && ps.mobile) || (ps.desktop && ps.desktop.ok && ps.desktop);
    if (p) {
      head("Google PageSpeed");
      room(70);
      [["Mobile", ps.mobile], ["Desktop", ps.desktop]].forEach(([name, d], i) => {
        if (!d || !d.ok) return; const x = M + i * (CW / 2 + 4), s = d.scores;
        doc.setFont("helvetica", "bold"); doc.setFontSize(10); doc.setTextColor(...INK); doc.text(name, x, y);
        [["Speed", s.performance], ["Access.", s.accessibility], ["Practice", s.bestPractices], ["SEO", s.seo]].forEach(([l, v], k) => { const tx = x + k * 62; doc.setFillColor(...COL[band(v ?? 0)]); doc.roundedRect(tx, y + 8, 54, 30, 6, 6, "F"); doc.setTextColor(255, 255, 255); doc.setFontSize(13); doc.text(String(v ?? "-"), tx + 27, y + 25, { align: "center" }); doc.setFontSize(6.5); doc.setFont("helvetica", "normal"); doc.text(l.toUpperCase(), tx + 27, y + 34, { align: "center" }); doc.setFont("helvetica", "bold"); });
      });
      y += 54;
      const cw = p.cwv, vit = [["Loads in (LCP)", cw.lcp], ["Layout shift (CLS)", cw.cls], ["Blocking (TBT)", cw.tbt]].filter((v) => v[1] && (v[1].ms != null || v[1].value != null));
      doc.setFontSize(9); vit.forEach(([l, c], i) => { doc.setFont("helvetica", "normal"); doc.setTextColor(...MUT); doc.text(l + ":", M + i * 170, y); doc.setFont("helvetica", "bold"); doc.setTextColor(...(COL[c.rating] || INK)); doc.text(String(c.shown || (c.ms != null ? Math.round(c.ms) + " ms" : c.value)), M + i * 170 + (l.length * 4.4 + 8), y); });
      y += 20;
      (p.fixes || []).slice(0, 5).forEach((f, i) => { const lines = doc.splitTextToSize(`${f.title || f.id}${f.shown ? " (" + f.shown + ")" : ""}: ${f.plain || ""}`, CW - 16); room(lines.length * 11 + 8); doc.setFont("helvetica", "normal"); doc.setFontSize(9); doc.setTextColor(...INK); doc.text("•", M, y); doc.text(lines, M + 12, y); y += lines.length * 11 + 5; });
      y += 8;
    }

    // all checks
    head("All checks");
    const rows = [];
    SEC_ORDER.forEach((k) => (r.checks || []).filter((c) => c.section === k && !String(c.id).startsWith("psi-")).forEach((c) => rows.push([SEC[k], c.label, c.status === "good" ? "Pass" : c.status === "warn" ? "Improve" : "Fail", c.detail, c.status])));
    if (doc.autoTable) {
      doc.autoTable({ startY: y, head: [["Area", "Check", "Result", "Detail"]], body: rows.map((x) => x.slice(0, 4)), theme: "grid", margin: { left: M, right: M },
        styles: { font: "helvetica", fontSize: 8.2, cellPadding: 4.5, lineColor: LINE, lineWidth: 0.5, textColor: INK, valign: "top" }, headStyles: { fillColor: BLUE, textColor: 255 }, alternateRowStyles: { fillColor: [248, 250, 253] },
        columnStyles: { 0: { cellWidth: 62 }, 1: { cellWidth: 118, fontStyle: "bold" }, 2: { cellWidth: 44, fontStyle: "bold" } },
        didParseCell: (d) => { if (d.section === "body" && d.column.index === 2) d.cell.styles.textColor = COL[rows[d.row.index][4]]; } });
      y = doc.lastAutoTable.finalY + 22;
    }

    // visitors
    const v = ctx && ctx.visitors;
    if (v && v.state === "data") { head("Visitors (last 30 days)"); doc.setFont("helvetica", "normal"); doc.setFontSize(10.5); doc.setTextColor(...INK); doc.text(`${lcInt(v.totals.views)} page views  ·  ${lcInt(v.totals.visitors)} unique visitors  ·  ${lcInt(v.totals.clicks)} enquiry clicks`, M, y); y += 26; }

    // call to action
    room(110);
    doc.setFillColor(...BLUE); doc.roundedRect(M, y, CW, 86, 12, 12, "F");
    doc.setTextColor(255, 255, 255); doc.setFont("helvetica", "bold"); doc.setFontSize(17); doc.text("Want us to fix this?", M + 22, y + 32);
    doc.setFont("helvetica", "normal"); doc.setFontSize(10.5); doc.text(doc.splitTextToSize("We can sort out every item in this report for you, quickly and affordably.", CW - 44 - 190), M + 22, y + 51);
    const wa = "https://wa.me/" + WA + "?text=" + encodeURIComponent(`Hi! I'd like help fixing the issues in the health report for ${r.host}.`);
    doc.setFillColor(255, 255, 255); doc.roundedRect(M + CW - 190, y + 24, 168, 38, 19, 19, "F");
    doc.setTextColor(...BLUE); doc.setFont("helvetica", "bold"); doc.setFontSize(11.5); doc.text("WhatsApp us: 076 095 0954", M + CW - 106, y + 47, { align: "center" });
    doc.link(M + CW - 190, y + 24, 168, 38, { url: wa });

    // footer on every page
    const n = doc.internal.getNumberOfPages();
    for (let i = 1; i <= n; i++) {
      doc.setPage(i); doc.setDrawColor(...LINE); doc.setLineWidth(0.5); doc.line(M, PH - 44, W - M, PH - 44);
      doc.setFont("helvetica", "normal"); doc.setFontSize(7.5); doc.setTextColor(...MUT);
      doc.text("This report checks only publicly available pages and respects robots.txt. Scores are guidance, not a guarantee.", M, PH - 32);
      doc.text(`${company}  ·  Page ${i} of ${n}`, W - M, PH - 20, { align: "right" });
    }
    return doc;
  }

  async function downloadPdf() {
    const btn = $("hcPdf"); if (!H.result) return;
    const old = btn.innerHTML; btn.disabled = true; btn.innerHTML = '<span class="spinner"></span> Building…';
    try {
      const settings = typeof getBusinessSettings === "function" ? await getBusinessSettings() : {};
      const doc = await buildHealthPDF(H.result, H.ctx, settings);
      const slug = H.result.host.replace(/^www\./, "").replace(/[^a-z0-9]+/gi, "-").replace(/^-|-$/g, "");
      await savePdf(doc, `Website-Health-Report_${slug}_${H.result.scannedAt.slice(0, 10)}.pdf`);
    } catch (e) { alert("Couldn't build the report: " + (e.message || e)); } finally { btn.disabled = false; btn.innerHTML = old; }
  }

  window.LCHealth = { drawHealth, buildHealthPDF, renderVisitors, drawHistoryChart, H };

  /* ---------------- wire-up ---------------- */
  document.addEventListener("DOMContentLoaded", async () => {
    if (!document.querySelector('[data-tab-panel="health"]') || typeof requireAuth !== "function") return;
    const session = await requireAuth(); if (!session) return;
    $("hcForm").addEventListener("submit", startScan);
    $("hcPick").addEventListener("change", (e) => { if (e.target.value) { $("hcUrl").value = e.target.value; $("hcUrl").focus(); } });
    $("hcPdf").addEventListener("click", downloadPdf);
    $("hcHistSite").addEventListener("change", (e) => drawHistory(e.target.value));
    $("hcHistBody").addEventListener("click", async (e) => {
      const b = e.target.closest("[data-scan]"); if (!b) return;
      const { data } = await supabase.from("site_scans").select("result,alerts,site_id").eq("id", b.dataset.scan).single();
      if (!data) return; const res = Object.assign({}, data.result, { alerts: data.alerts, site_id: data.site_id });
      drawHealth(res, { visitors: null }); loadVisitors(res).then((v) => { H.ctx.visitors = v; renderVisitors(res, v); }); $("hcResult").scrollIntoView({ behavior: "smooth", block: "start" });
    });
    document.querySelector('[data-tab-target="health"]')?.addEventListener("click", () => { loadSites(); loadKeyNote(); loadHistoryHosts(H.hostChosen); loadAlerts(); });
    loadAlerts();
  });
})();
