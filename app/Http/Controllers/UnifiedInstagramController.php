<?php

namespace App\Http\Controllers;

use App\Http\Requests\DiscoverInstagramRequest;
use App\Http\Resources\InstagramAccountResource;
use App\Models\InstagramAccount;
use App\Services\Instagram\InstagramCapabilities;
use App\Services\Instagram\VerificationFailed;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class UnifiedInstagramController extends Controller
{
    public function __construct(private InstagramCapabilities $capabilities) {}

    private function account(Request $request): InstagramAccount
    {
        $epoch = $request->validate(['epoch' => 'required|integer|min:0'])['epoch'];
        $a = InstagramAccount::firstOrNew(['slot' => InstagramAccount::SLOT]);
        abort_unless((int) $epoch === (int) $a->connection_epoch, 409, 'Reload Instagram settings.');

        return $a;
    }

    private function locked(InstagramAccount $before): InstagramAccount
    {
        $a = InstagramAccount::lockForUpdate()->firstOrNew(['slot' => InstagramAccount::SLOT]);
        abort_unless($before->exists === $a->exists && $a->inboxGeneration() === $before->inboxGeneration(), 409, 'The Instagram connection changed.');

        return $a;
    }

    public function connect(DiscoverInstagramRequest $request): InstagramAccountResource|JsonResponse
    {
        $a = $this->account($request);
        $id = $request->validate(['instagram_user_id' => ['required', 'string', 'regex:/^[1-9][0-9]{0,31}$/D']])['instagram_user_id'];
        abort_if($a->exists && $id !== $a->instagram_user_id, 422, 'The Instagram account does not match.');
        $token = $request->validated('access_token');
        $request->json()->remove('access_token');

        return $this->validateConnection($a, $id, $token, 'connect');
    }

    public function verify(Request $request): InstagramAccountResource|JsonResponse
    {
        $a = $this->account($request);

        return $this->refresh($a);
    }

    public function refresh(InstagramAccount $a): InstagramAccountResource|JsonResponse
    {
        abort_unless($a->unified_login && $a->status !== 'disconnected' && $a->getRawOriginal('inbox_access_token'), 409);

        return $this->validateConnection($a, $a->instagram_user_id, $a->inbox_access_token, 'verify');
    }

    public function promotion(Request $request): InstagramAccountResource|JsonResponse
    {
        $a = $this->account($request);
        if ($a->unified_login && $a->status !== 'disconnected') {
            return new InstagramAccountResource($a);
        }
        abort_unless($a->inbox_provider === 'unified' && $a->getRawOriginal('inbox_access_token') && ! $a->inbox_token_expires_at?->isPast(), 409, 'No existing Unified Login connection.');
        if ($request->has('confirmation')) {
            $request->validate(['confirmed' => 'required|accepted']);
        }
        $input = $request->validate(['confirmation' => 'sometimes|required|string|size:64']);

        return $this->validateConnection($a, $a->instagram_user_id, $a->inbox_access_token, 'promotion', $input['confirmation'] ?? null);
    }

    private function validateConnection(InstagramAccount $a, string $id, #[SensitiveParameter] string $token, string $operation, ?string $confirmation = null): InstagramAccountResource|JsonResponse
    {
        try {
            $result = $this->capabilities->inspect($id, $token);
        } catch (VerificationFailed $e) {
            if ($operation === 'verify') {
                InstagramCapabilities::failure($a, 'profile', $e->reason);
            }

            return response()->json($e->responseData(), 422);
        } catch (HttpException $e) {
            $limited = isset($e->getHeaders()['Retry-After']);

            return response()->json(['reason' => $limited ? 'rate_limited' : ($e->getHeaders()['X-Instagram-Failure'] ?? 'temporary'), 'message' => 'Unable to verify Instagram access.'], $limited ? 429 : 503);
        } catch (Throwable) {
            return response()->json(['reason' => 'temporary', 'message' => 'Unable to verify Instagram access.'], 503);
        }

        if ($operation === 'promotion') {
            $proof = hash_hmac('sha256', json_encode([auth()->id(), $a->inboxGeneration(), $result['features']]), config('app.key'));
            if ($confirmation === null) {
                return response()->json(['data' => ['confirmation' => $proof, 'capabilities' => $result['features'], 'username' => $result['profile']['username']]]);
            }
            abort_unless(hash_equals($proof, $confirmation), 409, 'Preview access again.');
        }

        return DB::transaction(function () use ($a, $id, $token, $operation, $result) {
            $current = $this->locked($a);
            if (! $current->exists) {
                // Storage scope remains stable regardless of authentication method.
                $current->provider = 'facebook';
                $current->instagram_user_id = $id;
                $current->access_token = '';
            }
            if ($operation !== 'verify') {
                if ($operation === 'connect') {
                    $current->inbox_access_token = $token;
                    $current->inbox_token_expires_at = null;
                }
                $current->connection_epoch = ($current->connection_epoch ?? 0) + 1;
                $current->inbox_connection_epoch = ($current->inbox_connection_epoch ?? 0) + 1;
                $current->unified_login = true;
                $current->inbox_provider = 'unified';
                DB::table('instagram_inbox_runs')->where('instagram_account_id', $current->id)->delete();
            }
            $current->forceFill($result['profile']);
            $current->status = 'connected';
            $current->inbox_access_failed = false;
            $current->connection_snapshot = ['features' => $result['features'], 'permissions' => $result['permissions']];
            $current->connection_verified_at = now();
            $current->last_synced_at = now();
            if ($result['features']['inbox'] === 'available') {
                $current->inbox_token_validated_at = now();
            }
            $current->saveOrFail();

            return new InstagramAccountResource($current->refresh());
        });
    }

    public function disconnect(Request $request): InstagramAccountResource
    {
        $request->validate(['confirmed' => 'required|accepted']);
        $a = $this->account($request);
        abort_unless($a->exists, 409);

        return DB::transaction(function () use ($a) {
            $current = $this->locked($a);
            $current->status = 'disconnected';
            $current->connection_epoch++;
            $current->inbox_connection_epoch++;
            $current->inbox_access_token = null;
            $current->inbox_token_expires_at = null;
            $current->inbox_token_validated_at = null;
            $current->inbox_provider = 'facebook_page';
            $current->connection_snapshot = null;
            $current->connection_verified_at = null;
            $current->saveOrFail();
            DB::table('instagram_inbox_runs')->where('instagram_account_id', $current->id)->delete();

            return new InstagramAccountResource($current);
        });
    }
}
