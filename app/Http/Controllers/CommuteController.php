<?php

namespace App\Http\Controllers;


use App\Models\CommuteRide;
use App\Models\CommuteSetting;
use App\Models\Transaction;
use App\Services\CommuteStatsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class CommuteController extends Controller
{
    public function __construct(private readonly CommuteStatsService $stats) {}

    public function index()
    {
        $setting = CommuteSetting::forUser(Auth::id());


        return view('commute.index', [
            'setting' => $setting,
            'stats'   => $this->stats->summary($setting),
            'rows' => $this->stats->rideRows(Auth::id()),
            'expenses' => Transaction::with(['account', 'feeTransaction'])
                ->where('user_id', Auth::id())
                ->where('category_id', $setting->category_id)
                ->orderByDesc('date')
                ->orderByDesc('id')
                ->get(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'date' => 'required|date|before_or_equal:today',
            'fare' => 'required|numeric|min:0',
        ]);

        $ride = CommuteRide::create([
            'user_id'    => Auth::id(),
            'date'       => $data['date'],
            'fare_saved' => round((float) $data['fare'], 2),
        ]);

        return redirect()->route('commute.index')
            ->with('success', 'Ride logged. You avoided KSh ' . number_format($ride->fare_saved) . ' in fare.');
    }

    public function destroy(CommuteRide $ride)
    {
        abort_unless((int) $ride->user_id === (int) Auth::id(), 403);

        if (! $ride->canBeDeleted()) {
            return redirect()->route('commute.index')
                ->withErrors(['ride' => 'Rides can only be deleted within 30 minutes of being logged.']);
        }

        $ride->delete();

        return redirect()->route('commute.index')->with('success', 'Ride removed.');
    }
}
