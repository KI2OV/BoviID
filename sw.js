/* BoviID service worker. Keep this file at the application root for /bovi/ scope. */
self.addEventListener('push', function (event) {
    var data = {};
    try { data = event.data ? event.data.json() : {}; } catch (error) { data = {body: event.data ? event.data.text() : ''}; }
    event.waitUntil(self.registration.showNotification(data.title || 'BoviID', {
        body: data.body || 'Новое уведомление',
        data: {url: data.url || 'pages/today.php'}
    }).catch(function () {}));
});

function internalUrl(value) {
    var scope = new URL(self.registration.scope);
    var target;
    try { target = new URL(value || 'pages/today.php', scope); } catch (error) { return scope.href; }
    if (target.origin !== self.location.origin || target.pathname.indexOf(scope.pathname) !== 0) return scope.href;
    return target.href;
}

self.addEventListener('notificationclick', function (event) {
    event.notification.close();
    var target = internalUrl((event.notification.data || {}).url);
    event.waitUntil(clients.matchAll({type: 'window', includeUncontrolled: true}).then(function (windows) {
        for (var i = 0; i < windows.length; i++) {
            if ('focus' in windows[i]) { windows[i].navigate(target); return windows[i].focus(); }
        }
        return clients.openWindow(target);
    }));
});
