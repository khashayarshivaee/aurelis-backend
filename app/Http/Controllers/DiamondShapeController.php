<?php

namespace App\Http\Controllers;

use App\Http\Requests\DiamondCatalogRequest;
use App\Models\DiamondShape;
use App\Models\DiamondWeight;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

final class DiamondShapeController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => DiamondShape::orderBy('sort_order')->orderBy('id')->get()]);
    }

    public function store(DiamondCatalogRequest $request): JsonResponse
    {
        $shape = DiamondShape::create($request->validated());

        return response()->json(['data' => $shape->refresh()], 201)->header('Cache-Control', 'private, no-store');
    }

    public function update(DiamondCatalogRequest $request, DiamondShape $shape): JsonResponse
    {
        $shape->update($request->validated());

        return response()->json(['data' => $shape->refresh()])->header('Cache-Control', 'private, no-store');
    }

    public function weights(DiamondShape $shape): JsonResponse
    {
        $weights = $shape->weights()->orderBy('sort_order')->orderBy('diamond_weights.id')->get();

        return response()->json(['data' => $weights->map(fn (DiamondWeight $weight): array => [
            ...$weight->toArray(), 'combination_active' => (bool) $weight->pivot->is_active,
        ])]);
    }

    public function updateWeights(DiamondCatalogRequest $request, DiamondShape $shape): JsonResponse
    {
        $ids = $request->validated('weight_ids');

        return DB::transaction(function () use ($shape, $ids): JsonResponse {
            $locked = DiamondShape::whereKey($shape->id)->lockForUpdate()->firstOrFail();
            $locked->weights()->syncWithoutDetaching(array_fill_keys($ids, ['is_active' => true]));
            DB::table('diamond_shape_weights')->where('diamond_shape_id', $locked->id)
                ->where('is_active', true)->whereNotIn('diamond_weight_id', $ids)
                ->update(['is_active' => false, 'updated_at' => now()]);

            return $this->weights($locked)->header('Cache-Control', 'private, no-store');
        }, 3);
    }
}
