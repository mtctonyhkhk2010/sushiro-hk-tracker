<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StoreDailyStat extends Model
{
    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'stat_date' => 'date',
            'day_of_week' => 'integer',
            'sample_count' => 'integer',
            'active_hours' => 'integer',
            'avg_wait_group' => 'float',
            'peak_wait_group' => 'integer',
            'peak_hour' => 'integer',
            'avg_wait_time' => 'float',
            'peak_wait_time' => 'integer',
            'lunch_avg_wait_group' => 'float',
            'lunch_avg_wait_time' => 'float',
            'tea_avg_wait_group' => 'float',
            'tea_avg_wait_time' => 'float',
            'dinner_avg_wait_group' => 'float',
            'dinner_avg_wait_time' => 'float',
            'quick_wait_rate' => 'float',
            'cutoff_minutes' => 'integer',
        ];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }
}
