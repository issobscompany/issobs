<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Cash released for overtime before any of it is paid: an amount set aside in a cash account
 * and given to an officer. Cash pay-outs draw on it (OvertimePayout::fund_id).
 *
 * The money stays on the cash account's balance until a pay-out takes it, but nothing else can
 * spend it (Bank::releasedForOvertime()). See App\Services\Overtime\OvertimeFunds.
 * The entries it pays are its list (entries(), App\Services\Overtime\OvertimeFundList).
 */
class OvertimeFund extends Model
{
    protected $fillable = ['field_id', 'bank_id', 'held_by', 'amount', 'released_on', 'notes', 'user_id'];

    protected $casts = [
        'released_on' => 'date',
        'closed_at' => 'datetime',
    ];

    public function setReleasedOnAttribute($v): void
    {
        $this->attributes['released_on'] = $v ? \Carbon\Carbon::parse($v)->toDateString() : null;   // plain date in every database
    }

    public function field()
    {
        return $this->belongsTo(Field::class);
    }

    public function bank()
    {
        return $this->belongsTo(Bank::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function closedBy()
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function lines()
    {
        return $this->hasMany(OvertimeFundLine::class)->orderBy('id');
    }

    public function payouts()
    {
        return $this->hasMany(OvertimePayout::class, 'fund_id');
    }

    /** The overtime that fills this fund: listed to be paid, and paid. */
    public function entries()
    {
        return $this->hasMany(Overtime::class, 'fund_id');
    }

    public function scopeOpen($q)
    {
        return $q->where('status', 'open');
    }

    public function isOpen(): bool
    {
        return $this->status === 'open';
    }

    /** Taken by its pay-outs: their totals, less what came back. Cancelled ones took nothing. */
    public function used(): float
    {
        return round((float) $this->payouts()->where('status', '!=', 'cancelled')->selectRaw('COALESCE(SUM(total - returned), 0) AS n')->value('n'), 2);
    }

    public function left(): float
    {
        return round((float) $this->amount - $this->used(), 2);
    }

    /** On the list and not taken out of the fund yet. */
    public function listed(): float
    {
        return round((float) $this->entries()->whereNull('payout_id')->whereNull('disbursed_at')->sum('amount'), 2);
    }

    /** Still to be filled with entries; below zero, how much to top up. */
    public function toFill(): float
    {
        return round($this->left() - $this->listed(), 2);
    }

    /** Head office sees every fund; an office its own (an all-office fund lists other offices' guards). */
    public function visibleTo(User $user): bool
    {
        return $user->canDo('banking.create') || $user->seesEveryOffice('overtime')
            || ($this->field_id && in_array((int) $this->field_id, Field::managedIds($user->field_id ? (int) $user->field_id : null), true));
    }

    /** Its own office and the sub-offices under it, or every office. */
    public function covers(int $fieldId): bool
    {
        return ! $this->field_id || in_array($fieldId, Field::managedIds((int) $this->field_id), true);
    }

    public function officeLabel(): string
    {
        return $this->field_id ? ($this->field?->name ?? 'office') : 'All offices';
    }

    public function label(): string
    {
        return 'Overtime fund #' . $this->id . ' — ' . $this->officeLabel();
    }
}
