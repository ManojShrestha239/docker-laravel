/* ============================================================
 * Chat SPA — vanilla JavaScript (Bootstrap 3 + Ably + FCM)
 *
 * Modules:
 *   api       — fetch wrapper (CSRF / JSON / multipart)
 *   state     — conversations / messages / active id
 *   ably      — realtime client, token auth, subscriptions
 *   fcm       — Firebase web push (only active if config present)
 *   presence  — online heartbeat + offline on unload
 *   typing    — debounced typing broadcast
 *   render    — DOM builders (conversation list + message thread)
 *   actions   — open / send / attach / new-chat
 * ============================================================ */
(function () {
    'use strict';

    var app = document.getElementById('app');
    var MY_IDENTITY_ID = parseInt(app.getAttribute('data-identity-id') || '0', 10);
    var MY_NAME = app.getAttribute('data-user-name') || 'You';

    /* ---------- DOM helpers ---------- */
    function $(sel) {
        return document.querySelector(sel);
    }

    function makeEl(tag, attrs, children) {
        var node = document.createElement(tag);
        if (attrs) {
            Object.keys(attrs).forEach(function (key) {
                if (key === 'class') {
                    node.className = attrs[key];
                } else if (key === 'text') {
                    node.textContent = attrs[key];
                } else {
                    node.setAttribute(key, attrs[key]);
                }
            });
        }
        (children || []).forEach(function (child) {
            if (child) node.appendChild(child);
        });
        return node;
    }

    function escapeHtml(value) {
        return String(value == null ? '' : value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function initials(name) {
        var parts = String(name || '?').trim().split(/\s+/);
        var first = (parts[0] || '?').charAt(0) || '?';
        var last = parts.length > 1 ? parts[parts.length - 1].charAt(0) : '';
        return (first + last).toUpperCase();
    }

    function fmtTime(iso) {
        if (!iso) return '';
        var d = new Date(iso);
        function pad(n) { return (n < 10 ? '0' : '') + n; }
        var hhmm = pad(d.getHours()) + ':' + pad(d.getMinutes());
        var sameDay = new Date().toDateString() === d.toDateString();
        return sameDay ? hhmm : d.toLocaleDateString() + ' ' + hhmm;
    }

    function fmtSize(bytes) {
        if (!bytes) return '';
        var units = ['B', 'KB', 'MB', 'GB'];
        var i = 0;
        var n = bytes;
        while (n >= 1024 && i < units.length - 1) { n /= 1024; i++; }
        return (i === 0 ? n : n.toFixed(1)) + ' ' + units[i];
    }

    /* ---------- API ---------- */
    var api = {
        csrf: function () {
            var meta = document.querySelector('meta[name="csrf-token"]');
            return meta ? meta.content : '';
        },
        request: function (method, url, body) {
            var opts = { method: method, headers: {} };
            if (body !== undefined && body !== null) {
                if (typeof FormData !== 'undefined' && body instanceof FormData) {
                    opts.body = body;
                    opts.headers['X-CSRF-TOKEN'] = api.csrf();
                } else {
                    opts.headers['Content-Type'] = 'application/json';
                    opts.headers['X-CSRF-TOKEN'] = api.csrf();
                    opts.body = JSON.stringify(body);
                }
            }
            return fetch(url, opts).then(function (res) {
                return res.json().catch(function () { return {}; }).then(function (data) {
                    if (!res.ok) {
                        throw new Error(data.message || ('HTTP ' + res.status));
                    }
                    return data;
                });
            });
        },
        get: function (url) { return api.request('GET', url); },
        post: function (url, body) { return api.request('POST', url, body || {}); }
    };

    /* ---------- State ---------- */
    var state = {
        conversations: [],
        messages: {},
        activeId: null
    };

    function findConversation(id) {
        var i;
        for (i = 0; i < state.conversations.length; i++) {
            if (state.conversations[i].id === id) {
                return state.conversations[i];
            }
        }
        return null;
    }

    function upsertConversation(conv) {
        var i;
        for (i = 0; i < state.conversations.length; i++) {
            if (state.conversations[i].id === conv.id) {
                state.conversations[i] = conv;
                render.conversationList();
                return;
            }
        }
        state.conversations.push(conv);
        render.conversationList();
    }

    function upsertMessage(conversationId, msg) {
        if (!state.messages[conversationId]) {
            state.messages[conversationId] = [];
        }
        var list = state.messages[conversationId];
        var i;
        for (i = 0; i < list.length; i++) {
            if (list[i].id === msg.id) {
                return; // already rendered (dedupe Ably echo)
            }
        }
        list.push(msg);
        list.sort(function (a, b) {
            return (a.created_at || '').localeCompare(b.created_at || '');
        });

        var conv = findConversation(conversationId);
        if (conv) {
            conv.last_message = msg;
        }
        if (conversationId === state.activeId) {
            render.thread();
        } else if (conv) {
            if (msg.sender && msg.sender.id !== MY_IDENTITY_ID) {
                conv.unread_count = (conv.unread_count || 0) + 1;
            }
            render.conversationList();
        }
    }

    /* ---------- Ably ---------- */
    var ably = {
        client: null,
        convChannels: {},
        typingChannels: {},
        presenceChannels: {},

        connect: function () {
            // The bundled SDK throws "no options provided" when constructed
            // without options. Point it at our token endpoint via authUrl —
            // the SDK fetches the token request itself and authorizes.
            if (ably.client) return Promise.resolve();
            return new Promise(function (resolve, reject) {
                var client;
                try {
                    client = new Ably.Realtime({ authUrl: '/ably-token', authMethod: 'GET' });
                } catch (err) {
                    reject(err);
                    return;
                }
                ably.client = client;

                function setLabel(text, cls) {
                    var lbl = $('#connection-state');
                    if (lbl) {
                        lbl.textContent = text;
                        lbl.className = 'wa-conn ' + cls;
                    }
                }
                client.connection.on('connected', function () { setLabel('online', 'ok'); resolve(); });
                client.connection.on('disconnected', function () { setLabel('reconnecting…', 'warn'); });
                client.connection.on('suspended', function () { setLabel('reconnecting…', 'warn'); });
                client.connection.on('closed', function () { setLabel('offline', 'off'); });
                client.connection.on('failed', function (errChange) {
                    setLabel('offline', 'off');
                    reject(errChange && errChange.reason ? errChange.reason : new Error('Ably connection failed'));
                });
            });
        },

        subscribeConversation: function (conversationId) {
            if (ably.convChannels[conversationId] || !ably.client) return;
            var ch = ably.client.channels.get('conversation-' + conversationId);
            ably.convChannels[conversationId] = ch;
            ch.subscribe('message.new', function (message) {
                render.onMessageNew(message.data);
            });
            ch.subscribe('message.status', function (message) {
                render.onMessageStatus(message.data);
            });
        },

        subscribeTyping: function (conversationId) {
            if (ably.typingChannels[conversationId] || !ably.client) return;
            ably.typingChannels[conversationId] = true;
            var ch = ably.client.channels.get('typing-' + conversationId);
            ch.subscribe('typing', function (message) {
                render.onTyping(conversationId, message.data);
            });
        },

        subscribePresence: function (identityId) {
            if (ably.presenceChannels[identityId] || !ably.client) return;
            var ch = ably.client.channels.get('presence-user-' + identityId);
            ably.presenceChannels[identityId] = ch;
            ch.subscribe('presence.change', function (message) {
                render.onPresence(message.data);
            });
        }
    };

    /* ---------- FCM (web push) — active only when window.FIREBASE_CONFIG exists ---------- */
    var fcm = {
        init: function () {
            var cfg = window.FIREBASE_CONFIG;
            if (!cfg) return;
            // Push is strictly optional — a misconfigured FCM must NEVER
            // break the chat (it previously threw here and the conversation
            // list never loaded).
            if (!cfg.apiKey || !cfg.appId) {
                console.warn('FCM disabled: set FCM_APP_ID (and apiKey) to enable web push.');
                return;
            }
            try {
                firebase.initializeApp({
                    apiKey: cfg.apiKey,
                    appId: cfg.appId,
                    projectId: cfg.projectId,
                    messagingSenderId: cfg.senderId
                });
                if ('serviceWorker' in navigator) {
                    navigator.serviceWorker.register('/firebase-messaging-sw.js')
                        .catch(function (err) { console.warn('SW registration failed:', err); });
                }
                var messaging = firebase.messaging();
                // v9 compat removed messaging.requestPermission() — ask the
                // browser directly, then get a registration token.
                var permission = (typeof Notification !== 'undefined')
                    ? Notification.requestPermission()
                    : Promise.resolve('denied');
                permission.then(function (result) {
                    if (result !== 'granted') return null;
                    var opts = cfg.vapidKey ? { vapidKey: cfg.vapidKey } : undefined;
                    if (!cfg.vapidKey) {
                        console.warn('FCM token not requested: set FCM_VAPID_KEY (Web Push certificate) to enable web push.');
                    }
                    return messaging.getToken(opts);
                }).then(function (token) {
                    if (token) {
                        return api.post('/fcm-token', { token: token, device_type: 'web' });
                    }
                }).catch(function () {
                    /* permission denied — optional feature */
                });
            } catch (err) {
                console.warn('FCM init failed:', err);
            }
        }
    };

    /* ---------- Presence ---------- */
    var presence = {
        init: function () {
            presence.beat();
            window.addEventListener('beforeunload', function () {
                if (navigator.sendBeacon) {
                    navigator.sendBeacon('/presence', new URLSearchParams({ is_online: '0' }));
                } else {
                    api.post('/presence', { is_online: false }).catch(function () {});
                }
            });
        },
        beat: function () {
            api.post('/presence', { is_online: true }).catch(function () {});
            setTimeout(presence.beat, 120000); // every 2 minutes
        }
    };

    /* ---------- Typing ---------- */
    var typing = {
        timer: null,
        notify: function (conversationId, isTyping) {
            api.post('/conversations/' + conversationId + '/typing', { is_typing: isTyping })
                .catch(function () {});
        },
        onInput: function (conversationId) {
            typing.notify(conversationId, true);
            clearTimeout(typing.timer);
            typing.timer = setTimeout(function () {
                typing.notify(conversationId, false);
            }, 2500);
        }
    };

    /* ---------- Render ---------- */
    var render = {
        conversationItem: function (conv) {
            var node = makeEl('div', {
                class: 'list-group-item' + (conv.id === state.activeId ? ' active' : ''),
                'data-conversation-id': String(conv.id)
            });
            node.addEventListener('click', function () { actions.openConversation(conv.id); });

            var last = conv.last_message || null;
            var preview = last
                ? (last.body || (last.attachments && last.attachments.length
                    ? '📎 ' + last.attachments.map(function (a) { return a.original_name; }).join(', ')
                    : '📎 Attachment'))
                : 'No messages yet';
            var unread = (conv.unread_count || 0) > 0
                ? '<span class="label label-warning conv-unread">' + conv.unread_count + '</span>'
                : '';
            var timeIso = last ? last.created_at : conv.created_at;

            var name = conv.display_name || 'Chat';
            node.innerHTML =
                '<span class="wa-avatar wa-avatar-xs">' + escapeHtml(initials(name)) + '</span>' +
                '<div class="wa-conv-body">' +
                '  <div class="wa-conv-row1">' +
                '    <span class="conv-title">' + escapeHtml(name) + '</span>' +
                '    <span class="conv-time">' + escapeHtml(fmtTime(timeIso)) + '</span>' +
                '  </div>' +
                '  <div class="wa-conv-row2">' +
                '    <span class="conv-preview">' + escapeHtml(preview) + '</span>' + unread +
                '  </div>' +
                '</div>';
            return node;
        },

        conversationList: function () {
            var container = $('#conversation-list');
            if (!container) return;
            container.innerHTML = '';
            var q = $('#conversation-search') ? $('#conversation-search').value.toLowerCase() : '';
            var sorted = state.conversations.slice().sort(function (a, b) {
                var ta = a.last_message ? a.last_message.created_at : a.created_at;
                var tb = b.last_message ? b.last_message.created_at : b.created_at;
                return (tb || '').localeCompare(ta || '');
            });
            var shown = sorted.filter(function (c) {
                return !q || (c.display_name || '').toLowerCase().indexOf(q) !== -1;
            });
            if (!shown.length) {
                container.appendChild(makeEl('div', { class: 'text-muted text-center', text: 'No conversations yet.' }));
                return;
            }
            shown.forEach(function (conv) {
                container.appendChild(render.conversationItem(conv));
            });
        },

        message: function (msg) {
            var mine = (msg.sender && msg.sender.id === MY_IDENTITY_ID) ||
                       (msg.sender_identity_id && msg.sender_identity_id === MY_IDENTITY_ID);
            var wrapper = makeEl('div', { class: 'msg ' + (mine ? 'mine' : 'theirs') });
            var bubble = makeEl('div', { class: 'bubble' });

            var conv = findConversation(state.activeId);
            if (conv && conv.type === 'group' && !mine && msg.sender && msg.sender.name) {
                bubble.appendChild(makeEl('span', { class: 'sender-name', text: msg.sender.name }));
            }

            (msg.attachments || []).forEach(function (a) {
                if ((a.mime_type || '').indexOf('image/') === 0) {
                    bubble.appendChild(makeEl('img', {
                        class: 'img-attachment',
                        src: a.url,
                        alt: a.original_name || 'attachment'
                    }));
                } else {
                    bubble.appendChild(makeEl('a', {
                        class: 'msg-attachment',
                        href: a.url,
                        target: '_blank',
                        text: '📎 ' + (a.original_name || 'file') + ' (' + fmtSize(a.size) + ')'
                    }));
                }
            });

            if (msg.body) {
                bubble.appendChild(makeEl('div', { text: msg.body }));
            }

            var statusHtml = '';
            if (mine) {
                if (msg.id < 0) {
                    statusHtml = ' · sending…';
                } else if (msg.status === 'read') {
                    statusHtml = ' · <span class="wa-tick read">✔✔</span>';
                } else if (msg.status === 'delivered') {
                    statusHtml = ' · <span class="wa-tick">✔✔</span>';
                } else if (msg.status) {
                    statusHtml = ' · <span class="wa-tick">✔</span>';
                }
            }
            var meta = makeEl('span', { class: 'meta' });
            meta.innerHTML = escapeHtml(fmtTime(msg.created_at)) + statusHtml;
            bubble.appendChild(meta);
            wrapper.appendChild(bubble);
            return wrapper;
        },

        thread: function () {
            var container = $('#thread');
            if (!container) return;
            container.innerHTML = '';
            var list = state.messages[state.activeId] || [];
            if (!list.length) {
                container.appendChild(makeEl('div', { class: 'text-muted text-center', text: 'Say hello! 👋' }));
            }
            list.forEach(function (msg) {
                container.appendChild(render.message(msg));
            });
            container.scrollTop = container.scrollHeight;
        },

        header: function (conv) {
            var header = $('#thread-header');
            if (header) header.style.display = '';
            var title = $('#thread-title');
            if (title) title.textContent = conv.display_name || 'Chat';
            var avatar = $('#thread-avatar');
            if (avatar) avatar.textContent = initials(conv.display_name || 'Chat');
            var presence = $('#thread-presence');
            if (presence) presence.innerHTML = '';
        },

        onMessageNew: function (data) {
            if (!data || !data.conversation_id) return;
            upsertMessage(data.conversation_id, data);
            // Received a message -> mark it delivered so the sender sees ✔✔.
            if (data.id > 0 && data.sender_identity_id && data.sender_identity_id !== MY_IDENTITY_ID) {
                api.post('/messages/' + data.id + '/delivered', {}).catch(function () {});
            }
        },

        onMessageStatus: function (data) {
            if (!data || !data.message_id) return;
            var list = state.messages[state.activeId] || [];
            list.forEach(function (msg) {
                if (msg.id === data.message_id && msg.status !== data.status) {
                    msg.status = data.status;
                    render.thread();
                }
            });
        },

        onPresence: function (data) {
            if (!data || data.identity_id === MY_IDENTITY_ID) return;
            if (state.activeId === null) return;
            var conv = findConversation(state.activeId);
            if (!conv || conv.type !== 'direct' || !conv.participants) return;

            var isPeer = conv.participants.some(function (p) {
                return p.identity && p.identity.id === data.identity_id &&
                       p.identity.id !== MY_IDENTITY_ID;
            });
            if (!isPeer) return;

            var dot = $('#thread-presence');
            if (!dot) return;
            if (data.is_online) {
                dot.innerHTML = '<span class="presence-dot online"></span> Online';
            } else {
                dot.innerHTML = '<span class="presence-dot offline"></span> Last seen ' + fmtTime(data.last_seen_at);
            }
        },

        onTyping: function (conversationId, data) {
            if (!data || data.identity_id === MY_IDENTITY_ID) return;
            if (state.activeId !== conversationId) return;
            var indicator = $('#typing-indicator');
            if (!indicator) return;
            if (data.is_typing) {
                indicator.textContent = 'Someone is typing…';
                indicator.style.display = '';
            } else {
                indicator.style.display = 'none';
            }
        }
    };

    /* ---------- Actions ---------- */
    var actions = {
        openConversation: function (id) {
            state.activeId = id;
            var conv = findConversation(id);
            if (!conv) return;

            render.header(conv);
            render.conversationList();

            var composer = $('#composer');
            var thread = $('#thread');
            var empty = $('#thread-empty');
            if (composer) composer.style.display = '';
            if (thread) thread.style.display = '';
            if (empty) empty.style.display = 'none';

            // Presence subscriptions for every member.
            (conv.participants || []).forEach(function (p) {
                if (p.identity && p.identity.id !== MY_IDENTITY_ID) {
                    ably.subscribePresence(p.identity.id);
                }
            });

            // History.
            api.get('/conversations/' + id + '/messages?limit=50').then(function (data) {
                state.messages[id] = data.data || [];
                render.thread();
            }).catch(function () {
                var empty = $('#thread-empty');
                if (empty) {
                    empty.textContent = 'Failed to load messages.';
                    empty.style.display = '';
                }
            });

            // Mark read + clear badge locally.
            api.post('/conversations/' + id + '/read', {}).catch(function () {});
            conv.unread_count = 0;
            render.conversationList();

            // Realtime for this conversation.
            ably.subscribeConversation(id);
            ably.subscribeTyping(id);

            // Header last-seen for direct chats.
            if (conv.type === 'direct') {
                var peer = null;
                (conv.participants || []).forEach(function (p) {
                    if (p.identity && p.identity.id !== MY_IDENTITY_ID) peer = p.identity;
                });
                if (peer) {
                    api.get('/presence/' + peer.id).then(function (data) {
                        if (state.activeId !== conv.id) return;
                        var presence = $('#thread-presence');
                        if (presence) {
                            presence.innerHTML = data.is_online
                                ? '<span class="presence-dot online"></span> Online'
                                : '<span class="presence-dot offline"></span> ' + escapeHtml(data.text || 'Offline');
                        }
                    }).catch(function () {});
                }
            }
        },

        send: function () {
            var conversationId = state.activeId;
            if (conversationId === null) return;

            var input = $('#message-input');
            var body = input.value.trim();
            var files = Array.prototype.slice.call($('#file-input').files).slice(0, 5);
            if (!body && files.length === 0) return;

            var form = new FormData();
            if (body) form.append('body', body);
            files.forEach(function (file) { form.append('files[]', file); });

            var tempId = -Date.now();
            var tempMsg = {
                id: tempId,
                conversation_id: conversationId,
                sender: { id: MY_IDENTITY_ID, name: MY_NAME },
                body: body || null,
                type: files.length ? 'file' : 'text',
                status: 'sent',
                created_at: new Date().toISOString(),
                attachments: files.map(function (file) {
                    return { original_name: file.name, mime_type: file.type || '', size: file.size, url: '' };
                })
            };
            upsertMessage(conversationId, tempMsg);
            render.thread();

            input.value = '';
            clearPendingFiles();

            fetch('/conversations/' + conversationId + '/messages', {
                method: 'POST',
                headers: { 'X-CSRF-TOKEN': api.csrf() },
                body: form
            }).then(function (res) {
                return res.json().catch(function () { return {}; }).then(function (data) {
                    if (!res.ok) throw new Error(data.message || 'Failed to send message');
                    var list = state.messages[conversationId] || [];
                    for (var i = 0; i < list.length; i++) {
                        if (list[i].id === tempId) {
                            list[i] = data.data || data;
                        }
                    }
                    render.thread();
                });
            }).catch(function (err) {
                // Roll back the optimistic message.
                var list = state.messages[conversationId] || [];
                var idx = -1;
                for (var i = 0; i < list.length; i++) {
                    if (list[i].id === tempId) { idx = i; break; }
                }
                if (idx >= 0) {
                    list.splice(idx, 1);
                    render.thread();
                }
                alert('Could not send: ' + err.message);
            });
        },

        attach: function () {
            $('#file-input').click();
        },

        openNewChat: function () {
            modal.open();
        }
    };

    /* ---------- New chat modal ---------- */
    var modal = {
        initialized: false,
        selected: {},

        open: function (defaultType) {
            modal.init();
            modal.reset();
            if (defaultType === 'group') {
                var grp = document.querySelector('input[name="conv-type"][value="group"]');
                if (grp) grp.checked = true;
                var allLabels = document.querySelectorAll('#new-chat-modal .btn-group label');
                Array.prototype.forEach.call(allLabels, function (label) {
                    var input = label.querySelector('input');
                    if (input && input.value === 'group') label.classList.add('active');
                    else if (input) label.classList.remove('active');
                });
                var nameWrap = $('#new-chat-name-wrap');
                if (nameWrap) nameWrap.style.display = '';
            }
            if (window.jQuery) {
                window.jQuery('#new-chat-modal').modal('show');
            } else {
                var el = document.getElementById('new-chat-modal');
                if (el) el.style.display = 'block';
            }
            var input = $('#new-chat-search');
            if (input) input.focus();
        },

        close: function () {
            if (window.jQuery) {
                window.jQuery('#new-chat-modal').modal('hide');
            } else {
                var el = document.getElementById('new-chat-modal');
                if (el) el.style.display = 'none';
            }
        },

        reset: function () {
            modal.selected = {};
            var input = $('#new-chat-search');
            if (input) input.value = '';
            var wrap = $('#new-chat-results');
            if (wrap) wrap.innerHTML = '';
            var sel = $('#new-chat-selected');
            if (sel) { sel.style.display = 'none'; sel.textContent = ''; }
            var nameWrap = $('#new-chat-name-wrap');
            if (nameWrap) nameWrap.style.display = 'none';
        },

        init: function () {
            if (modal.initialized) return;
            modal.initialized = true;

            var modalEl = makeEl('div', { class: 'modal fade', id: 'new-chat-modal', tabindex: '-1' });
            modalEl.innerHTML =
                '<div class="modal-dialog">' +
                '  <div class="modal-content">' +
                '    <div class="modal-header">' +
                '      <button type="button" class="close" data-dismiss="modal">&times;</button>' +
                '      <h4 class="modal-title">New chat</h4>' +
                '    </div>' +
                '    <div class="modal-body">' +
                '      <div class="btn-group" data-toggle="buttons">' +
                '        <label class="btn btn-primary active"><input type="radio" name="conv-type" value="direct" checked> Direct</label>' +
                '        <label class="btn btn-default"><input type="radio" name="conv-type" value="group"> Group</label>' +
                '      </div>' +
                '      <div style="margin-top:12px">' +
                '        <input type="text" id="new-chat-search" class="form-control" placeholder="Search people by name or email…">' +
                '      </div>' +
                '      <div id="new-chat-name-wrap" style="margin-top:8px;display:none">' +
                '        <input type="text" id="new-chat-name" class="form-control" placeholder="Group name">' +
                '      </div>' +
                '      <div id="new-chat-results" style="margin-top:8px;max-height:240px;overflow-y:auto"></div>' +
                '      <div id="new-chat-selected" class="well well-sm" style="margin-top:8px;display:none"></div>' +
                '    </div>' +
                '    <div class="modal-footer">' +
                '      <button type="button" class="btn btn-default" data-dismiss="modal">Cancel</button>' +
                '      <button type="button" class="btn btn-primary" id="new-chat-create">Start chat</button>' +
                '    </div>' +
                '  </div>' +
                '</div>';
            document.body.appendChild(modalEl);

            // Search people (debounced).
            var searchTimer = null;
            $('#new-chat-search').addEventListener('input', function () {
                var q = this.value.trim();
                clearTimeout(searchTimer);
                var wrap = $('#new-chat-results');
                if (!wrap) return;
                if (!q) { wrap.innerHTML = ''; return; }
                searchTimer = setTimeout(function () {
                    api.get('/identities/search?q=' + encodeURIComponent(q) + '&limit=20')
                        .then(function (data) {
                            modal.renderResults(data.data || []);
                        })
                        .catch(function () {
                            wrap.innerHTML = '<div class="text-danger">Search failed.</div>';
                        });
                }, 250);
            });

            // Direct vs group — show the group name field only for groups.
            Array.prototype.forEach.call(document.querySelectorAll('input[name="conv-type"]'), function (radio) {
                radio.addEventListener('change', function () {
                    var nameWrap = $('#new-chat-name-wrap');
                    if (nameWrap) nameWrap.style.display = this.value === 'group' ? '' : 'none';
                });
            });

            // Create conversation.
            $('#new-chat-create').addEventListener('click', function () {
                modal.create();
            });
        },

        renderResults: function (items) {
            var wrap = $('#new-chat-results');
            if (!wrap) return;
            wrap.innerHTML = '';
            if (!items.length) {
                wrap.appendChild(makeEl('div', { class: 'text-muted', text: 'No people found.' }));
                return;
            }
            items.forEach(function (item) {
                var row = makeEl('div', { class: 'new-chat-result', 'data-id': String(item.id) });
                row.innerHTML =
                    '<input type="checkbox" class="new-chat-check" value="' + item.id + '"> ' +
                    '<strong>' + escapeHtml(item.name || ('User #' + item.id)) + '</strong> ' +
                    '<span class="text-muted small">(' + escapeHtml(item.user_type || '') + ')</span>';
                var toggleSelect = function () {
                    var cb = row.querySelector('input');
                    cb.checked = !cb.checked;
                    row.classList.toggle('selected', cb.checked);
                    modal.toggle(item, cb.checked);
                };
                row.addEventListener('click', function (e) {
                    if (e.target.tagName === 'INPUT') return;
                    toggleSelect();
                });
                row.querySelector('input').addEventListener('change', function () {
                    row.classList.toggle('selected', this.checked);
                    modal.toggle(item, this.checked);
                });
                wrap.appendChild(row);
            });
        },

        toggle: function (item, on) {
            if (on) modal.selected[item.id] = item;
            else delete modal.selected[item.id];
            var sel = $('#new-chat-selected');
            if (!sel) return;
            var ids = Object.keys(modal.selected).map(Number);
            var names = ids.map(function (id) { return modal.selected[id].name; });
            sel.textContent = names.length ? 'Selected: ' + names.join(', ') : '';
            sel.style.display = names.length ? '' : 'none';
        },

        create: function () {
            var radio = document.querySelector('input[name="conv-type"]:checked');
            var isGroup = radio && radio.value === 'group';
            var ids = Object.keys(modal.selected).map(Number);
            var payload;
            if (isGroup) {
                var nameInput = $('#new-chat-name');
                var name = nameInput ? nameInput.value.trim() : '';
                if (!name) { alert('Group name is required.'); return; }
                payload = { type: 'group', name: name, participant_identity_ids: ids };
            } else {
                if (ids.length !== 1) {
                    alert('Select exactly one person for a direct chat.');
                    return;
                }
                payload = { type: 'direct', participant_identity_id: ids[0] };
            }
            var btn = $('#new-chat-create');
            if (btn) btn.disabled = true;
            api.post('/conversations', payload).then(function (data) {
                var conv = data.data || data;
                upsertConversation(conv);
                modal.close();
                actions.openConversation(conv.id);
            }).catch(function (err) {
                alert('Could not create conversation: ' + (err.message || 'unknown error'));
            }).finally(function () {
                if (btn) btn.disabled = false;
            });
        }
    };

    /* ---------- Pending file chips ---------- */
    var pendingFiles = [];

    function clearPendingFiles() {
        pendingFiles = [];
        renderPendingFiles();
    }

    function fileIndex(file) {
        return pendingFiles.indexOf(file);
    }

    function renderPendingFiles() {
        var wrap = $('#attachment-list');
        if (!wrap) return;
        wrap.style.display = pendingFiles.length ? '' : 'none';
        wrap.innerHTML = '';
        pendingFiles.forEach(function (file) {
            var holder = makeEl('span');
            var chipText = '📎 ' + escapeHtml(file.name) + ' (' + fmtSize(file.size) + ')';
            var link = makeEl('a', { class: 'remove-file', href: '#', text: ' ×' });
            link.addEventListener('click', function (e) {
                e.preventDefault();
                var idx = fileIndex(file);
                if (idx >= 0) pendingFiles.splice(idx, 1);
                renderPendingFiles();
            });
            var chip = makeEl('span', { class: 'attachment-chip' });
            chip.appendChild(document.createTextNode(chipText + ' '));
            chip.appendChild(link);
            holder.appendChild(chip);
            wrap.appendChild(holder);
        });
    }

    function pendingFilesChanged(fileList) {
        pendingFiles = Array.prototype.slice.call(fileList).slice(0, 5);
        renderPendingFiles();
    }

    /* ---------- Init ---------- */
    function init() {
        presence.init();
        fcm.init();

        var myAvatar = $('#my-avatar');
        if (myAvatar) myAvatar.textContent = initials(MY_NAME);
        var logoutBtn = $('#btn-logout');
        if (logoutBtn) {
            logoutBtn.addEventListener('click', function () {
                var form = document.getElementById('logout-form');
                if (form) form.submit();
            });
        }

        ably.connect().catch(function () {
            var lbl = $('#connection-state');
            if (lbl) {
                lbl.textContent = 'realtime unavailable';
                lbl.className = 'label label-danger';
            }
        });

        api.get('/conversations').then(function (data) {
            state.conversations = data.data || [];
            render.conversationList();
            var params = new URLSearchParams(window.location.search);
            var deepLinkId = params.get('conversation');
            if (deepLinkId && findConversation(parseInt(deepLinkId, 10))) {
                actions.openConversation(parseInt(deepLinkId, 10));
            }
        }).catch(function () {
            var container = $('#conversation-list');
            if (container) {
                container.innerHTML =
                    '<div class="text-danger text-center">Failed to load conversations. ' +
                    '<a href="javascript:location.reload()">Reload</a></div>';
            }
        });

        $('#composer-form').addEventListener('submit', function (e) {
            e.preventDefault();
            actions.send();
        });
        $('#btn-attach').addEventListener('click', function () {
            actions.attach();
        });
        $('#file-input').addEventListener('change', function (e) {
            pendingFilesChanged(e.target.files);
        });
        $('#message-input').addEventListener('input', function () {
            if (state.activeId !== null) {
                typing.onInput(state.activeId);
            }
        });
        $('#btn-new-chat').addEventListener('click', function () {
            modal.open();
        });
        $('#btn-new-group').addEventListener('click', function () {
            modal.open('group');
        });
        $('#conversation-search').addEventListener('input', function () {
            render.conversationList();
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();