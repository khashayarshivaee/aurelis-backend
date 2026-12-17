<?php

namespace App\Http\Controllers;

use App\Http\Requests\DiscoverInstagramRequest;
use App\Models\InstagramAccount;
use App\Services\Instagram\MessagingClient;
use App\Services\Instagram\VerificationFailed;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

class InboxConnectionController extends Controller
{
    private function account(): InstagramAccount
    {
        $a = InstagramAccount::where('slot', InstagramAccount::SLOT)->first();
        abort_unless($a?->inboxReady(), 409, 'Connect a Facebook Page first.');

        abort_if($a->unified_login, 409, 'Manage access in Instagram Account Connection.');

        return $a;
    }

    private function status(InstagramAccount $a): JsonResponse
    {
        return response()->json(['data' => [
            'provider' => $a->inbox_provider,
            'epoch' => $a->inbox_connection_epoch,
            'username' => $a->username,
            'status' => $a->inbox_token_expires_at?->isPast() ? 'expired' : ($a->inbox_access_failed ? 'attention' : 'connected'),
            'validated_at' => $a->inbox_token_validated_at,
            'expires_at' => $a->inbox_token_expires_at,
            'synced_at' => $a->inbox_synced_at,
        ]]);
    }

    public function show(): JsonResponse
    {
        return $this->status($this->account());
    }

    public function connect(DiscoverInstagramRequest $request, MessagingClient $client): JsonResponse
    {
        $token = $request->validated('access_token');
        $request->json()->remove('access_token');

        return $this->change($request, $client, $token);
    }

    public function verify(Request $request, MessagingClient $client): JsonResponse
    {
        return $this->change($request, $client);
    }

    public function disconnect(Request $request): JsonResponse
    {
        return $this->change($request, null);
    }

    private function change(Request $request, ?MessagingClient $client, #[\SensitiveParameter] ?string $token = null): JsonResponse
    {
        $a = $this->account();
        $epoch = $request->validate(['epoch' => 'required|integer|min:0'])['epoch'];
        abort_if((int) $epoch !== (int) $a->inbox_connection_epoch, 409, 'Reload Inbox settings.');
        $generation = $a->inboxGeneration();
        if ($client) {
            if ($token !== null) {
                $a->setInboxCredential($token);
            }
            try {
                $client->verify($a);
                // Check effective messaging access on this exact account, including an empty inbox.
                $client->conversations($a, null, 1);
            } catch (VerificationFailed $e) {
                if ($token === null && in_array($e->reason, ['permission_denied', 'token_rejected', 'account_mismatch'], true)) {
                    DB::transaction(function () use ($a, $generation) {
                        $current = InstagramAccount::lockForUpdate()->find($a->id);
                        if ($current?->inboxGeneration() === $generation) {
                            $current->inbox_access_failed = true;
                            $current->saveOrFail();
                        }
                    });
                }

                return response()->json($e->responseData(), $e->reason === 'rate_limited' ? 429 : 422);
            } catch (Throwable) {
                return response()->json(['message' => 'Inbox access could not be verified.'], 502);
            }
        }

        return DB::transaction(function () use ($a, $generation, $client, $token) {
            $current = InstagramAccount::lockForUpdate()->findOrFail($a->id);
            abort_unless($current->inboxReady() && $current->inboxGeneration() === $generation, 409, 'Reload Inbox settings.');
            if (! $client || $token !== null) {
                $current->setInboxCredential($token);
                DB::table('instagram_inbox_runs')->where('instagram_account_id', $a->id)->delete();
            } else {
                $current->inbox_access_failed = false;
                $current->inbox_token_validated_at = now();
            }
            $current->saveOrFail();

            return $this->status($current);
        });
    }
}
