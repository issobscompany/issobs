<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Department;
use App\Models\Expense;
use App\Models\ExpenseType;
use App\Models\Field;
use App\Models\Overtime;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Support\Access\Access;
use App\Support\Approvals\ApprovalInbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Ticking items on /approvals and approving them together (App\Support\Approvals\BulkApproval). */
class BulkApprovalTest extends TestCase
{
    use RefreshDatabase;

    private Field $tema;
    private Field $kumasi;
    private User $fm;
    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\OrganisationSeeder::class);
        $this->seed(\Database\Seeders\AccessSeeder::class);
        Field::forceCreate(['name' => 'Accra']);
        $this->tema = Field::forceCreate(['name' => 'Tema']);
        $this->kumasi = Field::forceCreate(['name' => 'Kumasi']);
        $this->fm = User::create(['name' => 'FM', 'email' => 'fm@x.test', 'password' => 'x', 'field_id' => 1,
            'role_id' => Role::idOf(Role::FINANCE_MANAGER), 'department_id' => Department::idOf(Department::ACCOUNTS)]);
        $this->staff = User::create(['name' => 'Clerk', 'email' => 'c@x.test', 'password' => 'x', 'field_id' => $this->tema->id,
            'role_id' => Role::idOf(Role::ADMIN_ASSISTANT), 'department_id' => Department::idOf(Department::ADMINISTRATION)]);
    }

    private function branchManager(): User
    {
        $role = Role::firstOrCreate(['name' => 'Branch Manager']);
        foreach (['receipts.view', 'receipts.approve_branch', 'overtime.view', 'overtime.approve_branch'] as $key) {
            RolePermission::firstOrCreate(['role_id' => $role->id, 'department_id' => null, 'permission_id' => Permission::where('key', $key)->value('id')], ['scope' => 'group']);
        }
        Access::flush();

        return User::create(['name' => 'BM', 'email' => Str::random(8) . '@x.test', 'password' => 'x', 'field_id' => $this->tema->id,
            'role_id' => $role->id, 'department_id' => Department::firstOrCreate(['name' => 'Branch'])->id]);
    }

    private function guard(int $field): int
    {
        return DB::table('employees')->insertGetId(['name' => 'Guard ' . Str::random(5), 'field_id' => $field, 'user_id' => 1, 'status' => 'Active', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function overtime(?Field $field = null, bool $reviewed = true, float $amount = 30): Overtime
    {
        return Overtime::create(['entry_date' => now()->subDay()->toDateString(), 'shift' => 'day', 'field_id' => ($field ?? $this->tema)->id,
            'reason' => 'Shortage', 'ot_employee_id' => $this->guard(1), 'amount' => $amount, 'user_1' => $this->staff->id, 'status_1' => 'approved', 'date_1' => now(),
            'user_2' => $reviewed ? $this->staff->id : null, 'status_2' => $reviewed ? 'approved' : null, 'date_2' => $reviewed ? now() : null]);
    }

    private function expense(User $by, float $amount = 50): Expense
    {
        return Expense::create(['description' => 'Printer ink', 'amount' => $amount, 'expense_date' => now()->toDateString(), 'field_id' => $this->tema->id,
            'expense_type_id' => ExpenseType::named('Overtime')->id, 'user_1' => $by->id, 'status_1' => 'approved', 'date_1' => now(),
            'user_2' => $by->id, 'status_2' => 'approved', 'date_2' => now()]);
    }

    private function receipt(array $with = []): int
    {
        $client = Client::factory()->create(['field_id' => $this->tema->id]);

        return DB::table('receipts')->insertGetId($with + ['client_id' => $client->id, 'total' => 200, 'bran_status' => 'approved', 'ho_status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_several_sections_are_approved_in_one_go(): void
    {
        $ot = collect([$this->overtime(), $this->overtime($this->kumasi), $this->overtime()]);
        $ex = $this->expense($this->staff);
        $rc = $this->receipt();

        $this->actingAs($this->fm)->post(route('approvals.bulk'), ['items' => [
            'overtime-finance' => $ot->take(2)->pluck('id')->implode(','), 'expense-finance' => (string) $ex->id, 'receipt-ho' => (string) $rc,
        ]])->assertRedirect(route('approvals.index'))->assertSessionHas('success', 'Approved 4 items: Overtime 2, Expenses 1, Receipts 1.')->assertSessionMissing('warning');

        $first = $ot[0]->fresh();
        $this->assertSame(['approved', $this->fm->id], [$first->status_3, (int) $first->user_3]);
        $this->assertNotNull($first->date_3);
        $this->assertNull($ot[2]->fresh()->status_3, 'not ticked');
        $this->assertSame('approved', $ex->fresh()->status_3);
        $this->assertSame('approved', DB::table('receipts')->where('id', $rc)->value('ho_status'));
    }

    public function test_only_what_waits_for_the_user_in_that_section_is_approved(): void
    {
        $bm = $this->branchManager();
        $mine = $this->overtime($this->tema, false);
        $other = $this->overtime($this->kumasi, false);
        $later = $this->overtime($this->tema, true);   // already at Finance
        $receipt = $this->receipt();                   // head office's turn

        $this->actingAs($bm)->post(route('approvals.bulk'), ['items' => [
            'overtime-branch' => "$mine->id,$other->id,$later->id", 'overtime-finance' => (string) $later->id, 'receipt-ho' => (string) $receipt, 'nonsense' => '1',
        ]])->assertSessionHas('success', 'Approved 1 item: Overtime 1.')->assertSessionHas('warning');

        $this->assertSame('approved', $mine->fresh()->status_2);
        $this->assertNull($mine->fresh()->status_3, 'one stage at a time');
        $this->assertNull($other->fresh()->status_2, 'another office');
        $this->assertNull($later->fresh()->status_3, 'not his stage');
        $this->assertSame('pending', DB::table('receipts')->where('id', $receipt)->value('ho_status'));

        // No approval rights at all: nothing happens.
        $this->actingAs($this->staff)->post(route('approvals.bulk'), ['items' => ['overtime-finance' => (string) $later->id]])->assertSessionHas('error');
        $this->assertNull($later->fresh()->status_3);
    }

    public function test_branch_review_ticked_with_finance_is_not_carried_through_both_stages(): void
    {
        $o = $this->overtime($this->kumasi, false);   // no branch approver there: Finance gives branch review

        $this->actingAs($this->fm)->post(route('approvals.bulk'), ['items' => ['overtime-branch-ho' => (string) $o->id, 'overtime-finance' => (string) $o->id]]);

        $this->assertSame('approved', $o->fresh()->status_2);
        $this->assertNull($o->fresh()->status_3);
    }

    public function test_an_expense_someone_else_must_decide_is_left_alone(): void
    {
        $second = User::create(['name' => 'FM2', 'email' => 'fm2@x.test', 'password' => 'x', 'field_id' => 1,
            'role_id' => Role::idOf(Role::FINANCE_MANAGER), 'department_id' => Department::idOf(Department::ACCOUNTS)]);
        $own = $this->expense($this->fm);
        Access::flush();

        $this->actingAs($this->fm)->post(route('approvals.bulk'), ['items' => ['expense-finance' => (string) $own->id]])->assertSessionHas('error');
        $this->assertNull($own->fresh()->status_3);

        $this->actingAs($second)->post(route('approvals.bulk'), ['items' => ['expense-finance' => (string) $own->id]])->assertSessionHas('success');
        $this->assertSame('approved', $own->fresh()->status_3);
    }

    public function test_select_all_reaches_items_past_the_rows_shown(): void
    {
        $n = ApprovalInbox::PAGE_LIMIT + 5;
        for ($i = 0; $i < $n; $i++) {
            $this->overtime();
        }
        $this->actingAs($this->fm);
        $html = $this->get(route('approvals.index'))->assertOk()->assertSee('Select all ' . $n)->assertSee('id="apBar"', false)->getContent();
        $this->assertSame(ApprovalInbox::PAGE_LIMIT, substr_count($html, 'class="form-check-input ap-row"'));
        preg_match('/data-key="overtime\.finance"[^>]*data-items="([^"]*)"/', $html, $m);
        $items = json_decode(html_entity_decode($m[1]), true);
        $this->assertCount($n, $items);
        $this->assertEquals(30, reset($items));

        $this->post(route('approvals.bulk'), ['items' => ['overtime-finance' => implode(',', array_keys($items))]])->assertSessionHas('success', "Approved $n items: Overtime $n.");
        $this->assertSame(0, Overtime::whereNull('status_3')->count());
    }

    public function test_nothing_ticked_and_bad_input(): void
    {
        $this->actingAs($this->fm)->post(route('approvals.bulk'))->assertSessionHasErrors('items');
        $this->post(route('approvals.bulk'), ['items' => ['overtime-finance' => '']])->assertSessionHas('error');
        $this->post(route('approvals.bulk'), ['items' => ['overtime-finance' => '1 or 1=1']])->assertSessionHasErrors();
    }

    public function test_clients_and_employees_are_approved_as_on_their_pending_pages(): void
    {
        $client = Client::factory()->create(['field_id' => $this->tema->id]);
        $client->forceFill(['status' => 'pending', 'bran_status' => 'approved', 'ho_status' => 'pending'])->save();
        $guard = DB::table('employees')->insertGetId(['name' => 'Kofi', 'user_id' => 1, 'field_id' => $this->tema->id, 'status' => 'Pending', 'bran_status' => 'approved', 'ho_status' => 'pending',
            'date_of_joining' => '2026-12-01', 'created_at' => now(), 'updated_at' => now()]);
        foreach (['clients.approve_ho', 'employees.approve_ho'] as $key) {
            RolePermission::firstOrCreate(['role_id' => $this->fm->role_id, 'department_id' => null, 'permission_id' => Permission::where('key', $key)->value('id')], ['scope' => 'all']);
        }
        Access::flush();

        $this->actingAs($this->fm)->post(route('approvals.bulk'), ['items' => ['client-ho' => (string) $client->id, 'employee-ho' => (string) $guard]])
            ->assertSessionHas('success', 'Approved 2 items: Clients 1, Employees 1.');

        $this->assertSame(['active', 'approved'], [$client->fresh()->status, $client->fresh()->ho_status]);
        $this->assertSame('Active', DB::table('employees')->where('id', $guard)->value('status'));
        $this->assertSame(1, DB::table('employee_movements')->where(['employee_id' => $guard, 'type' => 'hire', 'status' => 'approved'])->count());
    }
}
