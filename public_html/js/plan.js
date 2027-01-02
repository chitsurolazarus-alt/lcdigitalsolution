/* plan.js: the 2027 plan. A calendar with jobs to tick, this month's focus, and targets next to the real numbers. */
(() => {
  const { ic, el, rand, day, many } = lc27, $ = (s, r = document) => r.querySelector(s), $$ = (s, r = document) => [...r.querySelectorAll(s)], X = (s) => escapeHTML(String(s ?? ""));
  const db = async (q) => { const { data, error } = await q; if (error) throw new Error(error.message); return data; };
  const add = (d, n) => new Date(Date.parse(d + "T12:00:00Z") + n * 864e5).toISOString().slice(0, 10), dow = (d) => (new Date(d + "T12:00:00Z").getUTCDay() + 6) % 7, monday = (d) => add(d, -dow(d));
  const name = (m, o) => new Date(m + "-15T12:00").toLocaleDateString("en-GB", { month: o || "long" }), endOf = (m) => add(`${m.slice(0, 5)}${String(+m.slice(5) % 12 + 1).padStart(2, "0")}-01`.replace(/^(\d{4})-01-01$/, (x, y) => m.endsWith("12") ? `${+y + 1}-01-01` : x), -1);
  const YEAR = "2027", T0 = () => isoToday(), short = (d) => day(d, { day: "numeric", month: "short" });
  const span = (r) => r.start_date === r.end_date ? day(r.start_date) : r.start_date.slice(0, 7) === r.end_date.slice(0, 7) ? `${+r.start_date.slice(8)} to ${short(r.end_date)}` : `${short(r.start_date)} to ${short(r.end_date)}`;
  const isLate = (r) => !r.done && r.kind === "goal" && r.end_date < T0(), byDate = (a, b) => a.start_date.localeCompare(b.start_date) || a.end_date.localeCompare(b.end_date) || a.id.localeCompare(b.id);
  let ITEMS = null, MONTHS = [], PAID = {}, M = "", DAY = "", ERR = "";

  async function load() {
    if (!M) { const t = T0(); M = t < YEAR ? YEAR + "-01" : t.slice(0, 4) > YEAR ? YEAR + "-12" : t.slice(0, 7); DAY = t.slice(0, 7) === M ? t : ""; }
    try {
      [ITEMS, MONTHS] = await Promise.all([db(supabase.from("plan_items").select("*").order("start_date", { ascending: true })), db(supabase.from("plan_months").select("*").order("id", { ascending: true }))]); ERR = ""; ITEMS.sort(byDate);
      try { const p = await db(supabase.from("payments").select("amount,paid_at,is_test").gte("paid_at", "2026-12-31T22:00:00Z")); PAID = {}; p.forEach((x) => { if (x.is_test || !x.paid_at) return; const k = new Date(Date.parse(x.paid_at) + 72e5).toISOString().slice(0, 7); PAID[k] = (PAID[k] || 0) + Number(x.amount || 0); }); } catch (e) {}
    } catch (e) { ERR = e.message; }
    draw();
  }
  const goals = (m) => ITEMS.filter((r) => r.kind === "goal" && r.start_date.slice(0, 7) === m), weekly = (m) => ITEMS.filter((r) => r.kind === "habit" && r.start_date.slice(0, 7) === m), done = (l) => l.filter((r) => r.done).length;
  const bar = (n, of, say) => `<div class="pb27" role="img" aria-label="${X(say)}"><i style="width:${of ? Math.min(100, n / of * 100) : 0}%"></i></div>`;

  /* ---- one job with its tick ---- */
  function job(r, when) {
    const d = el("div", "jb27" + (r.done ? " done" : ""), `<label><input type="checkbox"${r.done ? " checked" : ""}><span><b>${X(r.title)}</b>${r.notes ? `<small>${X(r.notes)}</small>` : ""}${when ? `<small data-when class="${isLate(r) ? "bad" : ""}">${isLate(r) ? "Late: " : ""}${span(r)}</small>` : ""}</span></label>`), b = el("button", "", "Edit"); b.type = "button"; b.setAttribute("aria-label", "Edit " + r.title); b.onclick = () => form(r); d.append(b);
    const i = $("input", d); i.dataset.id = r.id; i.onchange = () => tick(r, i.checked); return d;
  }
  async function tick(r, on) {
    const show = () => { r.done = on; $$(`[data-id="${r.id}"]`).forEach((i) => { i.checked = on; const j = i.closest(".jb27"), l = $("small.bad, small[data-when]", j); j.classList.toggle("done", on); if (l) { l.className = isLate(r) ? "bad" : ""; l.textContent = (isLate(r) ? "Late: " : "") + span(r); } }); soft(); }; show();   // the lists stay where they are, so a second tap can't hit another job
    try { await db(supabase.from("plan_items").update({ done: on, done_at: on ? new Date().toISOString() : null }).eq("id", r.id)); const m = r.start_date.slice(0, 7), g = goals(m); if (on && r.kind === "goal" && done(g) === g.length) toast(`All ${name(m)} jobs are done. Well done!`); } catch (e) { on = !on; show(); toast("Not saved: " + e.message); }
  }

  /* ---- the calendar ---- */
  function calendar() {
    const c = el("div", "cal27"), first = monday(M + "-01"), last = endOf(M), t = T0(); c.append(el("div", "wd27", ["Mon", "Tue", "Wed", "Thu", "Fri", "Sat", "Sun"].map((d) => `<span>${d}</span>`).join("")));
    for (let w = first; w <= last; w = add(w, 7)) {
      const wk = el("div", "wk27"), e = add(w, 6), lanes = [];
      const G = ITEMS.filter((r) => r.kind === "goal" && r.start_date <= e && r.end_date >= w);
      const bars = G.map((r) => { const a = r.start_date < w ? 0 : dow(r.start_date), z = r.end_date > e ? 6 : dow(r.end_date); let l = lanes.findIndex((x) => x < a); if (l < 0) l = lanes.push(-1) - 1; lanes[l] = z; const b = el("i", "gb27 " + (r.done ? "ok" : isLate(r) ? "late" : ""), `<span>${r.done ? "✓ " : ""}${X(r.title)}</span>`); b.style.gridColumn = `${a + 1}/${z + 2}`; b.style.gridRow = l + 2; b.setAttribute("aria-hidden", "true"); if (r.start_date < w) b.classList.add("cl"); if (r.end_date > e) b.classList.add("cr"); return b; });
      wk.style.setProperty("--n", Math.max(lanes.length, 1));
      for (let i = 0; i < 7; i++) {
        const d = add(w, i), L = ITEMS.filter((r) => r.start_date <= d && r.end_date >= d), H = L.filter((r) => r.kind === "habit"), b = el("button", "dy27" + (d.slice(0, 7) !== M ? " out" : "") + (d === t ? " now" : ""), `<b>${+d.slice(8)}</b><u>${H.map((r) => `<i class="${r.done ? "ok" : ""}"></i>`).join("")}</u>`);
        b.type = "button"; b.style.gridColumn = i + 1; b.dataset.day = d; b.setAttribute("aria-pressed", d === DAY); b.setAttribute("aria-label", `${day(d, { weekday: "long", day: "numeric", month: "long" })}, ${L.length ? `${many(L.length, "job")}, ${done(L)} done` : "no jobs"}`);
        b.onclick = () => { DAY = DAY === d ? "" : d; if (DAY && d.slice(0, 7) !== M && d.slice(0, 4) === YEAR) M = d.slice(0, 7); draw(); $(`[data-day="${d}"]`)?.focus({ preventScroll: true }); }; wk.append(b);
      }
      wk.append(...bars); c.append(wk);
    }
    return c;
  }
  const list = (key, title, rows, when, none) => { const w = el("div", "", title ? `<div class="sec27"><h2>${title}</h2></div>` : ""), g = el("div", "grp27"); g.dataset.list = key; g.append(...rows.map((r) => job(r, when))); if (!rows.length) g.innerHTML = `<p class="sorry">${none}</p>`; w.append(g); return w; };

  /* ---- targets ---- */
  function targets(m) {
    const row = (n, real, goal, f, own) => `<div class="tg27"><div><b>${n}</b><span>${real == null ? "Not filled in" : f(real)} <em>of ${f(goal)}</em></span></div>${bar(real || 0, goal, `${n}: ${real == null ? "not filled in" : f(real)} of ${f(goal)}`)}${own ? `<small>${own}</small>` : ""}</div>`, no = (x) => String(x);
    const w = el("div", "", `<div class="sec27"><h2>${name(m.id)} targets</h2><button type="button">Fill in my numbers</button></div><div class="grp27 tgs27">${row("Sales", m.sales, m.t_sales, no)}${row("Care clients", m.care, m.t_care, no)}${row("Money in", PAID[m.id] || 0, m.t_money, rand, "Counted from the payments in your dashboard")}${row("Car account", m.car, m.t_car, rand)}</div>`); $(".sec27 button", w).onclick = () => numbers(m); return w;
  }
  const field = (n, label, type, v, more = "") => `<div class="form-field"><label for="pl-${n}">${label}</label>${type === "area" ? `<textarea id="pl-${n}" name="${n}" rows="3">${X(v)}</textarea>` : `<input id="pl-${n}" name="${n}" type="${type}" value="${X(v)}" ${more}>`}</div>`;
  function numbers(m) {
    const f = el("form", "pf27", field("sales", `Sales in ${name(m.id)}`, "number", m.sales ?? "", 'min="0" step="1" inputmode="numeric"') + field("care", "Care clients you have now", "number", m.care ?? "", 'min="0" step="1" inputmode="numeric"') + field("car", "In your car account now (R)", "number", m.car ?? "", 'min="0" step="0.01" inputmode="decimal"') + '<p class="sorry"></p><button class="btn btn-primary" type="submit">Save</button>'), d = lcSheet(`${name(m.id)} numbers`, "Money in fills in by itself when you record a payment.", [], f);
    f.onsubmit = async (e) => { e.preventDefault(); const g = (n) => f.elements[n].value === "" ? null : Number(f.elements[n].value), o = { sales: g("sales"), care: g("care"), car: g("car") }; try { await db(supabase.from("plan_months").update(o).eq("id", m.id)); Object.assign(m, o); d.close(); draw(); toast("Saved."); } catch (x) { $(".sorry", f).textContent = x.message; } };
  }

  /* ---- add, change, move, delete ---- */
  function form(r) {
    const t = T0(), s = r?.start_date || DAY || (t.slice(0, 7) === M ? t : M + "-01"), lim = `min="${YEAR}-01-01" max="${YEAR}-12-31" required`;
    const f = el("form", "pf27", field("title", "What must you do?", "text", r?.title || "", 'maxlength="250" required') + `<div class="two27">${field("start_date", "From", "date", s, lim)}${field("end_date", "Until", "date", r?.end_date || s, lim)}</div>` + field("notes", "Notes", "area", r?.notes || "") + '<p class="sorry" role="alert"></p><div class="acts"><button class="btn btn-primary" type="submit">Save</button></div>'), E = f.elements, d = lcSheet(r ? "Change this job" : "Add a job", r ? "To move it, change the dates." : "It shows on your calendar.", [], f), msg = $(".sorry", f);
    E.start_date.onchange = () => { if (!r && E.end_date.value < E.start_date.value || r && r.start_date === r.end_date) E.end_date.value = E.start_date.value; };
    if (r) { const b = el("button", "btn btn-ghost", "Delete"); b.type = "button"; b.onclick = async () => { if (!confirm(`Delete “${r.title}”? This can't be undone.`)) return; try { await db(supabase.from("plan_items").delete().eq("id", r.id)); ITEMS = ITEMS.filter((x) => x !== r); d.close(); draw(); toast("Deleted."); } catch (x) { msg.textContent = x.message; } }; $(".acts", f).append(b); }
    f.onsubmit = async (e) => { e.preventDefault(); const o = { title: E.title.value.trim(), start_date: E.start_date.value, end_date: E.end_date.value, notes: E.notes.value.trim() || null }, b = $("[type=submit]", f); if (!o.title) return void (msg.textContent = "Write what you must do."); if (o.end_date < o.start_date) return void (msg.textContent = "“Until” must be on or after “From”."); b.disabled = true;
      try { if (r) { await db(supabase.from("plan_items").update(o).eq("id", r.id)); Object.assign(r, o); } else ITEMS.push(await db(supabase.from("plan_items").insert({ ...o, kind: "goal", done: false }).select().single())); ITEMS.sort(byDate); M = o.start_date.slice(0, 7); DAY = o.start_date; d.close(); draw(); toast("Saved."); } catch (x) { msg.textContent = x.message; b.disabled = false; } };
  }
  window.lcPlanAdd = () => { goTab("plan"); if (ITEMS) form(null); };

  /* ---- the page ---- */
  function unlock() {
    const f = el("form", "pf27 un27", `<p>Your plan is private, so it is locked until you open it here once.</p>${field("code", "Paste your plan code", "text", "", 'autocomplete="off" autocapitalize="none" spellcheck="false" required')}<p class="sorry" role="alert"></p><button class="btn btn-primary" type="submit">Open my plan</button>`);
    f.onsubmit = async (e) => { e.preventDefault(); const b = $("button", f); b.disabled = true; try { const { error } = await supabase.functions.invoke("plan-load", { body: { code: f.elements.code.value } }); if (error) throw new Error(error.message); await load(); toast("Your 2027 plan is ready."); } catch (x) { $(".sorry", f).textContent = x.message; b.disabled = false; } }; return f;
  }
  function soft() { const P = $("#plan27"), box = el("div"), x = $(".mo27", P)?.scrollLeft; if (!$(".cal27", P)) return; page(box); [".say27", ".mo27", ".fo27", ".cal27", ".wk28"].forEach((s) => { const a = $(s, P), b = $(s, box); if (a && b) a.replaceWith(b); }); $(".mo27", P).scrollLeft = x; }
  function draw() { today(); const P = $("#plan27"); if (P) page(P); }
  function page(P) {
    const keep = $(".mo27", P)?.scrollLeft;
    if (!ITEMS) { P.innerHTML = `<h2 class="ph27">2027 plan</h2><p class="sorry">${X(ERR || "Loading...")}</p>`; return; }
    if (!MONTHS.length) { P.replaceChildren(el("h2", "ph27", "2027 plan"), unlock()); return; }
    const m = MONTHS.find((x) => x.id === M) || MONTHS[0], all = ITEMS.filter((r) => r.kind === "goal"), g = goals(m.id), w = weekly(m.id), i = MONTHS.indexOf(m), n = name(m.id), t = T0(); P.replaceChildren();
    const top = el("div", "pt28", `<h2 class="ph27">2027 plan</h2><button type="button" class="btn btn-primary btn-sm">Add a job</button>`); $("button", top).onclick = () => form(null);
    const strip = el("div", "mo27"); strip.setAttribute("role", "group"); strip.setAttribute("aria-label", "Months"); MONTHS.forEach((x) => { const q = goals(x.id), k = done(q), b = el("button", "", `<b>${name(x.id, "short")}</b><span>${q.length && k === q.length ? "Done" : `${k} of ${q.length}`}</span>`); b.type = "button"; b.setAttribute("aria-pressed", x === m); b.setAttribute("aria-label", `${name(x.id)}, ${k} of ${q.length} jobs done`); b.onclick = () => { M = x.id; DAY = t.slice(0, 7) === M ? t : ""; draw(); $(".mo27 [aria-pressed=true]")?.focus({ preventScroll: true }); }; strip.append(b); });
    const wait = t < YEAR ? lc27.daysTo(YEAR + "-01-01") : 0;
    P.append(top, el("p", "say27", `<b>${done(all)} of ${all.length}</b> jobs done this year.${wait ? ` Your plan starts in ${many(wait, "day")}.` : ""}`), strip);
    const rm = el("div", "rm28"); P.append(rm); reminders(rm);
    const L = el("div"), R = el("div"), cols = el("div", "cols27 pl27"); cols.append(L, R); P.append(cols);
    L.append(el("div", "fo27", `<span>${n}</span><h3>${X(m.focus)}</h3>${bar(done(g), g.length, `${done(g)} of ${g.length} ${n} jobs done`)}<p>${done(g)} of ${many(g.length, n + " job")} done</p>`), calendar());
    L.append(el("p", "key27", '<i class="k1"></i>Job <i class="k2"></i>Done <i class="k3"></i>Late <i class="k4"></i>Weekly job'));
    if (DAY) { const D = ITEMS.filter((r) => r.start_date <= DAY && r.end_date >= DAY); L.append(list("day", DAY === t ? "Today" : day(DAY, { weekday: "long", day: "numeric", month: "long" }), D, false, "No jobs on this day.")); } else L.append(el("p", "sorry", "Tap a day to see its jobs."));
    R.append(list("month", `${n} jobs`, g, true, "No jobs this month."));
    if (w.length) R.append(el("p", "inf wk28", `<b>${done(w)} of ${w.length}</b> weekly jobs done. They are the small dots, so tap a day to tick them.`));
    R.append(el("div", "ab27", `<p><b>${n} is a win when:</b> ${X(m.done_when)}.</p><p><b>Ask Claude for:</b> ${X(m.helper)}.</p>`), targets(m));
    if (keep != null) strip.scrollLeft = keep; const a = $("[aria-pressed=true]", strip); if (a && strip.clientWidth && (a.offsetLeft < strip.scrollLeft + 8 || a.offsetLeft + a.offsetWidth > strip.scrollLeft + strip.clientWidth - 8)) strip.scrollLeft = a.offsetLeft - strip.clientWidth / 2 + a.offsetWidth / 2;
  }

  /* ---- reminders on the phone ---- */
  let REM = null;
  async function reminders(box) {
    const say = () => { if (!REM) return; const on = REM.on, no = !REM.devices; box.innerHTML = `<div><b>${!on ? "Reminders are off" : no ? "Turn on notifications to get reminders" : "Reminders at 08:00, 13:00 and 18:00"}</b><small>${!on ? "You get no messages about your plan." : no ? "Open Settings on your phone's L.C Admin app and turn on notifications." : "Your phone asks about each open job until you tap Done."}</small></div>`; const a = el("div", "acts"), btn = (t, f) => { const b = el("button", "btn btn-ghost btn-sm", t); b.type = "button"; b.onclick = async () => { b.disabled = true; try { await f(); } catch (e) { toast(e.message); } b.disabled = false; }; a.append(b); };
      if (on && !no) btn("Send me one now", async () => { const r = await fnCall({ test: 1 }); toast(!r.open ? "You have no open jobs today." : r.sent ? "Sent. Look at your phone." : "Your phone did not accept it. Turn notifications off and on again."); });
      if (!no || !on) btn(on ? "Turn off" : "Turn on", async () => { REM = await fnCall({ on: !on }); say(); }); box.append(a); };
    say(); if (!REM) try { REM = await fnCall({}); say(); } catch (e) { box.remove(); }
  }
  const fnCall = async (b) => { const { data, error } = await supabase.functions.invoke("plan-remind", { body: b }); if (error) throw new Error(error.message); return data; };
  /* a tapped reminder opens here: one job, or all the open ones */
  async function ask(id) {
    if (!ITEMS) { for (let i = 0; i < 60 && !ITEMS; i++) await new Promise((r) => setTimeout(r, 100)); if (!ITEMS) return; }
    const t = T0(), L = id === "todo" ? ITEMS.filter((r) => !r.done && r.start_date <= t && (r.end_date >= t || r.kind === "goal")) : ITEMS.filter((r) => r.id === id);
    if (!L.length) return toast(id === "todo" ? "Nothing is open. Well done!" : "That job is no longer on your plan."); $("dialog.sh27")?.close();
    if (L.length > 1) { const g = el("div", "grp27"); g.append(...L.map((r) => job(r, true))); return lcSheet(`${L.length} jobs to do`, "Tick the ones you have done. The others come back as a reminder.", [], g); }
    const r = L[0], f = el("div", "ask28", `${r.notes ? `<p>${X(r.notes)}</p>` : ""}<p class="inf${isLate(r) ? " bad" : ""}">${r.done ? "You marked this as done." : (isLate(r) ? "Late: " : "") + span(r)}</p>`), a = el("div", "acts"), b = (x, k, go) => { const c = el("button", "btn " + k, x); c.type = "button"; c.onclick = go; a.append(c); }; f.append(a); const d = lcSheet(r.title, "", [], f);
    if (r.done) return b("Close", "btn-primary", () => d.close());
    b("Done", "btn-primary", async () => { d.close(); await tick(r, true); if (r.done) toast("Done. No more reminders for this one."); }); b("Not yet, remind me again", "btn-ghost", () => d.close());
  }
  window.lcPlanOpen = ask;

  /* ---- this week, on the Today page ---- */
  function today() {
    const box = $("#planToday"); if (!box || !ITEMS) return; box.replaceChildren(); const t = T0(), e = add(monday(t), 6), s = monday(t), open = () => goTab("plan");
    const head = (h) => { const d = el("div", "sec27", `<h2>${h}</h2><button type="button">Open my plan</button>`); $("button", d).onclick = open; box.append(d); };
    if (!MONTHS.length) { head("Your 2027 plan"); const b = el("button", "row27 grp27", `<div><b>Your plan is ready</b><span>Tap here and paste your plan code</span></div>${ic("next")}`); b.type = "button"; b.onclick = open; box.append(b); return; }
    let L = ITEMS.filter((r) => r.start_date <= (r.kind === "habit" ? t : e) && r.end_date >= s || isLate(r)), h = "This week's plan"; if (!L.length) { const n = ITEMS.find((r) => r.start_date > t); if (!n) return; L = ITEMS.filter((r) => r.kind === "goal" && r.start_date === n.start_date); h = `Your plan starts ${short(n.start_date)}`; if (t >= YEAR) h = `Next on your plan`; }
    L = [...L].sort((a, b) => a.done - b.done || isLate(a) - isLate(b) || a.end_date.localeCompare(b.end_date) || byDate(a, b)); head(h); const g = el("div", "grp27"); g.dataset.list = "week"; g.append(...L.slice(0, 5).map((r) => job(r, true))); box.append(g);
    if (L.length > 5) { const k = L.slice(5).filter(isLate).length, b = el("button", "row27", `<div><b>See ${L.length - 5} more</b>${k ? `<span class="bad">${k} late</span>` : ""}</div>${ic("next")}`); b.type = "button"; b.onclick = open; g.append(b); }
  }

  document.addEventListener("DOMContentLoaded", async () => { if (!(await requireAuth())) return; load(); let away = 0; document.addEventListener("visibilitychange", () => { if (document.hidden) away = Date.now(); else if (away && Date.now() - away > 60000 && !$("dialog.sh27")) load(); }); $$('[data-tab-target="plan"]').forEach((l) => l.addEventListener("click", () => draw())); });
})();
