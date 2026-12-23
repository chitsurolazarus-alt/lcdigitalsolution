/* Live chat on the website. The assistant answers first; "Talk to Lazarus" brings in Lazarus himself, right here. */
(() => {
  const PREVIEW = !!window.LC_PREVIEW, KEY = "lc-chat", root = document.documentElement;
  const css = `#ask{position:fixed;right:20px;bottom:20px;z-index:41;width:64px;height:64px;padding:0;border-radius:18px;border:0;cursor:pointer;background:linear-gradient(135deg,#0066FF,#0AA5F5);color:#fff;display:grid;place-items:center;box-shadow:0 14px 40px rgba(0,50,170,.5);transition:transform .3s}#ask:hover{transform:scale(1.07)}#ask b{position:absolute;right:-7px;top:-7px;min-width:26px;height:26px;padding:0 6px;border-radius:13px;background:#E3263A;color:#fff;font:700 15px/26px Inter,system-ui,sans-serif;text-align:center}#ask b[hidden]{display:none}
#peek{position:fixed;right:20px;bottom:98px;z-index:41;max-width:min(320px,calc(100vw - 40px));padding:14px 18px;border:0;border-radius:16px 16px 4px 16px;background:#fff;color:#0A1430;text-align:left;font:500 16px/1.45 Inter,system-ui,sans-serif;box-shadow:0 20px 60px rgba(2,10,40,.4);cursor:pointer;overflow-wrap:anywhere}#peek[hidden]{display:none}#peek b{display:block;color:#0059E0}
#chat{position:fixed;right:20px;bottom:98px;z-index:44;width:min(400px,calc(100vw - 40px));height:min(610px,calc(100dvh - 120px));display:flex;flex-direction:column;background:#fff;color:#0A1430;border-radius:20px;overflow:hidden;box-shadow:0 30px 100px rgba(2,10,40,.5);font:500 16px/1.5 Inter,system-ui,sans-serif;text-align:left}#chat[hidden]{display:none}#chat *{box-sizing:border-box}
#chat header{display:flex;align-items:center;gap:12px;padding:14px 16px;background:linear-gradient(135deg,#0A2A7E,#0059E0);color:#fff;position:static}#chat header img{height:34px;width:auto}#chat header b{display:block;font:600 17px/1.3 'Space Grotesk',Inter,sans-serif;color:#fff}#chat header span{font-size:13px;color:#DCE8FF}#chat header button{margin-left:auto;width:44px;height:44px;border:0;background:none;color:#fff;font-size:26px;cursor:pointer}
#chat .log{flex:1;overflow-y:auto;padding:16px;display:flex;flex-direction:column;gap:10px;overscroll-behavior:contain;background:#F3F6FC}#chat .m{max-width:86%;padding:11px 15px;border-radius:16px 16px 16px 4px;background:#fff;box-shadow:0 1px 3px rgba(10,30,90,.12);white-space:pre-wrap;overflow-wrap:anywhere}#chat .m small{display:block;font-size:12.5px;font-weight:600;color:#0059E0}#chat .m.visitor{align-self:flex-end;background:#0059E0;color:#fff;border-radius:16px 16px 4px 16px}#chat .m.me{background:#0A2A7E;color:#fff}#chat .m.me small{color:#9CC4FF}#chat .m.note{align-self:center;max-width:94%;background:#DFE9FB;box-shadow:none;border-radius:12px;font-size:14.5px;text-align:center;color:#20304F}#chat .m.bad{background:#FFE3E3;color:#7A1020}
#chat .dots i{display:inline-block;width:8px;height:8px;margin-right:5px;border-radius:50%;background:#7C93BD;animation:lcd 1s infinite}#chat .dots i:nth-child(2){animation-delay:.15s}#chat .dots i:nth-child(3){animation-delay:.3s}@keyframes lcd{50%{transform:translateY(-5px)}}
#chat .bar{display:flex;gap:8px;overflow-x:auto;padding:10px 12px 0;background:#fff}#chat .bar:empty{display:none}#chat .bar button{flex:none;min-height:40px;padding:0 14px;border:1.5px solid #0059E0;border-radius:20px;background:#fff;color:#0059E0;font:600 14.5px Inter,system-ui,sans-serif;cursor:pointer}#chat .bar button.go{background:#0059E0;color:#fff}
#chat form{display:flex;gap:8px;padding:12px;background:#fff;margin:0}#chat form.det{flex-wrap:wrap;padding-bottom:0}#chat form[hidden]{display:none}#chat input{flex:1;min-width:0;height:46px;padding:0 16px;border-radius:23px;border:1.5px solid #8A9ABB;background:#fff;color:#0A1430;font:500 16px Inter,system-ui,sans-serif;margin:0}#chat form.det input{flex:1 1 130px}#chat input:focus-visible,#chat button:focus-visible,#ask:focus-visible{outline:3px solid #22A7FF;outline-offset:2px}#chat form button{height:46px;padding:0 20px;border:0;border-radius:23px;background:#0059E0;color:#fff;font:600 16px Inter,system-ui,sans-serif;cursor:pointer}#chat .fine{margin:0;padding:0 16px 12px;background:#fff;font-size:12.5px;line-height:1.4;color:#4A5876}#chat .fine a{color:#0059E0}
.wa-float{bottom:98px!important;z-index:40!important}.lc-chatting .wa-float{display:none!important}@media(max-width:760px){#ask{width:58px;height:58px;right:14px;bottom:14px}#peek{right:14px;bottom:84px}#chat{left:10px;right:10px;bottom:10px;width:auto;height:min(660px,calc(100dvh - 20px))}.wa-float{bottom:84px!important}}@media(prefers-reduced-motion:reduce){#chat .dots i{animation:none}}`;
  document.head.append(Object.assign(document.createElement("style"), { textContent: css }));
  const el = (t, c, x) => { const e = document.createElement(t); if (c) e.className = c; if (x != null) e.textContent = x; return e; };
  const ask = el("button"); ask.id = "ask"; ask.type = "button"; ask.innerHTML = '<svg width="30" height="30" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 4h16v12H10l-5 4v-4H4z"/><path d="M8.500 10h.01M12 10h.01M15.500 10h.01"/></svg><b hidden></b>';
  const peek = el("button"); peek.id = "peek"; peek.type = "button"; peek.hidden = true;
  const box = el("section"); box.id = "chat"; box.hidden = true; box.setAttribute("aria-label", "Chat with us");
  box.innerHTML = '<header><img src="img/mark-load.png" alt=""><div><b>Chat with us</b><span></span></div><button type="button" aria-label="Close the chat">&times;</button></header><div class="log" aria-live="polite"></div><div class="bar"></div><form class="det" hidden><input name="name" maxlength="120" placeholder="Your name" aria-label="Your name" autocomplete="name"><input name="contact" maxlength="200" placeholder="WhatsApp or email" aria-label="Your WhatsApp number or email" autocomplete="email" required><button type="submit">Save</button></form><form class="say"><input type="text" maxlength="1000" placeholder="Type your message" aria-label="Your message" autocomplete="off" enterkeyhint="send"><button type="submit">Send</button></form><p class="fine">We keep this chat so that we can help you. <a href="terms.html">Terms and privacy</a></p>';
  document.body.append(ask, peek, box);
  const $ = (s) => box.querySelector(s), log = $(".log"), bar = $(".bar"), det = $(".det"), say = $(".say"), inp = $(".say input"), sub = $("header span"), badge = ask.querySelector("b");
  let S = { token: "", read: 0 }; try { S = { ...S, ...JSON.parse(localStorage.getItem(KEY) || "{}") }; } catch (e) {}
  const save = () => { try { localStorage.setItem(KEY, JSON.stringify(S)); } catch (e) {} };
  let last = 0, human = false, contact = false, busy = false, fresh = 0, timer = 0, bell = false, first = true; const seen = new Set(), title = document.title;
  const API = async (what, body) => { const r = await fetch("/api/site.php?do=" + what, { method: "POST", headers: { "Content-Type": "application/json", "X-LC-Request": "1" }, body: JSON.stringify({ token: S.token, after: last, ...body }) }); const j = await r.json().catch(() => ({})); if (!r.ok) throw Object.assign(new Error(j.error || "Your message did not go through. Please try again."), { status: r.status }); return j; };

  /* sound: browsers only allow it after the first tap on the page */
  let ctx, buf; const wake = () => { try { ctx = ctx || new (window.AudioContext || window.webkitAudioContext)(); if (ctx.state !== "running") ctx.resume(); if (!buf) { buf = 1; fetch("assets/snd/reply.mp3").then((r) => r.arrayBuffer()).then((b) => ctx.decodeAudioData(b, (x) => { buf = x; }, () => {})).catch(() => { buf = null; }); } } catch (e) {} };
  ["pointerdown", "keydown"].forEach((e) => document.addEventListener(e, wake, { passive: true }));
  const ring = () => { try { if (buf && buf !== 1 && ctx.state === "running") { const s = ctx.createBufferSource(); s.buffer = buf; s.connect(ctx.destination); s.start(); } } catch (e) {} };

  const down = () => { log.scrollTop = log.scrollHeight; };
  const add = (who, text) => { const d = el("div", "m " + who); if (who === "bot" || who === "me") d.append(el("small", "", who === "me" ? "Lazarus" : "Assistant (AI)")); d.append(text); log.append(d); down(); return d; };
  const take = (r) => {
    if (r.token) { S.token = r.token; save(); } if (r.human != null) human = r.human; if (r.contact != null) contact = r.contact; let got = null;
    (r.messages || []).forEach((m) => { if (seen.has(m.id)) return; seen.add(m.id); last = Math.max(last, m.id); if (m.who === "visitor") { const w = log.querySelector(".wait"); if (w && w.textContent === m.text) { w.classList.remove("wait"); return; } } add(m.who, m.text); if (m.who === "me" && m.id > S.read) got = m; if (m.who === "me" && m.id > S.read) fresh++; });
    if (got) { if (!first) ring(); if (box.hidden) { peek.replaceChildren(el("b", "", "Lazarus"), got.text.length > 120 ? got.text.slice(0, 117) + "..." : got.text); peek.hidden = false; } }
    if (!box.hidden && !document.hidden) { S.read = last; fresh = 0; save(); } show();
  };
  const show = () => {
    root.classList.toggle("lc-chatting", !box.hidden || !peek.hidden); badge.hidden = !fresh; badge.textContent = fresh; ask.setAttribute("aria-label", fresh ? `Open the chat, ${fresh} new` : "Chat with us"); document.title = fresh ? `(${fresh}) Lazarus answered` : title;
    sub.textContent = human ? "You are talking to Lazarus" : "The AI assistant answers first"; const B = [];
    if (!S.token) ["How much is a website?", "Do you design logos?", "How long does it take?"].forEach((q) => B.push([q, () => send(q)]));
    if (!human) B.unshift(["Talk to Lazarus", person, 1]);
    if (human && !PREVIEW && !bell && "PushManager" in window && "serviceWorker" in navigator && window.Notification && Notification.permission !== "denied") B.push(["Notify me when he answers", notify]);
    bar.replaceChildren(...B.map(([t, f, go]) => { const b = el("button", go ? "go" : "", t); b.type = "button"; b.onclick = f; return b; })); det.hidden = !human || contact || PREVIEW;
  };
  const oops = (e) => { add("note bad", e.message || "Something went wrong."); };
  const demo = (q) => /price|cost|much|website/i.test(q) ? "Websites start at R1 500 for one page. What kind of business is it for?" : "On the real website, the assistant or Lazarus answers here.";
  async function send(q) {
    q = q.trim(); if (!q || busy) return; busy = true; add("visitor", q).classList.add("wait"); const d = human ? null : el("div", "m bot"); if (d) { d.innerHTML = '<span class="dots"><i></i><i></i><i></i></span>'; log.append(d); down(); }
    try { if (PREVIEW) { await new Promise((r) => setTimeout(r, 700)); d?.remove(); S.token = "x"; add("bot", demo(q)); show(); } else { const r = await API("chat", { text: q, page: location.pathname }); d?.remove(); take(r); } }
    catch (e) { d?.remove(); const w = log.querySelector(".wait"); if (w) w.remove(); inp.value = q; if (e.status === 404) { S = { token: "", read: 0 }; save(); } oops(e); } busy = false; plan();
  }
  async function person() {
    if (PREVIEW) { human = true; add("note", "On the real website, Lazarus gets a sound on his phone and answers here."); return show(); }
    if (!S.token) return send("I would like to talk to Lazarus, please."); try { take(await API("chat-human")); } catch (e) { oops(e); } plan();
  }
  async function notify() {
    try { if (await Notification.requestPermission() !== "granted") return show(); const reg = await navigator.serviceWorker.register("/sw.js"); await navigator.serviceWorker.ready; const { key } = await API("chat-key"); const k = Uint8Array.from(atob(key.replace(/-/g, "+").replace(/_/g, "/")), (c) => c.charCodeAt(0));
      const s = await reg.pushManager.getSubscription() || await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: k }); await API("chat-push", { sub: s.toJSON() }); bell = true; add("note", "Done. You get a notification when Lazarus answers."); show(); }
    catch (e) { bell = true; show(); add("note", "This browser can't show notifications. Leave your WhatsApp number or email instead."); }
  }
  /* looks for answers: quickly while the chat is open, slowly in the background */
  const poll = async () => { if (!S.token || PREVIEW) return; if (!busy) try { take(await API("chat-poll")); } catch (e) { if (e.status === 404) { S = { token: "", read: 0 }; save(); human = false; show(); return; } } first = false; plan(); };
  const plan = () => { clearTimeout(timer); if (S.token && !PREVIEW) timer = setTimeout(poll, document.hidden ? 30000 : !box.hidden ? 3000 : human ? 8000 : 25000); };
  const open = (on) => { box.hidden = !on; peek.hidden = true; if (on) { if (!log.children.length) add("bot", "Hi! Ask me about websites, design, hosting or prices. If you want a person, tap Talk to Lazarus."); fresh = 0; S.read = last; save(); show(); down(); if (matchMedia("(pointer: fine)").matches) inp.focus(); poll(); } else { ask.focus({ preventScroll: true }); show(); plan(); } };
  ask.onclick = () => open(box.hidden); peek.onclick = () => open(true); $("header button").onclick = () => open(false); box.addEventListener("keydown", (e) => { if (e.key === "Escape") open(false); });
  say.addEventListener("submit", (e) => { e.preventDefault(); const q = inp.value; inp.value = ""; send(q); });
  det.addEventListener("submit", async (e) => { e.preventDefault(); try { take(await API("chat-details", { name: det.elements.name.value, contact: det.elements.contact.value })); } catch (x) { oops(x); } });
  document.addEventListener("visibilitychange", () => { if (!document.hidden) poll(); });
  navigator.serviceWorker?.addEventListener("message", (e) => { if (e.data?.lcOpen === "?chat=open") open(true); });
  window.lcChat = { open: () => open(true), get isOpen() { return !box.hidden; } };
  show(); if (/[?&]chat=open/.test(location.search)) open(true); else poll();
})();
