<?php

namespace App\Jobs;

use App\Models\InstagramAccount;
use App\Services\Instagram\CommentImport;
use App\Services\Instagram\CommentRealtime;
use App\Services\Instagram\VerificationFailed;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

final class SyncInstagramComments implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 75;

    public function __construct(public int $accountId, public string $epoch, public ?int $mediaId) {}

    public function handle(CommentImport $import): void
    {
        $a = InstagramAccount::where('slot', InstagramAccount::SLOT)->find($this->accountId);
        if (! $a || CommentRealtime::epoch($a) !== $this->epoch) {
            return;
        }
        $key = 'comments:sync:'.$this->epoch;
        $lock = Cache::lock('ig:comments:import:'.$a->id, 600);
        if (! $lock->get()) {
            Cache::put($key, 'busy', 60);
            CommentRealtime::notify($a, 'sync');

            return;
        }
        $state = 'success';
        try {
            Cache::put($key, 'running', 240);
            $media = $a->activeMedia()->when($this->mediaId, fn ($q) => $q->whereKey($this->mediaId))->latest('published_at')->latest('id')->limit(3)->get();
            if ($media->isEmpty()) {
                $state = 'unavailable';
            }
            // Leave headroom for persistence and finish before Redis can retry the job.
            $budget = intdiv(60, max(1, (int) config('services.instagram.timeout')) * max(1, $media->count()));
            if (! $budget) {
                $state = 'unavailable';

                return;
            }
            foreach ($media as $post) {
                try {
                    $result = $import->run($a, $post, true, true, $this->mediaId === null, $budget);
                    if ($result['skipped'] || $result['remaining']) {
                        $state = 'partial';
                    }
                } catch (VerificationFailed $e) {
                    if ($e->reason === 'provider_rejected') {
                        $state = 'partial';

                        continue;
                    }
                    $state = $e->reason === 'rate_limited' ? 'rate_limited' : 'access_denied';
                    break;
                } catch (HttpException $e) {
                    if ($e->getStatusCode() === 502) {
                        $state = 'partial';

                        continue;
                    }
                    $state = 'unavailable';
                    break;
                } catch (Throwable) {
                    $state = 'partial';
                }
            }
        } finally {
            $lock->release();
            Cache::put($key, $state, 3600);
            CommentRealtime::notify($a, 'sync');
        }
    }
}
