<?php

namespace App\Http\Controllers;

use App\Http\Requests\LoginRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class AuthController extends Controller
{
    public function login(LoginRequest $request): UserResource
    {
        $credentials = $request->validated();
        $credentials['email'] = mb_strtolower($credentials['email']);
        if (! Auth::guard('web')->attemptWhen($credentials, fn ($user): bool => $user->can('dashboard'))) {
            throw ValidationException::withMessages(['email' => ['The email or password is incorrect.']]);
        }
        $request->session()->regenerate();

        try {
            // Serialize sign-ins for this account, but keep each session's history independent.
            $history = DB::transaction(function () use ($request): array {
                $user = User::query()->lockForUpdate()->findOrFail($request->user()->getKey());
                $previous = $user->last_login_at;
                $user->last_login_at = now('UTC')->startOfSecond();
                $user->saveOrFail();

                return [
                    'previous_login_at' => $previous?->toISOString(),
                    'current_login_at' => $user->last_login_at->toISOString(),
                ];
            });
            $request->session()->put('login_history', $history);
        } catch (Throwable $exception) {
            $this->logout($request);
            throw $exception;
        }

        return $this->me($request);
    }

    public function me(Request $request): UserResource
    {
        return new UserResource($request->user());
    }

    public function logout(Request $request): JsonResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['message' => 'Signed out.']);
    }
}
