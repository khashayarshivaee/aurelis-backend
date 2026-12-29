<?php

namespace Tests\Feature;

use App\Models\CrmCustomer;
use App\Models\InstagramAccount;
use App\Models\InstagramMedia;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class CrmLeadTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1/crm/leads';

    private User $admin;

    private CrmCustomer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->freezeSecond();
        $this->admin = User::factory()->create(['role' => 'administrator']);
        $this->customer = CrmCustomer::factory()->create(['created_by' => $this->admin->id, 'phone' => '+971555123456', 'email' => 'private@example.org']);
        $this->actingAs($this->admin);
    }

    private function payload(): array
    {
        return ['client_id' => fake()->uuid(), 'crm_customer_id' => $this->customer->id, 'assigned_to' => $this->admin->id, 'title' => 'Pearl bracelet'];
    }

    private function create(array $fields = []): int
    {
        return $this->postJson(self::API, $fields + $this->payload())->assertCreated()->json('data.id');
    }

    public function test_access_is_limited_to_active_administrators(): void
    {
        $this->app['auth']->forgetGuards();
        $this->getJson(self::API)->assertUnauthorized();
        $this->getJson(self::API.'/assignees')->assertUnauthorized();
        foreach ([['role' => 'staff'], ['role' => 'administrator', 'is_active' => false]] as $attributes) {
            $this->actingAs(User::factory()->create($attributes));
            foreach (['GET' => ['', '/pipeline', '/assignees', '/1', '/1/history'], 'POST' => ['', '/search', '/1/stage', '/1/reopen', '/1/archive', '/1/restore'], 'PATCH' => ['/1']] as $method => $paths) {
                foreach ($paths as $path) {
                    $this->json($method, self::API.$path)->assertForbidden();
                }
            }
        }
    }

    public function test_assignees_are_paginated_active_administrators_only(): void
    {
        $other = User::factory()->create(['role' => 'administrator', 'name' => $this->admin->name]);
        User::factory()->create(['role' => 'administrator', 'is_active' => false]);
        User::factory()->create();
        $path = self::API.'/assignees';
        $this->getJson($path.'?per_page=1&page=2')->assertOk()->assertHeaderContains('Cache-Control', 'no-store')
            ->assertExactJson(['data' => [['id' => $other->id, 'display_name' => $other->name]], 'meta' => ['page' => 2, 'per_page' => 1, 'total' => 2]]);
        $this->getJson($path.'?per_page=101')->assertUnprocessable();
        $this->getJson($path.'?page=10001')->assertUnprocessable();
    }

    public function test_summary_references_are_eager_loaded_and_preserve_inactive_assignees(): void
    {
        $assignee = User::factory()->create(['role' => 'administrator']);
        $payload = ['assigned_to' => $assignee->id] + $this->payload();
        $references = [
            'customer' => ['id' => $this->customer->id, 'display_name' => $this->customer->display_name],
            'assignee' => ['id' => $assignee->id, 'display_name' => $assignee->name],
            'crm_customer_id' => $this->customer->id,
            'assigned_to' => $assignee->id,
        ];
        $id = $this->postJson(self::API, $payload)->assertCreated()->assertJson(['data' => $references])->json('data.id');
        $this->postJson(self::API, $payload)->assertOk()->assertJson(['data' => $references]);
        $this->create(['assigned_to' => $assignee->id]);
        $assignee->forceFill(['is_active' => false])->save();
        $this->getJson(self::API.'/assignees')->assertJsonMissing(['id' => $assignee->id]);
        $this->postJson(self::API, ['assigned_to' => $assignee->id] + $this->payload())->assertUnprocessable();
        $this->patchJson(self::API.'/'.$id, ['assigned_to' => $assignee->id])->assertUnprocessable();
        $this->getJson(self::API.'/'.$id)->assertJson(['data' => $references])->assertJsonMissingPath('data.assignee.email');
        $this->postJson(self::API.'/'.$id.'/stage', ['status' => 'qualified'])->assertJson(['data' => $references]);
        DB::enableQueryLog();
        foreach (['index', 'search'] as $action) {
            DB::flushQueryLog();
            $response = $action === 'index' ? $this->getJson(self::API) : $this->postJson(self::API.'/search', ['q' => 'Pearl']);
            $response->assertOk()->assertJsonCount(2, 'data');
            foreach ($response->json('data') as $row) {
                $this->assertSame($references['customer'], $row['customer']);
                $this->assertSame($references['assignee'], $row['assignee']);
            }
            foreach (['users', 'crm_customers'] as $table) {
                $this->assertCount(1, array_filter(DB::getQueryLog(), fn (array $query) => str_contains($query['query'], 'from "'.$table.'" where "'.$table.'"."id" in')));
            }
        }
        DB::disableQueryLog();
    }

    public function test_creation_is_idempotent_and_private(): void
    {
        $payload = $this->payload() + ['internal_notes' => 'Private note', 'estimated_value' => '123.40', 'product_interest' => 'Pearls', 'next_follow_up_at' => '2027-01-02T10:00:00Z', 'expected_closing_date' => '2027-01-03'];
        $id = $this->postJson(self::API, $payload)->assertCreated()->assertHeaderContains('Cache-Control', 'no-store')
            ->assertJsonPath('data.status', 'new')->assertJsonPath('data.currency', 'AED')->assertJsonPath('data.estimated_value', '123.40')
            ->assertJsonMissingPath('data.internal_notes')->json('data.id');
        $this->postJson(self::API, $payload)->assertOk()->assertJsonPath('data.id', $id);
        $this->postJson(self::API, array_replace($payload, ['title' => 'Different']))->assertConflict();
        $this->assertDatabaseCount('crm_lead_stage_history', 1);
        $this->assertDatabaseHas('crm_lead_stage_history', ['crm_lead_id' => $id, 'previous_status' => null, 'new_status' => 'new', 'administrator_id' => $this->admin->id]);
        $this->assertStringNotContainsString('Private note', DB::table('crm_leads')->value('internal_notes'));
        $this->getJson(self::API.'/'.$id)->assertOk()->assertJsonPath('data.internal_notes', 'Private note')
            ->assertJsonPath('data.customer.id', $this->customer->id)->assertJsonMissingPath('data.client_id')
            ->assertJsonMissingPath('data.creation_fingerprint')->assertDontSee('private@example.org')->assertDontSee('971555123456');
        $this->getJson(self::API)->assertDontSee('Private note')->assertDontSee('private@example.org');
        $this->assertNotSame($id, $this->create());
        $this->actingAs(User::factory()->create(['role' => 'administrator']));
        $this->postJson(self::API, $payload)->assertConflict();
    }

    public function test_invalid_fields_and_references_are_rejected(): void
    {
        $this->postJson(self::API, ['title' => ' ', 'assigned_to' => false, 'crm_customer_id' => 0, 'client_id' => 'x', 'currency' => 'USD', 'priority' => 'unknown', 'estimated_value' => 1.25, 'expected_closing_date' => '2027-02-31', 'next_follow_up_at' => '2027-01-01T10:00:00+04:00'])
            ->assertUnprocessable()->assertJsonValidationErrors(['title', 'assigned_to', 'crm_customer_id', 'client_id', 'currency', 'priority', 'estimated_value', 'expected_closing_date', 'next_follow_up_at']);
        foreach ([['crm_customer_id' => 999], ['assigned_to' => User::factory()->create()->id], ['assigned_to' => User::factory()->create(['role' => 'administrator', 'is_active' => false])->id], ['status' => 'won'], ['estimated_value' => '1.001'], ['estimated_value' => '-1'], ['instagram_media_id' => 1]] as $invalid) {
            $this->postJson(self::API, $invalid + $this->payload())->assertUnprocessable();
        }
        $this->assertDatabaseCount('crm_leads', 0);
        $id = $this->create();
        $this->patchJson(self::API.'/'.$id, ['status' => 'lost'])->assertUnprocessable();
        $this->patchJson(self::API.'/'.$id, ['crm_customer_id' => 2])->assertUnprocessable();
        $this->patchJson(self::API.'/'.$id, ['priority' => 'urgent', 'estimated_value' => '10.5', 'internal_notes' => 'Keep private'])->assertOk()->assertJsonPath('data.estimated_value', '10.50');
        $this->patchJson(self::API.'/'.$id, ['title' => 'New title', 'internal_notes' => null])->assertOk()->assertJsonPath('data.title', 'New title');
        $this->assertDatabaseHas('crm_leads', ['id' => $id, 'internal_notes' => null, 'priority' => 'urgent']);
    }

    public function test_stage_history_closing_and_reopening(): void
    {
        $path = self::API.'/'.$this->create();
        $this->postJson($path.'/reopen')->assertConflict();
        $this->postJson($path.'/stage', ['status' => 'negotiation'])->assertOk();
        $this->postJson($path.'/stage', ['status' => 'negotiation'])->assertOk();
        $this->postJson($path.'/stage', ['status' => 'won', 'expected_status' => 'new'])->assertConflict();
        $this->postJson($path.'/stage', ['status' => 'lost'])->assertUnprocessable();
        $this->postJson($path.'/stage', ['status' => 'lost', 'reason' => '  '])->assertUnprocessable();
        $lost = ['status' => 'lost', 'reason' => 'Private reason'];
        $this->postJson($path.'/stage', $lost)->assertOk()->assertJsonPath('data.closed_at', now()->toJSON())->assertDontSee('Private reason');
        $this->postJson($path.'/stage', $lost)->assertOk();
        $this->postJson($path.'/stage', ['status' => 'won'])->assertConflict();
        $this->getJson($path)->assertJsonPath('data.lost_reason', 'Private reason');
        $this->assertStringNotContainsString('Private reason', DB::table('crm_leads')->value('lost_reason'));
        $this->assertStringNotContainsString('Private reason', DB::table('crm_lead_stage_history')->where('new_status', 'lost')->value('reason'));
        $this->postJson($path.'/reopen', ['status' => 'qualified'])->assertOk()->assertJsonPath('data.closed_at', null);
        $this->postJson($path.'/reopen', ['status' => 'qualified'])->assertOk();
        $this->getJson($path)->assertJsonPath('data.lost_reason', null);
        $this->postJson($path.'/stage', ['status' => 'won'])->assertOk()->assertJsonPath('data.closed_at', now()->toJSON());
        $this->postJson($path.'/reopen')->assertOk()->assertJsonPath('data.status', 'new');
        $this->getJson($path.'/history?per_page=2&page=2')->assertOk()->assertJsonPath('meta.total', 6)
            ->assertJsonPath('data.0.previous_status', 'lost')->assertJsonPath('data.1.reason', 'Private reason');
        $this->patchJson($path.'/history')->assertMethodNotAllowed();
        foreach (['update', 'delete'] as $method) {
            try {
                $history = DB::table('crm_lead_stage_history');
                $method === 'update' ? $history->update(['new_status' => 'won']) : $history->delete();
                $this->fail('History must be immutable.');
            } catch (QueryException $error) {
                $this->assertStringContainsString('append-only', $error->getMessage());
            }
        }
    }

    public function test_archive_restore_and_customer_retention(): void
    {
        $path = self::API.'/'.$this->create();
        $this->postJson('/api/v1/crm/customers/'.$this->customer->id.'/archive')->assertOk();
        $this->postJson(self::API, $this->payload())->assertConflict();
        $this->getJson($path)->assertOk()->assertJsonPath('data.customer.archived_at', now()->toJSON());
        $this->postJson($path.'/archive')->assertOk();
        $this->travel(1)->minute();
        $this->postJson($path.'/archive')->assertOk()->assertJsonPath('data.archived_at', now()->subMinute()->toJSON());
        $this->getJson($path)->assertJsonPath('data.archived_by', $this->admin->id);
        $this->patchJson($path, ['title' => 'New'])->assertConflict();
        $this->postJson($path.'/stage', ['status' => 'won'])->assertConflict();
        $this->getJson(self::API)->assertJsonPath('meta.total', 0);
        $this->getJson(self::API.'?archive=archived')->assertJsonPath('meta.total', 1);
        $this->getJson($path.'/history')->assertJsonPath('meta.total', 1);
        $this->postJson($path.'/restore')->assertOk();
        $this->postJson($path.'/restore')->assertOk()->assertJsonPath('data.archived_at', null);
        $this->getJson($path)->assertJsonPath('data.archived_by', null);
    }

    public function test_filters_pagination_and_exact_pipeline_totals(): void
    {
        $fields = ['estimated_value' => '0.10', 'priority' => 'high', 'lead_source' => 'telephone', 'next_follow_up_at' => now()->subMinute()->format('Y-m-d\TH:i:s\Z')];
        $first = $this->create($fields);
        $second = $this->create(['estimated_value' => '0.20'] + $fields);
        $won = $this->create(['estimated_value' => '999999999999.99'] + $fields);
        $this->postJson(self::API.'/'.$won.'/stage', ['status' => 'won'])->assertOk();
        $archived = $this->create($fields);
        $this->postJson(self::API.'/'.$archived.'/archive')->assertOk();
        $this->create();
        $this->getJson(self::API.'/pipeline')->assertOk()->assertJsonPath('data.stages.new.count', 3)
            ->assertJsonPath('data.open_estimated_value', '0.30')->assertJsonPath('data.won_estimated_value', '999999999999.99')
            ->assertJsonPath('data.stages.lost.estimated_value', '0.00');
        $this->getJson(self::API.'?overdue=1&priority=high&lead_source=telephone&status=new&assigned_to='.$this->admin->id.'&crm_customer_id='.$this->customer->id.'&per_page=1')
            ->assertOk()->assertJsonPath('meta.total', 2)->assertJsonPath('data.0.id', $second);
        $this->postJson(self::API.'/search', ['q' => 'Pearl', 'sort' => 'title', 'direction' => 'asc', 'per_page' => 1])->assertOk()
            ->assertJsonPath('data.0.id', $first)->assertHeaderContains('Cache-Control', 'no-store');
        $this->postJson(self::API.'/search', ['q' => $this->customer->display_name])->assertJsonPath('meta.total', 4);
        $this->postJson(self::API.'/search', ['q' => '%'])->assertJsonPath('meta.total', 0);
        foreach (['?q=private', '?sort=internal_notes', '?per_page=101', '?page=10001', '?status=unknown', '?overdue=invalid'] as $query) {
            $this->getJson(self::API.$query)->assertUnprocessable();
        }
    }

    public function test_media_is_scoped_to_the_current_account(): void
    {
        CrmCustomerTest::sources();
        $media = InstagramMedia::first();
        $id = $this->create(['instagram_media_id' => $media->id]);
        $this->getJson(self::API.'/'.$id)->assertJsonPath('data.instagram_media_id', $media->id)->assertDontSee('secret')->assertJsonMissingPath('data.media_id');
        InstagramAccount::query()->update(['instagram_user_id' => '99']);
        $this->postJson(self::API, ['instagram_media_id' => $media->id] + $this->payload())->assertUnprocessable();
        $this->patchJson(self::API.'/'.$id, ['instagram_media_id' => $media->id])->assertUnprocessable();
        InstagramAccount::query()->update(['instagram_user_id' => '11']);
        $media->unavailable_at = now();
        $media->save();
        $this->postJson(self::API, ['instagram_media_id' => $media->id] + $this->payload())->assertUnprocessable();
        $this->patchJson(self::API.'/'.$id, ['instagram_media_id' => null])->assertOk();
    }
}
