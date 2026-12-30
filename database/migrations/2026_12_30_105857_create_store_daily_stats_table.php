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
        Schema::create('store_daily_stats', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
            $table->date('stat_date');
            $table->unsignedTinyInteger('day_of_week');
            $table->unsignedInteger('sample_count');
            $table->unsignedTinyInteger('active_hours');
            $table->decimal('avg_wait_group', 8, 2);
            $table->unsignedInteger('peak_wait_group');
            $table->unsignedTinyInteger('peak_hour')->nullable();
            $table->decimal('avg_wait_time', 8, 2);
            $table->unsignedInteger('peak_wait_time');
            $table->decimal('lunch_avg_wait_group', 8, 2)->nullable();
            $table->decimal('lunch_avg_wait_time', 8, 2)->nullable();
            $table->decimal('tea_avg_wait_group', 8, 2)->nullable();
            $table->decimal('tea_avg_wait_time', 8, 2)->nullable();
            $table->decimal('dinner_avg_wait_group', 8, 2)->nullable();
            $table->decimal('dinner_avg_wait_time', 8, 2)->nullable();
            $table->decimal('quick_wait_rate', 5, 2)->nullable();
            $table->time('cutoff_time')->nullable();
            $table->unsignedSmallInteger('cutoff_minutes')->nullable();
            $table->timestamps();

            $table->unique(['store_id', 'stat_date']);
            $table->index(['stat_date', 'day_of_week']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('store_daily_stats');
    }
};
