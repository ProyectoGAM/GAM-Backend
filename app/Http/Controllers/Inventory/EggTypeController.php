<?php

namespace App\Http\Controllers\Inventory;

use App\Actions\Inventory\WriteEggCatalogAction;
use App\Http\Requests\Inventory\EggCatalogRequest;
use App\Models\Inventory\EggType;
use Illuminate\Http\JsonResponse;

final class EggTypeController
{
    public function index(EggCatalogRequest $request): JsonResponse
    {
        return response()->json(['data' => EggType::query()->orderBy('name')->get(['id', 'name', 'is_active'])]);
    }

    public function store(EggCatalogRequest $request, WriteEggCatalogAction $action): JsonResponse
    {
        return response()->json(['data' => $action->saveOption($request->user(), new EggType, $request->validated())->only(['id', 'name', 'is_active'])], 201);
    }

    public function update(EggCatalogRequest $request, EggType $type, WriteEggCatalogAction $action): JsonResponse
    {
        return response()->json(['data' => $action->saveOption($request->user(), $type, $request->validated())->only(['id', 'name', 'is_active'])]);
    }
}
