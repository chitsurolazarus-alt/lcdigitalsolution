/* Live chat in the dashboard, with sounds and notifications for this phone or computer. */
(() => {
  const $ = (s, r = document) => r.querySelector(s), E = (s) => escapeHTML(String(s ?? "")), el = (t, c, h) => { const e = document.createElement(t); if (c) e.className = c; if (h != null) e.innerHTML = h; return e; };
  const fn = async (name, body) => { const { data, error } = await supabase.functions.invoke(name, { body: body || {} }); if (error) throw new Error(error.message); return data; };
  const when = (d) => { const x = new Date(d), t = x.toLocaleTimeString("en-ZA", { hour: "2-digit", minute: "2-digit" }); return x.toDateString() === new Date().toDateString() ? t : x.toLocaleDateString("en-ZA", { day: "numeric", month: "short" }) + ", " + t; };
  const wa = (p) => { let n = String(p || "").replace(/\D/g, ""); if (n[0] === "0") n = "27" + n.slice(1); return n.length > 8 ? "https://wa.me/" + n : ""; };
  let CUR = null, last = 0, L = null, known = null, timer = 0, seen = new Set(), todayN = null;

  /* ---- sound ---- */
  let ctx, buf, rang = 0; const wake = () => { try { ctx = ctx || new (window.AudioContext || window.webkitAudioContext)(); if (ctx.state !== "running") ctx.resume(); if (!buf) { buf = 1; fetch("assets/snd/new-message.mp3").then((r) => r.arrayBuffer()).then((b) => ctx.decodeAudioData(b, (x) => { buf = x; }, () => {})).catch(() => { buf = null; }); } } catch (e) {} };
  ["pointerdown", "keydown"].forEach((e) => document.addEventListener(e, wake, { passive: true }));
  const ring = (force) => { if (!force && Date.now() - rang < 2500) return false; if (buf && buf !== 1 && ctx.state === "running") { rang = Date.now(); const s = ctx.createBufferSource(); s.buffer = buf; s.connect(ctx.destination); s.start(); navigator.vibrate?.([180, 80, 180]); return true; } return false; };
  window.lcRing = ring;

  /* ---- notifications ---- */
  const can = "serviceWorker" in navigator && "PushManager" in window && "Notification" in window, iphone = /iPhone|iPad/.test(navigator.userAgent) || (navigator.platform === "MacIntel" && navigator.maxTouchPoints > 1), app = matchMedia("(display-mode: standalone)").matches || navigator.standalone;
  const mine = async () => { if (!can) return null; const r = await navigator.serviceWorker.getRegistration("/"); return r ? r.pushManager.getSubscription() : null; };
  async function bells() {
    const on = can && Notification.permission === "granted" && !!(await mine().catch(() => null)); document.querySelectorAll("[data-bell]").forEach((b) => {
      const full = b.dataset.bell === "full"; b.hidden = on && !full; b.replaceChildren(); const t = el("div", "mid"), a = el("div", "acts"), btn = (x, f, k) => { const c = el("button", "btn btn-sm " + (k || "btn-ghost"), x); c.type = "button"; c.onclick = f; a.append(c); };
      if (on) { t.innerHTML = "<b>Notifications are on for this device</b><div class='inf'>You hear about new chats, leads, bookings and client messages, even when this app is closed.</div>"; btn("Send me a test", test, "btn-primary"); btn("Test with the app closed", async () => { try { await fn("push-test", { later: 1 }); toast("Close the app now. It comes in 20 seconds."); } catch (e) { toast(e.message); } }); btn("Play the sound", () => { wake(); setTimeout(() => ring(true), 250); }); btn("Turn off", off); }
      else if (!can) { t.innerHTML = iphone && !app ? "<b>Open the L.C Admin app to turn on notifications</b><div class='inf'>In Safari, tap the Share button, then Add to Home Screen. Open L.C Admin from your Home Screen, and tap Turn on here.</div>" : "<b>This browser can't show notifications</b><div class='inf'>Use the app on your Home Screen, or Chrome, Edge or Safari. An iPhone needs iOS 16.4 or newer.</div>"; }
      else if (Notification.permission === "denied") t.innerHTML = `<b>Notifications are blocked on this device</b><div class='inf'>${iphone ? "On your iPhone, open Settings, then Notifications, then L.C Admin. Switch on Allow Notifications and Sounds, then open this app again." : "Tap the icon next to the web address, allow notifications, then reload this page."}</div>`;
      else { t.innerHTML = "<b>Get a sound when someone writes to you</b><div class='inf'>It works even when this app is closed. Turn it on once on each phone or computer.</div>"; btn("Turn on", turnOn, "btn-primary"); }
      b.append(t, a);
      if (full) fn("push-key").then((r) => { const min = r.timer ? Math.round((Date.now() - new Date(r.timer)) / 6e4) : null, ok = min !== null && min < 20; b.querySelector(".tm27")?.remove(); const d = el("div", "tm27", ok ? `<b>Checks for emails and bank payments run by themselves</b><div class='inf'>Last check: ${min < 1 ? "just now" : min === 1 ? "1 minute ago" : min + " minutes ago"}.</div>` : `<b class="bad">Emails and bank payments are only checked when someone opens the website</b><div class='inf'>The 5 minute timer in cPanel is ${min === null ? "not set up yet" : "not running any more"}. Open cPanel, then Cron Jobs, and add it.</div>`); d.style.cssText = "flex-basis:100%;border-top:1px solid var(--line);padding-top:12px;margin-top:4px"; b.style.flexWrap = "wrap"; b.append(d); }).catch(() => {});
    });
  }
  async function turnOn() {
    try { wake(); if (await Notification.requestPermission() !== "granted") return bells(); const reg = await navigator.serviceWorker.register("/sw.js"); await navigator.serviceWorker.ready; const { key } = await fn("push-key"), k = Uint8Array.from(atob(key.replace(/-/g, "+").replace(/_/g, "/")), (c) => c.charCodeAt(0));
      let s = await reg.pushManager.getSubscription(); if (s) { const o = new Uint8Array(s.options.applicationServerKey || []); if (o.length !== k.length || o.some((v, i) => v !== k[i])) { await s.unsubscribe(); s = null; } } s = s || await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: k });
      await fn("push-on", { sub: s.toJSON(), label: iphone ? "iPhone" : navigator.platform || "Browser" }); await bells(); test(); } catch (e) { toast("Could not turn it on: " + e.message); bells(); }
  }
  async function off() { try { const s = await mine(); if (s) { await fn("push-off", { endpoint: s.endpoint }); await s.unsubscribe(); } } catch (e) { toast(e.message); } bells(); }
  async function test() { try { const r = await fn("push-test"); toast(r.sent ? "Sent. You should see it in a few seconds." : "It was not accepted. Turn it off and on again."); } catch (e) { toast(e.message); } }

  /* ---- the list of chats ---- */
  const panel = () => $('[data-tab-panel="chat"]'), showing = () => panel() && panel().style.display !== "none" && !document.hidden;
  async function tick() {
    clearTimeout(timer); try { L = await fn("chats"); window.lcChats?.(L); } catch (e) { timer = setTimeout(tick, 30000); return; }
    const b = $("#chatBadge"); if (b) { b.hidden = !L.unread; b.textContent = L.unread; } document.title = (L.unread ? `(${L.unread}) ` : "") + "Admin Dashboard | L.C Digital Solution"; if (!L.unread && navigator.clearAppBadge) navigator.clearAppBadge().catch(() => {});
    const now = new Map(L.chats.map((c) => [c.id, c.unread])); if (known && L.chats.some((c) => c.unread > (known.get(c.id) || 0) && !(c.id === CUR && showing()))) { ring(); const c = L.chats.find((x) => x.unread > (known.get(x.id) || 0)); toast(`${c.name}: ${c.text}`); } known = now;
    if (showing()) list(); if (CUR && showing()) await more(); timer = setTimeout(tick, document.hidden ? 30000 : showing() ? 3500 : 10000);
  }
  function list() {
    const b = $("#chatList"); if (!L.chats.length) { b.innerHTML = '<p class="sorry">When someone writes in the chat on your website, it shows here and your phone makes a sound.</p>'; return; }
    b.replaceChildren(...L.chats.map((c) => { const x = el("button", "ml" + (c.unread ? " new" : "") + (c.id === CUR ? " cur" : ""), `<b>${c.here ? '<i class="here" title="On the website now"></i>' : ""}${E(c.name)}${c.unread ? ` <em>${c.unread}</em>` : ""}</b><span>${c.who === "me" ? "You: " : c.who === "bot" ? "Assistant: " : ""}${E(c.text)}</span><small>${when(c.at)}</small>`); x.type = "button"; x.onclick = () => openChat(c.id); return x; }));
  }
  const bub = (m) => { if (seen.has(m.id)) return; seen.add(m.id); last = Math.max(last, m.id); const d = el("div", "tb" + (m.who === "me" ? " me" : m.who === "visitor" ? "" : m.who === "bot" ? " bot" : " note")); if (m.who === "bot") d.append(el("small", "", "Assistant")); d.append(m.text); const t = el("small", "", when(m.at)); if (m.who !== "note") d.append(t); $("#chatLog").append(d); };
  function head(r) { const h = $("#chatHead"); h.innerHTML = `<div class="mid"><b>${E(r.name)}</b><div class="inf">${r.here ? '<i class="here"></i> On the website now' : "Left the website"}${r.contact && r.contact !== r.name ? "<br>" + E(r.contact) : ""}</div></div>`; const a = el("div", "acts"), btn = (t, f) => { const b = el("button", "btn btn-ghost btn-sm", t); b.type = "button"; b.onclick = f; a.append(b); };
    if (wa(r.contact) && !String(r.contact).includes("@")) { const w = el("a", "btn btn-ghost btn-sm", "WhatsApp"); w.href = wa(r.contact); w.target = "_blank"; w.rel = "noopener"; a.append(w); } btn(r.human ? "Let the assistant answer" : "I will answer", async () => { try { await fn("chat-bot", { id: CUR, on: r.human }); more(true); } catch (e) { toast(e.message); } });
    btn("Delete", async () => { if (!confirm("Delete this chat? This can't be undone.")) return; try { await fn("chat-delete", { id: CUR }); shut(); tick(); } catch (e) { toast(e.message); } }); h.append(a); }
  function shut() { CUR = null; $("#chatOne").hidden = true; $("#chatWrap").classList.remove("one"); if (L) list(); }
  let HEAD = ""; async function more(force) { const id = CUR; try { const r = await fn("chat-open", { id, after: last }); if (id !== CUR) return; const n = r.messages.filter((m) => !seen.has(m.id)); if (n.some((m) => m.who === "visitor") && $("#chatLog").children.length) ring(); n.forEach(bub); if (n.length) $("#chatLog").scrollTop = 1e9; const k = JSON.stringify([r.name, r.contact, r.here, r.human]); if (force || k !== HEAD) { HEAD = k; head(r); } } catch (e) { toast(e.message); shut(); } }
  async function openChat(id) { goTab("chat"); CUR = id; last = 0; seen = new Set(); HEAD = ""; $("#chatOne").hidden = false; $("#chatWrap").classList.add("one"); $("#chatLog").replaceChildren(); $("#chatHow").textContent = ""; await more(true); if (matchMedia("(pointer: fine)").matches) $("#chatText").focus(); tick(); }
  window.openChat = openChat;
  const go = (h) => { h = String(h || ""); if (h.startsWith("chat-")) openChat(h.slice(5)); else if (h.startsWith("plan-")) { goTab("plan"); window.lcPlanOpen?.(h.slice(5)); } else if (h && $(`[data-tab-target="${CSS.escape(h)}"]`)) goTab(h); };

  document.addEventListener("DOMContentLoaded", async () => {
    if (typeof requireAuth === "function" && !(await requireAuth())) return;
    $("#chatBack").onclick = shut; const f = $("#chatForm"), t = $("#chatText");
    t.addEventListener("keydown", (e) => { if (e.key === "Enter" && !e.shiftKey && matchMedia("(pointer: fine)").matches) { e.preventDefault(); f.requestSubmit(); } });
    f.onsubmit = async (e) => { e.preventDefault(); const v = t.value.trim(), b = $("button[type=submit]", f); if (!v || !CUR) return; b.disabled = true; $("#chatHow").textContent = "Sending..."; try { const r = await fn("chat-reply", { id: CUR, text: v, after: last }); t.value = ""; r.messages.forEach(bub); $("#chatLog").scrollTop = 1e9; $("#chatHow").textContent = r.how; more(true); } catch (x) { $("#chatHow").textContent = x.message; } b.disabled = false; };
    document.querySelectorAll('[data-tab-target="chat"]').forEach((a) => a.addEventListener("click", () => setTimeout(tick, 0))); document.addEventListener("visibilitychange", () => { if (!document.hidden) tick(); });
    if (can) { navigator.serviceWorker.addEventListener("message", (e) => { if (e.data?.lcPush && !document.hidden) { const c = e.data.lcPush.tag || ""; if (!(CUR && c === "chat-" + CUR && showing())) ring(); tick(); if (typeof refreshToday === "function") refreshToday(); } if (e.data?.lcOpen) go(e.data.lcOpen); }); if (Notification.permission === "granted") navigator.serviceWorker.register("/sw.js").then(async () => { const s = await mine(); if (s) fn("push-on", { sub: s.toJSON(), label: iphone ? "iPhone" : navigator.platform || "Browser" }).catch(() => {}); }).catch(() => {}); }
    bells(); tick(); let h = location.hash.slice(1); if (!h) { try { h = localStorage.getItem("lc-go") || ""; localStorage.removeItem("lc-go"); } catch (e) {} } if (h) setTimeout(() => go(h), 60);
  });
})();
