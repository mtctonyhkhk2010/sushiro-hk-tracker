<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StoreHourlyStat extends Model
{
    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'stat_date' => 'date',
            'hour' => 'integer',
            'day_of_week' => 'integer',
            'sample_count' => 'integer',
            'avg_wait_group' => 'float',
            'max_wait_group' => 'integer',
            'avg_wait_time' => 'float',
            'max_wait_time' => 'integer',
            'quick_wait_count' => 'integer',
        ];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }
}
