/* ==========================================================
   sites.js — the "Sites" table: add / edit / pause / delete tracked websites,
   and copy the one-line tracking snippet for a site.
   ========================================================== */
(function () {
  const SNIPPET_SRC = "https://www.lcdigitalsolution.co.za/a.js";
  let SITES = [], editingSiteId = null;
  const e2 = (s) => String(s ?? "").replace(/[&<>"']/g, (m) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[m]));
  const snippet = (siteId) => `<script defer src="${SNIPPET_SRC}" data-site="${siteId}"></script>`;
  const $ = (id) => document.getElementById(id);

  async function loadSitesTable() {
    const tb = $("siteTableBody"); if (!tb) return;
    const [s, c, ev] = await Promise.all([
      supabase.from("sites").select("*").order("created_at", { ascending: true }),
      supabase.from("clients").select("id,name").order("name"),
      supabase.from("site_events").select("site_id").gte("ts", new Date(Date.now() - 7 * 86400000).toISOString()).limit(1000),
    ]);
    if (s.error) { tb.innerHTML = `<tr><td colspan="5"><div class="empty-state"><i class="fas fa-triangle-exclamation"></i><p>Couldn't load sites: ${e2(s.error.message)}</p></div></td></tr>`; return; }
    SITES = s.data || [];
    window.SITE_CLIENTS = c.data || [];
    const recent = {};
    (ev.data || []).forEach((r) => { recent[r.site_id] = (recent[r.site_id] || 0) + 1; });
    renderSites(recent);
  }

  function renderSites(recent = {}) {
    const tb = $("siteTableBody"); if (!tb) return;
    const cname = (id) => (window.SITE_CLIENTS || []).find((c) => c.id === id)?.name;
    if (!SITES.length) { tb.innerHTML = `<tr><td colspan="5"><div class="empty-state"><i class="fas fa-globe"></i><p>No sites yet — add the first one.</p></div></td></tr>`; return; }
    tb.innerHTML = SITES.map((s) => `<tr>
      <td><strong>${e2(s.name)}</strong>${s.url ? `<br><a class="muted" style="font-size:.78rem" href="${e2(s.url)}" target="_blank" rel="noopener">${e2(s.url.replace(/^https?:\/\//, ""))}</a>` : ""}</td>
      <td class="muted">${e2(cname(s.client_id) || "—")}</td>
      <td><code class="site-id">${e2(s.site_id)}</code><br><span class="muted" style="font-size:.75rem">${recent[s.site_id] ? "Receiving data" : "No events in 7 days"}</span></td>
      <td>${s.active ? '<span class="pill pill-on">Tracking</span>' : '<span class="pill pill-off">Paused</span>'}${s.monitor ? ' <span class="pill pill-soon" title="Re-scanned every Monday">Weekly check</span>' : ""}</td>
      <td style="text-align:right;white-space:nowrap">
        <button class="btn btn-ghost btn-sm" data-copy="${e2(s.site_id)}"><i class="fas fa-copy"></i> Copy snippet</button>
        <button class="icon-btn" title="Edit" aria-label="Edit site" data-edit="${s.id}"><i class="fas fa-pen"></i></button>
        <button class="icon-btn icon-btn-danger" title="Delete" aria-label="Delete site" data-del="${s.id}"><i class="fas fa-trash"></i></button>
      </td></tr>`).join("");
  }

  async function copySnippet(siteId, btn) {
    const text = snippet(siteId);
    let ok = false;
    try { await navigator.clipboard.writeText(text); ok = true; } catch (e) {
      const ta = document.createElement("textarea"); ta.value = text; ta.style.position = "fixed"; ta.style.opacity = "0"; document.body.appendChild(ta); ta.select();
      try { ok = document.execCommand("copy"); } catch (e2) {} ta.remove();
    }
    if (ok) { toast("Snippet copied — paste it just before </body> on the site."); if (btn) { const o = btn.innerHTML; btn.innerHTML = '<i class="fas fa-check"></i> Copied'; setTimeout(() => (btn.innerHTML = o), 1800); } }
    else prompt("Copy this snippet:", text);
  }

  function openSiteModal(id) {
    editingSiteId = id;
    const f = $("siteForm"); f.reset(); $("siteFormError").style.display = "none";
    $("siteModalTitle").textContent = id ? "Edit site" : "Add site";
    const sel = f.client_id; sel.innerHTML = '<option value="">— none —</option>' + (window.SITE_CLIENTS || []).map((c) => `<option value="${c.id}">${e2(c.name)}</option>`).join("");
    const s = id ? SITES.find((x) => x.id === id) : null;
    f.name.value = s?.name || ""; f.url.value = s?.url || ""; f.client_id.value = s?.client_id || ""; f.active.checked = s ? s.active : true; f.monitor.checked = !!(s && s.monitor);
    $("siteSnippetBox").style.display = s ? "block" : "none";
    if (s) $("siteSnippetCode").textContent = snippet(s.site_id);
    openModal("siteModal");
  }

  async function saveSite(ev) {
    ev.preventDefault();
    const f = ev.target, err = $("siteFormError");
    const name = f.name.value.trim(); let url = f.url.value.trim();
    if (!name) { err.textContent = "Give the site a name."; err.style.display = "block"; return; }
    if (url && !/^https?:\/\//i.test(url)) url = "https://" + url;
    const payload = { name, url: url || null, client_id: f.client_id.value || null, active: f.active.checked, monitor: f.monitor.checked, updated_at: new Date().toISOString() };
    const q = editingSiteId ? supabase.from("sites").update(payload).eq("id", editingSiteId).select().single() : supabase.from("sites").insert(payload).select().single();
    const { data, error } = await q;
    if (error) { err.textContent = error.message; err.style.display = "block"; return; }
    closeModal("siteModal");
    await loadSitesTable();
    window.refreshAnalyticsSites && window.refreshAnalyticsSites();
    if (!editingSiteId && data) { toast("Site added — copying its snippet."); copySnippet(data.site_id); }
  }

  async function deleteSite(id) {
    const s = SITES.find((x) => x.id === id); if (!s) return;
    if (!confirm(`Delete "${s.name}" and ALL of its analytics history?\n\nThis can't be undone. To just stop tracking, edit the site and untick "Tracking on" instead.`)) return;
    const { error } = await supabase.from("sites").delete().eq("id", id);
    if (error) { alert(error.message); return; }
    await loadSitesTable(); window.refreshAnalyticsSites && window.refreshAnalyticsSites();
  }

  document.addEventListener("DOMContentLoaded", async () => {
    if (!$("siteTableBody") || typeof requireAuth !== "function") return;
    const session = await requireAuth(); if (!session) return;
    $("addSiteBtn")?.addEventListener("click", () => openSiteModal(null));
    $("closeSiteModal")?.addEventListener("click", () => closeModal("siteModal"));
    $("siteForm")?.addEventListener("submit", saveSite);
    $("siteCopyInModal")?.addEventListener("click", (e) => copySnippet(SITES.find((x) => x.id === editingSiteId)?.site_id, e.currentTarget));
    $("siteTableBody").addEventListener("click", (e) => {
      const c = e.target.closest("[data-copy]"), ed = e.target.closest("[data-edit]"), de = e.target.closest("[data-del]");
      if (c) copySnippet(c.dataset.copy, c); else if (ed) openSiteModal(ed.dataset.edit); else if (de) deleteSite(de.dataset.del);
    });
    document.querySelector('[data-tab-target="sites"]')?.addEventListener("click", loadSitesTable);
    loadSitesTable();
  });
  window.LCSites = { snippet };
})();
