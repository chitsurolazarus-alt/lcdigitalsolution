/* L.C Digital Solution: homepage features. Plain JavaScript, no libraries. */
{
const $ = (s, r = document) => r.querySelector(s), $$ = (s, r = document) => [...r.querySelectorAll(s)];
const calm = matchMedia('(prefers-reduced-motion: reduce)');
const PX = ['#0066FF', '#0A9BFF', '#22D3EE', '#DCE6F5', '#1450E0'];
const WA = (t) => 'https://wa.me/27760950954?text=' + encodeURIComponent(t);
const open = (d) => { if (!d.open) d.showModal(); };
$$('dialog.sheet').forEach((d) => { d.addEventListener('click', (e) => { if (e.target === d || e.target.closest('[data-x]')) d.close(); }); });

/* ---- talking to our own server ---- */
const API = async (where, body, form) => { let r; try { r = await fetch('api/' + where, body === undefined ? {} : { method: 'POST', credentials: 'same-origin', headers: form ? { 'X-LC-Request': '1' } : { 'X-LC-Request': '1', 'Content-Type': 'application/json' }, body: form ? body : JSON.stringify(body) }); } catch (e) { throw new Error('No connection. Check your internet and try again.'); } let j = {}; try { j = await r.json(); } catch (e) { throw new Error('Something went wrong. Please WhatsApp us on 076 095 0954.'); } if (!r.ok || typeof j.error === 'string') { const e = new Error(j.error || 'Something went wrong. Please try again.'); e.data = j; throw e; } return j; };
const PREVIEW = !!window.LC_PREVIEW, el = (t, c, x) => { const e = document.createElement(t); if (c) e.className = c; if (x != null) e.textContent = x; return e; };
const safe = (u) => /^(https?:\/\/|\/|#|img\/|video\/|[\w-]+\.html)/i.test(u || '') ? u : '';
const isClip = (u) => /\.(mp4|webm)(\?|$)/i.test(u || ''), tube = (u) => (/(?:youtu\.be\/|youtube\.com\/(?:watch\?(?:.*&)?v=|shorts\/|embed\/))([\w-]{11})/.exec(u || '') || [])[1];
const content = PREVIEW ? Promise.resolve(null) : API('site.php?do=content').catch(() => null);

/* ---- phone menu ---- */
$('#burger').onclick = () => open($('#menu'));

/* ---- pixels swap one picture for another on a canvas ---- */
function swap(cv, next, dir = 0) {
  const x = cv.getContext('2d'), W = cv.width, H = cv.height, nx = W > H ? 24 : 12, s = W / nx, ny = Math.ceil(H / s);
  cancelAnimationFrame(cv._r); const old = document.createElement('canvas'); old.width = W; old.height = H; old.getContext('2d').drawImage(cv, 0, 0);
  if (calm.matches) { x.drawImage(next, 0, 0); return; }
  const t0 = performance.now(), rnd = (n) => { const v = Math.sin(n * 91.7) * 43758.5; return v - Math.floor(v); };
  const step = (now) => {
    const q = (now - t0) / 1100; x.drawImage(old, 0, 0); const fly = [];
    for (let j = 0; j < ny; j++) for (let i = 0; i < nx; i++) { const n = rnd(i * 13 + j * 71), o = dir % 2 ? Math.hypot(i / nx - .5, j / ny - .5) * 1.3 : i / nx, a = Math.min(1, Math.max(0, (q - o * .5 - n * .2) / .35)); if (a <= 0) continue; if (a >= 1) x.drawImage(next, i * s, j * s, s, s, i * s, j * s, s, s); else fly.push([i, j, n, a]); }
    for (const [i, j, n, a] of fly) { const r = Math.pow(1 - a, 3), g = n * 6.28, X = i * s + Math.cos(g) * r * W * .3, Y = j * s + Math.sin(g) * r * W * .3; if (a > .6) x.drawImage(next, i * s, j * s, s, s, X, Y, s, s); else { x.globalAlpha = Math.min(1, a * 4); x.fillStyle = PX[Math.floor(n * 5)]; x.fillRect(X, Y, s, s); x.globalAlpha = 1; } }
    if (q < 1.15) cv._r = requestAnimationFrame(step); else x.drawImage(next, 0, 0);
  };
  cv._r = requestAnimationFrame(step);
}

/* ---- the sample website painter ---- */
const KIND = {
  Construction: { h: 'Built strong. Finished on time.', p: 'New homes, renovations and repairs done by people who care.', s: ['New builds', 'Renovations', 'Roofing'], b: 'Get a quote' },
  'Beauty salon': { h: 'Look good. Feel even better.', p: 'Hair, nails and skincare in a place made for you.', s: ['Hair', 'Nails', 'Facials'], b: 'Book now' },
  Transport: { h: 'We get you there. Every time.', p: 'Safe, on-time trips and deliveries across South Africa.', s: ['Shuttles', 'Deliveries', 'Moving'], b: 'Book a trip' },
  Restaurant: { h: 'Good food. Warm welcome.', p: 'Fresh meals made daily. Eat in or take away.', s: ['Breakfast', 'Lunch', 'Dinner'], b: 'See the menu' },
  Cleaning: { h: 'Come home to clean.', p: 'Homes, offices and carpets cleaned by a team you can trust.', s: ['Homes', 'Offices', 'Carpets'], b: 'Book a clean' },
  Church: { h: 'You are welcome here.', p: 'Join us on Sunday and become part of the family.', s: ['Services', 'Youth', 'Outreach'], b: 'Plan a visit' },
  Shop: { h: 'Find it here. Love it at home.', p: 'Shop online or visit us. New stock all the time.', s: ['New in', 'Best sellers', 'Specials'], b: 'Shop now' },
  'Clothing brand': { h: 'Wear what you stand for.', p: 'Made to last and made to be seen.', s: ['T-shirts', 'Hoodies', 'Headwear'], b: 'Shop now' },
  'Law or accounting': { h: 'Clear advice you can trust.', p: 'We explain it simply and stand by your side.', s: ['Advice', 'Documents', 'Support'], b: 'Book a meeting' },
  'School or training': { h: 'Learn today. Lead tomorrow.', p: 'Courses and classes that open doors.', s: ['Courses', 'Teachers', 'Apply'], b: 'Apply now' },
  Health: { h: 'Care that puts you first.', p: 'Friendly professionals, close to home.', s: ['Check-ups', 'Treatment', 'Advice'], b: 'Book a visit' },
  Farming: { h: 'Grown here. Fresh every day.', p: 'From our fields to your table.', s: ['Fresh produce', 'Livestock', 'Bulk orders'], b: 'Order now' },
  Security: { h: 'Sleep well. We are awake.', p: 'Protection for homes, shops and events.', s: ['Guarding', 'Cameras', 'Response'], b: 'Get protected' },
  Guesthouse: { h: 'Rest well. Wake up happy.', p: 'Comfortable rooms and a warm welcome.', s: ['Rooms', 'Breakfast', 'Bookings'], b: 'Book a room' },
  Events: { h: 'Moments people remember.', p: 'Weddings, parties and functions, planned with love.', s: ['Weddings', 'Parties', 'Hire'], b: 'Plan my event' },
  'Gym or sport': { h: 'Stronger every day.', p: 'Train with people who push you forward.', s: ['Classes', 'Coaching', 'Join us'], b: 'Start today' },
  'Repairs and trades': { h: 'Broken? We fix it.', p: 'Fast, neat work at a fair price.', s: ['Repairs', 'Installations', 'Call-outs'], b: 'Call us now' },
  Charity: { h: 'Together we do more.', p: 'Every hand helps. Every gift counts.', s: ['Our work', 'Volunteer', 'Donate'], b: 'Get involved' },
  Technology: { h: 'Smart tools for busy people.', p: 'Software that makes work simple.', s: ['Products', 'Support', 'Pricing'], b: 'Try it' },
  Other: { h: 'Made for you.', p: 'Good work, honest prices and friendly people.', s: ['What we do', 'Our work', 'Contact'], b: 'Talk to us' }
};
const shade = (hex, k) => { const n = parseInt(hex.slice(1), 16), f = (v) => Math.round(k < 0 ? v * (1 + k) : v + (255 - v) * k); return `rgb(${f(n >> 16)},${f(n >> 8 & 255)},${f(n & 255)})`; };
const ART = {
  Construction(x, c, d) { x.fillStyle = d; x.fillRect(60, 190, 130, 210); x.fillStyle = '#fff'; for (let i = 0; i < 3; i++) for (let j = 0; j < 4; j++) { x.globalAlpha = (i + j) % 3 ? .9 : .35; x.fillRect(76 + i * 36, 208 + j * 46, 24, 28); } x.globalAlpha = 1; x.strokeStyle = '#FFB020'; x.lineWidth = 9; x.beginPath(); x.moveTo(275, 400); x.lineTo(275, 60); x.moveTo(120, 82); x.lineTo(380, 82); x.moveTo(275, 30); x.lineTo(140, 80); x.moveTo(275, 30); x.lineTo(370, 80); x.stroke(); x.lineWidth = 4; x.beginPath(); for (let y = 100; y < 400; y += 40) { x.moveTo(262, y); x.lineTo(288, y + 40); } x.moveTo(160, 86); x.lineTo(160, 140); x.stroke(); x.fillStyle = '#FF7A1A'; x.fillRect(130, 140, 60, 26); },
  'Beauty salon'(x, c, d) { x.fillStyle = 'rgba(255,255,255,.28)'; x.beginPath(); x.arc(200, 190, 165, 0, 7); x.fill(); x.fillStyle = '#fff'; x.beginPath(); x.roundRect(150, 150, 100, 200, 22); x.fill(); x.fillStyle = d; x.fillRect(172, 96, 56, 56); x.fillStyle = c; x.fillRect(150, 225, 100, 64); [[90, 300, -.6], [310, 300, .6], [80, 190, -.9], [320, 190, .9]].forEach(([a, b, r]) => { x.save(); x.translate(a, b); x.rotate(r); x.fillStyle = '#FFD1DC'; x.beginPath(); x.ellipse(0, 0, 24, 62, 0, 0, 7); x.fill(); x.restore(); }); },
  Transport(x, c, d) { x.fillStyle = '#FFC93C'; x.beginPath(); x.arc(305, 95, 44, 0, 7); x.fill(); x.fillStyle = d; x.beginPath(); x.moveTo(0, 300); x.lineTo(110, 170); x.lineTo(210, 270); x.lineTo(300, 190); x.lineTo(400, 300); x.fill(); x.fillStyle = '#26324A'; x.fillRect(0, 316, 400, 84); x.fillStyle = '#fff'; for (let i = 0; i < 5; i++) x.fillRect(10 + i * 84, 354, 46, 7); x.beginPath(); x.roundRect(50, 190, 200, 128, 8); x.fill(); x.fillStyle = '#FF7A1A'; x.beginPath(); x.roundRect(256, 228, 92, 90, 12); x.fill(); x.fillStyle = '#CFEAFF'; x.fillRect(300, 242, 38, 34); x.fillStyle = c; x.fillRect(50, 240, 200, 26); [105, 210, 305].forEach((a) => { x.fillStyle = '#0B1020'; x.beginPath(); x.arc(a, 322, 25, 0, 7); x.fill(); x.fillStyle = '#C3CDDB'; x.beginPath(); x.arc(a, 322, 10, 0, 7); x.fill(); }); },
  Restaurant(x, c, d) { x.fillStyle = '#fff'; x.beginPath(); x.arc(200, 215, 140, 0, 7); x.fill(); x.fillStyle = '#EDF1F7'; x.beginPath(); x.arc(200, 215, 104, 0, 7); x.fill(); x.fillStyle = '#E4572E'; x.beginPath(); x.arc(172, 222, 48, 0, 7); x.fill(); x.fillStyle = '#4CAF50'; [[235, 180], [256, 206], [222, 160]].forEach(([a, b]) => { x.beginPath(); x.ellipse(a, b, 28, 15, .7, 0, 7); x.fill(); }); x.fillStyle = '#FFC93C'; x.beginPath(); x.arc(238, 256, 32, 0, 7); x.fill(); x.fillStyle = '#fff'; x.beginPath(); x.roundRect(22, 90, 12, 250, 6); x.fill(); [10, 22, 34].forEach((a) => x.fillRect(a, 80, 7, 62)); x.beginPath(); x.roundRect(364, 80, 18, 260, 9); x.fill(); },
  Cleaning(x, c, d) { x.fillStyle = '#CFEAFF'; x.fillRect(50, 60, 210, 250); x.strokeStyle = '#fff'; x.lineWidth = 14; x.strokeRect(50, 60, 210, 250); x.beginPath(); x.moveTo(155, 60); x.lineTo(155, 310); x.moveTo(50, 185); x.lineTo(260, 185); x.stroke(); x.fillStyle = d; x.beginPath(); x.roundRect(270, 220, 90, 150, 18); x.fill(); x.fillStyle = '#fff'; x.fillRect(270, 268, 90, 50); x.fillStyle = '#FFC93C'; x.fillRect(296, 176, 38, 44); x.fillRect(246, 160, 92, 26); x.fillStyle = '#fff'; [[110, 120, 26], [212, 250, 20], [205, 108, 14], [330, 90, 22]].forEach(([a, b, r]) => { x.beginPath(); for (let i = 0; i < 8; i++) { const k = i % 2 ? r * .3 : r, g = i * Math.PI / 4; x.lineTo(a + Math.cos(g) * k, b + Math.sin(g) * k); } x.fill(); }); },
  Church(x, c, d) { x.fillStyle = 'rgba(255,255,255,.2)'; for (let i = 0; i < 12; i++) { x.beginPath(); x.moveTo(200, 150); x.lineTo(200 + Math.cos(i * .5236) * 330, 150 + Math.sin(i * .5236) * 330); x.lineTo(200 + Math.cos(i * .5236 + .2) * 330, 150 + Math.sin(i * .5236 + .2) * 330); x.fill(); } x.fillStyle = '#fff'; x.beginPath(); x.moveTo(70, 400); x.lineTo(70, 260); x.lineTo(200, 160); x.lineTo(330, 260); x.lineTo(330, 400); x.fill(); x.beginPath(); x.moveTo(150, 215); x.lineTo(150, 130); x.lineTo(200, 80); x.lineTo(250, 130); x.lineTo(250, 215); x.fill(); x.fillStyle = d; x.beginPath(); x.moveTo(166, 400); x.lineTo(166, 320); x.arc(200, 320, 34, Math.PI, 0); x.lineTo(234, 400); x.fill(); x.fillStyle = '#FFC93C'; x.fillRect(195, 22, 10, 58); x.fillRect(180, 36, 40, 10); x.beginPath(); x.arc(200, 172, 18, 0, 7); x.fill(); },
  Shop(x, c, d) { [[70, 170, 130, 230, '#fff'], [215, 220, 115, 180, '#FFC93C']].forEach(([a, b, w, h, f]) => { x.strokeStyle = d; x.lineWidth = 9; x.beginPath(); x.arc(a + w / 2, b + 6, w * .24, Math.PI, 0); x.stroke(); x.fillStyle = f; x.fillRect(a, b, w, h); }); x.fillStyle = c; x.beginPath(); x.arc(135, 285, 34, 0, 7); x.fill(); x.fillStyle = d; x.fillRect(248, 300, 48, 48); },
  'Clothing brand'(x, c, d) { x.fillStyle = '#fff'; x.beginPath(); x.moveTo(140, 90); x.quadraticCurveTo(200, 135, 260, 90); x.lineTo(365, 145); x.lineTo(330, 225); x.lineTo(282, 202); x.lineTo(282, 385); x.lineTo(118, 385); x.lineTo(118, 202); x.lineTo(70, 225); x.lineTo(35, 145); x.fill(); x.fillStyle = d; x.fillRect(160, 200, 80, 14); x.fillStyle = '#FF7A1A'; x.fillRect(160, 226, 80, 50); },
  'Law or accounting'(x, c, d) { x.fillStyle = '#fff'; x.fillRect(192, 80, 16, 270); x.fillRect(120, 346, 160, 22); x.fillRect(72, 108, 256, 12); x.beginPath(); x.arc(200, 78, 20, 0, 7); x.fill(); [[90, 0], [310, 0]].forEach(([a]) => { x.strokeStyle = '#fff'; x.lineWidth = 4; x.beginPath(); x.moveTo(a, 114); x.lineTo(a - 48, 232); x.lineTo(a + 48, 232); x.closePath(); x.stroke(); x.fillStyle = '#FFC93C'; x.beginPath(); x.arc(a, 232, 52, 0, Math.PI); x.fill(); }); },
  'School or training'(x, c, d) { x.fillStyle = '#fff'; x.beginPath(); x.moveTo(200, 250); x.quadraticCurveTo(110, 200, 40, 235); x.lineTo(40, 365); x.quadraticCurveTo(110, 330, 200, 380); x.quadraticCurveTo(290, 330, 360, 365); x.lineTo(360, 235); x.quadraticCurveTo(290, 200, 200, 250); x.fill(); x.strokeStyle = d; x.lineWidth = 5; x.beginPath(); x.moveTo(200, 250); x.lineTo(200, 380); x.stroke(); x.fillStyle = d; x.beginPath(); x.moveTo(200, 50); x.lineTo(330, 108); x.lineTo(200, 166); x.lineTo(70, 108); x.fill(); x.fillRect(130, 134, 140, 48); x.strokeStyle = '#FFC93C'; x.lineWidth = 7; x.beginPath(); x.moveTo(316, 112); x.lineTo(316, 180); x.stroke(); x.fillStyle = '#FFC93C'; x.fillRect(305, 176, 22, 26); },
  Health(x, c, d) { x.fillStyle = '#fff'; x.beginPath(); x.moveTo(200, 365); x.bezierCurveTo(20, 250, 40, 90, 130, 90); x.bezierCurveTo(170, 90, 195, 120, 200, 145); x.bezierCurveTo(205, 120, 230, 90, 270, 90); x.bezierCurveTo(360, 90, 380, 250, 200, 365); x.fill(); x.fillStyle = c; x.fillRect(178, 160, 44, 124); x.fillRect(138, 200, 124, 44); },
  Farming(x, c, d) { x.fillStyle = '#FFC93C'; x.beginPath(); x.arc(290, 110, 52, 0, 7); x.fill(); x.fillStyle = d; x.beginPath(); x.ellipse(200, 420, 320, 200, 0, 0, 7); x.fill(); x.strokeStyle = 'rgba(255,255,255,.4)'; x.lineWidth = 8; for (let i = -4; i <= 4; i++) { x.beginPath(); x.moveTo(200 + i * 22, 236); x.lineTo(200 + i * 95, 420); x.stroke(); } for (let i = 0; i < 3; i++) { const a = 90 + i * 100, b = 330 - (i % 2) * 34; x.strokeStyle = '#fff'; x.lineWidth = 8; x.beginPath(); x.moveTo(a, b); x.lineTo(a, b - 110); x.stroke(); x.fillStyle = '#8BE28B'; [[-24, -40, -.7], [24, -62, .7], [0, -112, 0]].forEach(([e, f, g]) => { x.beginPath(); x.ellipse(a + e, b + f, g ? 28 : 14, g ? 13 : 28, g, 0, 7); x.fill(); }); } },
  Security(x, c, d) { x.fillStyle = '#fff'; x.beginPath(); x.moveTo(200, 50); x.lineTo(335, 100); x.lineTo(335, 210); x.quadraticCurveTo(325, 325, 200, 380); x.quadraticCurveTo(75, 325, 65, 210); x.lineTo(65, 100); x.fill(); x.fillStyle = d; x.fillRect(142, 200, 116, 92); x.strokeStyle = d; x.lineWidth = 16; x.beginPath(); x.arc(200, 200, 38, Math.PI, 0); x.stroke(); x.fillStyle = '#FFC93C'; x.beginPath(); x.arc(200, 238, 13, 0, 7); x.fill(); x.fillRect(194, 238, 12, 32); },
  Guesthouse(x, c, d) { x.fillStyle = '#FFF3C4'; x.beginPath(); x.arc(300, 95, 44, 0, 7); x.fill(); x.fillStyle = c; x.beginPath(); x.arc(320, 82, 38, 0, 7); x.fill(); x.fillStyle = '#fff'; [[90, 80], [150, 130], [220, 70]].forEach(([a, b]) => x.fillRect(a, b, 9, 9)); x.fillStyle = d; x.beginPath(); x.roundRect(45, 180, 310, 120, 16); x.fill(); x.fillStyle = '#fff'; x.beginPath(); x.roundRect(68, 222, 118, 62, 14); x.roundRect(214, 222, 118, 62, 14); x.fill(); x.fillStyle = '#FFC93C'; x.fillRect(45, 272, 310, 74); x.fillStyle = d; x.fillRect(45, 340, 18, 46); x.fillRect(337, 340, 18, 46); },
  Events(x, c, d) { [[120, 150, '#FFC93C'], [205, 110, '#fff'], [290, 160, '#FF6B9D']].forEach(([a, b, f]) => { x.strokeStyle = 'rgba(255,255,255,.7)'; x.lineWidth = 4; x.beginPath(); x.moveTo(a, b + 66); x.quadraticCurveTo(a + 14, 300, 200, 390); x.stroke(); x.fillStyle = f; x.beginPath(); x.ellipse(a, b, 50, 64, 0, 0, 7); x.fill(); }); [[50, 80], [350, 70], [60, 270], [345, 290], [150, 320], [260, 330]].forEach(([a, b], i) => { x.fillStyle = ['#22D3EE', '#fff', '#FFC93C'][i % 3]; x.save(); x.translate(a, b); x.rotate(i); x.fillRect(-9, -9, 18, 18); x.restore(); }); },
  'Gym or sport'(x, c, d) { x.save(); x.translate(200, 215); x.rotate(-.35); x.fillStyle = '#C3CDDB'; x.fillRect(-150, -11, 300, 22); [[-150, 130, d], [-112, 176, '#fff'], [112, 176, '#fff'], [150, 130, d]].forEach(([a, h, f]) => { x.fillStyle = f; x.beginPath(); x.roundRect(a - 18, -h / 2, 36, h, 9); x.fill(); }); x.restore(); },
  'Repairs and trades'(x, c, d) { x.save(); x.translate(165, 215); x.fillStyle = '#fff'; for (let i = 0; i < 8; i++) { x.rotate(Math.PI / 4); x.fillRect(-22, -128, 44, 44); } x.beginPath(); x.arc(0, 0, 98, 0, 7); x.fill(); x.fillStyle = c; x.beginPath(); x.arc(0, 0, 42, 0, 7); x.fill(); x.restore(); x.save(); x.translate(285, 215); x.rotate(.45); x.fillStyle = '#FFC93C'; x.beginPath(); x.roundRect(-17, -70, 34, 230, 14); x.fill(); x.beginPath(); x.arc(0, -92, 46, 0, 7); x.fill(); x.fillStyle = c; x.fillRect(-15, -146, 30, 56); x.restore(); },
  Charity(x, c, d) { x.fillStyle = '#FF6B6B'; x.beginPath(); x.moveTo(200, 225); x.bezierCurveTo(95, 155, 110, 65, 162, 65); x.bezierCurveTo(185, 65, 198, 82, 200, 96); x.bezierCurveTo(202, 82, 215, 65, 238, 65); x.bezierCurveTo(290, 65, 305, 155, 200, 225); x.fill(); x.lineCap = 'round'; [['#8D5B3E', -1], ['#F1C9A5', 1]].forEach(([f, k]) => { x.strokeStyle = f; x.lineWidth = 46; x.beginPath(); x.moveTo(200 + k * 150, 385); x.quadraticCurveTo(200 + k * 135, 285, 200 + k * 48, 278); x.stroke(); }); x.lineCap = 'butt'; },
  Technology(x, c, d) { x.fillStyle = '#0B1020'; x.beginPath(); x.roundRect(65, 100, 270, 185, 14); x.fill(); x.fillStyle = '#fff'; x.fillRect(80, 115, 240, 155); x.fillStyle = '#C3CDDB'; x.beginPath(); x.moveTo(40, 285); x.lineTo(360, 285); x.lineTo(385, 325); x.lineTo(15, 325); x.fill(); x.fillStyle = c; [40, 66, 52, 92, 116].forEach((h, i) => x.fillRect(100 + i * 42, 252 - h, 26, h)); x.fillStyle = '#FFC93C'; x.fillRect(100, 128, 86, 10); },
  Other(x, c, d) { x.fillStyle = '#fff'; x.fillRect(65, 180, 270, 220); x.fillStyle = d; x.fillRect(90, 250, 90, 150); x.fillStyle = '#CFEAFF'; x.fillRect(205, 250, 105, 84); for (let i = 0; i < 6; i++) { x.fillStyle = i % 2 ? '#fff' : '#FF7A1A'; x.beginPath(); x.moveTo(50 + i * 50, 110); x.lineTo(100 + i * 50, 110); x.lineTo(100 + i * 50, 200); x.arc(75 + i * 50, 200, 25, 0, Math.PI); x.fill(); } x.fillStyle = d; x.fillRect(50, 92, 300, 22); }
};
const GUESS = [[/plumb|electric|handyman|weld|paint|mechan|repair|tyre|panel|tool|fix|locksmith|aircon|solar/, 'Repairs and trades'], [/build|construct|roof|pav|archi|brick|tile/, 'Construction'], [/salon|hair|nail|barber|beauty|spa|makeup|skin|lash/, 'Beauty salon'], [/taxi|truck|courier|shuttle|deliver|logist|mov|travel|driv/, 'Transport'], [/food|cater|baker|cake|cook|kitchen|coffee|cafe|kota|grill|butcher|restaur|pizza/, 'Restaurant'], [/clean|laundry|wash|pest/, 'Cleaning'], [/church|minist|gospel|faith|mosque|temple/, 'Church'], [/cloth|apparel|fashion|tailor|sneaker|shoe|jewel|wear/, 'Clothing brand'], [/law(?!n)|attorney|account|tax|consult|insur|financ|estate|property/, 'Law or accounting'], [/school|train|tutor|teach|lesson|creche|college|coach/, 'School or training'], [/doctor|dent|clinic|health|nurs|physio|pharm|optic|vet|therap/, 'Health'], [/farm|lawn|garden|landscap|plant|nursery|chicken|cattle|egg/, 'Farming'], [/secur|guard|alarm|cctv/, 'Security'], [/guest|hotel|lodge|bnb|b&b|accommod/, 'Guesthouse'], [/event|wedding|dj|music|decor|party|photo|video|band|art/, 'Events'], [/gym|fit|sport|soccer|run|yoga|dance/, 'Gym or sport'], [/charit|npo|ngo|foundation|orphan/, 'Charity'], [/tech|software|app|computer|phone|cell|internet|it\b/, 'Technology'], [/shop|store|spaza|sell|retail|market|flower|gift/, 'Shop']];
function lines(x, s, w) { const o = []; let l = ''; for (const k of s.split(' ')) { if (l && x.measureText(l + ' ' + k).width > w) { o.push(l); l = k; } else l = l ? l + ' ' + k : k; } o.push(l); return o; }
function paint({ name, kind, color, w, h, phone }) {
  const c = document.createElement('canvas'); c.width = w; c.height = h; const x = c.getContext('2d'), K = KIND[kind], d = shade(color, -.45), li = shade(color, .9), G = "'Space Grotesk',sans-serif", I = 'Inter,sans-serif', id = Math.max(0, Object.keys(KIND).indexOf(kind)), u = phone ? w / 390 : w / 1200, m = (phone ? 22 : 56) * u;
  const fit = (s, max, z, wt = 600) => { x.font = `${wt} ${z}px ${G}`; while (x.measureText(s).width > max && z > 10) x.font = `${wt} ${--z}px ${G}`; };
  const dark = !phone && id % 3 === 2; x.fillStyle = dark ? d : id % 3 === 1 ? li : '#fff'; x.fillRect(0, 0, w, h);
  const ink = dark ? '#fff' : '#121A2E', soft = dark ? 'rgba(255,255,255,.82)' : '#4A556B';
  const art = (X, Y, S) => { x.save(); x.beginPath(); x.rect(X, Y, S[0], S[1]); x.clip(); x.fillStyle = color; x.fillRect(X, Y, S[0], S[1]); const k = Math.min(S[0], S[1]) / 400; x.translate(X + (S[0] - 400 * k) / 2, Y + S[1] - 400 * k); x.scale(k, k); ART[kind](x, color, d); x.restore(); };
  const logo = (Y, z) => { x.fillStyle = dark ? '#fff' : color; x.fillRect(m, Y - z * .8, z, z); x.fillStyle = dark ? d : '#fff'; x.textAlign = 'center'; x.font = `600 ${z * .7}px ${G}`; x.fillText((name.trim()[0] || 'Y').toUpperCase(), m + z / 2, Y - z * .8 + z * .75); x.textAlign = 'left'; x.fillStyle = ink; fit(name, phone ? w * .62 : w * .36, z * .72); x.fillText(name, m + z * 1.35, Y - z * .04); };
  if (phone) {
    logo(48 * u, 32 * u); x.fillStyle = ink; [0, 1, 2].forEach((i) => x.fillRect(w - m - 24 * u, (28 + i * 8) * u, 24 * u, 3 * u)); art(0, 76 * u, [w, 280 * u]);
    x.fillStyle = ink; x.font = `600 ${37 * u}px ${G}`; let y = 410 * u; lines(x, K.h, w - m * 2).forEach((l) => { x.fillText(l, m, y); y += 42 * u; }); x.fillStyle = soft; x.font = `400 ${18 * u}px ${I}`; y += 2 * u; lines(x, K.p, w - m * 2).forEach((l) => { x.fillText(l, m, y); y += 27 * u; });
    x.fillStyle = color; x.beginPath(); x.roundRect(m, y, w - m * 2, 54 * u, 27 * u); x.fill(); x.fillStyle = '#fff'; x.textAlign = 'center'; x.font = `600 ${19 * u}px ${I}`; x.fillText(K.b, w / 2, y + 34 * u); x.textAlign = 'left'; y += 80 * u;
    K.s.forEach((s, i) => { const Y = y + i * 74 * u; x.fillStyle = li; x.beginPath(); x.roundRect(m, Y, w - m * 2, 62 * u, 12 * u); x.fill(); x.fillStyle = [color, d, '#FFB020'][i]; x.fillRect(m + 14 * u, Y + 16 * u, 30 * u, 30 * u); x.fillStyle = '#121A2E'; x.font = `600 ${20 * u}px ${G}`; x.fillText(s, m + 60 * u, Y + 39 * u); });
    return c;
  }
  const hh = h * .74;
  if (id % 3 === 0) art(w * .54, 0, [w * .46, hh]); else if (id % 3 === 1) { x.save(); x.beginPath(); x.roundRect(w * .55, 104 * u, w * .4, hh - 118 * u, 30 * u); x.clip(); art(w * .55, 104 * u, [w * .4, hh - 118 * u]); x.restore(); } else { x.save(); x.beginPath(); x.moveTo(w * .6, 0); x.lineTo(w, 0); x.lineTo(w, hh); x.lineTo(w * .5, hh); x.clip(); art(w * .5, 0, [w * .5, hh]); x.restore(); }
  logo(64 * u, 44 * u); x.font = `500 ${17 * u}px ${I}`; x.textAlign = 'right'; x.fillStyle = id % 3 === 1 ? ink : '#fff'; x.fillText('Home     Services     About     Contact', w - m, 60 * u); x.textAlign = 'left';
  x.fillStyle = ink; x.font = `600 ${64 * u}px ${G}`; let y = 208 * u; lines(x, K.h, w * .44).forEach((l) => { x.fillText(l, m, y); y += 68 * u; }); x.fillStyle = soft; x.font = `400 ${22 * u}px ${I}`; lines(x, K.p, w * .4).forEach((l) => { x.fillText(l, m, y); y += 33 * u; });
  y += 10 * u; x.font = `600 ${20 * u}px ${I}`; const bw = x.measureText(K.b).width + 60 * u; x.fillStyle = dark ? '#fff' : color; x.beginPath(); x.roundRect(m, y, bw, 58 * u, 29 * u); x.fill(); x.fillStyle = dark ? d : '#fff'; x.fillText(K.b, m + 30 * u, y + 36 * u);
  x.fillStyle = '#fff'; x.fillRect(0, hh, w, h - hh); const cw = (w - m * 2 - 40 * u) / 3; K.s.forEach((s, i) => { const X = m + i * (cw + 20 * u), Y = hh + 30 * u; x.fillStyle = li; x.beginPath(); x.roundRect(X, Y, cw, h - hh - 58 * u, 14 * u); x.fill(); x.fillStyle = [color, d, '#FFB020'][i]; x.fillRect(X + 24 * u, Y + 26 * u, 42 * u, 42 * u); x.fillStyle = '#121A2E'; x.font = `600 ${25 * u}px ${G}`; x.fillText(s, X + 84 * u, Y + 56 * u); });
  return c;
}

/* ---- see your website now ---- */
{
  const f = $('#maker'), desk = $('#mdesk'), mob = $('#mmob'), st = { name: '', kind: 'Construction', own: '', color: '#0066FF' }; let n = 0, wait;
  const COL = [['#0066FF', 'Blue'], ['#D7263D', 'Red'], ['#0B8A5B', 'Green'], ['#E8660C', 'Orange'], ['#7A3CE0', 'Purple'], ['#D63384', 'Pink']];
  $('#mkinds').innerHTML = Object.keys(KIND).filter((k) => k !== 'Other').map((k) => `<button type="button" class="chip" data-k="${k}">${k}</button>`).join(''); $('#mcols').innerHTML = COL.map(([c, l]) => `<button type="button" class="sw" data-c="${c}" aria-label="${l}" style="background:${c}"></button>`).join('');
  const show = (fast) => { const o = { ...st, name: st.name.trim() || 'Your Business' }; const a = paint({ ...o, w: desk.width, h: desk.height }), b = paint({ ...o, w: mob.width, h: mob.height, phone: true }); if (fast) { desk.getContext('2d').drawImage(a, 0, 0); mob.getContext('2d').drawImage(b, 0, 0); } else { swap(desk, a, n); swap(mob, b, n++); }
    $$('#mkinds .chip').forEach((e) => e.setAttribute('aria-pressed', !st.own.trim() && e.dataset.k === st.kind)); $$('#mcols .sw').forEach((e) => e.setAttribute('aria-pressed', e.dataset.c === st.color)); $('#mwa').href = WA(`Hi L.C Digital Solution, I tried "See your website now". My business is ${o.name} (${st.own.trim() || st.kind}). I would like a website like that in ${COL.find((c) => c[0] === st.color)[1].toLowerCase()}.`); desk.setAttribute('aria-label', `Sample ${st.kind.toLowerCase()} website for ${o.name}`); };
  f.addEventListener('submit', (e) => { e.preventDefault(); show(); }); $('#mname').addEventListener('input', (e) => { st.name = e.target.value; clearTimeout(wait); wait = setTimeout(show, 450); });
  $('#mkinds').onclick = (e) => { const b = e.target.closest('[data-k]'); if (b) { st.kind = b.dataset.k; st.own = $('#mother').value = ''; show(); } };
  $('#mother').addEventListener('input', (e) => { st.own = e.target.value; const q = st.own.toLowerCase(), g = GUESS.find((v) => v[0].test(q)); if (q.trim().length < 2) { if (st.kind === 'Other') st.kind = 'Construction'; } else st.kind = g ? g[1] : 'Other'; clearTimeout(wait); wait = setTimeout(show, 550); }); $('#mcols').onclick = (e) => { const b = e.target.closest('[data-c]'); if (b) { st.color = b.dataset.c; show(); } };
  st.name = $('#mname').value; show(true); if (document.fonts) document.fonts.load("600 40px 'Space Grotesk'").then(() => show(true)).catch(() => {});
}

/* ---- before and after ---- */
{
  const box = $('#ba'), a = $('#baold'), b = $('#banew'), tabs = $$('#batabs .chip'), m = matchMedia('(max-width: 760px)'); let on = tabs[0];
  const pick = (t) => { on = t; const f = (v) => `img/ba/${t.dataset.b}-${v}${m.matches ? '-m' : ''}.jpg`; a.src = f('old'); b.src = f('new'); a.alt = t.textContent + ' before'; b.alt = t.textContent + ' after'; $('#batext').textContent = t.dataset.d; tabs.forEach((k) => k.setAttribute('aria-pressed', k === t)); };
  tabs.forEach((t) => { t.onclick = () => pick(t); }); m.addEventListener('change', () => pick(on)); pick(on);
  const r = $('input', box), set = () => box.style.setProperty('--p', r.value + '%'); r.addEventListener('input', set); set();
  new IntersectionObserver(([e], o) => { if (!e.isIntersecting) return; o.disconnect(); if (calm.matches) return; const t0 = performance.now(), go = (t) => { const q = (t - t0) / 2200; if (q > 1 || box.matches(':active')) return; r.value = 50 + Math.sin(q * Math.PI * 2) * 34 * (1 - q * .3); set(); requestAnimationFrame(go); }; requestAnimationFrame(go); }, { threshold: .55 }).observe(box);
}

/* ---- project stories ---- */
{
  const S = {
    'Interkombo Logistics': ['interkombo', 'ik-phone', 'Removals and freight across South Africa and into 8 neighbouring countries.', ['Instant moving estimate, worked out by distance', 'Live shipment tracking with a tracking number', 'Discount codes that work inside the quote', 'Its own admin dashboard'], 'https://www.interkombologistics.co.za/'],
    'DN Fleet Repairs & Maintenance': ['dnfleet', 'dn-phone', 'A workshop for earthmoving machines, trucks and mining machinery.', ['Breakdown button that calls straight away', 'Quote request button', 'Gallery of real workshop jobs'], 'https://dnfleetrepairsandmaintenance.co.za/'],
    'Christ or Nothing': ['christ', '', 'A faith-driven clothing brand.', ['Online clothing collection', 'Orders come in on WhatsApp'], '', ['Lazarus was professional, creative, and really took the time to understand what I wanted for my business.', 'Shalom Divine']],
    'Bono BeautySkin': ['bono', '', 'A skincare shop with its own look and feel.', ['Product pages', 'Shopping bag'], ''],
    'Morris Green Landscaping': ['morris', 'mg-phone', 'Landscaping, irrigation, paving and pools.', ['Before and after photos for every service', 'Free quote form that opens WhatsApp', 'Project gallery'], 'https://www.morrisgreenlandscaping.co.za/']
  };
  $$('#work .card').forEach((card) => { const name = $('h3', card).textContent, s = S[name]; if (!s) return; const b = document.createElement('button'); b.type = 'button'; b.className = 'seeit'; b.textContent = 'See the story'; b.setAttribute('aria-label', 'See the story of ' + name); $('p', card).after(b); card.style.cursor = 'pointer';
    card.onclick = () => { $('#storybox').innerHTML = `<div class="story"><div class="shots"><img class="a" src="img/${s[0]}.jpg" alt="Computer version">${s[1] ? `<img class="b" src="img/${s[1]}.jpg" alt="Phone version">` : ''}</div><div class="txt"><h3></h3><p style="margin:0;color:var(--lo)">${s[2]}</p><ul>${s[3].map((l) => `<li>${l}</li>`).join('')}</ul>${s[5] ? `<blockquote>“${s[5][0]}”<br><b style="font-size:16px">${s[5][1]}</b></blockquote>` : ''}<div class="row"><a class="pill" href="${WA('Hi L.C Digital Solution, I saw ' + name + ' on your website and I would like something like that.')}">Get one like this</a>${s[4] ? `<a class="pill line" href="${s[4]}">Visit website</a>` : ''}</div></div></div>`; $('#storybox h3').textContent = name; open($('#story')); }; });
}

/* ---- videos: added and changed in the dashboard ---- */
{
  const d = $('#theatre'), v = $('video', d), stage = $('.stagev', d);
  const wire = (b) => { const p = $('video', b); if (p) { b.addEventListener('pointerenter', (e) => { if (e.pointerType === 'mouse' && !calm.matches) { p.currentTime = 1.8; p.play().catch(() => {}); } }); b.addEventListener('pointerleave', () => { p.pause(); p.load(); }); }
    b.onclick = () => { const y = tube(b.dataset.v); $('iframe', stage)?.remove(); $('.shut', d).innerHTML = calm.matches ? '' : Array.from({ length: 144 }, (_, i) => `<i style="background:${Math.random() > .5 ? PX[Math.floor(Math.random() * 5)] : '#0A2A7E'};animation-delay:${(i % 16 * .02 + Math.random() * .3).toFixed(2)}s;animation-fill-mode:both"></i>`).join(''); v.hidden = !!y;
      if (y) { const f = el('iframe'); f.src = 'https://www.youtube-nocookie.com/embed/' + y + '?autoplay=1&rel=0'; f.allow = 'autoplay; fullscreen; encrypted-media'; f.title = b.getAttribute('aria-label'); stage.prepend(f); } else { p?.pause(); v.src = b.dataset.v; v.poster = b.dataset.p || ''; }
      open(d); if (!y) v.play().catch(() => {}); }; };
  $$('.vid').forEach(wire); d.addEventListener('close', () => { $('iframe', stage)?.remove(); v.pause(); v.removeAttribute('src'); v.load(); });
  content.then((c) => { if (!c) return; if (!c.videos.length) { $('#videos').hidden = true; return; } const first = $('.vid'), list = $('#vidlist');
    const made = c.videos.filter((x) => safe(x.video_url)).map((x) => { const b = first.cloneNode(true), p = $('video', b), y = tube(x.video_url), poster = safe(x.poster_url) || (y ? `https://i.ytimg.com/vi/${y}/hqdefault.jpg` : ''); b.dataset.v = x.video_url; b.dataset.p = poster; b.setAttribute('aria-label', 'Play video: ' + x.title); $('b', b).textContent = x.title; $('small', b).textContent = x.description || '';
      if (y) { const im = el('img'); im.src = poster; im.alt = ''; im.style.cssText = 'width:100%;height:100%;object-fit:cover;display:block'; p.replaceWith(im); } else { p.src = x.video_url; if (poster) p.poster = poster; else { p.removeAttribute('poster'); p.preload = 'metadata'; } } wire(b); return b; }); list.replaceChildren(...made); });
}
/* ---- apps: added and changed in the dashboard ---- */
content.then((c) => { if (!c) return; if (!c.apps.length) { $('#apps').hidden = true; return; }
  $('#applist').replaceChildren(...c.apps.map((a) => { const k = el('article', 'app'); if (/^#[0-9a-f]{6}$/i.test(a.colour || '')) k.style.setProperty('--c', a.colour); const ph = el('div', 'phone'), im = el('img'); im.src = safe(a.image_url) || 'img/mark.png'; im.alt = a.name + ' on a phone'; im.loading = 'lazy'; if (!safe(a.image_url)) im.style.objectFit = 'contain'; ph.append(im);
    const t = el('div', 'apt'), ul = el('ul'), r = el('div', 'row'); (a.features || []).slice(0, 5).forEach((f) => ul.append(el('li', '', f))); t.append(el('h3', '', a.name), el('p', '', a.tagline || a.description || ''), ul);
    if (a.status === 'soon') r.append(el('span', 'soon', 'Coming soon')); else [[a.web_url, 'Open the app'], [a.android_url, 'Google Play'], [a.ios_url, 'App Store']].forEach(([u, l]) => { if (!/^https?:/i.test(u || '')) return; const b = el('a', 'pill white', l); b.href = u; b.target = '_blank'; b.rel = 'noopener'; r.append(b); });
    t.append(r); k.append(ph, t); return k; })); });
/* ---- reviews: the ones you approve in the dashboard ---- */
{
  const box = $('#revs'), prev = $('#rvp'), next = $('#rvx'), num = $('#rvn'), smooth = matchMedia('(prefers-reduced-motion:reduce)').matches ? 'auto' : 'smooth';
  const cards = () => [...box.children], step = () => { const [a, b] = cards(); return b ? b.offsetLeft - a.offsetLeft : box.clientWidth; };
  const mark = () => { const n = box.children.length, end = box.scrollLeft + box.clientWidth >= box.scrollWidth - 4, i = Math.min(n, Math.round(box.scrollLeft / step()) + 1); num.textContent = `${end ? n : i} of ${n}`; prev.disabled = box.scrollLeft < 4; next.disabled = end; };
  const more = () => cards().forEach((f) => { const q = $('blockquote', f); if ($('.rvm', f) || q.scrollHeight <= q.clientHeight + 4) return; const b = el('button', 'rvm', 'Read more'); b.type = 'button'; b.setAttribute('aria-expanded', 'false'); b.onclick = () => { const o = f.classList.toggle('open'); b.textContent = o ? 'Show less' : 'Read more'; b.setAttribute('aria-expanded', o); }; q.after(b); });
  const card = (r) => { const f = el('figure', 'rv'), s = el('div', 'rvs', '\u2605'.repeat(Math.max(1, Math.min(5, Math.round(+r.rating) || 5)))), cap = el('figcaption'), who = el('span'), pic = el('i', '', (r.name || '?').trim().charAt(0).toUpperCase());
    s.setAttribute('role', 'img'); s.setAttribute('aria-label', s.textContent.length + ' out of 5 stars'); pic.setAttribute('aria-hidden', 'true');
    if (safe(r.photo_url)) { const im = el('img'); im.alt = ''; im.loading = 'lazy'; im.onerror = () => im.remove(); im.src = safe(r.photo_url); pic.append(im); }
    who.append(el('strong', '', r.name)); if (r.company) who.append(el('small', '', r.company)); cap.append(pic, who);
    f.append(s, el('blockquote', '', String(r.review_text || '').replace(/^[\s\u2B50\uFE0F"\u201C]+|[\s"\u201D]+$/g, '')), cap); return f; };
  prev.onclick = () => box.scrollBy({ left: -step(), behavior: smooth }); next.onclick = () => box.scrollBy({ left: step(), behavior: smooth });
  box.addEventListener('scroll', () => requestAnimationFrame(mark), { passive: true }); addEventListener('resize', () => { more(); mark(); });
  const ready = () => { more(); mark(); }; ready(); document.fonts?.ready.then(ready);
  /* full reviews first, one-line ones after them */
  content.then((c) => { if (!c || !c.reviews?.length) return; const long = (r) => (r.review_text || '').length >= 40; box.replaceChildren(...[...c.reviews.filter(long), ...c.reviews.filter((r) => !long(r))].map(card)); box.scrollLeft = 0; ready(); });
}
{
  const d = $('#rev-d'), f = $('#revform'), m = $('.dmsg', f); $('#revbtn').onclick = () => { m.textContent = ''; open(d); };
  f.addEventListener('submit', async (e) => { e.preventDefault(); const v = Object.fromEntries(new FormData(f)); if (!v.rating) { m.textContent = 'Tap the stars first.'; return; } const b = $('button[type=submit]', f); b.disabled = true; m.textContent = 'Sending...'; try { if (!PREVIEW) await API('db.php', { table: 'reviews', action: 'insert', values: { ...v, rating: +v.rating } }); f.reset(); m.textContent = 'Thank you! Your review shows here once Lazarus has read it.'; } catch (x) { m.textContent = x.message; } b.disabled = false; });
}
/* ---- care plans ---- */
{
  const d = $('#care-d'), f = $('#careform'), m = $('.dmsg', f), P = { basic: 'Basic, R299 a month', standard: 'Standard, R599 a month', premium: 'Premium, R1 199 a month' }; let plan = '', online = false; content.then((c) => { online = !!(c && c.care_online); });
  $$('[data-plan]').forEach((b) => { b.onclick = () => { plan = b.dataset.plan; $('#cplan').textContent = P[plan]; $('#cnote').textContent = online ? 'Next you read and sign the agreement, then pay safely with Paystack.' : 'Leave your details and we set it up with you. You pay nothing now.'; m.textContent = ''; open(d); }; });
  f.addEventListener('submit', async (e) => { e.preventDefault(); const b = $('button[type=submit]', f); b.disabled = true; m.textContent = 'One moment...'; try { const r = PREVIEW ? {} : await API('site.php?do=care', { plan, ...Object.fromEntries(new FormData(f)) }); if (r.link) { location.href = r.link; return; } f.reset(); m.textContent = 'Thank you! We will contact you to set up your plan.'; } catch (x) { m.textContent = x.message; } b.disabled = false; });
}
/* ---- free website check: 3 for each device. Results live only in this browser ---- */
{
  const KEY = 'lc-checks', MAX = 3, inp = $('#address'), btn = $('#checkBtn'), msg = $('#checkMsg'), out = $('#checkOut'), left = $('#checkLeft'); let mem = { used: 0, list: [] };
  const load = () => { try { const v = JSON.parse(localStorage.getItem(KEY)); if (v && Array.isArray(v.list)) mem = v; } catch (e) {} return mem; }, save = () => { try { localStorage.setItem(KEY, JSON.stringify(mem)); } catch (e) {} };
  const K = { good: '#12A150', warn: '#F59E0B', bad: '#E23B3B' }, tone = (n) => n >= 80 ? K.good : n >= 55 ? K.warn : K.bad, NAME = { reliability: 'Working well', seo: 'Google basics', security: 'Security', performance: 'Speed', accessibility: 'Easy to use' };
  const state = () => { load(); const n = Math.max(0, MAX - mem.used); left.textContent = n ? `${n} free ${n === 1 ? 'check' : 'checks'} left on this device.` : 'You have used your 3 free checks on this device. We can do a full check for you on WhatsApp.'; inp.disabled = btn.disabled = !n; btn.style.opacity = n ? 1 : .45; };
  const draw = (r) => { out.hidden = false; const box = el('div', 'res'), a = el('div'), b = el('div'), k = tone(r.overall); a.append(el('b', '', r.host)); const g = el('div', 'big100'); g.append(String(r.overall), el('small', '', ' out of 100')); a.append(g); const s = el('div', 'score'); s.style.setProperty('--k', k); s.innerHTML = '<i></i>'.repeat(50); a.append(s); $$('i', s).forEach((e, i) => setTimeout(() => e.classList.toggle('on', i < r.overall / 2), 120 + i * 22));
    Object.entries(r.sections || {}).forEach(([n, v]) => { const t = el('div', 'sect'); t.style.setProperty('--k', tone(v)); t.append(el('span', '', NAME[n] || n), el('b', '', String(v))); a.append(t); });
    const bad = (r.checks || []).filter((c) => c.status !== 'good' && c.fix); b.append(Object.assign(el('h3', '', r.online === false ? 'We could not open this website' : bad.length ? (bad.length === 1 ? '1 thing to fix' : bad.length + ' things to fix') : 'Well done, nothing to fix'), { style: "margin:0 0 8px;font:600 26px/1.15 'Space Grotesk',sans-serif" }));
    const one = (c) => { const f = el('div', 'fix'); f.style.setProperty('--k', K[c.status]); f.append(el('b', '', c.label), el('p', '', c.fix || c.detail)); return f; }; bad.slice(0, 5).forEach((c) => b.append(one(c)));
    if (bad.length > 5) { const m = el('details'); m.append(Object.assign(el('summary', '', `See ${bad.length - 5} more`), { style: 'cursor:pointer;padding:14px 0;font-weight:600;color:var(--bl)' })); bad.slice(5).forEach((c) => m.append(one(c))); b.append(m); }
    const w = el('a', 'pill', 'Fix this for me'); w.style.marginTop = '22px'; w.href = WA(`Hi L.C Digital Solution, I checked ${r.host} on your website and it scored ${r.overall} out of 100. Can you help me fix it?`); b.append(w); box.append(a, b); out.replaceChildren(box);
    if (mem.list.length > 1) { const o = el('div', 'old'); o.append(el('span', 'note', 'Your checks on this device:')); mem.list.forEach((x) => { const c = el('button', 'chip', `${x.host} ${x.overall}`); c.type = 'button'; c.setAttribute('aria-pressed', x === r); c.onclick = () => draw(x); o.append(c); }); out.append(o); } };
  const go = async () => { const url = inp.value.trim(); if (!url) { msg.textContent = 'Type your website address first.'; inp.focus(); return; } btn.disabled = true; msg.textContent = 'Checking ' + url + '. This takes up to half a minute.'; const sc = el('div', 'scan'); sc.innerHTML = Array.from({ length: 48 }, (_, i) => `<i style="--n:${i % 24 + Math.floor(i / 24) * 3}"></i>`).join(''); out.hidden = false; out.replaceChildren(sc);
    try { const r = PREVIEW ? await new Promise((k) => setTimeout(() => k({ ...window.LC_PREVIEW.check, host: 'Example result', used: mem.used + 1 }), 2600)) : await API('site.php?do=check', { url, used: load().used }); mem.used = r.used; mem.list = [r, ...mem.list].slice(0, MAX); save(); msg.textContent = PREVIEW ? 'This is an example. On the real website it checks the address you type.' : ''; draw(r); out.scrollIntoView({ block: 'nearest', behavior: 'smooth' }); }
    catch (x) { out.hidden = !mem.list.length; if (mem.list.length) draw(mem.list[0]); if (x.data && x.data.used != null) { mem.used = x.data.used; save(); } msg.textContent = x.message; } state(); };
  btn.onclick = go; inp.addEventListener('keydown', (e) => { if (e.key === 'Enter' && !btn.disabled) go(); }); state(); if (mem.list.length) draw(mem.list[0]);
}
/* ---- project tracker ---- */
{
  const N = [['Plan', 20, 'We agreed on your pages, colours and price.'], ['Design', 45, 'Your homepage design is ready. Tap approve or ask for changes.'], ['Build', 70, 'We are building your pages now. Phone version is done.'], ['Your check', 90, 'Look at everything and tell us what to change.'], ['Live', 100, 'Your website is online. Well done!']], c = $('#cells'), s = $('#steps'); let on = 0;
  c.innerHTML = '<i></i>'.repeat(20); s.innerHTML = N.map((n, i) => `<button type="button" class="chip" data-i="${i}">${n[0]}</button>`).join('');
  const set = (i) => { on = i; $$('i', c).forEach((e, k) => setTimeout(() => e.classList.toggle('on', k < N[i][1] / 5), k * 28)); $('#pct').textContent = N[i][1] + '%'; $('#pnote').textContent = N[i][2]; $$('.chip', s).forEach((b, k) => b.setAttribute('aria-pressed', k === i)); };
  s.onclick = (e) => { const b = e.target.closest('[data-i]'); if (b) set(+b.dataset.i); }; set(0); new IntersectionObserver(([e], o) => { if (e.isIntersecting) { o.disconnect(); setTimeout(() => set(2), 500); } }, { threshold: .6 }).observe(c);
}

/* ---- book a free call ---- */
{
  const OFF = ['12-25', '12-26', '01-01', '03-21', '04-27', '05-01', '06-16', '08-09', '09-24', '12-16'], days = [], st = {}; const t = new Date(); t.setHours(12, 0, 0, 0);
  while (days.length < 10) { t.setDate(t.getDate() + 1); const k = String(t.getMonth() + 1).padStart(2, '0') + '-' + String(t.getDate()).padStart(2, '0'); if (t.getDay() && !OFF.includes(k)) days.push(new Date(t)); }
  let taken = new Set(); const isoOf = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
  const D = (d, o) => d.toLocaleDateString('en-ZA', o);
  $('#days').innerHTML = days.map((d, i) => `<button type="button" class="day" data-i="${i}" aria-label="${D(d, { weekday: 'long', day: 'numeric', month: 'long' })}">${D(d, { weekday: 'short' })}<b>${d.getDate()}</b>${D(d, { month: 'short' })}</button>`).join('');
  const pick = (i) => { st.d = days[i]; st.t = null; $$('.day').forEach((b, k) => b.setAttribute('aria-pressed', k === i)); const iso = isoOf(st.d), h = st.d.getDay() === 6 ? [9, 10, 11, 12] : [8, 9, 10, 11, 12, 13, 14, 15, 16]; $('#slots').innerHTML = h.map((x) => `<button type="button" class="chip" data-time="${String(x).padStart(2, '0')}:00" ${taken.has(iso + ' ' + String(x).padStart(2, '0') + ':00') ? 'disabled aria-label="' + x + ':00, already taken"' : ''}>${String(x).padStart(2, '0')}:00</button>`).join(''); };
  $('#days').onclick = (e) => { const b = e.target.closest('[data-i]'); if (b) pick(+b.dataset.i); }; $('#slots').onclick = (e) => { const b = e.target.closest('[data-time]'); if (!b) return; st.t = b.dataset.time; $$('#slots .chip').forEach((c) => c.setAttribute('aria-pressed', c === b)); }; pick(0); content.then((c) => { if (c) { taken = new Set(c.taken); pick(days.indexOf(st.d)); } });
  $('#book').addEventListener('submit', async (e) => { e.preventDefault(); const n = $('#bname').value.trim(), p = $('#bphone').value.trim(), m = $('#bmsg'); if (!st.t) { m.textContent = 'Pick a time first.'; return; } if (!n || p.replace(/\D/g, '').length < 9) { m.textContent = 'Type your name and a phone number we can call.'; return; }
    const w = D(st.d, { weekday: 'long', day: 'numeric', month: 'long' }) + ' at ' + st.t; const sb = $('#book button[type=submit]'); sb.disabled = true; m.textContent = 'Booking...';
    try { if (!PREVIEW) await API('site.php?do=book', { name: n, phone: p, date: isoOf(st.d), time: st.t }); taken.add(isoOf(st.d) + ' ' + st.t); const b = el('b', '', `Booked! We will call you on ${w}, ${n}.`); b.style.cssText = 'display:block;margin-bottom:12px;font-size:19px'; const a = el('a', 'pill wa', 'Tell us more on WhatsApp'); a.href = WA(`Hi L.C Digital Solution, I booked a call for ${w}. My name is ${n}.`); m.replaceChildren(b, a); pick(days.indexOf(st.d)); }
    catch (x) { m.textContent = x.message; if (/took that time/.test(x.message)) { taken.add(isoOf(st.d) + ' ' + st.t); pick(days.indexOf(st.d)); } } sb.disabled = false; });
}

/* ---- pages for each area ---- */
{
  const T = { Pretoria: 'We are based right here in Pretoria.', Johannesburg: 'We build websites for businesses in Johannesburg and the rest of Gauteng.', Polokwane: 'We build websites for businesses in Polokwane and the rest of Limpopo.', Tzaneen: 'We build websites for businesses in Tzaneen and the rest of Limpopo.', 'Cape Town': 'We work with Cape Town businesses online and on WhatsApp.', Durban: 'We work with Durban businesses online and on WhatsApp.', 'Everywhere else': 'We work with businesses all over South Africa and overseas, online and on WhatsApp.' };
  $('#areas').innerHTML = Object.keys(T).map((k) => `<button type="button" class="chip" data-a="${k}">${k}</button>`).join('');
  const set = (k) => { $('#aname').textContent = k === 'Everywhere else' ? 'Website design wherever you are' : 'Website design in ' + k; $('#atext').textContent = T[k] + ' Websites start at R1 500, and we look after them every month.'; $('#awa').href = WA('Hi L.C Digital Solution, I need a website for my business' + (k === 'Everywhere else' ? '.' : ' in ' + k + '.')); $$('#areas .chip').forEach((b) => b.setAttribute('aria-pressed', b.dataset.a === k)); $('#amore')?.remove(); if (k !== 'Everywhere else') { const l = el('a', 'pill line', 'More about ' + k); l.id = 'amore'; l.href = 'website-design-' + k.toLowerCase().replace(/ /g, '-') + '.html'; $('#awa').after(l); } };
  $('#areas').onclick = (e) => { const b = e.target.closest('[data-a]'); if (b) set(b.dataset.a); }; set('Pretoria');
}

/* ---- the ad: posted in the dashboard, shows once per visit ---- */
content.then((c) => {
  const a = c ? c.ad : PREVIEW ? window.LC_PREVIEW.ad : null, ad = $('#ad'); if (!a) return; let seen = false, sec = 0; try { seen = sessionStorage.getItem('lc-ad') === a.id; } catch (e) {} if (seen) return;
  const pic = $('.pic', ad), u = safe(a.media_url); let v = null; if (isClip(u)) { v = el('video'); v.muted = v.loop = v.playsInline = true; v.preload = 'none'; v.src = u; const tall = () => ad.classList.add('tall'); if (/-tall\.mp4$/.test(u)) tall(); v.addEventListener('loadedmetadata', () => { if (v.videoHeight > v.videoWidth) tall(); }); if (/\/?video\/(website|ad-[\w-]+)\.mp4$/.test(u)) v.poster = u.replace('.mp4', '.jpg'); pic.append(v);
pic.append(el('span', 'adplay', 'Tap to watch')); } else if (u) { const im = el('img'); im.src = u; im.alt = ''; pic.append(im); } else pic.hidden = true;
  const big = $('#adbig'), bv = $('.bv', big), bf = $('.bf', big);   // tap the ad: the whole thing on the full screen, with sound
  $('h3', ad).textContent = a.title; $('p', ad).textContent = a.body || ''; const b = $('.in2 a', ad); if (a.button_text && safe(a.button_link)) { b.textContent = a.button_text; b.href = a.button_link; if (/^https?:/.test(a.button_link)) { b.target = '_blank'; b.rel = 'noopener'; } } else b.remove();
  const hit = (kind) => { if (!PREVIEW) API('site.php?do=ad', { id: a.id, kind }).catch(() => {}); }, hide = () => { ad.hidden = true; v?.pause(); };
  const show = () => { seen = true; try { sessionStorage.setItem('lc-ad', a.id); } catch (e) {} ad.hidden = false; if (v && !calm.matches) v.play().catch(() => {}); hit('view'); };
  const busy = () => $('dialog[open]') || window.lcChat?.isOpen || /INPUT|TEXTAREA/.test(document.activeElement?.tagName || '') && document.activeElement.type !== 'range' || $('#load');
  const wait = Math.max(3, a.delay_seconds || 35); setInterval(() => { if (!document.hidden && !seen && ++sec >= wait && !busy()) show(); }, 1000); $('.adx', ad).onclick = hide; const press = () => { hit('click'); if (big.open) big.close(); hide(); }; b.addEventListener('click', press);
  pic.onclick = () => {
    if (!u) return; v?.pause(); bv.textContent = bf.textContent = '';
    if (v) { const f = el('video'); f.playsInline = f.controls = true; f.poster = v.poster; f.src = /-tall\.mp4$/.test(u) ? u.replace('-tall.mp4', '-hd.mp4') : u; f.addEventListener('error', () => { if (/-hd\.mp4$/.test(f.src)) { f.src = u; f.play().catch(() => {}); } }); bv.append(f); f.play().catch(() => {}); }
    else { const f = el('img'); f.src = u; f.alt = a.title || ''; bv.append(f); }
    if (b.isConnected) { const l = b.cloneNode(true); l.addEventListener('click', press); bf.append(l); } big.showModal();
  };
  $('.bx', big).onclick = () => big.close(); big.addEventListener('click', (e) => { if (e.target === big || e.target === bv) big.close(); }); big.addEventListener('close', () => { bv.textContent = ''; if (!ad.hidden && v && !calm.matches) v.play().catch(() => {}); });
});
/* ---- glowing pixel trail ---- */
if (!calm.matches) {
  const c = $('#trail'), x = c.getContext('2d'); let P = [], run = false, lx = 0, ly = 0; const size = () => { c.width = innerWidth; c.height = innerHeight; }; size(); addEventListener('resize', size);
  const loop = () => { x.clearRect(0, 0, c.width, c.height); P = P.filter((p) => (p.l -= .028) > 0); for (const p of P) { p.x += p.vx; p.y += p.vy; p.vy += .03; const s = p.s * p.l; x.fillStyle = p.c; x.globalAlpha = p.l * .22; x.fillRect(p.x - s * 1.1, p.y - s * 1.1, s * 2.2, s * 2.2); x.globalAlpha = p.l * .95; x.fillRect(p.x - s / 2, p.y - s / 2, s, s); } x.globalAlpha = 1; if (P.length) requestAnimationFrame(loop); else run = false; };
  const add = (X, Y, n = 2) => { if (Math.hypot(X - lx, Y - ly) < 9 && n < 3) return; lx = X; ly = Y; for (let i = 0; i < n && P.length < 160; i++) P.push({ x: X + Math.random() * 10 - 5, y: Y + Math.random() * 10 - 5, vx: Math.random() * (n > 2 ? 6 : 1.6) - (n > 2 ? 3 : .8), vy: Math.random() * (n > 2 ? 6 : 1.4) - (n > 2 ? 3.6 : .7), s: 5 + Math.random() * 9, l: 1, c: PX[Math.floor(Math.random() * 5)] }); if (!run) { run = true; requestAnimationFrame(loop); } };
  addEventListener('pointermove', (e) => add(e.clientX, e.clientY), { passive: true }); addEventListener('touchmove', (e) => { const t = e.touches[0]; if (t) add(t.clientX, t.clientY); }, { passive: true }); addEventListener('pointerdown', (e) => add(e.clientX, e.clientY, 14), { passive: true });
}

}
