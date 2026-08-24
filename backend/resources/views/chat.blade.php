<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Chat</title>
    <link rel="stylesheet" href="{{ asset('vendor/css/bootstrap.min.css') }}">
    <link rel="stylesheet" href="{{ asset('css/chat.css') }}">
    @if (config('services.fcm.sender_id'))
        {{-- Firebase web push — loaded only when FCM is configured --}}
        <script src="https://www.gstatic.com/firebasejs/9.23.0/firebase-app-compat.js"></script>
        <script src="https://www.gstatic.com/firebasejs/9.23.0/firebase-messaging-compat.js"></script>
        <script>
            window.FIREBASE_CONFIG = {
                apiKey: @json(config('services.fcm.api_key')),
                appId: @json(config('services.fcm.app_id')),
                vapidKey: @json(config('services.fcm.vapid_key')),
                projectId: @json(config('services.fcm.project_id')),
                senderId: @json(config('services.fcm.sender_id'))
            };
        </script>
    @endif
</head>
<body>
    <div id="app" class="wa-app" data-user-name="{{ $userName }}" data-identity-id="{{ $identityId ?? '' }}">

        {{-- ===== Sidebar (conversations) ===== --}}
        <aside class="wa-sidebar">
            <header class="wa-sidebar-header">
                <span class="wa-avatar wa-avatar-sm" id="my-avatar"></span>
                <div class="wa-sidebar-title">
                    <strong>{{ $userName }}</strong>
                </div>
                <div class="wa-sidebar-actions">
                    <button type="button" class="wa-icon-btn" id="btn-new-chat"
                            title="New chat"><span class="glyphicon glyphicon-comment"></span></button>
                    <button type="button" class="wa-icon-btn" id="btn-new-group"
                            title="New group"><span class="glyphicon glyphicon-th-large"></span></button>
                    <button type="button" class="wa-icon-btn" id="btn-logout"
                            title="Log out"><span class="glyphicon glyphicon-log-out"></span></button>
                </div>
            </header>

            <div class="wa-search">
                <span class="glyphicon glyphicon-search wa-search-icon"></span>
                <input type="text" id="conversation-search" class="form-control"
                       placeholder="Search or start a new chat" autocomplete="off">
            </div>

            <div class="wa-list-header">Chats</div>
            <div id="conversation-list" class="wa-conv-list">
                <div class="wa-list-empty text-muted">Loading conversations…</div>
            </div>

            <footer class="wa-sidebar-footer">
                <span id="connection-state" class="wa-conn">connecting…</span>
            </footer>
        </aside>

        {{-- ===== Main chat pane ===== --}}
        <main class="wa-main">
            <header class="wa-chat-header" id="thread-header" style="display:none;">
                <span class="wa-avatar wa-avatar-sm" id="thread-avatar"></span>
                <div class="wa-chat-meta">
                    <strong id="thread-title"></strong>
                    <span id="thread-presence" class="wa-presence"></span>
                </div>
                <span id="thread-unread" class="wa-unread" style="display:none;"></span>
            </header>

            <div id="thread" class="wa-thread">
                <div class="wa-thread-empty" id="thread-empty">
                    Select a chat to start messaging
                </div>
            </div>

            <div id="composer" class="wa-composer" style="display:none;">
                <form id="composer-form">
                    <div class="wa-composer-row">
                        <button type="button" class="wa-icon-btn" id="btn-attach"
                                title="Attach files (up to 5, 25MB each)">
                            <span class="glyphicon glyphicon-paperclip wa-attach-icon"></span>
                        </button>
                        <input type="file" id="file-input" multiple style="display:none;">
                        <input type="text" id="message-input" class="form-control wa-input"
                               placeholder="Type a message" autocomplete="off">
                        <button type="submit" class="wa-send-btn" id="btn-send"
                                title="Send"><span class="glyphicon glyphicon-send"></span></button>
                    </div>
                    <div id="attachment-list" class="attachment-list" style="display:none;"></div>
                    <div id="typing-indicator" class="typing-indicator wa-typing" style="display:none;"></div>
                </form>
            </div>
        </main>
    </div>

    <form method="POST" action="{{ route('logout') }}" id="logout-form" style="display:none;">@csrf</form>

    <script src="{{ asset('vendor/js/jquery.min.js') }}"></script>
    <script src="{{ asset('vendor/js/bootstrap.min.js') }}"></script>
    <script src="{{ asset('vendor/js/ably.min.js') }}"></script>
    <script src="{{ asset('js/chat.js') }}?v={{ filemtime(public_path('js/chat.js')) }}"></script>
</body>
</html>
