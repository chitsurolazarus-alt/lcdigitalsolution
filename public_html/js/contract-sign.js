/* ==========================================================
   contract-sign.js — public, UNauthenticated signing page.
   Talks to Supabase ONLY through the security-definer RPCs
   get_contract_public / sign_contract_v2 (anon key). It can
   never read or list the contracts table.
   The client never chooses how to pay: the page shows exactly
   the payment method the admin set on the contract.
   ========================================================== */

let TOKEN = null;
let PAD = null;
let DATA = null;       // contract as returned by get_contract_public
let sigMode = "draw";  // "draw" | "type"

/* flat business object for the PDF helpers (they read bank_* at top level) */
function pdfBusiness() {
  const b = DATA.business || {};
  return Object.assign({}, b, b.bank || {});
}
function pdfContract() {
  return Object.assign({}, DATA, { status: DATA.status });
}

document.addEventListener("DOMContentLoaded", async () => {
  TOKEN = new URLSearchParams(location.search).get("token");
  if (!TOKEN) return renderError("This link is missing its token. Please use the full link from your provider.");
  await loadContract();
});

async function loadContract() {
  try {
    const { data, error } = await window.supabase.rpc("get_contract_public", { p_token: TOKEN });
    if (error) throw error;
    if (!data) return renderError("This contract could not be found. It may have been cancelled or the link has expired.");
    DATA = data;
    if (DATA.status === "signed") return renderSigned();
    renderContract();
  } catch (err) {
    console.error(err);
    renderError("Something went wrong loading this contract. Please try again or contact your provider.");
  }
}

/* ---------- the agreement (numbered clauses) ---------- */
function clausesHTML(d) {
  if (!Array.isArray(d.clauses) || !d.clauses.length) return `<div class="cs-body">${esc(d.contract_body)}</div>`;
  return `<div class="cl-wrap">` + d.clauses.map(cl => `
    <section class="cl">
      <h4><span class="cl-no">${cl.no}.</span> ${esc(cl.title)}</h4>
      ${(cl.paras || []).map(p => `<p>${esc(p)}</p>`).join("")}
      ${(cl.bullets || []).length ? `<ul>${cl.bullets.map(b => b.endsWith(":") ? `<li class="cl-sub">${esc(b)}</li>` : `<li>${esc(b)}</li>`).join("")}</ul>` : ""}
      ${cl.table === "schedule" && Array.isArray(d.payment_schedule) && d.payment_schedule.length ? scheduleTable(d.payment_schedule) : ""}
    </section>`).join("") + `</div>`;
}
function scheduleTable(rows) {
  return `<div class="table-scroll"><table class="data-table"><thead><tr><th>#</th><th>Payment</th><th>Due</th><th>Amount</th><th>Balance</th></tr></thead><tbody>` +
    rows.map(r => `<tr><td>${r.no}</td><td>${esc(r.label)}</td><td>${esc(longDate(r.due))}</td><td>${zar(r.amount)}</td><td>${zar(r.balance)}</td></tr>`).join("") + `</tbody></table></div>`;
}

function partiesHTML(d) {
  const b = d.business || {};
  return `<div class="cs-parties">
    <div><div class="lbl">Service provider</div><strong>${esc(b.company_name || "")}</strong><br><span class="muted">t/a L.C Digital Solution WebCraft Studios</span><br>
      <span class="muted">${esc(b.company_address || "")}</span><br><span class="muted">${esc(b.company_email || "")}</span></div>
    <div><div class="lbl">Client</div><strong>${esc(d.client_name)}</strong>${d.client_company ? `<br>${esc(d.client_company)}` : ""}${d.client_email ? `<br><span class="muted">${esc(d.client_email)}</span>` : ""}${d.client_phone ? `<br><span class="muted">${esc(d.client_phone)}</span>` : ""}${d.client_address ? `<br><span class="muted">${esc(d.client_address)}</span>` : ""}${d.client_id_no ? `<br><span class="muted">ID / Reg: ${esc(d.client_id_no)}</span>` : ""}</div>
  </div>`;
}

function summaryHTML(d) {
  const rec = d.billing_type === "recurring";
  const cells = [];
  cells.push(`<div><div class="lbl">Service</div><div class="val" style="font-size:.9rem;font-weight:500">${esc(d.service_description || "—")}</div></div>`);
  cells.push(rec
    ? `<div><div class="lbl">Subscription</div><div class="val">${zar(d.recurring_amount)} <span style="font-size:.75rem;color:var(--text-lo)">every ${esc((INTERVAL_WORD[d.billing_interval] || "month").split(" ")[0])}</span></div></div>`
    : `<div><div class="lbl">Total value</div><div class="val">${zar(d.total_amount)}</div></div>`);
  cells.push(`<div><div class="lbl">Deposit</div><div class="val">${Number(d.deposit_amount) > 0 ? zar(d.deposit_amount) : "None required"}</div></div>`);
  cells.push(`<div><div class="lbl">${rec ? "Start date" : "Payment"}</div><div class="val" style="font-size:.9rem">${rec ? esc(d.start_date ? longDate(d.start_date) : "On signing") : (d.payment_method === "paystack" ? "Online (Paystack)" : "EFT")}</div></div>`);
  if (d.split) cells.push(`<div><div class="lbl">First month only</div><div class="val" style="font-size:.9rem">${zar(d.split.a)} by ${esc(longDate(d.split.a_by))}, then ${zar(d.split.b)} by ${esc(longDate(d.split.b_by))}</div></div>`);
  return `<div class="cs-meta">${cells.join("")}</div>`;
}

function renderContract() {
  const d = DATA;
  document.getElementById("app").innerHTML = `
    <div class="cs-card">
      <div class="cs-client">Service Agreement</div>
      <p class="muted" style="font-size:.85rem;margin-bottom:10px">${esc(d.contract_number || "")} · Please review the agreement below, then sign.</p>
      ${partiesHTML(d)}
      ${summaryHTML(d)}
      ${clausesHTML(d)}
      <div class="cs-divider"></div>
      <div id="signArea"></div>
    </div>`;
  renderSignForm();
}

/* ---------------- SIGNING FORM ---------------- */
function renderSignForm() {
  const d = DATA, rec = d.billing_type === "recurring";
  const area = document.getElementById("signArea");
  area.innerHTML = `
    <h4 style="margin:4px 0 12px;font-size:1rem">Sign this agreement</h4>
    ${rec ? `<div class="notice-box"><strong>Notice period: ${Number(d.notice_days) || 30} days.</strong> Either party may cancel by giving ${Number(d.notice_days) || 30} days' (one month's) written notice. Charges continue during the notice period.${d.payment_method === "paystack" ? ` By signing, you authorise L.C Digital Solution to charge your card${d.card_from ? "," : ""} ${d.card_from ? `from ${esc(longDate(d.card_from))}, ` : ""}${zar(d.recurring_amount)} every ${esc((INTERVAL_WORD[d.billing_interval] || "month").split(" ")[0])} via Paystack until cancelled in writing.` : ""}</div>` : ""}
    <p class="form-note" style="margin:0 0 10px">Please check your details below are correct, and fill in anything that is missing. All fields marked * are required.</p>
    <div class="form-row">
      <div class="form-field"><label for="signName">Full name *</label><input type="text" id="signName" value="${esc(d.client_name)}" autocomplete="name"></div>
      <div class="form-field"><label for="signEmail">Email *</label><input type="email" id="signEmail" value="${esc(d.client_email || "")}" autocomplete="email" placeholder="you@example.com" required></div>
    </div>
    <div class="form-row">
      <div class="form-field"><label for="signPhone">Phone *</label><input type="tel" id="signPhone" value="${esc(d.client_phone || "")}" placeholder="e.g. 082 123 4567" autocomplete="tel" required></div>
      <div class="form-field"><label for="signCompany">Company <span class="muted">(optional)</span></label><input type="text" id="signCompany" value="${esc(d.client_company || "")}" autocomplete="organization"></div>
    </div>
    <div class="form-row">
      <div class="form-field"><label for="signIdNo">ID number or company registration no. *</label><input type="text" id="signIdNo" value="${esc(d.client_id_no || "")}" placeholder="SA ID number, or company reg. no." required></div>
      <div class="form-field"><label for="signAddress">Address *</label><input type="text" id="signAddress" value="${esc(d.client_address || "")}" placeholder="Street, suburb, city, postal code" autocomplete="street-address" required></div>
    </div>

    <div class="sig-tabs" role="tablist">
      <button type="button" class="active" id="tabDraw" role="tab" aria-selected="true">Draw</button>
      <button type="button" id="tabType" role="tab" aria-selected="false">Type my name</button>
    </div>
    <div id="sigDrawBox">
      <div class="sig-wrap"><button type="button" class="btn btn-ghost btn-sm sig-clear" id="sigClear"><i class="fas fa-eraser"></i> Clear</button><canvas id="sigPad" aria-label="Signature pad"></canvas></div>
      <p class="form-note">Draw with your finger or mouse.</p>
    </div>
    <div id="sigTypeBox" style="display:none">
      <div class="sig-typed" id="sigTyped" aria-live="polite"></div>
      <p class="form-note">Your typed name will be used as your signature.</p>
    </div>

    <div class="agree-row">
      <input type="checkbox" id="signAgree">
      <label for="signAgree" style="font-weight:400">I have read and agree to the terms of this agreement, and I agree to sign it electronically.</label>
    </div>
    <p class="form-error" id="signError" role="alert"></p>
    <button class="btn btn-primary btn-block" id="signSubmit" style="margin-top:12px"><i class="fas fa-signature"></i> Sign &amp; Submit</button>`;

  initSignaturePad();
  document.getElementById("signSubmit").addEventListener("click", submitSignature);
  document.getElementById("sigClear").addEventListener("click", () => PAD.clear());
  document.getElementById("tabDraw").addEventListener("click", () => setSigMode("draw"));
  document.getElementById("tabType").addEventListener("click", () => setSigMode("type"));
  document.getElementById("signName").addEventListener("input", updateTyped);
  updateTyped();
}

function setSigMode(m) {
  sigMode = m;
  document.getElementById("sigDrawBox").style.display = m === "draw" ? "" : "none";
  document.getElementById("sigTypeBox").style.display = m === "type" ? "" : "none";
  document.getElementById("tabDraw").classList.toggle("active", m === "draw");
  document.getElementById("tabType").classList.toggle("active", m === "type");
  document.getElementById("tabDraw").setAttribute("aria-selected", m === "draw");
  document.getElementById("tabType").setAttribute("aria-selected", m === "type");
  if (m === "draw") fitPad();
}
function updateTyped() {
  const el = document.getElementById("sigTyped");
  if (el) el.textContent = document.getElementById("signName").value.trim() || "Your name";
}
/* Render the typed name to a PNG so it is stored exactly like a drawn signature. */
function typedSignaturePNG(name) {
  const c = document.createElement("canvas"); c.width = 900; c.height = 220;
  const x = c.getContext("2d");
  x.clearRect(0, 0, c.width, c.height);
  x.fillStyle = "#0b1a3a"; x.textBaseline = "middle";
  let size = 110;
  do { x.font = `italic ${size}px "Segoe Script","Brush Script MT","Snell Roundhand",cursive`; size -= 6; }
  while (x.measureText(name).width > c.width - 60 && size > 28);
  x.fillText(name, 30, c.height / 2);
  return c.toDataURL("image/png");
}

function fitPad() {
  const canvas = document.getElementById("sigPad");
  if (!canvas || !PAD) return;
  const ratio = Math.max(window.devicePixelRatio || 1, 1);
  const w = canvas.offsetWidth, h = canvas.offsetHeight;
  if (!w) return;
  canvas.width = w * ratio; canvas.height = h * ratio;
  canvas.getContext("2d").scale(ratio, ratio);
  PAD.clear();
}
function initSignaturePad() {
  const canvas = document.getElementById("sigPad");
  hardenSignatureCanvas(canvas);
  PAD = new SignaturePad(canvas, { backgroundColor: "rgba(0,0,0,0)", penColor: "#0b1a3a" });
  fitPad();
  window.addEventListener("resize", () => {
    const data = PAD.toData(); fitPad();
    try { PAD.fromData(data); } catch (e) {}
  });
}

async function submitSignature() {
  const v = id => document.getElementById(id).value.trim();
  const name = v("signName"), email = v("signEmail"), phone = v("signPhone");
  const errEl = document.getElementById("signError");
  errEl.style.display = "none";
  if (!name) return showSignError("Please enter your full name.");
  if (!/^\S+@\S+\.\S+$/.test(email)) return showSignError("Please enter a valid email address.");
  if (!phone) return showSignError("Please enter your phone number.");
  if (!v("signIdNo")) return showSignError("Please enter your ID number (or company registration number).");
  if (!v("signAddress")) return showSignError("Please enter your address.");
  if (!document.getElementById("signAgree").checked) return showSignError("You must agree to the terms before signing.");
  if (sigMode === "draw" && PAD.isEmpty()) return showSignError("Please draw your signature in the box, or switch to “Type my name”.");

  const btn = document.getElementById("signSubmit");
  btn.disabled = true; btn.innerHTML = '<span class="spinner"></span> Submitting…';
  try {
    const signature = sigMode === "draw" ? PAD.toDataURL("image/png") : typedSignaturePNG(name);
    const { data, error } = await window.supabase.rpc("sign_contract_v2", {
      p_token: TOKEN, p_name: name, p_signature: signature, p_agree: true, p_sig_type: sigMode === "draw" ? "drawn" : "typed",
      p_phone: phone, p_email: email, p_company: v("signCompany"), p_address: v("signAddress"), p_id_no: v("signIdNo"),
    });
    if (error) throw error;
    if (data && data.ok) { await loadContract(); window.scrollTo({ top: 0, behavior: "smooth" }); return; }
    if (data && data.error === "missing_details") return showSignError("Please fill in your email, phone, ID / registration number and address.");
    showSignError("This contract could not be signed — it may already be signed or is no longer available.");
  } catch (err) {
    console.error(err);
    showSignError("Something went wrong submitting your signature. Please try again.");
  } finally {
    const b = document.getElementById("signSubmit");
    if (b) { b.disabled = false; b.innerHTML = '<i class="fas fa-signature"></i> Sign &amp; Submit'; }
  }
}

function showSignError(msg) {
  const el = document.getElementById("signError");
  if (!el) return;
  el.textContent = msg; el.style.display = "block";
  el.scrollIntoView({ behavior: "smooth", block: "center" });
}

/* ---------- signed (read-only) view + payment ---------- */
function payableNow(d) {
  if (d.billing_type === "recurring") return { amount: Number(d.recurring_amount) || 0, label: `Subscribe — ${zar(d.recurring_amount)} / ${(INTERVAL_WORD[d.billing_interval] || "month").split(" ")[0]}`, sub: "Card payment, renews automatically" };
  if (Number(d.deposit_amount) > 0) return { amount: Number(d.deposit_amount), label: `Pay deposit ${zar(d.deposit_amount)} with Paystack`, sub: "" };
  const first = (d.payment_schedule || [])[0];
  if (first) return { amount: Number(first.amount), label: `Pay ${zar(first.amount)} with Paystack`, sub: first.label };
  return { amount: Number(d.total_amount) || 0, label: `Pay ${zar(d.total_amount)} with Paystack`, sub: "" };
}

function bankPanel(bank) {
  if (!bank) return "";
  const rows = [["Bank", bank.bank_name], ["Account holder", bank.bank_account_holder], ["Account number", bank.bank_account_number],
    ["Account type", bank.bank_account_type], ["Branch", bank.bank_branch_name], ["Branch code", bank.bank_branch_code], ["Swift", bank.bank_swift_code]].filter(r => r[1]);
  return `<div class="pay-panel"><h4>Payment details (EFT)</h4>${rows.map(r => `<div class="pay-row"><span>${r[0]}</span><strong>${esc(r[1])}</strong></div>`).join("")}
    <p class="form-note">Use <strong>${esc(DATA.contract_number || "your name")}</strong> as the payment reference.</p></div>`;
}

function renderSigned() {
  const d = DATA, pay = payableNow(d);
  const justNow = d.signed_at && (Date.now() - new Date(d.signed_at).getTime()) < 10 * 60 * 1000;
  let payHTML = "";
  const parts = d.split ? `<div class="pay-panel" style="margin-bottom:22px"><h4>Your first month</h4><div class="pay-row"><span>By ${esc(longDate(d.split.a_by))}</span><strong style="white-space:nowrap">${zar(d.split.a)}</strong></div><div class="pay-row"><span>By ${esc(longDate(d.split.b_by))}</span><strong style="white-space:nowrap">${zar(d.split.b)}</strong></div><div class="pay-row"><span>From ${esc(longDate(d.split.from))}, every month</span><strong style="white-space:nowrap">${zar(d.recurring_amount)}</strong></div>${d.card_later ? `<p class="form-note">Pay the first month by EFT. From ${esc(longDate(d.card_from))} you pay by card, and the button for that will be on this page.</p>` : ""}</div>` : "";
  if (d.card_later) payHTML = parts + bankPanel(d.business?.bank);
  else if (d.payment_method === "paystack" && pay.amount > 0) {
    payHTML = `<div class="pay-panel"><h4>${d.billing_type === "recurring" ? "Start your subscription" : "Pay online"}</h4>
      <button class="btn btn-primary btn-block" id="paystackBtn"><i class="fas fa-lock"></i> ${esc(pay.label)}</button>
      ${pay.sub ? `<p class="form-note" style="text-align:center">${esc(pay.sub)}</p>` : ""}<p class="form-error" id="payError" role="alert"></p></div>`;
  } else if (d.payment_method === "eft") {
    payHTML = parts + bankPanel(d.business?.bank);
  }
  document.getElementById("app").innerHTML = `
    <div class="cs-card cs-success">
      <i class="fas fa-circle-check"></i>
      <h3 style="margin-bottom:8px">${justNow ? `Thank you, ${esc(d.signed_name)}!` : "Signed agreement"}</h3>
      <p class="muted" style="color:var(--text-lo)">${esc(d.contract_number || "")} was signed on ${esc(longDateTime(d.signed_at))}. This agreement is now read-only.</p>
    </div>
    ${payHTML ? `<div class="cs-card">${payHTML}</div>` : ""}
    <div class="cs-card">
      <div style="display:flex;gap:10px;flex-wrap:wrap">
        <button class="btn btn-primary" id="downloadSignedBtn"><i class="fas fa-download"></i> Download PDF</button>
      </div>
      <div class="cs-divider"></div>
      ${partiesHTML(d)}${summaryHTML(d)}${clausesHTML(d)}
      <div class="cs-divider"></div>
      <h4 style="font-size:.95rem;margin-bottom:8px">Signatures</h4>
      <div class="cs-parties">
        <div><div class="lbl">Client</div>${d.signed_signature_data ? `<img src="${d.signed_signature_data}" alt="Client signature" class="sig-img">` : ""}<strong>${esc(d.signed_name)}</strong><br><span class="muted">${esc(longDateTime(d.signed_at))}</span></div>
        <div><div class="lbl">Service provider</div><img id="provSig" alt="" class="sig-img"><strong>${esc(providerSigner(d, d.business).name)}</strong><br><span class="muted">${esc(providerSigner(d, d.business).title)} · ${esc(longDateTime(d.provider_signed_at || d.signed_at))}</span></div>
      </div>
      <p class="form-note" style="margin-top:10px;word-break:break-all">Electronic signature record · IP ${esc(d.signed_ip || "—")} · Document hash (SHA-256) ${esc(d.doc_hash || "—")}</p>
    </div>`;
  providerSignature(d, d.business).then((x) => { const i = document.getElementById("provSig"); if (i) x ? i.src = x : i.remove(); });
  document.getElementById("downloadSignedBtn").addEventListener("click", downloadSignedContractPdf);
  document.getElementById("paystackBtn")?.addEventListener("click", startPaystack);
}

async function startPaystack() {
  const btn = document.getElementById("paystackBtn"), err = document.getElementById("payError");
  err.style.display = "none"; btn.disabled = true;
  const old = btn.innerHTML; btn.innerHTML = '<span class="spinner"></span> Opening Paystack…';
  try {
    const r = await callFn("paystack-init", { kind: "contract", token: TOKEN, callback_url: location.href });
    if (!r.authorization_url) throw new Error("No payment link returned.");
    location.href = r.authorization_url;
  } catch (e) {
    err.textContent = "We couldn't start the payment: " + e.message + " Please contact your provider."; err.style.display = "block";
    btn.disabled = false; btn.innerHTML = old;
  }
}

async function downloadSignedContractPdf() {
  if (!window.jspdf || !window.jspdf.jsPDF) { alert("PDF library not loaded."); return; }
  await generateContractPDF(pdfContract(), pdfBusiness());
}

function renderError(msg) {
  document.getElementById("app").innerHTML = `
    <div class="cs-card"><div class="empty-state"><i class="fas fa-triangle-exclamation"></i><p>${esc(msg)}</p></div></div>`;
}
