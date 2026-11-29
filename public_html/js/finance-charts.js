/* ==========================================================
   finance-charts.js — money charts for Overview and Billing.
   Reads the same data billing.js already loads (BILLING.payments / invoices / contracts / rows),
   so there is no extra database traffic. Test-mode payments never count.

   Overview and Billing both get the same 5 charts. The markup is generated here (one template,
   different id prefix) so the two pages can never drift apart.
   ========================================================== */
(function () {
  const sa = (ts) => (ts ? new Date(new Date(ts).getTime() + 2 * 3600 * 1000).toISOString().slice(0, 10) : "");
  const today = () => sa(new Date());
  const n2 = (x) => Math.round((Number(x) || 0) * 100) / 100;
  const sum = (a, f) => n2(a.reduce((s, x) => s + (Number(f(x)) || 0), 0));
  const MONTHS = ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"];
  const monthLabel = (k) => MONTHS[+k.slice(5, 7) - 1] + " " + k.slice(2, 4);
  const addMonth = (k, n) => { const d = new Date(Date.UTC(+k.slice(0, 4), +k.slice(5, 7) - 1 + n, 1)); return d.toISOString().slice(0, 7); };
  const dayDiff = (a, b) => Math.round((Date.parse(a) - Date.parse(b)) / 86400000);
  const pretty = (s) => new Date(s.slice(0, 10) + "T12:00:00Z").toLocaleDateString("en-ZA", { day: "numeric", month: "short", timeZone: "UTC" });
  const escH = (s) => String(s ?? "").replace(/[&<>"']/g, (m) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[m]));

  const STATUS = [
    ["draft", "Draft", "neutral"], ["sent", "Sent", "primary2"], ["partially_paid", "Part-paid", "amber"],
    ["paid", "Paid", "good"], ["overdue", "Overdue", "bad"], ["cancelled", "Cancelled", "violet"],
  ];

  /* ---------- the numbers ---------- */
  function compute(B) {
    const t = today(), mk = t.slice(0, 7), pmk = addMonth(mk, -1), dom = +t.slice(8, 10);
    const pays = (B.payments || []).filter((p) => !p.is_test);
    const cons = new Map((B.contracts || []).map((c) => [c.id, c]));
    const isRec = (p) => { const c = cons.get(p.contract_id); return !!c && c.billing_type === "recurring"; };
    const months = Array.from({ length: 12 }, (_, i) => addMonth(mk, i - 11));
    const rev = Object.fromEntries(months.map((m) => [m, 0])), rec = { ...rev };
    pays.forEach((p) => { const m = sa(p.paid_at).slice(0, 7); if (m in rev) { rev[m] += Number(p.amount); if (isRec(p)) rec[m] += Number(p.amount); } });

    // month-to-date vs the same stretch of last month (fair even early in the month)
    const mtd = (arr, dateOf, val, key, d) => sum(arr.filter((x) => { const s = sa(dateOf(x)); return s.slice(0, 7) === key && +s.slice(8, 10) <= d; }), val);
    const prevDays = Math.min(dom, new Date(Date.UTC(+pmk.slice(0, 4), +pmk.slice(5, 7), 0)).getUTCDate());
    const paidNow = mtd(pays, (p) => p.paid_at, (p) => p.amount, mk, dom), paidPrev = mtd(pays, (p) => p.paid_at, (p) => p.amount, pmk, prevDays);
    const recNow = mtd(pays.filter(isRec), (p) => p.paid_at, (p) => p.amount, mk, dom), recPrev = mtd(pays.filter(isRec), (p) => p.paid_at, (p) => p.amount, pmk, prevDays);

    const invs = (B.invoices || []).filter((i) => i.status !== "draft" && i.status !== "cancelled");
    const issued = (i) => i.issue_date || i.created_at;
    const invNow = mtd(invs, issued, (i) => i.total, mk, dom), invPrev = mtd(invs, issued, (i) => i.total, pmk, prevDays);

    // outstanding on invoices now vs 30 days ago (rebuilt from payment dates)
    const effStatus = (i) => ((i.status === "sent" || i.status === "partially_paid") && i.due_date && String(i.due_date).slice(0, 10) < t ? "overdue" : i.status);
    const open = (i) => ["sent", "overdue", "partially_paid"].includes(effStatus(i));
    const outNow = sum(invs.filter(open), (i) => Number(i.total) - Number(i.amount_paid));
    const ago = new Date(Date.now() - 30 * 86400000).toISOString();
    const outAgo = sum(invs.filter((i) => new Date(i.created_at || issued(i)) <= new Date(ago) && i.status !== "cancelled"), (i) => {
      const paidThen = sum(pays.filter((p) => p.invoice_id === i.id && new Date(p.paid_at) <= new Date(ago)), (p) => p.amount);
      return Math.max(0, Number(i.total) - paidThen);
    });

    // paid vs outstanding across all billing (Paystack + EFT + schedules), from the Billing page's own rows
    const items = (B.rows || []).flatMap((r) => (r.open || []).map((o) => ({ ...o, client: r.client.name })));
    const owed = items.filter((o) => !o.upcoming);
    const overdueAmt = sum(owed.filter((o) => o.due && o.due < t), (o) => o.amount);
    const owedAmt = sum(owed, (o) => o.amount);
    const paidAll = sum(pays, (p) => p.amount);

    const upcoming = items.filter((o) => o.due && o.due >= t && dayDiff(o.due, t) <= 30).sort((a, b) => a.due.localeCompare(b.due));

    const counts = Object.fromEntries(STATUS.map((s) => [s[0], 0]));
    (B.invoices || []).forEach((i) => { const s = effStatus(i); if (s in counts) counts[s]++; });

    return { months, rev, rec, paidNow, paidPrev, recNow, recPrev, invNow, invPrev, outNow, outAgo, owedAmt, overdueAmt, paidAll, upcoming, counts, invoiceCount: (B.invoices || []).length };
  }

  /* ---------- markup ---------- */
  const card = (id, title, sub, cls, aria) => `
    <div class="chart-card ${cls || ""}">
      <div class="chart-head"><h4>${title}</h4><span class="chart-sub" id="${id}Sub">${sub || ""}</span></div>
      <div class="chart-wrap"><canvas id="${id}" role="img" aria-label="${aria}"></canvas></div>
      <div class="chart-empty">No data yet</div>
    </div>`;
  function chartsHTML(p) {
    return `<div class="chart-grid">
      ${card(p + "Rev", "Revenue per month", "", "span-8", "Bar chart of revenue received each month for the last 12 months")}
      ${card(p + "Paid", "Paid vs outstanding", "", "span-4", "Doughnut chart of money paid against money still owed")}
      ${card(p + "Rec", "Recurring subscription income", "", "span-8", "Line chart of subscription income per month")}
      ${card(p + "Inv", "Invoices by status", "", "span-4", "Bar chart of how many invoices are in each status")}
      <div class="chart-card span-12" id="${p}UpCard">
        <div class="chart-head"><h4>Upcoming payments — next 30 days</h4><span class="chart-sub" id="${p}UpSub"></span></div>
        <div id="${p}UpList" class="up-list"></div>
      </div>
    </div>`;
  }
  const kcard = (id, label, valueId) => `<div class="kpi-card"><div class="kpi-num" id="${valueId}">R0</div><div class="kpi-label">${label}</div><div class="kpi-delta-row" id="${id}"></div></div>`;
  function cardsHTML(p) {
    return kcard(p + "dPaid", "Paid this month", p + "vPaid") + kcard(p + "dOut", "Outstanding invoices", p + "vOut") +
           kcard(p + "dRec", "Recurring income this month", p + "vRec") + kcard(p + "dInv", "Invoiced this month", p + "vInv");
  }

  /* ---------- drawing ---------- */
  function draw(p, d) {
    const set = (id, html) => { const el = document.getElementById(id); if (el) el.innerHTML = html; };
    const txt = (id, v) => { const el = document.getElementById(id); if (el) el.textContent = v; };

    // number cards (Billing page ones are generated; Overview ones are static HTML with the same id scheme)
    txt(p + "vPaid", lcRand(d.paidNow)); set(p + "dPaid", deltaHTML(d.paidNow, d.paidPrev, { label: "vs last month" }));
    txt(p + "vOut", lcRand(d.outNow)); set(p + "dOut", deltaHTML(d.outNow, d.outAgo, { invert: true, label: "vs 30 days ago" }));
    txt(p + "vRec", lcRand(d.recNow)); set(p + "dRec", deltaHTML(d.recNow, d.recPrev, { label: "vs last month" }));
    txt(p + "vInv", lcRand(d.invNow)); set(p + "dInv", deltaHTML(d.invNow, d.invPrev, { label: "vs last month" }));

    const labels = d.months.map(monthLabel);
    const revVals = d.months.map((m) => n2(d.rev[m])), recVals = d.months.map((m) => n2(d.rec[m]));
    const moneyTip = { callbacks: { label: (c) => " " + zar(c.parsed.y ?? c.parsed) } };
    const moneyAxis = { beginAtZero: true, ticks: { callback: lcRandShort, maxTicksLimit: 5 } };

    // 1. revenue per month — bars, current month highlighted
    const hasRev = revVals.some((v) => v > 0);
    lcEmpty(p + "Rev", !hasRev, "No payments received yet");
    txt(p + "RevSub", hasRev ? "Last 12 months · " + zar(revVals.reduce((a, b) => a + b, 0)) : "");
    lcChart(p + "Rev", (t) => ({
      type: "bar",
      data: { labels, datasets: [{ data: revVals, borderRadius: 6, borderSkipped: false, maxBarThickness: 34,
        backgroundColor: revVals.map((_, i) => (i === revVals.length - 1 ? t.primary2 : hexA(t.primary2, 0.45))), hoverBackgroundColor: t.primary2 }] },
      options: { plugins: { legend: { display: false }, tooltip: moneyTip }, scales: { x: { grid: { display: false }, ticks: { maxRotation: 90, autoSkip: false } }, y: moneyAxis } },
    }));

    // 2. paid vs outstanding — doughnut
    const hasPaid = d.paidAll > 0 || d.owedAmt > 0;
    lcEmpty(p + "Paid", !hasPaid, "Nothing paid or owed yet");
    txt(p + "PaidSub", d.overdueAmt > 0 ? zar(d.overdueAmt) + " overdue" : "");
    lcChart(p + "Paid", (t) => ({
      type: "doughnut",
      data: { labels: ["Paid", "Outstanding"], datasets: [{ data: [d.paidAll, d.owedAmt], backgroundColor: [t.good, t.amber], borderColor: t.surface, borderWidth: 3, hoverOffset: 6 }] },
      options: { cutout: "68%", plugins: { legend: { position: "bottom" }, tooltip: { callbacks: { label: (c) => " " + c.label + ": " + zar(c.parsed) } } } },
    }));

    // 3. recurring income — line with soft fill
    const hasRec = recVals.some((v) => v > 0);
    lcEmpty(p + "Rec", !hasRec, "No subscription payments yet");
    txt(p + "RecSub", hasRec ? "This month " + zar(d.recNow) : "");
    lcChart(p + "Rec", (t) => ({
      type: "line",
      data: { labels, datasets: [{ data: recVals, borderColor: t.cyan, borderWidth: 2.5, tension: 0.35, fill: true, pointRadius: 3, pointHoverRadius: 5, pointBackgroundColor: t.cyan,
        backgroundColor: (c) => lcGradient(c.chart.ctx, c.chart.chartArea, t.cyan) }] },
      options: { interaction: { intersect: false, mode: "index" }, plugins: { legend: { display: false }, tooltip: moneyTip }, scales: { x: { grid: { display: false }, ticks: { maxRotation: 90, autoSkip: false } }, y: moneyAxis } },
    }));

    // 4. invoices by status — horizontal bars
    lcEmpty(p + "Inv", !d.invoiceCount, "No invoices yet");
    txt(p + "InvSub", d.invoiceCount ? d.invoiceCount + " total" : "");
    lcChart(p + "Inv", (t) => ({
      type: "bar",
      data: { labels: STATUS.map((s) => s[1]), datasets: [{ data: STATUS.map((s) => d.counts[s[0]]), borderRadius: 6, borderSkipped: false, maxBarThickness: 18, backgroundColor: STATUS.map((s) => t[s[2]]) }] },
      options: { indexAxis: "y", plugins: { legend: { display: false }, tooltip: { callbacks: { label: (c) => " " + c.parsed.x + (c.parsed.x === 1 ? " invoice" : " invoices") } } },
        scales: { x: { beginAtZero: true, ticks: { precision: 0, maxTicksLimit: 5 } }, y: { grid: { display: false } } } },
    }));

    // 5. upcoming 30 days — list
    const up = d.upcoming, upTotal = sum(up, (o) => o.amount);
    txt(p + "UpSub", up.length ? `${up.length} payment${up.length === 1 ? "" : "s"} · ${zar(upTotal)}` : "");
    set(p + "UpList", up.length ? up.slice(0, 8).map((o) => {
      const n = dayDiff(o.due, today());
      return `<div class="up-row"><span class="up-date"><strong>${pretty(o.due)}</strong><small>${n <= 0 ? "today" : n === 1 ? "tomorrow" : "in " + n + " days"}</small></span>
        <span class="up-who"><strong>${escH(o.client)}</strong><small>${escH(o.ref)}</small></span><span class="up-amt">${zar(o.amount)}</span></div>`;
    }).join("") + (up.length > 8 ? `<div class="up-more">+ ${up.length - 8} more</div>` : "") : `<p class="up-none">Nothing due in the next 30 days.</p>`);
  }

  /* ---------- wiring ---------- */
  function mount() {
    document.querySelectorAll("[data-fin]").forEach((el) => {
      if (el.dataset.mounted) return;
      el.dataset.mounted = "1";
      const p = el.dataset.fin + "_";
      el.innerHTML = (el.dataset.finCards === "1" ? `<div class="kpi-grid fin-cards">${cardsHTML(p)}</div>` : "") + chartsHTML(p);
    });
  }
  const drawn = {};
  function render() {
    if (typeof BILLING === "undefined" || !BILLING.loaded || !window.Chart) return;
    mount();
    const d = compute(BILLING);
    const sig = JSON.stringify(d);
    document.querySelectorAll("[data-fin]").forEach((el) => {
      // only draw what is on screen (hidden tabs draw when opened, so the animation is actually seen),
      // and only when the numbers changed (so the 3-minute auto-refresh doesn't make charts flicker)
      const p = el.dataset.fin + "_";
      if (el.offsetParent !== null && drawn[p] !== sig) { draw(p, d); drawn[p] = sig; }
    });
    window.FIN_LAST = d;
  }
  window.renderFinanceCharts = render;
  window.computeFinance = compute;
  window.drawFinance = draw;
  window.mountFinance = mount;

  document.addEventListener("DOMContentLoaded", () => {
    mount();
    // draw when a tab is opened
    document.querySelectorAll("[data-tab-target]").forEach((a) => a.addEventListener("click", () => setTimeout(render, 30)));
  });
})();
