<?php

use App\Jobs\PublishInstagram;
use App\Publishing\Uploads;
use App\Services\CrmReminders;
use App\Services\Instagram\AutomaticSync;
use App\Services\Instagram\InboxReplies;
use App\Services\Instagram\InstagramWebhooks;
use App\Services\Instagram\ReplyMedia;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::call(fn () => PublishInstagram::recover())->name('publishing:recover')->everyMinute()->withoutOverlapping(5);
Schedule::call(fn () => app(Uploads::class)->cleanup())->name('publishing:cleanup')->daily()->withoutOverlapping(60);
Schedule::call(fn () => app(ReplyMedia::class)->cleanup())->name('instagram:reply-cleanup')->everyFiveMinutes()->withoutOverlapping(10);
Schedule::call(fn () => InboxReplies::recover())->name('instagram:reply-recovery')->everyMinute()->withoutOverlapping(5);
Schedule::call(fn () => app(InstagramWebhooks::class)->recover())->name('instagram:webhooks-recover')->everyMinute()->withoutOverlapping(5);
Schedule::call(fn () => app(InstagramWebhooks::class)->cleanup())->name('instagram:webhooks-cleanup')->daily()->withoutOverlapping(30);

if (config('services.crm_reminders.enabled')) {
    Schedule::call(fn () => app(CrmReminders::class)->generate())
        ->name('crm:reminders')->everyFiveMinutes()->withoutOverlapping(10);
}

$recovery = config('services.instagram.recovery');
if ($recovery['enabled']) {
    $interval = in_array($recovery['interval'], [5, 10, 15, 20, 30], true) ? $recovery['interval'] : 15;
    Schedule::command('instagram:inbox-reconcile --apply --recent --resume --limit='.max(1, min(50, $recovery['batch'])))
        ->cron("*/$interval * * * *")->withoutOverlapping(10)->runInBackground();
}

$sync = config('services.instagram.sync');
if ($sync['enabled']) {
    $full = Schedule::call(fn () => app(AutomaticSync::class)->dispatch('full'))
        ->name('instagram:sync-full')->timezone('UTC')->cron($sync['full'])->withoutOverlapping(10);
    Schedule::call(fn () => app(AutomaticSync::class)->dispatch('incremental'))
        ->name('instagram:sync-incremental')->timezone('UTC')->cron($sync['incremental'])
        ->skip(fn () => $full->isDue(app()))->withoutOverlapping(10);
    foreach (['account', 'insights'] as $mode) {
        Schedule::call(fn () => app(AutomaticSync::class)->dispatch($mode))
            ->name("instagram:sync-$mode")->timezone('UTC')->cron($sync[$mode])->withoutOverlapping(10);
    }
}
