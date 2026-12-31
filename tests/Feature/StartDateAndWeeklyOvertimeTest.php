<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Client;
use App\Models\Department;
use App\Models\employee;
use App\Models\Invoice;
use App\Models\Overtime;
use App\Models\Role;
use App\Models\Salary;
use App\Models\StartDateChange;
use App\Models\User;
use App\Support\Access\Access;
use App\Support\Approvals\ApprovalInbox;
use App\Support\Attendance\AttendancePay;
use App\Support\Attendance\Employment;
use App\Support\Attendance\MonthSheet;
use App\Support\EmployeeMovements;
use App\Support\OvertimePay;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 *  1. Operations move a new recruit's start date on the sheet, HR confirms, and the days before it
 *     become the start-date deduction (gross / 30 x days).
 *  2. GH₵30 for every Monday-Sunday week without a day off, not for new recruits, and never on top
 *     of an overtime entry for the same off day.
 *
 * December 2026: weeks end on Sunday the 6th, 13th, 20th and 27th.
 */
class StartDateAndWeeklyOvertimeTest extends TestCase
{
    use RefreshDatabase;

    private User $ops;
    private User $finance;
    private User $hr;
    private Client $site;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-31 10:00:00');
        DB::table('fields')->insert([['id' => 1, 'name' => 'Accra']]);
        $this->seed(\Database\Seeders\OrganisationSeeder::class);
        $this->seed(\Database\Seeders\AccessSeeder::class);
        $user = fn ($name, $dept, $role) => User::create(['name' => $name, 'email' => strtolower($name) . '@example.test', 'password' => Hash::make('x'), 'field_id' => 1,
            'department_id' => Department::idOf($dept), 'role_id' => Role::idOf($role)]);
        $this->ops = $user('Ops', Department::OPERATIONS, Role::MANAGER);
        $this->finance = $user('Finance', Department::ACCOUNTS, Role::FINANCE_MANAGER);
        $this->hr = $user('Invoice', Department::ACCOUNTS, Role::INVOICE_OFFICER);
        Access::flush();
        $this->site = Client::forceCreate(['name' => 'Site', 'business_name' => 'Site', 'phone_number' => '000', 'address' => 'x',
            'field_id' => 1, 'user_id' => $this->ops->id, 'status' => 'Active', 'ho_status' => 'approved']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function guard(string $name, string $joined = '2024-01-10'): employee
    {
        $g = new employee();
        $g->forceFill(['name' => $name, 'client_id' => $this->site->id, 'status' => 'Active', 'ho_status' => 'approved', 'bran_status' => 'approved', 'field_id' => 1, 'user_id' => $this->ops->id,
            'role_id' => Role::idOf(Role::GUARD), 'date_of_joining' => $joined, 'basic_salary' => 500, 'allowances' => 400])->save();
        DB::table('client_employee')->insert(['client_id' => $this->site->id, 'employee_id' => $g->id, 'shift' => 'day']);
        DB::table('employee_movements')->where('employee_id', $g->id)->delete();
        EmployeeMovements::record($g, EmployeeMovements::HIRE, EmployeeMovements::APPROVED, $joined, ['source' => 'test']);
        Employment::flush();

        return $g->fresh();
    }

    private function mark(employee $g, string $from, ?string $to = null, string $status = Attendance::PRESENT): void
    {
        for ($d = Carbon::parse($from); $d->lte(Carbon::parse($to ?? $from)); $d->addDay()) {
            Attendance::updateOrCreate(['employee_id' => $g->id, 'work_date' => $d->toDateString(), 'shift' => 'day'],
                ['client_id' => $this->site->id, 'status' => $status, 'source' => 'manual', 'marked_by' => $this->ops->id]);
        }
    }

    private function ask(employee $g, string $date)
    {
        return $this->actingAs($this->ops)->postJson(route('attendance.startDate', $this->site), ['employee_id' => $g->id, 'date' => $date, 'note' => 'Came on ' . $date]);
    }

    private function addSalaries(employee ...$guards): void
    {
        Invoice::forceCreate(['client_id' => $this->site->id, 'invoice_month' => '2026-12-01', 'user_id' => $this->ops->id]);
        $this->actingAs($this->finance)->post(route('salaries.store'), ['salary_month' => '2026-12', 'employees' => array_map(fn ($g) => $g->id, $guards)])
            ->assertStatus(302)->assertSessionHasNoErrors()->assertSessionHas('success');
    }

    private function salary(employee $g): Salary
    {
        return Salary::where('employee_id', $g->id)->firstOrFail();
    }

    private function offDay(employee $g, string $date, string $type = 'off_day', array $more = [])
    {
        return $this->actingAs($this->ops)->from('/overtime')->post(route('overtime.store'), $more + ['entry_date' => $date, 'shift' => 'day', 'field_id' => 1, 'client_id' => $this->site->id,
            'ot_employee_id' => $g->id, 'amount' => 30, 'type' => $type, 'pay_by' => 'cash']);
    }

    public function test_start_date_is_moved_on_the_sheet_and_confirmed_by_hr(): void
    {
        $g = $this->guard('Kofi New', '2026-12-11');
        $this->mark($g, '2026-12-12', '2026-12-13', Attendance::ABSENT);
        $this->mark($g, '2026-12-15', '2026-12-30');

        $this->ask($g, '2026-12-16')->assertStatus(422)->assertJsonFragment(['message' => 'Kofi New is marked Present on 15 Dec, before the new start date. Clear that mark first, or choose an earlier day.']);
        $this->ask($g, '2026-12-15')->assertOk();

        // Waiting: still Active, the days before are greyed and can't be marked, payroll uses HR's date.
        $this->assertSame('Active', $g->fresh()->status);
        $row = (new MonthSheet($this->site, '2026-12'))->rows[0];
        $this->assertSame('before', $row['off'][10]['kind']);
        $this->assertSame('waiting', $row['off'][11]['kind']);
        $this->assertSame('waiting', $row['off'][14]['kind']);
        $this->assertArrayNotHasKey(15, $row['off']);
        $this->postJson(route('attendance.mark', $this->site), ['employee_id' => $g->id, 'date' => '2026-12-14', 'shift' => 'day', 'status' => 'absent'])->assertStatus(422);
        $this->assertSame(10, AttendancePay::startDays([$g->id], '2026-12')[$g->id]['days']);
        $this->get(route('attendance.show', ['client' => $this->site->id, 'month' => '2026-12']))->assertOk()->assertSee('starts 15 Dec: HR to confirm');

        // Operations can't confirm; HR sees it on the pending page and in Approvals.
        $c = StartDateChange::sole();
        $this->post(route('start-dates.confirm', $c))->assertForbidden();
        $this->actingAs($this->hr)->get('/employeesPending')->assertOk()->assertSee('Start dates to confirm')->assertSee('Kofi New');
        $this->assertSame([$c->id], array_keys(ApprovalInbox::for($this->hr)->amounts('start_date.ho')));
        $this->get(route('approvals.index'))->assertOk()->assertSee('Kofi New: 11 Dec → 15 Dec 2026');
        $this->post(route('start-dates.confirm', $c))->assertStatus(302)->assertSessionHas('success');

        $this->assertSame('2026-12-15', substr((string) $g->fresh()->date_of_joining, 0, 10));
        $this->assertSame('2026-12-15', DB::table('employee_movements')->where('employee_id', $g->id)->where('type', 'hire')->selectRaw('substr(effective_date, 1, 10) d')->value('d'));
        $this->assertSame(0, Attendance::where('employee_id', $g->id)->where('status', Attendance::ABSENT)->count(), 'those days are the start-date deduction, not absences');
        $this->assertSame(2, $c->fresh()->absences_cleared);
        $this->post(route('start-dates.confirm', $c))->assertSessionHas('error');

        $this->addSalaries($g);
        $this->assertEquals(420.0, $this->salary($g)->amnt_ded_cof_start_date, '14 days x 900 / 30');
        $this->assertNull($this->salary($g)->overtime);
        $this->assertDatabaseHas('attendance_pay_changes', ['kind' => 'start', 'units' => 14, 'trigger' => 'salaries_added']);
    }

    public function test_ten_days_before_the_eleventh_as_in_the_rule(): void
    {
        $g = $this->guard('Ama Eleven', '2026-12-11');
        $this->addSalaries($g);
        $this->assertEquals(300.0, $this->salary($g)->amnt_ded_cof_start_date);
    }

    public function test_decline_withdraw_earlier_date_and_bulk_approve(): void
    {
        $g = $this->guard('Yaw Later', '2026-12-11');
        $this->ask($g, '2026-12-14')->assertOk();
        $this->actingAs($this->hr)->post(route('start-dates.decline', StartDateChange::sole()), ['rejection_reason' => 'Signed in on the 11th'])->assertStatus(302)->assertSessionHasNoErrors();
        $this->assertTrue(Employment::worksOn($g, '2026-12-12'));

        $this->ask($g, '2026-12-14')->assertOk();
        $this->postJson(route('attendance.startDate.withdraw', $this->site), ['employee_id' => $g->id])->assertOk();
        $this->assertSame(0, StartDateChange::waiting()->count());

        // Earlier than HR has: opens those days only once confirmed.
        $this->ask($g, '2026-12-09')->assertOk();
        $this->assertFalse(Employment::worksOn($g, '2026-12-10'));
        $this->actingAs($this->hr)->post(route('approvals.bulk'), ['items' => ['start_date-ho' => (string) StartDateChange::waiting()->value('id')]])->assertStatus(302);
        $this->assertTrue(Employment::worksOn($g, '2026-12-10'));

        $this->ask($this->guard('Old Hand'), '2026-12-05')->assertStatus(422);
        $this->ask($g, '2026-12-09')->assertStatus(422);
    }

    public function test_weekly_overtime_is_filled_and_excludes_recruits_off_weeks_and_entries(): void
    {
        $full = $this->guard('Full Time');
        $off = $this->guard('Had Off');
        $new = $this->guard('Recruit', '2026-12-01');
        $entry = $this->guard('By Entry');
        $blank = $this->guard('Has Blank');
        foreach ([$full, $off, $new, $entry, $blank] as $g) {
            $this->mark($g, $g->is($new) ? '2026-12-01' : '2026-11-30', '2026-12-30');
        }
        $this->mark($off, '2026-12-09', null, Attendance::OFF);
        Attendance::where('employee_id', $entry->id)->where('work_date', '2026-12-13')->delete();
        Overtime::forceCreate(['entry_date' => '2026-12-13', 'shift' => 'day', 'field_id' => 1, 'client_id' => $this->site->id, 'ot_employee_id' => $entry->id, 'absent_employee_note' => 'OFF-DAY WORK',
            'reason' => 'Off-day work', 'type' => 'off_day', 'pay_by' => 'cash', 'amount' => 30, 'user_1' => $this->ops->id, 'status_1' => 'approved']);
        Attendance::where('employee_id', $blank->id)->where('work_date', '2026-12-17')->delete();

        $this->assertSame(['2026-11-30' => '2026-12-06', '2026-12-07' => '2026-12-13', '2026-12-14' => '2026-12-20', '2026-12-21' => '2026-12-27'], AttendancePay::weeks('2026-12'));
        $w = AttendancePay::weekly([$full->id, $off->id, $new->id, $entry->id, $blank->id], '2026-12');
        $this->assertSame(4, $w[$full->id]['earned']);
        $this->assertSame('off', $w[$off->id]['weeks']['2026-12-07']);
        $this->assertSame(0, $w[$new->id]['earned']);
        $this->assertSame('entry', $w[$entry->id]['weeks']['2026-12-07']);
        $this->assertSame('check', $w[$blank->id]['weeks']['2026-12-14']);

        $this->addSalaries($full, $off, $new, $entry, $blank);
        $this->assertEquals([120, 90, 0, 90, 90], array_map(fn ($g) => (float) $this->salary($g)->overtime, [$full, $off, $new, $entry, $blank]));

        // The blank day is marked later: Finance applies it. Overtime from entries stays apart.
        $this->mark($blank, '2026-12-17');
        $this->actingAs($this->finance)->get(route('attendance-pay.index', ['tab' => 'weekly', 'month' => '2026-12']))->assertOk()->assertSee('Has Blank');
        $this->post(route('attendance-pay.apply'), ['kind' => 'weekly', 'month' => '2026-12', 'salaries' => [$this->salary($blank)->id]])->assertStatus(302)->assertSessionHasNoErrors();
        $this->assertEquals(120, $this->salary($blank)->overtime);
        OvertimePay::syncSalary($this->salary($blank));
        $this->assertEquals(120, $this->salary($blank)->overtime);
    }

    public function test_typed_overtime_is_replaced_or_kept_and_paid_salaries_are_left(): void
    {
        $g = $this->guard('Typed');
        $this->addSalaries($g);
        $this->mark($g, '2026-11-30', '2026-12-30');
        $s = $this->salary($g);
        $s->forceFill(['overtime' => 120, 'gross_salary' => 1000, 'net_salary' => 900])->save();

        $line = AttendancePay::preview('2026-12', 'weekly')->first();
        $this->assertSame([120.0, 120.0, true], [$line['typed'], $line['new'], $line['differs']]);
        AttendancePay::apply('2026-12', 'weekly', [$s->id], $this->finance->id);
        $this->assertEquals([120, 120, 900], [$s->fresh()->overtime, $s->fresh()->overtime_weekly, $s->fresh()->net_salary]);
        $this->assertSame(0, AttendancePay::apply('2026-12', 'weekly', [$s->id], $this->finance->id)['updated']);

        $s->fresh()->forceFill(['overtime' => 50, 'overtime_weekly' => null])->save();
        AttendancePay::apply('2026-12', 'weekly', [$s->id], $this->finance->id, false);
        $this->assertEquals([170, 1020], [$s->fresh()->overtime, $s->fresh()->net_salary]);

        $s->fresh()->forceFill(['overtime' => null, 'overtime_weekly' => null, 'payment_status' => 'approved'])->save();
        $this->assertSame(0, AttendancePay::apply('2026-12', 'weekly', [$s->id], $this->finance->id)['updated']);
    }

    public function test_off_day_overtime_is_refused_when_the_weekly_overtime_pays_it(): void
    {
        $reg = $this->guard('Regular');
        $new = $this->guard('Recruit', '2026-12-08');
        $this->mark($reg, '2026-12-21', '2026-12-26');
        $this->mark($new, '2026-12-21', '2026-12-26');

        $this->offDay($reg, '2026-12-27')->assertSessionHasErrors('ot_employee_id');
        $this->offDay($reg, '2026-12-27', 'replacement', ['absent_employee_id' => $reg->id, 'reason' => 'Off Duty'])->assertSessionHasErrors('ot_employee_id');
        $this->assertSame(0, Overtime::count());

        $groups = $this->getJson(route('overtime.lookup.availableGuards', ['date' => '2026-12-27', 'shift' => 'day', 'field_id' => 1, 'type' => 'off_day']))->assertOk()->json();
        $all = collect($groups)->flatMap(fn ($g) => $g['children'])->keyBy('id');
        $this->assertTrue($all[$reg->id]['disabled'] ?? false);
        $this->assertArrayNotHasKey('disabled', $all[$new->id]);

        // A new recruit is paid by entry; so is a regular who already had a day off that week.
        $this->offDay($new, '2026-12-27')->assertSessionHasNoErrors()->assertStatus(302);
        $this->mark($reg, '2026-12-23', null, Attendance::OFF);
        $this->offDay($reg, '2026-12-27')->assertSessionHasNoErrors()->assertStatus(302);
        $this->assertSame(2, Overtime::count());

        // A double duty is extra work: not touched by the rule.
        $reg2 = $this->guard('Regular Two');
        $this->mark($reg2, '2026-12-21', '2026-12-27');
        $this->offDay($reg2, '2026-12-27', 'shortage', ['shift' => 'night', 'pay_by' => 'salary'])->assertSessionHasNoErrors()->assertStatus(302);
        $this->assertSame('earned', AttendancePay::weekly([$reg2->id], '2026-12')[$reg2->id]['weeks']['2026-12-21']);
    }

    public function test_settings_and_who_may_open_the_page(): void
    {
        $this->actingAs($this->ops)->get(route('attendance-pay.index'))->assertForbidden();
        $this->actingAs($this->finance)->post(route('attendance-pay.settings'), ['kind' => 'weekly', 'weekly_rate' => 40, 'recruit_rule' => '30', 'weekly_auto' => 1])->assertSessionHasNoErrors()->assertStatus(302);
        $this->post(route('attendance-pay.settings'), ['kind' => 'start', 'start_basis' => 'basic', 'start_divisor' => 'month_days'])->assertSessionHasNoErrors()->assertStatus(302);
        $s = AttendancePay::settings();
        $this->assertSame([40.0, '30', true, 'basic', 'month_days', false], [$s['weekly_rate'], $s['recruit_rule'], $s['weekly_auto'], $s['start_basis'], $s['start_divisor'], $s['start_auto']]);
        $this->get(route('attendance-pay.index', ['month' => '2026-12']))->assertOk();
    }
}
