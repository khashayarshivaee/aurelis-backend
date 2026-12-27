# Instagram Comments Manager

## Data and access

Phase 03.6 extends the **undeployed** 2026_12_27_070000 migration. It creates instagram_comments (encrypted username and body, unique media and provider ID, local root references, shared read time and deletion markers) and instagram_comment_actions (operator, target, generation, UUID, keyed fingerprint, outcome and timestamps). Keep APP_KEY stable. Never log request bodies, authorization headers, webhooks or Graph URLs. Check migration status first. A database already running the earlier draft needs a separate additive schema migration and root backfill before upgrading. Never drop populated tables to reapply this migration.

The connected Unified Login account and active media scope every dashboard query. The browser uses local IDs, authenticated asset paths and a generation identifier. Webhooks and imports use the existing encrypted credential. Business identity requires an account ID match or a confirmed reply. Unknown authors are treated as external. Hidden state can be unknown. Provider omissions never delete records.

## REST contract

Base path `/api/v1/instagram/comments`. Use Sanctum session cookies and CSRF protection on POST. Active administrators and staff with dashboard access can read and authorize channels. Only administrators can change shared state, import or moderate. No public registration or token handoff. Limit 90 requests/minute per dashboard user plus narrower limits below.

| Method and suffix | Access | Input and response |
| --- | --- | --- |
| GET / | Both | Optional page (1-based), filter, media_id. Returns data with root previews, counts, meta, generation, can_manage, realtime, sync |
| POST /search | Both | Same parameters plus search in JSON, 1–100 characters, 30/min. Searches root text and author in decrypted batches without a plaintext index. Large collections can be slower |
| GET /{root} | Both | Optional page. Returns data with media, replies oldest first, meta and review |
| GET /sync-status | Both | data.state for the current generation |
| POST /broadcasting/auth | Both | socket_id and channel_name. Reverb authorization, 15/min |
| POST /sync | Admin | Optional local media_id, otherwise newest three active posts. 202 queued, 4/min |
| POST /{root}/read | Admin | Empty JSON. Marks the thread read for the team |
| POST /{id}/reply | Admin | generation, unique client_id UUID and message up to 2,200 characters. Public response to a visible customer root |
| POST /{id}/hide or /unhide | Admin | generation and client_id. Non-business comments with known visibility |
| POST /{id}/delete | Admin | generation, client_id and confirmed=true. Retains a local tombstone |

Lists have 25 items per page with meta.page and meta.has_more. Counts cover active roots in the media scope before search. All includes business roots. Unread counts external roots without a read timestamp. New external replies reset that timestamp. Unanswered excludes business roots and roots with an active business reply. Replied requires an active business reply. Hidden counts hidden roots. Media engagement reflects the last media sync.

Outbound actions share a 15/min limit. Inspect data.status even on HTTP 200. Reusing the same UUID and input returns the recorded result. A successful identical action by that user is also blocked for a minute. A failed action has a sanitized reason. Pending and unknown actions block new writes on the thread. A pending action older than one minute displays as unknown. Check Instagram and the audit record before any intervention. There is no automatic replay, automatic resolution or operator override UI. Escalate ambiguous cases for reviewed reconciliation and retain the audit history. Never clear records to force another send. Handle 401/403/419 for session or permission failures, 404 for inaccessible records, 409 for conflicts, 422 for validation, 429 for limits and 503 for availability.

## Delivery and recovery

Keep Graph v24.0 and the existing Unified Login grants instagram_basic and instagram_manage_comments. Confirm applicable Page access, pages_read_engagement and app review requirements for the actual token with the [Meta comment reference](https://developers.facebook.com/docs/instagram-platform/instagram-graph-api/reference/ig-comment/) and [Instagram management guide](https://developers.facebook.com/docs/business-sdk/common-scenarios/instagram-management). Expanded author, parent, media and reply fields and moderation operations were tested with fixtures only. Provider restrictions still apply. No like, pin, edit, automatic reply or Direct message action.

Continue using the existing signed Instagram webhook. Check the Instagram object's comments field in the [Meta app dashboard](https://developers.facebook.com/docs/graph-api/webhooks/getting-started/webhooks-for-instagram/) separately from account subscribed_apps. Leave messaging fields untouched. No account subscription mutation is included. Signed comments changes deduplicate by account generation and comment ID. The encrypted event is processed asynchronously. Missing details or a missing parent can require a Graph read. Missing active media may need a Content Manager sync. Existing scheduler recovery runs each minute, with up to ten attempts within 24 hours and daily cleanup. Previously ignored payloads cannot be replayed. Repeated comment IDs are not a feed of external edits or deletions. Refresh metadata manually.

After commit, instagram-broadcasts sends comments.changed to private-instagram.comments.{account_id}.{generation} with event ID, account ID and type only. Echo coalesces updates and reloads REST snapshots after reconnect. Use Refresh if offline. Refresh only reads local records. No polling or scheduled historical import.

## Bounded manual import

Run from the backend. Replace 123 with a local media primary key. Commands without --apply preview counts only. These make read-only Graph requests. Apply saves locally and never performs moderation.

```sh
php artisan instagram:comments-import
php artisan instagram:comments-import --media=123
php artisan instagram:comments-import --media=123 --apply
php artisan instagram:comments-import --media=123 --apply --resume
php artisan instagram:comments-import --recent=3
php artisan instagram:comments-import --recent=3 --apply --resume
```

Recent accepts 1–10 active posts and refreshes their first root page plus paginated replies. Individual media mode walks historical root and reply pages. Repeat with --resume while remaining is positive. Preview checkpoints require --resume on the initial preview too. Encrypted checkpoints expire after 24 hours and are separate by generation, post, mode and apply flag. Omitting --resume starts from the head. An account lock prevents overlapping imports. Invalid cursors stop that traversal. Check access and wait out rate limits before continuing. Dashboard Sync resumes automatically on the next explicit click. Partial can mean skipped records or remaining pages. Other states include idle, queued, running, busy, success, rate_limited, unavailable and access_denied.

## Deployment after approval

1. Back up the database and retain both previous releases. Check that the draft migration is pending. Build the dashboard with npm ci and npm run build -- --configuration production. Prepare the backend release with composer install --no-dev --optimize-autoloader.
2. Retain the existing secrets, Reverb configuration, scheduler, Redis cache and queues, INSTAGRAM_WEBHOOK_ENABLED=true, INSTAGRAM_REALTIME_ENABLED=true and INSTAGRAM_API_VERSION=v24.0. No new credentials. Optional INSTAGRAM_COMMENT_REQUESTS=12 caps reads per media from 1 to 12. Dashboard jobs also divide 60 seconds by INSTAGRAM_TIMEOUT and post count. Keep the default 10-second Graph timeout and Redis retry_after above 75 seconds. Leave Inbox recovery settings unchanged.
3. Run php artisan migrate:status, php artisan migrate --force, php artisan config:cache and php artisan route:cache in the backend release. Switch backend releases and run php artisan queue:restart. Retain existing webhook and broadcast workers. Add one dedicated Supervisor program with the actual PHP binary, release path and service user.

```ini
[program:aurelis-instagram-comments]
directory=/path/to/backend/current
command=/usr/bin/php artisan queue:work redis --queue=instagram-comments --sleep=2 --tries=1 --timeout=75 --max-time=3600
user=www-data
numprocs=1
autostart=true
autorestart=true
stopasgroup=true
killasgroup=true
stopwaitsecs=100
redirect_stderr=true
```

4. Run supervisorctl reread, supervisorctl update aurelis-instagram-comments and supervisorctl status aurelis-instagram-comments. Release the dashboard build using the existing static deployment process.
5. Verify with php artisan instagram:webhook-status and the read-only preview command. If separately authorized, php artisan instagram:webhook-status --remote --app-id=APP_ID inspects subscriptions. Check an organically received event, comment counts, staff read-only behavior, proxy thumbnails and Reverb reconnect. Avoid all outbound actions during verification. Use a reviewed manual import for historical gaps.

Rollback by restoring the dashboard, stopping the dedicated worker, restoring the previous backend release, rebuilding its caches and restarting workers. Preserve both tables and queued data. Review pending comment events before letting older webhook recovery code process them. The migration down method drops both tables and is intended only for disposable or verified empty databases. No rollback can undo a public Instagram action.
