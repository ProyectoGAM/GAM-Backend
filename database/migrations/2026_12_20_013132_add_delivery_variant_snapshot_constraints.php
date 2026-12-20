<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const COLUMNS = ['delivery_loads' => 'items', 'delivery_stops' => 'items', 'deliveries' => 'returned_items'];

    public function up(): void
    {
        // Las líneas históricas no tienen clasificación. Solo se controlan las nuevas escrituras.
        foreach (self::COLUMNS as $table => $column) {
            DB::statement(<<<SQL
                ALTER TABLE {$table} ADD CONSTRAINT {$table}_variant_snapshot CHECK (
                    NOT jsonb_path_exists({$column}::jsonb,
                    '$[*] ? ((exists(@.egg_type_id) || exists(@.egg_color_id) || exists(@.load_line_id))
                        && (!(exists(@.egg_type_id)) || !(exists(@.egg_color_id)) || !(exists(@.load_line_id))
                        || !(exists(@.egg_type_name)) || !(exists(@.egg_color_name)) || !(exists(@.unit_price))
                        || !(exists(@.price_source)) || !(exists(@.currency))
                        || @.egg_type_id.type() != "number" || @.egg_color_id.type() != "number"
                        || @.load_line_id.type() != "string" || @.unit_price.type() != "number"
                        || @.unit_price < 0 || @.currency != "UYU"
                        || (@.price_source != "base" && @.price_source != "specific")))')
                ) NOT VALID
                SQL);
        }
    }

    public function down(): void
    {
        foreach (self::COLUMNS as $table => $column) {
            DB::statement("ALTER TABLE {$table} DROP CONSTRAINT {$table}_variant_snapshot");
        }
    }
};
