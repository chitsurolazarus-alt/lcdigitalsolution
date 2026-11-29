/* ==========================================================
   Monthly invoices by email (dashboard → "Monthly Invoices").
   Each row in recurring_invoices is one client's billing profile. The daily
   server job (lc-app/cron.php) creates + emails the invoice on next_run_date.
   ========================================================== */

let RI_ROWS = [];
let RI_EDIT = null;
let RI_SETTINGS = {};
const RI_EVERY = { monthly: "Month", quarterly: "3 months", annually: "Year" };

document.addEventListener("DOMContentLoaded", async () => {
  if (!document.getElementById("riTable")) return;
  const session = await requireAuth();
  if (!session) return;
  document.getElementById("riAddBtn")?.addEventListener("click", () => openRiModal());
  document.getElementById("closeRiModal")?.addEventListener("click", () => closeModal("riModal"));
  document.getElementById("riAddItem")?.addEventListener("click", () => { addRiItem(); riRecalc(); });
  document.getElementById("riForm")?.addEventListener("submit", saveRi);
  document.getElementById("riSearch")?.addEventListener("input", renderRi);
  document.getElementById("riFilter")?.addEventListener("change", renderRi);
  document.getElementById("riRunDueBtn")?.addEventListener("click", runDueNow);
  document.getElementById("riSettingsForm")?.addEventListener("submit", saveRiSettings);
  document.getElementById("riTestEmail")?.addEventListener("click", async () => {
    try { const r = await callFn("email-test", {}); toast(r.sent ? "Test email sent — check your inbox." : "Email failed: " + (r.error || "unknown")); }
    catch (e) { toast("Email failed: " + e.message); }
  });
  document.getElementById("riContractSelect")?.addEventListener("change", onRiContractPick);
  document.getElementById("riClientSelect")?.addEventListener("change", onRiClientPick);
  document.querySelector('[data-tab-target="recurring"]')?.addEventListener("click", () => setTimeout(loadRi, 30));
  loadRi();
});

async function loadRi() {
  const [{ data, error }, st, bs] = await Promise.all([
    supabase.from("recurring_invoices").select("*").order("next_run_date"),
    callFn("email-status", {}).catch(() => null),
    supabase.from("business_settings").select("*").eq("id", 1).maybeSingle(),
  ]);
  RI_SETTINGS = bs.data || {};
  const tb = document.getElementById("riTableBody");
  if (error) { tb.innerHTML = `<tr><td colspan="7"><div class="empty-state"><p>${esc(error.message)}</p></div></td></tr>`; return; }
  RI_ROWS = data || [];
  renderRi();
  renderRiStatus(st);
  fillRiSettings();
}

function renderRiStatus(st) {
  const el = document.getElementById("riEmailStatus");
  if (!el) return;
  if (st?.from) document.getElementById("riFromEmail").textContent = st.from;
  const mail = !st ? '<span class="pill pill-warn">Unknown</span>' : st.email_configured
    ? '<span class="pill pill-on">Email ON</span>'
    : '<span class="pill pill-soon">Email not set up</span> <span class="muted">add your mailbox password (smtp_pass) to lc-app/config.php</span>';
  const c = st?.last_cron;
  const cron = c ? `<span class="muted">Daily job last ran ${esc(longDateTime(c.at))} — ${esc(c.status)}${c.message ? ": " + esc(c.message) : ""}</span>`
    : '<span class="muted">The daily job hasn\'t run yet (it runs every morning at 07:00).</span>';
  const due = RI_ROWS.filter(r => r.active && r.next_run_date <= isoToday()).length;
  el.innerHTML = `${mail} ${cron}${due ? ` <span class="pill pill-warn">${due} due today</span>` : ""}`;
}

function riStatus(r) {
  if (!r.active) return r.end_date && r.next_run_date > r.end_date ? '<span class="pill pill-off">Finished</span>' : '<span class="pill pill-off">Paused</span>';
  if (r.last_error) return '<span class="pill pill-warn">Check</span>';
  return '<span class="pill pill-on">Active</span>';
}

function renderRi() {
  const tb = document.getElementById("riTableBody");
  if (!tb) return;
  const q = (document.getElementById("riSearch")?.value || "").toLowerCase().trim();
  const f = document.getElementById("riFilter")?.value || "";
  const rows = RI_ROWS.filter(r => (!q || `${r.client_name} ${r.client_company || ""} ${r.client_email}`.toLowerCase().includes(q))
    && (!f || (f === "active" ? r.active : !r.active)));
  if (!RI_ROWS.length) { tb.innerHTML = `<tr><td colspan="7"><div class="empty-state"><i class="fas fa-calendar-check"></i><p>No monthly billing yet. Tap “Add client billing”, or open a signed contract and tap the calendar icon.</p></div></td></tr>`; return; }
  if (!rows.length) { tb.innerHTML = `<tr><td colspan="7"><div class="empty-state"><i class="fas fa-search"></i><p>Nothing matches.</p></div></td></tr>`; return; }
  tb.innerHTML = rows.map(r => `<tr>
      <td><strong>${esc(r.client_name)}</strong>${r.is_test ? ' <span class="pill pill-test">TEST</span>' : ""}<br><span class="muted" style="font-size:.78rem">${esc(r.client_email)}${r.cc_emails ? " +CC" : ""}</span></td>
      <td>${zar(r.amount)}<br><span class="muted" style="font-size:.75rem">${r.payment_method === "paystack" ? "Paystack link" : "EFT"}</span></td>
      <td>${RI_EVERY[r.billing_interval] || r.billing_interval}<br><span class="muted" style="font-size:.75rem">on day ${r.bill_day}</span></td>
      <td>${r.active ? esc(longDate(r.next_run_date)) : "—"}</td>
      <td class="muted">${r.last_run_at ? esc(longDate(r.last_run_at)) : "Not yet"}${r.last_error ? `<span class="ri-err">${esc(r.last_error)}</span>` : ""}</td>
      <td>${riStatus(r)}</td>
      <td style="text-align:right;white-space:nowrap">
        <button class="icon-btn" title="Send this month's invoice now" aria-label="Send invoice now" onclick="riSendNow('${r.id}')"><i class="fas fa-paper-plane"></i></button>
        <button class="icon-btn" title="Edit" aria-label="Edit billing" onclick="openRiModal('${r.id}')"><i class="fas fa-pen"></i></button>
        <button class="icon-btn" title="${r.active ? "Pause" : "Resume"}" aria-label="${r.active ? "Pause" : "Resume"}" onclick="riToggle('${r.id}')"><i class="fas fa-${r.active ? "pause" : "play"}"></i></button>
        <button class="icon-btn icon-btn-danger" title="Delete" aria-label="Delete billing" onclick="riDelete('${r.id}')"><i class="fas fa-trash"></i></button>
      </td></tr>`).join("");
}

/* ---------- modal ---------- */
function addRiItem(it) {
  const wrap = document.getElementById("riItems");
  const row = document.createElement("div");
  row.className = "inv-item";
  row.innerHTML = `
    <div class="inv-main"><input type="text" class="ri-desc" placeholder="e.g. Website hosting & care – {{period}}" maxlength="300" aria-label="Description"></div>
    <input type="number" class="inv-qty ri-qty" min="0" step="1" value="1" aria-label="Quantity">
    <input type="number" class="inv-price ri-price" min="0" step="0.01" placeholder="0.00" aria-label="Unit price">
    <span class="inv-line-total ri-line">R 0.00</span>
    <button type="button" class="inv-item-remove" title="Remove line" aria-label="Remove line"><i class="fas fa-trash"></i></button>`;
  if (it) { row.querySelector(".ri-desc").value = it.description || ""; row.querySelector(".ri-qty").value = it.quantity ?? 1; row.querySelector(".ri-price").value = it.unit_price ?? ""; }
  row.querySelectorAll("input").forEach(i => i.addEventListener("input", riRecalc));
  row.querySelector(".inv-item-remove").addEventListener("click", () => { row.remove(); riRecalc(); });
  wrap.appendChild(row);
}
function riItems() {
  return [...document.querySelectorAll("#riItems .inv-item")].map(r => ({
    description: r.querySelector(".ri-desc").value.trim(),
    quantity: parseFloat(r.querySelector(".ri-qty").value) || 0,
    unit_price: parseFloat(r.querySelector(".ri-price").value) || 0,
  })).filter(i => i.description || i.unit_price);
}
function riRecalc() {
  let sub = 0;
  document.querySelectorAll("#riItems .inv-item").forEach(r => {
    const t = (parseFloat(r.querySelector(".ri-qty").value) || 0) * (parseFloat(r.querySelector(".ri-price").value) || 0);
    r.querySelector(".ri-line").textContent = zar(t); sub += t;
  });
  const vatOn = !!RI_SETTINGS.vat_enabled, pct = vatOn ? Number(RI_SETTINGS.vat_percent) || 0 : 0;
  document.getElementById("riTotal").textContent = zar(sub + sub * pct / 100);
  document.getElementById("riVatNote").textContent = vatOn ? `(incl. ${pct}% VAT)` : "";
  return Math.round(sub * 100) / 100;
}

async function openRiModal(id, prefill) {
  RI_EDIT = id ? RI_ROWS.find(r => r.id === id) : null;
  const f = document.getElementById("riForm");
  f.reset();
  document.getElementById("riFormError").style.display = "none";
  document.getElementById("riModalTitle").textContent = RI_EDIT ? "Edit client billing" : "Add client billing";
  document.getElementById("riItems").innerHTML = "";
  const r = RI_EDIT || prefill || {};
  ["client_name", "client_email", "cc_emails", "client_company", "client_phone", "client_address", "notes"].forEach(k => { f[k].value = r[k] || ""; });
  f.billing_interval.value = r.billing_interval || "monthly";
  f.payment_method.value = r.payment_method || "eft";
  f.next_run_date.value = r.next_run_date || nextFirstOfMonth();
  f.end_date.value = r.end_date || "";
  f.due_days.value = r.due_days ?? "";
  f.active.checked = RI_EDIT ? !!RI_EDIT.active : true;
  (r.items && r.items.length ? r.items : [{ description: "", quantity: 1, unit_price: r.amount || "" }]).forEach(addRiItem);
  riRecalc();
  await Promise.all([fillClientSelect("riClientSelect", r.client_id || null), fillRiContracts(r.contract_id || null)]);
  f.dataset.clientId = r.client_id || "";
  f.dataset.contractId = r.contract_id || "";
  openModal("riModal");
}
function nextFirstOfMonth() { const d = new Date(); return new Date(Date.UTC(d.getFullYear(), d.getMonth() + 1, 1)).toISOString().slice(0, 10); }

async function fillRiContracts(selectedId) {
  const sel = document.getElementById("riContractSelect");
  const { data } = await supabase.from("contracts").select("*").eq("status", "signed").order("signed_at", { ascending: false });
  sel._contracts = data || [];
  sel.innerHTML = '<option value="">— None, enter details below —</option>' + (data || []).map(c =>
    `<option value="${c.id}" ${c.id === selectedId ? "selected" : ""}>${esc(c.client_name)} — ${esc(c.contract_number || "")} (${zar(c.billing_type === "recurring" ? c.recurring_amount : c.total_amount)})</option>`).join("");
}
function contractPrefill(c) {
  const amt = Number(c.billing_type === "recurring" ? c.recurring_amount : c.total_amount) || 0;
  return {
    contract_id: c.id, client_id: c.client_id, client_name: c.client_name, client_email: c.client_email || c.signed_email || "",
    client_phone: c.client_phone || "", client_company: c.client_company || "", client_address: c.client_address || "",
    billing_interval: c.billing_interval || "monthly", payment_method: "eft", amount: amt,
    items: [{ description: `${c.service_description || "Services"} – {{period}}`, quantity: 1, unit_price: amt }],
  };
}
function onRiContractPick(e) {
  const c = (e.target._contracts || []).find(x => x.id === e.target.value);
  const f = document.getElementById("riForm");
  f.dataset.contractId = c ? c.id : "";
  if (!c) return;
  const p = contractPrefill(c);
  ["client_name", "client_email", "client_company", "client_phone", "client_address"].forEach(k => { f[k].value = p[k] || ""; });
  f.billing_interval.value = p.billing_interval;
  if (p.client_id) f.dataset.clientId = p.client_id;
  document.getElementById("riItems").innerHTML = ""; p.items.forEach(addRiItem); riRecalc();
}
function onRiClientPick(e) {
  const c = (e.target._clients || []).find(x => x.id === e.target.value);
  const f = document.getElementById("riForm");
  if (!c) return;
  f.dataset.clientId = c.id;
  f.client_name.value = c.name || ""; f.client_email.value = c.email || ""; f.client_phone.value = c.phone || "";
  f.client_company.value = c.company || ""; f.client_address.value = c.address || "";
}

/* Called from the contracts table / contract view for an already-signed contract */
async function billContractMonthly(contractId) {
  const existing = RI_ROWS.find(r => r.contract_id === contractId);
  if (existing) { document.querySelector('[data-tab-target="recurring"]')?.click(); return openRiModal(existing.id); }
  const { data: c } = await supabase.from("contracts").select("*").eq("id", contractId).maybeSingle();
  if (!c) return alert("Couldn't load that contract.");
  if (c.billing_type === "recurring" && c.payment_method === "paystack" && ["active", "non-renewing", "attention"].includes(c.subscription_status)) {
    if (!confirm("This client already pays by Paystack card subscription. If you also email them invoices they could be billed twice.\n\nCancel the Paystack subscription first (Payments tab) unless you're sure. Continue anyway?")) return;
  }
  document.querySelector('[data-tab-target="recurring"]')?.click();
  openRiModal(null, contractPrefill(c));
}

function riError(m) { const el = document.getElementById("riFormError"); el.textContent = m; el.style.display = "block"; }

async function saveRi(e) {
  e.preventDefault();
  const f = e.target;
  const items = riItems();
  const name = f.client_name.value.trim(), email = f.client_email.value.trim();
  if (!name) return riError("Client name is required.");
  if (!/^\S+@\S+\.\S+$/.test(email)) return riError("Enter the client's email address — that's where the invoice goes.");
  const cc = f.cc_emails.value.split(",").map(s => s.trim()).filter(Boolean);
  if (cc.some(x => !/^\S+@\S+\.\S+$/.test(x))) return riError("One of the CC addresses doesn't look right. Separate several with commas.");
  if (!items.length) return riError("Add at least one line with a price.");
  const amount = riRecalc();
  if (!(amount > 0)) return riError("The invoice amount must be more than R0.");
  const start = f.next_run_date.value;
  if (!start) return riError("Choose the date the first invoice should go out.");
  if (f.end_date.value && f.end_date.value < start) return riError("The stop date is before the first invoice date.");
  const btn = document.getElementById("riSave"); btn.disabled = true; btn.innerHTML = '<span class="spinner"></span> Saving…';
  try {
    const clientId = await ensureClient({ name, email, phone: f.client_phone.value.trim(), company: f.client_company.value.trim(), address: f.client_address.value.trim() }, f.dataset.clientId || null);
    const payload = {
      client_id: clientId, contract_id: f.dataset.contractId || document.getElementById("riContractSelect").value || null,
      client_name: name, client_email: email, cc_emails: cc.join(", ") || null,
      client_phone: f.client_phone.value.trim() || null, client_company: f.client_company.value.trim() || null, client_address: f.client_address.value.trim() || null,
      items, amount, billing_interval: f.billing_interval.value, bill_day: Number(start.slice(8, 10)), next_run_date: start,
      end_date: f.end_date.value || null, due_days: f.due_days.value === "" ? null : Number(f.due_days.value),
      payment_method: f.payment_method.value, notes: f.notes.value.trim() || null, active: f.active.checked, last_error: null,
    };
    const q = RI_EDIT ? supabase.from("recurring_invoices").update(payload).eq("id", RI_EDIT.id) : supabase.from("recurring_invoices").insert(payload);
    const { error } = await q;
    if (error) throw error;
    await logAudit(RI_EDIT ? "recurring_updated" : "recurring_created", "recurring_invoice", RI_EDIT?.id || clientId, null, { amount, start });
    closeModal("riModal");
    await loadRi();
    toast(start <= isoToday() && payload.active ? "Saved. The first invoice is due today — tap the send icon to email it now, or it goes out with the next morning run." : `Saved. The first invoice will be emailed on ${longDate(start)}.`);
  } catch (ex) { riError("Couldn't save: " + ex.message); }
  finally { btn.disabled = false; btn.textContent = "Save"; }
}

async function riSendNow(id) {
  const r = RI_ROWS.find(x => x.id === id);
  if (!r) return;
  if (!r.active) return toast("This billing is paused. Resume it first.");
  const when = r.next_run_date > isoToday() ? ` (this is early — it was set for ${longDate(r.next_run_date)}; the next one will then move a ${RI_EVERY[r.billing_interval]?.toLowerCase() || "month"} later)` : "";
  if (!confirm(`Create and email the invoice for ${zar(r.amount)} to ${r.client_email} now${when}?`)) return;
  try {
    const out = await callFn("recurring-run", { id, dry: false });
    const res = (out.results || [])[0] || {};
    toast(res.action === "invoiced" ? (res.emailed ? `Invoice ${res.invoice_number} emailed.` : `Invoice ${res.invoice_number} created, but the email failed: ${res.email_error}`) : res.error || "Nothing was sent.");
    await loadRi();
    if (typeof loadInvoices === "function") loadInvoices();
  } catch (e) { toast("Failed: " + e.message); }
}

async function runDueNow() {
  try {
    const pre = await callFn("recurring-run", { dry: true });
    const due = (pre.results || []).filter(r => r.action === "would_invoice");
    if (!due.length) return toast("Nothing is due today.");
    if (!confirm(`Email ${due.length} invoice(s) now?\n\n` + due.map(d => `• ${d.client} — ${zar(d.amount)}`).join("\n"))) return;
    const out = await callFn("recurring-run", { dry: false });
    const made = (out.results || []).filter(r => r.action === "invoiced");
    const failed = made.filter(r => !r.emailed).length;
    toast(`${made.length} invoice(s) created${failed ? `, ${failed} email(s) failed — see the table` : " and emailed"}.`);
    await loadRi();
    if (typeof loadInvoices === "function") loadInvoices();
  } catch (e) { toast("Failed: " + e.message); }
}

async function riToggle(id) {
  const r = RI_ROWS.find(x => x.id === id); if (!r) return;
  const patch = { active: !r.active };
  if (!r.active && r.next_run_date < isoToday()) {
    // resuming after a pause: don't back-bill the missed months
    const d = new Date(r.next_run_date + "T12:00:00Z"), step = { monthly: 1, quarterly: 3, annually: 12 }[r.billing_interval] || 1;
    while (d.toISOString().slice(0, 10) < isoToday()) d.setUTCMonth(d.getUTCMonth() + step);
    patch.next_run_date = d.toISOString().slice(0, 10);
  }
  const { error } = await supabase.from("recurring_invoices").update(patch).eq("id", id);
  if (error) return toast(error.message);
  await logAudit(patch.active ? "recurring_resumed" : "recurring_paused", "recurring_invoice", id);
  loadRi();
}

async function riDelete(id) {
  const r = RI_ROWS.find(x => x.id === id); if (!r) return;
  if (!confirm(`Stop emailing invoices to ${r.client_name} and delete this billing? Invoices already sent are kept.`)) return;
  const { error } = await supabase.from("recurring_invoices").delete().eq("id", id);
  if (error) return toast(error.message);
  await logAudit("recurring_deleted", "recurring_invoice", id, null, { client: r.client_name });
  loadRi();
}

/* ---------- email wording ---------- */
function fillRiSettings() {
  const f = document.getElementById("riSettingsForm"); if (!f) return;
  f.invoice_email_subject.value = RI_SETTINGS.invoice_email_subject || "";
  f.invoice_email_message.value = RI_SETTINGS.invoice_email_message || "";
  f.invoice_due_days.value = RI_SETTINGS.invoice_due_days ?? 7;
  f.invoice_bcc_self.checked = RI_SETTINGS.invoice_bcc_self !== false;
}
async function saveRiSettings(e) {
  e.preventDefault();
  const f = e.target, st = document.getElementById("riSettingsStatus");
  const { error } = await supabase.from("business_settings").update({
    invoice_email_subject: f.invoice_email_subject.value.trim() || null, invoice_email_message: f.invoice_email_message.value.trim() || null,
    invoice_due_days: Math.max(0, Math.min(90, parseInt(f.invoice_due_days.value, 10) || 7)), invoice_bcc_self: f.invoice_bcc_self.checked,
  }).eq("id", 1);
  st.textContent = error ? "Save failed" : "Saved ✓"; st.className = "settings-status " + (error ? "error" : "saved");
}

/* ---------- one-off: email any invoice (used by the Invoices table) ---------- */
async function emailInvoice(id) {
  const inv = (typeof INVOICES !== "undefined" ? INVOICES : []).find(x => x.id === id);
  if (!inv) return;
  if (!inv.client_email) return toast("This invoice has no client email. Edit it and add one first.");
  const again = inv.emailed_at ? `\n\nIt was already emailed on ${longDate(inv.emailed_at)}.` : "";
  if (!confirm(`Email invoice ${inv.invoice_number} (${zar(inv.total)}) to ${inv.client_email}?${inv.status === "draft" ? "\nIt will be marked as Sent." : ""}${again}`)) return;
  try {
    const r = await callFn("send-invoice", { invoice_id: id });
    toast(r.sent ? `Invoice emailed to ${r.to.join(", ")}.` : `Email failed: ${r.error}`);
    if (typeof loadInvoices === "function") loadInvoices();
  } catch (e) { toast("Email failed: " + e.message); }
}

/* ---------- change password (Settings tab) ---------- */
document.addEventListener("DOMContentLoaded", () => {
  document.getElementById("pwForm")?.addEventListener("submit", async (e) => {
    e.preventDefault();
    const f = e.target, err = document.getElementById("pwError");
    err.style.display = "none";
    const r = await supabase.auth.changePassword(f.current.value, f.next.value);
    if (r.error) { err.textContent = r.error.message; err.style.display = "block"; return; }
    f.reset(); toast("Password updated.");
  });
});
