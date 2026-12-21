<?php

namespace App\Http\Controllers\Inventory;

use App\Actions\Inventory\WriteEggCatalogAction;
use App\Http\Requests\Inventory\EggCatalogRequest;
use App\Models\Inventory\EggColor;
use App\Models\Inventory\EggPresentation;
use App\Models\Inventory\EggType;
use App\Services\Inventory\EggPresentationPriceResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

final class EggPresentationPriceController
{
    public function index(EggCatalogRequest $request, EggPresentation $presentation): JsonResponse
    {
        return response()->json(['data' => $presentation->prices()->orderBy('id')->get(['egg_type_id', 'egg_color_id', 'unit_price'])]);
    }

    public function resolve(EggCatalogRequest $request, EggPresentation $presentation, EggPresentationPriceResolver $resolver): JsonResponse
    {
        return response()->json(['data' => $resolver->resolve($presentation, EggType::query()->findOrFail($request->validated('egg_type_id')), EggColor::query()->findOrFail($request->validated('egg_color_id')))]);
    }

    public function store(EggCatalogRequest $request, EggPresentation $presentation, EggType $type, EggColor $color, WriteEggCatalogAction $action): JsonResponse
    {
        $price = $action->price($request->user(), $presentation, $type, $color, $request->integer('unit_price'), createOnly: $request->isMethod('POST'));

        return response()->json(['data' => $price->only(['egg_type_id', 'egg_color_id', 'unit_price'])], $price->wasRecentlyCreated ? 201 : 200);
    }

    public function destroy(EggCatalogRequest $request, EggPresentation $presentation, EggType $type, EggColor $color, WriteEggCatalogAction $action): Response
    {
        $action->price($request->user(), $presentation, $type, $color, null);

        return response()->noContent();
    }
}
