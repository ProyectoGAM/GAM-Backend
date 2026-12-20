<?php

namespace App\Http\Controllers\Inventory;

use App\Actions\Inventory\WriteEggCatalogAction;
use App\Http\Requests\Inventory\EggCatalogRequest;
use App\Models\Inventory\EggColor;
use Illuminate\Http\JsonResponse;

final class EggColorController
{
    public function index(EggCatalogRequest $request): JsonResponse
    {
        return response()->json(['data' => EggColor::query()->orderBy('name')->get(['id', 'name', 'is_active'])]);
    }

    public function store(EggCatalogRequest $request, WriteEggCatalogAction $action): JsonResponse
    {
        return response()->json(['data' => $action->saveOption($request->user(), new EggColor, $request->validated())->only(['id', 'name', 'is_active'])], 201);
    }

    public function update(EggCatalogRequest $request, EggColor $color, WriteEggCatalogAction $action): JsonResponse
    {
        return response()->json(['data' => $action->saveOption($request->user(), $color, $request->validated())->only(['id', 'name', 'is_active'])]);
    }
}
