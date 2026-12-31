<?php

namespace App\Support\Attendance;

use App\Models\Attendance;
use App\Models\Client;
use App\Models\employee;
use App\Models\EmployeeMovement;
use App\Models\GuardPosting;
use App\Models\StartDateChange;
use App\Models\User;
use App\Support\EmployeeMovements;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A new recruit who did not start on the day HR has. He is not absent: he had not started.
 *
 *   Operations   on the attendance sheet, give the day he really started (request()).
 *   Meanwhile    he stays Active and on the sheet. When the day is later, the days before it are
 *                greyed at once and can't be marked (Employment), as with a termination waiting.
 *   HR           confirms or declines (pending employees page, /approvals). Confirming moves the
 *                joining date everywhere: HR movement, employee, attendance, and the start-date
 *                deduction (AttendancePay), which only ever uses a confirmed date.
 *
 * Absences marked by hand on the days before he started are removed when HR confirms, so the
 * same day is never deducted twice. Any other mark on those days stops the change.
 */
final class StartDates
{
    /** The hire or re-instatement he is working under, and its date (null: not recorded). */
    public static function current(employee $guard): array
    {
        $m = EmployeeMovement::where('employee_id', $guard->id)->where('status', EmployeeMovements::APPROVED)
            ->whereIn('type', [EmployeeMovements::HIRE, EmployeeMovements::REINSTATEMENT])
            ->orderByRaw('effective_date IS NULL')->orderByDesc('effective_date')->orderByDesc('id')->first();
        $date = $m?->effective_date ?? ($guard->date_of_joining ? Carbon::parse($guard->date_of_joining) : null);

        return ['movement' => $m, 'date' => $date?->toDateString()];
    }

    /** Operations may still move a start date this recent: it began this month or last month. */
    public static function isRecent(?string $date): bool
    {
        return $date !== null && $date >= now()->subMonthNoOverflow()->startOfMonth()->toDateString();
    }

    /**
     * For the sheet: guards who started recently => ['date', 'waiting' => StartDateChange|null].
     *
     * @return array<int, array{date: string, waiting: ?StartDateChange}>
     */
    public static function recent(array $employeeIds): array
    {
        $ids = $employeeIds ?: [0];
        $since = now()->subMonthNoOverflow()->startOfMonth()->toDateString();
        $waiting = StartDateChange::waiting()->with('requester:id,name')->whereIn('employee_id', $ids)->get()->keyBy('employee_id');
        $maybe = EmployeeMovement::whereIn('employee_id', $ids)->where('status', EmployeeMovements::APPROVED)
            ->whereIn('type', [EmployeeMovements::HIRE, EmployeeMovements::REINSTATEMENT])->whereDate('effective_date', '>=', $since)->pluck('employee_id')
            ->merge(employee::whereIn('id', $ids)->whereDate('date_of_joining', '>=', $since)->pluck('id'))
            ->merge($waiting->keys())->unique();
        $out = [];
        foreach (employee::whereIn('id', $maybe->all() ?: [0])->get() as $g) {
            $date = self::current($g)['date'];
            if (self::isRecent($date) || $waiting->has($g->id)) {
                $out[(int) $g->id] = ['date' => $date, 'waiting' => $waiting->get($g->id)];
            }
        }

        return $out;
    }

    /** Ask HR to move the start date. Asking again while one waits replaces it. */
    public static function request(employee $guard, Client $client, string $newDate, ?string $note, User $by): StartDateChange
    {
        $new = Carbon::parse($newDate)->toDateString();
        ['movement' => $m, 'date' => $old] = self::current($guard);

        if ($guard->status !== 'Active') {
            self::stop($guard->name . ' is not active, so the start date cannot be changed here.');
        }
        if (! self::isRecent($old)) {
            self::stop($guard->name . ($old ? ' started on ' . self::d($old) . ': ' : ' has no recent start date: ') . 'only a start this month or last month can be moved here. Ask HR.');
        }
        if ($new === $old) {
            self::stop('That is already the start date.');
        }
        if (! self::isRecent($new) || $new > now()->addDays(31)->toDateString()) {
            self::stop('Choose a day from ' . now()->subMonthNoOverflow()->startOfMonth()->format('j M Y') . ' to ' . now()->addDays(31)->format('j M Y') . '.');
        }
        self::check($guard, $m, $old, $new);

        return DB::transaction(function () use ($guard, $client, $m, $old, $new, $note, $by) {
            StartDateChange::waiting()->where('employee_id', $guard->id)->lockForUpdate()->get()
                ->each(fn ($c) => $c->update(['status' => 'cancelled', 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => 'Replaced by a new date.']));

            return StartDateChange::create(['employee_id' => $guard->id, 'client_id' => $client->id, 'movement_id' => $m?->id, 'old_date' => $old, 'new_date' => $new,
                'status' => 'pending', 'note' => ($note = trim((string) $note)) === '' ? null : mb_substr($note, 0, 255), 'requested_by' => $by->id]);
        });
    }

    /** HR confirms: the start date moves everywhere. False when it was decided already. */
    public static function confirm(StartDateChange $change, User $by): bool
    {
        return DB::transaction(function () use ($change, $by) {
            $change = StartDateChange::whereKey($change->id)->lockForUpdate()->firstOrFail();
            if ($change->status !== 'pending') {
                return false;
            }
            $guard = employee::findOrFail($change->employee_id);
            ['movement' => $m, 'date' => $now] = self::current($guard);
            $old = $change->old_date?->toDateString();
            $new = $change->new_date->toDateString();
            if ($now !== $old) {
                self::stop($guard->name . "'s start date was changed to " . ($now ? self::d($now) : 'none') . ' after this was asked. Decline it, and ask again if it is still wrong.');
            }
            self::check($guard, $m, $old, $new);

            $cleared = $new > $old ? self::marks($guard, $old, $new)->each->delete()->count() : 0;
            $note = 'Started ' . self::d($new) . ', not ' . self::d($old) . ' (from the attendance sheet).';
            if ($m) {
                $m->update(['effective_date' => $new, 'date_estimated' => false, 'note' => mb_substr(trim(($m->note ? $m->note . ' · ' : '') . $note), 0, 255)]);
            } else {
                EmployeeMovements::record($guard, EmployeeMovements::HIRE, EmployeeMovements::APPROVED, $new, ['source' => 'attendance', 'note' => $note, 'user_id' => $by->id]);
            }
            if (! $m || $m->type === EmployeeMovements::HIRE) {
                employee::whereKey($guard->id)->update(['date_of_joining' => $new]);
            }
            if ($new < $old) {
                // Started earlier: his first posting starts with him, so those days can be marked.
                $first = GuardPosting::where('employee_id', $guard->id)->orderBy('started_on')->orderBy('id')->first();
                if ($first && $first->started_on->toDateString() > $new) {
                    $first->update(['started_on' => $new]);
                }
            }
            $change->update(['status' => 'approved', 'decided_by' => $by->id, 'decided_at' => now(), 'absences_cleared' => $cleared]);

            return true;
        });
    }

    /** HR declines, or whoever asked (or HR) withdraws: nothing moves, the days open again. */
    public static function close(StartDateChange $change, User $by, string $status, ?string $note): bool
    {
        return DB::transaction(function () use ($change, $by, $status, $note) {
            $change = StartDateChange::whereKey($change->id)->lockForUpdate()->firstOrFail();
            if ($change->status !== 'pending') {
                return false;
            }
            $change->update(['status' => $status, 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => $note ? mb_substr(trim($note), 0, 255) : null]);

            return true;
        });
    }

    /** Stop when the guard was marked as anything but absent before the new date, or was still employed before it. */
    private static function check(employee $guard, ?EmployeeMovement $m, string $old, string $new): void
    {
        if ($new > $old) {
            foreach (self::marks($guard, $old, $new) as $r) {
                $on = $r->work_date->format('j M');
                if ($r->overtime_id) {
                    self::stop('Overtime entry #' . $r->overtime_id . ' names ' . $guard->name . ' on ' . $on . '. Change or delete that entry first.');
                }
                if ($r->status !== Attendance::ABSENT) {
                    self::stop($guard->name . ' is marked ' . (Attendance::LABELS[$r->status] ?? $r->status) . ' on ' . $on . ', before the new start date. Clear that mark first, or choose an earlier day.');
                }
            }
        } elseif ($m?->type === EmployeeMovements::REINSTATEMENT) {
            $ended = EmployeeMovement::where('employee_id', $guard->id)->where('type', EmployeeMovements::TERMINATION)->where('status', EmployeeMovements::APPROVED)
                ->whereDate('effective_date', '<=', $old)->max('effective_date');
            if ($ended && $new <= substr((string) $ended, 0, 10)) {
                self::stop($guard->name . "'s earlier employment ended on " . self::d(substr((string) $ended, 0, 10)) . ': choose a day after it.');
            }
        }
    }

    /** What is on the sheet for him from the old start to the day before the new one. */
    private static function marks(employee $guard, string $old, string $new)
    {
        return Attendance::where('employee_id', $guard->id)->whereDate('work_date', '>=', $old)->whereDate('work_date', '<', $new)->orderBy('work_date')->get();
    }

    private static function d(string $date): string
    {
        return Carbon::parse($date)->format('j M Y');
    }

    private static function stop(string $why): never
    {
        throw ValidationException::withMessages(['start_date' => $why]);
    }
}
