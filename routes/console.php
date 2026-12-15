<?php

use App\Jobs\PublishInstagram;
use App\Publishing\Uploads;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::call(fn () => PublishInstagram::recover())->name('publishing:recover')->everyMinute()->withoutOverlapping(5);
Schedule::call(fn () => app(Uploads::class)->cleanup())->name('publishing:cleanup')->daily()->withoutOverlapping(60);
