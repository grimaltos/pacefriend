<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'user_id',
    'laps_analyzed',
    'habit_counts',
    'issue_effectiveness',
    'car_fuel_history',
    'best_setups',
    'g61_synced_at',
])]
class DriverProfile extends Model
{
    protected function casts(): array
    {
        return [
            'laps_analyzed' => 'integer',
            'habit_counts' => 'array',
            'issue_effectiveness' => 'array',
            'car_fuel_history' => 'array',
            'best_setups' => 'array',
            'g61_synced_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
