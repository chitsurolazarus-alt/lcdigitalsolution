/* ==========================================================
   billing.js — Billing page, missed-payment banner, WhatsApp reminders, receipts.

   One row per client built from the SAME data the rest of the dashboard uses:
     payments  = Paystack payments (written by the webhook) + EFT payments you record
     contracts = instalment schedule / subscription (next payment date, failed renewals)
     invoices  = what is still owed and when it is due
   Pure logic lives in computeBilling() so it can be tested without a browser.
   ========================================================== */

const DUE_SOON_DAYS = 7;       // "Due soon" chip
const HEADS_UP_DAYS = 3;       // heads-up banner + email
const RETRY_WINDOW_DAYS = 14;  // matches the contract wording / paystack-retry

const BILLING = { clients: [], contracts: [], invoices: [], payments: [], failEvents: [], rows: [], overdue: [], failed: [], soon: [], loaded: false };
let billingTimer = null, billingFilter = "all", billingSearch = "";

/* ---------------- helpers ---------------- */
const saToday = () => new Date(Date.now() + 2 * 3600 * 1000).toISOString().slice(0, 10);   // Africa/Johannesburg date
const isDateStr = (s) => typeof s === "string" && /^\d{4}-\d{2}-\d{2}/.test(s) && !isNaN(Date.parse(s));
const dayDiff = (a, b) => Math.round((Date.parse(String(a).slice(0, 10)) - Date.parse(String(b).slice(0, 10))) / 86400000);
const saDate = (ts) => (ts ? new Date(new Date(ts).getTime() + 2 * 3600 * 1000).toISOString().slice(0, 10) : null);
const money2 = (n) => Math.round((Number(n) || 0) * 100) / 100;

/* "0760950954" / "+27 76 095 0954" -> "27760950954" for wa.me */
function waPhone(p) {
  let d = String(p || "").replace(/\D/g, "");
  if (!d) return "";
  if (d.startsWith("00")) d = d.slice(2);
  if (d.startsWith("0")) d = "27" + d.slice(1);
  else if (d.length === 9) d = "27" + d;
  return d;
}

/* ---------------- the brain ---------------- */
function computeBilling(data, today) {
  today = today || saToday();
  const { clients = [], contracts = [], invoices = [], payments = [], failEvents = [] } = data;
  const real = (p) => !p.is_test;                                   // test-mode payments never count
  const rows = new Map();
  const norm = (s) => String(s || "").trim().toLowerCase();
  const digits = (s) => String(s || "").replace(/\D/g, "").slice(-9);

  const rowFor = (clientId, name, email, phone) => {
    let key = clientId || (email ? "email:" + norm(email) : "name:" + norm(name));
    if (!clientId && email) { const m = clients.find(c => norm(c.email) === norm(email)); if (m) key = m.id; }
    if (!rows.has(key)) {
      const c = clients.find(x => x.id === key);
      rows.set(key, { key, client: c || { id: null, name: name || email || "Unknown", email: email || null, phone: phone || null }, contracts: [], invoices: [], payments: [], open: [] });
    }
    return rows.get(key);
  };
  clients.filter(c => c.status === "active" && !c.anonymised).forEach(c => rowFor(c.id, c.name, c.email, c.phone));
  contracts.forEach(c => rowFor(c.client_id, c.client_name, c.client_email, c.client_phone).contracts.push(c));
  invoices.forEach(i => rowFor(i.client_id, i.client_name, i.client_email, i.client_phone).invoices.push(i));
  payments.forEach(p => {
    const inv = invoices.find(i => i.id === p.invoice_id), con = contracts.find(c => c.id === (p.contract_id || inv?.contract_id));
    const cid = p.client_id || inv?.client_id || con?.client_id || null;
    const r = rowFor(cid, con?.client_name || inv?.client_name, con?.client_email || inv?.client_email, null);
    r.payments.push(p);
  });

  const allPaid = (con) => payments.filter(real).filter(p => p.contract_id === con.id || invoices.some(i => i.id === p.invoice_id && i.contract_id === con.id)).reduce((s, p) => s + Number(p.amount), 0);

  for (const r of rows.values()) {
    // ---- what is still owed ----
    const openInvoices = r.invoices.filter(i => !["draft", "cancelled", "paid"].includes(i.status) && money2(Number(i.total) - Number(i.amount_paid)) > 0.005);
    openInvoices.forEach(i => r.open.push({ kind: "invoice", id: i.id, ref: i.invoice_number, due: isDateStr(i.due_date) ? String(i.due_date).slice(0, 10) : null, amount: invoiceDue(i).now, balance: invoiceDue(i).balance, token: i.token, linkPage: "invoice.html" }));

    let failedContract = null;
    r.contracts.forEach(c => {
      const dead = c.status === "cancelled" || c.subscription_status === "cancelled" || c.subscription_status === "completed";
      c._dead = dead;
      if (dead || (c.status !== "signed" && c.status !== "imported")) return;
      const linkTok = c.status === "signed" ? c.token : null;   // imported subscriptions have no contract page to link to
      if (c.billing_type === "recurring" && c.payment_method === "paystack") {
        if (c.subscription_status === "attention") failedContract = c;
        else if ((c.subscription_status === "active" || c.subscription_status === "non-renewing") && c.next_payment_date)
          r.open.push({ kind: "subscription", id: c.id, ref: (c.contract_number || "Subscription"), due: saDate(c.next_payment_date), amount: money2(c.recurring_amount), token: linkTok, linkPage: "contract-sign.html", upcoming: true });
        else if (c.subscription_status === "pending") r.open.push({ kind: "subscription", id: c.id, ref: (c.contract_number || "Subscription") + " (first payment)", due: null, amount: money2(c.recurring_amount), token: c.token, linkPage: "contract-sign.html" });
        return;
      }
      if (c.billing_type === "recurring") return;                    // EFT subscriptions are billed through invoices
      if (openInvoices.some(i => i.contract_id === c.id)) return;   // its invoice is the billing document
      let left = allPaid(c);
      const sched = Array.isArray(c.payment_schedule) ? c.payment_schedule : [];
      if (sched.length) {
        for (const row of sched) {
          const amt = money2(row.amount);
          if (left + 0.005 >= amt) { left = money2(left - amt); continue; }
          r.open.push({ kind: "schedule", id: c.id, ref: `${c.contract_number || "Contract"} · ${row.label}`, due: isDateStr(row.due) ? String(row.due).slice(0, 10) : null, amount: money2(amt - left), token: c.token, linkPage: "contract-sign.html" });
          left = 0;
        }
      } else if (Number(c.total_amount) > 0 && money2(Number(c.total_amount) - left) > 0.005) {
        r.open.push({ kind: "contract", id: c.id, ref: c.contract_number || "Contract", due: null, amount: money2(Number(c.total_amount) - left), token: c.token, linkPage: "contract-sign.html" });
      }
    });

    // ---- history ----
    const paid = r.payments.filter(real).sort((a, b) => new Date(b.paid_at) - new Date(a.paid_at));
    r.last = paid[0] || null;
    r.totalPaid = money2(paid.reduce((s, p) => s + Number(p.amount), 0));

    // ---- next payment (earliest dated item; undated ones are "awaiting") ----
    const dated = r.open.filter(o => o.due).sort((a, b) => a.due.localeCompare(b.due));
    r.next = dated[0] || null;
    const undated = r.open.filter(o => !o.due);

    // ---- status ----
    const overdueItems = dated.filter(o => o.due < today && !o.upcoming);
    r.overdueItems = overdueItems;
    r.soonItems = dated.filter(o => o.due >= today && dayDiff(o.due, today) <= HEADS_UP_DAYS);
    const everyContractDead = r.contracts.length > 0 && r.contracts.every(c => c._dead);
    if (failedContract) {
      const sub = failedContract.paystack_subscription_code;
      const lastPaid = paid[0] ? new Date(paid[0].paid_at) : null;
      const fails = failEvents.filter(e => e.subscription_code === sub && (!lastPaid || new Date(e.created_at) > lastPaid)).sort((a, b) => new Date(a.created_at) - new Date(b.created_at));
      // same rule as the server: count from the first failure of the current billing period
      const times = fails.map(e => +new Date(e.created_at));
      if (failedContract.payment_failed_at && (!lastPaid || new Date(failedContract.payment_failed_at) > lastPaid)) times.push(+new Date(failedContract.payment_failed_at));
      let start = 0; times.sort((a, b) => a - b).forEach(t => { if (!start || t - start > RETRY_WINDOW_DAYS * 86400000) start = t; });
      const day = start ? Math.floor((Date.now() - start) / 86400000) : 0;
      const auto = failedContract.auto_retry !== false;
      r.failedContract = failedContract; r.failedDay = Math.max(1, day);
      r.status = "failed";
      r.autoRetry = auto;
      r.statusText = !auto ? "Failed — automatic retries off" : day > RETRY_WINDOW_DAYS ? "Failed — payment request sent" : `Failed — retrying day ${Math.max(1, day)} of ${RETRY_WINDOW_DAYS}`;
      r.next = { kind: "subscription", id: failedContract.id, ref: failedContract.contract_number || "Subscription", due: null, amount: money2(failedContract.recurring_amount), token: failedContract.status === "signed" ? failedContract.token : null, linkPage: "contract-sign.html", retry: auto };
    } else if (everyContractDead && !r.open.length) { r.status = "cancelled"; r.statusText = "Cancelled"; }
    else if (overdueItems.length) { r.status = "overdue"; r.statusText = `Overdue — ${dayDiff(today, overdueItems[0].due)} day${dayDiff(today, overdueItems[0].due) === 1 ? "" : "s"}`; }
    else if (r.next && dayDiff(r.next.due, today) <= DUE_SOON_DAYS) { r.status = "soon"; const n = dayDiff(r.next.due, today); r.statusText = n <= 0 ? "Due today" : `Due in ${n} day${n === 1 ? "" : "s"}`; }
    else if (undated.length && !r.next) { r.status = "awaiting"; r.statusText = "Awaiting payment"; r.next = undated[0]; }
    else if (r.contracts.length || r.invoices.length || paid.length) { r.status = "ok"; r.statusText = "Up to date"; }
    else { r.status = "none"; r.statusText = "No billing yet"; }
    r.undated = undated;
  }

  const list = [...rows.values()].filter(r => r.contracts.length || r.invoices.length || r.payments.length || r.client.status === "active");
  const order = { failed: 0, overdue: 1, soon: 2, awaiting: 3, ok: 4, none: 5, cancelled: 6 };
  list.sort((a, b) => (order[a.status] - order[b.status]) || String(a.client.name).localeCompare(String(b.client.name)));
  return {
    rows: list,
    overdue: list.filter(r => r.status === "overdue"),
    failed: list.filter(r => r.status === "failed"),
    soon: list.filter(r => r.soonItems.length && r.status !== "failed"),
    paidThisMonth: money2(payments.filter(real).filter(p => saDate(p.paid_at).slice(0, 7) === today.slice(0, 7)).reduce((s, p) => s + Number(p.amount), 0)),
  };
}

/* ---------------- WhatsApp reminder ---------------- */
function reminderMessage(row, item) {
  const first = String(row.client.name || "").split(/\s+/)[0] || "there";
  const link = item && item.token ? pageUrl(item.linkPage, { token: item.token }) : "";
  const sign = "\n\nThank you,\nL.C Digital Solution";
  if (row.status === "failed")
    return `Hi ${first}, your ${zar(item?.amount)} card payment for your subscription didn't go through. ${row.autoRetry === false ? "Please reply here and we'll send a secure link to pay or update your card." : "We'll keep retrying, but you can also update your card or pay now by replying here and we'll send a secure link."}${sign}`;
  if (item && item.due && item.due < saToday())
    return `Hi ${first}, a friendly reminder: your payment of ${zar(item.amount)} for ${item.ref} was due on ${longDate(item.due)}.${link ? ` You can pay securely here: ${link}` : ""}\n\nIf you've already paid, please ignore this message.${sign}`;
  if (item && item.due)
    return `Hi ${first}, a quick heads-up: your payment of ${zar(item.amount)} for ${item.ref} is due on ${longDate(item.due)}.${link ? ` You can pay securely here: ${link}` : ""}${sign}`;
  return `Hi ${first}, your payment of ${zar(item?.amount)} for ${item?.ref || "your agreement"} is still outstanding.${link ? ` You can pay securely here: ${link}` : ""}${sign}`;
}
function waUrl(row, item) {
  const p = waPhone(row.client.phone);
  return `https://wa.me/${p}?text=${encodeURIComponent(reminderMessage(row, item || row.next))}`;
}

/* ---------------- loading ---------------- */
async function loadBilling() {
  try {
    const [cl, co, inv, pay, ev] = await Promise.all([
      supabase.from("clients").select("*"),
      supabase.from("contracts").select("*"),
      supabase.from("invoices").select("*"),
      supabase.from("payments").select("*").order("paid_at", { ascending: false }),
      supabase.from("paystack_events").select("subscription_code,created_at").eq("event", "invoice.payment_failed"),
    ]);
    Object.assign(BILLING, { clients: cl.data || [], contracts: co.data || [], invoices: inv.data || [], payments: pay.data || [], failEvents: ev.data || [], loaded: true });
    const r = computeBilling(BILLING);
    Object.assign(BILLING, r);
    window.BILLING_PAID_MONTH_SET = true;
    const pm = document.getElementById("kpiPaidMonth"); if (pm) pm.textContent = zar(r.paidThisMonth);
    renderBilling(); renderBillingBanner();
    if (window.renderFinanceCharts) window.renderFinanceCharts();
  } catch (e) { console.warn("billing load failed", e); }
}
window.refreshBilling = (() => { let t; return () => { clearTimeout(t); t = setTimeout(loadBilling, 400); }; })();

/* ---------------- rendering ---------------- */
const STATUS_PILL = { ok: "pill-on", soon: "pill-soon", awaiting: "pill-soon", overdue: "pill-bad", failed: "pill-bad", cancelled: "pill-off", none: "pill-off" };

function lastPaymentCell(r) {
  if (!r.last) return '<span class="muted">No payments yet</span>';
  return `${esc(longDate(r.last.paid_at))}<br><span class="muted" style="font-size:.78rem">${zar(r.last.amount)} · ${esc(payMethodText(r.last))}</span>`;
}
function nextPaymentCell(r) {
  const n = r.next;
  if (!n) return r.status === "cancelled" ? '<span class="muted">—</span>' : '<span class="muted">Nothing due</span>';
  const when = r.status === "failed" ? (n.retry ? "Retrying" : "Failed, not retrying") : n.due ? longDate(n.due) : "When invoiced / on signing";
  return `${esc(when)}<br><span class="muted" style="font-size:.78rem">${zar(n.amount)} · ${esc(n.ref)}</span>`;
}

function renderBilling() {
  const tb = document.getElementById("billingBody");
  if (!tb) return;
  const q = billingSearch.toLowerCase().trim();
  const rows = BILLING.rows.filter(r => (billingFilter === "all" || r.status === billingFilter) &&
    (!q || `${r.client.name} ${r.client.company || ""} ${r.client.email || ""} ${r.client.phone || ""}`.toLowerCase().includes(q)));
  const tot = document.getElementById("billingTotals");
  if (tot) tot.innerHTML = `<span class="muted">${rows.length} client${rows.length === 1 ? "" : "s"}</span>`;
  if (!rows.length) { tb.innerHTML = `<tr><td colspan="6"><div class="empty-state"><i class="fas fa-wallet"></i><p>${BILLING.loaded ? "No clients match." : "Loading billing…"}</p></div></td></tr>`; return; }
  tb.innerHTML = rows.map(r => {
    const remind = ["overdue", "failed", "soon", "awaiting"].includes(r.status) && waPhone(r.client.phone);
    const item = r.status === "overdue" ? r.overdueItems[0] : r.status === "soon" ? (r.soonItems[0] || r.next) : r.next;
    return `<tr class="billing-row" data-key="${esc(r.key)}" tabindex="0" style="cursor:pointer">
      <td><strong>${esc(r.client.name)}</strong>${r.client.company ? `<br><span class="muted" style="font-size:.78rem">${esc(r.client.company)}</span>` : ""}</td>
      <td>${lastPaymentCell(r)}</td>
      <td><strong>${zar(r.totalPaid)}</strong></td>
      <td>${nextPaymentCell(r)}</td>
      <td><span class="pill ${STATUS_PILL[r.status]}">${esc(r.statusText)}</span></td>
      <td style="text-align:right;white-space:nowrap">
        <button class="icon-btn" title="Payment history" aria-label="Payment history" data-act="history"><i class="fas fa-clock-rotate-left"></i></button>
        ${remind ? `<a class="icon-btn" title="Remind via WhatsApp" aria-label="Remind via WhatsApp" target="_blank" rel="noopener" href="${waUrl(r, item)}" data-act="wa"><i class="fab fa-whatsapp"></i></a>` : ""}
      </td></tr>`;
  }).join("");
}

function renderBillingBanner() {
  const el = document.getElementById("billingBanner");
  const badge = document.getElementById("billingBadge");
  const bad = [...BILLING.failed, ...BILLING.overdue];
  const soon = BILLING.soon.filter(r => !bad.includes(r));
  if (badge) { badge.textContent = bad.length; badge.hidden = bad.length === 0; }
  if (!el) return;
  // invoices are already in "Who owes you" on the Today page, so this box only speaks up about the rest: card payments that failed and contract payments
  const isInv = (x) => BILLING.invoices.some(i => i.invoice_number === x.ref), next = soon.filter(r => r.soonItems.some(x => !isInv(x))), late = BILLING.overdue.filter(r => r.overdueItems.some(x => !isInv(x)));
  if (!late.length && !BILLING.failed.length && !next.length) { el.className = "billing-banner"; el.innerHTML = ""; return; }
  const line = (r, item, extra) => `<li><span><strong>${esc(r.client.name)}</strong> — ${esc(extra)}</span><span style="display:flex;gap:8px">
      ${waPhone(r.client.phone) ? `<a class="btn btn-ghost btn-sm" target="_blank" rel="noopener" href="${waUrl(r, item)}"><i class="fab fa-whatsapp"></i> Remind via WhatsApp</a>` : ""}
      <button class="btn btn-ghost btn-sm" data-open="${esc(r.key)}">View</button></span></li>`;
  let html = "";
  if (late.length || BILLING.failed.length) {
    const parts = [];
    if (late.length) parts.push(`${late.length} payment${late.length === 1 ? "" : "s"} overdue`);
    if (BILLING.failed.length) parts.push(`${BILLING.failed.length} renewal${BILLING.failed.length === 1 ? "" : "s"} failed`);
    html += `<div class="bb-head"><span class="bb-title"><i class="fas fa-triangle-exclamation"></i> ${parts.join(" · ")}</span><button class="btn btn-ghost btn-sm" data-goto-billing>See who paid</button></div><ul>` +
      BILLING.failed.map(r => line(r, r.next, `${zar(r.next?.amount)} subscription payment failed, ${r.statusText.replace("Failed — ", "")}`)).join("") +
      late.map(r => line(r, r.overdueItems.find(x => !isInv(x)), `${zar(r.overdueItems.find(x => !isInv(x)).amount)} for ${r.overdueItems.find(x => !isInv(x)).ref} was due ${longDate(r.overdueItems.find(x => !isInv(x)).due)}`)).join("") + `</ul>`;
  }
  el.className = "billing-banner show " + ((late.length + BILLING.failed.length) ? "red" : "amber");
  let amber = "";
  if (next.length) amber = `<div class="${(late.length + BILLING.failed.length) ? "" : "bb-head"}" style="${(late.length + BILLING.failed.length) ? "margin-top:14px;padding-top:12px;border-top:1px solid rgba(255,255,255,.12)" : ""}"><span class="bb-title" style="${(late.length + BILLING.failed.length) ? "color:#fbbf24" : ""}"><i class="fas fa-bell" style="color:#f59e0b"></i> ${next.length} payment${next.length === 1 ? "" : "s"} due within ${HEADS_UP_DAYS} days</span>${(late.length + BILLING.failed.length) ? "" : '<button class="btn btn-ghost btn-sm" data-goto-billing>See who paid</button>'}</div><ul>` +
    next.map(r => line(r, r.soonItems.find(x => !isInv(x)), `${zar(r.soonItems.find(x => !isInv(x)).amount)} for ${r.soonItems.find(x => !isInv(x)).ref} due ${longDate(r.soonItems.find(x => !isInv(x)).due)}`)).join("") + `</ul>`;
  el.innerHTML = html + amber;
}

/* ---------------- client history modal ---------------- */
function openClientBilling(key) {
  const r = BILLING.rows.find(x => x.key === key);
  if (!r) return;
  const pays = [...r.payments].sort((a, b) => new Date(b.paid_at) - new Date(a.paid_at));
  const ref = (p) => {
    const inv = BILLING.invoices.find(i => i.id === p.invoice_id), con = BILLING.contracts.find(c => c.id === (p.contract_id || inv?.contract_id));
    return inv ? `Invoice ${inv.invoice_number}` : con ? `Contract ${con.contract_number || ""}` : "";
  };
  document.getElementById("clientBillingBody").innerHTML = `
    <div class="flex-between" style="margin-bottom:12px;gap:10px;flex-wrap:wrap">
      <div><h3 style="margin:0">${esc(r.client.name)}</h3><span class="muted" style="font-size:.85rem">${esc([r.client.company, r.client.email, r.client.phone].filter(Boolean).join(" · "))}</span></div>
      <span class="pill ${STATUS_PILL[r.status]}">${esc(r.statusText)}</span>
    </div>
    <div class="contract-meta">
      <div><span class="muted">Total paid</span><br><strong>${zar(r.totalPaid)}</strong></div>
      <div><span class="muted">Last payment</span><br>${r.last ? `${esc(longDate(r.last.paid_at))}<br><span class="muted" style="font-size:.78rem">${zar(r.last.amount)} · ${esc(payMethodText(r.last))}</span>` : "—"}</div>
      <div><span class="muted">Next payment</span><br>${nextPaymentCell(r)}</div>
      <div><span class="muted">Open items</span><br>${r.open.length ? r.open.map(o => `${esc(o.ref)} — ${zar(o.amount)}${o.due ? " (" + esc(longDate(o.due)) + ")" : ""}`).join("<br>") : "None"}</div>
    </div>
    <h4 style="margin:18px 0 8px">Payment history</h4>
    <div class="table-scroll"><table class="data-table"><thead><tr><th>Date</th><th>Amount</th><th>Method</th><th>For</th><th>Receipt</th></tr></thead><tbody>
      ${pays.length ? pays.map(p => `<tr><td>${esc(longDateTime(p.paid_at))}</td><td><strong>${zar(p.amount)}</strong>${p.is_test ? ' <span class="pill pill-test">TEST</span>' : ""}</td><td>${esc(payMethodText(p))}</td><td>${esc(ref(p) || "—")}</td>
        <td>${p.receipt_number ? `<button class="btn btn-ghost btn-sm" data-receipt="${p.id}"><i class="fas fa-file-pdf"></i> ${esc(p.receipt_number)}</button>` : "—"}</td></tr>`).join("")
        : `<tr><td colspan="5"><div class="empty-state"><p>No payments yet.</p></div></td></tr>`}
    </tbody></table></div>
    ${waPhone(r.client.phone) && ["overdue", "failed", "soon", "awaiting"].includes(r.status) ? `<div style="margin-top:14px"><a class="btn btn-primary btn-sm" target="_blank" rel="noopener" href="${waUrl(r, r.status === "overdue" ? r.overdueItems[0] : r.next)}"><i class="fab fa-whatsapp"></i> Remind via WhatsApp</a></div>` : ""}`;
  openModal("clientBillingModal");
}

async function downloadReceipt(paymentId) {
  const p = BILLING.payments.find(x => x.id === paymentId);
  if (!p) return;
  const inv = BILLING.invoices.find(i => i.id === p.invoice_id);
  const con = BILLING.contracts.find(c => c.id === (p.contract_id || inv?.contract_id));
  const cl = BILLING.clients.find(c => c.id === p.client_id) || {};
  const forLabel = inv ? `Invoice ${inv.invoice_number}` : con ? `Contract ${con.contract_number || ""}` : "";
  const settings = typeof getBusinessSettings === "function" ? await getBusinessSettings() : {};
  await generateReceiptPDF(p, {
    client_name: cl.name || con?.client_name || inv?.client_name || "", client_email: cl.email || con?.client_email || inv?.client_email,
    client_phone: cl.phone || con?.client_phone || inv?.client_phone, for_label: forLabel,
    description: con?.service_description || (inv?.items?.[0]?.description) || forLabel || "Payment",
  }, settings);
}
window.downloadReceipt = downloadReceipt;

/* ---------------- email alert status ---------------- */
async function loadAlertEmailStatus() {
  const el = document.getElementById("alertEmailStatus");
  if (!el) return;
  try {
    const r = await callFn("billing-alerts", { status: true });
    el.innerHTML = r.email_configured
      ? `<span class="pill pill-on">Email alerts ON</span> <span class="muted">to ${esc(r.to)}</span>`
      : `<span class="pill pill-soon">Email not set up yet</span> <span class="muted">add your mailbox password (smtp_pass) in lc-app/config.php to switch on</span>`;
  } catch (e) { el.innerHTML = `<span class="pill pill-off">Email alerts not deployed</span>`; }
}

/* ---------------- wire-up ---------------- */
document.addEventListener("DOMContentLoaded", async () => {
  if (!document.querySelector('[data-tab-panel="billing"]')) return;
  const session = await requireAuth();
  if (!session) return;
  document.querySelector('[data-tab-target="billing"]')?.addEventListener("click", () => { loadBilling(); loadAlertEmailStatus(); });
  document.getElementById("billingSearch")?.addEventListener("input", (e) => { billingSearch = e.target.value; renderBilling(); });
  document.getElementById("billingFilter")?.addEventListener("change", (e) => { billingFilter = e.target.value; renderBilling(); });
  document.getElementById("billingRefreshBtn")?.addEventListener("click", loadBilling);
  document.getElementById("billingTestEmailBtn")?.addEventListener("click", async (ev) => {
    const b = ev.currentTarget, old = b.innerHTML; b.disabled = true; b.innerHTML = '<span class="spinner"></span> Sending…';
    try { const r = await callFn("billing-alerts", { test: true }); toast(r.email_configured ? (r.sent ? "Test email sent." : "Email failed: " + (r.error || "unknown")) : "Email isn't set up yet (smtp_pass missing in config.php)."); }
    catch (e) { alert("Couldn't send: " + e.message); } finally { b.disabled = false; b.innerHTML = old; }
  });
  document.getElementById("billingBody")?.addEventListener("click", (e) => {
    if (e.target.closest('[data-act="wa"]')) return;                      // let the WhatsApp link open
    const tr = e.target.closest("tr.billing-row"); if (tr) openClientBilling(tr.dataset.key);
  });
  document.getElementById("billingBody")?.addEventListener("keydown", (e) => { if (e.key === "Enter") { const tr = e.target.closest("tr.billing-row"); if (tr) openClientBilling(tr.dataset.key); } });
  document.getElementById("billingBanner")?.addEventListener("click", (e) => {
    const o = e.target.closest("[data-open]"); if (o) { document.querySelector('[data-tab-target="billing"]')?.click(); setTimeout(() => openClientBilling(o.dataset.open), 250); }
    if (e.target.closest("[data-goto-billing]")) document.querySelector('[data-tab-target="billing"]')?.click();
  });
  document.getElementById("closeClientBilling")?.addEventListener("click", () => closeModal("clientBillingModal"));
  document.getElementById("clientBillingBody")?.addEventListener("click", (e) => { const b = e.target.closest("[data-receipt]"); if (b) downloadReceipt(b.dataset.receipt); });
  await loadBilling();
  clearInterval(billingTimer); billingTimer = setInterval(loadBilling, 3 * 60 * 1000);
});
