<?php

namespace App\Http\Controllers;

use App\Http\Requests\ConnectInstagramRequest;
use App\Http\Resources\InstagramAccountResource;
use App\Models\InstagramAccount;
use App\Services\Instagram\MetaClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class InstagramAccountController extends Controller
{
    public function status(): InstagramAccountResource
    {
        return new InstagramAccountResource(InstagramAccount::query()->where('slot', InstagramAccount::SLOT)->first());
    }

    public function connect(ConnectInstagramRequest $request, MetaClient $client): InstagramAccountResource|JsonResponse
    {
        $id = $request->validated('instagram_user_id');
        $token = $request->validated('access_token');
        $request->json()->remove('access_token');

        try {
            $username = $client->verify($id, $token);
            $account = InstagramAccount::firstOrNew(['slot' => InstagramAccount::SLOT]);
            $account->instagram_user_id = $id;
            $account->access_token = $token;
            $account->username = $username;
            $account->token_expires_at = $request->validated('token_expires_at');
            $account->last_synced_at = now();
            $account->status = 'connected';
            $account->saveOrFail();
        } catch (ValidationException $exception) {
            return response()->json(['message' => 'Account verification failed.', 'errors' => $exception->errors()], 422);
        } catch (HttpException $exception) {
            return response()->json(['message' => $exception->getMessage()], $exception->getStatusCode());
        } catch (Throwable) {
            return response()->json(['message' => 'The account could not be saved.'], 500);
        }

        return new InstagramAccountResource($account);
    }
}
