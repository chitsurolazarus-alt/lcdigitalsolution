/* ==========================================================
   contract-builder.js — turns structured contract data into
   numbered, CONDITIONAL clauses. Pure functions: used by the
   dashboard (preview + save), the public signing page and the
   PDF generator, so all three always agree.

   Clause object: { title, paras: [string], bullets: [string], table?: "schedule" }
   ========================================================== */

const PROVIDER_LEGAL = "LC Global Holdings (Pty) Ltd t/a L.C Digital Solution WebCraft Studios";

const CONTRACT_TYPES = {
  website: {
    label: "Website development",
    scope: "Design, development and launch of a responsive business website as described in the service description.",
    deliverables: ["Responsive website (mobile, tablet, desktop)", "Contact form and WhatsApp integration", "Basic on-page SEO set-up", "Launch and handover"],
    revisions: 2, timeline: "Approximately 2–4 weeks from receipt of the deposit and all client content.",
  },
  care_plan: {
    label: "Website care plan (monthly hosting / domain / maintenance)",
    scope: "Ongoing hosting, domain and database management, monitoring, backups and maintenance of the Client's website.",
    deliverables: ["Managed hosting and uptime monitoring", "Domain renewal and DNS management", "Database hosting and backups", "Security updates and minor content changes"],
    revisions: 0, timeline: "Ongoing, renewing every billing period until cancelled in terms of this agreement.",
  },
  graphic_design: {
    label: "Graphic design",
    scope: "Creation of the graphic design work described in the service description, supplied as print-ready and web-ready files.",
    deliverables: ["Agreed design concepts", "Final artwork in PDF, PNG and editable source formats", "Print-ready files where applicable"],
    revisions: 3, timeline: "Approximately 5–10 working days from receipt of the deposit and all client content.",
  },
  document_design: {
    label: "Document design (company profile / tender / CV / business plan)",
    scope: "Professional layout and design of the document described in the service description, using content supplied by the Client.",
    deliverables: ["Designed document in PDF", "Editable source file (Word / design file)", "One round of proofreading for layout consistency"],
    revisions: 2, timeline: "Approximately 3–7 working days from receipt of the deposit and all client content.",
  },
  video_motion: {
    label: "Video and motion graphics",
    scope: "Editing of footage supplied by the Client and/or creation of motion graphics as described in the service description. No filming or photography is included.",
    deliverables: ["Edited video in MP4 (agreed resolution)", "Motion graphics / animated assets as specified", "Optimised versions for social media where requested"],
    revisions: 2, timeline: "Approximately 5–10 working days from receipt of the deposit and all footage and assets.",
  },
  custom: {
    label: "Custom / other service",
    scope: "", deliverables: [], revisions: 2, timeline: "As agreed in writing between the parties.",
  },
};

/* Instalment plan: deposit (if any) + n equal monthly instalments of the balance. */
function buildSchedule(total, deposit, n, firstDue) {
  n = parseInt(n, 10) || 1;
  total = Number(total) || 0; deposit = Number(deposit) || 0;
  if (n <= 1) {
    // Pay-in-full: no schedule, unless there is a deposit — then show deposit + balance.
    if (!(deposit > 0) || deposit >= total) return [];
    return [
      { no: 1, label: "Deposit", due: firstDue || isoToday(), amount: r2(deposit), status: "pending", balance: r2(total - deposit) },
      { no: 2, label: "Balance", due: "On completion", amount: r2(total - deposit), status: "pending", balance: 0 },
    ];
  }
  const rows = [];
  let no = 1, running = total;
  let due = firstDue || isoToday();
  if (deposit > 0) {
    running = r2(running - deposit);
    rows.push({ no: no++, label: "Deposit", due, amount: r2(deposit), status: "pending", balance: running });
    due = addMonthsISO(due, 1);
  }
  const base = Math.floor(((total - deposit) / n) * 100) / 100;
  for (let i = 1; i <= n; i++) {
    const amt = i === n ? r2(total - deposit - base * (n - 1)) : base;
    running = r2(running - amt);
    rows.push({ no: no++, label: `Instalment ${i} of ${n}`, due, amount: amt, status: "pending", balance: Math.max(0, running) });
    due = addMonthsISO(due, 1);
  }
  return rows;
}

function _list(arr) {
  if (Array.isArray(arr)) return arr.map(s => String(s).trim()).filter(Boolean);
  return String(arr || "").split(/\n/).map(s => s.trim()).filter(Boolean);
}

/* c: contract fields; b: business settings (needs company_email) */
function buildClauses(c, b) {
  b = b || {};
  const out = [];
  const recurring = c.billing_type === "recurring";
  const interval = c.billing_interval || "monthly";
  const intWord = INTERVAL_WORD[interval] || "month";
  const intAdv = INTERVAL_ADV[interval] || "monthly";
  const total = Number(c.total_amount) || 0;
  const deposit = Number(c.deposit_amount) || 0;
  const recAmt = Number(c.recurring_amount) || 0;
  const paystack = c.payment_method === "paystack";
  const noticeDays = Number(c.notice_days) || 30;
  const email = b.company_email || "lazaruschitsuro@lcdigitalsolution.co.za";
  const clientLabel = c.client_company ? `${c.client_name} (${c.client_company})` : c.client_name;
  const type = c.service_type || "custom";
  const deliverables = _list(c.deliverables);
  const schedule = Array.isArray(c.payment_schedule) ? c.payment_schedule : [];

  // 1. Services
  {
    const paras = [`${PROVIDER_LEGAL} ("the Service Provider") agrees to provide the following services to ${clientLabel || "the Client"} ("the Client"):`];
    if (c.service_description) paras.push(c.service_description);
    if (c.scope) paras.push("Scope of work: " + c.scope);
    if (c.timeline) paras.push("Timeline: " + String(c.timeline).trim().replace(/[.\s]*$/, ".") + (c.start_date ? ` Start date: ${longDate(c.start_date)}.` : ""));
    else if (c.start_date) paras.push(`Start date: ${longDate(c.start_date)}.`);
    out.push({ title: "Services", paras, bullets: deliverables.length ? ["Deliverables:", ...deliverables] : [] });
  }

  // 2. Fees & Payment
  {
    const paras = [];
    if (recurring) {
      paras.push(`The Client will pay ${zar(recAmt)} every ${intWord} (${intAdv}) for the services.`);
      if (total > 0) paras.push(`A once-off set-up fee of ${zar(total)} also applies.`);
    } else {
      paras.push(`The total fee for the services is ${zar(total)}.`);
      if (schedule.length) paras.push("The fee is payable in instalments according to the payment schedule below.");
    }
    paras.push(deposit > 0 ? `A deposit of ${zar(deposit)}${c.deposit_percent ? ` (${r2(c.deposit_percent)}%)` : ""} is payable as set out in the Deposit clause.` : "No deposit required.");
    paras.push(paystack
      ? "Payment is made online through Paystack. The Service Provider will send the Client a secure payment link."
      : "Payment is made by EFT to the banking details shown with this agreement and on each invoice, using the document number as the payment reference.");
    paras.push("The Service Provider is not VAT registered, so no VAT is charged unless stated on an invoice.");
    out.push({ title: "Fees & Payment", paras, bullets: [], table: schedule.length ? "schedule" : undefined });
  }

  // 3. Deposit — only if there is one
  if (deposit > 0) {
    const depRow = schedule.find(r => r.label === "Deposit");
    const depDue = depRow && depRow.due && !isNaN(new Date(depRow.due)) ? longDate(depRow.due) : null;
    out.push({ title: "Deposit", paras: [
      depDue ? `A deposit of ${zar(deposit)} is due on ${depDue}, on or before the start date, and before work begins.` : `A deposit of ${zar(deposit)} is due before work begins.`,
      "The deposit is non-refundable once work has started.",
    ], bullets: [] });
  }

  // 4. Subscription & Cancellation — only for recurring
  if (recurring) {
    const paras = [];
    if (paystack) {
      paras.push(`The client authorises L.C Digital Solution to charge their card the agreed amount every ${intWord} via Paystack until the subscription is cancelled in writing.`);
      paras.push(`Amount: ${zar(recAmt)} per ${intWord}. Card payment; the subscription renews automatically.`);
    } else {
      paras.push(`The Client will pay ${zar(recAmt)} every ${intWord} by EFT. The Service Provider will issue an invoice for each period.`);
    }
    paras.push(`Subscription start date: ${c.start_date ? longDate(c.start_date) : "the date this agreement is signed"}.`);
    paras.push(`Either party may cancel this subscription by giving ${noticeDays} days' (one month's) written notice. Charges continue during the notice period, and the final charge covers that period. Services remain active until the notice period ends.`);
    paras.push(`To cancel, email ${email} with the words "Cancel subscription" and the Client's name.`);
    paras.push("Failed card payments will be retried automatically for up to 14 days; if payment cannot be collected the Client will be sent a payment request.");
    out.push({ title: "Subscription & Cancellation", paras, bullets: [], notice: true });
  }

  // 5. Client responsibilities
  {
    const b5 = ["Supply all content, logos, text and brand assets promptly and in usable formats.",
      "Provide timely feedback and approvals; delays may move the delivery timeline.",
      "Confirm that the Client owns, or is licensed to use, everything supplied."];
    if (type === "graphic_design" || type === "document_design" || type === "website")
      b5.push("Supply photographs or licensed stock images. The Service Provider does not offer photography but will design with the Client's photos or licensed stock.");
    if (type === "video_motion") b5.push("Supply all footage, audio and music with the necessary usage rights. Only editing of client-supplied footage is included.");
    if (type === "care_plan") b5.push("Keep account and domain contact details up to date and tell the Service Provider before changing providers.");
    out.push({ title: "Client Responsibilities", paras: ["The Client agrees to:"], bullets: b5 });
  }

  // 6. Revisions
  {
    const n = c.revisions === undefined || c.revisions === null || c.revisions === "" ? 2 : Number(c.revisions);
    out.push({ title: "Revisions", paras: [
      n > 0
        ? `The fee includes ${n} round${n === 1 ? "" : "s"} of revisions to the agreed scope. Further changes, or changes outside the agreed scope, are quoted and charged separately.`
        : "Changes outside the agreed scope are quoted and charged separately.",
    ], bullets: [] });
  }

  // 7. Intellectual property
  out.push({ title: "Intellectual Property", paras: [
    "Ownership of the final deliverables transfers to the Client on receipt of full payment. Until then the Service Provider retains all rights and the Client may not use the work commercially.",
    "The Service Provider may show the finished work in its portfolio unless the Client objects in writing.",
  ], bullets: [] });

  // 8. Confidentiality
  out.push({ title: "Confidentiality", paras: [
    "Each party will keep the other's confidential information private and use it only for this agreement. This obligation continues after the agreement ends.",
  ], bullets: [] });

  // 9. Termination
  {
    const paras = [];
    if (recurring) paras.push("This agreement continues until cancelled in terms of the Subscription & Cancellation clause.");
    else paras.push(`Either party may cancel this agreement by giving ${noticeDays} days' (one month's) written notice. The Client pays for all work completed up to the date of cancellation.`);
    paras.push("Either party may terminate immediately if the other commits a material breach and does not remedy it within 7 days of written notice.");
    if (deposit > 0) paras.push("The deposit is non-refundable once work has started.");
    out.push({ title: "Termination", paras, bullets: [] });
  }

  // 10. General
  {
    const paras = [
      "This agreement is governed by the laws of the Republic of South Africa.",
      "It is the whole agreement between the parties and may only be changed in writing signed by both. Electronic signatures are valid and binding in terms of the Electronic Communications and Transactions Act 25 of 2002.",
    ];
    if (c.additional_terms && String(c.additional_terms).trim()) paras.push("Additional terms: " + String(c.additional_terms).trim());
    out.push({ title: "General", paras, bullets: [] });
  }

  return out.map((cl, i) => ({ ...cl, no: i + 1 }));
}

/* Plain-text rendering (stored in contracts.contract_body; also what legacy viewers show) */
function clausesToText(clauses, c) {
  const lines = [];
  clauses.forEach(cl => {
    lines.push(`${cl.no}. ${cl.title}`);
    cl.paras.forEach(p => lines.push(p));
    cl.bullets.forEach(b => lines.push(b.endsWith(":") ? b : "  • " + b));
    if (cl.table === "schedule" && c && Array.isArray(c.payment_schedule)) {
      c.payment_schedule.forEach(r => lines.push(`  ${r.no}. ${r.label} — due ${longDate(r.due)} — ${zar(r.amount)}`));
    }
    lines.push("");
  });
  return lines.join("\n").trim();
}
