<?php

namespace App\Services;

use App\Models\CommuteRide;
use App\Models\CommuteSetting;
use App\Models\Transaction;
use Carbon\Carbon;
use Illuminate\Support\Collection;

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
     * Rows for the rides table, newest first: this week by day, earlier weeks of
     * this month by week, earlier months of this year by month, then by year.
     */
    public function rideRows(int $userId): Collection
    {
        $weekStart  = Carbon::today()->startOfWeek(Carbon::MONDAY);
        $monthStart = Carbon::today()->startOfMonth();
        $yearStart  = Carbon::today()->startOfYear();

        return CommuteRide::where('user_id', $userId)
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->get()
            ->groupBy(fn (CommuteRide $ride) => match (true) {
                $ride->date->gte($weekStart)  => $ride->date->format('D, M j, Y'),
                $ride->date->gte($monthStart) => $this->weekLabel($ride->date, $monthStart),
                $ride->date->gte($yearStart)  => $ride->date->format('F Y'),
                default                       => $ride->date->format('Y'),
            })
            ->map(fn ($rides, $label) => [
                'label'     => (string) $label,
                'count'     => $rides->count(),
                'total'     => $rides->sum('fare_saved'),
                'deletable' => $rides->filter(fn ($ride) => $ride->canBeDeleted())->values(),
            ])
            ->values();
    }

    /** Monday to Sunday, cut off at the 1st so a week stays inside this month. */
    private function weekLabel($date, $monthStart): string
    {
        $start = $date->copy()->startOfWeek(Carbon::MONDAY);
        $end   = $start->copy()->addDays(6);

        if ($start->lt($monthStart)) {
            $start = $monthStart;
        }

        return $start->format('M j') === $end->format('M j')
            ? $end->format('M j, Y')
            : $start->format('M j') . ' – ' . $end->format('M j, Y');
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
