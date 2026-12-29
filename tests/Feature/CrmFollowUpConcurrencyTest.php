<?php

namespace Tests\Feature;

use App\Models\CrmLead;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class CrmFollowUpConcurrencyTest extends TestCase
{
    public function test_competing_schedules_cannot_overwrite_the_winning_revision(): void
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
            $lead = CrmLead::factory()->create(['assigned_to' => $admin->id]);
            $path = '/api/v1/crm/leads/'.$lead->id.'/follow-ups/schedule';
            $payload = ['client_id' => fake()->uuid(), 'expected_revision' => 0, 'next_follow_up_at' => '2027-01-01T10:00:00Z'];
            DB::purge();
            [$parent,$child] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            $pid = pcntl_fork();
            if ($pid === 0) {
                fclose($parent);
                if (fread($child, 1) !== '1') {
                    exit(1);
                }
                fwrite($child, '1');
                $result = $this->postJson($path, ['client_id' => fake()->uuid(), 'next_follow_up_at' => '2027-01-02T10:00:00Z'] + $payload);
                exit($result->status() === 409 ? 0 : 1);
            }
            $this->assertGreaterThan(0, $pid);
            fclose($child);
            DB::listen(function (QueryExecuted $event) use ($parent): void {
                if (str_starts_with($event->sql, 'insert into "crm_follow_up_history"')) {
                    fwrite($parent, '1');
                    fread($parent, 1);
                    usleep(100000);
                }
            });
            $first = $this->postJson($path, $payload);
            fclose($parent);
            pcntl_waitpid($pid, $status);
            $first->assertOk()->assertJsonPath('data.follow_up_revision', 1);
            $this->assertSame(0, $status);
            $this->assertDatabaseCount('crm_follow_up_history', 1);
            $this->assertDatabaseHas('crm_leads', ['id' => $lead->id, 'next_follow_up_at' => '2027-01-01 10:00:00']);
        } finally {
            DB::purge();
            unlink($file);
        }
    }
}
