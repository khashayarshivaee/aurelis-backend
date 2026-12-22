<?php

namespace Tests\Feature;

use App\Models\InstagramAccount;
use App\Models\User;
use App\Services\Instagram\InboxStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class InstagramRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private InstagramAccount $account;

    private const URL = '/api/v1/instagram/inbox/conversations';

    private const COMMAND = 'instagram:inbox-reconcile';

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        Http::preventStrayRequests();
        Queue::fake();
        config(['services.instagram.version' => 'v24.0']);
        $this->account = new InstagramAccount;
        $this->account->forceFill(['slot' => 'primary', 'provider' => 'facebook', 'instagram_user_id' => '11', 'username' => 'demo', 'access_token' => '', 'unified_login' => true, 'inbox_provider' => 'unified', 'inbox_access_token' => Str::random(52), 'connection_snapshot' => ['permissions' => ['instagram_manage_messages'], 'features' => ['inbox' => 'available']], 'status' => 'connected'])->save();
        $this->account->refresh();
    }

    private function thread(string $peer = '22'): array
    {
        return ['id' => 'thread'.$peer, 'updated_time' => now()->timestamp, 'participants' => ['data' => [['id' => '11'], ['id' => $peer]]]];
    }

    private function message(string $id = 'one', string $peer = '22'): array
    {
        return ['id' => $id, 'created_time' => now()->subMinutes(2)->timestamp, 'from' => ['id' => $peer], 'to' => ['data' => [['id' => '11']]], 'message' => 'private'];
    }

    public function test_dry_run_and_history_apply_resume_are_idempotent(): void
    {
        Http::fake(function ($r) {
            $path = parse_url($r->url(), PHP_URL_PATH);

            return Http::response(match (true) {
                str_ends_with($path, '/11') => ['id' => '11'],
                str_ends_with($path, '/conversations') => ['data' => [$this->thread(), $this->thread('33')]],
                str_ends_with($path, '/thread22/messages') => ['data' => [$this->message()]],
                str_ends_with($path, '/thread33/messages') => ['data' => [$this->message('other', '33')]],
            });
        });
        $this->artisan(self::COMMAND)->expectsOutput('missing_conversations: 2')->expectsOutput('missing_messages: 2')->doesntExpectOutputToContain('private')->assertSuccessful();
        $this->assertDatabaseCount('instagram_contacts', 0);
        Queue::assertNothingPushed();
        $this->artisan(self::COMMAND.' --apply --limit=1')->expectsOutput('scan: incomplete')->assertSuccessful();
        $this->assertDatabaseCount('instagram_messages', 1);
        $this->artisan(self::COMMAND.' --resume --apply')->expectsOutput('recovered_conversations: 1')->assertSuccessful();
        $this->artisan(self::COMMAND.' --apply')->expectsOutput('recovered_messages: 0')->expectsOutput('existing_messages: 2')->assertSuccessful();
        $this->assertDatabaseCount('instagram_messages', 2);
        $this->assertDatabaseCount('instagram_conversation_reads', 0);
        $this->actingAs(User::factory()->create(['role' => 'administrator']))->getJson(self::URL.'?filter=new_requests&per_page=1')->assertJsonCount(1, 'data')->assertJsonPath('meta.has_more', true)->assertJsonPath('counts.all', 2)->assertJsonPath('counts.unread', 0)->assertJsonPath('counts.new_requests', 2);
    }

    public function test_existing_attachment_and_unread_survive_interruption_and_outgoing_recovery(): void
    {
        app(InboxStore::class)->save($this->account, $this->thread(), [], [$this->message() + ['attachments' => ['data' => [['id' => 'image']]]]]);
        $reply = ['from' => ['id' => '11'], 'to' => ['data' => [['id' => '22']]], 'created_time' => now()->timestamp] + $this->message('reply');
        Http::fakeSequence()->push(['id' => '11'])->push(['data' => [$this->thread()]])->push(['error' => ['code' => 4]], 429, ['Retry-After' => '180'])->push(['id' => '11'])->push(['data' => [$reply, $this->message()]]);
        $this->artisan(self::COMMAND.' --apply')->assertFailed();
        $this->artisan(self::COMMAND.' --apply --resume')->assertFailed();
        Http::assertSentCount(3);
        $this->travel(4)->minutes();
        $this->artisan(self::COMMAND.' --apply --resume')->expectsOutput('recovered_messages: 1')->assertSuccessful();
        $this->assertDatabaseCount('instagram_message_attachments', 1);
        $this->actingAs(User::factory()->create(['role' => 'administrator']))->getJson(self::URL.'?filter=unread')->assertJsonCount(1, 'data')->assertJsonPath('counts.new_requests', 0)->assertJsonPath('counts.unanswered', 0);
    }

    public function test_acceptance_is_local_authorized_and_independent_of_reads(): void
    {
        app(InboxStore::class)->save($this->account, $this->thread(), [], [$this->message()]);
        $thread = $this->account->conversations()->sole();
        $path = self::URL.'/'.$thread->id;
        $this->postJson($path.'/accept')->assertUnauthorized();
        $this->actingAs(User::factory()->create(['role' => 'staff']))->postJson($path.'/accept')->assertForbidden();
        $admin = User::factory()->create(['role' => 'administrator']);
        $this->actingAs($admin)->postJson($path.'/read', ['through_id' => $thread->latestMessage->id])->assertOk();
        $this->getJson(self::URL.'?filter=unanswered')->assertJsonPath('data.0.new_request', true)->assertJsonPath('counts.unread', 0);
        $this->postJson($path.'/accept')->assertJsonPath('data.new_request', false)->assertJsonPath('data.unanswered', true);
        $this->actingAs(User::factory()->create(['role' => 'administrator']))->postJson($path.'/accept')->assertJsonPath('data.unread_count', 1);
        $this->assertSame($admin->id, $thread->fresh()->accepted_by);
        $this->getJson(self::URL.'?filter=new_requests')->assertJsonCount(0, 'data')->assertJsonPath('counts.unanswered', 1);
        $thread->scope = hash('sha256', 'elsewhere');
        $thread->save();
        $this->postJson($path.'/accept')->assertNotFound();
        $this->getJson(self::URL)->assertJsonPath('counts.all', 0);
        Http::assertNothingSent();
    }

    public function test_recent_scan_skips_old_activity_and_deduplicates_concurrent_hook(): void
    {
        $old = ['updated_time' => now()->subDay()->timestamp] + $this->thread('33');
        Http::fake(function ($r) use ($old) {
            if (str_contains($r->url(), '/messages')) {
                app(InboxStore::class)->save($this->account, $this->thread(), [], [$this->message()], webhook: true);

                return Http::response(['data' => [$this->message(), $this->message('missed')]]);
            }

            return Http::response(str_contains($r->url(), '/conversations') ? ['data' => [$old, $this->thread()]] : ['id' => '11']);
        });
        $this->artisan(self::COMMAND.' --apply --recent')->expectsOutput('recovered_messages: 1')->assertSuccessful();
        $this->assertDatabaseCount('instagram_conversations', 1);
        $this->assertDatabaseCount('instagram_messages', 2);
        $this->actingAs(User::factory()->create(['role' => 'administrator']))->getJson(self::URL)->assertJsonPath('data.0.unread_count', 2);
        Http::assertSentCount(3);
    }

    public function test_rotation_before_write_stops_recovery(): void
    {
        Http::fake(function ($r) {
            if (str_contains($r->url(), '/messages')) {
                $this->account->setInboxCredential(Str::random(50));
                $this->account->save();

                return Http::response(['data' => [$this->message()]]);
            }

            return Http::response(str_contains($r->url(), '/conversations') ? ['data' => [$this->thread()]] : ['id' => '11']);
        });
        $this->artisan(self::COMMAND.' --apply')->expectsOutput('stop: generation_changed')->assertFailed();
        $this->assertDatabaseCount('instagram_messages', 0);
    }

    public function test_recent_budget_resumes_with_the_next_message_page_and_never_follows_urls(): void
    {
        config(['services.instagram.recovery.requests' => 3]);
        Http::fakeSequence()->push(['id' => '11'])->push(['data' => [$this->thread()]])
            ->push(['data' => [$this->message()], 'paging' => ['next' => 'https://graph.facebook.com/ignore', 'cursors' => ['after' => 'nextPage']]])
            ->push(['id' => '11'])->push(['data' => [$this->message('two')]]);
        $this->artisan(self::COMMAND.' --apply --recent')->expectsOutput('stop: request_budget')->expectsOutput('provider_failures: 0')->expectsOutput('scan: incomplete')->assertSuccessful();
        Http::assertSentCount(3);
        $this->artisan(self::COMMAND.' --apply --recent --resume')->expectsOutput('scan: recent window only')->assertSuccessful();
        Http::assertSent(fn ($r) => str_contains($r->url(), '/thread22/messages?') && ($r['after'] ?? null) === 'nextPage');
        $this->assertDatabaseCount('instagram_messages', 2);
    }

    public function test_unrelated_message_is_rejected_during_preview_and_apply(): void
    {
        $sequence = Http::fakeSequence();
        foreach (['', ' --apply'] as $mode) {
            $sequence->push(['id' => '11'])->push(['data' => [$this->thread()]])->push(['data' => [$this->message('wrong', '33')]]);
            $this->artisan(self::COMMAND.$mode)->expectsOutput('unresolved: 1')->assertFailed();
        }
        $this->assertDatabaseCount('instagram_contacts', 0);
    }

    public function test_invalid_conversations_do_not_block_valid_rows_in_preview_or_apply(): void
    {
        $rows = [
            ['id' => '../invalid'] + $this->thread(),
            ['updated_time' => 'invalid'] + $this->thread('44'),
            ['participants' => ['data' => [['id' => '99'], ['id' => '22']]]] + $this->thread(),
            $this->thread('33'),
        ];
        $sequence = Http::fakeSequence();
        foreach (['', ' --apply'] as $mode) {
            $sequence->push(['id' => '11'])->push(['data' => $rows])->push(['data' => [$this->message('valid', '33')]]);
            $this->artisan(self::COMMAND.$mode)->expectsOutput('missing_messages: 1')
                ->expectsOutput('unresolved: 3')->expectsOutput('provider_failures: 0')->expectsOutput('remaining: 0')->assertFailed();
            $this->assertDatabaseCount('instagram_messages', $mode ? 1 : 0);
        }
        $this->assertSame('33', $this->account->conversations()->sole()->contact->participant_id);
    }

    public function test_resume_skips_conflicting_mapping_and_retries_the_next_thread_after_an_outage(): void
    {
        app(InboxStore::class)->save($this->account, $this->thread(), [], []);
        $conflict = ['id' => 'thread22'] + $this->thread('44');
        Http::fakeSequence()->push(['id' => '11'])->push(['data' => [$conflict, $this->thread('33')]])
            ->push(['id' => '11'])->push([], 503)
            ->push(['id' => '11'])->push(['data' => [$this->message('valid', '33')]]);
        $command = self::COMMAND.' --apply --resume';
        $this->artisan($command.' --limit=1')->expectsOutput('unresolved: 1')->expectsOutput('remaining: 1')->assertFailed();
        $this->artisan($command)->expectsOutput('provider_failures: 1')->expectsOutput('remaining: 1')->assertFailed();
        $this->artisan($command)->expectsOutput('recovered_messages: 1')
            ->expectsOutput('outstanding: 1')->expectsOutput('scan: partial with unresolved conversations')->assertFailed();
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/thread22/messages'));
        $this->assertDatabaseMissing('instagram_contacts', ['participant_id' => '44']);
        $this->assertDatabaseCount('instagram_messages', 1);
    }

    public function test_invalid_resumed_message_page_clears_only_its_own_cursor(): void
    {
        config(['services.instagram.recovery.requests' => 3]);
        Http::fakeSequence()->push(['id' => '11'])->push(['data' => [$this->thread(), $this->thread('33')]])
            ->push(['data' => [$this->message()], 'paging' => ['next' => 'https://graph.facebook.com/ignored', 'cursors' => ['after' => 'page2']]])
            ->push(['id' => '11'])->push(['data' => [$this->message('wrong', '44')]])
            ->push(['data' => [$this->message('valid', '33')]]);
        $command = self::COMMAND.' --apply --recent --resume';
        $this->artisan($command)->expectsOutput('scan: incomplete')->assertSuccessful();
        $this->artisan($command)->expectsOutput('recovered_messages: 1')->expectsOutput('unresolved: 1')->assertFailed();
        Http::assertSent(fn ($r) => str_contains($r->url(), '/thread33/messages?') && ! isset($r['after']));
        $this->assertDatabaseMissing('instagram_messages', ['external_id' => 'wrong']);
        $this->assertDatabaseCount('instagram_messages', 2);
    }

    public function test_recent_pass_rotates_past_old_pages_without_importing_history(): void
    {
        $old = ['updated_time' => now()->subDay()->timestamp] + $this->thread('33');
        $page = fn (string $cursor) => ['data' => [$old], 'paging' => ['next' => 'https://graph.facebook.com/ignored', 'cursors' => ['after' => $cursor]]];
        Http::fakeSequence()->push(['id' => '11'])->push($page('second'))->push($page('third'))
            ->push(['id' => '11'])->push($page('second'))->push(['data' => [$this->thread()]])->push(['data' => [$this->message()]]);
        $this->artisan(self::COMMAND.' --apply --recent --resume')->assertSuccessful();
        $this->assertDatabaseCount('instagram_conversations', 0);
        $this->travel(15)->minutes();
        $this->artisan(self::COMMAND.' --apply --recent --resume')->assertSuccessful();
        Http::assertSent(fn ($r) => ($r['after'] ?? null) === 'third');
        $this->assertDatabaseCount('instagram_conversations', 1);
        $this->assertDatabaseCount('instagram_messages', 1);
    }

    public function test_legacy_preview_defers_inaccessible_thread_and_bounds_retries(): void
    {
        $key = 'inbox:reconcile:'.$this->account->inboxGeneration().':all:preview';
        $state = ['pending' => [$this->thread(), $this->thread('33')], 'after' => null, 'pages' => ['' => true],
            'seen' => [], 'started' => now()->timestamp, 'since' => now()->subHour()->timestamp];
        Cache::put($key, Crypt::encrypt($state), 3600);
        $error = ['error' => ['code' => 100, 'message' => 'private-provider-detail']];
        Http::fakeSequence()->push(['id' => '11'])->push($error, 400)->push(['data' => [$this->message('valid', '33')]])
            ->push(['id' => '11'])->push($error, 400)->push(['id' => '11'])->push($error, 400);
        $command = self::COMMAND.' --resume';
        $this->artisan($command)->expectsOutput('examined: 2')->expectsOutput('missing_conversations: 2')
            ->expectsOutput('missing_messages: 1')->expectsOutput('conversation_rejected: 1')
            ->expectsOutput('deferred: 1')->doesntExpectOutputToContain('thread22')
            ->doesntExpectOutputToContain('private')->doesntExpectOutputToContain($this->account->inbox_access_token)->assertFailed();
        $this->assertStringNotContainsString('thread22', Cache::get($key));
        $this->artisan($command)->expectsOutput('examined: 1')->expectsOutput('deferred: 1')->assertFailed();
        $this->artisan($command)->expectsOutput('deferred: 0')->expectsOutput('exhausted: 1')
            ->expectsOutput('scan: partial with unresolved conversations')->assertFailed();
        $this->assertDatabaseCount('instagram_contacts', 0);
        Http::assertSentCount(7);
    }

    #[TestWith([['data' => [], 'paging' => ['next' => 'bad']], 'invalid_message_page'])]
    #[TestWith([['partial' => true], 'incomplete_response'])]
    #[TestWith([['data' => [], 'paging' => ['next' => 'https://graph.facebook.com/next', 'cursors' => ['after' => 'privateCursor']]], 'message_cursor_stalled'])]
    public function test_bad_message_pages_do_not_block_following_rows(array $bad, string $category): void
    {
        Http::fakeSequence()->push(['id' => '11'])->push(['data' => [$this->thread(), $this->thread('33')]])
            ->push($bad)->push(['data' => [$this->message('good', '33')]])
            ->push(['id' => '11'])->push(['data' => [$this->message()]]);
        $command = self::COMMAND.' --apply --resume';
        $this->artisan($command)->expectsOutput('recovered_messages: 1')->expectsOutput($category.': 1')
            ->doesntExpectOutputToContain('privateCursor')->assertFailed();
        $this->artisan($command)->expectsOutput('recovered_messages: 1')->expectsOutput('outstanding: 0')->assertSuccessful();
        $this->assertDatabaseCount('instagram_messages', 2);
        $this->assertDatabaseCount('instagram_conversations', 2);
    }

    public function test_repeated_cursor_restarts_only_affected_conversation_without_duplicate_import(): void
    {
        $page = ['data' => [$this->message()], 'paging' => ['next' => 'https://graph.facebook.com/ignored', 'cursors' => ['after' => 'privateCursor']]];
        Http::fakeSequence()->push(['id' => '11'])->push(['data' => [$this->thread(), $this->thread('33')]])
            ->push($page)->push($page)->push(['data' => [$this->message('other', '33')]])
            ->push(['id' => '11'])->push(['data' => [$this->message(), $this->message('second')]]);
        $command = self::COMMAND.' --apply --resume';
        $this->artisan($command)->expectsOutput('message_cursor_stalled: 1')->doesntExpectOutputToContain('privateCursor')->assertFailed();
        $this->artisan($command)->expectsOutput('recovered_messages: 1')->expectsOutput('existing_messages: 1')->assertSuccessful();
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/thread33/messages') && isset($r['after']));
        $this->assertDatabaseCount('instagram_messages', 3);
        $this->assertDatabaseCount('instagram_conversations', 2);
    }

    #[TestWith([401, 190, 'authentication_failed'])]
    #[TestWith([403, 10, 'permission_denied'])]
    #[TestWith([429, 4, 'rate_limited'])]
    public function test_global_failures_preserve_the_pending_head(int $status, int $code, string $category): void
    {
        Http::fakeSequence()->push(['id' => '11'])->push(['data' => [$this->thread(), $this->thread('33')]])
            ->push(['error' => ['code' => $code]], $status, ['Retry-After' => '180'])
            ->push(['id' => '11'])->push(['data' => [$this->message()]])->push(['data' => [$this->message('other', '33')]]);
        $command = self::COMMAND.' --resume';
        $this->artisan($command)->expectsOutput('stop: '.$category)->expectsOutput('examined: 1')
            ->expectsOutput('missing_conversations: 1')->expectsOutput('deferred: 0')->expectsOutput('remaining: 2')->assertFailed();
        if ($status === 429) {
            $this->artisan($command)->expectsOutput('stop: cooldown')->assertFailed();
            $this->travel(4)->minutes();
        }
        Http::assertSentCount(3);
        $this->artisan($command)->expectsOutput('missing_messages: 2')->assertSuccessful();
        $this->assertDatabaseCount('instagram_messages', 0);
    }

    public function test_provider_outage_stops_requests_and_invalid_discovery_is_global(): void
    {
        Http::fakeSequence()->push(['id' => '11'])->push(['data' => [], 'paging' => ['next' => 'bad']])
            ->push(['id' => '11'])->push(['data' => [$this->thread(), $this->thread('33')]])->push([], 503);
        $this->artisan(self::COMMAND)->expectsOutput('stop: invalid_conversation_page')->assertFailed();
        $this->artisan(self::COMMAND.' --resume')->expectsOutput('stop: provider_circuit_open')
            ->expectsOutput('provider_unavailable: 1')->expectsOutput('remaining: 2')->expectsOutput('scan: incomplete')->assertFailed();
        Http::assertSentCount(5);
    }

    public function test_consecutive_ambiguous_failures_pause_before_the_next_thread(): void
    {
        $rows = array_map($this->thread(...), ['22', '33', '44', '55']);
        $sequence = Http::fakeSequence()->push(['id' => '11'])->push(['data' => $rows]);
        foreach (range(1, 3) as $attempt) {
            $sequence->push(['partial' => true]);
        }
        $sequence->push(['id' => '11'])->push(['data' => [$this->message('next', '55')]]);
        $command = self::COMMAND.' --resume --apply';
        $this->artisan($command)->expectsOutput('stop: provider_circuit_open')->expectsOutput('examined: 3')
            ->expectsOutput('deferred: 3')->expectsOutput('remaining: 4')->assertFailed();
        Http::assertSentCount(5);
        $this->artisan($command)->expectsOutput('recovered_messages: 1')->expectsOutput('deferred: 3')->assertFailed();
        $this->assertSame('55', $this->account->conversations()->sole()->contact->participant_id);
    }
}
