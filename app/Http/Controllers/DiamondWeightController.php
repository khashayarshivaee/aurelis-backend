<?php

namespace App\Http\Controllers;

use App\Http\Requests\DiamondCatalogRequest;
use App\Models\DiamondWeight;
use Illuminate\Http\JsonResponse;

final class DiamondWeightController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => DiamondWeight::orderBy('sort_order')->orderBy('id')->get()]);
    }

    public function store(DiamondCatalogRequest $request): JsonResponse
    {
        $weight = DiamondWeight::create($request->validated());

        return response()->json(['data' => $weight->refresh()], 201)->header('Cache-Control', 'private, no-store');
    }

    public function update(DiamondCatalogRequest $request, DiamondWeight $weight): JsonResponse
    {
        $weight->update($request->validated());

        return response()->json(['data' => $weight->refresh()])->header('Cache-Control', 'private, no-store');
    }
}
