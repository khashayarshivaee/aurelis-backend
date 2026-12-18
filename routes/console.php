<?php

use App\Jobs\PublishInstagram;
use App\Publishing\Uploads;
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
