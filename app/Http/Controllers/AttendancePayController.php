<?php

namespace App\Http\Controllers;

use App\Models\Field;
use App\Support\Attendance\AttendancePay;
use App\Support\PayrollMonth;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Payroll > Start dates & weekly overtime (Finance Manager). Same steps as Absent deductions:
 * the rule, what each salary of the month has now and should have, and the ticked ones applied.
 */
class AttendancePayController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
        $this->middleware(function ($request, $next) {
            abort_unless(Auth::user()?->canDo('payroll.rules'), 403, 'You need "Pay rules" (Payroll) to manage start-date deductions and weekly overtime.');

            return $next($request);
        });
    }

    public function index(Request $request)
    {
        $month = PayrollMonth::parse($request->query('month') ?: now()->subMonthNoOverflow()->format('Y-m'));
        $fieldId = $request->integer('field_id') ?: null;
        $kind = $request->query('tab') === 'weekly' ? 'weekly' : 'start';
        $settings = AttendancePay::settings();

        return view('salaries.attendance_pay', [
            'month' => $month,
            'fieldId' => $fieldId,
            'fields' => Field::orderBy('name')->pluck('name', 'id'),
            'kind' => $kind,
            'lines' => AttendancePay::preview($month, $kind, $fieldId),
            'weeks' => AttendancePay::weeks($month),
            'settings' => $settings,
            'settingsBy' => $settings['user_id'] ? DB::table('users')->where('id', $settings['user_id'])->value('name') : null,
            'history' => DB::table('attendance_pay_changes')
                ->leftJoin('employees', 'employees.id', '=', 'attendance_pay_changes.employee_id')
                ->leftJoin('users', 'users.id', '=', 'attendance_pay_changes.user_id')
                ->where('attendance_pay_changes.kind', $kind)
                ->whereBetween('attendance_pay_changes.salary_month', PayrollMonth::span($month))
                ->orderByDesc('attendance_pay_changes.id')->limit(30)
                ->get(['attendance_pay_changes.*', 'employees.name as employee_name', 'users.name as user_name']),
        ]);
    }

    public function saveSettings(Request $request)
    {
        $kind = $request->validate(['kind' => ['required', Rule::in(array_keys(AttendancePay::KINDS))]])['kind'];
        $new = $kind === 'start'
            ? $request->validate([
                'start_basis' => ['required', Rule::in(array_keys(AttendancePay::BASES))],
                'start_divisor' => ['required', Rule::in(array_map('strval', array_keys(AttendancePay::DIVISORS)))],
            ]) + ['start_auto' => $request->boolean('start_auto')]
            : $request->validate([
                'weekly_rate' => ['required', 'numeric', 'min:0', 'max:10000'],
                'recruit_rule' => ['required', Rule::in(array_map('strval', array_keys(AttendancePay::RECRUITS)))],
            ]) + ['weekly_auto' => $request->boolean('weekly_auto')];
        AttendancePay::saveSettings($new + AttendancePay::settings(), Auth::id());

        return back()->with('success', 'Rule saved. Salaries already set are not changed until you apply them below.');
    }

    public function apply(Request $request)
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(AttendancePay::KINDS))],
            'month' => ['required', 'date_format:Y-m'],
            'salaries' => ['required', 'array'],
            'salaries.*' => ['integer'],
            'typed' => ['nullable', 'in:replace,add'],
        ], ['salaries.required' => 'Tick at least one salary to update.']);

        $r = AttendancePay::apply($data['month'], $data['kind'], $data['salaries'], Auth::id(), ($data['typed'] ?? 'replace') === 'replace');

        return back()->with('success', AttendancePay::KINDS[$data['kind']] . " updated on {$r['updated']} salary(ies)."
            . ($r['skipped'] ? " {$r['skipped']} skipped (already paid, unchanged, or no longer in the list)." : ''));
    }
}
