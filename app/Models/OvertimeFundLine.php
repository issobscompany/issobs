<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One amount put into an overtime fund: cash already in the account, a bank withdrawal, or money carried forward from another fund. */
class OvertimeFundLine extends Model
{
    public const METHODS = ['cash' => 'Cash in hand', 'cheque' => 'Cheque cashed', 'withdrawal' => 'Cash withdrawal', 'carry' => 'Carried forward'];

    protected $fillable = ['overtime_fund_id', 'source_bank_id', 'account_transfer_id', 'from_fund_id', 'method', 'reference', 'amount', 'released_on', 'user_id'];

    protected $casts = ['released_on' => 'date'];

    public function setReleasedOnAttribute($v): void
    {
        $this->attributes['released_on'] = $v ? \Carbon\Carbon::parse($v)->toDateString() : null;
    }

    public function source()
    {
        return $this->belongsTo(Bank::class, 'source_bank_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
