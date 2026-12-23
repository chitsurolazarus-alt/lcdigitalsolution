/* Notifications for the dashboard and the website chat. It works while the app or page is closed. It stores nothing. */
self.addEventListener("install", () => self.skipWaiting());
self.addEventListener("activate", (e) => e.waitUntil(self.clients.claim()));
self.addEventListener("push", (e) => {
  let d = {}; try { d = e.data.json(); } catch (x) {}
  e.waitUntil((async () => {
    const wins = await self.clients.matchAll({ type: "window", includeUncontrolled: true });
    wins.forEach((w) => w.postMessage({ lcPush: d }));
    if (d.admin && "setAppBadge" in self.navigator) { try { await (d.count ? self.navigator.setAppBadge(d.count) : self.navigator.clearAppBadge()); } catch (x) {} }
    await self.registration.showNotification(d.title || "L.C Digital Solution", { body: d.body || "", icon: "/assets/icon-192.png", badge: "/assets/icon-192.png", tag: d.tag || "lc", renotify: true, silent: false, vibrate: [180, 80, 180], data: { url: d.url || "/" } });
  })());
});
self.addEventListener("notificationclick", (e) => {
  e.notification.close(); const url = new URL(e.notification.data.url, self.location.origin);
  e.waitUntil((async () => {
    const wins = await self.clients.matchAll({ type: "window", includeUncontrolled: true });
    const path = (u) => new URL(u).pathname.replace(/\.html$/, "");
    const same = wins.find((w) => path(w.url) === path(url.href)) || (url.pathname === "/" ? wins.find((w) => !/dashboard|login/.test(w.url)) : null);
    if (same) { same.postMessage({ lcOpen: url.hash.slice(1) || url.search }); return same.focus(); }
    return self.clients.openWindow(url.href);
  })());
});
