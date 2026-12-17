<?php

namespace App\Publishing;

use App\Jobs\PublishInstagram;
use App\Models\InstagramAccount;
use App\Models\InstagramPublication;
use App\Models\User;
use App\Services\Instagram\InstagramCredentials;
use App\Services\Instagram\MediaSync;
use App\Services\Instagram\VerificationFailed;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

final class Publisher
{
    public function __construct(private PublishingApi $api, private MediaSync $sync) {}

    public function step(int $id): void
    {
        $p = DB::transaction(function () use ($id): ?InstagramPublication {
            $p = InstagramPublication::whereKey($id)->whereIn('status', ['scheduled', 'queued', 'processing'])->where('next_step_at', '<=', now())->lockForUpdate()->first();
            if (! $p) {
                return null;
            }
            if ($p->status !== 'processing') {
                $p->status = 'processing';
                $p->started_at = now();
                $p->attempt++;
                $p->record('started');
            }

            return $p;
        });
        if (! $p) {
            return;
        }
        if ($p->publish_requested_at) {
            $this->review($p);

            return;
        }
        $a = $p->account;
        if (! $a || ! $this->matches($p, $a)) {
            $this->fail($p, 'Check the account and publishing administrator access.');

            return;
        }
        if ($p->started_at->lt(now()->subHour())) {
            $this->fail($p, 'Processing window expired. Check media and retry.');

            return;
        }
        try {
            $this->advance($p, $a);
        } catch (Throwable $e) {
            $storyRejected = InstagramCredentials::facebookGraph($a) && $p->type === 'story' && $e instanceof VerificationFailed
                && in_array($e->reason, ['permission_denied', 'provider_rejected'], true);
            if ($p->publish_requested_at) {
                $this->review($p, $storyRejected);

                return;
            }
            if ($e instanceof HttpException && $e->getStatusCode() === 422) {
                $this->fail($p, $e->getMessage());

                return;
            }
            if ($storyRejected) {
                $this->fail($p, 'Instagram rejected this Story. Check Business account eligibility, publishing permissions and the original media.');

                return;
            }
            if ($e instanceof VerificationFailed) {
                $this->fail($p, match ($e->reason) {
                    'permission_denied' => 'Instagram denied publishing access. Check the publishing permissions.',
                    'token_expired', 'token_rejected' => 'Instagram could not authorize this account. Reconnect before retrying.',
                    default => 'Instagram rejected this request. Check the original file and caption against Instagram’s publishing requirements.',
                });

                return;
            }
            if (++$p->failures <= 3) {
                $this->later($p, 30 * 2 ** ($p->failures - 1), 'backoff');

                return;
            }
            $this->fail($p, 'Unable to process media. Check the service and retry.');
        }
    }

    private function matches(InstagramPublication $p, InstagramAccount $a): bool
    {
        $authorizer = $p->events()->whereIn('action', ['publish', 'schedule', 'retry'])->value('actor_id');

        return $a->connectionStatus() === 'connected'
            && InstagramPublication::connected($a)->whereKey($p->id)->exists()
            && $authorizer && User::find($authorizer)?->can('administrator');
    }

    private function advance(InstagramPublication $p, InstagramAccount $a): void
    {
        $child = $p->type === 'carousel' ? ($p->assets->firstWhere('container_id', null) ?? $p->assets->firstWhere('ready', false)) : null;
        $container = $child ? $child->container_id : $p->container_id;
        if (! $container) {
            if ($p->assets->pluck('container_id')->filter()->isEmpty()) {
                $this->api->check($a, $p);
            }
            $id = $this->api->create($a, $p, $p->type === 'carousel' ? $child : $p->assets->sole());
            $target = $child ?? $p;
            $target->container_id = $id;
            DB::transaction(function () use ($target, $p, $id): void {
                $target->saveOrFail();
                $p->record('container_created', null, $id);
            });
            $this->later($p, $child && $p->assets->firstWhere('container_id', null) ? 1 : 60, 'waiting');

            return;
        }
        $status = $this->api->status($a, $container);
        if ($status === 'PUBLISHED') {
            $this->review($p);

            return;
        }
        if ($status === 'IN_PROGRESS' && ++$p->polls < 5) {
            $this->later($p, 60, 'poll');

            return;
        }
        if ($status !== 'FINISHED') {
            $this->fail($p, match ($status) {
                'EXPIRED' => 'Container expired. Retry to recreate.',
                'ERROR' => 'Instagram could not process this media. Check the original file format and try another file.',
                default => 'Instagram did not finish processing the media in time. Retry later.',
            });

            return;
        }
        if ($child) {
            $child->ready = true;
            $child->saveOrFail();
            $p->polls = 0;
            $this->later($p, 1, 'child_ready');

            return;
        }
        $this->api->check($a, $p);
        // Commit the irreversible boundary before making the request. A crash afterwards requires review.
        $won = DB::transaction(function () use ($p): bool {
            $current = InstagramAccount::lockForUpdate()->findOrFail($p->instagram_account_id);
            abort_unless($this->matches($p, $current) && InstagramCredentials::generation($current) === InstagramCredentials::generation($p->account), 422, 'Connection changed before publication.');
            if (! InstagramPublication::whereKey($p->id)->where('status', 'processing')->whereNull('publish_requested_at')->update(['publish_requested_at' => now()])) {
                return false;
            }
            $p->publish_requested_at = now();
            $p->record('publish_requested');

            return true;
        });
        if (! $won) {
            return;
        }
        $media = $this->api->publish($a, $container);
        DB::transaction(function () use ($p, $media): void {
            $p->media_id = $media;
            $p->published_at = now();
            $p->next_step_at = null;
            $p->status = 'published';
            $p->record('published');
        });
        try {
            $this->sync->start($a, true);
        } catch (Throwable) {
            $p->record('refresh_required');
        }
    }

    private function later(InstagramPublication $p, int $seconds, string $action): void
    {
        $p->next_step_at = now()->addSeconds($seconds);
        DB::transaction(fn () => $p->record($action));
        PublishInstagram::dispatch($p->id)->delay($p->next_step_at);
    }

    private function review(InstagramPublication $p, bool $storyRejected = false): void
    {
        $p->refresh();
        if ($p->status === 'published') {
            return;
        }
        $message = $storyRejected
            ? 'Instagram rejected the Story request. Check Instagram for publication before taking any action. Verify Business account eligibility and publishing permissions.'
            : 'Check Instagram before taking any action. Publication could have succeeded.';
        $this->fail($p, $message, 'needs_review');
    }

    private function fail(InstagramPublication $p, string $message, string $status = 'failed'): void
    {
        $p->status = $status;
        $p->error = $message;
        $p->next_step_at = null;
        DB::transaction(fn () => $p->record($status));
    }
}
