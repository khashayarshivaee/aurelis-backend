# Instagram Inbox recovery

## Retention and ownership

The webhook ledger stores encrypted normalized message data. Processing clears the payload on success, permanent rejection, obsolete connection or exhaustion. The existing minute task expires remaining work after 24 hours. The daily cleanup removes ledger entries older than 30 days. These limits depend on the scheduler running. Inbox history is independent of ledger cleanup.

Workers attempt a message at most ten times. Retry delays start at 30 seconds, double up to two hours and include up to 15 seconds of jitter. Provider cooldowns take precedence. An unresolved participant can use a targeted request and up to five pages of 50 conversations. Completed mapping scans are encrypted in cache for 45 seconds. Ambiguous matches stay unresolved. A cleared payload cannot be replayed.

## Operator workflow

Run these commands only on an authorized system with the intended Unified Login connection. The comparison makes provider reads. The default preview writes no application records or jobs. Adding --resume retains an encrypted temporary preview checkpoint separate from apply progress. Use the same options on each invocation until the scan finishes.

    php artisan instagram:webhook-status
    php artisan instagram:inbox-reconcile --resume --limit=50

Review each batch. With approval, run the following repeatedly until complete, allowing any reported cooldown to expire.

    php artisan instagram:inbox-reconcile --apply --resume --limit=50

For a single known conversation, use --conversation with its local integer ID. Omit --resume to start a fresh pass. A complete pass covers only accessible data. The command reads up to 60 requests per historical batch and uses the existing 20-message window per thread. Counters describe this invocation. A resumed thread can appear in multiple batches. Recheck with a fresh preview. Local-only threads remain intact. Historical inserts are excluded from unread calculations and do not create read receipts. New Requests reflects only recorded history and local acceptance.

## Scheduler

Keep INSTAGRAM_INBOX_RECOVERY_ENABLED=false until the baseline comparison and manual import are reviewed. Enabling it runs the recent command in the background through the existing scheduler. The default interval is 15 minutes (supported values 5, 10, 15, 20, 30), with 12 requests and 25 eligible conversations per invocation. Settings are in .env.example. Rebuild the configuration cache after a change and check php artisan schedule:list.

The recent pass checks a two-hour window across the head page and one rotating page. It overlaps the prior successful start by five minutes. Older recovered messages remain historical. A busy or delayed account can exceed these bounds. Use a manual comparison for gaps. Checkpoints are generation-specific, expire after 24 hours of inactivity for manual history or two hours for recent work, and may be evicted earlier. Losing one restarts discovery safely. Never flush shared cache to reset recovery.
