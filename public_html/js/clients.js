/* ==========================================================
   Clients — list, create/edit, archive / restore, delete.
   Subscription-aware actions (cancel before archive) call into
   js/subscriptions.js when it is loaded (Phase 4).
   ========================================================== */

let CLIENTS = [];
let editingClientId = null;

document.addEventListener("DOMContentLoaded", async () => {
  const session = await requireAuth();
  if (!session) return;
  document.getElementById("addClientBtn")?.addEventListener("click", () => openClientModal(null));
  document.getElementById("closeClientModal")?.addEventListener("click", () => closeModal("clientModal"));
  document.getElementById("clientForm")?.addEventListener("submit", saveClient);
  document.getElementById("clientSearch")?.addEventListener("input", renderClients);
  document.getElementById("clientStatusFilter")?.addEventListener("change", renderClients);
  await loadClients();
});

async function loadClients() {
  const { data, error } = await supabase.from("clients").select("*").order("created_at", { ascending: false });
  if (error) {
    const tb = document.getElementById("clientTableBody");
    if (tb) tb.innerHTML = `<tr><td colspan="5"><div class="empty-state"><i class="fas fa-triangle-exclamation"></i><p>Couldn't load clients: ${esc(error.message)}</p></div></td></tr>`;
    return;
  }
  CLIENTS = data || [];
  renderClients();
}

function clientSubscriptions(clientId) {
  return (typeof CONTRACTS !== "undefined" ? CONTRACTS : []).filter(c =>
    c.client_id === clientId && c.billing_type === "recurring" && c.subscription_status && !["cancelled", "completed"].includes(c.subscription_status));
}

function renderClients() {
  const tbody = document.getElementById("clientTableBody");
  if (!tbody) return;
  const q = (document.getElementById("clientSearch")?.value || "").toLowerCase().trim();
  const f = document.getElementById("clientStatusFilter")?.value || "active";
  const rows = CLIENTS.filter(c => {
    const hay = `${c.name} ${c.company || ""} ${c.email || ""}`.toLowerCase();
    return (!q || hay.includes(q)) && (f === "all" || c.status === f);
  });
  if (!rows.length) {
    tbody.innerHTML = `<tr><td colspan="5"><div class="empty-state"><i class="fas fa-users"></i><p>${CLIENTS.length ? "No clients match." : "No clients yet — they're added automatically when you create an invoice or contract."}</p></div></td></tr>`;
    return;
  }
  tbody.innerHTML = rows.map(c => {
    const subs = clientSubscriptions(c.id);
    const archived = c.status === "archived";
    return `<tr>
      <td><strong>${esc(c.name)}</strong>${c.is_test ? ' <span class="pill pill-test">TEST</span>' : ""}${c.company ? `<br><span class="muted" style="font-size:.78rem">${esc(c.company)}</span>` : ""}</td>
      <td class="muted" style="font-size:.85rem">${esc(c.email || "—")}<br>${esc(c.phone || "")}</td>
      <td>${subs.length ? subs.map(s => `<span class="pill pill-on">${esc(s.subscription_status)}</span>`).join(" ") : '<span class="muted">—</span>'}</td>
      <td>${archived ? '<span class="pill pill-off">Archived</span>' : '<span class="pill pill-on">Active</span>'}${c.anonymised ? ' <span class="pill pill-warn">Anonymised</span>' : ""}</td>
      <td style="text-align:right;white-space:nowrap">
        ${archived
          ? `<button class="icon-btn" title="Restore" aria-label="Restore client" onclick="restoreClient('${c.id}')"><i class="fas fa-rotate-left"></i></button>
             <button class="icon-btn icon-btn-danger" title="Delete permanently" aria-label="Delete permanently" onclick="deleteClientPermanently('${c.id}')"><i class="fas fa-user-slash"></i></button>`
          : `<button class="icon-btn" title="Edit" aria-label="Edit client" onclick="openClientModal('${c.id}')"><i class="fas fa-pen"></i></button>
             <button class="icon-btn icon-btn-danger" title="Remove client (archive)" aria-label="Remove client" onclick="removeClient('${c.id}')"><i class="fas fa-box-archive"></i></button>`}
      </td>
    </tr>`;
  }).join("");
}

function openClientModal(id) {
  editingClientId = id;
  const f = document.getElementById("clientForm"); f.reset();
  document.getElementById("clientFormError").style.display = "none";
  document.getElementById("clientModalTitle").textContent = id ? "Edit Client" : "New Client";
  if (id) {
    const c = CLIENTS.find(x => x.id === id);
    ["name", "email", "phone", "company", "id_or_reg_no", "address"].forEach(k => { f[k].value = c?.[k] || ""; });
  }
  openModal("clientModal");
}

async function saveClient(e) {
  e.preventDefault();
  const f = e.target, err = document.getElementById("clientFormError");
  if (!f.name.value.trim()) { err.textContent = "Name is required."; err.style.display = "block"; return; }
  const payload = {};
  ["name", "email", "phone", "company", "id_or_reg_no", "address"].forEach(k => { payload[k] = f[k].value.trim() || null; });
  payload.name = f.name.value.trim();
  const q = editingClientId
    ? supabase.from("clients").update(payload).eq("id", editingClientId)
    : supabase.from("clients").insert(payload);
  const { error } = await q;
  if (error) { err.textContent = error.message; err.style.display = "block"; return; }
  closeModal("clientModal");
  await loadClients();
}

/* Remove = cancel any active subscription (admin chooses how), then archive. */
async function removeClient(id) {
  const c = CLIENTS.find(x => x.id === id);
  if (!c) return;
  const subs = clientSubscriptions(id);
  if (subs.length) {
    if (typeof promptCancelSubscription !== "function") { alert("This client has an active Paystack subscription. Subscription tools aren't loaded yet."); return; }
    for (const s of subs) {
      const done = await promptCancelSubscription(s.id, { forArchive: true });
      if (!done) return; // admin backed out — don't archive
    }
  }
  const reason = prompt(`Archive ${c.name}? They will be hidden from active lists. Their contracts, invoices and payment history are kept.\n\nReason (optional):`, "");
  if (reason === null) return;
  const { error } = await supabase.from("clients").update({ status: "archived", archived_at: new Date().toISOString(), archive_reason: reason || null }).eq("id", id);
  if (error) { alert(error.message); return; }
  await logAudit("client_archived", "client", id, reason, { name: c.name });
  await loadClients();
  toast(`${c.name} archived. Use the Archived filter to restore.`);
}

async function restoreClient(id) {
  const { error } = await supabase.from("clients").update({ status: "active", archived_at: null, archive_reason: null }).eq("id", id);
  if (error) { alert(error.message); return; }
  await logAudit("client_restored", "client", id);
  await loadClients();
}

/* Delete permanently = anonymise the client row. Signed contracts, invoices and
   payments are NEVER deleted — they stay attached to the anonymised entry. */
async function deleteClientPermanently(id) {
  const c = CLIENTS.find(x => x.id === id);
  if (!c) return;
  const typed = prompt(`This permanently erases ${c.name}'s personal details from the client list.\nSigned contracts, invoices and payments are kept for your records.\n\nType the client's full name to confirm:`);
  if (typed === null) return;
  if (typed.trim() !== c.name.trim()) { alert("The name didn't match — nothing was deleted."); return; }
  const { error } = await supabase.from("clients").update({
    name: `Deleted client ${c.id.slice(0, 8)}`, email: null, phone: null, company: null, address: null, id_or_reg_no: null, anonymised: true,
  }).eq("id", id);
  if (error) { alert(error.message); return; }
  await logAudit("client_anonymised", "client", id, null, null);
  await loadClients();
}
