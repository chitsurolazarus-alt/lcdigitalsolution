/* ==========================================================
   subscriptions.js — Paystack subscription panel + cancellation.
   Hooks used by other files:
     renderSubscriptionPanel(contractRow) -> HTML   (contracts.js, contract view modal)
     promptCancelSubscription(id, opts)   -> Promise<boolean>  (clients.js, before archiving)
   All Paystack calls go through Supabase Edge Functions (the secret key never reaches the browser).
   ========================================================== */

const SUB_LABEL = {
  pending: ["Awaiting first payment", "pill-warn"],
  active: ["Active", "pill-on"],
  attention: ["Payment failed — needs attention", "pill-warn"],
  "non-renewing": ["Cancelling (notice period)", "pill-warn"],
  cancelled: ["Cancelled", "pill-off"],
  completed: ["Completed", "pill-off"],
};

function renderSubscriptionPanel(row) {
  if (row.billing_type !== "recurring" || row.payment_method !== "paystack") return "";
  const st = row.subscription_status || "pending";
  const [label, cls] = SUB_LABEL[st] || [st, "pill-off"];
  const live = !["cancelled", "completed"].includes(st);
  const noticeEnded = row.cancel_effective_at && new Date(row.cancel_effective_at) <= new Date();
  return `<div class="pay-panel" style="margin-top:14px">
    <div class="flex-between"><h4 style="margin:0">Subscription</h4><span class="pill ${cls}">${esc(label)}</span></div>
    <div class="contract-meta" style="margin-top:10px">
      <div><span class="muted">Amount</span><br>${zar(row.recurring_amount)} / ${esc((INTERVAL_WORD[row.billing_interval] || "month").split(" ")[0])}</div>
      <div><span class="muted">Next payment</span><br>${row.next_payment_date ? esc(longDate(row.next_payment_date)) : "—"}</div>
      <div><span class="muted">Plan</span><br>${esc(row.paystack_plan_code || "Not created yet")}</div>
      <div><span class="muted">Notice period</span><br>${Number(row.notice_days) || 30} days${row.cancel_effective_at ? `<br><span class="muted" style="font-size:.78rem">Ends ${esc(longDate(row.cancel_effective_at))}</span>` : ""}</div>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:12px">
      ${!row.paystack_plan_code ? `<button class="btn btn-ghost btn-sm" onclick="createPlanFor('${row.id}')"><i class="fas fa-rotate"></i> Create Paystack plan</button>` : ""}
      ${noticeEnded && st === "non-renewing" ? `<button class="btn btn-danger btn-sm" onclick="finalizeSubscription('${row.id}')"><i class="fas fa-flag-checkered"></i> Notice ended — stop billing</button>` : ""}
      ${live ? `<button class="btn btn-ghost btn-sm" onclick="syncOneSubscription('${row.id}')"><i class="fas fa-arrows-rotate"></i> Sync with Paystack</button>` : ""}
      ${live ? `<button class="btn btn-danger btn-sm" onclick="promptCancelSubscription('${row.id}')"><i class="fas fa-ban"></i> Cancel subscription</button>` : ""}
    </div></div>`;
}

async function reloadAfterSubChange(id) {
  if (typeof loadContracts === "function") await loadContracts();
  if (typeof loadClients === "function") await loadClients();
  if (id && typeof viewContract === "function" && document.getElementById("contractViewModal")?.classList.contains("open")) viewContract(id);
}

async function createPlanFor(id) {
  try {
    const r = await callFn("paystack-plan", { contract_id: id });
    toast(`Paystack plan ready (${r.plan_code}).`);
    await reloadAfterSubChange(id);
  } catch (e) { alert("Couldn't create the plan: " + e.message); }
}

/* Resolves true if the subscription was cancelled/put on notice (so a caller may continue, e.g. archive a client). */
async function promptCancelSubscription(id, opts = {}) {
  const c = (typeof CONTRACTS !== "undefined" ? CONTRACTS : []).find(x => x.id === id);
  if (!c) { alert("Contract not found."); return false; }
  const days = Number(c.notice_days) || 30;
  const neverPaid = !c.paystack_subscription_code;
  let mode = "end_of_notice";
  if (!neverPaid) {
    const immediate = confirm(
      `Cancel ${c.client_name}'s subscription (${zar(c.recurring_amount)} / ${(INTERVAL_WORD[c.billing_interval] || "month").split(" ")[0]})?\n\n` +
      `OK  = stop billing IMMEDIATELY\nCancel = continue to choose the ${days}-day notice option`);
    if (immediate) mode = "immediate";
    else if (!confirm(`Give ${days} days' notice instead?\nThe client keeps being charged until the notice period ends.\n\nOK = start notice\nCancel = do nothing`)) return false;
  } else if (!confirm(`${c.client_name} never completed the first payment. Close this subscription?`)) return false;
  const reason = prompt("Reason (optional, saved in the audit log):", opts.forArchive ? "Client removed" : "") ;
  if (reason === null) return false;
  try {
    const r = await callFn("paystack-subscription", { contract_id: id, mode, reason });
    toast(r.status === "cancelled" ? "Subscription cancelled." : `Notice started. Billing stops ${longDate(r.cancel_effective_at)}.`);
    await reloadAfterSubChange(id);
    return true;
  } catch (e) { alert("Couldn't cancel: " + e.message); return false; }
}

async function finalizeSubscription(id) {
  if (!confirm("The notice period has ended. Stop billing on Paystack now?")) return;
  try {
    await callFn("paystack-subscription", { contract_id: id, mode: "finalize" });
    toast("Subscription cancelled.");
    await reloadAfterSubChange(id);
  } catch (e) { alert("Couldn't finalize: " + e.message); }
}
