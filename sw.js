// Service Worker: zeigt Push-Mitteilungen an und setzt die Zahl auf dem App-Icon.
self.addEventListener('install', function () { self.skipWaiting(); });
self.addEventListener('activate', function (e) { e.waitUntil(self.clients.claim()); });

self.addEventListener('push', function (e) {
  var d = {};
  try { d = e.data ? e.data.json() : {}; } catch (err) { d = { body: e.data ? e.data.text() : '' }; }
  // Zuerst die Zahl auf dem Logo (iOS 16.4+, Android je nach Launcher), dann die Meldung.
  // Fehler beim einen dürfen das andere nicht verhindern.
  var badge = Promise.resolve();
  var nav = self.navigator;
  if (typeof d.badge === 'number' && nav && 'setAppBadge' in nav) {
    try { badge = (d.badge > 0 ? nav.setAppBadge(d.badge) : nav.clearAppBadge()).catch(function () {}); } catch (err) {}
  }
  e.waitUntil(badge.then(function () {
    return self.registration.showNotification(d.title || 'Anmeldungsportal', {
      body: d.body || '',
      icon: 'icon.php?s=192',
      tag: d.tag || undefined,
      data: { url: d.url || './' }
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
