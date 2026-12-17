<?php

namespace App\Http\Controllers;

use App\Http\Requests\ConnectInstagramRequest;
use App\Http\Requests\DiscoverInstagramRequest;
use App\Http\Resources\InstagramAccountResource;
use App\Models\InstagramAccount;
use App\Services\Instagram\FacebookLogin;
use App\Services\Instagram\InstagramCredentials;
use App\Services\Instagram\MetaClient;
use App\Services\Instagram\VerificationFailed;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class InstagramAccountController extends Controller
{
    public function __construct(private MetaClient $client, private FacebookLogin $facebook) {}

    public function status(): InstagramAccountResource
    {
        return new InstagramAccountResource(InstagramAccount::query()->where('slot', InstagramAccount::SLOT)->first());
    }

    public function discover(DiscoverInstagramRequest $request): JsonResponse
    {
        $token = $request->validated('access_token');
        $request->json()->remove('access_token');
        try {
            return response()->json(['data' => $this->facebook->discover($token)]);
        } catch (Throwable $exception) {
            return $this->failure($exception);
        }
    }

    public function connect(ConnectInstagramRequest $request): InstagramAccountResource|JsonResponse
    {
        $id = $request->validated('instagram_user_id');
        $token = $request->validated('access_token');
        $request->json()->remove('access_token');
        $provider = $request->validated('provider', 'instagram');
        try {
            $before = InstagramAccount::firstOrNew(['slot' => InstagramAccount::SLOT]);
            abort_if($before->unified_login, 409, 'Manage your Unified Login connection.');
            $page = null;
            $publishingToken = null;
            if ($provider === 'facebook') {
                $page = $this->facebook->select($token, $request->validated('facebook_page_id'), $id);
                $publishingToken = $page['publishing_granted'] ? $token : null;
                $token = $page['access_token'];
            }
            $profile = $this->client->profile($id, $token, $provider === 'facebook');

            return DB::transaction(function () use ($id, $profile, $provider, $page, $token, $publishingToken, $before): InstagramAccountResource {
                $account = InstagramAccount::lockForUpdate()->firstOrNew(['slot' => InstagramAccount::SLOT]);
                abort_if($account->unified_login || $before->inboxGeneration() !== $account->inboxGeneration(), 409, 'Connection changed.');
                $account->connection_epoch = ($account->connection_epoch ?? 0) + 1;
                $account->connection_verified_at = now();
                $account->forceFill($profile);
                if ($account->provider !== $provider || $account->instagram_user_id !== $id || $account->facebook_page_id !== ($page['facebook_page_id'] ?? null)) {
                    $account->publishing_epoch = ($account->publishing_epoch ?? 0) + 1;
                    if ($account->exists) {
                        $account->setInboxCredential(null);
                        $account->inbox_synced_at = null;
                        DB::table('instagram_inbox_runs')->where('instagram_account_id', $account->id)->delete();
                    }
                    $account->media_synced_at = null;
                    $account->analytics_synced_at = null;
                }
                $account->publishing_token = $publishingToken;
                $account->provider = $provider;
                $account->facebook_page_id = $page['facebook_page_id'] ?? null;
                $account->facebook_page_name = $page['facebook_page_name'] ?? null;
                $account->instagram_user_id = $id;
                $account->access_token = $token;
                // Neither profile endpoint attests the lifetime of the stored credential.
                $account->token_expires_at = null;
                $account->last_synced_at = now();
                $account->status = 'connected';
                $account->saveOrFail();

                return new InstagramAccountResource($account);
            });
        } catch (Throwable $exception) {
            return $this->failure($exception);
        }
    }

    public function refresh(): InstagramAccountResource|JsonResponse
    {
        $account = InstagramAccount::query()->where('slot', InstagramAccount::SLOT)->first();
        if ($account?->unified_login) {
            return app(UnifiedInstagramController::class)->refresh($account);
        }
        if ($account?->connectionStatus() !== 'connected') {
            return response()->json(['message' => 'Reconnect the account first.', 'reason' => 'reconnect'], 409);
        }
        // A concurrent reconnection must supersede this request, including any token failure.
        $current = InstagramAccount::query()->whereKey($account->id)->where('unified_login', false)->where('connection_epoch', $account->connection_epoch)->where('access_token', $account->getRawOriginal('access_token'));
        try {
            $token = InstagramCredentials::token($account, 'profile');
            $facebook = $account->provider === 'facebook';
            $name = $facebook ? $this->facebook->verifyPage($token, $account->facebook_page_id, $account->instagram_user_id) : null;
            $profile = $this->client->profile($account->instagram_user_id, $token, $facebook);
            $current->update($profile + ['facebook_page_name' => $name, 'last_synced_at' => now(), 'connection_verified_at' => now()]);

            return $this->status();
        } catch (Throwable $exception) {
            if ($exception instanceof VerificationFailed) {
                $status = match ($exception->reason) {
                    'token_expired' => 'expired',
                    'token_rejected', 'permission_denied', 'page_mismatch', 'id_mismatch', 'scoped_id' => 'revoked',
                    default => null,
                };
                if ($status !== null) {
                    $current->update(['status' => $status]);
                }
            }

            return $this->failure($exception);
        }
    }

    private function failure(Throwable $exception): JsonResponse
    {
        return match (true) {
            $exception instanceof VerificationFailed => response()->json($exception->responseData(), 422),
            $exception instanceof HttpException => response()->json(['message' => $exception->getMessage()], $exception->getStatusCode()),
            default => response()->json(['message' => 'The account request failed.'], 500),
        };
    }
}
