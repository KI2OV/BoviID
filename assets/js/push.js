(function () {
    'use strict';
    var root = document.querySelector('[data-push-root]');
    if (!root) return;
    var button = root.querySelector('[data-push-enable]');
    var test = root.querySelector('[data-push-test]');
    var state = root.querySelector('[data-push-state]');
    var api = root.getAttribute('data-api-url');
    var csrf = root.getAttribute('data-csrf');
    var pendingUnsubscribeKey = 'bovi.push.pending-unsubscribe';
    var supported = window.isSecureContext && ('Notification' in window) && navigator.serviceWorker && window.PushManager;
    if (!supported) {
        button.disabled = true;
        state.textContent = 'Браузер не поддерживает Push-уведомления.';
        return;
    }
    // Server messages are for the log, not for the header: a raw SQL error
    // string must never leak into the UI — farm staff cannot act on it.
    function publicMessage(error) {
        var message = (error && error.message) || '';
        if (/SQLSTATE|Base table|Unknown column|Access denied/i.test(message)) {
            return 'Сервис уведомлений временно недоступен.';
        }
        return message || 'Не удалось выполнить действие.';
    }
    function request(action, body) {
        return fetch(api + '?action=' + encodeURIComponent(action), {method: 'POST', headers: {'Content-Type': 'application/json', 'X-CSRF-Token': csrf}, body: JSON.stringify(body || {})})
            .then(function (response) { return response.json(); }).then(function (data) { if (!data.ok) throw new Error(data.error || 'Ошибка запроса'); return data.data; });
    }
    function keyBytes(value) {
        if (!/^[A-Za-z0-9_-]+$/.test(value) || value.length % 4 === 1) throw new Error('Некорректный VAPID public key.');
        var padding = '='.repeat((4 - value.length % 4) % 4);
        var raw = atob((value + padding).replace(/-/g, '+').replace(/_/g, '/'));
        var result = new Uint8Array(raw.length);
        for (var i = 0; i < raw.length; i++) result[i] = raw.charCodeAt(i);
        if (result.length !== 65 || result[0] !== 4) throw new Error('Некорректный VAPID public key.');
        return result;
    }
    function refresh() {
        return fetch(api + '?action=status').then(function (response) { return response.json(); }).then(function (data) {
            if (!data.ok) throw new Error(data.error || 'Не удалось получить состояние Push.');
            var enabled = Number(data.data.count) > 0;
            button.textContent = enabled ? 'Отключить уведомления' : 'Включить уведомления';
            button.dataset.enabled = enabled ? '1' : '0';
            if (test) test.hidden = !enabled;
            state.textContent = enabled ? 'Уведомления включены' : 'Уведомления выключены';
            return data;
        });
    }
    function registration() {
        var scope = root.getAttribute('data-scope');
        var url = root.getAttribute('data-sw-url');
        return navigator.serviceWorker.getRegistration(scope).then(function (existing) {
            return existing || navigator.serviceWorker.register(url, {scope: scope});
        });
    }
    function pendingUnsubscribe() {
        try {
            var value = localStorage.getItem(pendingUnsubscribeKey);
            if (value === null) return null;
            var pending = JSON.parse(value);
            if (!pending || typeof pending.endpoint !== 'string' || typeof pending.serverRevoked !== 'boolean') {
                throw new Error('Некорректное состояние синхронизации уведомлений.');
            }
            return pending;
        } catch (error) {
            if (error && error.message === 'Некорректное состояние синхронизации уведомлений.') throw error;
            throw new Error('Не удалось прочитать состояние синхронизации уведомлений. Повторите попытку.');
        }
    }
    function setPendingUnsubscribe(endpoint, serverRevoked) {
        var value = JSON.stringify({endpoint: endpoint, serverRevoked: serverRevoked === true});
        try {
            localStorage.setItem(pendingUnsubscribeKey, value);
            if (localStorage.getItem(pendingUnsubscribeKey) !== value) throw new Error('verification');
        } catch (error) {
            throw new Error(serverRevoked
                ? 'Не удалось сохранить завершение серверного revoke. Браузерная отписка не выполнена.'
                : 'Не удалось сохранить состояние синхронизации уведомлений. Серверный revoke не выполнен.');
        }
    }
    function clearPendingUnsubscribe() {
        try {
            localStorage.removeItem(pendingUnsubscribeKey);
            if (localStorage.getItem(pendingUnsubscribeKey) !== null) throw new Error('verification');
        } catch (error) {
            throw new Error('Не удалось завершить синхронизацию уведомлений. Повторите попытку.');
        }
    }
    function unsubscribePendingSubscription(subscription) {
        return subscription.unsubscribe().then(function (unsubscribed) {
            if (unsubscribed === false) {
                throw new Error('Браузерная подписка осталась: браузер не подтвердил отписку.');
            }
            try {
                clearPendingUnsubscribe();
            } catch (error) {
                throw new Error('Отписка выполнена, но не удалось завершить синхронизацию состояния.');
            }
            return true;
        }, function () {
            throw new Error('Браузерная подписка осталась: не удалось выполнить отписку.');
        });
    }
    function retryPendingUnsubscribe(pending) {
        return registration().then(function (reg) { return reg.pushManager.getSubscription(); }).then(function (subscription) {
            if (subscription && subscription.endpoint !== pending.endpoint) {
                throw new Error('Найдена другая браузерная подписка. Синхронизация не выполнена.');
            }
            var serverStep = pending.serverRevoked ? Promise.resolve() : request('unsubscribe', {endpoint: pending.endpoint}).then(function () {
                setPendingUnsubscribe(pending.endpoint, true);
            });
            return serverStep.then(function () {
                if (!subscription) {
                    clearPendingUnsubscribe();
                    return true;
                }
                return unsubscribePendingSubscription(subscription);
            });
        });
    }
    button.addEventListener('click', function () {
        button.disabled = true;
        var pending;
        try {
            pending = pendingUnsubscribe();
        } catch (error) {
            state.textContent = 'Ошибка синхронизации: ' + publicMessage(error);
            button.disabled = false;
            return;
        }
        if (pending) {
            retryPendingUnsubscribe(pending).then(refresh).catch(function (error) {
                state.textContent = 'Требуется повторная синхронизация: ' + publicMessage(error);
            }).finally(function () { button.disabled = false; });
            return;
        }
        if (button.dataset.enabled === '1') {
            registration().then(function (reg) { return reg.pushManager.getSubscription(); }).then(function (subscription) {
                if (!subscription) return request('unsubscribe', {}).then(function () { return true; });
                setPendingUnsubscribe(subscription.endpoint, false);
                return request('unsubscribe', {endpoint: subscription.endpoint}).then(function () {
                    setPendingUnsubscribe(subscription.endpoint, true);
                    return unsubscribePendingSubscription(subscription).catch(function (error) {
                        if (error.message.indexOf('Отписка выполнена') === 0) throw error;
                        throw new Error('Частичный сбой: сервер отключил уведомления, но ' + error.message + ' Повторите синхронизацию.');
                    });
                });
            }).then(refresh).catch(function (error) { state.textContent = publicMessage(error); }).finally(function () { button.disabled = false; });
            return;
        }
        Notification.requestPermission().then(function (permission) {
            if (permission !== 'granted') throw new Error('Разрешение на уведомления не предоставлено.');
            return fetch(api + '?action=status').then(function (response) { return response.json(); });
        }).then(function (data) {
            if (!data.ok || !data.data.public_key) throw new Error('VAPID public key не настроен.');
            return registration().then(function (reg) { return reg.pushManager.getSubscription().then(function (existing) {
                return existing || reg.pushManager.subscribe({userVisibleOnly: true, applicationServerKey: keyBytes(data.data.public_key)});
            }); });
        }).then(function (subscription) { return request('subscribe', subscription.toJSON()); })
            .then(refresh).catch(function (error) { state.textContent = publicMessage(error); }).finally(function () { button.disabled = false; });
    });
    if (test) test.addEventListener('click', function () { test.disabled = true; request('test').then(function (data) { state.textContent = 'Отправлено: ' + data.sent + ', ошибок: ' + data.failed; }).catch(function (error) { state.textContent = publicMessage(error); }).finally(function () { test.disabled = false; }); });
    refresh().catch(function (error) { state.textContent = publicMessage(error); });
}());
