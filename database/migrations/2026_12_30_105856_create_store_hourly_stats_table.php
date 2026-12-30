<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('store_hourly_stats', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
            $table->date('stat_date');
            $table->unsignedTinyInteger('hour');
            $table->unsignedTinyInteger('day_of_week');
            $table->unsignedInteger('sample_count');
            $table->decimal('avg_wait_group', 8, 2);
            $table->unsignedInteger('max_wait_group');
            $table->decimal('avg_wait_time', 8, 2);
            $table->unsignedInteger('max_wait_time');
            $table->unsignedInteger('quick_wait_count');
            $table->timestamps();

            $table->unique(['store_id', 'stat_date', 'hour']);
            $table->index(['stat_date', 'hour']);
            $table->index(['stat_date', 'day_of_week', 'hour']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('store_hourly_stats');
    }
};
