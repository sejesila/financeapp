<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class ReferrerFloatReconciliation extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id', 'loan_given_id', 'transfer_id', 'amount', 'referrer_payout_id', 'component',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
    ];

    protected static function booted()
    {
        static::addGlobalScope('ownedByUser', function ($builder) {
            if (Auth::check()) {
                $builder->where('user_id', Auth::id());
            }
        });
    }

    public function loanGiven()
    {
        return $this->belongsTo(LoanGiven::class);
    }

    public function transfer()
    {
        return $this->belongsTo(Transfer::class);
    }

    public function payout()
    {
        return $this->belongsTo(ReferrerPayout::class, 'referrer_payout_id');
    }

    /**
     * The referrer this row belongs to. The table has no referrer_id column
     * (unlike ReferrerPayout / ReferrerRecovery), so it goes via the loan.
     */
    public function referrer()
    {
        return $this->hasOneThrough(
            Referrer::class,
            LoanGiven::class,
            'id',            // loans_given.id
            'id',            // referrers.id
            'loan_given_id', // this.loan_given_id
            'referrer_id'    // loans_given.referrer_id
        );
    }
}
