<?php

namespace Tests\Feature;

use App\Models\AccountPayment;
use App\Models\Bank;
use App\Models\BankTransaction;
use App\Models\Department;
use App\Models\Expense;
use App\Models\Field;
use App\Models\Overtime;
use App\Models\OvertimeFund;
use App\Models\OvertimePayout;
use App\Models\Role;
use App\Models\User;
use App\Services\Banking\AccountBook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Bank -> cash account -> overtime fund -> pay-outs (App\Services\Overtime\OvertimeFunds). */
class OvertimeFundTest extends TestCase
{
    use RefreshDatabase;

    private Field $tema;
    private Field $shai;
    private Field $kumasi;
    private User $fin;
    private Bank $gcb;
    private Bank $main;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\OrganisationSeeder::class);
        $this->seed(\Database\Seeders\AccessSeeder::class);
        Field::forceCreate(['name' => 'Accra']);
        $this->tema = Field::forceCreate(['name' => 'Tema']);
        $this->shai = Field::forceCreate(['name' => 'Shai Hills', 'parent_field_id' => $this->tema->id]);
        $this->kumasi = Field::forceCreate(['name' => 'Kumasi']);
        $this->fin = User::create(['name' => 'FM', 'email' => 'fm@x.test', 'password' => 'x', 'field_id' => 1,
            'role_id' => Role::idOf(Role::FINANCE_MANAGER), 'department_id' => Department::idOf(Department::ACCOUNTS)]);
        $this->gcb = Bank::create(['name' => 'GCB', 'branch' => 'Accra', 'acc_number' => '1234567', 'user_id' => $this->fin->id, 'kind' => 'bank', 'total' => 10000]);
        $this->main = Bank::create(['name' => 'Main Cash', 'branch' => 'HQ', 'acc_number' => '-', 'user_id' => $this->fin->id, 'kind' => 'cash', 'custodian' => 'Ama', 'total' => 300]);
        $this->actingAs($this->fin);
    }

    private function guard(int $field): int
    {
        return DB::table('employees')->insertGetId(['name' => 'Guard ' . Str::random(5), 'field_id' => $field, 'user_id' => 1, 'status' => 'Active', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function overtime(Field $field, float $amount, string $payBy = 'cash', ?string $approved = 'approved'): Overtime
    {
        return Overtime::create(['entry_date' => now()->subDay()->toDateString(), 'shift' => 'day', 'field_id' => $field->id, 'reason' => 'Event', 'ot_employee_id' => $this->guard($field->id), 'amount' => $amount, 'pay_by' => $payBy,
            'user_1' => 1, 'status_1' => 'approved', 'date_1' => now(), 'user_2' => 1, 'status_2' => 'approved', 'date_2' => now(), 'status_3' => $approved, 'date_3' => $approved ? now() : null]);
    }

    private function fund(array $with = []): OvertimeFund
    {
        $this->post(route('overtime.funds.store'), $with + ['bank_id' => $this->main->id, 'field_id' => $this->tema->id, 'held_by' => 'Kwame', 'released_on' => now()->subDay()->toDateString(), 'cash_amount' => 200])
            ->assertSessionHasNoErrors()->assertRedirect();

        return OvertimeFund::latest('id')->first();
    }

    private function pay(?OvertimeFund $fund, array $entries, array $with = [])
    {
        return $this->post(route('overtime.payouts.store'), $with + ['field_id' => $entries[0]->field_id, 'period_from' => now()->subWeek()->toDateString(), 'period_to' => now()->toDateString(),
            'method' => 'cash', 'fund_id' => $fund?->id, 'overtime_ids' => array_map(fn ($o) => $o->id, $entries)]);
    }

    private function cash(): float
    {
        return (float) $this->main->fresh()->total;
    }

    /** total = opening balance + ledger, on every account */
    private function assertBooksAddUp(): void
    {
        foreach (Bank::all() as $b) {
            $ledger = (float) BankTransaction::where('bank_id', $b->id)->selectRaw('COALESCE(SUM(credit),0) - COALESCE(SUM(debit),0) AS n')->value('n');
            $this->assertEqualsWithDelta((float) $b->opening_balance + $ledger, (float) $b->total, 0.001, $b->name);
        }
    }

    public function test_bank_to_cash_to_fund_to_guards(): void
    {
        $a = $this->overtime($this->tema, 60);
        $b = $this->overtime($this->tema, 40);

        // 200 already in Main Cash + a cheque of 500 cashed at the bank.
        $fund = $this->fund(['lines' => [['bank_id' => $this->gcb->id, 'method' => 'cheque', 'reference' => '000457', 'amount' => 500]]]);
        $this->assertEquals([700, 700], [$fund->amount, $fund->left()]);
        $this->assertEquals(9500, $this->gcb->fresh()->total);
        $this->assertEquals(800, $this->cash(), 'withdrawn into the cash account, not spent');
        $this->assertEquals(100, $this->main->fresh()->available());
        $this->assertSame(['cash', 'cheque'], $fund->lines->pluck('method')->all());
        $this->assertNotNull($fund->lines[1]->account_transfer_id);
        $this->assertSame(0, Expense::count(), 'releasing money is not an expense');

        $this->pay($fund, [$a, $b])->assertSessionHasNoErrors();
        $p = OvertimePayout::first();
        $this->assertSame([$fund->id, $this->main->id, 'Kwame'], [(int) $p->fund_id, (int) $p->bank_id, $p->held_by]);
        $this->assertEquals([700, 600, 100], [$this->cash(), $fund->left(), $this->main->fresh()->available()]);
        $this->assertSame(1, AccountPayment::where('category', 'overtime')->count());
        $this->assertEquals(100, Expense::sole()->amount);

        $this->post(route('overtime.payouts.disburse', $p), ['overtime_ids' => [$a->id, $b->id]])->assertSessionHasNoErrors();
        $this->assertSame('closed', $p->fresh()->status);
        $this->assertBooksAddUp();
    }

    public function test_cash_overtime_cannot_be_paid_without_enough_released_money(): void
    {
        $o = $this->overtime($this->tema, 250);
        $this->pay(null, [$o])->assertSessionHasErrors('fund_id');
        $this->pay(null, [$o], ['bank_id' => $this->main->id, 'held_by' => 'Kwame'])->assertSessionHasErrors('fund_id');

        $fund = $this->fund();
        $this->pay($fund, [$o])->assertSessionHasErrors('fund_id');
        $this->assertNull($o->fresh()->payout_id);
        $this->assertEquals(300, $this->cash());

        // Add money to the same fund, then it goes through.
        $this->post(route('overtime.funds.store'), ['fund_id' => $fund->id, 'released_on' => now()->toDateString(), 'cash_amount' => 50])->assertSessionHasNoErrors();
        $this->assertSame(1, OvertimeFund::count());
        $this->pay($fund, [$o])->assertSessionHasNoErrors();
        $this->assertEquals([50, 0], [$this->cash(), $fund->fresh()->left()]);
    }

    public function test_a_fund_pays_its_own_offices_only(): void
    {
        $fund = $this->fund();
        $this->pay($fund, [$this->overtime($this->shai, 30)])->assertSessionHasNoErrors();     // Tema runs Shai Hills
        $this->pay($fund, [$k = $this->overtime($this->kumasi, 30)])->assertSessionHasErrors('fund_id');

        $all = $this->fund(['field_id' => null, 'cash_amount' => 50]);
        $this->pay($all, [$k])->assertSessionHasNoErrors();
        $this->pay($all, [$this->overtime($this->tema, 10)], ['payment_date' => now()->subDays(3)->toDateString()])->assertSessionHasErrors('fund_id');   // before it was released
    }

    public function test_released_cash_cannot_be_spent_on_anything_else(): void
    {
        $this->fund();   // 200 of 300
        $pay = fn (float $amount) => app(AccountBook::class)->pay(['bank_id' => $this->main->id, 'payee' => 'Shop', 'method' => 'cash', 'amount' => $amount, 'payment_date' => now()->toDateString(), 'category' => 'other']);
        try {
            $pay(150);
            $this->fail('spent money released for overtime');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('released for overtime', collect($e->errors())->flatten()->first());
        }
        $pay(100);
        $this->assertEquals(200, $this->cash());
        try {   // nor released twice
            $this->withoutExceptionHandling()->post(route('overtime.funds.store'), ['bank_id' => $this->main->id, 'held_by' => 'Yaw', 'released_on' => now()->toDateString(), 'cash_amount' => 1]);
            $this->fail('released twice');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('cash_amount', $e->errors());
        }
        app(AccountBook::class)->adjust($this->main, -20, 'counted short');   // a count is still corrected
        $this->assertEquals(180, $this->cash());
    }

    public function test_money_not_paid_out_returns_to_the_fund_and_cancelling_undoes_it(): void
    {
        [$a, $b] = [$this->overtime($this->tema, 60), $this->overtime($this->tema, 40)];
        $fund = $this->fund();
        $this->pay($fund, [$a, $b]);
        $p = OvertimePayout::first();
        $this->post(route('overtime.payouts.giveBack', $p), ['overtime_ids' => [$b->id], 'bank_id' => $this->gcb->id, 'reason' => 'did not collect'])->assertSessionHasNoErrors();
        $this->assertEquals([240, 140, 10000], [$this->cash(), $fund->left(), $this->gcb->fresh()->total]);
        $this->assertNull($b->fresh()->payout_id);

        $this->pay($fund, [$b]);
        $second = OvertimePayout::latest('id')->first();
        // Not from the payments page, which knows nothing of the entries.
        $this->post(route('money.payments.cancel', $second->payment_id), ['cancel_reason' => 'by mistake'])->assertRedirect(route('overtime.payouts.show', $second));
        $this->assertNotSame('cancelled', AccountPayment::find($second->payment_id)->status);
        $this->post(route('overtime.payouts.cancel', $second), ['cancel_reason' => 'wrong entry'])->assertSessionHasNoErrors();
        $this->assertEquals([240, 140], [$this->cash(), $fund->left()]);
        $this->assertBooksAddUp();
    }

    public function test_closing_frees_what_is_left_and_explains_a_difference(): void
    {
        $fund = $this->fund();
        $this->pay($fund, [$this->overtime($this->tema, 80)]);
        $this->post(route('overtime.funds.close', $fund), ['handed_back' => 100])->assertSessionHasErrors('close_note');
        $this->post(route('overtime.funds.close', $fund), ['handed_back' => 100, 'close_note' => 'Lost GH₵ 20 in transit'])->assertSessionHas('warning');
        $this->assertSame('closed', $fund->fresh()->status);
        $this->assertEquals([220, 220], [$this->cash(), $this->main->fresh()->available()], 'nothing posted, all free');

        $this->pay($fund, [$this->overtime($this->tema, 10)])->assertSessionHasErrors('fund_id');
        $this->post(route('overtime.funds.store'), ['fund_id' => $fund->id, 'released_on' => now()->toDateString(), 'cash_amount' => 5])->assertSessionHasErrors('fund_id');
    }

    public function test_a_failed_withdrawal_releases_nothing(): void
    {
        $this->post(route('overtime.funds.store'), ['bank_id' => $this->main->id, 'held_by' => 'Kwame', 'released_on' => now()->toDateString(), 'cash_amount' => 50,
            'lines' => [['bank_id' => $this->gcb->id, 'method' => 'cheque', 'reference' => '', 'amount' => 500]]])->assertSessionHasErrors();
        $this->assertSame(0, OvertimeFund::count());
        $this->assertEquals([10000, 300], [$this->gcb->fresh()->total, $this->cash()]);
        // The overtime money is held as cash, never in a bank.
        $this->post(route('overtime.funds.store'), ['bank_id' => $this->gcb->id, 'held_by' => 'Kwame', 'released_on' => now()->toDateString(), 'cash_amount' => 50])->assertSessionHasErrors('bank_id');
    }

    public function test_momo_and_payroll_pay_outs_and_older_cash_pay_outs_are_unchanged(): void
    {
        $this->pay(null, [$this->overtime($this->tema, 30)], ['method' => 'momo', 'bank_id' => $this->gcb->id])->assertSessionHasNoErrors();
        $this->assertEquals(9970, $this->gcb->fresh()->total);
        $this->pay(null, [$this->overtime($this->tema, 30, 'salary')], ['method' => 'payroll', 'payroll_month' => now()->format('Y-m')])->assertSessionHasNoErrors();

        // Made before funds: no fund_id, money returned to the chosen account.
        $o = $this->overtime($this->tema, 40);
        $this->pay($this->fund(), [$o]);
        $old = OvertimePayout::where('method', 'cash')->first();
        OvertimePayout::whereKey($old->id)->update(['fund_id' => null]);
        $this->post(route('overtime.payouts.giveBack', $old), ['overtime_ids' => [$o->id], 'reason' => 'did not collect'])->assertSessionHasErrors('bank_id');
        $this->post(route('overtime.payouts.giveBack', $old), ['overtime_ids' => [$o->id], 'bank_id' => $this->gcb->id, 'reason' => 'did not collect'])->assertSessionHasNoErrors();
        $this->assertEquals(10010, $this->gcb->fresh()->total);
    }

    public function test_screens_and_who_may_use_them(): void
    {
        $this->overtime($this->tema, 60);
        $this->overtime($this->tema, 25, 'cash', null);   // still waiting
        $this->assertSame(['owed' => 60.0, 'waiting' => 25.0, 'funded' => 0.0, 'need' => 85.0], app(\App\Services\Overtime\OvertimeFunds::class)->needs()[$this->tema->id]);
        $this->get(route('overtime.payouts.create', ['field' => $this->tema->id]))->assertOk()->assertSee('No money is released');
        $fund = $this->fund();
        $this->get(route('overtime.payouts'))->assertOk()->assertSee('Money released for overtime')->assertSee('Kwame');
        $this->get(route('overtime.payouts.create', ['field' => $this->tema->id]))->assertOk()->assertSee('200.00 left');
        $this->get(route('overtime.funds.create'))->assertOk()->assertSee('Fund overtime');
        $this->get(route('overtime.funds.create', ['fund' => $fund->id]))->assertOk()->assertSee('Add money to');
        $this->get(route('overtime.funds.show', $fund))->assertOk()->assertSee('Still to fill');
        $this->get(route('banks.show', $this->main))->assertOk()->assertSee('200.00 released for overtime');
        $this->get(route('money.payments.create'))->assertOk()->assertSee('Fund overtime');

        // A Tema manager sees Tema's fund but cannot release or close; Kumasi's sees neither.
        $manager = fn (Field $f) => User::create(['name' => 'M' . $f->id, 'email' => "m$f->id@x.test", 'password' => 'x', 'field_id' => $f->id,
            'role_id' => Role::idOf(Role::MANAGER), 'department_id' => Department::idOf(Department::ADMINISTRATION)]);
        $this->actingAs($manager($this->tema));
        $this->get(route('overtime.funds.show', $fund))->assertOk()->assertDontSee('Close this fund');
        $this->get(route('overtime.funds.create'))->assertForbidden();
        $this->post(route('overtime.funds.store'), [])->assertForbidden();
        $this->post(route('overtime.funds.close', $fund), ['handed_back' => 0])->assertForbidden();
        $this->actingAs($manager($this->kumasi))->get(route('overtime.funds.show', $fund))->assertForbidden();
    }

    // ------------------------------------------------------------------ the fund's list

    private function act(OvertimeFund $fund, string $act, array $entries, array $with = [])
    {
        $r = $this->post(route('overtime.funds.act', $fund), $with + ['act' => $act, 'ids' => implode(',', array_map(fn ($o) => $o->id, $entries))]);
        $this->assertContains($r->status(), [302, 403], (string) $r->exception);

        return $r;
    }

    public function test_entries_fill_a_fund_and_are_approved_and_paid_there(): void
    {
        [$a, $b] = [$this->overtime($this->tema, 120), $this->overtime($this->shai, 80, 'cash', null)];   // approved; waiting for Finance
        $salary = $this->overtime($this->tema, 10, 'salary');
        $fund = $this->fund();   // 200

        $this->act($fund, 'add', [$a, $b, $salary])->assertSessionHas('success', '2 entries added to the fund.')->assertSessionMissing('warning');
        $this->assertNull($salary->fresh()->fund_id, 'paid with the salary');
        $this->assertEquals([200, 0, 200], [$fund->listed(), $fund->toFill(), $fund->left()], 'filled exactly, nothing spent');
        $this->assertEquals(300, $this->cash());

        $this->act($fund, 'pay', [$a, $b])->assertSessionHasNoErrors()->assertSessionHas('success', '2 entries paid: GH₵ 200.00. 1 approved with it. GH₵ 0.00 left in the fund.');
        foreach ([$a, $b] as $o) {
            $o = $o->fresh();
            $this->assertSame(['approved', $fund->id, 'cash'], [$o->status_3, (int) $o->fund_id, $o->disbursed_method]);
            $this->assertNotNull($o->disbursed_at);
        }
        $this->assertSame(['closed', 'closed'], OvertimePayout::pluck('status')->all(), 'one per office, done');
        $this->assertEquals([100, 200], [$this->cash(), Expense::sum('amount')]);
        $this->act($fund, 'pay', [$a])->assertSessionHasErrors('ids');   // never twice
        $this->assertEquals(100, $this->cash());

        // Who was paid is still shown, closed too.
        $this->post(route('overtime.funds.close', $fund), ['handed_back' => 0])->assertSessionHasNoErrors();
        $this->get(route('overtime.funds.show', $fund))->assertOk()->assertSee($a->otEmployee->name)->assertSee($b->otEmployee->name)->assertDontSee('id="flForm"', false);
        $this->get(route('overtime.payouts'))->assertOk()->assertSee('Closed funds (1)');
        $this->assertBooksAddUp();
    }

    public function test_over_filling_asks_for_a_top_up_and_never_overspends(): void
    {
        [$a, $b] = [$this->overtime($this->tema, 150), $this->overtime($this->tema, 90, 'cash', null)];
        $fund = $this->fund();
        $this->act($fund, 'add', [$a, $b])->assertSessionHas('warning');
        $this->assertEquals(-40, $fund->toFill());
        $this->act($fund, 'pay', [$a, $b])->assertSessionHasErrors('ids');
        $this->assertNull($b->fresh()->status_3, 'nothing half done');
        $this->assertEquals([300, 0], [$this->cash(), OvertimePayout::count()]);

        $this->get(route('overtime.funds.create', ['fund' => $fund->id]))->assertOk()->assertSee('value="40.00"', false);
        $this->post(route('overtime.funds.store'), ['fund_id' => $fund->id, 'released_on' => now()->toDateString(), 'cash_amount' => 40])->assertSessionHasNoErrors();
        $this->act($fund, 'pay', [$a, $b])->assertSessionHasNoErrors();
        $this->assertEquals(60, $this->cash());
    }

    public function test_entries_made_on_the_daily_page_go_on_the_chosen_fund(): void
    {
        $fund = $this->fund();
        $entry = fn (array $with = []) => $with + ['entry_date' => now()->subDay()->toDateString(), 'shift' => 'night', 'field_id' => $this->tema->id, 'type' => 'other', 'absent_employee_note' => 'POST VACANT',
            'client_site_note' => 'Gate 2', 'ot_employee_id' => $this->guard($this->tema->id), 'amount' => 30, 'pay_by' => 'cash', 'fund_id' => $fund->id];
        $this->postJson(route('overtime.store'), $entry())->assertOk();
        $o = Overtime::sole();
        $this->assertSame($fund->id, (int) $o->fund_id);
        $this->get(url('overtime') . '?' . http_build_query(['field_id' => $this->tema->id, 'fund' => $fund->id]))->assertOk()->assertSee('Open fund')->assertSee('170.00 to fill');

        $this->postJson(route('overtime.store'), $entry(['pay_by' => 'salary']))->assertOk();
        $this->assertNull(Overtime::latest('id')->first()->fund_id, 'only cash comes from a fund');
        $this->postJson(route('overtime.store'), $entry(['field_id' => $this->kumasi->id]))->assertUnprocessable()->assertJsonValidationErrors('fund_id');

        // Changed to "with salary", or rejected: off the fund.
        $this->putJson(route('overtime.update', $o), $entry(['pay_by' => 'salary', 'ot_employee_id' => $o->ot_employee_id]))->assertOk();
        $this->assertNull($o->fresh()->fund_id);
        $o->fresh()->update(['pay_by' => 'cash', 'fund_id' => $fund->id]);
        $this->post(route('overtime.reject', $o));
        $this->assertNull($o->fresh()->fund_id);
    }

    public function test_carry_forward_to_the_next_day(): void
    {
        [$a, $b] = [$this->overtime($this->tema, 120), $this->overtime($this->tema, 50)];
        $fund = $this->fund();
        $this->act($fund, 'add', [$a, $b]);
        $this->act($fund, 'pay', [$a]);
        $this->post(route('overtime.funds.close', $fund), ['handed_back' => 80, 'carry' => 1, 'carry_date' => now()->addDays(5)->toDateString()])->assertSessionHasErrors('carry_date');
        $this->assertTrue($fund->fresh()->isOpen());

        $this->post(route('overtime.funds.close', $fund), ['handed_back' => 80, 'carry' => 1, 'carry_date' => now()->toDateString()])->assertSessionHasNoErrors();
        $next = OvertimeFund::latest('id')->first();
        $this->assertSame(['open', 'Kwame', 'carry', $fund->id], [$next->fresh()->status, $next->held_by, $next->lines->sole()->method, (int) $next->lines->sole()->from_fund_id]);
        $this->assertEquals([80, 50, 30], [$next->left(), $next->listed(), $next->toFill()]);
        $this->assertSame([$fund->id, $next->id], [(int) $a->fresh()->fund_id, (int) $b->fresh()->fund_id], 'paid stays, unpaid goes along');
        $this->assertEquals([180, 100], [$this->cash(), $this->main->fresh()->available()], 'the money never moved');
        $this->act($next, 'pay', [$b])->assertSessionHasNoErrors();
        $this->get(route('overtime.funds.show', $fund))->assertOk()->assertSee('carried forward to fund #' . $next->id);

        // Returned instead: free in the account, unpaid entries off the list but still owed.
        $c = $this->overtime($this->tema, 20);
        $this->act($next, 'add', [$c]);
        $this->post(route('overtime.funds.close', $next), ['handed_back' => 30, 'carry' => 0])->assertSessionHasNoErrors();
        $this->assertNull($c->fresh()->fund_id);
        $this->assertTrue(Overtime::owed()->whereKey($c->id)->exists());
        $this->assertEquals([130, 130], [$this->cash(), $this->main->fresh()->available()]);
        $this->assertBooksAddUp();
    }

    public function test_a_payment_made_by_mistake_is_undone(): void
    {
        [$a, $b] = [$this->overtime($this->tema, 60), $this->overtime($this->tema, 40)];
        $fund = $this->fund();
        $this->act($fund, 'add', [$a, $b]);
        $this->act($fund, 'pay', [$a, $b]);
        $this->act($fund, 'undo', [$b])->assertSessionHasErrors('reason');
        $this->act($fund, 'undo', [$b], ['reason' => 'wrong guard'])->assertSessionHasNoErrors();
        $b = $b->fresh();
        $this->assertSame([null, null, $fund->id], [$b->disbursed_at, $b->payout_id, (int) $b->fund_id]);
        $this->assertNotNull($a->fresh()->disbursed_at);
        $this->assertEquals([240, 140, 40, 60], [$this->cash(), $fund->left(), $fund->listed(), Expense::sole()->amount]);
        $this->assertSame('closed', OvertimePayout::sole()->status);
        $this->assertBooksAddUp();
        $this->act($fund, 'remove', [$a])->assertSessionHasErrors('ids');
        $this->act($fund, 'remove', [$b])->assertSessionHasNoErrors();
        $this->assertNull($b->fresh()->fund_id);
    }

    public function test_who_may_do_what_on_the_list(): void
    {
        [$t, $k] = [$this->overtime($this->tema, 30, 'cash', null), $this->overtime($this->kumasi, 30)];
        Overtime::withoutEvents(fn () => Overtime::whereKey($t->id)->update(['status_2' => null]));
        $fund = $this->fund();
        $manager = User::create(['name' => 'M', 'email' => 'm@x.test', 'password' => 'x', 'field_id' => $this->tema->id,
            'role_id' => Role::idOf(Role::MANAGER), 'department_id' => Department::idOf(Department::OPERATIONS)]);

        $this->actingAs($manager);
        $this->act($fund, 'add', [$k])->assertSessionHasErrors('ids');
        $this->act($fund, 'add', [$t])->assertSessionHasNoErrors();
        $this->act($fund, 'approve', [$t])->assertSessionHasNoErrors();
        $this->assertSame(['approved', null], [$t->fresh()->status_2, $t->fresh()->status_3], 'branch review only');
        $this->act($fund, 'pay', [$t])->assertForbidden();
        $this->act($fund, 'undo', [$t], ['reason' => 'because'])->assertForbidden();
        $this->get(route('overtime.funds.show', $fund))->assertOk()->assertSee('Remove from fund')->assertDontSee('data-act="pay"', false);
    }

    public function test_unpaid_pay_outs_are_deleted_to_be_done_again(): void
    {
        [$a, $b, $c, $d] = [$this->overtime($this->tema, 60), $this->overtime($this->tema, 40), $this->overtime($this->tema, 25), $this->overtime($this->tema, 15, 'salary')];
        $fund = $this->fund();
        $this->pay($fund, [$a]);
        $this->pay(null, [$b], ['method' => 'momo', 'bank_id' => $this->gcb->id]);
        $this->pay($fund, [$c]);
        $this->pay(null, [$d], ['method' => 'payroll', 'payroll_month' => now()->format('Y-m')]);
        $paid = OvertimePayout::find($c->fresh()->payout_id);
        $this->post(route('overtime.payouts.disburse', $paid), ['overtime_ids' => [$c->id]]);
        $ids = OvertimePayout::pluck('id')->implode(',');

        $this->get(route('overtime.payouts'))->assertOk()->assertSee('Delete ticked');
        $this->post(route('overtime.payouts.delete'), ['ids' => $ids])->assertSessionHasErrors('reason');
        $this->post(route('overtime.payouts.delete'), ['ids' => $ids, 'reason' => 'start again'])->assertRedirect(route('overtime.payouts'))
            ->assertSessionHas('success')->assertSessionHas('warning');

        $this->assertSame([$paid->id], OvertimePayout::pluck('id')->all(), 'only the one that paid a guard is kept');
        $this->assertSame([$a->id, $b->id, $d->id], Overtime::owed()->orderBy('id')->pluck('id')->all(), 'entries kept, owed again');
        $this->assertSame($fund->id, (int) $a->fresh()->fund_id);
        $this->assertEquals([275, 10000, 175], [$this->cash(), $this->gcb->fresh()->total, $fund->left()]);
        $this->assertSame(1, Expense::count());
        $this->assertBooksAddUp();
        $this->pay($fund, [$a])->assertSessionHasNoErrors();

        $clerk = User::create(['name' => 'M', 'email' => 'm@x.test', 'password' => 'x', 'field_id' => $this->tema->id,
            'role_id' => Role::idOf(Role::MANAGER), 'department_id' => Department::idOf(Department::ADMINISTRATION)]);
        $this->actingAs($clerk)->post(route('overtime.payouts.delete'), ['ids' => (string) $a->fresh()->payout_id, 'reason' => 'start again'])->assertForbidden();
    }

    public function test_the_report_sums_up_overtime_paid_in_cash_and_with_salary(): void
    {
        $waiting = $this->overtime($this->tema, 10, 'salary', null);
        $approved = $this->overtime($this->tema, 20, 'salary');
        [$on, $done] = [$this->overtime($this->tema, 40, 'salary'), $this->overtime($this->tema, 80, 'salary')];
        $cash = $this->overtime($this->tema, 500);
        $rejected = $this->overtime($this->tema, 700, 'salary', 'rejected');
        Overtime::withoutEvents(fn () => Overtime::whereKey($approved->id)->update(['ot_employee_id' => $waiting->ot_employee_id]));
        $this->pay(null, [$on, $done], ['method' => 'payroll', 'payroll_month' => now()->format('Y-m')])->assertSessionHasNoErrors();
        DB::table('salaries')->insert(['employee_id' => $done->ot_employee_id, 'field_id' => $this->tema->id, 'salary_month' => now()->startOfMonth()->toDateString(),
            'payment_status' => 'approved', 'user_id' => $this->fin->id, 'created_at' => now(), 'updated_at' => now()]);

        $r = \App\Support\OvertimePay::paySummary(now()->subWeek(), now(), 'salary');
        $t = $r['totals'];
        $this->assertEquals([4, 150, 10, 20, 40, 80, 1], [$t['entries'], $t['total'], $t['waiting'], $t['approved'], $t['out'], $t['paid'], $t['paid_guards']]);
        // In cash: 500 owed, 25 handed over, 30 sent by MoMo and not confirmed yet.
        [$given, $sent] = [$this->overtime($this->tema, 25), $this->overtime($this->tema, 30)];
        $fund = $this->fund();
        $this->act($fund, 'add', [$given]);
        $this->act($fund, 'pay', [$given]);
        $this->pay(null, [$sent], ['method' => 'momo', 'bank_id' => $this->gcb->id])->assertSessionHasNoErrors();
        $c = \App\Support\OvertimePay::paySummary(now()->subWeek(), now(), 'cash');
        $this->assertEquals([3, 555, 0, 500, 30, 25], [$c['totals']['entries'], $c['totals']['total'], $c['totals']['waiting'], $c['totals']['approved'], $c['totals']['out'], $c['totals']['paid']]);
        $this->assertSame('Cash', $c['guards']->firstWhere('name', $given->otEmployee->name)['how']);
        $this->assertCount(3, $r['guards'], 'one line per guard');
        $this->assertSame([$done->otEmployee->name, now()->format('M Y')], [$r['guards'][0]['name'], $r['guards'][0]['how']]);

        $this->get(url('overtime-report?period=yearly&date=' . now()->subDay()->toDateString()))->assertOk()->assertSee('Overtime Paid With Salary')->assertSee('Overtime Paid in Cash')->assertSee($done->otEmployee->name);
        $hr = User::create(['name' => 'HR', 'email' => 'hr@x.test', 'password' => 'x', 'field_id' => 1, 'role_id' => Role::idOf(Role::MANAGER), 'department_id' => Department::idOf(Department::HR)]);
        $this->actingAs($hr)->get(url('overtime-report'))->assertOk()->assertSee('Overtime Paid With Salary')->assertSee('Overtime Paid in Cash');
    }

    public function test_the_report_summaries_follow_every_period_and_date(): void
    {
        // Wednesday 12 Aug 2026; each entry is inside one period more than the one before.
        $days = ['2026-08-12' => 1, '2026-08-10' => 2, '2026-08-31' => 4, '2026-07-01' => 8, '2026-12-31' => 16, '2026-01-01' => 32, '2025-12-31' => 64];
        foreach ($days as $day => $amount) {
            foreach (['cash' => 1, 'salary' => 100] as $by => $times) {
                $o = $this->overtime($this->tema, $amount * $times, $by);
                Overtime::withoutEvents(fn () => Overtime::whereKey($o->id)->update(['entry_date' => $day . ' 00:00:00']));
            }
        }
        foreach (['daily' => 1, 'weekly' => 3, 'monthly' => 7, 'quarterly' => 15, 'semiannual' => 31, 'yearly' => 63] as $period => $sum) {
            $page = $this->get(url("overtime-report?period=$period&date=2026-08-12"))->assertOk();
            $r = $page->viewData('paySummaries');
            $p = $page->viewData('byPay');
            $this->assertEquals([$sum, $sum * 100, $sum * 101], [$p['cash']['total'], $p['salary']['total'], $page->viewData('total')], "$period headline");
            $this->assertSame($page->viewData('count'), $p['cash']['count'] + $p['salary']['count']);
            $this->assertSame($p['cash']['count'], $p['salary']['count']);
            $this->assertEqualsWithDelta($page->viewData('projection'), $p['cash']['projection'] + $p['salary']['projection'], 0.02);
            $this->assertEquals($sum * 100, $page->viewData('byField')->first()->salary_total);
            $this->assertEquals([$sum, $sum * 100], [$r['cash']['totals']['total'], $r['salary']['totals']['total']], $period);
        }
        $r = $this->get(url('overtime-report?period=daily&date=2025-12-31'))->viewData('paySummaries');
        $this->assertEquals([64, 6400], [$r['cash']['totals']['total'], $r['salary']['totals']['total']], 'another date');
    }
}
