/* ==========================================================
   client-picker.js — searchable "Choose client" box for invoices AND contracts.
   Turns the plain <select> (filled by fillClientSelect) into a search box:
   type a name, email, phone or company, tap a result and the existing
   change-handler fills every field of the form. Both forms read the same
   clients list, so the two always agree.
   ========================================================== */

function enhanceClientSelect(sel) {
  if (!sel) return;
  const clients = sel._clients || [];
  // (re)build once per element; later calls just refresh the list + current value
  let box = sel._picker;
  if (!box) {
    box = document.createElement("div");
    box.className = "client-picker";
    box.innerHTML = `
      <div class="cp-field">
        <i class="fas fa-magnifying-glass cp-icon" aria-hidden="true"></i>
        <input type="search" class="cp-input" autocomplete="off" spellcheck="false"
               placeholder="Search clients by name, email, phone or company…" aria-label="Choose client" role="combobox" aria-expanded="false">
        <button type="button" class="cp-clear" aria-label="Clear client" hidden><i class="fas fa-xmark"></i></button>
      </div>
      <ul class="cp-list" role="listbox" hidden></ul>`;
    sel.insertAdjacentElement("afterend", box);
    sel.style.display = "none";
    sel._picker = box;

    const input = box.querySelector(".cp-input"), list = box.querySelector(".cp-list"), clear = box.querySelector(".cp-clear");
    const open = () => { list.hidden = false; input.setAttribute("aria-expanded", "true"); };
    const close = () => { list.hidden = true; input.setAttribute("aria-expanded", "false"); };
    const render = () => {
      const q = input.value.toLowerCase().trim();
      const rows = (sel._clients || []).filter(c => !q || `${c.name} ${c.company || ""} ${c.email || ""} ${c.phone || ""}`.toLowerCase().includes(q)).slice(0, 40);
      list.innerHTML = rows.length
        ? rows.map(c => `<li role="option" data-id="${c.id}" tabindex="-1"><strong>${esc(c.name)}</strong>${c.is_test ? ' <span class="pill pill-test">TEST</span>' : ""}<span class="cp-sub">${esc([c.company, c.email, c.phone].filter(Boolean).join(" · "))}</span></li>`).join("")
        : `<li class="cp-empty">No match — type the details in the form below to add a new client.</li>`;
    };
    const choose = (id) => {
      sel.value = id || "";
      sel.dispatchEvent(new Event("change", { bubbles: true }));
      const c = (sel._clients || []).find(x => x.id === id);
      input.value = c ? c.name + (c.company ? " — " + c.company : "") : "";
      clear.hidden = !c;
      close();
    };
    input.addEventListener("focus", () => { input.select(); render(); open(); });
    input.addEventListener("input", () => { render(); open(); });
    input.addEventListener("keydown", (e) => {
      const items = [...list.querySelectorAll("li[data-id]")];
      const cur = items.findIndex(li => li === document.activeElement);
      if (e.key === "ArrowDown") { e.preventDefault(); (items[cur + 1] || items[0])?.focus(); }
      else if (e.key === "Enter") { e.preventDefault(); if (items[0]) choose(items[0].dataset.id); }
      else if (e.key === "Escape") close();
    });
    list.addEventListener("keydown", (e) => {
      const items = [...list.querySelectorAll("li[data-id]")], cur = items.indexOf(document.activeElement);
      if (e.key === "ArrowDown") { e.preventDefault(); (items[cur + 1] || items[0])?.focus(); }
      else if (e.key === "ArrowUp") { e.preventDefault(); (cur > 0 ? items[cur - 1] : input).focus(); }
      else if (e.key === "Enter" && document.activeElement?.dataset?.id) { e.preventDefault(); choose(document.activeElement.dataset.id); }
      else if (e.key === "Escape") { close(); input.focus(); }
    });
    list.addEventListener("mousedown", (e) => { const li = e.target.closest("li[data-id]"); if (li) { e.preventDefault(); choose(li.dataset.id); } });
    clear.addEventListener("click", () => { choose(""); input.focus(); });
    document.addEventListener("click", (e) => { if (!box.contains(e.target)) close(); });
    box._choose = choose;
  }
  // refresh for this opening of the modal
  const input = box.querySelector(".cp-input"), clear = box.querySelector(".cp-clear");
  const cur = clients.find(c => c.id === sel.value);
  input.value = cur ? cur.name + (cur.company ? " — " + cur.company : "") : "";
  clear.hidden = !cur;
  box.querySelector(".cp-list").hidden = true;
}
