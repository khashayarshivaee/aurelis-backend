<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('diamond_shapes', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 100);
            $table->string('slug', 100)->unique();
            $table->string('icon_key', 100)->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('diamond_weights', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('carat_hundredths')->unique();
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        if (DB::getDriverName() === 'sqlite') {
            foreach (['INSERT', 'UPDATE'] as $event) {
                DB::statement("CREATE TRIGGER diamond_weights_positive_{$event} BEFORE {$event} ON diamond_weights
WHEN typeof(NEW.carat_hundredths) != 'integer' OR NEW.carat_hundredths <= 0
BEGIN SELECT RAISE(ABORT, 'carat_hundredths must be a positive integer'); END");
            }
        } else {
            DB::statement('ALTER TABLE diamond_weights ADD CONSTRAINT diamond_weights_positive CHECK (carat_hundredths > 0)');
        }

        Schema::create('diamond_shape_weights', function (Blueprint $table): void {
            $table->foreignId('diamond_shape_id')->constrained()->restrictOnDelete();
            $table->foreignId('diamond_weight_id')->constrained()->restrictOnDelete();
            $table->unique(['diamond_shape_id', 'diamond_weight_id']);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('diamond_shape_weights');
        Schema::dropIfExists('diamond_weights');
        Schema::dropIfExists('diamond_shapes');
    }
};
