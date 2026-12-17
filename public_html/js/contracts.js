/* ==========================================================
   Contracts — admin dashboard: structured builder, billing
   type, Paystack choice, shareable links, signed view.
   Public signing page: contract-sign.html (get_contract_public /
   sign_contract_v2). PDF drawing: js/legacy-pdf.js (Phase 5b).
   ========================================================== */

let CONTRACTS = [];
let TEMPLATES = [];
let editingContractId = null;
let cFormTouched = false;

document.addEventListener("DOMContentLoaded", async () => {
  const session = await requireAuth();
  if (!session) return;
  setupContractUI();
  await Promise.all([loadTemplates(), loadContracts()]);
});

/* ---------- LOAD ---------- */
async function loadTemplates() {
  const { data, error } = await supabase.from("contract_templates").select("*").order("created_at", { ascending: true });
  if (error) { console.error(error); return; }
  TEMPLATES = data || [];
  const sel = document.getElementById("contractTemplate");
  if (sel) sel.innerHTML = `<option value="">— None (use the structured contract above) —</option>` +
    TEMPLATES.map(t => `<option value="${t.id}">${esc(t.name)}</option>`).join("");
}

async function loadContracts() {
  const tbody = document.getElementById("contractTableBody");
  if (tbody) tbody.innerHTML = `<tr><td colspan="8"><div class="empty-state"><i class="fas fa-spinner fa-spin"></i><p>Loading…</p></div></td></tr>`;
  const { data, error } = await supabase.from("contracts").select("*").order("created_at", { ascending: false });
  if (error) {
    console.error(error);
    if (tbody) tbody.innerHTML = `<tr><td colspan="8"><div class="empty-state"><i class="fas fa-triangle-exclamation"></i><p>Couldn't load contracts.</p></div></td></tr>`;
    return;
  }
  CONTRACTS = data || [];
  renderContracts();
  if (typeof loadClients === "function") loadClients();
  if (window.refreshBilling) refreshBilling();
}

function billingLabel(c) {
  if (c.billing_type === "recurring") {
    const sub = c.subscription_status ? ` · ${esc(c.subscription_status)}` : "";
    return `${zar(c.recurring_amount)} / ${esc(INTERVAL_WORD[c.billing_interval] || "month").split(" ")[0]}${sub}`;
  }
  return Number(c.instalments) > 1 ? `${c.instalments} instalments` : "Once-off";
}

/* Paid / Part-paid / Unpaid pill for a signed contract. Uses the database's payment_status when present,
   otherwise works it out from the loaded payments (so it also works before that column exists). */
function contractPaymentState(c) {
  let st = c.payment_status, paid = Number(c.amount_paid) || 0;
  if (st === undefined) {
    const pays = (window.BILLING && BILLING.payments) || [];
    const invs = (window.BILLING && BILLING.invoices) || [];
    paid = pays.filter(p => p.contract_id === c.id || invs.some(i => i.id === p.invoice_id && i.contract_id === c.id)).reduce((s, p) => s + Number(p.amount), 0);
    const need = c.billing_type === "recurring" ? 0 : Number(c.total_amount) || 0;
    st = paid > 0 && (need <= 0 || paid + 0.005 >= need) ? "paid" : paid > 0 ? "partially_paid" : "unpaid";
  }
  return { st, paid };
}
function contractPaymentBadge(c) {
  if (c.status !== "signed" && c.status !== "imported") return "";
  const { st, paid } = contractPaymentState(c);
  if (st === "paid") return ' <span class="pill pill-on">Paid</span>';
  if (st === "partially_paid") return ` <span class="pill pill-soon">Part-paid ${zar(paid)}</span>`;
  return ' <span class="pill pill-soon">Unpaid</span>';
}

function renderContracts() {
  const tbody = document.getElementById("contractTableBody");
  if (!tbody) return;
  const q = (document.getElementById("contractSearch")?.value || "").toLowerCase().trim();
  const f = document.getElementById("contractStatusFilter")?.value || "";
  const rows = CONTRACTS.filter(c => {
    const matchQ = !q || (c.client_name || "").toLowerCase().includes(q) || (c.contract_number || "").toLowerCase().includes(q);
    return matchQ && (!f || c.status === f);
  });
  if (!CONTRACTS.length) {
    tbody.innerHTML = `<tr><td colspan="8"><div class="empty-state"><i class="fas fa-file-signature"></i><p>No contracts yet — create your first one.</p></div></td></tr>`;
    return;
  }
  if (!rows.length) {
    tbody.innerHTML = `<tr><td colspan="8"><div class="empty-state"><i class="fas fa-search"></i><p>No contracts match your filter.</p></div></td></tr>`;
    return;
  }
  tbody.innerHTML = rows.map(c => {
    const a = [];
    a.push(`<button class="icon-btn" title="View" aria-label="View contract" onclick="viewContract('${c.id}')"><i class="fas fa-eye"></i></button>`);
    if (c.status === "draft") {
      a.push(`<button class="icon-btn" title="Edit" aria-label="Edit contract" onclick="openContractModal('${c.id}')"><i class="fas fa-pen"></i></button>`);
      a.push(`<button class="icon-btn" title="Send" aria-label="Send contract" onclick="sendContract('${c.id}')"><i class="fas fa-paper-plane"></i></button>`);
    } else if (c.status === "sent" || c.status === "viewed") {
      a.push(`<button class="icon-btn" title="Copy link" aria-label="Copy signing link" onclick="copyContractLinkById('${c.id}')"><i class="fas fa-link"></i></button>`);
    }
    if (c.status === "signed") {
      a.push(`<button class="icon-btn" title="Download signed PDF" aria-label="Download signed PDF" onclick="downloadContractPDF('${c.id}')"><i class="fas fa-file-pdf"></i></button>`);
      a.push(`<button class="icon-btn" title="Create invoice from this contract" aria-label="Create invoice" onclick="invoiceFromContract('${c.id}')"><i class="fas fa-file-invoice-dollar"></i></button>`);
      a.push(`<button class="icon-btn" title="Email an invoice every month" aria-label="Bill by monthly email invoice" onclick="billContractMonthly('${c.id}')"><i class="fas fa-calendar-check"></i></button>`);
    }
    if (c.status !== "signed" && c.status !== "imported") a.push(`<button class="icon-btn" title="Cancel" aria-label="Cancel contract" onclick="cancelContract('${c.id}')"><i class="fas fa-ban"></i></button>`);
    a.push(`<button class="icon-btn" title="Keep permanently" aria-label="Keep permanently" onclick="keepContractPermanently('${c.id}')"><i class="fas fa-bookmark"></i></button>`);
    a.push(`<button class="icon-btn icon-btn-danger" title="Delete permanently" aria-label="Delete contract" onclick="deleteContract('${c.id}')"><i class="fas fa-trash"></i></button>`);
    return `<tr>
      <td><strong>${esc(c.client_name)}</strong>${c.is_test ? ' <span class="pill pill-test">TEST</span>' : ""}</td>
      <td class="muted">${esc(c.contract_number || "—")}</td>
      <td>${zar(c.billing_type === "recurring" ? c.recurring_amount : c.total_amount)}</td>
      <td class="muted" style="font-size:.82rem">${billingLabel(c)}</td>
      <td>${docStatusBadge(c.status)}${contractPaymentBadge(c)}${c.kept_permanently ? ' <span class="status-badge st-kept">Kept</span>' : ""}</td>
      <td>${paystackBadge(c.payment_method)}</td>
      <td class="muted">${esc(longDate(c.created_at))}</td>
      <td style="text-align:right;white-space:nowrap">${a.join("")}</td>
    </tr>`;
  }).join("");
}

/* ---------- UI WIRING ---------- */
const CF = (n) => document.querySelector(`#contractForm [name="${n}"]`);

function setupContractUI() {
  document.getElementById("addContractBtn")?.addEventListener("click", () => openContractModal(null));
  document.getElementById("closeContractModal")?.addEventListener("click", () => closeModal("contractModal"));
  document.getElementById("closeContractLink")?.addEventListener("click", () => closeModal("contractLinkModal"));
  document.getElementById("closeContractView")?.addEventListener("click", () => closeModal("contractViewModal"));
  document.getElementById("contractSearch")?.addEventListener("input", renderContracts);
  document.getElementById("contractStatusFilter")?.addEventListener("change", renderContracts);
  document.getElementById("contractForm")?.addEventListener("submit", (e) => saveContract(e, false));
  document.getElementById("contractSendBtn")?.addEventListener("click", (e) => saveContract(e, true));
  document.getElementById("copyContractLink")?.addEventListener("click", copyContractLinkFromInput);

  const typeSel = document.getElementById("cType");
  if (typeSel) typeSel.innerHTML = Object.entries(CONTRACT_TYPES).map(([k, t]) => `<option value="${k}">${esc(t.label)}</option>`).join("");
  typeSel?.addEventListener("change", () => applyTypeDefaults(true));
  document.getElementById("cBilling")?.addEventListener("change", syncBillingUI);
  document.getElementById("cClientSelect")?.addEventListener("change", onContractClientPick);
  document.getElementById("cTotal")?.addEventListener("input", () => recalcDeposit("total"));
  document.getElementById("cDepPct")?.addEventListener("input", () => recalcDeposit("pct"));
  document.getElementById("cDepAmt")?.addEventListener("input", () => { recalcDeposit("amt"); syncBillingUI(); });
  document.getElementById("cDepPct")?.addEventListener("input", syncBillingUI);
  document.getElementById("cTotal")?.addEventListener("input", syncBillingUI);
  CF("start_date")?.addEventListener("input", syncBillingUI);
  document.getElementById("cFirstDue")?.addEventListener("input", syncBillingUI);
  document.getElementById("cInst")?.addEventListener("input", syncBillingUI);
  document.getElementById("contractTemplate")?.addEventListener("change", updatePreview);
  document.getElementById("contractForm")?.addEventListener("input", () => { updatePreview(); });
}

function syncBillingUI() {
  const rec = document.getElementById("cBilling").value === "recurring";
  document.getElementById("cRecurringWrap").style.display = rec ? "" : "none";
  document.getElementById("cInstWrap").style.display = rec ? "none" : "";
  document.getElementById("cTotalLabel").textContent = rec ? "Once-off set-up fee (R, optional)" : "Total amount (R)";
  const inst = parseInt(document.getElementById("cInst").value, 10) || 1;
  const dep = parseFloat(document.getElementById("cDepAmt").value) || 0;
  document.getElementById("cFirstDueWrap").style.display = !rec && (inst > 1 || dep > 0) ? "" : "none";
  const lbl = document.getElementById("cFirstDueLabel");
  if (lbl) lbl.textContent = dep > 0 ? "Deposit due date (on or before the start date)" : "First instalment due";
  // A deposit can't fall due after the work starts.
  const fd = document.getElementById("cFirstDue"), sd = CF("start_date")?.value;
  if (fd) { if (dep > 0 && sd) fd.max = sd; else fd.removeAttribute("max"); }
  updatePreview();
}

function applyTypeDefaults(force) {
  const t = CONTRACT_TYPES[document.getElementById("cType").value];
  if (!t) return;
  if (force || !cFormTouched) {
    CF("scope").value = t.scope; CF("deliverables").value = t.deliverables.join("\n");
    CF("revisions").value = t.revisions; CF("timeline").value = t.timeline;
  }
  if (document.getElementById("cType").value === "care_plan" && force) {
    document.getElementById("cBilling").value = "recurring"; syncBillingUI();
  }
  updatePreview();
}

function recalcDeposit(src) {
  const total = parseFloat(document.getElementById("cTotal").value) || 0;
  const pctEl = document.getElementById("cDepPct"), amtEl = document.getElementById("cDepAmt");
  const pct = parseFloat(pctEl.value) || 0, amt = parseFloat(amtEl.value) || 0;
  if (src === "pct" || src === "total") amtEl.value = r2(total * pct / 100);
  else if (src === "amt") pctEl.value = total > 0 ? r2(amt / total * 100) : 0;
  updatePreview();
}

async function onContractClientPick(e) {
  const c = (e.target._clients || []).find(x => x.id === e.target.value);
  if (!c) return;
  CF("client_name").value = c.name || ""; CF("client_email").value = c.email || ""; CF("client_phone").value = c.phone || "";
  CF("client_company").value = c.company || ""; CF("client_address").value = c.address || ""; CF("client_id_no").value = c.id_or_reg_no || "";
  updatePreview();
}

/* ---------- gather + preview ---------- */
function gatherContract() {
  const rec = document.getElementById("cBilling").value === "recurring";
  const total = parseFloat(document.getElementById("cTotal").value) || 0;
  const dep = rec ? 0 : (parseFloat(document.getElementById("cDepAmt").value) || 0);
  const inst = rec ? 1 : Math.max(1, parseInt(document.getElementById("cInst").value, 10) || 1);
  const c = {
    service_type: document.getElementById("cType").value,
    client_name: CF("client_name").value.trim(), client_email: CF("client_email").value.trim(),
    client_phone: CF("client_phone").value.trim(), client_company: CF("client_company").value.trim(),
    client_address: CF("client_address").value.trim(), client_id_no: CF("client_id_no").value.trim(),
    service_description: CF("service_description").value.trim(), scope: CF("scope").value.trim(),
    deliverables: CF("deliverables").value.split("\n").map(s => s.trim()).filter(Boolean),
    timeline: CF("timeline").value.trim(), revisions: CF("revisions").value === "" ? 2 : parseInt(CF("revisions").value, 10),
    start_date: CF("start_date").value || null,
    billing_type: rec ? "recurring" : "once_off",
    billing_interval: rec ? document.getElementById("cInterval").value : null,
    recurring_amount: rec ? (parseFloat(document.getElementById("cRecAmt").value) || 0) : null,
    payment_method: document.getElementById("cPayMethod").value,
    total_amount: total, deposit_amount: dep,
    deposit_percent: rec ? 0 : (parseFloat(document.getElementById("cDepPct").value) || 0),
    instalments: inst, notice_days: 30,
    additional_terms: CF("additional_terms").value.trim(),
  };
  c.deposit_due = dep > 0 ? depositDueDate(document.getElementById("cFirstDue").value, c.start_date) : null;
  c.payment_schedule = buildSchedule(total, dep, inst, dep > 0 ? c.deposit_due : (document.getElementById("cFirstDue").value || c.start_date || isoToday()));
  return c;
}

/* Deposit due date: what the admin picked, else today (or the start date if that has already passed). */
function depositDueDate(picked, startDate) {
  if (picked) return picked;
  const today = isoToday();
  return startDate && startDate < today ? startDate : today;
}

function legacyBody(c) {
  const tpl = TEMPLATES.find(t => t.id === document.getElementById("contractTemplate").value);
  if (!tpl) return null;
  const vals = {
    client_name: c.client_name, service_description: c.service_description,
    total_amount: (Number(c.total_amount) || 0).toLocaleString("en-ZA", { minimumFractionDigits: 2, maximumFractionDigits: 2 }),
    deposit_amount: (Number(c.deposit_amount) || 0).toLocaleString("en-ZA", { minimumFractionDigits: 2, maximumFractionDigits: 2 }),
    deposit_percent: r2(c.deposit_percent),
  };
  let body = tpl.body;
  Object.entries(vals).forEach(([k, v]) => { body = body.replaceAll(`{{${k}}}`, v === "" ? `{{${k}}}` : v); });
  return body;
}

function updatePreview() {
  const box = document.getElementById("contractPreview");
  if (!box || !document.getElementById("cType")) return;
  const c = gatherContract();
  const legacy = legacyBody(c);
  if (legacy) { box.textContent = legacy; return; }
  box.textContent = clausesToText(buildClauses(c, BUSINESS || {}), c);
}

/* ---------- MODAL ---------- */
async function openContractModal(id) {
  await getBusinessSettings();
  editingContractId = id;
  cFormTouched = false;
  const form = document.getElementById("contractForm");
  form.reset();
  document.getElementById("contractFormError").style.display = "none";
  document.getElementById("contractModalTitle").textContent = id ? "Edit Contract" : "New Contract";
  const clients = await fillClientSelect("cClientSelect", id ? CONTRACTS.find(x => x.id === id)?.client_id : null);
  void clients;

  if (id) {
    const c = CONTRACTS.find(x => x.id === id);
    if (!c) return;
    document.getElementById("cType").value = c.service_type || "custom";
    ["client_name", "client_email", "client_phone", "client_company", "client_address", "client_id_no",
     "service_description", "scope", "timeline", "additional_terms"].forEach(n => { CF(n).value = c[n] || ""; });
    CF("deliverables").value = (Array.isArray(c.deliverables) ? c.deliverables : []).join("\n");
    CF("revisions").value = c.revisions ?? 2;
    CF("start_date").value = c.start_date || "";
    document.getElementById("cBilling").value = c.billing_type || "once_off";
    document.getElementById("cPayMethod").value = c.payment_method || "eft";
    document.getElementById("cInterval").value = c.billing_interval || "monthly";
    document.getElementById("cRecAmt").value = c.recurring_amount ?? "";
    document.getElementById("cTotal").value = c.total_amount ?? 0;
    document.getElementById("cDepPct").value = c.deposit_percent ?? 0;
    document.getElementById("cDepAmt").value = c.deposit_amount ?? 0;
    document.getElementById("cInst").value = c.instalments || 1;
    document.getElementById("cFirstDue").value = (c.payment_schedule?.[0]?.due) || "";
    document.getElementById("contractTemplate").value = c.template_id || "";
    cFormTouched = true;
  } else {
    document.getElementById("cType").value = "website";
    document.getElementById("cDepPct").value = 50; document.getElementById("cTotal").value = 0; document.getElementById("cDepAmt").value = 0;
    applyTypeDefaults(true);
  }
  syncBillingUI();
  document.getElementById("contractForm").addEventListener("input", () => { cFormTouched = true; }, { once: true });
  openModal("contractModal");
}

function showContractError(msg) {
  const el = document.getElementById("contractFormError");
  if (!el) return;
  el.textContent = msg; el.style.display = "block"; el.scrollIntoView({ block: "nearest" });
}

async function saveContract(e, send) {
  e.preventDefault();
  const form = document.getElementById("contractForm");
  document.getElementById("contractFormError").style.display = "none";
  const c = gatherContract();
  const existing = editingContractId ? CONTRACTS.find(x => x.id === editingContractId) : null;

  if (!c.client_name) return showContractError("Client name is required.");
  if (!c.service_description) return showContractError("Service description is required.");
  if (c.billing_type === "recurring") {
    if (!(c.recurring_amount > 0)) return showContractError("Enter the recurring amount (what this client pays each time).");
  } else if (!(c.total_amount > 0)) return showContractError("Enter the total amount.");
  if (c.deposit_amount > c.total_amount) return showContractError("The deposit can't be more than the total.");
  if (c.billing_type !== "recurring" && c.deposit_amount > 0 && c.start_date && c.deposit_due > c.start_date)
    return showContractError(`The deposit must be due on or before the contract start date (${longDate(c.start_date)}). It is currently set to ${longDate(c.deposit_due)}.`);

  // Recurring + Paystack: explicit confirmation of exactly what the client will be charged.
  let resetPlan = false;
  if (c.billing_type === "recurring" && c.payment_method === "paystack") {
    if (!confirm(`This client will be charged ${zar(c.recurring_amount)} every ${INTERVAL_WORD[c.billing_interval].split(" ")[0]} via Paystack.\n\nOK to save?`)) return;
    if (existing?.paystack_plan_code && (Number(existing.recurring_amount) !== c.recurring_amount || existing.billing_interval !== c.billing_interval)) {
      if (!confirm(`The price or interval changed. People already subscribed to the old plan stay on the OLD amount.\n\nCreate a NEW plan at ${zar(c.recurring_amount)} for this contract (new clients only)?`)) return;
      resetPlan = true;
    }
  }

  const btn = send ? document.getElementById("contractSendBtn") : form.querySelector('button[type="submit"]');
  btn.disabled = true; btn.innerHTML = '<span class="spinner"></span> Saving…';
  try {
    const settings = await getBusinessSettings();
    const legacy = legacyBody(c);
    const clauses = legacy ? null : buildClauses(c, settings);
    const body = legacy || clausesToText(clauses, c);
    const clientId = await ensureClient({
      name: c.client_name, email: c.client_email, phone: c.client_phone, company: c.client_company,
      address: c.client_address, id_no: c.client_id_no,
    }, document.getElementById("cClientSelect").value || existing?.client_id || null);
    const payload = {
      template_id: document.getElementById("contractTemplate").value || null,
      client_id: clientId,
      service_type: c.service_type, client_name: c.client_name,
      client_email: c.client_email || null, client_phone: c.client_phone || null,
      client_company: c.client_company || null, client_address: c.client_address || null, client_id_no: c.client_id_no || null,
      service_description: c.service_description, scope: c.scope || null, deliverables: c.deliverables,
      timeline: c.timeline || null, revisions: c.revisions, start_date: c.start_date,
      billing_type: c.billing_type, billing_interval: c.billing_interval, recurring_amount: c.recurring_amount,
      payment_method: c.payment_method, total_amount: c.total_amount, deposit_amount: c.deposit_amount,
      deposit_percent: c.deposit_percent, instalments: c.instalments, payment_schedule: c.payment_schedule,
      notice_days: 30, additional_terms: c.additional_terms || null,
      clauses, contract_body: body,
      subscription_status: c.billing_type === "recurring" && c.payment_method === "paystack" ? (existing?.subscription_status || "pending") : null,
    };
    if (resetPlan) payload.paystack_plan_code = null;
    let rowId = editingContractId;
    if (editingContractId) {
      const { error } = await supabase.from("contracts").update(payload).eq("id", editingContractId);
      if (error) throw error;
    } else {
      payload.contract_number = await nextDocNumber("contract");
      const { data, error } = await supabase.from("contracts").insert(payload).select("id").single();
      if (error) throw error;
      rowId = data.id;
    }
    // Recurring + Paystack: create/reuse the Paystack plan automatically.
    let planNote = "";
    if (c.billing_type === "recurring" && c.payment_method === "paystack") {
      try {
        const r = await callFn("paystack-plan", { contract_id: rowId });
        planNote = ` Paystack plan ready (${r.plan_code}${r.reused ? ", reused" : ", new"}).`;
      } catch (ex) {
        planNote = " ⚠ Paystack plan could not be created yet: " + ex.message + " (the edge functions may not be deployed or the secret key isn't set).";
      }
    }
    closeModal("contractModal");
    await loadContracts();
    if (planNote) toast("Contract saved." + planNote);
    if (send) await sendContract(rowId);
  } catch (err) {
    showContractError("Couldn't save contract: " + err.message);
  } finally {
    btn.disabled = false;
    btn.innerHTML = send ? '<i class="fas fa-paper-plane"></i> Save &amp; Send' : '<i class="fas fa-save"></i> Save Draft';
  }
}

async function sendContract(id) {
  const c = CONTRACTS.find(x => x.id === id);
  if (c && c.status === "draft") {
    const { error } = await supabase.from("contracts").update({ status: "sent" }).eq("id", id);
    if (error) { alert(error.message); return; }
    await loadContracts();
  }
  await copyContractLinkById(id);
}

function waNumber(phone) {
  let d = String(phone || "").replace(/\D/g, "");
  if (d.startsWith("00")) d = d.slice(2);
  if (d.startsWith("0")) d = "27" + d.slice(1);
  return d;
}

async function copyContractLinkById(id) {
  const { data } = await supabase.from("contracts").select("token,client_name,client_phone").eq("id", id).maybeSingle();
  if (!data) return;
  const url = pageUrl("contract-sign.html", { token: data.token });
  document.getElementById("contractLinkInput").value = url;
  const msg = `Hi ${data.client_name || ""}, please review and sign your agreement here: ${url}`;
  const num = waNumber(data.client_phone);
  document.getElementById("contractWhatsappLink").href = `https://wa.me/${num}?text=${encodeURIComponent(msg)}`;
  openModal("contractLinkModal");
}

function copyContractLinkFromInput() {
  const input = document.getElementById("contractLinkInput");
  input.select();
  const done = () => {
    const btn = document.getElementById("copyContractLink");
    const old = btn.innerHTML;
    btn.innerHTML = '<i class="fas fa-check"></i> Copied';
    setTimeout(() => (btn.innerHTML = old), 1600);
  };
  if (navigator.clipboard?.writeText) navigator.clipboard.writeText(input.value).then(done).catch(() => { document.execCommand("copy"); done(); });
  else { document.execCommand("copy"); done(); }
}

async function cancelContract(id) {
  if (!confirm("Cancel this contract? It will no longer be signable.")) return;
  const { error } = await supabase.from("contracts").update({ status: "cancelled" }).eq("id", id);
  if (error) { alert(error.message); return; }
  await loadContracts();
}

async function keepContractPermanently(id) {
  const { error } = await supabase.from("contracts").update({ kept_permanently: true }).eq("id", id);
  if (error) { alert(error.message); return; }
  await loadContracts();
}

async function deleteContract(id) {
  if (!confirm("Permanently DELETE this contract? This removes it from the database and cannot be undone.")) return;
  const { error } = await supabase.from("contracts").delete().eq("id", id);
  if (error) { alert(error.message); return; }
  closeModal("contractViewModal");
  await loadContracts();
}

/* ---------- VIEW (incl. e-signature record) ---------- */
async function viewContract(id) {
  const { data } = await supabase.from("contracts").select("*").eq("id", id).maybeSingle();
  const row = data || CONTRACTS.find(x => x.id === id);
  if (!row) return;
  const signedBlock = row.status === "signed" ? `
    <div class="signed-block">
      <h4 style="margin:18px 0 8px">Signed</h4>
      <p style="margin:0 0 6px"><strong>Name:</strong> ${esc(row.signed_name || "")} <span class="muted">(${esc(row.signature_type || "drawn")} signature)</span></p>
      <p style="margin:0 0 6px"><strong>Phone:</strong> ${esc(row.signed_phone || "—")} · <strong>Email:</strong> ${esc(row.signed_email || row.client_email || "—")}</p>
      <p class="muted" style="margin:0 0 10px">${esc(longDateTime(row.signed_at))}</p>
      ${row.signed_signature_data && row.signature_type !== "typed" ? `<img src="${row.signed_signature_data}" alt="Signature" class="sig-preview">` : ""}
      <details style="margin-top:10px"><summary class="muted" style="cursor:pointer">Electronic signature record</summary>
        <p class="muted" style="font-size:.8rem;margin-top:6px;word-break:break-all">IP: ${esc(row.signed_ip || "—")}<br>Device: ${esc(row.signed_user_agent || "—")}<br>Document hash (SHA-256): ${esc(row.doc_hash || "—")}</p></details>
      <div style="margin-top:14px;display:flex;gap:10px;flex-wrap:wrap">
        <button class="btn btn-primary btn-sm" onclick="downloadContractPDF('${row.id}')"><i class="fas fa-file-pdf"></i> Download Signed PDF</button>
        <button class="btn btn-ghost btn-sm" onclick="closeModal('contractViewModal');invoiceFromContract('${row.id}')"><i class="fas fa-file-invoice-dollar"></i> Create invoice</button>
        <button class="btn btn-ghost btn-sm" onclick="closeModal('contractViewModal');billContractMonthly('${row.id}')"><i class="fas fa-calendar-check"></i> Email invoice monthly</button>
      </div>
    </div>` : "";
  const sub = typeof renderSubscriptionPanel === "function" ? renderSubscriptionPanel(row) : "";
  // payments received against this contract (Paystack + EFT), each with a receipt
  const { data: cPays } = await supabase.from("payments").select("*").or(`contract_id.eq.${row.id}`).order("paid_at", { ascending: false });
  if (window.BILLING && cPays) cPays.forEach(p => { if (!BILLING.payments.some(x => x.id === p.id)) BILLING.payments.push(p); });
  const payState = contractPaymentState(row);
  const paymentsBlock = row.status === "signed" || row.status === "imported" ? `
    <h4 style="margin:18px 0 8px">Payments ${contractPaymentBadge(row)}</h4>
    <div class="table-scroll"><table class="data-table"><thead><tr><th>Date</th><th>Amount</th><th>Method</th><th>Receipt</th></tr></thead><tbody>
      ${(cPays || []).length ? cPays.map(p => `<tr><td>${esc(longDateTime(p.paid_at))}</td><td><strong>${zar(p.amount)}</strong>${p.is_test ? ' <span class="pill pill-test">TEST</span>' : ""}</td><td>${esc(typeof payMethodText === "function" ? payMethodText(p) : p.method)}</td>
        <td>${p.receipt_number ? `<button class="btn btn-ghost btn-sm" onclick="downloadReceipt('${p.id}')"><i class="fas fa-file-pdf"></i> ${esc(p.receipt_number)}</button>` : "—"}</td></tr>`).join("") : `<tr><td colspan="4"><div class="empty-state"><p>No payment received yet.</p></div></td></tr>`}
    </tbody></table></div>
    ${row.billing_type !== "recurring" ? `<p class="form-note">Paid ${zar(payState.paid)} of ${zar(row.total_amount)}.</p>` : ""}` : "";
  document.getElementById("contractViewBody").innerHTML = `
    <div class="flex-between" style="margin-bottom:12px">
      <div><h3 style="margin:0">${esc(row.client_name)}</h3><span class="muted" style="font-size:.85rem">${esc(row.contract_number || "")}</span></div>
      <div style="display:flex;gap:6px;flex-wrap:wrap;justify-content:flex-end">${docStatusBadge(row.status)} ${paystackBadge(row.payment_method)}</div>
    </div>
    <p class="muted" style="margin:0 0 12px">Created ${esc(longDate(row.created_at))}</p>
    <div class="contract-meta">
      <div><span class="muted">Service</span><br>${esc(row.service_description || "—")}</div>
      <div><span class="muted">Billing</span><br>${row.billing_type === "recurring" ? `${zar(row.recurring_amount)} every ${esc(INTERVAL_WORD[row.billing_interval] || "month")}` : `${zar(row.total_amount)} once-off`}</div>
      <div><span class="muted">Deposit</span><br>${Number(row.deposit_amount) > 0 ? `${zar(row.deposit_amount)} (${row.deposit_percent}%)` : "None"}</div>
      <div><span class="muted">Payment method</span><br>${row.payment_method === "paystack" ? "Paystack (card)" : "EFT"}</div>
    </div>
    ${sub}
    ${paymentsBlock}
    <h4 style="margin:18px 0 8px">Agreement</h4>
    <div class="contract-text">${esc(row.contract_body).replace(/\n/g, "<br>")}</div>
    ${signedBlock}
    <div style="display:flex;gap:10px;margin-top:18px;flex-wrap:wrap">
      <button class="btn btn-ghost btn-sm" onclick="keepContractPermanently('${row.id}')"><i class="fas fa-bookmark"></i> Keep permanently</button>
      <button class="btn btn-danger btn-sm" onclick="deleteContract('${row.id}')"><i class="fas fa-trash"></i> Delete permanently</button>
      ${row.kept_permanently ? '<span class="status-badge st-kept" style="align-self:center">Kept permanently</span>' : ""}
    </div>`;
  openModal("contractViewModal");
}

async function downloadContractPDF(id) {
  const { data, error } = await supabase.from("contracts").select("*").eq("id", id).maybeSingle();
  if (error || !data) { alert("Couldn't load contract."); return; }
  const settings = await getBusinessSettings();
  await generateContractPDF(data, settings);
}
