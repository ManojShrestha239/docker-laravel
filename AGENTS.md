# Agent Guide: Scalable Chat System (Laravel + Bootstrap 3 + Ably + FCM)

## Project Overview

Build a robust, scalable, and optimized chat system that supports:

- 1-to-1 chats between dashboard users and mobile users (all combinations)
- Group chats (multiple dashboard and mobile users)
- Permanent message history
- Real-time delivery using Ably
- FCM push notifications to both mobile and dashboard (web) clients
- File attachments (up to 5 files per message, each ≤25MB)
- Read receipts (sent/delivered/read), typing indicators, presence (online/offline, last seen)

The system is built with Laravel (backend), Bootstrap 3 + vanilla JavaScript (frontend), MySQL, Docker for local development, Ably for real-time, and FCM for push notifications.

## Tech Stack

- **Backend:** Laravel (latest stable), PHP 8.2+
- **Frontend:** Bootstrap 3, vanilla JavaScript (no framework)
- **Database:** MySQL (latest)
- **Real-time:** Ably (WebSocket-based)
- **Push Notifications:** Firebase Cloud Messaging (FCM)
- **Authentication:** Session-based for dashboard (`web.php`), JWT for mobile (`api.php`)
- **Local Environment:** Docker (PHP-FPM, Nginx, MySQL, PhpMyAdmin, Node, Cloudflared tunnel)
- **Caching:** No external cache (Redis/Memcached). Use database cache only if unavoidable. No queues.

## Core Requirements

### Chat Types

- dashboard ↔ dashboard
- dashboard ↔ mobileuser
- mobileuser ↔ dashboard (same as above, direction agnostic)
- mobileuser ↔ mobileuser
- Group chat: any user (dashboard or mobile) can create, multiple of both types can participate.

### User Identity Mapping

- Dashboard users stored in `users` table.
- Mobile users stored in `mobileusers` table.
- Use a `chat_identities` table to map both user types to a unified `identity_id`.
- All messages reference `sender_id` and `receiver_id` from `chat_identities`, not original user tables.

### Message Persistence

- Messages stored permanently (like WhatsApp).
- Support text and file attachments.

### Real-time Delivery (Ably)

- All chat events (new message, read receipt, typing indicator, presence) are published to Ably channels.
- Clients subscribe to relevant channels to receive updates instantly.
- Ably key must be stored in `.env`, never hardcoded.

### FCM Push Notifications

- Send FCM notification to the **receiver** (mobile or dashboard) for every new message, regardless of online/offline status.
- Dashboard clients use web push (FCM for web) via service worker.
- Mobile clients use native FCM.

### File Attachments

- Support any file type (excel, image, pdf, doc, video, etc.).
- Max 5 files per message.
- Each file max 25 MB.
- Store files in Laravel storage (local disk for dev, S3 for prod) and metadata in DB.

### Read Receipts

- Statuses: `sent`, `delivered`, `read`.
- Update receipt status in DB and broadcast via Ably.

### Typing Indicators

- Broadcast ephemeral typing events via Ably (not stored in DB).

### Presence

- Online/offline status and `last_seen` timestamp for both dashboard and mobile users.
- Track via Ably Presence or custom DB update on connect/disconnect.

## Architecture Decisions

- **Unified Identity:** `chat_identities` table avoids polymorphic complexity and keeps queries index-friendly.
- **No Queues:** Process FCM sends and file uploads synchronously in the request lifecycle. (In production, queues would be preferred, but constraint is no queues.)
- **Database Cache Only:** If caching is needed, use a `cache` table with `key`, `value`, `expires_at`. Prefer avoiding cache entirely.
- **Service Layer Pattern:** All business logic in service classes. Controllers remain thin.
- **Form Request Validation:** All incoming data validated via Form Request classes.
- **API Resources:** Transform models to JSON with API Resource classes.
- **Strict Type Declarations:** Use `declare(strict_types=1);` in all PHP files and type-hint parameters and returns.

## Database Schema (Key Tables)

### chat_identities

- `id` (PK)
- `user_type` (enum: 'dashboard', 'mobile')
- `user_id` (unsigned bigint)
- `identity_hash` (unique, optional)
- `created_at`, `updated_at`
- Indexes: `(user_type, user_id)` unique

### conversations

- `id` (PK)
- `type` (enum: 'direct', 'group')
- `name` (nullable, for groups)
- `created_by_identity_id` (FK to chat_identities)
- `created_at`, `updated_at`

### conversation_participants

- `id` (PK)
- `conversation_id` (FK)
- `identity_id` (FK)
- `joined_at`, `left_at` (nullable)
- `role` (enum: 'member', 'admin') for groups
- `last_read_at` (timestamp, for read receipts)
- Unique: `(conversation_id, identity_id)`

### messages

- `id` (PK)
- `conversation_id` (FK)
- `sender_identity_id` (FK to chat_identities)
- `receiver_identity_id` (FK to chat_identities, nullable for group)
- `body` (text, nullable)
- `type` (enum: 'text', 'file')
- `status` (enum: 'sent', 'delivered', 'read')
- `created_at`, `updated_at`
- Indexes: `(conversation_id, created_at)`, `(sender_identity_id)`, `(receiver_identity_id)`

### message_attachments

- `id` (PK)
- `message_id` (FK)
- `file_path` (string)
- `original_name` (string)
- `mime_type` (string)
- `size` (bigint)
- `created_at`

### fcm_tokens

- `id` (PK)
- `identity_id` (FK)
- `token` (string)
- `device_type` (enum: 'web', 'android', 'ios')
- `created_at`, `updated_at`
- Index: `identity_id`

### presence

- `identity_id` (PK)
- `is_online` (boolean)
- `last_seen_at` (timestamp)
- `updated_at`

### cache (optional, if needed)

- `key` (PK)
- `value` (text)
- `expires_at` (timestamp)

## Real-time Communication (Ably)

### Channel Structure

- **Direct Chats:** `private-chat-{conversationId}` (private channel, uses Ably token auth)
- **Group Chats:** `private-group-{conversationId}`
- **Presence:** `presence-{conversationId}` for participant presence in a conversation, or global `presence-user-{identityId}` for individual online status.
- **Typing:** `typing-{conversationId}` (ephemeral, no history)
- **Read Receipts:** included in message channel events or separate `receipts-{conversationId}` channel.

### Ably Token Authentication

- Generate Ably token on Laravel backend using Ably SDK, return to client.
- Client uses token to subscribe to private channels.
- Ably capabilities should be configured as per provided list (see Environment Variables).

### Event Payloads

- **New Message:** `{ id, conversation_id, sender_identity_id, body, type, attachments: [], status: 'sent', created_at }`
- **Message Status Update:** `{ message_id, status }`
- **Typing:** `{ identity_id, is_typing }`
- **Presence Change:** `{ identity_id, is_online, last_seen_at }`

## Push Notifications (FCM)

- **Receiver-based:** For every new message, send FCM notification to the receiver's device(s) using tokens stored in `fcm_tokens`.
- **Dashboard (Web) FCM:** Use service worker and FCM Web SDK. Store the web push token in `fcm_tokens` with `device_type='web'`.
- **Mobile FCM:** Tokens from Android/iOS SDKs, stored similarly.
- **Synchronous Send:** Since no queues, send FCM notification right after saving the message (and after broadcasting via Ably). Handle failures gracefully (log, but don't fail the request).
- **Notification Payload:** Include minimal info: `title`, `body`, `conversation_id`, `message_id`, and maybe sender name.

## File Attachments

- Upload via Laravel `store()` method to local disk (`storage/app/public`) for dev, S3 for prod.
- Validate: count ≤5, each size ≤25MB, any MIME allowed.
- Store file metadata in `message_attachments` linked to message.
- Generate public URLs for access (or signed URLs if private).

## Authentication & Routes

### Dashboard (web.php, session auth)

- All routes require auth.
- Serve dashboard SPA (Bootstrap 3 + vanilla JS).
- Handle FCM token registration endpoint.

### Mobile API (api.php, JWT auth)

- All routes require JWT (use `tymon/jwt-auth` or Laravel Sanctum).
- Return JSON via API Resources.

### Common Endpoints

- Create/get conversations
- Send message (text or file)
- Get messages list (paginated)
- Mark message as delivered/read
- Typing indicator endpoint (publish to Ably)
- Presence update endpoint
- Register FCM token

## Code Structure

- **Models:** `app/Models/` with relationships.
- **Services:** `app/Services/` (e.g., `ChatService`, `MessageService`, `PresenceService`, `FcmService`, `AblyService`).
- **Form Requests:** `app/Http/Requests/` for all POST/PATCH endpoints.
- **API Resources:** `app/Http/Resources/` for JSON transformation.
- **Controllers:** `app/Http/Controllers/` thin, call services.
- **Migrations:** `database/migrations/`.
- **Seeders:** for initial test data.
- **Strict Types:** Add `declare(strict_types=1);` at top of all PHP files. Type-hint all method parameters and return types.

## Docker Local Development

Provide Docker environment:

- `Dockerfile` (PHP-FPM with required extensions)
- `docker-compose.yml` (nginx, php, mysql, phpmyadmin, node, cloudflared)
- `nginx.conf`, `.dockerignore`, `php.ini`, `mysql.init`, `phpmyadmin.conf`
- `.env.docker` for secure environment variables
- `setup.sh` script: checks if Laravel project exists; if not, runs `composer create-project laravel/laravel .`

## SDLC Workflow

1. **Requirements:** Clarify any missing details (ask one question at a time).
2. **Design:** Plan DB schema, Ably channels, FCM integration, UI components.
3. **Build:** Implement migrations, models, services, controllers, routes, views.
4. **Test:** Unit/feature tests for key flows (message send, receipt, file upload).
5. **Deploy:** Local Docker for development; production considerations separately.
6. **Maintain:** Monitor, optimize indexes, refactor.

## Environment Variables

Store in `.env` (or `.env.docker` for Docker):

```
ABLY_KEY=Hg0MJw.2deyUQ:_ykB2ZBn1tS3CMDlrlhmA-OAGXeSAjqJIZH_UdBeFkE
FCM_SERVER_KEY=...
FCM_SENDER_ID=...
DB_CONNECTION=mysql
...
```

**Never hardcode keys in code.**

## Ably Capabilities

The Ably key must have the following capabilities enabled:

- Messages: Publish, Subscribe, History, Channel Metadata, Message Update Own, Message Update Any, Elevated, Message Delete Own, Message Delete Any, Elevated, Annotation Publish, Annotation Subscribe
- Presence: Presence
- LiveObjects: Object Subscribe, Object Publish
- Push Notifications: Push Subscribe, Push Admin, Elevated
- Statistics: Statistics
- Privileged headers: Privileged Headers, Elevated

## Important Constraints

- **No external cache service** (Redis, Memcached). Only DB cache if absolutely necessary.
- **No queues** – do not use Laravel queues or background jobs.
- **No frontend framework** – use vanilla JS + Bootstrap 3 only.
- **Solo developer** – keep architecture simple, avoid over-engineering.
- **All code must have type declarations** and use service layers/form requests/resources.

Follow this guide when assisting with the project. Always start with a single clarifying question, then proceed step-by-step.
