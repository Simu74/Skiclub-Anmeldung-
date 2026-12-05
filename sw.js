// Service Worker: zeigt Push-Mitteilungen an und setzt die Zahl auf dem App-Icon.
// Nachrichten kommen im Format «Declarative Web Push» ({web_push: 8030, notification: {title, body, navigate, app_badge}}).
// iPhone (ab iOS 18.4) zeigt sie und setzt die Zahl selbst; andere Browser brauchen diesen Service Worker.
self.addEventListener('install', function () { self.skipWaiting(); });
self.addEventListener('activate', function (e) { e.waitUntil(self.clients.claim()); });

self.addEventListener('push', function (e) {
  var d = {};
  try { d = e.data ? e.data.json() : {}; } catch (err) { d = { title: 'Anmeldungsportal', body: e.data ? e.data.text() : '' }; }
  var n = d.notification || d;
  var badge = n.app_badge !== undefined ? parseInt(n.app_badge, 10) : (typeof d.badge === 'number' ? d.badge : NaN);
  var nav = self.navigator;
  var setBadge = Promise.resolve();
  if (!isNaN(badge) && nav && 'setAppBadge' in nav) {
    try { setBadge = (badge > 0 ? nav.setAppBadge(badge) : nav.clearAppBadge()).catch(function () {}); } catch (err) {}
  }
  // Safari mit Declarative Web Push: Meldung und Zahl übernimmt das System
  if (e.notification) { e.waitUntil(setBadge); return; }
  e.waitUntil(setBadge.then(function () {
    return self.registration.showNotification(n.title || 'Anmeldungsportal', {
      body: n.body || '',
      icon: 'icon.php?s=192',
      tag: n.tag || undefined,
      data: { url: n.navigate || d.url || './' }
    });
  }));
});

self.addEventListener('notificationclick', function (e) {
  e.notification.close();
  var url = (e.notification.data && e.notification.data.url) || './';
  e.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (list) {
    for (var i = 0; i < list.length; i++) {
      if ('focus' in list[i] && 'navigate' in list[i]) {
        return list[i].navigate(url).then(function (c) { return c && c.focus(); });
      }
    }
    return self.clients.openWindow(url);
  }));
});
