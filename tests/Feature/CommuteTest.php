<?php

use App\Models\Account;
use App\Models\CommuteRide;
use App\Models\CommuteSetting;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(RefreshDatabase::class);

// ── Helpers ───────────────────────────────────────────────────────────────────

function makeCommuteRide(User $user, array $attributes = []): CommuteRide
{
    return CommuteRide::create(array_merge([
        'user_id'    => $user->id,
        'date'       => now()->toDateString(),
        'fare_saved' => 500,
    ], $attributes));
}

function makeBikeExpense(User $user, float $amount): Transaction
{
    $account = Account::factory()->create(['user_id' => $user->id, 'type' => 'mpesa']);

    return Transaction::factory()->create([
        'user_id'            => $user->id,
        'account_id'         => $account->id,
        'category_id'        => CommuteSetting::forUser($user->id)->category_id,
        'amount'             => $amount,
        'date'               => now()->toDateString(),
        'is_transaction_fee' => false,
    ]);
}

/** Matches the delete form of one ride in the rendered page. */
function deleteFormAction(CommuteRide $ride): string
{
    return 'action="' . route('commute.rides.destroy', $ride) . '"';
}

describe('Commute Page', function () {

    it('redirects guests to login', function () {
        $this->get(route('commute.index'))
            ->assertRedirect(route('login'));
    });

    it('shows the commute page and creates the default setting', function () {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('commute.index'))
            ->assertOk()
            ->assertViewIs('commute.index')
            ->assertSeeText('to start the break-even count');

        $this->assertDatabaseHas('commute_settings', ['user_id' => $user->id]);
    });

    it('only lists the rides of the logged in user', function () {
        $user = User::factory()->create();
        $mine = makeCommuteRide($user);
        makeCommuteRide(User::factory()->create());

        $response = $this->actingAs($user)->get(route('commute.index'));

        expect($response->viewData('rides')->pluck('id')->all())->toBe([$mine->id]);
    });

    it('paginates rides at 15 per page, newest first', function () {
        $user = User::factory()->create();
        $oldest = makeCommuteRide($user, ['date' => now()->subDays(20)->toDateString()]);

        foreach (range(1, 15) as $i) {
            makeCommuteRide($user);
        }

        $rides = $this->actingAs($user)
            ->get(route('commute.index'))
            ->viewData('rides');

        expect($rides->total())->toBe(16)
            ->and($rides->count())->toBe(15)
            ->and($rides->pluck('id')->all())->not->toContain($oldest->id);
    });
});

describe('Break-even Message', function () {

    it('shows the amount left to break even', function () {
        $user = User::factory()->create();
        makeBikeExpense($user, 15000);
        makeCommuteRide($user, ['fare_saved' => 4000]);

        $this->actingAs($user)
            ->get(route('commute.index'))
            ->assertSeeText('KES 11,000 left to break even.')
            ->assertDontSeeText('past break even');
    });

    it('says when the user has exactly broken even', function () {
        $user = User::factory()->create();
        makeBikeExpense($user, 15000);
        makeCommuteRide($user, ['fare_saved' => 15000]);

        $this->actingAs($user)
            ->get(route('commute.index'))
            ->assertSeeText('You have broken even.')
            ->assertDontSeeText('left to break even')
            ->assertDontSeeText('past break even');
    });

    it('shows the amount past break even', function () {
        $user = User::factory()->create();
        makeBikeExpense($user, 15000);
        makeCommuteRide($user, ['fare_saved' => 16500]);

        $this->actingAs($user)
            ->get(route('commute.index'))
            ->assertSeeText('KES 1,500 past break even.')
            ->assertDontSeeText('left to break even');
    });
});

describe('Logging a Ride', function () {

    it('records a ride with the fare saved', function () {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('commute.rides.store'), [
                'date' => now()->toDateString(),
                'fare' => 500,
            ])
            ->assertRedirect(route('commute.index'))
            ->assertSessionHas('success', 'Ride logged. You avoided KSh 500 in fare.');

        $ride = CommuteRide::sole();

        expect($ride->user_id)->toEqual($user->id)
            ->and($ride->fare_saved)->toEqual(500.0)
            ->and($ride->date->toDateString())->toBe(now()->toDateString());
    });

    it('allows several rides on the same day', function () {
        $user = User::factory()->create();

        foreach ([500, 100, 100] as $fare) {
            $this->actingAs($user)
                ->post(route('commute.rides.store'), [
                    'date' => now()->toDateString(),
                    'fare' => $fare,
                ])
                ->assertSessionHasNoErrors();
        }

        $this->assertDatabaseCount('commute_rides', 3);
    });

    it('allows a zero fare for a trip that would have been walked', function () {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('commute.rides.store'), [
                'date' => now()->toDateString(),
                'fare' => 0,
            ])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseCount('commute_rides', 1);
    });

    it('allows back-dating a ride', function () {
        $user = User::factory()->create();
        $date = now()->subWeek()->toDateString();

        $this->actingAs($user)
            ->post(route('commute.rides.store'), ['date' => $date, 'fare' => 500])
            ->assertSessionHasNoErrors();

        expect(CommuteRide::sole()->date->toDateString())->toBe($date);
    });

    it('validates required fields', function () {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('commute.rides.store'), [])
            ->assertSessionHasErrors(['date', 'fare']);
    });

    it('rejects a negative fare', function () {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('commute.rides.store'), [
                'date' => now()->toDateString(),
                'fare' => -50,
            ])
            ->assertSessionHasErrors(['fare']);

        $this->assertDatabaseCount('commute_rides', 0);
    });

    it('rejects a future date', function () {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('commute.rides.store'), [
                'date' => now()->addDay()->toDateString(),
                'fare' => 500,
            ])
            ->assertSessionHasErrors(['date']);

        $this->assertDatabaseCount('commute_rides', 0);
    });

    it('ignores a user_id sent in the request', function () {
        $user = User::factory()->create();
        $other = User::factory()->create();

        $this->actingAs($user)
            ->post(route('commute.rides.store'), [
                'user_id' => $other->id,
                'date'    => now()->toDateString(),
                'fare'    => 500,
            ]);

        expect(CommuteRide::sole()->user_id)->toEqual($user->id);
    });

    it('does not create a transaction or change account balances', function () {
        $user = User::factory()->create();
        $account = Account::factory()->create([
            'user_id'         => $user->id,
            'type'            => 'mpesa',
            'current_balance' => 1000,
            'initial_balance' => 1000,
        ]);

        $this->actingAs($user)
            ->post(route('commute.rides.store'), [
                'date' => now()->toDateString(),
                'fare' => 500,
            ]);

        $this->assertDatabaseCount('transactions', 0);
        expect((float) $account->refresh()->current_balance)->toEqual(1000.0);
    });
});

describe('Deleting a Ride — 30-Minute Window', function () {

    it('deletes a ride just inside the window', function () {
        $this->freezeSecond();
        $user = User::factory()->create();
        $ride = makeCommuteRide($user);

        $this->travel(29 * 60 + 59)->seconds();

        $this->actingAs($user)
            ->delete(route('commute.rides.destroy', $ride))
            ->assertRedirect(route('commute.index'))
            ->assertSessionHas('success', 'Ride removed.');

        $this->assertDatabaseMissing('commute_rides', ['id' => $ride->id]);
    });

    it('blocks deletion at exactly 30 minutes', function () {
        $this->freezeSecond();
        $user = User::factory()->create();
        $ride = makeCommuteRide($user);

        $this->travel(30)->minutes();

        $this->actingAs($user)
            ->delete(route('commute.rides.destroy', $ride))
            ->assertRedirect(route('commute.index'))
            ->assertSessionHasErrors(['ride']);

        $this->assertDatabaseHas('commute_rides', ['id' => $ride->id]);
    });

    it('bases the window on created_at not the ride date', function () {
        $user = User::factory()->create();
        $ride = makeCommuteRide($user, ['date' => now()->subWeek()->toDateString()]);

        $this->actingAs($user)
            ->delete(route('commute.rides.destroy', $ride))
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('commute_rides', ['id' => $ride->id]);
    });

    it('shows the delete button within the window', function () {
        $user = User::factory()->create();
        $ride = makeCommuteRide($user);

        $this->actingAs($user)
            ->get(route('commute.index'))
            ->assertSee(deleteFormAction($ride), false);
    });

    it('hides the delete button after the window', function () {
        $user = User::factory()->create();
        $ride = makeCommuteRide($user);

        $this->travel(31)->minutes();

        $this->actingAs($user)
            ->get(route('commute.index'))
            ->assertOk()
            ->assertDontSee(deleteFormAction($ride), false);
    });

    it('returns 403 when deleting another users ride', function () {
        $user = User::factory()->create();
        $ride = makeCommuteRide(User::factory()->create());

        $this->actingAs($user)
            ->delete(route('commute.rides.destroy', $ride))
            ->assertForbidden();

        $this->assertDatabaseHas('commute_rides', ['id' => $ride->id]);
    });
});
