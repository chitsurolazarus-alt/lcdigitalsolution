/* ==========================================================
   billing-common.js — helpers shared by the dashboard and the
   public contract / invoice pages. No DOM assumptions.
   ========================================================== */

/* R 1 234.56 (non-breaking spaces so amounts never wrap) */
function zar(n) {
  const v = Number(n) || 0;
  const [i, d] = Math.abs(v).toFixed(2).split(".");
  return (v < 0 ? "-" : "") + "R\u00A0" + i.replace(/\B(?=(\d{3})+(?!\d))/g, "\u00A0") + "." + d;
}
function esc(str) {
  if (str === null || str === undefined) return "";
  return String(str).replace(/[&<>"']/g, m => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[m]));
}
function r2(n) { return Math.round((Number(n) || 0) * 100) / 100; }
function isoToday() { return new Date().toLocaleDateString("en-CA", { timeZone: "Africa/Johannesburg" }); }   // SA date, also between midnight and 02:00
/* What the client must pay right now. Mirrors invoice_due() in lc-app/lib/bootstrap.php: a deposit counts only when it is less than the total. */
function invoiceDue(i) {
  const total = r2(i.total), paid = r2(i.amount_paid);
  let deposit = r2(i.deposit_amount); if (deposit <= 0 || deposit >= total) deposit = 0;
  const balance = Math.max(0, r2(total - paid)), isDeposit = deposit > 0 && paid + 0.005 < deposit;
  const now = isDeposit ? r2(deposit - paid) : balance;
  return { total, paid, deposit, balance, isDeposit, now, later: r2(balance - now) };
}
/* The invoice PDF is drawn by the server, so the one you download, the one the client downloads and the one that is emailed are identical. */
async function saveInvoicePdf(fn, body) {
  const r = await callFn(fn, body);
  const bin = atob(r.pdf_base64), bytes = new Uint8Array(bin.length);
  for (let k = 0; k < bin.length; k++) bytes[k] = bin.charCodeAt(k);
  const blob = new Blob([bytes], { type: "application/pdf" });
  await savePdf({
    output: () => blob,
    save: (name) => { const a = document.createElement("a"); a.href = URL.createObjectURL(blob); a.download = name; document.body.appendChild(a); a.click(); a.remove(); setTimeout(() => URL.revokeObjectURL(a.href), 60000); },
  }, r.filename);
}
/* "24 October 2026, 23:01 SAST" */
function longDateTime(s) {
  if (!s) return "";
  const d = new Date(s); if (isNaN(d)) return "";
  const date = d.toLocaleDateString("en-ZA", { day: "numeric", month: "long", year: "numeric", timeZone: "Africa/Johannesburg" });
  const time = d.toLocaleTimeString("en-ZA", { hour: "2-digit", minute: "2-digit", hour12: false, timeZone: "Africa/Johannesburg" });
  return `${date}, ${time} SAST`;
}
function longDate(s) {
  if (!s) return "";
  const d = new Date(s); if (isNaN(d)) return String(s);
  return d.toLocaleDateString("en-ZA", { day: "numeric", month: "long", year: "numeric", timeZone: "Africa/Johannesburg" });
}
function addMonthsISO(iso, n) {
  const d = new Date(iso + "T12:00:00"); d.setMonth(d.getMonth() + n); return d.toISOString().slice(0, 10);
}
/* Payment-terms wording that always agrees with the invoice's real due date.
   "…due within 7 days of the invoice date…" becomes "…due by 17 November 2026…". */
function effectiveTerms(terms, dueDate) {
  const t = String(terms || "").trim();
  if (!t || !dueDate) return t;
  const d = longDate(dueDate);
  const re = /(?:due\s+)?within\s+\d+\s+(?:calendar\s+|working\s+|business\s+)?days?(?:\s+(?:of|from|after)\s+(?:the\s+)?(?:invoice|issue)\s+date)?/i;
  if (re.test(t)) return t.replace(re, (m) => (/^due/i.test(m) ? "due by " : "by ") + d).replace(/\s{2,}/g, " ");
  return t;
}
/* Make a <canvas> signature pad behave: drawing with a mouse, finger or pen must never scroll the
   page, select text, or lose the stroke when the pointer drifts outside the box. */
function hardenSignatureCanvas(canvas) {
  if (!canvas || canvas._hardened) return;
  canvas._hardened = true;
  const st = canvas.style;
  st.touchAction = "none"; st.userSelect = "none"; st.webkitUserSelect = "none";
  st.webkitTouchCallout = "none"; st.cursor = "crosshair"; st.overscrollBehavior = "contain";
  const stop = (e) => { if (e.cancelable) e.preventDefault(); };
  canvas.addEventListener("pointerdown", (e) => {
    stop(e);
    try { canvas.setPointerCapture(e.pointerId); } catch (_) {}   // keep the stroke even if the pointer leaves the box
  });
  ["mousedown", "selectstart", "dragstart", "contextmenu"].forEach(t => canvas.addEventListener(t, stop));
  // Older touch browsers without pointer events: block the scroll gesture explicitly (non-passive).
  ["touchstart", "touchmove"].forEach(t => canvas.addEventListener(t, stop, { passive: false }));
  // Never let a wheel/trackpad scroll start *while a stroke is in progress*.
  let drawing = false;
  canvas.addEventListener("pointerdown", () => { drawing = true; });
  ["pointerup", "pointercancel", "lostpointercapture"].forEach(t => canvas.addEventListener(t, () => { drawing = false; }));
  canvas.addEventListener("wheel", (e) => { if (drawing) stop(e); }, { passive: false });
}
const INTERVAL_WORD = { hourly: "hour", daily: "day", weekly: "week", monthly: "month", quarterly: "quarter (three months)", biannually: "six months", annually: "year" };
const INTERVAL_ADV  = { monthly: "monthly", quarterly: "quarterly", annually: "annually" };

/* Absolute URL of a sibling page, e.g. pageUrl("contract-sign.html", {token}) */
function pageUrl(page, params) {
  const base = location.origin + location.pathname.replace(/[^/]*$/, page);
  const q = params ? "?" + new URLSearchParams(params).toString() : "";
  return base + q;
}

/* Call a server function (PHP on cPanel; these used to be Supabase Edge Functions).
   Admin pages are authorised by the HttpOnly session cookie. */
async function callFn(name, body) {
  const res = await fetch(`/api/fn.php?name=${encodeURIComponent(name)}`, {
    method: "POST", credentials: "same-origin",
    headers: { "Content-Type": "application/json", "X-LC-Request": "1" },
    body: JSON.stringify(body || {}),
  });
  let json = null; try { json = await res.json(); } catch (e) {}
  if (!res.ok || (json && json.error)) throw new Error((json && json.error) || `Function ${name} failed (${res.status})`);
  return json;
}

function paystackBadge(method) {
  return method === "paystack"
    ? '<span class="pill pill-on" title="Paystack payments are ON">Paystack ON</span>'
    : '<span class="pill pill-off" title="EFT only">Paystack OFF</span>';
}

function docStatusBadge(status) {
  const map = {
    draft: ["st-draft", "Draft"], sent: ["st-sent", "Sent"], viewed: ["st-viewed", "Viewed"],
    signed: ["st-signed", "Signed"], imported: ["st-viewed", "From Paystack"], paid: ["st-paid", "Paid"], partially_paid: ["st-partial", "Partially paid"],
    overdue: ["st-overdue", "Overdue"], cancelled: ["st-cancelled", "Cancelled"],
  };
  const [cls, label] = map[status] || ["st-draft", status || "—"];
  return `<span class="status-badge ${cls}">${esc(label)}</span>`;
}

/* ---- cached lookups ---- */
let _catalogue = null;
async function loadCatalogue(force) {
  if (_catalogue && !force) return _catalogue;
  const { data } = await supabase.from("graphic_design_services")
    .select("id,category,title,description,starting_price,default_interval,is_visible")
    .eq("is_visible", true).order("sort_order");
  _catalogue = data || [];
  return _catalogue;
}
async function loadActiveClients() {
  const { data } = await supabase.from("clients").select("*").eq("status", "active").order("name");
  return data || [];
}

async function logAudit(action, targetType, targetId, reason, detail) {
  try {
    const { data } = await supabase.auth.getUser();
    await supabase.from("admin_audit").insert({
      actor: data?.user?.email || null, action, target_type: targetType, target_id: String(targetId || ""),
      reason: reason || null, detail: detail || null,
    });
  } catch (e) { console.warn("audit failed", e); }
}

/* SHA-256 hex of a string (browser) */
async function sha256Hex(text) {
  const buf = await crypto.subtle.digest("SHA-256", new TextEncoder().encode(text));
  return [...new Uint8Array(buf)].map(b => b.toString(16).padStart(2, "0")).join("");
}

/* TEST MODE banner across the admin dashboard while test keys are in use */
function showTestBanner() {
  if (PAYSTACK_MODE === "live" || document.getElementById("testBanner")) return;
  const el = document.createElement("div");
  el.id = "testBanner"; el.className = "test-banner";
  el.textContent = PAYSTACK_PUBLIC_KEY
    ? "TEST MODE — Paystack test keys in use. No real money moves."
    : "TEST MODE — no Paystack key set yet. Payments are off until you add one.";
  document.body.prepend(el);
}
