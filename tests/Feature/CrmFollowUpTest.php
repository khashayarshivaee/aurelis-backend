<?php

namespace Tests\Feature;

use App\Models\CrmLead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class CrmFollowUpTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1/crm/follow-ups';

    private User $admin;

    private CrmLead $lead;

    private string $path;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-29 19:59:59');
        $this->admin = User::factory()->create(['role' => 'administrator']);
        $this->actingAs($this->admin);
        $this->lead = CrmLead::factory()->create(['assigned_to' => $this->admin->id]);
        $this->path = '/api/v1/crm/leads/'.$this->lead->id.'/follow-ups';
    }

    private function payload(int $revision, ?string $next = null): array
    {
        return ['client_id' => fake()->uuid(), 'expected_revision' => $revision, 'next_follow_up_at' => $next];
    }

    public function test_business_day_boundaries_and_filters(): void
    {
        foreach (['2026-12-28 20:00:00', '2026-12-29 19:59:58', '2026-12-29 19:59:59', '2026-12-29 20:00:00'] as $date) {
            CrmLead::factory()->create(['next_follow_up_at' => $date, 'assigned_to' => $this->admin->id]);
        }
        CrmLead::factory()->create(['next_follow_up_at' => now(), 'status' => 'lost']);
        CrmLead::factory()->create(['next_follow_up_at' => now(), 'archived_at' => now()]);
        $this->getJson(self::API.'/counters')->assertExactJson(['data' => ['overdue' => 2, 'today' => 1, 'upcoming' => 1, 'completed' => 0]]);
        $this->getJson(self::API.'?view=overdue&per_page=1&page=2')->assertOk()->assertHeaderContains('Cache-Control', 'no-store')
            ->assertJsonPath('meta.total', 2)->assertJsonPath('data.0.next_follow_up_at', now()->subSecond()->toJSON());
        $this->getJson(self::API.'?view=today&assigned_to='.$this->admin->id)->assertJsonPath('meta.total', 1)->assertJsonMissingPath('data.0.internal_notes');
        $this->getJson(self::API.'?view=upcoming')->assertJsonPath('meta.total', 1);
        $this->travel(1)->second();
        $this->getJson(self::API.'/counters')->assertJsonPath('data.today', 1)->assertJsonPath('data.overdue', 3);
        $this->getJson(self::API.'?view=today&lead_id='.$this->lead->id)->assertJsonPath('meta.total', 0);
        foreach (['view=bad', 'per_page=101', 'page=10001', 'crm_customer_id=0', 'assigned_to=abc'] as $filter) {
            $this->getJson(self::API.'?'.$filter)->assertUnprocessable();
        }
    }

    public function test_schedule_reschedule_and_complete_atomically_with_encrypted_history(): void
    {
        $first = $this->payload(0, '2026-12-30T09:00:00Z');
        $this->postJson($this->path.'/schedule', $first)->assertOk()->assertJsonPath('data.follow_up_revision', 1);
        $this->postJson($this->path.'/schedule', $first)->assertOk();
        $this->postJson($this->path.'/schedule', array_replace($first, ['note' => 'Other']))->assertConflict();
        $this->postJson($this->path.'/reschedule', $this->payload(0, '2026-12-31T09:00:00Z'))->assertConflict();
        $this->postJson($this->path.'/reschedule', $this->payload(1, '2026-12-31T09:00:00Z'))->assertOk();
        $complete = $this->payload(2, '2027-01-02T10:00:00Z') + ['note' => 'Private outcome'];
        $this->postJson($this->path.'/complete', $complete)->assertOk()->assertJsonPath('data.follow_up_revision', 3)->assertDontSee('Private outcome');
        $this->postJson($this->path.'/complete', $complete)->assertOk();
        $this->assertSame('2027-01-02 10:00:00', $this->lead->refresh()->getRawOriginal('next_follow_up_at'));
        $this->postJson($this->path.'/complete', $this->payload(3))->assertOk()->assertJsonPath('data.next_follow_up_at', null);
        $this->assertDatabaseCount('crm_follow_up_history', 4);
        $this->assertStringNotContainsString('Private outcome', DB::table('crm_follow_up_history')->where('revision', 3)->value('note'));
        $this->getJson($this->path.'/history?per_page=1&page=2')->assertJsonPath('data.0.note', 'Private outcome')
            ->assertJsonPath('data.0.action', 'completed')->assertJsonPath('data.0.previous_schedule', '2026-12-31T09:00:00.000000Z')
            ->assertJsonMissingPath('data.0.fingerprint')->assertJsonMissingPath('data.0.client_id');
        $this->getJson(self::API.'?view=completed&crm_customer_id='.$this->lead->crm_customer_id)->assertJsonPath('meta.total', 2);
        $this->getJson(self::API.'/counters')->assertJsonPath('data.completed', 2);
        $this->postJson($this->path.'/complete', $this->payload(4))->assertConflict();
    }

    public function test_lead_edits_share_the_revision_and_closed_leads_cannot_be_scheduled(): void
    {
        $path = '/api/v1/crm/leads/'.$this->lead->id;
        $this->patchJson($path, ['next_follow_up_at' => '2027-01-02T10:00:00Z'])->assertOk();
        $this->getJson($path)->assertJsonPath('data.follow_up_revision', 1);
        $this->patchJson($path, ['title' => 'New title'])->assertOk();
        $this->assertSame(1, $this->lead->refresh()->follow_up_revision);
        $this->postJson($path.'/stage', ['status' => 'won'])->assertOk();
        $this->postJson($this->path.'/complete', $this->payload(2))->assertConflict();
        $this->postJson($path.'/reopen')->assertOk();
        $this->postJson($path.'/archive')->assertOk();
        $this->postJson($this->path.'/complete', $this->payload(4))->assertConflict();
        $this->getJson($this->path.'/history')->assertJsonPath('meta.total', 1);
    }

    public function test_validation_and_authorization(): void
    {
        $this->postJson($this->path.'/schedule', $this->payload(0, '2027-01-02T10:00:00+04:00'))->assertUnprocessable();
        $this->postJson($this->path.'/schedule', ['client_id' => 'bad', 'expected_revision' => true])->assertUnprocessable();
        $this->app['auth']->forgetGuards();
        $this->getJson(self::API)->assertUnauthorized();
        $this->actingAs(User::factory()->create());
        $this->getJson(self::API.'/counters')->assertForbidden();
        $this->postJson($this->path.'/complete')->assertForbidden();
    }
}
