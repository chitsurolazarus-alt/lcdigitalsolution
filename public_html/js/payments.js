/* ==========================================================
   payments.js — "Payments & retries" admin panel.
   - shows whether the daily retry job is scheduled / on / when it last ran
   - Dry run (charges nobody) and live run buttons -> paystack-retry edge function
   - Sync with Paystack -> paystack-sync edge function
   - lists subscriptions needing attention, the retry log and recent payments
   ========================================================== */

const RETRY_ACTION_LABEL = {
  retry_charged: ["Retry charged", "pill-on"],
  retry_failed: ["Retry failed", "pill-warn"],
  payment_request_sent: ["Payment request sent", "pill-on"],
  recovered: ["Recovered", "pill-on"],
  summary: ["Run summary", "pill-off"],
};
function retryActionPill(action, dry, detail) {
  const would = detail && detail.would;
  let [label, cls] = RETRY_ACTION_LABEL[action] || [String(action || "").replace(/^skipped_/, "Skipped: ").replace(/_/g, " "), "pill-off"];
  if (dry && would) label = "Would: " + label.toLowerCase();
  return `<span class="pill ${cls}">${esc(label)}</span>${dry ? ' <span class="pill pill-test">DRY</span>' : ""}`;
}

document.addEventListener("DOMContentLoaded", async () => {
  if (!document.querySelector('[data-tab-panel="payments"]')) return;
  const session = await requireAuth();
  if (!session) return;
  document.querySelector('[data-tab-target="payments"]')?.addEventListener("click", () => setTimeout(loadPaymentsPanel, 30));
  document.getElementById("payRefreshBtn")?.addEventListener("click", loadPaymentsPanel);
  document.getElementById("retryDryBtn")?.addEventListener("click", () => runRetries(true));
  document.getElementById("retryLiveBtn")?.addEventListener("click", () => runRetries(false));
  document.getElementById("paySyncBtn")?.addEventListener("click", syncAllSubscriptions);
});

async function loadPaymentsPanel() {
  await Promise.all([loadCronStatus(), loadAttention(), loadRetryLog(), loadPaymentsList()]);
}

async function loadCronStatus() {
  const badge = document.getElementById("cronBadge"), text = document.getElementById("cronText");
  if (!badge) return;
  const base = "Failed subscription payments are retried on days 1, 3, 5, 7, 10 and 14 after the first failure. After that a payment request is emailed to the client.";
  const { data, error } = await supabase.rpc("payments_cron_status");
  if (error || !data) { badge.textContent = "Unknown"; badge.className = "pill pill-warn"; text.textContent = base + " (Couldn't read the schedule status.)"; return; }
  if (!data.scheduled) {
    badge.textContent = "Not scheduled"; badge.className = "pill pill-off";
    text.innerHTML = esc(base) + " <strong>The daily job isn't scheduled yet</strong>, so nothing runs automatically. You can still use the buttons below.";
    return;
  }
  badge.textContent = data.active ? "Scheduled · ON" : "Scheduled · PAUSED";
  badge.className = "pill " + (data.active ? "pill-on" : "pill-warn");
  const last = data.last_run ? `Last run ${longDateTime(data.last_run)} — ${esc(data.last_status || "")}.` : "It hasn't run yet.";
  text.innerHTML = `${esc(base)} Runs every day at 05:00 UTC (07:00 South Africa time). ${last}`;
}

async function loadAttention() {
  const tb = document.getElementById("attentionBody");
  if (!tb) return;
  const { data, error } = await supabase.from("contracts").select("*").eq("subscription_status", "attention");
  if (error) { tb.innerHTML = `<tr><td colspan="5"><div class="empty-state"><p>${esc(error.message)}</p></div></td></tr>`; return; }
  if (!data?.length) { tb.innerHTML = `<tr><td colspan="5"><div class="empty-state"><i class="fas fa-circle-check"></i><p>No failed subscription payments right now.</p></div></td></tr>`; return; }
  tb.innerHTML = data.map(c => `<tr>
    <td><strong>${esc(c.client_name)}</strong></td>
    <td>${esc(c.contract_number || "—")}</td>
    <td>${zar(c.recurring_amount)}</td>
    <td><span class="pill pill-warn">Payment failed</span></td>
    <td style="text-align:right"><button class="btn btn-ghost btn-sm" onclick="syncOneSubscription('${c.id}')"><i class="fas fa-arrows-rotate"></i> Sync</button></td></tr>`).join("");
}

async function loadRetryLog() {
  const tb = document.getElementById("retryLogBody");
  if (!tb) return;
  const { data, error } = await supabase.from("payment_retry_log").select("*").order("run_at", { ascending: false }).limit(60);
  if (error) { tb.innerHTML = `<tr><td colspan="6"><div class="empty-state"><p>${esc(error.message)}</p></div></td></tr>`; return; }
  if (!data?.length) { tb.innerHTML = `<tr><td colspan="6"><div class="empty-state"><i class="fas fa-clock-rotate-left"></i><p>No retry runs yet. Press “Dry run” to see what would happen.</p></div></td></tr>`; return; }
  tb.innerHTML = data.map(r => `<tr>
    <td class="muted">${esc(longDateTime(r.run_at))}</td>
    <td>${retryActionPill(r.action, r.dry, r.detail)}</td>
    <td>${esc(r.customer_email || (r.detail && r.detail.contract) || "—")}</td>
    <td>${r.day_count ?? "—"}</td>
    <td>${r.amount_cents ? zar(r.amount_cents / 100) : "—"}</td>
    <td>${esc((r.detail && r.detail.mode) || "—")}</td></tr>`).join("");
}

async function loadPaymentsList() {
  const tb = document.getElementById("paymentsBody");
  if (!tb) return;
  const { data, error } = await supabase.from("payments").select("*").order("paid_at", { ascending: false }).limit(40);
  if (error) { tb.innerHTML = `<tr><td colspan="5"><div class="empty-state"><p>${esc(error.message)}</p></div></td></tr>`; return; }
  if (!data?.length) { tb.innerHTML = `<tr><td colspan="5"><div class="empty-state"><i class="fas fa-receipt"></i><p>No payments recorded yet.</p></div></td></tr>`; return; }
  tb.innerHTML = data.map(p => `<tr>
    <td class="muted">${esc(longDateTime(p.paid_at))}</td>
    <td>${esc(p.receipt_number || "—")}${p.is_test ? ' <span class="pill pill-test">TEST</span>' : ""}</td>
    <td><strong>${zar(p.amount)}</strong></td>
    <td>${esc(p.method)}${p.channel ? ` · ${esc(p.channel)}` : ""}</td>
    <td class="muted" style="font-size:.78rem;word-break:break-all">${esc(p.reference || "")}</td></tr>`).join("");
}

/* ---------- actions ---------- */
async function runRetries(dry) {
  const box = document.getElementById("retryResult"), btn = document.getElementById(dry ? "retryDryBtn" : "retryLiveBtn");
  if (!dry && !confirm("Run the retries now for real?\n\nThis will CHARGE the saved cards of clients whose subscription payment failed, if a retry is due today.\n\nPress “Dry run” first if you want to preview it.")) return;
  const old = btn.innerHTML; btn.disabled = true; btn.innerHTML = '<span class="spinner"></span> Running…';
  box.style.display = "block"; box.innerHTML = '<p class="muted">Working…</p>';
  try {
    const r = await callFn("paystack-retry", { dry });
    const rows = (r.results || []).filter(x => x.action !== "summary");
    box.innerHTML = `<div class="notice-box"><strong>${r.dry ? "Dry run" : "Live run"} finished</strong> — ${r.checked} subscription${r.checked === 1 ? "" : "s"} with a failed payment checked (Paystack ${esc(r.mode)} mode). ${r.dry ? "Nobody was charged." : ""}</div>` +
      (rows.length
        ? `<div class="table-scroll"><table class="data-table"><thead><tr><th>Client</th><th>Result</th><th>Day</th><th>Amount</th></tr></thead><tbody>${rows.map(x => `<tr><td>${esc(x.client || x.contract || "—")}</td><td>${retryActionPill(x.action, r.dry, x.detail)}</td><td>${x.day ?? "—"}</td><td>${x.amount ? zar(x.amount) : "—"}</td></tr>`).join("")}</tbody></table></div>`
        : '<p class="form-note">Nothing to do — no subscription currently has a failed payment.</p>');
    await loadPaymentsPanel();
  } catch (e) {
    box.innerHTML = `<div class="form-error" style="display:block">Couldn't run: ${esc(e.message)}${/not.?found|404|failed to fetch/i.test(e.message) ? " — the paystack-retry function may not be deployed yet." : ""}</div>`;
  } finally { btn.disabled = false; btn.innerHTML = old; }
}

async function syncAllSubscriptions() {
  const btn = document.getElementById("paySyncBtn"), old = btn.innerHTML;
  btn.disabled = true; btn.innerHTML = '<span class="spinner"></span> Syncing…';
  try {
    const r = await callFn("paystack-sync", {});
    const changed = (r.results || []).filter(x => x.after !== x.before || x.error);
    toast(`Synced ${r.checked} subscription${r.checked === 1 ? "" : "s"} with Paystack (${r.mode}). ${changed.length ? changed.length + " changed." : "All in sync."}`);
    if (changed.length) alert(changed.map(x => `${x.number || x.contract_id}: ${x.before} → ${x.after}${x.note ? " (" + x.note + ")" : ""}${x.error ? " ERROR: " + x.error : ""}`).join("\n"));
    if (typeof loadContracts === "function") await loadContracts();
    await loadPaymentsPanel();
  } catch (e) { alert("Sync failed: " + e.message); }
  finally { btn.disabled = false; btn.innerHTML = old; }
}

async function syncOneSubscription(id) {
  try {
    const r = await callFn("paystack-sync", { contract_id: id });
    const x = (r.results || [])[0] || {};
    toast(x.error ? "Sync error: " + x.error : `${x.number || "Contract"}: ${x.before} → ${x.after}${x.note ? " (" + x.note + ")" : ""}`);
    if (typeof loadContracts === "function") await loadContracts();
    if (typeof loadClients === "function") await loadClients();
    await loadPaymentsPanel();
    if (document.getElementById("contractViewModal")?.classList.contains("open") && typeof viewContract === "function") viewContract(id);
  } catch (e) { alert("Sync failed: " + e.message); }
}
