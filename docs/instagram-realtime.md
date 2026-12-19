# Instagram Inbox real-time deployment

The feature defaults to off. No database migration or changes to Meta subscriptions, tokens, webhook workers or publishing workers are required. The dashboard reads only the public connection settings from its authenticated conversation list. The public WebSocket key identifies the Reverb application. The app secret is server-only.

## 1. Prepare the releases

Examples use /var/www/aurelis/backend, /usr/bin/php and www-data. Substitute the current release directory, PHP 8.5 executable and existing worker account. Confirm Redis, the PHP Redis client and Supervisor are available. Keep the existing queue retry_after above the 10-second broadcast job timeout. Do not shorten existing worker settings.

In the reviewed dashboard release directory build with a project-compatible Node version.

    npm ci
    npm run build -- --configuration production

Stage the resulting www/ tree for the existing dashboard HTTPS virtual host. Keep the previous backend and dashboard releases available.

## 2. Configure Laravel

Generate three independent values using a password manager or a secure administrative terminal. Run the following separately and put each result directly in the deployment secret store. Never paste results into tickets, logs, source control or frontend environment files.

    openssl rand -hex 12
    openssl rand -hex 16
    openssl rand -hex 32

Use them in order for the ID, public key and secret. Keep APP_KEY and all Instagram settings unchanged.

    INSTAGRAM_REALTIME_ENABLED=false
    REVERB_APP_ID=<generated-id>
    REVERB_APP_KEY=<generated-public-key>
    REVERB_APP_SECRET=<generated-secret>
    REVERB_SERVER_HOST=127.0.0.1
    REVERB_SERVER_PORT=8080
    REVERB_ALLOWED_ORIGINS=admin.aurelis.ae
    REVERB_PUBLIC_HOST=api.aurelis.ae
    REVERB_PUBLIC_PORT=443
    REVERB_PUBLIC_TLS=true

The broadcaster explicitly selects reverb and the redis connection. Preserve BROADCAST_CONNECTION and QUEUE_CONNECTION for unrelated features. For an isolated local stack use the local values in .env.example with different generated credentials. Reverb checks hostnames. Nginx enforces the complete browser Origin below.

In the new backend release, after linking the existing environment and shared storage, run:

    cd /var/www/aurelis/backend
    composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader
    php artisan config:cache
    php artisan route:cache
    php artisan view:cache
    php artisan route:list --path=instagram/inbox/broadcasting
    php artisan queue:restart

## 3. Nginx

Insert these locations in the existing HTTPS server block for api.aurelis.ae. Leave the existing Laravel, signed media, webhook and authentication locations intact. The literal WebSocket endpoint is wss://api.aurelis.ae/app/<public-key>. Do not open 8080 externally.

    location ^~ /app/ {
        if ($http_origin != "https://admin.aurelis.ae") { return 403; }
        proxy_pass http://127.0.0.1:8080;
        proxy_http_version 1.1;
        proxy_set_header Host $host;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection "upgrade";
        proxy_set_header Origin $http_origin;
        proxy_set_header X-Forwarded-Proto https;
        proxy_set_header Cookie "";
        proxy_set_header Authorization "";
        proxy_read_timeout 120s;
        proxy_send_timeout 120s;
        proxy_buffering off;
    }

    location ^~ /apps/ { return 404; }

Keep /api/v1/instagram/inbox/broadcasting/auth on Laravel. Allow wss://api.aurelis.ae in the dashboard connect-src policy if one exists. Validate and reload Nginx.

    sudo nginx -t && sudo systemctl reload nginx

For an explicitly authorized localhost remote development session, the existing Ionic proxy forwards the CSRF-protected POST to Laravel. Echo connects directly over WSS. Temporarily append ,localhost to REVERB_ALLOWED_ORIGINS and replace the origin check above with this exact allowlist. Rebuild configuration and gracefully restart Reverb. Restore the production-only origins after development.

    if ($http_origin !~ "^https://admin[.]aurelis[.]ae$|^http://localhost:8100$") { return 403; }

## 4. Supervisor

Save both programs in /etc/supervisor/conf.d/aurelis-realtime.conf. Use a single Reverb process on this loopback port. The broadcast worker consumes only instagram-broadcasts. Keep normal log rotation and never add --debug in production.

    [program:aurelis-reverb]
    directory=/var/www/aurelis/backend
    command=/usr/bin/php artisan reverb:start --host=127.0.0.1 --port=8080
    user=www-data
    autostart=true
    autorestart=true
    stopasgroup=true
    killasgroup=true
    stopwaitsecs=60
    redirect_stderr=true
    stdout_logfile=/var/www/aurelis/backend/storage/logs/reverb-service.log

    [program:aurelis-instagram-broadcasts]
    directory=/var/www/aurelis/backend
    command=/usr/bin/php artisan queue:work redis --queue=instagram-broadcasts --sleep=1 --tries=3 --timeout=10 --max-time=3600
    user=www-data
    autostart=true
    autorestart=true
    stopasgroup=true
    killasgroup=true
    stopwaitsecs=30
    redirect_stderr=true
    stdout_logfile=/var/www/aurelis/backend/storage/logs/inbox-broadcast-worker.log

Run:

    sudo supervisorctl reread
    sudo supervisorctl update
    sudo supervisorctl status aurelis-reverb aurelis-instagram-broadcasts
    ss -ltn | grep ':8080'

Verify the listener is loopback-only. Activate the staged dashboard release through the existing deployment process. Set INSTAGRAM_REALTIME_ENABLED=true in the server environment and run:

    php artisan config:cache
    php artisan reverb:restart
    php artisan queue:restart
    sudo supervisorctl status aurelis-reverb aurelis-instagram-broadcasts

Supervisor should bring the processes back automatically. Use the same graceful restart commands on later releases. queue:restart also asks existing workers to restart after their current job.

## 5. Smoke tests

1. Open Inbox as an active administrator. Check for HTTP 101 on /app/, a successful credentialed authorization POST and the Live indicator. Check an unauthorized account or staff session cannot subscribe. Confirm /apps/ is inaccessible externally.
2. With an approved test participant, confirm one inbound message reaches two admin sessions. Check the socket event for internal metadata only. Confirm text and attachment data arrive via authenticated REST. Check no sync POST is triggered.
3. Check unread counts, search, conversation ordering and read updates across tabs. Scroll up, preserve a draft and attachment, then receive a message. Verify the jump control. Check desktop, tablet and phone.
4. Disconnect the network briefly and restore it. Check catch-up, no duplicate bubbles, logout cleanup and subscription changes after reconnecting an account. Test an accepted reply and its echo only with explicit permission.
5. Check failed jobs, Redis queue depth and worker logs. A dropped invalidation can require a reconnect, resume or manual refresh. Existing private WebSocket subscriptions are authorized at subscription time. Session denial and logout close the cooperating client. The server does not force-evict a previously authorized arbitrary socket on every session change.

## 6. Rollback

Set INSTAGRAM_REALTIME_ENABLED=false, run php artisan config:cache and php artisan queue:restart. Reload the Inbox and verify REST access. Stop the new processes with sudo supervisorctl stop aurelis-instagram-broadcasts aurelis-reverb. Disable their Supervisor definitions, reread and update Supervisor, remove only the added Nginx locations and run sudo nginx -t && sudo systemctl reload nginx. Restore the previous dashboard and backend releases if needed. Do not flush Redis or change the webhook and publishing queues.

References

- [Laravel Reverb](https://laravel.com/docs/13.x/reverb)
- [Laravel broadcasting](https://laravel.com/docs/13.x/broadcasting)
- [Laravel queues](https://laravel.com/docs/13.x/queues)
