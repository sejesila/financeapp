<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CommuteRide extends Model
{
    private const DELETE_WINDOW_MINUTES = 30;

    protected $fillable = ['user_id', 'date', 'fare_saved'];

    protected $casts = ['date' => 'date', 'fare_saved' => 'float'];

    public function canBeDeleted(): bool
    {
        return $this->created_at->gt(now()->subMinutes(self::DELETE_WINDOW_MINUTES));
    }
}
