<?php

namespace App\Console\Commands;

use App\Models\InstagramAccount;
use App\Services\Instagram\InstagramWebhooks;
use App\Services\Instagram\WebhookSubscriptions;
use Illuminate\Console\Command;
use Throwable;

class InstagramWebhookSubscribe extends Command
{
    protected $signature = 'instagram:webhook-subscribe {--app-id= : Unified Login application ID} {--apply : Explicitly authorize this subscription}';

    protected $description = 'Add Instagram messaging webhook subscriptions without removing existing fields';

    public function handle(WebhookSubscriptions $subscriptions): int
    {
        $this->line('Fields: '.implode(', ', WebhookSubscriptions::FIELDS));
        if (! $this->option('apply') || ! InstagramWebhooks::configured()) {
            $this->error('Requires a configured webhook, --app-id and --apply.');

            return self::FAILURE;
        }
        try {
            $account = InstagramAccount::where('slot', InstagramAccount::SLOT)->firstOrFail();
            $subscriptions->subscribe($account, (string) $this->option('app-id'));
        } catch (Throwable) {
            $this->error('Subscription not confirmed. Check remote status before retrying.');

            return self::FAILURE;
        }
        $this->info('Messaging subscription confirmed.');

        return self::SUCCESS;
    }
}
