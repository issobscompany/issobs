<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Operations ask to move a new recruit's start date; HR confirms. See App\Support\Attendance\StartDates. */
class StartDateChange extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['old_date' => 'date', 'new_date' => 'date', 'decided_at' => 'datetime'];

    protected static function booted(): void
    {
        $changed = function () {
            \App\Support\Attendance\Employment::flush();   // a later date waiting already greys those days
            \App\Support\Approvals\ApprovalInbox::flush();
        };
        static::saved($changed);
        static::deleted($changed);
    }

    public function employee()
    {
        return $this->belongsTo(employee::class);
    }

    public function client()
    {
        return $this->belongsTo(Client::class);
    }

    public function requester()
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function decider()
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function scopeWaiting($q)
    {
        return $q->where('start_date_changes.status', 'pending');
    }
}
