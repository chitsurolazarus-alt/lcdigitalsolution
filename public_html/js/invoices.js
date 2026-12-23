/* ==========================================================
   Invoices — admin dashboard (list, editor, payments, links).
   Uses the shared anon+session client from js/supabase-client.js.
   PDF drawing lives in js/legacy-pdf.js (replaced in Phase 5b).
   ========================================================== */

let INVOICES = [];
let editingInvoiceId = null;
let BUSINESS = null;
let paymentInvoiceId = null;

document.addEventListener("DOMContentLoaded", async () => {
  const session = await requireAuth();
  if (!session) return;
  showTestBanner();
  setupInvoiceUI();
  await loadInvoices();
});

/* ---------- LOAD ---------- */
async function getBusinessSettings(force) {
  if (BUSINESS && !force) return BUSINESS;
  const { data } = await supabase.from("business_settings").select("*").eq("id", 1).maybeSingle();
  BUSINESS = data || {};
  return BUSINESS;
}

/* A sent / partly-paid invoice past its due date is overdue. */
function effectiveInvoiceStatus(inv) {
  if ((inv.status === "sent" || inv.status === "partially_paid") && inv.due_date && inv.due_date < isoToday()) return "overdue";
  return inv.status;
}
function invoiceBalance(inv) { return Math.max(0, r2((Number(inv.total) || 0) - (Number(inv.amount_paid) || 0))); }

async function loadInvoices() {
  const tbody = document.getElementById("invoiceTableBody");
  if (tbody) tbody.innerHTML = `<tr><td colspan="8"><div class="empty-state"><i class="fas fa-spinner fa-spin"></i><p>Loading…</p></div></td></tr>`;
  const { data, error } = await supabase.from("invoices").select("*").order("created_at", { ascending: false });
  if (error) {
    console.error(error);
    if (tbody) tbody.innerHTML = `<tr><td colspan="8"><div class="empty-state"><i class="fas fa-triangle-exclamation"></i><p>Couldn't load invoices.</p></div></td></tr>`;
    return;
  }
  INVOICES = data || [];
  if (window.refreshBilling) refreshBilling();
  // persist overdue so filters / reports agree
  INVOICES.filter(i => effectiveInvoiceStatus(i) === "overdue" && i.status !== "overdue").forEach(i => {
    supabase.from("invoices").update({ status: "overdue" }).eq("id", i.id).then(() => {});
    i.status = "overdue";
  });
  renderInvoices();
  updateFinanceKPIs();
}

function renderInvoices() {
  const tbody = document.getElementById("invoiceTableBody");
  if (!tbody) return;
  const q = (document.getElementById("invoiceSearch")?.value || "").toLowerCase().trim();
  const f = document.getElementById("invoiceStatusFilter")?.value || "";
  const rows = INVOICES.filter(inv => {
    const matchQ = !q || (inv.client_name || "").toLowerCase().includes(q) || (inv.invoice_number || "").toLowerCase().includes(q);
    const matchF = !f || effectiveInvoiceStatus(inv) === f;
    return matchQ && matchF;
  });
  if (!INVOICES.length) {
    tbody.innerHTML = `<tr><td colspan="8"><div class="empty-state"><i class="fas fa-file-invoice"></i><p>No invoices yet — create your first one.</p></div></td></tr>`;
    return;
  }
  if (!rows.length) {
    tbody.innerHTML = `<tr><td colspan="8"><div class="empty-state"><i class="fas fa-search"></i><p>No invoices match your filter.</p></div></td></tr>`;
    return;
  }
  tbody.innerHTML = rows.map(inv => {
    const st = effectiveInvoiceStatus(inv);
    const open = st !== "paid" && st !== "cancelled";
    return `
    <tr>
      <td><strong>${esc(inv.invoice_number)}</strong>${inv.is_test ? ' <span class="pill pill-test">TEST</span>' : ""}</td>
      <td>${esc(inv.client_name)}${inv.client_company ? `<br><span class="muted" style="font-size:.78rem">${esc(inv.client_company)}</span>` : ""}</td>
      <td>${zar(inv.total)}</td>
      <td>${zar(invoiceBalance(inv))}${open && invoiceDue(inv).isDeposit ? `<br><span class="muted" style="font-size:.78rem">Deposit ${zar(invoiceDue(inv).now)} due</span>` : ""}</td>
      <td>${docStatusBadge(st)}</td>
      <td>${paystackBadge(inv.payment_method)}</td>
      <td class="muted">${esc(longDate(inv.issue_date))}${inv.emailed_at ? `<span class="inv-emailed"><i class="fas fa-envelope"></i> Emailed ${esc(longDate(inv.emailed_at))}</span>` : inv.last_email_error ? `<span class="ri-err">Email failed</span>` : ""}</td>
      <td style="text-align:right;white-space:nowrap">
        <button class="icon-btn" title="View" aria-label="View invoice" onclick="viewInvoice('${inv.id}')"><i class="fas fa-eye"></i></button>
        ${st !== "cancelled" ? `<button class="icon-btn" title="Email to client" aria-label="Email invoice to client" onclick="emailInvoice('${inv.id}')"><i class="fas fa-paper-plane"></i></button>` : ""}
        <button class="icon-btn" title="Edit" aria-label="Edit invoice" onclick="openInvoiceModal('${inv.id}')"><i class="fas fa-pen"></i></button>
        <button class="icon-btn" title="Download PDF" aria-label="Download PDF" onclick="downloadInvoicePDF('${inv.id}')"><i class="fas fa-file-pdf"></i></button>
        <button class="icon-btn" title="Copy client link" aria-label="Copy client link" onclick="copyInvoiceLink('${inv.id}')"><i class="fas fa-link"></i></button>
        ${open ? `<button class="icon-btn" title="Record a payment" aria-label="Record payment" onclick="openPaymentModal('${inv.id}')"><i class="fas fa-coins"></i></button>` : ""}
        ${open ? `<button class="icon-btn" title="Mark as Paid" aria-label="Mark as paid" onclick="markInvoicePaid('${inv.id}')"><i class="fas fa-check"></i></button>` : ""}
        <button class="icon-btn icon-btn-danger" title="Delete" aria-label="Delete invoice" onclick="deleteInvoice('${inv.id}')"><i class="fas fa-trash"></i></button>
      </td>
    </tr>`;
  }).join("");
}

function updateFinanceKPIs() {
  const outEl = document.getElementById("kpiOutstanding");
  const paidEl = document.getElementById("kpiPaidMonth");
  if (!outEl || !paidEl) return;
  const now = new Date(), y = now.getFullYear(), m = now.getMonth();
  let outstanding = 0, paidMonth = 0;
  INVOICES.forEach(inv => {
    const st = effectiveInvoiceStatus(inv);
    if (["sent", "overdue", "partially_paid"].includes(st)) outstanding += invoiceBalance(inv);
    if (st === "paid") {
      const d = new Date(inv.updated_at || inv.created_at);
      if (d.getFullYear() === y && d.getMonth() === m) paidMonth += Number(inv.total) || 0;
    }
  });
  outEl.textContent = zar(outstanding);
  if (!window.BILLING_PAID_MONTH_SET) paidEl.textContent = zar(paidMonth);   // billing.js overrides this with real payments
}

/* ---------- UI WIRING ---------- */
function setupInvoiceUI() {
  document.getElementById("addInvoiceBtn")?.addEventListener("click", () => openInvoiceModal(null));
  document.getElementById("addInvoiceItemBtn")?.addEventListener("click", () => addInvoiceItemRow());
  document.getElementById("closeInvoiceModal")?.addEventListener("click", () => closeModal("invoiceModal"));
  document.getElementById("closeInvoiceView")?.addEventListener("click", () => closeModal("invoiceViewModal"));
  document.getElementById("closePaymentModal")?.addEventListener("click", () => closeModal("paymentModal"));
  document.getElementById("invoiceSearch")?.addEventListener("input", renderInvoices);
  document.getElementById("invoiceStatusFilter")?.addEventListener("change", renderInvoices);
  document.getElementById("invoiceForm")?.addEventListener("submit", saveInvoice);
  document.getElementById("paymentForm")?.addEventListener("submit", savePayment);
  ["invVatPercent", "invDiscount", "invDiscountType", "invDeposit"].forEach(id =>
    document.getElementById(id)?.addEventListener("input", recalculateInvoiceTotals));
  document.getElementById("invDiscountType")?.addEventListener("change", recalculateInvoiceTotals);
  document.getElementById("invClientSelect")?.addEventListener("change", onInvoiceClientPick);
  document.getElementById("invDepositHalf")?.addEventListener("click", () => {
    document.getElementById("invDeposit").value = r2(recalculateInvoiceTotals().total / 2); recalculateInvoiceTotals();
  });
}

async function fillClientSelect(selectId, selectedId) {
  const sel = document.getElementById(selectId);
  if (!sel) return [];
  const clients = await loadActiveClients();
  const first = sel.options[0].outerHTML;
  sel.innerHTML = first + clients.map(c =>
    `<option value="${c.id}" ${c.id === selectedId ? "selected" : ""}>${esc(c.name)}${c.company ? " — " + esc(c.company) : ""}${c.is_test ? " [TEST]" : ""}</option>`).join("");
  sel._clients = clients;
  if (typeof enhanceClientSelect === "function") enhanceClientSelect(sel);   // searchable "Choose client" box
  return clients;
}
function onInvoiceClientPick(e) {
  const c = (e.target._clients || []).find(x => x.id === e.target.value);
  if (!c) return;
  const f = document.getElementById("invoiceForm");
  f.client_name.value = c.name || ""; f.client_email.value = c.email || ""; f.client_phone.value = c.phone || "";
  f.client_company.value = c.company || ""; f.client_address.value = c.address || "";
}

/* ---------- LINE ITEMS (catalogue picker + custom) ---------- */
async function catalogueOptionsHTML() {
  const cat = await loadCatalogue();
  const groups = {};
  cat.forEach(s => (groups[s.category] = groups[s.category] || []).push(s));
  return `<option value="">Custom item…</option>` + Object.entries(groups).map(([g, items]) =>
    `<optgroup label="${esc(g)}">${items.map(s => `<option value="${s.id}">${esc(s.title)}${s.starting_price ? " — " + zar(s.starting_price) : ""}</option>`).join("")}</optgroup>`).join("");
}

async function addInvoiceItemRow(item) {
  item = item || { description: "", quantity: 1, unit_price: 0 };
  const wrap = document.getElementById("invoiceItems");
  const row = document.createElement("div");
  row.className = "inv-item";
  row.innerHTML = `
    <div class="inv-main">
      <select class="inv-cat" aria-label="Pick from services catalogue">${await catalogueOptionsHTML()}</select>
      <input type="text" class="inv-desc" placeholder="Description" value="${esc(item.description || "")}" required>
    </div>
    <input type="number" class="inv-qty" value="${item.quantity ?? 1}" min="0" step="1" placeholder="Qty" aria-label="Quantity">
    <input type="number" class="inv-price" value="${item.unit_price ?? 0}" min="0" step="0.01" placeholder="Unit price" aria-label="Unit price">
    <span class="inv-line-total">R 0.00</span>
    <button type="button" class="inv-item-remove" title="Remove line" aria-label="Remove line"><i class="fas fa-trash"></i></button>`;
  const cat = await loadCatalogue();
  row.querySelector(".inv-cat").addEventListener("change", (e) => {
    const s = cat.find(x => x.id === e.target.value);
    if (!s) return;
    row.querySelector(".inv-desc").value = s.title;
    if (s.starting_price) row.querySelector(".inv-price").value = s.starting_price;
    recalculateInvoiceTotals();
  });
  row.querySelectorAll("input").forEach(inp => inp.addEventListener("input", recalculateInvoiceTotals));
  row.querySelector(".inv-item-remove").addEventListener("click", () => { row.remove(); recalculateInvoiceTotals(); });
  wrap.appendChild(row);
  recalculateInvoiceTotals();
}

function recalculateInvoiceTotals() {
  const vatOn = !!(BUSINESS && BUSINESS.vat_enabled);
  let subtotal = 0;
  document.querySelectorAll("#invoiceItems .inv-item").forEach(row => {
    const qty = parseFloat(row.querySelector(".inv-qty").value) || 0;
    const price = parseFloat(row.querySelector(".inv-price").value) || 0;
    const line = qty * price;
    subtotal += line;
    row.querySelector(".inv-line-total").textContent = zar(line);
  });
  const dType = document.getElementById("invDiscountType")?.value || "amount";
  const dRaw = parseFloat(document.getElementById("invDiscount")?.value) || 0;
  const discount = Math.min(subtotal, dType === "percent" ? subtotal * (dRaw / 100) : dRaw);
  const taxable = subtotal - discount;
  const vatPct = vatOn ? (parseFloat(document.getElementById("invVatPercent")?.value) || 0) : 0;
  const vat = taxable * (vatPct / 100);
  const total = Math.max(0, taxable + vat);
  const paid = editingInvoiceId ? Number(INVOICES.find(x => x.id === editingInvoiceId)?.amount_paid) || 0 : 0;
  const set = (id, v) => { const el = document.getElementById(id); if (el) el.textContent = v; };
  set("invSubtotal", zar(subtotal));
  set("invDiscountLabel", "−" + zar(discount));
  set("invVatPctLabel", vatPct); set("invVatAmount", zar(vat));
  set("invTotal", zar(total)); set("invPaidLabel", zar(paid)); set("invBalance", zar(Math.max(0, total - paid)));
  const due = invoiceDue({ total, amount_paid: paid, deposit_amount: parseFloat(document.getElementById("invDeposit")?.value) || 0 });
  set("invDepositDue", zar(due.now)); set("invDepositLater", zar(due.later));
  document.getElementById("invDepositRow").style.display = due.isDeposit ? "" : "none";
  document.getElementById("invDepositLaterRow").style.display = due.isDeposit ? "" : "none";
  document.getElementById("invDiscountRow").style.display = discount > 0 ? "" : "none";
  document.getElementById("invVatRow").style.display = vatOn ? "" : "none";
  document.getElementById("invVatWrap").style.display = vatOn ? "" : "none";
  return { subtotal, vatPct, vat, discount, total };
}

/* ---------- MODAL ---------- */
async function openInvoiceModal(id) {
  const settings = await getBusinessSettings();
  editingInvoiceId = id;
  const form = document.getElementById("invoiceForm");
  form.reset();
  document.getElementById("invoiceItems").innerHTML = "";
  const errEl = document.getElementById("invoiceFormError"); if (errEl) errEl.style.display = "none";
  document.getElementById("invVatPercent").value = settings.vat_percent ?? 15;
  document.getElementById("invDiscount").value = 0;
  document.getElementById("invDiscountType").value = "amount";
  document.getElementById("invDeposit").value = 0;
  form.issue_date.value = isoToday();
  form.payment_method.value = "eft";
  document.getElementById("invoiceModalTitle").textContent = id ? "Edit Invoice" : "New Invoice";
  await fillClientSelect("invClientSelect", id ? INVOICES.find(x => x.id === id)?.client_id : null);

  if (id) {
    const inv = INVOICES.find(x => x.id === id);
    if (!inv) return;
    form.client_name.value = inv.client_name || "";
    form.client_email.value = inv.client_email || "";
    form.client_phone.value = inv.client_phone || "";
    form.client_company.value = inv.client_company || "";
    form.client_address.value = inv.client_address || "";
    form.issue_date.value = inv.issue_date || isoToday();
    form.due_date.value = inv.due_date || "";
    form.notes.value = inv.notes || "";
    form.payment_terms.value = inv.payment_terms || "";
    form.status.value = inv.status || "draft";
    form.payment_method.value = inv.payment_method || "eft";
    document.getElementById("invDeposit").value = inv.deposit_amount ?? 0;
    document.getElementById("invDiscount").value = inv.discount ?? 0;
    if (inv.vat_percent > 0 && settings.vat_enabled) document.getElementById("invVatPercent").value = inv.vat_percent;
    for (const it of (inv.items || [])) await addInvoiceItemRow(it);
  } else {
    form.status.value = "sent";
    await addInvoiceItemRow();
  }
  recalculateInvoiceTotals();
  openModal("invoiceModal");
}

function showInvoiceError(msg) {
  const el = document.getElementById("invoiceFormError");
  if (!el) return;
  el.textContent = msg; el.style.display = "block";
}

async function nextDocNumber(kind) {
  const { data, error } = await supabase.rpc("next_doc_number", { p_kind: kind });
  if (error) throw error;
  return data;
}

/* Find-or-create the client record so every document is tied to a client. */
async function ensureClient(fields, selectedId) {
  if (selectedId) return selectedId;
  if (!fields.name) return null;
  // Preferred: the database matcher (email, else phone; updates details or creates). Falls back below if not installed yet.
  try {
    const { data, error } = await supabase.rpc("ensure_client", {
      p_name: fields.name, p_email: fields.email || null, p_phone: fields.phone || null,
      p_company: fields.company || null, p_address: fields.address || null, p_id_no: fields.id_no || null,
    });
    if (!error && data) return data;
  } catch (e) { /* fall through */ }
  if (fields.email) {
    const { data } = await supabase.from("clients").select("id").ilike("email", fields.email).eq("status", "active").limit(1).maybeSingle();
    if (data) return data.id;
  }
  const { data, error } = await supabase.from("clients").insert({
    name: fields.name, email: fields.email || null, phone: fields.phone || null,
    company: fields.company || null, address: fields.address || null, id_or_reg_no: fields.id_no || null,
  }).select("id").single();
  if (error) { console.warn("client create failed", error); return null; }
  return data.id;
}

async function saveInvoice(e) {
  e.preventDefault();
  const form = e.target;
  const errEl = document.getElementById("invoiceFormError"); if (errEl) errEl.style.display = "none";
  if (!form.client_name.value.trim()) return showInvoiceError("Client name is required.");

  const items = [];
  document.querySelectorAll("#invoiceItems .inv-item").forEach(row => {
    items.push({
      description: row.querySelector(".inv-desc").value.trim(),
      quantity: parseFloat(row.querySelector(".inv-qty").value) || 0,
      unit_price: parseFloat(row.querySelector(".inv-price").value) || 0,
      service_id: row.querySelector(".inv-cat").value || null,
    });
  });
  if (!items.length || items.every(it => !it.description && it.quantity === 0 && it.unit_price === 0)) {
    return showInvoiceError("Add at least one line item with a description.");
  }
  const { subtotal, vatPct, vat, discount, total } = recalculateInvoiceTotals();
  const deposit = r2(parseFloat(document.getElementById("invDeposit").value) || 0);
  if (deposit < 0) return showInvoiceError("The deposit can't be less than zero.");
  if (deposit > r2(total)) return showInvoiceError(`The deposit (${zar(deposit)}) can't be more than the total (${zar(total)}).`);
  const method = form.payment_method.value;
  if (method === "paystack" && !form.client_email.value.trim()) {
    return showInvoiceError("Paystack needs the client's email address. Add it, or choose EFT.");
  }
  const btn = form.querySelector('button[type="submit"]');
  btn.disabled = true; btn.innerHTML = '<span class="spinner"></span> Saving…';

  try {
    const isEdit = !!editingInvoiceId;
    const existing = isEdit ? INVOICES.find(x => x.id === editingInvoiceId) : null;
    const invoice_number = isEdit ? existing.invoice_number : await nextDocNumber("invoice");
    const clientId = await ensureClient({
      name: form.client_name.value.trim(), email: form.client_email.value.trim(), phone: form.client_phone.value.trim(),
      company: form.client_company.value.trim(), address: form.client_address.value.trim(),
    }, document.getElementById("invClientSelect").value || existing?.client_id || null);
    let status = form.status.value;
    let paid = Number(existing?.amount_paid) || 0;
    let settle = 0;   // money to record as a payment, so Billing and reports match the invoice
    if (status === "paid" && paid + 0.005 < total) {
      const left = r2(total - paid);
      if (confirm(`Has the client paid the ${zar(left)} still outstanding?\n\nOK = yes, record it as an EFT payment today.\nCancel = no, keep it as outstanding.`)) settle = left;
      else status = paid > 0 ? "partially_paid" : "sent";
    } else if (["sent", "partially_paid", "overdue"].includes(status) && paid > 0) status = paid + 0.005 >= total ? "paid" : status === "sent" ? "partially_paid" : status;
    const payload = {
      invoice_number, client_id: clientId,
      client_name: form.client_name.value.trim(),
      client_email: form.client_email.value.trim() || null,
      client_phone: form.client_phone.value.trim() || null,
      client_company: form.client_company.value.trim() || null,
      client_address: form.client_address.value.trim() || null,
      issue_date: form.issue_date.value || isoToday(),
      due_date: form.due_date.value || null,
      items, subtotal: r2(subtotal), vat_percent: r2(vatPct), vat_amount: r2(vat),
      discount: r2(discount), total: r2(total),
      deposit_amount: deposit,
      amount_paid: r2(paid),
      payment_method: method,
      payment_terms: form.payment_terms.value.trim() || null,
      notes: form.notes.value.trim() || null,
      status: settle ? (paid > 0 ? "partially_paid" : "sent") : status,
    };
    let saved = existing;
    if (isEdit) {
      const { error } = await supabase.from("invoices").update(payload).eq("id", editingInvoiceId);
      if (error) throw error;
    } else {
      const { data, error } = await supabase.from("invoices").insert(payload).select("*").single();
      if (error) throw error;
      saved = data;
    }
    if (settle) await recordPayment({ ...saved, ...payload, id: saved.id }, settle, {});
    closeModal("invoiceModal");
    await loadInvoices();
    if (typeof loadClients === "function") loadClients();
  } catch (err) {
    showInvoiceError("Couldn't save invoice: " + err.message);
  } finally {
    btn.disabled = false; btn.innerHTML = "Save Invoice";
  }
}

/* ---------- PAYMENTS ---------- */
function openPaymentModal(id) {
  const inv = INVOICES.find(x => x.id === id);
  if (!inv) return;
  paymentInvoiceId = id;
  const f = document.getElementById("paymentForm"); f.reset();
  f.paid_on.value = isoToday();
  const due = invoiceDue(inv);
  f.amount.value = due.now;
  document.getElementById("paymentBalanceDueWrap").style.display = due.isDeposit ? "" : "none";
  document.getElementById("paymentModalFor").textContent = `${inv.invoice_number} · ${inv.client_name} · ${due.isDeposit ? `deposit ${zar(due.now)}, full balance ${zar(due.balance)}` : `balance ${zar(due.balance)}`}`;
  document.getElementById("paymentFormError").style.display = "none";
  openModal("paymentModal");
}

/* Every payment goes through here: writes the payment + receipt, then updates the invoice to match. */
async function recordPayment(inv, amount, { method = "eft", reference = null, paidOn = null, balanceDue } = {}) {
  const receipt = await nextDocNumber("receipt");
  const { error } = await supabase.from("payments").insert({
    invoice_id: inv.id, client_id: inv.client_id, amount, method, reference,
    paid_at: new Date((paidOn || isoToday()) + "T12:00:00+02:00").toISOString(), receipt_number: receipt, is_test: !!inv.is_test,
  });
  if (error) throw error;
  const newPaid = r2((Number(inv.amount_paid) || 0) + amount);
  const upd = { amount_paid: newPaid, status: newPaid + 0.005 >= Number(inv.total) ? "paid" : "partially_paid" };
  // Deposit just covered: its due date is done. The balance is due on the date you give, or on completion.
  if (invoiceDue(inv).isDeposit && !invoiceDue({ ...inv, amount_paid: newPaid }).isDeposit && upd.status !== "paid") upd.due_date = balanceDue || null;
  const { error: e2 } = await supabase.from("invoices").update(upd).eq("id", inv.id);
  if (e2) throw e2;
  return receipt;
}

async function savePayment(e) {
  e.preventDefault();
  const f = e.target;
  const inv = INVOICES.find(x => x.id === paymentInvoiceId);
  const err = document.getElementById("paymentFormError");
  const amount = r2(parseFloat(f.amount.value));
  if (!inv || !(amount > 0)) { err.textContent = "Enter an amount greater than zero."; err.style.display = "block"; return; }
  if (amount > invoiceBalance(inv) + 0.005) { err.textContent = `That is more than the ${zar(invoiceBalance(inv))} still owed.`; err.style.display = "block"; return; }
  const btn = f.querySelector('button[type="submit"]'); btn.disabled = true;
  try {
    const receipt = await recordPayment(inv, amount, { method: f.method.value, reference: f.reference.value.trim() || null, paidOn: f.paid_on.value, balanceDue: f.balance_due.value });
    closeModal("paymentModal");
    await loadInvoices();
    toast(`Payment of ${zar(amount)} recorded (${receipt}).`);
  } catch (ex) { err.textContent = "Couldn't save payment: " + ex.message; err.style.display = "block"; }
  finally { btn.disabled = false; }
}

/* ---------- ACTIONS ---------- */
async function markInvoicePaid(id) {
  const inv = INVOICES.find(x => x.id === id);
  if (!inv) return;
  if (!confirm(`Mark ${inv.invoice_number} as fully paid (${zar(invoiceBalance(inv))} outstanding)?`)) return;
  try {
    if (invoiceBalance(inv) > 0) await recordPayment(inv, invoiceBalance(inv), {});
    else { const { error } = await supabase.from("invoices").update({ status: "paid" }).eq("id", id); if (error) throw error; }
  } catch (ex) { alert("Couldn't mark it as paid: " + ex.message); }
  await loadInvoices();
}

async function deleteInvoice(id) {
  if (!confirm("Delete this invoice? This can't be undone.")) return;
  const { error } = await supabase.from("invoices").delete().eq("id", id);
  if (error) { alert(error.message); return; }
  await loadInvoices();
}

function invoiceLink(inv) { return pageUrl("invoice.html", { token: inv.token }); }

async function copyInvoiceLink(id) {
  const inv = INVOICES.find(x => x.id === id);
  if (!inv) return;
  if (inv.status === "draft") toast("Note: draft invoices can't be opened by clients until you mark them Sent.");
  const url = invoiceLink(inv);
  try { await navigator.clipboard.writeText(url); toast("Client link copied."); }
  catch (e) { prompt("Copy this link:", url); }
}

async function viewInvoice(id) {
  const inv = INVOICES.find(x => x.id === id);
  if (!inv) return;
  const st = effectiveInvoiceStatus(inv);
  const open = st !== "paid" && st !== "cancelled";
  const { data: pays } = await supabase.from("payments").select("*").eq("invoice_id", id).order("paid_at");
  const link = invoiceLink(inv);
  const wa = `https://wa.me/?text=${encodeURIComponent(`Hi ${inv.client_name}, here is your invoice ${inv.invoice_number}: ${link}`)}`;
  document.getElementById("invoiceViewBody").innerHTML = `
    <div class="flex-between" style="margin-bottom:14px">
      <div>
        <h3 style="margin:0">${esc(inv.invoice_number)}</h3>
        <span class="muted">${esc(longDate(inv.issue_date))}${inv.due_date ? ` · Due ${esc(longDate(inv.due_date))}` : ""}</span>
        ${effectiveTerms(inv.payment_terms || (typeof BUSINESS !== "undefined" ? BUSINESS?.payment_terms : ""), inv.due_date) ? `<br><span class="muted" style="font-size:.8rem">${esc(effectiveTerms(inv.payment_terms || (typeof BUSINESS !== "undefined" ? BUSINESS?.payment_terms : ""), inv.due_date))}</span>` : ""}
      </div>
      <div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;justify-content:flex-end">${docStatusBadge(st)} ${paystackBadge(inv.payment_method)}</div>
    </div>
    <p style="margin:0 0 6px"><strong>${esc(inv.client_name)}</strong></p>
    ${inv.client_company ? `<p class="muted" style="margin:0 0 4px">${esc(inv.client_company)}</p>` : ""}
    ${inv.client_email ? `<p class="muted" style="margin:0 0 4px">${esc(inv.client_email)}</p>` : ""}
    ${inv.client_phone ? `<p class="muted" style="margin:0 0 4px">${esc(inv.client_phone)}</p>` : ""}
    ${inv.client_address ? `<p class="muted" style="margin:0 0 14px;white-space:pre-wrap">${esc(inv.client_address)}</p>` : ""}
    <div class="table-scroll"><table class="data-table">
      <thead><tr><th>Description</th><th>Qty</th><th>Unit</th><th>Total</th></tr></thead>
      <tbody>${(inv.items || []).map(it => `<tr><td>${esc(it.description || "")}</td><td>${it.quantity}</td><td>${zar(it.unit_price)}</td><td>${zar((it.quantity || 0) * (it.unit_price || 0))}</td></tr>`).join("") || `<tr><td colspan="4" class="muted">No items</td></tr>`}</tbody>
    </table></div>
    <div class="invoice-totals" style="max-width:340px;margin-left:auto">
      <div class="tot-row"><span>Subtotal</span><span>${zar(inv.subtotal)}</span></div>
      ${Number(inv.discount) > 0 ? `<div class="tot-row"><span>Discount</span><span>−${zar(inv.discount)}</span></div>` : ""}
      ${Number(inv.vat_amount) > 0 ? `<div class="tot-row"><span>VAT (${inv.vat_percent}%)</span><span>${zar(inv.vat_amount)}</span></div>` : ""}
      <div class="tot-row tot-grand"><span>Total</span><span>${zar(inv.total)}</span></div>
      ${invoiceDue(inv).deposit > 0 ? `<div class="tot-row"><span>Deposit${invoiceDue(inv).isDeposit ? " (due now)" : " (paid)"}</span><span>${zar(inv.deposit_amount)}</span></div>` : ""}
      <div class="tot-row"><span>Paid</span><span>${zar(inv.amount_paid)}</span></div>
      <div class="tot-row"><strong>Balance due</strong><strong>${zar(invoiceBalance(inv))}</strong></div>
    </div>
    ${(pays || []).length ? `<h4 style="margin:16px 0 6px;font-size:.9rem">Payments</h4>${pays.map(p => `<p class="muted" style="margin:0 0 4px;font-size:.85rem">${esc(longDate(p.paid_at))} · ${zar(p.amount)} · ${esc(p.method)}${p.channel ? " / " + esc(p.channel) : ""}${p.receipt_number ? " · " + esc(p.receipt_number) : ""}</p>`).join("")}` : ""}
    ${inv.notes ? `<p class="muted" style="margin-top:14px;white-space:pre-wrap">${esc(inv.notes)}</p>` : ""}
    <div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:18px">
      <button class="btn btn-primary btn-sm" onclick="downloadInvoicePDF('${inv.id}')"><i class="fas fa-file-pdf"></i> Download PDF</button>
      <button class="btn btn-ghost btn-sm" onclick="copyInvoiceLink('${inv.id}')"><i class="fas fa-link"></i> Copy client link</button>
      <a class="btn btn-whatsapp btn-sm" href="${wa}" target="_blank" rel="noopener"><i class="fab fa-whatsapp"></i> WhatsApp</a>
      ${open ? `<button class="btn btn-ghost btn-sm" onclick="closeModal('invoiceViewModal');openPaymentModal('${inv.id}')"><i class="fas fa-coins"></i> Record payment</button>` : ""}
    </div>`;
  openModal("invoiceViewModal");
}

async function downloadInvoicePDF(id) {
  const inv = INVOICES.find(x => x.id === id);
  if (!inv) return;
  try { await saveInvoicePdf("invoice-pdf", { invoice_id: inv.id }); }
  catch (e) { alert("Couldn't create the PDF: " + e.message); }
}

/* ---------- invoice straight from a signed contract ---------- */
async function invoiceFromContract(contractId) {
  const { data: c, error } = await supabase.from("contracts").select("*").eq("id", contractId).maybeSingle();
  if (error || !c) { alert("Couldn't load that contract."); return; }
  const settings = await getBusinessSettings();
  const recurring = c.billing_type === "recurring";
  let amount, desc;
  if (Number(c.deposit_amount) > 0) { amount = Number(c.deposit_amount); desc = `Deposit — ${c.service_description || "services"}`; }
  else if (recurring) { amount = Number(c.recurring_amount) || 0; desc = `${c.service_description || "Subscription"} (first ${INTERVAL_WORD[c.billing_interval] || "month"})`; }
  else { amount = Number(c.total_amount) || 0; desc = c.service_description || "Services"; }
  if (!confirm(`Create an invoice for ${zar(amount)} (${desc}) for ${c.client_name}?\nIt will use the contract's payment method: ${c.payment_method === "paystack" ? "Paystack" : "EFT"}.`)) return;
  try {
    const clientId = c.client_id || await ensureClient({ name: c.client_name, email: c.client_email, phone: c.client_phone, company: c.client_company, address: c.client_address, id_no: c.client_id_no });
    const due = new Date(); due.setDate(due.getDate() + 7);
    const vatOn = !!settings.vat_enabled, vatPct = vatOn ? Number(settings.vat_percent) || 0 : 0;
    const vat = r2(amount * vatPct / 100);
    const { data: inv, error: e2 } = await supabase.from("invoices").insert({
      invoice_number: await nextDocNumber("invoice"), client_id: clientId, contract_id: c.id,
      client_name: c.client_name, client_email: c.client_email, client_phone: c.client_phone,
      client_company: c.client_company, client_address: c.client_address,
      issue_date: isoToday(), due_date: due.toISOString().slice(0, 10),
      items: [{ description: desc, quantity: 1, unit_price: amount }],
      subtotal: r2(amount), vat_percent: vatPct, vat_amount: vat, discount: 0, total: r2(amount + vat),
      deposit_amount: 0, payment_method: c.payment_method || "eft",
      source: "contract", status: "sent", is_test: !!c.is_test,
      notes: `Raised from contract ${c.contract_number || ""}`.trim(),
    }).select("*").single();
    if (e2) throw e2;
    await loadInvoices();
    toast(`Invoice ${inv.invoice_number} created. You can change its payment method by editing it.`);
    document.querySelector('[data-tab-target="invoices"]')?.click();
  } catch (ex) { alert("Couldn't create the invoice: " + ex.message); }
}

/* tiny toast (also used by contracts.js and clients.js) */
function toast(msg) {
  let el = document.getElementById("lcToast");
  if (!el) {
    el = document.createElement("div"); el.id = "lcToast"; el.setAttribute("role", "status");
    el.style.cssText = "position:fixed;left:50%;bottom:24px;transform:translateX(-50%);background:var(--bg-surface);border:1px solid var(--primary-2);color:var(--text-hi);padding:12px 18px;border-radius:12px;z-index:5000;box-shadow:var(--shadow);max-width:90vw;font-size:.9rem";
    document.body.appendChild(el);
  }
  el.textContent = msg; el.style.display = "block";
  clearTimeout(toast._t); toast._t = setTimeout(() => (el.style.display = "none"), 4500);
}
