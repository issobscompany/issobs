<?php

namespace App\Support\Attendance;

use App\Models\Attendance;
use App\Models\employee;
use App\Models\EmployeeMovement;
use App\Models\Overtime;
use App\Models\Salary;
use App\Models\StartDateChange;
use App\Support\EmployeeMovements;
use App\Support\PayrollMonth;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Two salary amounts worked out from start dates and attendance, handled like AbsentDeduction
 * (filled when salaries are added, reviewed and applied by Finance, logged, never on a paid salary).
 *
 *  start    salaries.amnt_ded_cof_start_date
 *           days of the month before he started x gross (basic + allowances) / 30. The start date is
 *           the one HR has confirmed. Not an absence: those days are not on the sheet at all.
 *
 *  weekly   salaries.overtime (the part in overtime_weekly)
 *           GH₵30 for every week, Monday to Sunday, he worked all seven days with no day off.
 *           A week belongs to the month its Sunday is in, so it is paid once. It does not count when
 *             - he is a new recruit (by default: the month he started in);
 *             - he was off, absent, sick or on pass on any day;
 *             - an overtime entry already pays work in it that would earn it: off-day work, or a
 *               shift he was moved to on overtime. A double duty is extra work and changes nothing;
 *             - a day is not marked yet, or awaits review: shown, so it can be completed.
 *           The other side of the same rule: blockedOffDay() keeps him out of off-day overtime.
 */
class AttendancePay
{
    public const KINDS = ['start' => 'Start-date deduction', 'weekly' => 'Weekly overtime'];
    public const BASES = ['gross' => 'Gross (basic + allowances)', 'basic' => 'Basic salary'];
    public const DIVISORS = ['30' => '30 days', 'month_days' => 'Days in the month (28-31)', '26' => '26 days'];
    public const RECRUITS = ['month' => 'the month they start in', '30' => 'their first 30 days', '60' => 'their first 60 days', '90' => 'their first 90 days'];

    public const WEEK = [
        'earned' => 'Worked all 7 days',
        'off' => 'Had a day off',
        'away' => 'Absent, sick, on pass or left',
        'entry' => 'Paid by an overtime entry',
        'recruit' => 'New recruit',
        'check' => 'Days not marked yet',
        'open' => 'Week not over',
    ];

    // ------------------------------------------------------------------ settings

    public static function settings(): array
    {
        $row = DB::table('attendance_pay_settings')->orderByDesc('id')->first();

        return [
            'start_basis' => isset(self::BASES[$row->start_basis ?? '']) ? $row->start_basis : 'gross',
            'start_divisor' => isset(self::DIVISORS[$row->start_divisor ?? '']) ? $row->start_divisor : '30',
            'start_auto' => $row ? (bool) $row->start_auto : true,
            'weekly_rate' => $row ? round((float) $row->weekly_rate, 2) : 30.0,
            'weekly_auto' => $row ? (bool) $row->weekly_auto : true,
            'recruit_rule' => isset(self::RECRUITS[$row->recruit_rule ?? '']) ? $row->recruit_rule : 'month',
            'user_id' => $row->user_id ?? null,
            'updated_at' => $row->updated_at ?? null,
        ];
    }

    public static function saveSettings(array $s, ?int $userId): void
    {
        DB::table('attendance_pay_settings')->insert(collect($s)->only(['start_basis', 'start_divisor', 'start_auto', 'weekly_rate', 'weekly_auto', 'recruit_rule'])->all()
            + ['user_id' => $userId, 'created_at' => now(), 'updated_at' => now()]);
    }

    // ------------------------------------------------------------------ start date

    /**
     * Employees who started after the 1st of the month: [id => [days, start, waiting]].
     * days: days of the month before the start on which they were not employed.
     */
    public static function startDays(array $employeeIds, CarbonInterface|string $month): array
    {
        [$first, $end] = self::bounds($month);
        $out = [];
        foreach (array_chunk(array_values(array_unique($employeeIds)), 1000) as $ids) {
            $moves = EmployeeMovement::whereIn('employee_id', $ids)->where('status', EmployeeMovements::APPROVED)
                ->whereIn('type', [EmployeeMovements::HIRE, EmployeeMovements::REINSTATEMENT])
                ->whereDate('effective_date', '>', $first->toDateString())->whereDate('effective_date', '<=', $end->copy()->addDays(62)->toDateString())
                ->pluck('employee_id');
            $joined = employee::whereIn('id', $ids)->whereDate('date_of_joining', '>', $first->toDateString())->whereDate('date_of_joining', '<=', $end->copy()->addDays(62)->toDateString())->pluck('id');
            $guards = employee::whereIn('id', $moves->merge($joined)->unique()->all() ?: [0])->get();
            $waiting = StartDateChange::waiting()->whereIn('employee_id', $guards->pluck('id')->all() ?: [0])->get()->keyBy('employee_id');
            foreach ($guards as $g) {
                $windows = Employment::windows($g, true);
                if (count($windows) === 1 && $windows[0][0] === null && $g->date_of_joining) {
                    $windows[0][0] = Carbon::parse($g->date_of_joining)->toDateString();   // no dated movement: the date on the employee
                }
                $start = collect($windows)->pluck(0)->filter()->last(fn ($d) => $d > $first->toDateString());
                if (! $start) {
                    continue;
                }
                $days = 0;
                for ($d = $first->copy(); $d->lte($end) && $d->toDateString() < $start; $d->addDay()) {
                    $on = $d->toDateString();
                    $days += collect($windows)->contains(fn ($w) => ($w[0] === null || $on >= $w[0]) && ($w[1] === null || $on <= $w[1])) ? 0 : 1;
                }
                if ($days) {
                    $out[(int) $g->id] = ['days' => $days, 'start' => $start, 'waiting' => $waiting->get($g->id)?->new_date];
                }
            }
        }

        return $out;
    }

    /** Pay for the days before the start: days x base / divisor, never more than the base. */
    public static function startAmount(int $days, float $basic, float $allowances, CarbonInterface|string $month, ?array $settings = null): float
    {
        $s = $settings ?? self::settings();
        $base = $basic + ($s['start_basis'] === 'gross' ? $allowances : 0);
        [$first, $end] = self::bounds($month);
        $div = $s['start_divisor'] === 'month_days' ? $end->day : (int) $s['start_divisor'];

        return $days >= $end->day ? round($base, 2) : round(min($base, $base * $days / $div), 2);
    }

    // ------------------------------------------------------------------ weekly overtime

    /** The weeks paid with a month: Monday => Sunday, for each Sunday in it. */
    public static function weeks(CarbonInterface|string $month): array
    {
        [$first, $end] = self::bounds($month);
        $out = [];
        for ($sun = $first->copy()->endOfWeek(CarbonInterface::SUNDAY)->startOfDay(); $sun->lte($end); $sun->addWeek()) {
            $out[$sun->copy()->subDays(6)->toDateString()] = $sun->toDateString();
        }

        return $out;
    }

    /**
     * Each guard with attendance in the month's weeks: [id => ['weeks' => [Monday => state], 'earned' => n]].
     * States are the keys of WEEK.
     */
    public static function weekly(array $employeeIds, CarbonInterface|string $month, ?array $settings = null): array
    {
        $s = $settings ?? self::settings();
        $weeks = self::weeks($month);
        $from = array_key_first($weeks);
        $to = end($weeks);
        $today = Carbon::today()->toDateString();
        $out = [];
        foreach (array_chunk(array_values(array_unique($employeeIds)), 500) as $ids) {
            $rows = self::marks($ids, $from, $to);
            $entries = self::offDayEntries($ids, $from, $to);
            $hired = self::hireDates(array_keys($rows));
            $shifts = self::ownShifts(array_keys($rows));
            $left = self::whoLeft(array_keys($rows));
            foreach ($rows as $id => $days) {
                $states = [];
                foreach ($weeks as $mon => $sun) {
                    $states[$mon] = match (true) {
                        self::isRecruit($hired[$id] ?? null, $mon, $s['recruit_rule']) => 'recruit',
                        collect($entries[$id] ?? [])->contains(fn ($d) => $d >= $mon && $d <= $sun) => 'entry',
                        default => self::weekState($days, $mon, $sun >= $today, $shifts[$id] ?? null),
                    };
                    if (in_array($states[$mon], ['check', 'open'], true) && isset($left[$id]) && ! Employment::worksOn($left[$id], $sun)) {
                        $states[$mon] = 'away';
                    }
                }
                $out[$id] = ['weeks' => $states, 'earned' => count(array_keys($states, 'earned', true))];
            }
        }

        return $out;
    }

    /** One week from the sheet. $open: its Sunday is today or later. $shift: his own shift, when fixed. */
    private static function weekState(array $days, string $mon, bool $open, ?string $shift): string
    {
        $blank = false;
        for ($d = Carbon::parse($mon), $i = 0; $i < 7; $i++, $d->addDay()) {
            $marks = collect($days[$d->toDateString()] ?? []);
            $own = $marks->whereNull('overtime_id');
            if ($own->contains('status', Attendance::PRESENT)) {
                continue;
            }
            if ($marks->contains('status', Attendance::OFF)) {
                return 'off';
            }
            if ($marks->whereIn('status', [Attendance::ABSENT, Attendance::SICK, Attendance::PASS, Attendance::TERMINATED])->isNotEmpty()) {
                return 'away';
            }
            // Only there on overtime, instead of his own shift: the entry pays that day.
            if ($marks->contains(fn ($r) => $r->overtime_id && ($r->moved_from_client_id || $r->shift === $shift))) {
                return 'entry';
            }
            $blank = true;
        }

        return $blank ? ($open ? 'open' : 'check') : 'earned';
    }

    /**
     * Guards who can't be entered for off-day overtime on a date: the weekly overtime pays it with
     * the salary. Not a new recruit, on the attendance sheet, and nothing else that week (a day off,
     * an absence) that would lose him the weekly overtime. So a worked off day is paid exactly once.
     *
     * @return array<int, true>
     */
    public static function blockedOffDay(array $employeeIds, string $date): array
    {
        $s = self::settings();
        if ($s['weekly_rate'] <= 0 || ! $employeeIds) {
            return [];
        }
        $mon = Carbon::parse($date)->startOfWeek(CarbonInterface::MONDAY)->toDateString();
        $sun = Carbon::parse($mon)->addDays(6)->toDateString();
        $rows = self::marks($employeeIds, Carbon::parse($mon)->subWeek()->toDateString(), $sun);
        $hired = self::hireDates(array_keys($rows));
        $shifts = self::ownShifts(array_keys($rows));
        $entries = self::offDayEntries(array_keys($rows), $mon, $sun);   // that week is already paid by entry
        $out = [];
        foreach ($rows as $id => $days) {
            if (! isset($entries[$id]) && ! self::isRecruit($hired[$id] ?? null, $mon, $s['recruit_rule'])
                && in_array(self::weekState($days, $mon, true, $shifts[$id] ?? null), ['open', 'earned'], true)) {
                $out[$id] = true;
            }
        }

        return $out;
    }

    /** [employee => [date => rows]] */
    private static function marks(array $ids, string $from, string $to): array
    {
        $out = [];
        foreach (DB::table('attendances')->whereIn('employee_id', $ids ?: [0])->whereDate('work_date', '>=', $from)->whereDate('work_date', '<=', $to)
            ->get(['employee_id', 'work_date', 'shift', 'status', 'overtime_id', 'moved_from_client_id']) as $r) {
            $out[(int) $r->employee_id][substr((string) $r->work_date, 0, 10)][] = $r;
        }

        return $out;
    }

    /** [employee => day|night] at the client he is posted to now. */
    private static function ownShifts(array $ids): array
    {
        return DB::table('client_employee')->join('employees', fn ($j) => $j->on('employees.id', '=', 'client_employee.employee_id')->on('employees.client_id', '=', 'client_employee.client_id'))
            ->whereIn('client_employee.employee_id', $ids ?: [0])->whereIn('client_employee.shift', Attendance::SHIFTS)->orderBy('client_employee.id')
            ->pluck('client_employee.shift', 'client_employee.employee_id')->all();
    }

    /** Guards with an end of employment on record: their blank days may be after it. */
    private static function whoLeft(array $ids): array
    {
        $ended = EmployeeMovement::whereIn('employee_id', $ids ?: [0])->where('type', EmployeeMovements::TERMINATION)
            ->whereIn('status', [EmployeeMovements::APPROVED, EmployeeMovements::PENDING])->pluck('employee_id');

        return employee::whereIn('id', $ids ?: [0])->where(fn ($q) => $q->whereIn('id', $ended->all() ?: [0])->orWhere('status', 'Terminated'))->get()->keyBy('id')->all();
    }

    private static function offDayEntries(array $ids, string $from, string $to): array
    {
        $out = [];
        foreach (Overtime::whereIn('ot_employee_id', $ids ?: [0])->where('type', 'off_day')->whereDate('entry_date', '>=', $from)->whereDate('entry_date', '<=', $to)->get() as $o) {
            if (! $o->isRejected()) {
                $out[(int) $o->ot_employee_id][] = $o->entry_date->toDateString();
            }
        }

        return $out;
    }

    /** First joining date per employee: HR movement, else the date on the employee. */
    private static function hireDates(array $ids): array
    {
        $out = employee::whereIn('id', $ids ?: [0])->whereNotNull('date_of_joining')->pluck('date_of_joining', 'id')->map(fn ($d) => Carbon::parse($d)->toDateString())->all();
        foreach (EmployeeMovement::whereIn('employee_id', $ids ?: [0])->where('type', EmployeeMovements::HIRE)->where('status', EmployeeMovements::APPROVED)
            ->whereNotNull('effective_date')->where('date_estimated', false)->orderBy('id')->get(['employee_id', 'effective_date']) as $m) {
            $out[(int) $m->employee_id] = $m->effective_date->toDateString();
        }

        return $out;
    }

    /** Still a new recruit in the week that starts on this Monday? */
    private static function isRecruit(?string $hired, string $monday, string $rule): bool
    {
        if (! $hired) {
            return false;
        }

        return $rule === 'month'
            ? $monday <= Carbon::parse($hired)->endOfMonth()->toDateString()
            : $monday < Carbon::parse($hired)->addDays((int) $rule)->toDateString();
    }

    // ------------------------------------------------------------------ salaries

    /**
     * Fill both amounts on salary rows about to be inserted (SalaryController::store).
     *
     * @return array{0: Collection, 1: array{start: array<int>, weekly: array<int>}}
     */
    public static function fillNewRows(Collection $rows, CarbonInterface|string $month): array
    {
        $s = self::settings();
        $ids = $rows->pluck('employee_id')->map(fn ($id) => (int) $id)->all();
        $start = $s['start_auto'] && $ids ? self::startDays($ids, $month) : [];
        $weekly = $s['weekly_auto'] && $s['weekly_rate'] > 0 && $ids ? self::weekly($ids, $month, $s) : [];
        $filled = ['start' => [], 'weekly' => []];
        $rows = $rows->map(function ($row) use ($start, $weekly, $month, $s, &$filled) {
            $id = (int) $row['employee_id'];
            $ded = isset($start[$id]) ? self::startAmount($start[$id]['days'], (float) $row['basic_salary'], (float) $row['allowances'], $month, $s) : 0.0;
            $ot = round(($weekly[$id]['earned'] ?? 0) * $s['weekly_rate'], 2);
            if ($ded > 0) {
                $filled['start'][] = $id;
            }
            if ($ot > 0) {
                $filled['weekly'][] = $id;
            }

            // Salary::insert() needs the same keys on every row.
            return $row + ['amnt_ded_cof_start_date' => $ded ?: null, 'overtime' => $ot ?: null, 'overtime_weekly' => $ot ?: null];
        });

        return [$rows, $filled];
    }

    /** Log what fillNewRows() filled, once the rows have ids. */
    public static function logNewRows(CarbonInterface|string $month, array $filled, ?int $userId): void
    {
        foreach ($filled as $kind => $ids) {
            if (! $ids) {
                continue;
            }
            $log = self::preview($month, $kind, null, $ids)->map(fn ($l) => self::logRow($l, $kind, $month, null, 'salaries_added', $userId))->all();
            foreach (array_chunk($log, 500) as $chunk) {
                DB::table('attendance_pay_changes')->insert($chunk);
            }
        }
    }

    /** One line per salary of the month the amount concerns: what is on it now, and what it should be. */
    public static function preview(CarbonInterface|string $month, string $kind, ?int $fieldId = null, ?array $employeeIds = null): Collection
    {
        $s = self::settings();
        $salaries = Salary::query()
            ->leftJoin('employees', 'employees.id', '=', 'salaries.employee_id')
            ->leftJoin('clients', 'clients.id', '=', 'salaries.client_id')
            ->whereBetween('salaries.salary_month', PayrollMonth::span($month))
            ->when($fieldId, fn ($q) => $q->where('salaries.field_id', $fieldId))
            ->when($employeeIds !== null, fn ($q) => $q->whereIn('salaries.employee_id', $employeeIds ?: [0]))
            ->orderBy('employees.name')
            ->get(['salaries.*', 'employees.name as employee_name', DB::raw('COALESCE(clients.business_name, clients.name) as client_name')]);
        $ids = $salaries->pluck('employee_id')->map(fn ($id) => (int) $id)->all();
        $facts = $kind === 'start' ? self::startDays($ids, $month) : self::weekly($ids, $month, $s);
        // Set by the system before and no longer due (the start date moved to the 1st): still listed, to be put right.
        $before = $kind === 'start' ? DB::table('attendance_pay_changes')->where('kind', 'start')->whereIn('salary_id', $salaries->pluck('id')->all() ?: [0])->pluck('salary_id')->flip() : collect();

        return $salaries->filter(fn ($sal) => isset($facts[(int) $sal->employee_id]) || $before->has($sal->id))->map(function ($sal) use ($facts, $kind, $month, $s) {
            $f = $facts[(int) $sal->employee_id] ?? ['days' => 0, 'start' => null, 'waiting' => null];
            $num = fn ($v) => $v === null ? null : round((float) $v, 2);
            if ($kind === 'start') {
                $units = $f['days'];
                $new = self::startAmount($units, (float) $sal->basic_salary, (float) $sal->allowances, $month, $s);
                $rate = self::startAmount(1, (float) $sal->basic_salary, (float) $sal->allowances, $month, $s);
                $current = $num($sal->amnt_ded_cof_start_date);
                $typed = 0.0;
            } else {
                $units = $f['earned'];
                $rate = $s['weekly_rate'];
                $new = round($units * $rate, 2);
                // Never more than the overtime still on the salary (it may have been changed by hand since).
                $current = $sal->overtime_weekly === null ? null : round(max(0, min((float) $sal->overtime_weekly, (float) $sal->overtime - (float) $sal->overtime_from_entries)), 2);
                // Overtime on the salary that is neither weekly nor from entries: typed in or uploaded.
                $typed = max(0.0, round((float) $sal->overtime - (float) $sal->overtime_from_entries - (float) $current, 2));
            }

            return ['salary' => $sal, 'facts' => $f, 'units' => $units, 'rate' => $rate, 'current' => $current, 'new' => $new, 'typed' => $typed,
                'differs' => abs((float) $current - $new) >= 0.005,
                'editable' => in_array($sal->payment_status, AbsentDeduction::EDITABLE_STATUSES, true)];
        })->values();
    }

    /**
     * Put the amount on the ticked salaries (unpaid ones of that month).
     *
     * @param  bool  $replaceTyped  weekly: overtime typed by hand is the same money, so it is replaced; false adds to it
     * @return array{updated: int, skipped: int}
     */
    public static function apply(CarbonInterface|string $month, string $kind, array $salaryIds, ?int $userId, bool $replaceTyped = true): array
    {
        $ids = array_values(array_unique(array_map('intval', $salaryIds)));
        $updated = 0;
        DB::transaction(function () use ($ids, $month, $kind, $userId, $replaceTyped, &$updated) {
            $locked = Salary::whereIn('id', $ids ?: [0])->lockForUpdate()->get()->keyBy('id');
            $lines = self::preview($month, $kind, null, $locked->pluck('employee_id')->map(fn ($i) => (int) $i)->all())->keyBy(fn ($l) => (int) $l['salary']->id);
            foreach ($ids as $id) {
                $l = $lines->get($id);
                $salary = $locked->get($id);
                if (! $l || ! $salary || ! $l['editable'] || ! $l['differs']) {
                    continue;
                }
                if ($kind === 'start') {
                    $delta = round($l['new'] - (float) $salary->amnt_ded_cof_start_date, 2);
                    $salary->amnt_ded_cof_start_date = $l['new'] ?: null;
                    self::move($salary, ['total_deductions' => $delta, 'net_salary' => -$delta, 'cost_to_company' => -$delta]);
                } else {
                    $overtime = round(($replaceTyped ? 0 : $l['typed']) + (float) $salary->overtime_from_entries + $l['new'], 2);
                    $delta = round($overtime - (float) $salary->overtime, 2);
                    $salary->overtime = $overtime ?: null;
                    $salary->overtime_weekly = $l['new'] ?: null;
                    self::move($salary, ['gross_salary' => $delta, 'net_salary' => $delta, 'cost_to_company' => $delta]);
                }
                $salary->save();
                DB::table('attendance_pay_changes')->insert(self::logRow($l, $kind, $month, $l['current'], 'applied', $userId));
                $updated++;
            }
        });

        return ['updated' => $updated, 'skipped' => count($ids) - $updated];
    }

    /** Totals already worked out move by the same difference (no tax or SSNIT on either amount). */
    private static function move(Salary $salary, array $by): void
    {
        foreach ($by as $column => $delta) {
            if ($salary->$column !== null) {
                $salary->$column = round((float) $salary->$column + $delta, 2);
            }
        }
    }

    private static function logRow(array $l, string $kind, CarbonInterface|string $month, ?float $old, string $trigger, ?int $userId): array
    {
        $detail = $kind === 'start' ? ($l['facts']['start'] ? 'Started ' . Carbon::parse($l['facts']['start'])->format('j M Y') : 'Started by the 1st')
            : 'Weeks from ' . (collect($l['facts']['weeks'])->filter(fn ($w) => $w === 'earned')->keys()->map(fn ($d) => Carbon::parse($d)->format('j M'))->implode(', ') ?: 'none');

        return ['salary_id' => $l['salary']->id, 'employee_id' => $l['salary']->employee_id, 'salary_month' => self::bounds($month)[0]->toDateString(), 'kind' => $kind,
            'units' => $l['units'], 'rate' => $l['rate'], 'old_amount' => $old, 'new_amount' => $l['new'], 'detail' => $detail, 'trigger' => $trigger,
            'user_id' => $userId, 'created_at' => now(), 'updated_at' => now()];
    }

    /** @return array{0: Carbon, 1: Carbon} first and last day of the month */
    private static function bounds(CarbonInterface|string $month): array
    {
        $first = Carbon::parse(PayrollMonth::span($month)[0])->startOfMonth();

        return [$first, $first->copy()->endOfMonth()->startOfDay()];
    }
}
