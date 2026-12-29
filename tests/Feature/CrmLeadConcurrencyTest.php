<?php

namespace Tests\Feature;

use App\Models\CrmCustomer;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class CrmLeadConcurrencyTest extends TestCase
{
    public function test_overlapping_creation_is_recorded_once(): void
    {
        $this->race(false);
    }

    public function test_overlapping_stage_change_is_recorded_once(): void
    {
        $this->race(true);
    }

    private function race(bool $transition): void
    {
        if (! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires pcntl.');
        }
        $file = tempnam(storage_path('framework/testing'), 'crm');
        config(['database.connections.sqlite.database' => $file, 'database.connections.sqlite.busy_timeout' => 5000]);
        DB::purge();
        try {
            $this->artisan('migrate', ['--force' => true])->assertSuccessful();
            $admin = User::factory()->create(['role' => 'administrator']);
            $this->actingAs($admin);
            $path = '/api/v1/crm/leads';
            $payload = ['client_id' => fake()->uuid(), 'crm_customer_id' => CrmCustomer::factory()->create()->id, 'assigned_to' => $admin->id, 'title' => 'Ring'];
            if ($transition) {
                $id = $this->postJson($path, $payload)->assertCreated()->json('data.id');
                $path .= '/'.$id.'/stage';
                $payload = ['status' => 'won', 'expected_status' => 'new'];
            }
            DB::purge();
            [$parent,$child] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            $pid = pcntl_fork();
            if ($pid === 0) {
                fclose($parent);
                if (fread($child, 1) !== '1') {
                    exit(1);
                }
                fwrite($child, '1');
                $result = $this->postJson($path, $payload);
                exit($result->status() === 200 && $result->json('data.id') === 1 ? 0 : 1);
            }
            $this->assertGreaterThan(0, $pid);
            fclose($child);
            // Start the competing request before the first transaction commits.
            DB::listen(function (QueryExecuted $event) use ($parent): void {
                if (str_starts_with($event->sql, 'insert into "crm_lead_stage_history"')) {
                    fwrite($parent, '1');
                    fread($parent, 1);
                    usleep(100000);
                }
            });
            $first = $this->postJson($path, $payload);
            fclose($parent);
            pcntl_waitpid($pid, $status);
            $first->assertStatus($transition ? 200 : 201)->assertJsonPath('data.id', 1);
            $this->assertSame(0, $status);
            $this->assertDatabaseCount('crm_leads', 1);
            $this->assertDatabaseCount('crm_lead_stage_history', $transition ? 2 : 1);
        } finally {
            DB::purge();
            unlink($file);
        }
    }
}
