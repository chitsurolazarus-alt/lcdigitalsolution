/* ==========================================================
   Business Settings — editor with autosave (dashboard).
   Writes to the single-row business_settings table (id=1).
   Uses the shared anon+session client from js/supabase-client.js.
   ========================================================== */

const SETTINGS_FIELDS = [
  "company_name", "registration_no", "tax_no", "company_address", "company_address2",
  "company_phone", "company_email", "website", "vat_number",
  "bank_name", "bank_account_holder", "bank_account_number", "bank_branch_code",
  "bank_branch_name", "bank_account_type", "bank_swift_code",
  "logo_url", "invoice_prefix", "invoice_footer_note",
  "vat_percent", "payment_terms", "signer_name", "signer_title", "signer_place",
  "contract_prefix", "quote_prefix", "receipt_prefix", "provider_signature",
];

let settingsSaveTimer = null;

document.addEventListener("DOMContentLoaded", async () => {
  const session = await requireAuth();
  if (!session) return;
  setupSettingsUI();
  await loadSettings();
  // Reload when the tab is opened, in case details changed elsewhere.
  document.querySelector('[data-tab-target="settings"]')
    ?.addEventListener("click", () => setTimeout(loadSettings, 50));
});

async function loadSettings() {
  const form = document.getElementById("settingsForm");
  if (!form) return;
  const { data } = await supabase.from("business_settings").select("*").eq("id", 1).maybeSingle();
  if (!data) return;
  SETTINGS_FIELDS.forEach(k => { if (form[k]) form[k].value = data[k] ?? ""; });
  if (form.vat_enabled) form.vat_enabled.checked = !!data.vat_enabled;
  if (data.logo_url) showLogoPreview(data.logo_url);
  initProviderSignature(data.provider_signature);
}

function setupSettingsUI() {
  const form = document.getElementById("settingsForm");
  if (!form) return;
  form.querySelectorAll("input, textarea").forEach(el => {
    el.addEventListener("input", scheduleAutosave);
    el.addEventListener("change", scheduleAutosave);
  });

  document.getElementById("settingsLogoInput")?.addEventListener("change", uploadLogo);
  document.getElementById("settingsClearLogo")?.addEventListener("click", () => {
    form.logo_url.value = "";
    hideLogoPreview();
    scheduleAutosave();
  });
}

function scheduleAutosave() {
  const st = document.getElementById("settingsStatus");
  if (st) { st.textContent = "Saving…"; st.className = "settings-status saving"; }
  clearTimeout(settingsSaveTimer);
  settingsSaveTimer = setTimeout(saveSettings, 600);
}

async function saveSettings() {
  const form = document.getElementById("settingsForm");
  const payload = { id: 1 };
  SETTINGS_FIELDS.forEach(k => { payload[k] = (form[k]?.value || "").trim(); });
  payload.vat_enabled = !!form.vat_enabled?.checked;
  payload.vat_percent = parseFloat(payload.vat_percent) || 15;
  if (!payload.invoice_prefix) payload.invoice_prefix = "LCD-INV";
  if (!payload.contract_prefix) payload.contract_prefix = "LCD-CON";
  if (!payload.quote_prefix) payload.quote_prefix = "LCD-QUO";
  if (!payload.receipt_prefix) payload.receipt_prefix = "LCD-REC";
  // never wipe a saved signature just because the pad isn't open
  if (!payload.provider_signature) delete payload.provider_signature;

  const st = document.getElementById("settingsStatus");
  const { error } = await supabase.from("business_settings").upsert(payload);
  if (error) {
    if (st) { st.textContent = "Save failed"; st.className = "settings-status error"; }
    console.error(error);
    return;
  }
  // Keep the PDF helper's cache fresh so generated docs use the new details.
  if (typeof BUSINESS !== "undefined") BUSINESS = Object.assign({}, BUSINESS || {}, payload);
  if (st) { st.textContent = "All changes saved ✓"; st.className = "settings-status saved"; }
}

async function uploadLogo(e) {
  const file = e.target.files?.[0];
  if (!file) return;
  const ext = (file.name.split(".").pop() || "png").toLowerCase();
  const path = `business-logo-${Date.now()}.${ext}`;
  const { error } = await supabase.storage.from("portfolio-logos").upload(path, file, { upsert: true });
  if (error) { alert("Logo upload failed: " + error.message); return; }
  const { data } = supabase.storage.from("portfolio-logos").getPublicUrl(path);
  const form = document.getElementById("settingsForm");
  form.logo_url.value = data.publicUrl;
  showLogoPreview(data.publicUrl);
  scheduleAutosave();
}

function showLogoPreview(url) {
  const img = document.getElementById("settingsLogoPreview");
  if (!img) return;
  img.src = url; img.style.display = "block";
}
function hideLogoPreview() {
  const img = document.getElementById("settingsLogoPreview");
  if (img) { img.style.display = "none"; img.src = ""; }
}


/* ---------- provider (your) signature pad ---------- */
let PROVIDER_PAD = null, PROVIDER_PAD_W = 0, PROVIDER_PAD_DIRTY = false;

/* Size the canvas to its on-screen box (needs the Settings tab to be visible). */
function fitProviderPad(canvas, saved) {
  const ratio = Math.max(window.devicePixelRatio || 1, 1);
  const w = canvas.offsetWidth, h = canvas.offsetHeight;
  const keep = PROVIDER_PAD && !PROVIDER_PAD.isEmpty() ? PROVIDER_PAD.toData() : null;
  canvas.width = w * ratio; canvas.height = h * ratio;
  canvas.getContext("2d").scale(ratio, ratio);
  PROVIDER_PAD_W = w;
  PROVIDER_PAD.clear();
  if (keep) { try { PROVIDER_PAD.fromData(keep); } catch (e) {} }
  else if (saved) { try { PROVIDER_PAD.fromDataURL(saved, { ratio: 1, width: w, height: h }); } catch (e) {} }
}

/* Safe to call repeatedly: the pad is created once; later calls only re-fit if the width changed. */
function initProviderSignature(saved) {
  const canvas = document.getElementById("providerSigPad");
  if (!canvas || typeof SignaturePad === "undefined" || canvas.offsetWidth === 0) return; // tab hidden: try again when opened
  const note = document.getElementById("providerSigNote");
  if (PROVIDER_PAD) {
    if (canvas.offsetWidth !== PROVIDER_PAD_W) fitProviderPad(canvas, PROVIDER_PAD_DIRTY ? null : saved);
    return;
  }
  hardenSignatureCanvas(canvas);
  PROVIDER_PAD = new SignaturePad(canvas, { backgroundColor: "rgba(255,255,255,0)", penColor: "#0b1a3a" });
  PROVIDER_PAD.addEventListener("beginStroke", () => { PROVIDER_PAD_DIRTY = true; });
  fitProviderPad(canvas, saved);
  if (saved && note) note.textContent = "A signature is saved. Draw again and press Save to replace it.";
  window.addEventListener("resize", () => initProviderSignature());
  document.getElementById("providerSigClear").onclick = () => { PROVIDER_PAD.clear(); PROVIDER_PAD_DIRTY = true; };
  document.getElementById("providerSigSave").onclick = async () => {
    if (PROVIDER_PAD.isEmpty()) { if (note) note.textContent = "Draw your signature first."; return; }
    const url = PROVIDER_PAD.toDataURL("image/png");
    const { error } = await supabase.from("business_settings").upsert({ id: 1, provider_signature: url });
    if (note) note.textContent = error ? "Couldn't save: " + error.message : "Signature saved ✓";
    if (!error) {
      PROVIDER_PAD_DIRTY = false;
      const f = document.getElementById("settingsForm"); if (f?.provider_signature) f.provider_signature.value = url;
      if (typeof BUSINESS !== "undefined") BUSINESS = Object.assign({}, BUSINESS || {}, { provider_signature: url });
    }
  };
}
