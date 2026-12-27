<?php

namespace App\Console\Commands;

use App\Models\InstagramAccount;
use App\Services\Instagram\InstagramCredentials;
use App\Services\Instagram\InstagramWebhooks;
use App\Services\Instagram\WebhookSubscriptions;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class InstagramWebhookStatus extends Command
{
    protected $signature = 'instagram:webhook-status {--remote : Check the account subscription} {--app-id= : Unified Login application ID}';

    protected $description = 'Show safe Instagram webhook diagnostics';

    public function handle(WebhookSubscriptions $subscriptions): int
    {
        $config = config('services.instagram.webhook');
        $this->line('Enabled: '.($config['enabled'] ? 'yes' : 'no'));
        foreach (['secret', 'verify_token'] as $name) {
            $this->line($name.': '.(filled($config[$name]) ? 'configured' : 'missing'));
        }
        $this->line('Queue: '.$config['queue']);
        $a = InstagramAccount::where('slot', InstagramAccount::SLOT)->first();
        $this->line('Connected: '.(InstagramWebhooks::connected($a) ? 'yes' : 'no'));
        if (! $a) {
            return self::FAILURE;
        }
        $obsolete = DB::table('instagram_webhook_events')->where('instagram_account_id', $a->id)
            ->where('generation', '!=', $a->inboxGeneration())->where('error', 'account_mismatch')->count();
        $this->line('Obsolete connection failures: '.$obsolete);
        $events = DB::table('instagram_webhook_events')->where('instagram_account_id', $a->id)->where('generation', $a->inboxGeneration());
        $counts = (clone $events)->selectRaw('status,count(*) as total')->groupBy('status')->pluck('total', 'status');
        foreach (['pending', 'queued', 'processing', 'processed', 'failed', 'ignored'] as $status) {
            $this->line($status.': '.($counts[$status] ?? 0));
        }
        $this->line('Last received UTC: '.($events->max('received_at') ?? 'never'));
        $this->line('Last processed UTC: '.((clone $events)->where('status', 'processed')->max('processed_at') ?? 'never'));
        foreach ((clone $events)->whereNotNull('error')->selectRaw('error,count(*) as total,max(received_at) as last_received')->groupBy('error')->get() as $row) {
            $this->line($row->error.': '.$row->total.' last received UTC: '.$row->last_received);
        }
        $comments = DB::table('instagram_webhook_events')->where('instagram_account_id', $a->id)
            ->where('generation', InstagramCredentials::generation($a))->where('type', 'comments');
        foreach ($comments->selectRaw('status,count(*) as total')->groupBy('status')->get() as $row) {
            $this->line('Comments '.$row->status.': '.$row->total);
        }
        if ($this->option('remote')) {
            try {
                $inspection = $subscriptions->inspection($a, (string) $this->option('app-id'));
                $fields = $inspection['fields'];
                $this->line($inspection['status'] === 'confirmed' ? 'Application identity confirmed' : ($fields ? 'Fields observed, application identity unverified' : 'Subscription missing'));
                $this->line('Subscription: '.($fields ? implode(', ', $fields) : 'none'));
            } catch (Throwable) {
                $this->error('Could not verify subscriptions. Check --app-id, account access and API version.');

                return self::FAILURE;
            }
        }

        return self::SUCCESS;
    }
}
