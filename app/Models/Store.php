<?php

namespace App\Models;

use App\Enums\StoreStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use MatanYadaev\EloquentSpatial\Objects\Point;
use MatanYadaev\EloquentSpatial\Traits\HasSpatial;
use Spatie\Translatable\HasTranslations;

class Store extends Model
{
    use HasSpatial;
    use HasTranslations;

    public array $translatable = ['name'];

    protected $guarded = [

    ];

    protected $casts = [
        'location' => Point::class,
        'status' => StoreStatus::class,
        'store_queue' => 'array',
    ];

    public function getFallbackLocale(): string
    {
        return 'zh_HK';
    }

    public function records(): HasMany
    {
        return $this->hasMany(Record::class);
    }

    public function hourlyStats(): HasMany
    {
        return $this->hasMany(StoreHourlyStat::class);
    }

    public function dailyStats(): HasMany
    {
        return $this->hasMany(StoreDailyStat::class);
    }
}
