<?php

namespace App\Services;

use App\Models\CommuteRide;
use App\Models\CommuteSetting;
use App\Models\Transaction;

class CommuteStatsService
{
    public function summary(CommuteSetting $setting): array
    {
        $spent = $this->totalSpent($setting);
        $rides = CommuteRide::where('user_id', $setting->user_id)->get();
        $saved = (float) $rides->sum('fare_saved');

        $remaining = max(0, round($spent - $saved, 2));

        return [
            'spent'      => $spent,
            'saved'      => $saved,
            'remaining'  => $remaining,
            'profit'     => max(0, round($saved - $spent, 2)),
            'broke_even' => $spent > 0 && $remaining == 0,
            'progress'   => $spent > 0 ? min(100, (int) floor($saved / $spent * 100)) : 0,
            'rides'      => $rides->count(),
            'ride_days'  => $rides->unique(fn ($r) => $r->date->toDateString())->count(),
            // Commuting days still needed at the current two-way fare.
            'days_left'  => (int) ceil($remaining / $setting->daily_fare),
        ];
    }

    /**
     * Everything recorded in the bike category, plus the transaction fees
     * attached to those purchases. Soft-deleted rows are excluded by the model.
     */
    private function totalSpent(CommuteSetting $setting): float
    {
        $ids = Transaction::where('user_id', $setting->user_id)
            ->where('category_id', $setting->category_id)
            ->pluck('id');

        $purchases = Transaction::whereIn('id', $ids)->sum('amount');

        $fees = Transaction::where('is_transaction_fee', true)
            ->whereIn('fee_for_transaction_id', $ids)
            ->sum('amount');

        return round((float) $purchases + (float) $fees, 2);
    }
}
