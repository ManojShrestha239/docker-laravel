/* ============================================================
 * Firebase Cloud Messaging service worker (web push)
 * Served as a Blade template so FCM_SENDER_ID / APP_ID are injected
 * server-side (never hardcoded in a static file).
 * ============================================================ */
importScripts('https://www.gstatic.com/firebasejs/9.23.0/firebase-app-compat.js');
importScripts('https://www.gstatic.com/firebasejs/9.23.0/firebase-messaging-compat.js');

firebase.initializeApp({
    apiKey: @json(config('services.fcm.api_key')),
    appId: @json(config('services.fcm.app_id')),
    projectId: @json(config('services.fcm.project_id')),
    messagingSenderId: @json(config('services.fcm.sender_id'))
});

@if (config('services.fcm.app_id'))
// If the browser can't init messaging (e.g. VAPID/PushManager missing),
// registration must still succeed — the chat page works without push.
try {
var messaging = firebase.messaging();

messaging.onBackgroundMessage(function (payload) {
    var data = payload.data || {};
    var title = payload.notification ? payload.notification.title : 'New message';
    var body = payload.notification ? payload.notification.body : '';
    var notificationOptions = {
        body: body,
        icon: '/favicon.ico',
        data: data
    };
    self.registration.showNotification(title, notificationOptions);
});
} catch (err) {
    console.warn('FCM background messaging unavailable:', err);
}
@endif

self.addEventListener('notificationclick', function (event) {
    event.notification.close();
    event.waitUntil(clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (clientList) {
        if (clientList.length > 0) {
            var client = clientList[0];
            client.postMessage({ type: 'open-conversation', conversationId: event.notification.data.conversation_id });
            return client.focus();
        }
        var url = event.notification.data.conversation_id
            ? '/?conversation=' + event.notification.data.conversation_id
            : '/';
        return clients.openWindow(url);
    }));
});
