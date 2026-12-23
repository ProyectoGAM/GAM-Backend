<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['egg_types', 'egg_colors'] as $table) {
            Schema::create($table, function (Blueprint $t): void {
                $t->id();
                $t->string('name', 160);
                $t->boolean('is_active')->default(true);
                $t->timestampsTz();
            });
            DB::statement("CREATE UNIQUE INDEX {$table}_name_unique ON {$table} (lower(btrim(name)))");
            DB::statement("ALTER TABLE {$table} ADD CHECK (btrim(name) <> '')");
        }
        Schema::create('egg_presentation_prices', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('egg_presentation_id')->constrained()->restrictOnDelete();
            $t->foreignId('egg_type_id')->index()->constrained()->restrictOnDelete();
            $t->foreignId('egg_color_id')->index()->constrained()->restrictOnDelete();
            $t->integer('unit_price');
            $t->timestampsTz();
            $t->unique(['egg_presentation_id', 'egg_type_id', 'egg_color_id'], 'egg_price_combination_unique');
        });
        DB::statement('ALTER TABLE egg_presentation_prices ADD CHECK (unit_price >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('egg_presentation_prices');
        Schema::dropIfExists('egg_colors');
        Schema::dropIfExists('egg_types');
    }
};
