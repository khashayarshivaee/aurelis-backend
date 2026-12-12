<?php

namespace App\Http\Controllers;

use App\Http\Requests\LoginRequest;
use App\Http\Resources\UserResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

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
