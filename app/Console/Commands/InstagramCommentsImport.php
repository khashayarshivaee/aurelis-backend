<?php

namespace App\Console\Commands;

use App\Models\InstagramAccount;
use App\Services\Instagram\CommentImport;
use App\Services\Instagram\VerificationFailed;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

final class InstagramCommentsImport extends Command
{
    protected $signature = 'instagram:comments-import {--media= : Local media row ID} {--apply} {--resume : Continue a bounded import} {--recent= : Refresh the newest 1-10 posts}';

    protected $description = 'Preview comments for one post, or save them locally with --media and --apply';

    public function handle(CommentImport $import): int
    {
        $id = $this->option('media');
        $apply = $this->option('apply');
        $recent = $this->option('recent');
        if ($recent !== null && ($id !== null || ! preg_match('/^(?:[1-9]|10)$/D', (string) $recent))) {
            $this->error('Specify --recent=1 through --recent=10 without --media.');

            return self::FAILURE;
        }
        if (($apply && $id === null && $recent === null) || ($id !== null && ! preg_match('/^[1-9][0-9]{0,17}$/D', (string) $id))) {
            $this->error('Specify a positive local --media ID. Preview without --apply first.');

            return self::FAILURE;
        }
        try {
            $account = InstagramAccount::where('slot', InstagramAccount::SLOT)->firstOrFail();
            if ($recent !== null) {
                $this->line($apply ? 'Apply' : 'Dry run');
                $failed = 0;
                foreach ($account->activeMedia()->latest('published_at')->latest('id')->limit((int) $recent)->get() as $item) {
                    try {
                        $result = Cache::lock('ig:comments:import:'.$account->id, 600)->get(fn () => $import->run($account, $item, $apply, $this->option('resume'), true));
                        if (! $result) {
                            throw new \RuntimeException('import_busy');
                        }
                        $this->line('local_media_id: '.$item->id.' inserted: '.$result['inserted'].' skipped: '.$result['skipped'].' remaining: '.$result['remaining']);
                    } catch (VerificationFailed $e) {
                        if ($e->reason !== 'provider_rejected') {
                            throw $e;
                        }
                        $failed++;
                    } catch (HttpException $e) {
                        if ($e->getStatusCode() !== 502) {
                            throw $e;
                        }
                        $failed++;
                    } catch (\RuntimeException) {
                        $failed++;
                    }
                }
                $this->line('failed: '.$failed);

                return $failed ? self::FAILURE : self::SUCCESS;
            }
            $media = $account->activeMedia()->when($id !== null, fn ($q) => $q->whereKey($id),
                fn ($q) => $q->where('comments_count', '>', 0)->latest('published_at')->latest('id'))->first();
            if (! $media) {
                $this->error('No matching active media.');

                return self::FAILURE;
            }
            $this->line($apply ? 'Apply' : 'Dry run');
            $this->line('local_media_id: '.$media->id);
            $result = Cache::lock('ig:comments:import:'.$account->id, 600)
                ->get(fn () => $import->run($account, $media, $apply, $this->option('resume')));
            if ($result === false) {
                $this->warn('Another import is running.');

                return self::FAILURE;
            }
            foreach ($result as $name => $count) {
                $this->line($name.': '.$count);
            }

            return self::SUCCESS;
        } catch (VerificationFailed $e) {
            $this->error('stop: '.$e->reason);
        } catch (HttpException $e) {
            $this->error(isset($e->getHeaders()['Retry-After']) ? 'stop: rate_limited' : 'stop: provider_or_connection');
        } catch (Throwable $e) {
            $this->error('stop: '.(in_array($e->getMessage(), [
                'budget', 'invalid_identifier', 'invalid_page', 'invalid_comment', 'invalid_field',
                'invalid_replies', 'invalid_target', 'account_changed', 'parent_changed',
            ], true) ? $e->getMessage() : 'import_failed'));
        }

        return self::FAILURE;
    }
}
