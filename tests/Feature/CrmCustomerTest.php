<?php

namespace Tests\Feature;

use App\Models\CrmCustomer;
use App\Models\InstagramAccount;
use App\Models\InstagramComment;
use App\Models\InstagramContact;
use App\Models\InstagramConversation;
use App\Models\InstagramMedia;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class CrmCustomerTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1/crm/customers';

    private function admin(): User
    {
        $admin = User::factory()->create(['role' => 'administrator']);
        $this->actingAs($admin);

        return $admin;
    }

    public function test_admin_only(): void
    {
        $this->getJson(self::API)->assertUnauthorized();
        $this->postJson(self::API.'/search')->assertUnauthorized();
        $this->actingAs(User::factory()->create());
        $this->postJson(self::API.'/search')->assertForbidden();
        foreach (['GET' => '/1', 'PATCH' => '/1', 'POST' => '/1/sources'] as $method => $path) {
            $this->json($method, self::API.$path)->assertForbidden();
        }
        $this->actingAs(User::factory()->create(['role' => 'administrator', 'is_active' => false]));
        $this->postJson(self::API)->assertForbidden();
    }

    public function test_profile_validation_and_encryption(): void
    {
        $admin = $this->admin();
        $this->postJson(self::API, ['display_name' => ' ', 'email' => 'bad', 'phone' => '123', 'country' => 'USA', 'preferred_language' => 'bad!', 'source' => []])
            ->assertUnprocessable()->assertJsonValidationErrors(['display_name', 'phone', 'email', 'country', 'preferred_language', 'source']);
        $profile = ['display_name' => 'Rose %', 'email' => 'rose@example.org', 'phone' => '+442079460123', 'country' => 'GB', 'preferred_language' => 'en-GB'];
        $this->postJson(self::API, $profile + ['created_by' => 999, 'client_id' => fake()->uuid()])->assertCreated()->assertJsonMissingPath('data.email');
        $raw = DB::table('crm_customers')->first();
        $this->assertSame($admin->id, $raw->created_by);
        $this->assertStringNotContainsString($profile['phone'], $raw->phone);
        $this->assertStringNotContainsString($profile['email'], $raw->email);
        $this->getJson(self::API.'/'.$raw->id)->assertOk()->assertJson(['data' => $profile])->assertHeaderContains('Cache-Control', 'no-store');
        CrmCustomer::factory()->create(['display_name' => 'Rose Gold']);
        $this->getJson(self::API.'?q=rose')->assertUnprocessable();
        $this->postJson(self::API.'/search?q=rose')->assertUnprocessable();
        $this->postJson(self::API.'/search', ['q' => 'rose %'])->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.creation_source', 'manual')->assertJsonStructure(['data' => [['created_at']]])
            ->assertJsonMissingPath('data.0.phone')->assertJsonMissingPath('data.0.email')
            ->assertHeaderContains('Cache-Control', 'no-store');
        $this->getJson(self::API.'?per_page=1&page=2')->assertJsonCount(1, 'data')->assertJsonPath('meta.total', 2);
        $editor = $this->admin();
        $this->patchJson(self::API.'/'.$raw->id, ['email' => null])->assertOk();
        $this->assertDatabaseHas('crm_customers', ['id' => $raw->id, 'email' => null, 'updated_by' => $editor->id]);
    }

    public function test_manual_creation_retries_and_distinct_identities(): void
    {
        $this->admin();
        $profile = ['display_name' => 'Rose', 'phone' => '+442079460123', 'email' => 'rose@example.org'];
        $this->postJson(self::API, $profile)->assertUnprocessable()->assertJsonValidationErrors('client_id');
        $this->postJson(self::API, $profile + ['client_id' => 'invalid'])->assertUnprocessable();
        $this->postJson(self::API, $profile + ['client_id' => fake()->uuid(), 'creation_source' => 'instagram_contact'])->assertUnprocessable();
        foreach (['manual', 'whatsapp', 'telephone', 'in_store'] as $source) {
            $payload = $profile + ['client_id' => fake()->uuid(), 'creation_source' => $source];
            $id = $this->postJson(self::API, $payload)->assertCreated()->assertJsonPath('data.creation_source', $source)->json('data.id');
            $this->postJson(self::API, $payload)->assertOk()->assertJsonPath('data.id', $id);
            $this->postJson(self::API, array_replace($payload, ['display_name' => 'Other']))->assertConflict();
            $this->getJson(self::API.'/'.$id)->assertJsonMissingPath('data.client_id')->assertJsonMissingPath('data.creation_fingerprint');
        }
        $this->assertDatabaseCount('crm_customers', 4);
        $this->assertDatabaseCount('crm_customer_sources', 0);
    }

    public function test_archive_and_restore(): void
    {
        $customer = CrmCustomer::factory()->create();
        $admin = $this->admin();
        $path = self::API.'/'.$customer->id;
        $this->postJson($path.'/archive')->assertOk();
        $this->assertSame($admin->id, $customer->refresh()->archived_by);
        $this->getJson(self::API)->assertJsonCount(0, 'data');
        $this->getJson(self::API.'?status=archived')->assertJsonCount(1, 'data');
        $this->patchJson($path, ['display_name' => 'New'])->assertConflict();
        $this->postJson($path.'/restore')->assertOk();
        $this->assertNull($customer->refresh()->archived_at);
        $this->getJson(self::API)->assertJsonCount(1, 'data');
    }

    public static function sources(): array
    {
        $account = InstagramAccount::forceCreate(['slot' => 'primary', 'provider' => 'facebook', 'instagram_user_id' => '11', 'username' => 'house', 'access_token' => 'secret', 'facebook_page_id' => '22', 'status' => 'connected']);
        $contact = InstagramContact::forceCreate(['instagram_account_id' => $account->id, 'instagram_user_id' => '11', 'facebook_page_id' => '22', 'participant_id' => '33333', 'username' => 'rose', 'synced_at' => now()]);
        InstagramConversation::forceCreate(['instagram_contact_id' => $contact->id, 'scope' => $account->inboxScope(), 'external_id' => 'thread', 'external_hash' => hash('sha256', 'thread'), 'activity_at' => now(), 'synced_at' => now()]);
        $media = InstagramMedia::forceCreate(['instagram_account_id' => $account->id, 'provider' => 'facebook', 'instagram_user_id' => '11', 'media_id' => '55', 'kind' => 'image', 'synced_at' => now()]);
        $comment = InstagramComment::forceCreate(['instagram_media_id' => $media->id, 'comment_id' => '88888', 'username' => 'rose', 'body' => 'private', 'synced_at' => now()]);

        return [['source_type' => 'instagram_contact', 'source_id' => $contact->id], ['source_type' => 'instagram_comment', 'source_id' => $comment->id]];
    }

    public function test_explicit_links_and_account_isolation(): void
    {
        $this->admin();
        [$contact,$comment] = self::sources();
        $this->assertDatabaseCount('crm_customers', 0);
        $profile = ['display_name' => 'Rose', 'source' => $contact];
        $this->postJson(self::API, $profile + ['client_id' => fake()->uuid()])->assertUnprocessable();
        $this->postJson(self::API, $profile + ['creation_source' => 'manual'])->assertUnprocessable();
        $id = $this->postJson(self::API, $profile)->assertCreated()->json('data.id');
        $this->postJson(self::API, $profile)->assertOk()->assertJsonPath('data.id', $id);
        $other = $this->postJson(self::API, ['display_name' => 'Rose', 'source' => $comment])->assertCreated()->json('data.id');
        $this->assertNotSame($id, $other);
        $this->postJson(self::API.'/'.$other.'/sources', $contact)->assertConflict();
        $this->assertDatabaseCount('crm_customer_sources', 2);
        $this->getJson(self::API.'/'.$id)->assertDontSee('33333')->assertDontSee('secret');
        InstagramAccount::first()->updateQuietly(['slot' => 'old']);
        $this->postJson(self::API, $profile)->assertNotFound();
        $this->postJson(self::API.'/'.$id.'/sources', $comment)->assertNotFound();
        InstagramAccount::first()->delete();
        $this->getJson(self::API.'/'.$id)->assertOk()->assertJsonCount(1, 'data.sources');
    }

    public function test_link_to_existing_customer_and_reject_stale_sources(): void
    {
        $this->admin();
        [$contact,$comment] = self::sources();
        $customer = CrmCustomer::factory()->create();
        $path = self::API.'/'.$customer->id.'/sources';
        $this->postJson($path, $comment)->assertOk();
        $this->postJson($path, $comment)->assertOk();
        $this->assertDatabaseCount('crm_customer_sources', 1);
        InstagramComment::query()->update(['deleted_at' => now()]);
        $this->postJson($path, $comment)->assertNotFound();
        InstagramAccount::query()->update(['instagram_user_id' => '99']);
        $this->postJson($path, $contact)->assertNotFound();
        $this->postJson($path, ['source_type' => 'instagram_contact', 'source_id' => true])->assertUnprocessable();
        $this->postJson($path, ['source_type' => 'whatsapp', 'source_id' => 1])->assertUnprocessable();
    }
}
