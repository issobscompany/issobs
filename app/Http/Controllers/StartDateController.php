<?php

namespace App\Http\Controllers;

use App\Models\Salary;
use App\Models\StartDateChange;
use App\Support\Attendance\StartDates;
use App\Support\EmployeeMovements;
use App\Support\PayrollMonth;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** HR's answer to a start date moved on the attendance sheet (App\Support\Attendance\StartDates). */
class StartDateController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
        $this->middleware(function ($request, $next) {
            abort_unless(EmployeeMovements::canDecide(Auth::user()), 403, 'Only head office (HR) confirms start dates.');

            return $next($request);
        });
    }

    public function confirm(StartDateChange $change)
    {
        if (! StartDates::confirm($change, Auth::user())) {
            return back()->with('error', 'That start date was already answered.');
        }
        $change->refresh();
        $msg = $change->employee->name . ' now starts on ' . $change->new_date->format('j M Y') . '.'
            . ($change->absences_cleared ? " {$change->absences_cleared} absent mark(s) before it were removed." : '');

        // Salaries of those months already added keep the old deduction until Finance applies the new one.
        $months = collect([$change->old_date, $change->new_date])->filter()->map(fn ($d) => $d->format('Y-m'))->unique()
            ->filter(fn ($m) => Salary::where('employee_id', $change->employee_id)->whereBetween('salary_month', PayrollMonth::span($m))->exists());
        if ($months->isNotEmpty()) {
            session()->flash('warning', 'His salary for ' . $months->map(fn ($m) => PayrollMonth::parse($m)->format('F Y'))->implode(' and ')
                . ' was already added: Finance updates the deduction under Payroll > Start dates & weekly overtime.');
        }

        return back()->with('success', $msg);
    }

    public function decline(Request $request, StartDateChange $change)
    {
        $data = $request->validate(['rejection_reason' => ['required', 'string', 'min:5', 'max:255']], ['rejection_reason.*' => 'Say why it is declined (at least 5 characters).']);

        return StartDates::close($change, Auth::user(), 'declined', $data['rejection_reason'])
            ? back()->with('success', 'Declined: the start date stays as it was, and those days can be marked on the sheet again.')
            : back()->with('error', 'That start date was already answered.');
    }
}
