<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardOverviewController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        // Sessions created before tracking started have no reliable login history.
        $history = $request->session()->get('login_history');

        return response()->json(['data' => [
            'current_login_at' => $history['current_login_at'] ?? null,
            'previous_login_at' => $history['previous_login_at'] ?? null,
            'website' => ['available' => false, 'visitors' => null, 'traffic' => null],
        ]]);
    }
}
