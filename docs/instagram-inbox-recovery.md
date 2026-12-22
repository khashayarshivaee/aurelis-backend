# Instagram Inbox recovery

## Retention and ownership

The webhook ledger stores encrypted normalized message data. Processing clears the payload on success, permanent rejection, obsolete connection or exhaustion. The existing minute task expires remaining work after 24 hours. The daily cleanup removes ledger entries older than 30 days. These limits depend on the scheduler running. Inbox history is independent of ledger cleanup.

Workers attempt a message at most ten times. Retry delays start at 30 seconds, double up to two hours and include up to 15 seconds of jitter. Provider cooldowns take precedence. An unresolved participant can use a targeted request and up to five pages of 50 conversations. Completed mapping scans are encrypted in cache for 45 seconds. Ambiguous matches stay unresolved. A cleared payload cannot be replayed.

## Operator workflow

Run these commands only on an authorized system with the intended Unified Login connection. The comparison makes provider reads. The default preview writes no application records or jobs. Adding --resume retains an encrypted temporary preview checkpoint separate from apply progress. Use the same options when resuming. Check the scan status and stop reason before each retry.

    php artisan instagram:webhook-status
    php artisan instagram:inbox-reconcile --resume --limit=50

Review each preview batch. After approval, apply uses a separate checkpoint. Follow the same stop rules below.

    php artisan instagram:inbox-reconcile --apply --resume --limit=50

For a single known conversation, use --conversation with its local integer ID. Omit --resume to start a fresh pass. A complete pass covers only accessible data. The command reads up to 60 requests per historical batch and uses the existing 20-message window per thread. Counters describe this invocation. A resumed thread can appear in multiple batches. Recheck with a fresh preview. Local-only threads remain intact. Historical inserts are excluded from unread calculations and do not create read receipts. New Requests reflects only recorded history and local acceptance.

## Reading a resumable scan

Start with the preview command above, including --resume, to continue a previously saved checkpoint. Existing encrypted checkpoints default to zero prior deferrals. Keep the same connection and cache. Do not print checkpoint contents or provider responses.

- **Incomplete** means the pass stopped before reaching the end. A batch limit or request_budget stop is a normal boundary. Resume later with the same command. A cooldown, rate_limited or provider_circuit_open stop requires waiting for provider access to recover. Avoid tight retry loops.
- **Partial with unresolved conversations** means discovery reached its bound but work could not be verified. If deferred is positive, resume later. If deferred is zero, review invalid or exhausted records before starting another pass. A terminal checkpoint is cleared, so invoking --resume again starts a new scan. Never automate retries based solely on exit status.
- **Complete within accessible window** and **recent window only** cover the indicated scope. Neither proves that all historical messages are available.

The command returns nonzero on a global failure or outstanding unresolved work. A clean batch boundary may exit zero with an incomplete scan. Counters for examined, matched, missing, recovered, unresolved and provider_failures describe this invocation. Examined includes attempts interrupted while reading messages. Unresolved counts individual conversation failures in this invocation. Do not sum repeated attempts as unique threads.

Deferred counts queued retries, including retries pending from an earlier batch. Exhausted counts conversations that reached three failed attempts in the scan. Outstanding combines deferred, exhausted and invalid records across resumed batches. Remaining includes pending and deferred rows, with additional pages indicated separately. Terminal invalid and exhausted records are excluded from remaining.

## Failure handling

- invalid_data covers invalid identifiers, timestamps and mismatched participants. The record is skipped and counted. Previously committed valid pages remain intact.
- invalid_message_page and message_cursor_stalled defer only the affected thread and restart its message pagination on retry. Repeated cursors and pages with no new IDs cannot spin. Existing provider message IDs prevent duplicate imports.
- conversation_rejected and incomplete_response on message retrieval defer that thread with its own progress. Rejection does not establish deletion or loss of permission. Other conversations proceed first. Retry passes begin on a later invocation, at most twice after the initial failure. Three consecutive ambiguous thread failures pause the batch.
- provider_unavailable during message retrieval defers the thread and immediately stops further requests. Retry-After cooldowns apply to previews and imports. Failures during verification or discovery, including invalid_conversation_page, interrupt the scan without skipping work.
- authentication_failed, permission_denied, connection_unavailable, account_mismatch and generation_changed require connection review. Never reuse checkpoints across credentials. Investigate unexpected_failure before resuming.

Only aggregate categories should be shared for troubleshooting. No additional polling or automatic historical import is required.

## Scheduler

Keep INSTAGRAM_INBOX_RECOVERY_ENABLED=false until the baseline comparison and manual import are reviewed. Enabling it runs the recent command in the background through the existing scheduler. The default interval is 15 minutes (supported values 5, 10, 15, 20, 30), with 12 requests and 25 eligible conversations per invocation. Settings are in .env.example. Rebuild the configuration cache after a change and check php artisan schedule:list.

The recent pass checks a two-hour window across the head page and one rotating page. It overlaps the prior successful start by five minutes. Older recovered messages remain historical. A busy or delayed account can exceed these bounds. Use a manual comparison for gaps. Checkpoints are generation-specific, expire after 24 hours of inactivity for manual history or two hours for recent work, and may be evicted earlier. Losing one restarts discovery safely. Never flush shared cache to reset recovery.
