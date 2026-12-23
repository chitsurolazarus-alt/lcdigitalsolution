/* ==========================================================
   invoice-public.js — client-facing invoice page (no login).
   Data comes ONLY from the get_invoice_public RPC (token = secret).
   The page shows exactly the payment method the admin chose:
     EFT      -> banking details
     Paystack -> "Pay now with Paystack" button
   ========================================================== */

let INV = null;
const TOKEN = new URLSearchParams(location.search).get("token") || new URLSearchParams(location.search).get("t");   // older invoice emails used ?t=

document.addEventListener("DOMContentLoaded", async () => {
  if (!TOKEN) return fail("This link is missing its token. Please use the full link from your provider.");
  try {
    const { data, error } = await window.supabase.rpc("get_invoice_public", { p_token: TOKEN });
    if (error) throw error;
    if (!data) return fail("This invoice could not be found. It may not have been sent yet.");
    INV = data;
    render();
  } catch (e) { console.error(e); fail("Something went wrong loading this invoice. Please try again."); }
});

function fail(msg) {
  document.getElementById("app").innerHTML = `<div class="cs-card"><div class="empty-state"><i class="fas fa-triangle-exclamation"></i><p>${esc(msg)}</p></div></div>`;
}

const balanceOf = i => Math.max(0, r2((Number(i.total) || 0) - (Number(i.amount_paid) || 0)));

function render() {
  const i = INV, b = i.business || {}, bal = balanceOf(i), due = invoiceDue(i);
  const paid = i.status === "paid" || bal === 0;
  let pay = "";
  if (paid) {
    pay = `<div class="cs-card" style="text-align:center"><span class="paid-stamp">PAID</span><p class="muted" style="margin-top:12px">Thank you for your business.</p></div>`;
  } else if (i.status === "cancelled") {
    pay = `<div class="cs-card"><p class="muted">This invoice has been cancelled.</p></div>`;
  } else if (i.payment_method === "paystack") {
    pay = `<div class="cs-card"><h4 style="margin-bottom:12px">Pay online</h4>
      <button class="btn btn-primary btn-block" id="payBtn"><i class="fas fa-lock"></i> ${due.isDeposit ? "Pay deposit" : "Pay now with Paystack"} — ${zar(due.now)}</button>
      ${due.isDeposit ? `<button class="btn btn-ghost btn-block" id="payFullBtn" style="margin-top:10px">Pay the full ${zar(bal)} instead</button>` : ""}
      <p class="form-note" style="text-align:center">Secure card payment powered by Paystack.</p>
      <p class="form-error" id="payError" role="alert"></p></div>`;
  } else if (b.bank) {
    const rows = [["Bank", b.bank.bank_name], ["Account holder", b.bank.bank_account_holder], ["Account number", b.bank.bank_account_number],
      ["Account type", b.bank.bank_account_type], ["Branch", b.bank.bank_branch_name], ["Branch code", b.bank.bank_branch_code], ["Swift", b.bank.bank_swift_code]].filter(r => r[1]);
    pay = `<div class="cs-card"><h4 style="margin-bottom:12px">Payment details (EFT)</h4>${rows.map(r => `<div class="pay-row"><span>${r[0]}</span><strong>${esc(r[1])}</strong></div>`).join("")}
      <div class="pay-row"><span>${due.isDeposit ? "Deposit to pay now" : "Amount to pay"}</span><strong>${zar(due.now)}</strong></div>
      <p class="form-note">Please use <strong>${esc(i.invoice_number)}</strong> as the payment reference.</p></div>`;
  }

  document.getElementById("app").innerHTML = `
    <div class="cs-card">
      <div class="inv-head">
        <div><h1>${b.vat_enabled ? "Tax Invoice" : "Invoice"}</h1><p class="muted">${esc(i.invoice_number)}</p></div>
        <div style="text-align:right">${docStatusBadge(i.status)}<p class="muted" style="font-size:.85rem;margin-top:6px">Issued ${esc(longDate(i.issue_date))}${i.due_date ? `<br>Due ${esc(longDate(i.due_date))}` : ""}</p></div>
      </div>
      <div class="cs-parties">
        <div><div class="lbl">From</div><strong>${esc(b.company_name || "")}</strong><br><span class="muted">t/a L.C Digital Solution WebCraft Studios</span><br>
          <span class="muted">${esc(b.company_address || "")}</span><br><span class="muted">${esc(b.company_email || "")}</span>${b.registration_no ? `<br><span class="muted">Reg. ${esc(b.registration_no)}</span>` : ""}</div>
        <div><div class="lbl">Bill to</div><strong>${esc(i.client_name)}</strong>${i.client_company ? `<br>${esc(i.client_company)}` : ""}${i.client_email ? `<br><span class="muted">${esc(i.client_email)}</span>` : ""}${i.client_address ? `<br><span class="muted">${esc(i.client_address)}</span>` : ""}</div>
      </div>
      <div class="table-scroll"><table class="data-table"><thead><tr><th>Description</th><th>Qty</th><th>Unit</th><th>Total</th></tr></thead><tbody>
        ${(i.items || []).map(it => `<tr><td>${esc(it.description)}</td><td>${it.quantity}</td><td>${zar(it.unit_price)}</td><td>${zar((it.quantity || 0) * (it.unit_price || 0))}</td></tr>`).join("")}
      </tbody></table></div>
      <div class="invoice-totals" style="max-width:340px;margin-left:auto">
        <div class="tot-row"><span>Subtotal</span><span>${zar(i.subtotal)}</span></div>
        ${Number(i.discount) > 0 ? `<div class="tot-row"><span>Discount</span><span>−${zar(i.discount)}</span></div>` : ""}
        ${Number(i.vat_amount) > 0 ? `<div class="tot-row"><span>VAT (${i.vat_percent}%)</span><span>${zar(i.vat_amount)}</span></div>` : ""}
        <div class="tot-row tot-grand"><span>Total</span><span>${zar(i.total)}</span></div>
        ${Number(i.amount_paid) > 0 ? `<div class="tot-row"><span>Paid</span><span>−${zar(i.amount_paid)}</span></div>` : ""}
        ${paid || i.status === "cancelled" ? "" : due.isDeposit
          ? `<div class="tot-row"><strong>Deposit due now</strong><strong>${zar(due.now)}</strong></div><div class="tot-row"><span>Balance after deposit</span><span>${zar(due.later)}</span></div>`
          : `<div class="tot-row"><strong>Balance due</strong><strong>${zar(bal)}</strong></div>`}
      </div>
      ${i.notes ? `<p class="muted" style="margin-top:14px;white-space:pre-wrap">${esc(i.notes)}</p>` : ""}
      ${i.payment_terms && !paid && !(due.deposit > 0 && !i.due_date) ? `<p class="form-note" style="margin-top:10px">${esc(effectiveTerms(i.payment_terms, i.due_date))}</p>` : ""}
    </div>
    ${pay}
    <div style="text-align:center"><button class="btn btn-ghost" id="pdfBtn"><i class="fas fa-file-pdf"></i> Download PDF</button></div>`;
  document.getElementById("payBtn")?.addEventListener("click", () => startPay("payBtn"));
  document.getElementById("payFullBtn")?.addEventListener("click", () => startPay("payFullBtn", "full"));
  document.getElementById("pdfBtn").addEventListener("click", () => {
    saveInvoicePdf("invoice-pdf-public", { token: TOKEN }).catch(e => alert("Couldn't create the PDF: " + e.message));
  });
  if (new URLSearchParams(location.search).get("paid") || new URLSearchParams(location.search).get("reference")) {
    const note = document.createElement("div");
    note.className = "cs-card"; note.innerHTML = `<p><i class="fas fa-circle-check" style="color:#16a34a"></i> Thank you — we're confirming your payment. This page updates within a minute; refresh if it still shows a balance.</p>`;
    document.getElementById("app").prepend(note);
  }
}

async function startPay(btnId, pay) {
  const btn = document.getElementById(btnId), err = document.getElementById("payError");
  err.style.display = "none"; btn.disabled = true;
  const old = btn.innerHTML; btn.innerHTML = '<span class="spinner"></span> Opening Paystack…';
  try {
    const r = await callFn("paystack-init", { kind: "invoice", token: TOKEN, pay: pay || "due", callback_url: location.href.split("&reference")[0] });
    if (!r.authorization_url) throw new Error("No payment link returned.");
    location.href = r.authorization_url;
  } catch (e) {
    err.textContent = "We couldn't start the payment: " + e.message + " Please contact your provider."; err.style.display = "block";
    btn.disabled = false; btn.innerHTML = old;
  }
}
