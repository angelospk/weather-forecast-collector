<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One fetch of one provider's forecast for one location on one local day
 * of that location.
 */
class ForecastRun extends Model
{
    use HasFactory;

    public const STATUS_PENDING = 'pending';

    public const STATUS_SUCCEEDED = 'succeeded';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'location_id', 'provider', 'issued_on', 'status', 'attempts',
        'fetched_at', 'error', 'raw_response',
    ];

    protected $hidden = ['raw_response'];

    protected function casts(): array
    {
        return [
            'issued_on' => 'date:Y-m-d',
            'fetched_at' => 'immutable_datetime',
            'attempts' => 'integer',
            'raw_response' => 'array',
        ];
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function hourlyForecasts(): HasMany
    {
        return $this->hasMany(HourlyForecast::class);
    }

    public function dailyForecasts(): HasMany
    {
        return $this->hasMany(DailyForecast::class);
    }

    public function scopeSucceeded(Builder $query): void
    {
        $query->where('status', self::STATUS_SUCCEEDED);
    }

    public function isSucceeded(): bool
    {
        return $this->status === self::STATUS_SUCCEEDED;
    }
}
