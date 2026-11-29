<?php

namespace Tests\Unit\Services;

use App\Models\Account;
use App\Models\Category;
use App\Models\CommuteRide;
use App\Models\CommuteSetting;
use App\Models\Transaction;
use App\Models\User;
use App\Services\CommuteStatsService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CommuteStatsServiceTest extends TestCase
{
    use RefreshDatabase;

    private CommuteStatsService $service;
    private User $user;
    private CommuteSetting $setting;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = app(CommuteStatsService::class);
        $this->user    = User::factory()->create();

        $this->actingAs($this->user);

        $this->setting = CommuteSetting::forUser($this->user->id);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function makeExpense(float $amount, array $attributes = [], ?User $user = null): Transaction
    {
        $user ??= $this->user;

        $account = Account::factory()->create([
            'user_id' => $user->id,
            'type'    => 'mpesa',
        ]);

        return Transaction::factory()->create(array_merge([
            'user_id'            => $user->id,
            'account_id'         => $account->id,
            'category_id'        => $this->setting->category_id,
            'amount'             => $amount,
            'date'               => now()->toDateString(),
            'is_transaction_fee' => false,
        ], $attributes));
    }

    private function makeOtherCategory(string $name): Category
    {
        return Category::factory()->create([
            'user_id'   => $this->user->id,
            'name'      => $name,
            'type'      => 'expense',
            'parent_id' => null,
            'is_active' => true,
        ]);
    }

    private function makeFee(Transaction $purchase, float $amount): Transaction
    {
        return $this->makeExpense($amount, [
            'category_id'            => $this->makeOtherCategory('Transaction Fees')->id,
            'is_transaction_fee'     => true,
            'fee_for_transaction_id' => $purchase->id,
        ]);
    }

    private function makeRide(float $fare, ?string $date = null, ?User $user = null): CommuteRide
    {
        return CommuteRide::create([
            'user_id'    => ($user ?? $this->user)->id,
            'date'       => $date ?? now()->toDateString(),
            'fare_saved' => $fare,
        ]);
    }

    private function summary(): array
    {
        return $this->service->summary($this->setting);
    }

    // ── CommuteSetting::forUser ───────────────────────────────────────────────

    public function test_default_setting_uses_bike_commute_under_transport()
    {
        $this->assertEquals(500, $this->setting->daily_fare);
        $this->assertSame('Bike Commute', $this->setting->category->name);
        $this->assertSame('expense', $this->setting->category->type);
        $this->assertSame(
            'Transport',
            Category::find($this->setting->category->parent_id)->name
        );
    }

    public function test_default_setting_is_only_created_once()
    {
        $again = CommuteSetting::forUser($this->user->id);

        $this->assertSame($this->setting->id, $again->id);
        $this->assertDatabaseCount('commute_settings', 1);
    }

    public function test_existing_transport_category_is_reused()
    {
        $otherUser = User::factory()->create();

        // Models are scoped to the logged-in user.
        $this->actingAs($otherUser);

        $transport = Category::firstOrCreate(
            ['user_id' => $otherUser->id, 'name' => 'Transport', 'parent_id' => null],
            ['type' => 'expense', 'icon' => '🚌', 'is_active' => true]
        );

        $setting = CommuteSetting::forUser($otherUser->id);

        $this->assertSame($transport->id, (int) $setting->category->parent_id);
    }

    // ── summary: nothing recorded ─────────────────────────────────────────────

    public function test_empty_summary_is_all_zero_and_not_broken_even()
    {
        $summary = $this->summary();

        $this->assertEquals(0, $summary['spent']);
        $this->assertEquals(0, $summary['saved']);
        $this->assertEquals(0, $summary['remaining']);
        $this->assertEquals(0, $summary['profit']);
        $this->assertSame(0, $summary['progress']);
        $this->assertSame(0, $summary['rides']);
        $this->assertSame(0, $summary['ride_days']);
        $this->assertFalse($summary['broke_even']);
    }

    public function test_rides_without_any_spending_do_not_count_as_breaking_even()
    {
        $this->makeRide(500);

        $summary = $this->summary();

        $this->assertFalse($summary['broke_even']);
        $this->assertSame(0, $summary['progress']);
        $this->assertEquals(500, $summary['profit']);
    }

    // ── summary: spending ─────────────────────────────────────────────────────

    public function test_spent_sums_all_expenses_in_the_bike_category()
    {
        $this->makeExpense(10000);
        $this->makeExpense(5000);

        $this->assertEquals(15000, $this->summary()['spent']);
    }

    public function test_spent_includes_transaction_fees_of_bike_purchases()
    {
        $purchase = $this->makeExpense(10000);
        $this->makeFee($purchase, 100);

        $this->assertEquals(10100, $this->summary()['spent']);
    }

    public function test_spent_excludes_other_categories_and_their_fees()
    {
        $groceries = $this->makeExpense(800, [
            'category_id' => $this->makeOtherCategory('Groceries')->id,
        ]);
        $this->makeFee($groceries, 15);

        $this->assertEquals(0, $this->summary()['spent']);
    }

    public function test_spent_excludes_deleted_transactions()
    {
        $this->makeExpense(10000);
        $this->makeExpense(2000)->delete();

        $this->assertEquals(10000, $this->summary()['spent']);
    }

    public function test_spent_excludes_other_users_transactions()
    {
        $otherUser = User::factory()->create();

        // Act as the owner so the transaction observer can load the account.
        $this->actingAs($otherUser);
        $this->makeExpense(3000, [], $otherUser);

        $this->actingAs($this->user);

        $this->assertEquals(0, $this->summary()['spent']);
    }

    // ── summary: rides ────────────────────────────────────────────────────────

    public function test_saved_sums_the_fare_of_every_ride()
    {
        $this->makeRide(500);
        $this->makeRide(250);
        $this->makeRide(100.50);

        $this->assertEquals(850.50, $this->summary()['saved']);
    }

    public function test_several_rides_on_one_day_count_as_one_ride_day()
    {
        $this->makeRide(500);
        $this->makeRide(100);
        $this->makeRide(500, now()->subDay()->toDateString());

        $summary = $this->summary();

        $this->assertSame(3, $summary['rides']);
        $this->assertSame(2, $summary['ride_days']);
    }

    public function test_saved_excludes_other_users_rides()
    {
        $this->makeRide(500, null, User::factory()->create());

        $summary = $this->summary();

        $this->assertEquals(0, $summary['saved']);
        $this->assertSame(0, $summary['rides']);
    }

    public function test_changing_the_daily_fare_does_not_rewrite_saved_amounts()
    {
        $this->makeRide(500);

        $this->setting->update(['daily_fare' => 700]);

        $this->assertEquals(500, $this->summary()['saved']);
    }

    // ── summary: break-even ───────────────────────────────────────────────────

    public function test_reports_amount_left_before_breaking_even()
    {
        $this->makeExpense(15000);
        $this->makeRide(4000);

        $summary = $this->summary();

        $this->assertEquals(11000, $summary['remaining']);
        $this->assertEquals(0, $summary['profit']);
        $this->assertSame(26, $summary['progress']); // 26.67% rounds down
        $this->assertFalse($summary['broke_even']);
    }

    public function test_progress_does_not_reach_100_while_money_is_still_owed()
    {
        $this->makeExpense(15000);
        $this->makeRide(14999);

        $summary = $this->summary();

        $this->assertSame(99, $summary['progress']);
        $this->assertFalse($summary['broke_even']);
    }

    public function test_breaks_even_when_saved_equals_spent()
    {
        $this->makeExpense(15000);
        $this->makeRide(15000);

        $summary = $this->summary();

        $this->assertTrue($summary['broke_even']);
        $this->assertSame(100, $summary['progress']);
        $this->assertEquals(0, $summary['remaining']);
        $this->assertEquals(0, $summary['profit']);
    }

    public function test_reports_amount_past_break_even_and_caps_progress()
    {
        $this->makeExpense(15000);
        $this->makeRide(16500);

        $summary = $this->summary();

        $this->assertTrue($summary['broke_even']);
        $this->assertSame(100, $summary['progress']);
        $this->assertEquals(0, $summary['remaining']);
        $this->assertEquals(1500, $summary['profit']);
    }

    public function test_new_repair_costs_move_a_paid_off_bike_back_below_break_even()
    {
        $this->makeExpense(1000);
        $this->makeRide(1000);
        $this->makeExpense(400);

        $summary = $this->summary();

        $this->assertFalse($summary['broke_even']);
        $this->assertEquals(400, $summary['remaining']);
    }

    // ── rideRows ──────────────────────────────────────────────────────────────

    private function rowLabels(): array
    {
        return $this->service->rideRows($this->user->id)->pluck('label')->all();
    }

    public function test_current_week_shows_one_row_per_day()
    {
        $this->travelTo(Carbon::parse('2026-11-18 12:00')); // Wednesday

        $this->makeRide(500, '2026-11-16');
        $this->makeRide(500, '2026-11-18');
        $this->makeRide(100, '2026-11-18');

        $rows = $this->service->rideRows($this->user->id);

        $this->assertSame(['Wed, Nov 18, 2026', 'Mon, Nov 16, 2026'], $rows->pluck('label')->all());
        $this->assertSame(2, $rows[0]['count']);
        $this->assertEquals(600, $rows[0]['total']);
    }

    public function test_a_week_collapses_into_one_row_once_it_ends()
    {
        $this->makeRide(500, '2026-11-28');
        $this->makeRide(100, '2026-11-29');

        $this->travelTo(Carbon::parse('2026-11-29 23:00')); // Sunday
        $this->assertCount(2, $this->rowLabels());

        $this->travelTo(Carbon::parse('2026-11-30 01:00')); // Monday
        $this->assertSame(['Nov 23 – Nov 29, 2026'], $this->rowLabels());
    }

    public function test_older_rides_are_grouped_by_week_month_and_year()
    {
        $this->travelTo(Carbon::parse('2026-11-18 12:00'));

        foreach (['2026-11-10', '2026-11-12', '2026-11-01', '2026-10-30', '2026-10-05', '2025-12-31', '2025-03-01'] as $date) {
            $this->makeRide(100, $date);
        }

        $rows = $this->service->rideRows($this->user->id);

        $this->assertSame(
            ['Nov 9 – Nov 15, 2026', 'Nov 1, 2026', 'October 2026', '2025'],
            $rows->pluck('label')->all()
        );
        $this->assertSame([2, 1, 2, 2], $rows->pluck('count')->all());
        $this->assertEquals(700, $rows->sum('total'));
    }

    public function test_current_week_stays_daily_across_a_month_boundary()
    {
        $this->travelTo(Carbon::parse('2026-12-02 12:00'));

        $this->makeRide(500, '2026-11-30');

        $this->assertSame(['Mon, Nov 30, 2026'], $this->rowLabels());
    }

    public function test_ride_rows_exclude_other_users()
    {
        $this->makeRide(500, null, User::factory()->create());

        $this->assertSame([], $this->rowLabels());
    }
}
