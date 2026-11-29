/* ==========================================================
   legacy-pdf.js — jsPDF contract + invoice documents (Phase 5b layout)

   Contract:  letterhead · title + reference · parties · summary table ·
              numbered clauses (payment schedule rendered as a TABLE) ·
              signature blocks for BOTH parties · e-signature record · bank box (EFT only)
   Invoice:   letterhead · bill-to + status · items table · totals · terms
              (worded from the real due date) · payment instructions
   Both:      long dates ("11 November 2026"), "Page X of Y" on every page,
              compressed PDF + down-scaled signature images (small files).

   Depends on billing-common.js (zar, longDate, longDateTime, effectiveTerms, pageUrl),
   contract-builder.js (buildClauses) and pdf-share.js (savePdf).
   ========================================================== */
const ACCENT = [27, 117, 188];          // #1B75BC — matches the logo blue
const INK = [20, 24, 36], MUTED = [110, 118, 140], SOFT = [245, 247, 251], LINE = [222, 227, 237];
const PDF_MARGIN = 40;

/* ---------- images ---------- */
// Load an image as a data URL and capture its natural size so it is drawn proportionally.
async function loadImageInfo(url) {
  try {
    const res = await fetch(url);
    if (!res.ok) return null;
    const blob = await res.blob();
    const dataUrl = await new Promise((resolve, reject) => {
      const fr = new FileReader();
      fr.onload = () => resolve(fr.result);
      fr.onerror = () => reject(new Error("read failed"));
      fr.readAsDataURL(blob);
    });
    const format = /^data:image\/jpeg/.test(dataUrl) ? "JPEG" : "PNG";
    const dims = await new Promise((resolve) => {
      const im = new Image();
      im.onload = () => resolve({ w: im.naturalWidth || 200, h: im.naturalHeight || 200 });
      im.onerror = () => resolve({ w: 200, h: 200 });
      im.src = dataUrl;
    });
    return { dataUrl, format, w: dims.w, h: dims.h };
  } catch (e) { return null; }
}

/* Signatures are drawn on a high-DPI canvas (often 1–2 MB as PNG). Down-scale to print size and re-encode
   as JPEG on white: ~15 KB each, still crisp on paper. Falls back to the original outside a browser. */
async function shrinkImage(dataUrl, maxW, maxH) {
  if (!dataUrl) return null;
  const fallback = { dataUrl, format: /^data:image\/jpeg/.test(dataUrl) ? "JPEG" : "PNG", w: 0, h: 0 };
  if (typeof document === "undefined" || typeof Image === "undefined") return fallback;
  try {
    const im = await new Promise((res, rej) => { const i = new Image(); i.onload = () => res(i); i.onerror = rej; i.src = dataUrl; });
    const k = Math.min(1, maxW / im.naturalWidth, maxH / im.naturalHeight);
    const w = Math.max(1, Math.round(im.naturalWidth * k)), h = Math.max(1, Math.round(im.naturalHeight * k));
    const c = document.createElement("canvas"); c.width = w; c.height = h;
    const x = c.getContext("2d");
    x.fillStyle = "#fff"; x.fillRect(0, 0, w, h); x.drawImage(im, 0, 0, w, h);
    return { dataUrl: c.toDataURL("image/jpeg", 0.85), format: "JPEG", w, h };
  } catch (e) { return fallback; }
}

/* Draw an image inside a max box, keeping its proportions. Returns the drawn height. */
function drawImageFit(doc, img, x, y, maxW, maxH) {
  if (!img || !img.dataUrl) return 0;
  try {
    let ar = img.w && img.h ? img.w / img.h : 0;
    if (!ar) { const p = doc.getImageProperties(img.dataUrl); ar = p.width / p.height; }
    let w = maxW, h = w / ar;
    if (h > maxH) { h = maxH; w = h * ar; }
    doc.addImage(img.dataUrl, img.format, x, y + (maxH - h), w, h, undefined, "FAST");
    return h;
  } catch (e) { return 0; }
}

/* ---------- small helpers ---------- */
function formatMoney(n) { return zar(n); }
function formatDate(s) {
  if (!s) return "—";
  const d = new Date(s);
  if (isNaN(d.getTime())) return s;
  return d.toLocaleDateString("en-ZA", { day: "numeric", month: "long", year: "numeric" });
}
/* A schedule "due" is usually an ISO date, but can be text such as "On completion". */
function dueText(v) { return v && !isNaN(new Date(v)) ? longDate(v) : (v || "—"); }

/* "INV-2026-0004_Ms-Zviko_2026-11-10.pdf": number + client + date, safe on every OS. */
function pdfFileName(parts) {
  const clean = (v) => String(v == null ? "" : v).normalize("NFKD").replace(/[̀-ͯ]/g, "")
    .replace(/[^A-Za-z0-9._-]+/g, "-").replace(/-+/g, "-").replace(/^[-._]+|[-._]+$/g, "").slice(0, 40);
  return parts.map(clean).filter(Boolean).join("_") + ".pdf";
}

/* If `need` points won't fit above the footer, start a new page and return the new top. */
function ensureSpace(doc, y, need) {
  const pageH = doc.internal.pageSize.getHeight();
  if (y + need > pageH - 56) { doc.addPage(); return 50; }
  return y;
}

function newDoc() {
  const { jsPDF } = window.jspdf;
  return new jsPDF({ unit: "pt", format: "a4", compress: true });
}

/* ---------- letterhead ---------- */
function drawDocHeader(doc, s, title, rightLines, info) {
  const pageW = doc.internal.pageSize.getWidth();
  const margin = PDF_MARGIN, top = 40;

  let logoGap = 0;
  if (info && info.dataUrl) {
    try {
      const maxH = 48, ar = info.w / info.h;
      let h = maxH, w = h * ar;
      if (w > 130) { w = 130; h = w / ar; }
      doc.addImage(info.dataUrl, info.format, margin, top, w, h);
      logoGap = w + 16;
    } catch (e) {}
  }
  const tx = margin + logoGap, colGap = 16;
  const colW = (pageW - margin * 2 - logoGap - colGap) / 2;

  doc.setFont("helvetica", "bold"); doc.setFontSize(14); doc.setTextColor(...INK);
  doc.text(s.company_name || "LC GLOBAL HOLDINGS (PTY) LTD", tx, top + 11);

  let ly = top + 23;
  const regBits = [];
  if (s.registration_no) regBits.push("Reg. " + s.registration_no);
  if (s.tax_no) regBits.push("Tax " + s.tax_no);
  if (regBits.length) {
    doc.setFont("helvetica", "normal"); doc.setFontSize(8); doc.setTextColor(...MUTED);
    doc.text(regBits.join("    ·    "), tx, ly); ly += 11;
  }
  doc.setFont("helvetica", "normal"); doc.setFontSize(8); doc.setTextColor(80, 86, 102);
  const leftLines = doc.splitTextToSize(s.company_address || "", colW);
  const rightLinesAddr = doc.splitTextToSize(s.company_address2 || "", colW);
  let lyL = ly, lyR = ly;
  leftLines.forEach((ln) => { doc.text(ln, tx, lyL); lyL += 10; });
  rightLinesAddr.forEach((ln) => { doc.text(ln, tx + colW + colGap, lyR); lyR += 10; });
  ly = Math.max(lyL, lyR);

  const contact = [];
  if (s.company_phone) contact.push("Cell: " + s.company_phone);
  if (s.company_email) contact.push("Email: " + s.company_email);
  if (s.website) contact.push("Web: " + s.website);
  if (contact.length) { doc.text(contact.join("    "), tx, ly + 2); ly += 14; }

  doc.setDrawColor(...ACCENT); doc.setLineWidth(1.4);
  doc.line(margin, ly, pageW - margin, ly);
  ly += 24;

  doc.setFont("helvetica", "bold"); doc.setFontSize(22); doc.setTextColor(...INK);
  doc.text(title, margin, ly);
  if (rightLines && rightLines.length) {
    doc.setFont("helvetica", "normal"); doc.setFontSize(9.5); doc.setTextColor(90, 96, 112);
    let ry = ly - 8;
    rightLines.forEach((ln) => { doc.text(ln, pageW - margin, ry, { align: "right" }); ry += 13; });
  }
  return ly + 20;
}

/* Footer on EVERY page: rule, reference (left), website/email (centre), "Page X of Y" (right). */
function drawDocFooter(doc, s, ref) {
  const pageH = doc.internal.pageSize.getHeight(), pageW = doc.internal.pageSize.getWidth();
  const margin = PDF_MARGIN, y = pageH - 38;
  const center = [];
  if (s.website) center.push(s.website);
  if (s.company_email) center.push(s.company_email);
  const pages = doc.internal.getNumberOfPages();
  for (let p = 1; p <= pages; p++) {
    doc.setPage(p);
    doc.setDrawColor(...LINE); doc.setLineWidth(0.6);
    doc.line(margin, y, pageW - margin, y);
    doc.setFont("helvetica", "normal"); doc.setFontSize(8); doc.setTextColor(120, 126, 142);
    if (ref) doc.text(String(ref), margin, y + 12);
    doc.text(center.join("    ·    "), pageW / 2, y + 12, { align: "center" });
    doc.text("Page " + p + " of " + pages, pageW - margin, y + 12, { align: "right" });
  }
  doc.setPage(pages);
}

/* Section label: small accent caps + hairline. Keeps itself together with what follows. */
function sectionTitle(doc, text, y) {
  y = ensureSpace(doc, y, 60);
  const pageW = doc.internal.pageSize.getWidth();
  doc.setFont("helvetica", "bold"); doc.setFontSize(8.5); doc.setTextColor(...ACCENT);
  doc.text(String(text).toUpperCase(), PDF_MARGIN, y);
  doc.setDrawColor(...LINE); doc.setLineWidth(0.6);
  doc.line(PDF_MARGIN, y + 5, pageW - PDF_MARGIN, y + 5);
  return y + 18;
}

/* Rounded info box with a caption and wrapped lines. Returns the box height. */
function infoBox(doc, x, y, w, caption, lines, minH) {
  doc.setFont("helvetica", "normal"); doc.setFontSize(9);
  const wrapped = [];
  lines.filter(Boolean).forEach((l) => doc.splitTextToSize(String(l.t || l), w - 24).forEach((x2, i) => wrapped.push({ t: x2, b: !!l.b && i === 0, m: !!l.m })));
  const h = Math.max(minH || 0, 30 + wrapped.length * 12.5);
  doc.setFillColor(...SOFT); doc.setDrawColor(...LINE); doc.setLineWidth(0.6);
  doc.roundedRect(x, y, w, h, 6, 6, "FD");
  doc.setFont("helvetica", "bold"); doc.setFontSize(7.5); doc.setTextColor(...ACCENT);
  doc.text(caption.toUpperCase(), x + 12, y + 15);
  let ty = y + 30;
  wrapped.forEach((l) => {
    doc.setFont("helvetica", l.b ? "bold" : "normal"); doc.setFontSize(l.b ? 10 : 9);
    doc.setTextColor(...(l.m ? MUTED : INK));
    doc.text(l.t, x + 12, ty); ty += 12.5;
  });
  return h;
}

/* Multi-paragraph plain text (legacy template contracts). */
function drawParagraphs(doc, text, x, y, maxWidth, lineHeight, paraGap) {
  const paragraphs = String(text || "").split(/\n/);
  for (const para of paragraphs) {
    const trimmed = para.trim();
    if (!trimmed) { y = ensureSpace(doc, y + paraGap, 0); continue; }
    for (const ln of doc.splitTextToSize(trimmed, maxWidth)) {
      y = ensureSpace(doc, y, lineHeight);
      doc.setFont("helvetica", "normal"); doc.setFontSize(9.5); doc.setTextColor(30, 34, 46);
      doc.text(ln, x, y); y += lineHeight;
    }
    y += paraGap;
  }
  return y;
}

/* Payment schedule as a real table. */
function drawScheduleTable(doc, schedule, y) {
  doc.autoTable({
    startY: y,
    head: [["#", "Description", "Due date", "Amount", "Balance after"]],
    body: schedule.map((r) => [String(r.no), r.label || "", dueText(r.due), formatMoney(r.amount), formatMoney(r.balance)]),
    theme: "grid",
    styles: { font: "helvetica", fontSize: 9, cellPadding: 6, lineColor: LINE, lineWidth: 0.5, textColor: [30, 34, 46] },
    headStyles: { fillColor: ACCENT, textColor: 255, fontStyle: "bold", lineColor: ACCENT },
    alternateRowStyles: { fillColor: SOFT },
    columnStyles: { 0: { cellWidth: 28, halign: "center" }, 3: { halign: "right", cellWidth: 82 }, 4: { halign: "right", cellWidth: 92 } },
    margin: { left: PDF_MARGIN, right: PDF_MARGIN, top: 50, bottom: 60 },
  });
  return doc.lastAutoTable.finalY + 14;
}

/* Numbered clauses with headings, bullets and the schedule table where the clause asks for it. */
function drawClauses(doc, clauses, c, y) {
  const pageW = doc.internal.pageSize.getWidth();
  const w = pageW - PDF_MARGIN * 2;
  for (const cl of clauses) {
    y = ensureSpace(doc, y, 56);
    doc.setFont("helvetica", "bold"); doc.setFontSize(10.5); doc.setTextColor(...INK);
    doc.text(`${cl.no}.  ${cl.title}`, PDF_MARGIN, y); y += 15;
    for (const p of cl.paras || []) {
      const strong = /^Either party may cancel this subscription/.test(p);
      doc.setFont("helvetica", strong ? "bold" : "normal"); doc.setFontSize(9.5); // measure with the font we will draw with
      for (const ln of doc.splitTextToSize(p, w)) {
        y = ensureSpace(doc, y, 13);
        doc.setFont("helvetica", strong ? "bold" : "normal"); doc.setFontSize(9.5); doc.setTextColor(40, 44, 58);
        doc.text(ln, PDF_MARGIN, y); y += 12.5;
      }
      y += 3;
    }
    for (const b of cl.bullets || []) {
      if (/:$/.test(b)) { // sub-heading such as "Deliverables:"
        y = ensureSpace(doc, y, 14);
        doc.setFont("helvetica", "bold"); doc.setFontSize(9.5); doc.setTextColor(40, 44, 58);
        doc.text(b, PDF_MARGIN, y); y += 12.5; continue;
      }
      doc.setFont("helvetica", "normal"); doc.setFontSize(9.5);
      const lines = doc.splitTextToSize(b, w - 18);
      lines.forEach((ln, i) => {
        y = ensureSpace(doc, y, 13);
        doc.setFont("helvetica", "normal"); doc.setFontSize(9.5); doc.setTextColor(40, 44, 58);
        if (i === 0) doc.text("•", PDF_MARGIN + 6, y);
        doc.text(ln, PDF_MARGIN + 18, y); y += 12.5;
      });
    }
    if (cl.table === "schedule" && Array.isArray(c.payment_schedule) && c.payment_schedule.length) {
      y = ensureSpace(doc, y + 4, 90);
      y = drawScheduleTable(doc, c.payment_schedule, y);
    }
    y += 8;
  }
  return y;
}

function bankLinesOf(s) {
  return [
    s.bank_name && "Bank: " + s.bank_name,
    s.bank_account_holder && "Account holder: " + s.bank_account_holder,
    s.bank_account_number && "Account no: " + s.bank_account_number,
    s.bank_account_type && "Account type: " + s.bank_account_type,
    s.bank_branch_name && "Branch: " + s.bank_branch_name,
    s.bank_branch_code && "Branch code: " + s.bank_branch_code,
    s.bank_swift_code && "Swift: " + s.bank_swift_code,
  ].filter(Boolean);
}

/* ==========================================================
   INVOICE
   ========================================================== */
function pdfInvoiceStatus(inv) {
  const st = String(inv.status || "").toLowerCase();
  const today = new Date().toISOString().slice(0, 10);
  if ((st === "sent" || st === "partially_paid") && inv.due_date && String(inv.due_date).slice(0, 10) < today) return "OVERDUE";
  return st.replace(/_/g, " ").toUpperCase();
}

async function generateInvoicePDF(inv, s) {
  if (!window.jspdf || !window.jspdf.jsPDF) { alert("PDF library not loaded."); return; }
  s = s || {};
  const doc = newDoc();
  const pageW = doc.internal.pageSize.getWidth();
  const margin = PDF_MARGIN;

  const info = await loadImageInfo(s.logo_url || "assets/lc-global-holdings-logo.jpg");
  let y = drawDocHeader(doc, s, "INVOICE", [
    "Invoice: " + (inv.invoice_number || ""),
    "Issued: " + longDate(inv.issue_date),
    inv.due_date ? "Due: " + longDate(inv.due_date) : null,
  ].filter(Boolean), info);

  // Bill-to (left) + status chip (right)
  doc.setFont("helvetica", "bold"); doc.setFontSize(8); doc.setTextColor(...MUTED);
  doc.text("BILL TO", margin, y);
  doc.setFont("helvetica", "bold"); doc.setFontSize(11); doc.setTextColor(...INK);
  let by = y + 15;
  doc.text(String(inv.client_name || ""), margin, by); by += 14;
  doc.setFont("helvetica", "normal"); doc.setFontSize(9.5); doc.setTextColor(60, 66, 82);
  [inv.client_company, inv.client_email, inv.client_phone].filter(Boolean).forEach((l) => { doc.text(String(l), margin, by); by += 12.5; });
  if (inv.client_address) doc.splitTextToSize(String(inv.client_address), pageW / 2 - margin).forEach((l) => { doc.text(l, margin, by); by += 12.5; });

  const st = pdfInvoiceStatus(inv);
  const chipCol = st === "PAID" ? [22, 163, 74] : st === "OVERDUE" ? [220, 38, 38] : ACCENT;
  doc.setFont("helvetica", "bold"); doc.setFontSize(9);
  const chipW = doc.getTextWidth(st) + 24;
  doc.setFillColor(...chipCol); doc.roundedRect(pageW - margin - chipW, y + 6, chipW, 20, 10, 10, "F");
  doc.setTextColor(255, 255, 255); doc.text(st, pageW - margin - chipW / 2, y + 19, { align: "center" });
  y = Math.max(by, y + 30) + 10;

  // Items
  doc.autoTable({
    startY: y,
    head: [["Description", "Qty", "Unit price", "Line total"]],
    body: (inv.items || []).map((it) => [it.description || "", String(it.quantity), formatMoney(it.unit_price), formatMoney((it.quantity || 0) * (it.unit_price || 0))]),
    theme: "striped",
    styles: { font: "helvetica", fontSize: 9, cellPadding: 7, lineColor: LINE, textColor: [30, 34, 46] },
    headStyles: { fillColor: ACCENT, textColor: 255, fontStyle: "bold" },
    alternateRowStyles: { fillColor: SOFT },
    columnStyles: { 0: { cellWidth: "auto" }, 1: { halign: "right", cellWidth: 46 }, 2: { halign: "right", cellWidth: 90 }, 3: { halign: "right", cellWidth: 90 } },
    margin: { left: margin, right: margin, top: 50, bottom: 60 },
  });

  // Totals
  let ty = ensureSpace(doc, doc.lastAutoTable.finalY + 18, 120);
  const labelX = pageW - 235;
  const row = (label, val, bold, size) => {
    doc.setFont("helvetica", bold ? "bold" : "normal"); doc.setFontSize(size || 10); doc.setTextColor(...INK);
    doc.text(label, labelX, ty); doc.text(val, pageW - margin, ty, { align: "right" }); ty += 16;
  };
  row("Subtotal", formatMoney(inv.subtotal));
  if (Number(inv.discount) > 0) row("Discount", "- " + formatMoney(inv.discount));
  if (Number(inv.vat_amount) > 0) row(`VAT (${inv.vat_percent}%)`, formatMoney(inv.vat_amount));
  row("Total", formatMoney(inv.total), true, 11);
  if (Number(inv.amount_paid) > 0) row("Paid", "- " + formatMoney(inv.amount_paid));
  const balance = Math.max(0, (Number(inv.total) || 0) - (Number(inv.amount_paid) || 0));
  doc.setFillColor(...ACCENT); doc.roundedRect(labelX - 10, ty - 13, pageW - margin - labelX + 10, 24, 5, 5, "F");
  doc.setFont("helvetica", "bold"); doc.setFontSize(11); doc.setTextColor(255, 255, 255);
  doc.text("BALANCE DUE", labelX, ty + 3); doc.text(formatMoney(balance), pageW - margin - 8, ty + 3, { align: "right" });
  ty += 34;

  // Notes + terms (terms are re-worded from the real due date)
  const terms = effectiveTerms(inv.payment_terms || s.payment_terms || "", inv.due_date);
  if (inv.notes || terms) {
    ty = ensureSpace(doc, ty, 50);
    ty = sectionTitle(doc, "Notes & terms", ty);
    doc.setFont("helvetica", "normal"); doc.setFontSize(9); doc.setTextColor(60, 66, 82);
    [inv.notes, terms].filter(Boolean).forEach((t) => doc.splitTextToSize(String(t), pageW - margin * 2).forEach((l) => { ty = ensureSpace(doc, ty, 12); doc.text(l, margin, ty); ty += 12; }));
    ty += 8;
  }

  // How to pay
  const method = inv.payment_method || "eft";
  if (method === "eft" && s.bank_account_number) {
    const lines = [...bankLinesOf(s), { t: "Payment reference: " + (inv.invoice_number || ""), b: true }];
    const h = 30 + lines.length * 12.5 + 4;
    ty = ensureSpace(doc, ty, h + 10);
    infoBox(doc, margin, ty, pageW - margin * 2, "Please make payment to", lines);
  } else if (method === "paystack" && balance > 0) {
    ty = ensureSpace(doc, ty, 60);
    const url = inv.token && typeof pageUrl === "function" ? pageUrl("invoice.html", { token: inv.token }) : "";
    const lines = ["Pay securely online by card with Paystack.", url ? { t: url, m: true } : null];
    const h = infoBox(doc, margin, ty, pageW - margin * 2, "Pay online", lines);
    if (url) doc.link(margin, ty, pageW - margin * 2, h, { url });
  }

  drawDocFooter(doc, s, inv.invoice_number);
  await savePdf(doc, pdfFileName([inv.invoice_number || "invoice", inv.client_name, String(inv.issue_date || "").slice(0, 10)]));
}

/* ==========================================================
   CONTRACT
   ========================================================== */
async function generateContractPDF(c, s) {
  if (!window.jspdf || !window.jspdf.jsPDF) { alert("PDF library not loaded."); return; }
  s = s || {};
  const doc = newDoc();
  const pageW = doc.internal.pageSize.getWidth();
  const margin = PDF_MARGIN, W = pageW - margin * 2;
  const signed = c.status === "signed";
  const recurring = c.billing_type === "recurring";

  const [info, clientSig, providerSig] = await Promise.all([
    loadImageInfo(s.logo_url || "assets/lc-global-holdings-logo.jpg"),
    shrinkImage(c.signed_signature_data, 600, 200),
    signed ? shrinkImage(s.provider_signature, 600, 200) : Promise.resolve(null),
  ]);

  let y = drawDocHeader(doc, s, "SERVICE AGREEMENT", [
    "Ref: " + (c.contract_number || "—"),
    "Date: " + longDate(c.created_at || c.signed_at),
    "Status: " + (signed ? "Signed" : String(c.status || "draft").replace(/^./, (m) => m.toUpperCase())),
  ], info);

  // ---- Parties ----
  y = sectionTitle(doc, "Parties", y);
  const colW = (W - 16) / 2;
  const provider = [
    { t: s.company_name || "LC GLOBAL HOLDINGS (PTY) LTD", b: true },
    "t/a L.C Digital Solution WebCraft Studios",
    s.registration_no && "Reg. no: " + s.registration_no,
    s.company_address, s.company_email, s.company_phone,
  ];
  const client = [
    { t: c.client_name || "", b: true },
    c.client_company,
    c.client_id_no && "ID / Reg. no: " + c.client_id_no,
    c.client_address,
    c.client_email || c.signed_email,
    c.client_phone || c.signed_phone,
  ];
  doc.setFont("helvetica", "normal"); doc.setFontSize(9);
  const hA = 30 + provider.filter(Boolean).reduce((n, l) => n + doc.splitTextToSize(String(l.t || l), colW - 24).length, 0) * 12.5;
  const hB = 30 + client.filter(Boolean).reduce((n, l) => n + doc.splitTextToSize(String(l.t || l), colW - 24).length, 0) * 12.5;
  y = ensureSpace(doc, y, Math.max(hA, hB) + 10);
  const bh = Math.max(hA, hB);
  // draw both boxes the same height
  infoBox(doc, margin, y, colW, "Service provider", provider, bh);
  infoBox(doc, margin + colW + 16, y, colW, "Client", client, bh);
  y += bh + 8;

  // ---- Summary table ----
  y = sectionTitle(doc, "Agreement summary", y + 6);
  const billing = recurring
    ? `${formatMoney(c.recurring_amount)} per ${(INTERVAL_WORD[c.billing_interval] || "month").split(" ")[0]}${Number(c.total_amount) > 0 ? ` + ${formatMoney(c.total_amount)} set-up` : ""}`
    : `${formatMoney(c.total_amount)} (once-off)`;
  const typeLabel = (typeof CONTRACT_TYPES !== "undefined" && CONTRACT_TYPES[c.service_type]?.label) || "Service";
  const rows = [
    ["Service", c.service_description || typeLabel, "Fee", billing],
    ["Deposit", Number(c.deposit_amount) > 0 ? `${formatMoney(c.deposit_amount)}${c.deposit_percent ? ` (${Number(c.deposit_percent)}%)` : ""}` : "None", "Start date", c.start_date ? longDate(c.start_date) : (signed ? "On signing" : "To be agreed")],
    ["Payment method", c.payment_method === "paystack" ? "Online by card (Paystack)" : "EFT (bank transfer)", recurring ? "Notice period" : "Revisions", recurring ? `${Number(c.notice_days) || 30} days` : String(c.revisions ?? 2)],
  ];
  doc.autoTable({
    startY: y, body: rows, theme: "grid",
    styles: { font: "helvetica", fontSize: 9, cellPadding: 6, lineColor: LINE, lineWidth: 0.5, textColor: [30, 34, 46] },
    columnStyles: {
      0: { fontStyle: "bold", textColor: MUTED, fillColor: SOFT, cellWidth: 82 }, 1: { cellWidth: "auto" },
      2: { fontStyle: "bold", textColor: MUTED, fillColor: SOFT, cellWidth: 74 }, 3: { cellWidth: "auto" },
    },
    margin: { left: margin, right: margin, top: 50, bottom: 60 },
  });
  y = doc.lastAutoTable.finalY + 22;

  // ---- Terms: structured clauses (snapshot saved with the contract) or legacy text ----
  y = sectionTitle(doc, "Terms of agreement", y);
  let clauses = Array.isArray(c.clauses) && c.clauses.length ? c.clauses : null;
  if (!clauses && !c.contract_body && typeof buildClauses === "function") clauses = buildClauses(c, s);
  if (clauses) {
    y = drawClauses(doc, clauses, c, y);
  } else {
    y = drawParagraphs(doc, c.contract_body || "", margin, y, W, 12.5, 5);
    if (Array.isArray(c.payment_schedule) && c.payment_schedule.length) {
      y = sectionTitle(doc, "Payment schedule", ensureSpace(doc, y + 6, 100));
      y = drawScheduleTable(doc, c.payment_schedule, y);
    }
  }

  // ---- Signatures: BOTH parties ----
  y = ensureSpace(doc, y + 6, 215);
  y = sectionTitle(doc, "Signatures", y);
  const sigW = (W - 28) / 2, sigH = 56;
  const cols = [
    { x: margin, caption: "Service provider", img: providerSig, name: s.signer_name || "", sub: [s.signer_title, s.company_name].filter(Boolean).join(", "),
      place: s.signer_place ? "Place: " + s.signer_place : "", when: signed ? longDateTime(c.provider_signed_at || c.signed_at) : "" },
    { x: margin + sigW + 28, caption: "Client", img: clientSig, name: c.signed_name || c.client_name || "", sub: c.client_company || "",
      place: signed ? "Phone: " + (c.signed_phone || c.client_phone || "—") : "", when: signed ? longDateTime(c.signed_at) : "" },
  ];
  cols.forEach((col) => {
    doc.setFont("helvetica", "bold"); doc.setFontSize(7.5); doc.setTextColor(...MUTED);
    doc.text(col.caption.toUpperCase(), col.x, y);
    if (col.img) drawImageFit(doc, col.img, col.x, y + 6, sigW - 20, sigH);
    doc.setDrawColor(150, 156, 170); doc.setLineWidth(0.7);
    doc.line(col.x, y + 6 + sigH + 4, col.x + sigW, y + 6 + sigH + 4);
    let ty = y + 6 + sigH + 18;
    if (signed || col.caption === "Service provider") {
      doc.setFont("helvetica", "bold"); doc.setFontSize(10); doc.setTextColor(...INK);
      doc.text(signed ? col.name : "", col.x, ty); ty += 12.5;
    } else { doc.setFont("helvetica", "normal"); doc.setFontSize(9); doc.setTextColor(...MUTED); doc.text("Name & signature", col.x, ty); ty += 12.5; }
    doc.setFont("helvetica", "normal"); doc.setFontSize(8.5); doc.setTextColor(80, 86, 102);
    [col.sub, col.place, col.when ? "Signed: " + col.when : (signed ? "" : "Date:")].filter(Boolean).forEach((l) => {
      doc.splitTextToSize(String(l), sigW).forEach((x2) => { doc.text(x2, col.x, ty); ty += 11.5; });
    });
  });
  y += 6 + sigH + 18 + 12.5 + 11.5 * 3 + 10;

  // ---- Electronic signature record ----
  if (signed) {
    const rec = [
      `Signed electronically on ${longDateTime(c.signed_at)}` + (c.signature_type ? ` (${c.signature_type === "typed" ? "typed name" : "drawn signature"})` : "") + ".",
      c.signed_ip ? "IP address: " + c.signed_ip : null,
      c.doc_hash ? "Document hash (SHA-256): " + c.doc_hash : null,
      "Electronic signatures are valid and binding under the Electronic Communications and Transactions Act 25 of 2002.",
    ].filter(Boolean);
    doc.setFont("helvetica", "normal"); doc.setFontSize(7.5);
    const wrapped = rec.flatMap((l) => doc.splitTextToSize(l, W - 20));
    const h = wrapped.length * 10 + 16;
    y = ensureSpace(doc, y, h + 10);
    doc.setFillColor(...SOFT); doc.setDrawColor(...LINE); doc.roundedRect(margin, y, W, h, 5, 5, "FD");
    doc.setTextColor(90, 96, 112);
    wrapped.forEach((l, i) => doc.text(l, margin + 10, y + 14 + i * 10));
    y += h + 12;
  }

  // ---- Payment details (EFT only) ----
  if ((c.payment_method || "eft") === "eft" && s.bank_account_number) {
    const lines = [...bankLinesOf(s), { t: "Reference: " + (c.contract_number || c.client_name || ""), b: true }];
    const h = 30 + lines.length * 12.5 + 4;
    y = ensureSpace(doc, y, h + 10);
    infoBox(doc, margin, y, W, "Banking details for payment", lines);
  }

  drawDocFooter(doc, s, c.contract_number);
  await savePdf(doc, pdfFileName([c.contract_number || "contract", c.client_name, String(c.signed_at || c.created_at || "").slice(0, 10)]));
}

/* ==========================================================
   RECEIPT — one per payment (Paystack or EFT)
   p:   the payments row   ctx: { client_name, client_email, client_phone, for_label, description }
   ========================================================== */
const PAY_METHOD_LABEL = { paystack: "Paystack (online)", eft: "EFT (bank transfer)", cash: "Cash", other: "Other" };
function payMethodText(p) {
  const base = PAY_METHOD_LABEL[p.method] || p.method || "";
  const ch = p.channel ? " \u00B7 " + String(p.channel).replace(/_/g, " ") : "";
  return base + ch;
}

async function generateReceiptPDF(p, ctx, s) {
  if (!window.jspdf || !window.jspdf.jsPDF) { alert("PDF library not loaded."); return; }
  s = s || {}; ctx = ctx || {};
  const doc = newDoc();
  const pageW = doc.internal.pageSize.getWidth(), margin = PDF_MARGIN, W = pageW - margin * 2;
  const info = await loadImageInfo(s.logo_url || "assets/lc-global-holdings-logo.jpg");
  let y = drawDocHeader(doc, s, "PAYMENT RECEIPT", [
    "Receipt: " + (p.receipt_number || "\u2014"),
    "Paid: " + longDate(p.paid_at),
  ], info);

  // PAID chip + received-from box
  const chipCol = [22, 163, 74];
  doc.setFont("helvetica", "bold"); doc.setFontSize(9);
  const chipW = doc.getTextWidth("PAID") + 26;
  doc.setFillColor(...chipCol); doc.roundedRect(pageW - margin - chipW, y - 4, chipW, 20, 10, 10, "F");
  doc.setTextColor(255, 255, 255); doc.text("PAID", pageW - margin - chipW / 2, y + 9, { align: "center" });
  const lines = [{ t: ctx.client_name || "", b: true }, ctx.client_email, ctx.client_phone];
  const h = infoBox(doc, margin, y, W - chipW - 16, "Received from", lines);
  y += h + 20;

  doc.autoTable({
    startY: y,
    head: [["Description", "Method", "Reference", "Amount"]],
    body: [[
      ctx.description || ctx.for_label || "Payment",
      payMethodText(p),
      String(p.reference || "\u2014"),
      formatMoney(p.amount),
    ]],
    theme: "striped",
    styles: { font: "helvetica", fontSize: 9, cellPadding: 7, lineColor: LINE, textColor: [30, 34, 46], overflow: "linebreak" },
    headStyles: { fillColor: ACCENT, textColor: 255, fontStyle: "bold" },
    alternateRowStyles: { fillColor: SOFT },
    columnStyles: { 1: { cellWidth: 110 }, 2: { cellWidth: 130 }, 3: { halign: "right", cellWidth: 80 } },
    margin: { left: margin, right: margin, top: 50, bottom: 60 },
  });
  let ty = doc.lastAutoTable.finalY + 20;

  doc.setFillColor(...ACCENT); doc.roundedRect(pageW - margin - 230, ty, 230, 34, 6, 6, "F");
  doc.setFont("helvetica", "bold"); doc.setFontSize(11); doc.setTextColor(255, 255, 255);
  doc.text("AMOUNT PAID", pageW - margin - 218, ty + 21);
  doc.setFontSize(13); doc.text(formatMoney(p.amount), pageW - margin - 12, ty + 22, { align: "right" });
  ty += 56;

  if (ctx.for_label) {
    doc.setFont("helvetica", "normal"); doc.setFontSize(9.5); doc.setTextColor(60, 66, 82);
    doc.text("This receipt is for: " + ctx.for_label, margin, ty); ty += 16;
  }
  doc.setFontSize(9); doc.setTextColor(...MUTED);
  doc.splitTextToSize("Thank you for your payment. Please keep this receipt for your records. " + (p.is_test ? "(TEST PAYMENT - no money was moved.)" : ""), W).forEach((l) => { doc.text(l, margin, ty); ty += 12; });

  drawDocFooter(doc, s, p.receipt_number);
  await savePdf(doc, pdfFileName([p.receipt_number || "receipt", ctx.client_name, String(p.paid_at || "").slice(0, 10)]));
}
