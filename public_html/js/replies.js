/* Replies to your emails, and the people who said they would come back to you. */
(() => {
  const $ = (s, r = document) => r.querySelector(s), E = (s) => escapeHTML(String(s ?? "")), el = (t, c, h) => { const e = document.createElement(t); if (c) e.className = c; if (h != null) e.innerHTML = h; return e; };
  const fn = async (name, body) => { const { data, error } = await supabase.functions.invoke(name, { body: body || {} }); if (error) throw new Error(error.message); return data; };
  const add = (d, n) => { const x = new Date(d + "T12:00Z"); x.setUTCDate(x.getUTCDate() + n); return x.toISOString().slice(0, 10); }, day = (d, long) => new Date(d + "T12:00").toLocaleDateString("en-ZA", { weekday: long ? "long" : "short", day: "numeric", month: "short" });
  const got = (d) => new Date(String(d).replace(" ", "T").slice(0, 19) + "Z").toLocaleDateString("en-ZA", { day: "numeric", month: "short" });
  let L = null, ALL = false, ALLF = false, FOR = null, timer = 0;

  /* ---- the message to send, ready to read and change ---- */
  const hi = (r) => { const n = String(r.name || "").trim(), p = n.split(/\s+/); return r.about !== n && p.length < 4 && /^[\p{L}'-]{2,}$/u.test(p[0]) && !/^(info|admin|sales|office|the|team|hello|contact)$/i.test(p[0]) ? `Hi ${p[0]},` : "Good day,"; };
  function words(r) {
    const job = r.kind === "job", about = r.about ? `the website for ${r.about}` : "the work we talked about";
    if (job) return `${hi(r)}\n\nI hope you are well. You mentioned that you would come back to me, so I am following up on my email. I am still very interested, and I am happy to send anything else you need.\n\nIs there any news you can share?`;
    return `${hi(r)}\n\nIt is Lazarus from L.C Digital Solution. You said you would come back to me about ${about}, so I am checking in.\n\nIs now a good time to talk about it? You can answer here, or tell me a day and time that suits you and I will call.`;
  }
  const waLink = (r) => { let n = String(r.phone || "").replace(/\D/g, ""); if (n[0] === "0") n = "27" + n.slice(1); return n.length > 8 ? `https://wa.me/${n}?text=${encodeURIComponent(words(r))}` : ""; };
  const mailTo = (r) => composeMail({ to: r.email, subject: /^re:/i.test(r.subject || "") ? r.subject : "Re: " + (r.subject || "Your website"), body: words(r), in_reply_to: r.message_id || "", top: true });

  /* ---- drawing ---- */
  const btn = (t, f, k) => { const b = el("button", "btn btn-sm " + (k || "btn-ghost"), t); b.type = "button"; b.onclick = f; return b; };
  const set = async (b) => { try { L = await fn("reply-set", b); draw(); window.refreshToday?.(); } catch (e) { toast(e.message); } };
  const late = (r) => r.remind_on < L.today ? ["red", "Late, since " + day(r.remind_on)] : r.remind_on === L.today ? ["blue", "Go after them today"] : ["grey", "Remind me " + day(r.remind_on)];
  function promised(r) {
    const [k, t] = late(r), d = el("div", "it", `<div class="mid"><b>${E(r.name)}</b>${r.about && r.about !== r.name ? `<div class="inf">${E(r.about)}</div>` : ""}${r.promise ? `<q class="say27">${E(r.promise)}</q>` : ""}<div class="inf">${r.kind === "job" ? "Job reply, " : ""}${r.uid ? "emailed you" : "added"} ${got(r.got_at)}</div></div><div class="sts"><span class="st st-${k}">${t}</span></div>`), a = el("div", "acts"), w = waLink(r), now = r.remind_on <= L.today;
    if (w) { const l = el("a", "btn btn-sm " + (now ? "btn-primary" : "btn-ghost"), "WhatsApp"); l.href = w; l.target = "_blank"; l.rel = "noopener"; a.append(l); }
    if (r.email) a.append(btn("Email", () => mailTo(r), now && !w ? "btn-primary" : "")); if (r.uid) a.append(btn("Read", () => read(r)));
    a.append(btn("Change the day", () => pick(r)), btn("Done", () => set({ id: r.id, do: "done" }))); d.append(a); return d;
  }
  const MOOD = { keen: ["green", "Sounds keen"], no: ["grey", "Said no"], stop: ["red", "Asked you to stop"], other: ["blue", "New reply"], promise: ["blue", "New reply"] };
  function fresh(r) {
    const [k, t] = MOOD[r.mood] || MOOD.other, d = el("div", "it", `<div class="mid"><b>${E(r.name)}</b>${r.about && r.about !== r.name ? `<div class="inf">${E(r.about)}</div>` : ""}<q class="say27">${E(String(r.body || "").replace(/\s+/g, " ").slice(0, 220))}</q><div class="inf">${r.kind === "job" ? "Job reply, " : ""}${got(r.got_at)}</div></div><div class="sts"><span class="st st-${k}">${t}</span></div>`), a = el("div", "acts");
    a.append(btn(["no", "stop"].includes(r.mood) ? "Read" : "Read and answer", () => { set({ id: r.id, do: "seen" }); read(r); }, "btn-primary")); if (!["no", "stop"].includes(r.mood)) a.append(btn("They will come back", () => pick(r)));
    a.append(btn("Seen", () => set({ id: r.id, do: "seen" }))); if (r.kind === "client") a.append(btn("Not a client", () => { if (confirm(`Take ${r.name} off your lists? New emails from this address will not show here.`)) set({ id: r.id, do: "ignore" }); })); d.append(a); return d;
  }
  const read = (r) => { goTab("email"); window.readMail27?.(r.uid); };
  function draw() {
    const p = $("#promList"), f = $("#freshList"); if (!p || !L) return; const n = L.promised.length, due = L.promised.filter((r) => r.remind_on <= L.today).length;
    $("#promHead").textContent = "Promised to come back" + (n ? ` (${n})` : ""); $("#promSay").textContent = n ? due ? `${due} to go after today. The message is already written: tap WhatsApp or Email, read it and send it.` : "Nobody is due today. You get a notification on the day." : "When someone says they will get back to you, they stay here until you go after them.";
    p.replaceChildren(...(ALL ? L.promised : L.promised.slice(0, Math.max(3, Math.min(due, 6)))).map(promised)); const h = n - p.children.length; if (h > 0) p.append(btn(`Show ${h} more`, () => { ALL = true; draw(); }));
    $("#freshBox").hidden = !L.fresh.length; $("#freshHead").textContent = `Replies to your emails (${L.fresh.length})`; f.replaceChildren(...(ALLF ? L.fresh : L.fresh.slice(0, 3)).map(fresh)); const g = L.fresh.length - f.children.length; if (g > 0) f.append(btn(`Show ${g} more`, () => { ALLF = true; draw(); }));
  }
  async function load() { clearTimeout(timer); try { L = await fn("replies"); draw(); } catch (e) {} timer = setTimeout(load, document.hidden ? 300000 : 60000); }

  /* ---- choosing a day, or adding someone from WhatsApp or a call ---- */
  function pick(r) {
    FOR = r || {}; const f = $("#promForm"), own = !(FOR.id || FOR.lead_id); f.reset(); $("#promTitle").textContent = own ? "Who will come back to you?" : FOR.name; f.querySelectorAll("[data-own]").forEach((x) => { x.hidden = !own; }); f.name.required = own;
    f.words.closest(".form-field").hidden = !!FOR.promise; const t = L?.today || new Date(Date.now() + 72e5).toISOString().slice(0, 10); f.date.min = t; f.date.value = FOR.remind_on > t ? FOR.remind_on : add(t, 3);
    $("#promDays").replaceChildren(...[["Tomorrow", 1], ["In 3 days", 3], ["Next week", 7], ["In 2 weeks", 14], ["Next month", 30]].map(([n, x]) => btn(n, () => { f.date.value = add(t, x); }))); $("#promMsg").textContent = ""; openModal("promModal");
  }
  window.promiseFor = pick; window.loadReplies = load;
  document.addEventListener("DOMContentLoaded", async () => {
    if (typeof requireAuth === "function" && !(await requireAuth())) return; load(); $("#promAdd").onclick = () => pick(null);
    $("#promForm").onsubmit = async (e) => { e.preventDefault(); const f = e.target, b = $("button[type=submit]", f); b.disabled = true; try { const v = { date: f.date.value, words: f.words.value.trim() }; L = FOR.id && !FOR.lead ? await fn("reply-set", { id: FOR.id, do: "later", ...v }) : await fn("promise-add", { ...v, lead_id: FOR.lead_id || "", name: f.name.value, phone: f.phone.value, about: f.about.value }); closeModal("promModal"); toast(`Saved. I will remind you on ${day(v.date, true)}.`); draw(); window.refreshToday?.(); if (FOR.after) FOR.after(); } catch (x) { $("#promMsg").textContent = x.message; } b.disabled = false; };
    document.addEventListener("visibilitychange", () => { if (!document.hidden) load(); }); navigator.serviceWorker?.addEventListener("message", (e) => { if (e.data?.lcPush) load(); });
    document.querySelectorAll('[data-tab-target="overview"]').forEach((a) => a.addEventListener("click", load));
  });
})();
