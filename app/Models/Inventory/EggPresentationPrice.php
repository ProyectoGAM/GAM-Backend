<?php

namespace App\Models\Inventory;

use Database\Factories\Inventory\EggPresentationPriceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['egg_type_id', 'egg_color_id', 'unit_price'])]
final class EggPresentationPrice extends Model
{
    /** @use HasFactory<EggPresentationPriceFactory> */
    use HasFactory;
}
