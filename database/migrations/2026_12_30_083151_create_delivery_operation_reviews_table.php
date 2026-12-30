<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Distingue recepción de revisión y conserva la identidad de ambas operaciones.
     */
    public function up(): void
    {
        Schema::create('delivery_operation_reviews', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('delivery_id')->constrained()->restrictOnDelete();
            $table->foreignId('submission_id')->unique()->constrained('customer_operations')->restrictOnDelete();
            $table->foreignId('decision_id')->nullable()->unique()->constrained('customer_operations')->restrictOnDelete();
            $table->enum('status', ['pending', 'approved', 'rejected'])->default('pending');
            $table->jsonb('snapshot');
            $table->timestampTz('occurred_at', 6);
            $table->timestampTz('received_at', 6);
            $table->timestampTz('reviewed_at', 6)->nullable();
            $table->text('decision_reason')->nullable();
            $table->index(['delivery_id', 'status']);
        });
        DB::statement("ALTER TABLE delivery_operation_reviews ADD CONSTRAINT delivery_operation_reviews_decision_check CHECK (
            (status = 'pending' AND decision_id IS NULL AND reviewed_at IS NULL)
            OR (status <> 'pending' AND decision_id IS NOT NULL AND reviewed_at IS NOT NULL
                AND (status <> 'rejected' OR COALESCE(length(btrim(decision_reason)), 0) > 0))
        )");
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_operation_reviews');
    }
};
