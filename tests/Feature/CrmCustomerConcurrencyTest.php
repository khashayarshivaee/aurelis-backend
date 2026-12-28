<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class CrmCustomerConcurrencyTest extends TestCase
{
    public function test_overlapping_creations_share_one_customer(): void
    {
        $this->assertConcurrentCreation(true);
    }

    public function test_overlapping_manual_requests_share_one_customer(): void
    {
        $this->assertConcurrentCreation(false);
    }

    private function assertConcurrentCreation(bool $instagram): void
    {
        if (! function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires pcntl.');
        }
        $file = tempnam(storage_path('framework/testing'), 'crm');
        config(['database.connections.sqlite.database' => $file, 'database.connections.sqlite.busy_timeout' => 5000]);
        DB::purge();
        try {
            $this->artisan('migrate', ['--force' => true])->assertSuccessful();
            $this->actingAs(User::factory()->create(['role' => 'administrator']));
            $payload = ['display_name' => 'Rose'] + ($instagram ? ['source' => CrmCustomerTest::sources()[0]] : ['client_id' => fake()->uuid()]);
            $table = $instagram ? 'crm_customer_sources' : 'crm_customers';
            DB::purge();
            [$parent,$child] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            $pid = pcntl_fork();
            if ($pid === 0) {
                fclose($parent);
                fread($child, 1);
                fwrite($child, '1');
                $response = $this->postJson('/api/v1/crm/customers', $payload);
                exit($response->status() === 200 && $response->json('data.id') === 1 ? 0 : 1);
            }
            $this->assertGreaterThan(0, $pid);
            fclose($child);
            // Start the competing request while the first insert is still uncommitted.
            DB::listen(function (QueryExecuted $event) use ($parent, $table): void {
                if (str_starts_with($event->sql, 'insert into "'.$table.'"')) {
                    fwrite($parent, '1');
                    fread($parent, 1);
                    usleep(100000);
                }
            });
            $first = $this->postJson('/api/v1/crm/customers', $payload);
            fclose($parent);
            pcntl_waitpid($pid, $status);
            $first->assertCreated()->assertJsonPath('data.id', 1);
            $this->assertSame(0, $status);
            $this->assertDatabaseCount('crm_customers', 1);
            $this->assertDatabaseCount('crm_customer_sources', $instagram ? 1 : 0);
        } finally {
            DB::purge();
            unlink($file);
        }
    }
}
