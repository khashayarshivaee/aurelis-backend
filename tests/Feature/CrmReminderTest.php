<?php

namespace Tests\Feature;

use App\Jobs\BroadcastCrmReminder;
use App\Models\CrmLead;
use App\Models\User;
use App\Services\CrmReminders;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class CrmReminderTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1/crm/reminders';

    private User $admin;

    private CrmReminders $scheduler;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        Queue::fake();
        $this->admin = User::factory()->create(['role' => 'administrator']);
        $this->actingAs($this->admin);
        $this->scheduler = app(CrmReminders::class);
        config(['services.crm_reminders.enabled' => true]);
    }

    private function due(array $attributes = []): CrmLead
    {
        return CrmLead::factory()->create($attributes + ['assigned_to' => $this->admin->id, 'next_follow_up_at' => now(), 'follow_up_revision' => 1]);
    }

    public function test_generation_is_opt_in_bounded_and_deduplicated(): void
    {
        config(['services.crm_reminders.enabled' => false]);
        $this->due();
        $this->assertSame(0, $this->scheduler->generate());
        config(['services.crm_reminders.enabled' => true]);
        $this->due(['status' => 'won']);
        $this->due(['archived_at' => now()]);
        $this->due(['next_follow_up_at' => now()->addSecond()]);
        $this->due(['follow_up_revision' => 0]);
        $this->due(['assigned_to' => User::factory()->create(['role' => 'administrator', 'is_active' => false])->id]);
        CrmLead::factory()->count(CrmReminders::BATCH)->create(['assigned_to' => $this->admin->id, 'next_follow_up_at' => now(), 'follow_up_revision' => 1]);
        $this->assertSame(CrmReminders::BATCH, $this->scheduler->generate());
        $this->assertSame(1, $this->scheduler->generate());
        $this->assertSame(0, $this->scheduler->generate());
        $this->assertDatabaseCount('crm_reminders', CrmReminders::BATCH + 1);
        Queue::assertPushed(BroadcastCrmReminder::class, CrmReminders::BATCH + 1);
    }

    public function test_broadcast_is_queued_only_after_commit_and_contains_identifiers_only(): void
    {
        $lead = $this->due(['internal_notes' => 'Very private']);
        DB::beginTransaction();
        $this->scheduler->generate();
        Queue::assertNothingPushed();
        DB::rollBack();
        Queue::assertNothingPushed();
        $this->assertDatabaseCount('crm_reminders', 0);
        DB::beginTransaction();
        $this->scheduler->generate();
        Queue::assertNothingPushed();
        DB::commit();
        Queue::assertPushedOn('crm-broadcasts', BroadcastCrmReminder::class);
        $id = DB::table('crm_reminders')->value('id');
        Broadcast::shouldReceive('connection')->once()->with('reverb')->andReturnSelf();
        Broadcast::shouldReceive('broadcast')->once()->withArgs(fn (array $channels, string $event, array $body): bool => count($channels) === 1 && $channels[0] instanceof PrivateChannel && $channels[0]->name === 'private-crm.reminders.'.$this->admin->id
            && $event === 'reminder.created' && $body === ['reminder_id' => $id, 'lead_id' => $lead->id, 'revision' => 1]);
        (new BroadcastCrmReminder($id))->handle();
        $this->admin->forceFill(['is_active' => false])->save();
        (new BroadcastCrmReminder($id))->handle();
    }

    public function test_reassignment_and_lead_lifecycle_invalidate_obsolete_reminders(): void
    {
        $lead = $this->due();
        $other = User::factory()->create(['role' => 'administrator']);
        $path = '/api/v1/crm/leads/'.$lead->id;
        $this->scheduler->generate();
        $this->patchJson($path, ['assigned_to' => $other->id])->assertOk();
        $this->getJson(self::API.'/unread-count')->assertJsonPath('data.unread', 0);
        $this->assertSame(1, $this->scheduler->generate());
        $this->assertDatabaseHas('crm_reminders', ['recipient_id' => $other->id, 'revision' => 2, 'invalidated_at' => null]);
        $this->patchJson($path, ['next_follow_up_at' => now()->addHour()->format('Y-m-d\TH:i:s\Z')])->assertOk();
        $this->assertSame(0, $this->scheduler->generate());
        $this->travel(1)->hour();
        $this->assertSame(1, $this->scheduler->generate());
        $this->postJson($path.'/stage', ['status' => 'won'])->assertOk();
        $this->assertSame(0, $this->scheduler->generate());
        $this->postJson($path.'/reopen')->assertOk();
        $this->assertSame(1, $this->scheduler->generate());
        $this->postJson($path.'/archive')->assertOk();
        $this->assertSame(0, $this->scheduler->generate());
        $this->assertSame(0, DB::table('crm_reminders')->whereNull('invalidated_at')->count());
        Broadcast::shouldReceive('connection')->never();
        (new BroadcastCrmReminder(1))->handle();
    }

    public function test_completion_invalidates_the_old_reminder_and_schedules_only_the_next_revision(): void
    {
        $lead = $this->due();
        $this->scheduler->generate();
        $path = '/api/v1/crm/leads/'.$lead->id.'/follow-ups/complete';
        $payload = ['client_id' => fake()->uuid(), 'expected_revision' => 1, 'next_follow_up_at' => now()->addHour()->format('Y-m-d\TH:i:s\Z')];
        $this->postJson($path, $payload)->assertOk();
        $this->postJson($path, $payload)->assertOk();
        $this->getJson(self::API.'?state=invalidated')->assertJsonPath('meta.total', 1);
        $this->getJson(self::API.'/unread-count')->assertJsonPath('data.unread', 0);
        $this->assertSame(0, $this->scheduler->generate());
        $this->travel(1)->hour();
        $this->assertSame(1, $this->scheduler->generate());
        $this->getJson(self::API.'?state=unread')->assertJsonPath('data.0.revision', 2);
        $this->postJson($path, ['client_id' => fake()->uuid(), 'expected_revision' => 2])->assertOk();
        $this->assertSame(0, $this->scheduler->generate());
        $this->getJson(self::API.'/unread-count')->assertJsonPath('data.unread', 0);
    }

    public function test_recipient_isolation_read_state_and_pagination(): void
    {
        $other = User::factory()->create(['role' => 'administrator']);
        $this->due();
        $this->due();
        $this->due(['assigned_to' => $other->id]);
        $this->scheduler->generate();
        $this->getJson(self::API.'?state=unread&per_page=1')->assertHeaderContains('Cache-Control', 'no-store')
            ->assertJsonPath('meta.total', 2)->assertJsonPath('data.0.id', 2)->assertJsonMissingPath('data.0.recipient_id');
        $this->postJson(self::API.'/3/read')->assertNotFound();
        $this->postJson(self::API.'/1/read')->assertJsonPath('data.unread', 1);
        $this->postJson(self::API.'/1/read')->assertJsonPath('data.unread', 1);
        $this->postJson(self::API.'/read', ['ids' => [2, 3]])->assertJsonPath('data.unread', 0);
        $this->getJson(self::API.'?state=read')->assertJsonPath('meta.total', 2);
        $this->postJson(self::API.'/read', ['ids' => [1, 1]])->assertUnprocessable();
        $this->getJson(self::API.'?per_page=101')->assertUnprocessable();
        $this->actingAs($other);
        $this->getJson(self::API.'/unread-count')->assertJsonPath('data.unread', 1);
        $this->getJson(self::API)->assertJsonPath('data.0.id', 3)->assertJsonPath('meta.total', 1);
    }

    public function test_private_channel_authorization_is_recipient_scoped(): void
    {
        config(['broadcasting.connections.reverb.key' => 'test-key', 'broadcasting.connections.reverb.secret' => 'test-secret', 'broadcasting.connections.reverb.app_id' => 'test-app']);
        $path = self::API.'/broadcasting/auth';
        $payload = ['channel_name' => 'private-crm.reminders.'.$this->admin->id, 'socket_id' => '123.456'];
        $this->postJson($path, $payload)->assertOk()->assertHeaderContains('Cache-Control', 'no-store')->assertJsonStructure(['auth']);
        $this->postJson($path, array_replace($payload, ['socket_id' => 'invalid']))->assertUnprocessable();
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        $this->postJson($path, $payload)->assertForbidden();
        $this->actingAs(User::factory()->create());
        $this->postJson($path, $payload)->assertForbidden();
        $this->getJson(self::API)->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->getJson(self::API)->assertUnauthorized();
    }
}
