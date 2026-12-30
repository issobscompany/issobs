<?php

namespace Tests\Feature;

use App\Models\Bank;
use App\Models\Client;
use App\Models\Department;
use App\Models\Field;
use App\Models\Role;
use App\Models\Salary;
use App\Models\SalaryTopUps;
use App\Models\User;
use App\Support\PayList;
use App\Support\PaymentRuns;
use App\Support\SalaryFunding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/** Planned (budget + pay list) and what is left to pay after it, on Salary payments and the budget page. */
class SalaryPlannedTest extends TestCase
{
    use RefreshDatabase;

    private User $fm;
    private Field $tema;
    private Client $client;
    private Bank $gcb;
    private Bank $wallet;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\OrganisationSeeder::class);
        $this->seed(\Database\Seeders\AccessSeeder::class);
        $this->tema = Field::forceCreate(['name' => 'Tema']);
        $this->fm = $this->user(Role::FINANCE_MANAGER);
        $this->client = Client::factory()->create(['field_id' => $this->tema->id, 'business_name' => 'Acme Ltd']);
        $bank = fn ($name, $kind, $total) => Bank::forceCreate(['name' => $name, 'branch' => 'x', 'acc_number' => Str::random(6), 'kind' => $kind,
            'total' => $total, 'opening_balance' => $total, 'opening_date' => '2026-11-01', 'is_active' => true]);
        $this->gcb = $bank('GCB', 'bank', 20000);
        $this->wallet = $bank('MoMo Wallet', 'momo', 20000);
        $this->actingAs($this->fm);
    }

    private function user(string $role): User
    {
        return User::create(['name' => $role, 'email' => Str::random(8) . '@x.test', 'password' => 'x', 'field_id' => $this->tema->id,
            'role_id' => Role::idOf($role), 'department_id' => Department::idOf(Department::ACCOUNTS)]);
    }

    private function salary(string $name, ?Bank $bank = null, ?float $net = 900, string $status = 'pending', array $more = []): int
    {
        $emp = DB::table('employees')->insertGetId(['name' => $name, 'field_id' => $this->tema->id, 'user_id' => $this->fm->id,
            'status' => 'Active', 'created_at' => now(), 'updated_at' => now()]);

        return DB::table('salaries')->insertGetId($more + ['salary_month' => '2026-12-01', 'employee_id' => $emp, 'field_id' => $this->tema->id,
            'client_id' => $this->client->id, 'bank_id' => $bank?->id, 'payment_type' => $bank ? 'Bank' : 'Cash', 'payment_status' => $status,
            'net_salary' => $net, 'basic_salary' => 1000, 'shift' => 'Day', 'user_id' => $this->fm->id, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function fundMomo(float $amount): object
    {
        $this->post(route('salary-funding.store'), ['month' => '2026-12', 'channel' => 'momo', 'payment_date' => now()->toDateString(),
            'wallet_id' => $this->wallet->id, 'wallet_amount' => $amount])->assertSessionHasNoErrors();

        return SalaryFunding::openRun('2026-12-01', 'momo');
    }

    private function act(string $act, array $ids, array $more = [])
    {
        return $this->postJson(route('salary-payments.people.act'), ['act' => $act, 'ids' => implode(',', $ids)] + $more);
    }

    private function pay(object $run, array $ids): void
    {
        PayList::save($ids);
        PayList::confirm($run, $ids);
        $this->assertSame(count($ids), PayList::approve($run, $ids)['approved']);
    }

    private function payStatus(int $id): string
    {
        return (string) DB::table('salaries')->where('id', $id)->value('payment_status');
    }

    /** name => row of the list */
    private function rows(array $q = [])
    {
        return collect($this->getJson(route('salary-payments.people', $q + ['month' => '2026-12']))->assertOk()->json('people'))->keyBy('name');
    }

    /** [outstanding, planned, budget part, pay list part, left after plan], each as [staff, amount]. */
    private function figures(): array
    {
        $r = PaymentRuns::report('2026-12-01');
        $f = fn ($x) => [$x['staff'], $x['amount']];
        $this->assertEqualsWithDelta($r['totals']['outstanding'], $r['planned']['amount'] + $r['left_after']['amount'], 0.001);
        $this->assertSame($r['outstanding_staff'], $r['planned']['staff'] + $r['left_after']['staff']);
        foreach (['planned' => ['budget', 'list'], 'left_after' => ['not_planned', 'held', 'topups', 'changed']] as $k => $parts) {
            foreach ([$parts, ['bank', 'momo']] as $split) {
                $this->assertEqualsWithDelta($r[$k]['amount'], collect($split)->sum(fn ($p) => $r[$k][$p]['amount']), 0.001);
                $this->assertSame($r[$k]['staff'], collect($split)->sum(fn ($p) => $r[$k][$p]['staff']));
            }
        }

        return [[$r['outstanding_staff'], $r['totals']['outstanding']], $f($r['planned']), $f($r['planned']['budget']), $f($r['planned']['list']), $f($r['left_after'])];
    }

    /** Names in the Excel of the list a card opens. */
    private function excel(string $state): array
    {
        $file = $this->get(route('salary-payments.people.export', ['month' => '2026-12', 'filter' => 'outstanding', 'state' => $state]))->assertOk()->baseResponse->getFile()->getPathname();

        return collect(array_slice(IOFactory::load($file)->getActiveSheet()->toArray(null, true, false), 4))
            ->filter(fn ($r) => is_numeric($r[0]))->pluck(2)->sort()->values()->all();
    }

    public function test_the_figures_from_budget_to_paid(): void
    {
        [$a, $b] = [$this->salary('Ama', null, 900), $this->salary('Kofi', null, 700)];
        $this->salary('Yaw', $this->gcb, 500);
        $this->assertEquals([[3, 2100], [0, 0], [0, 0], [0, 0], [3, 2100]], $this->figures());

        $this->act('budget', [$a, $b]);
        $this->assertEquals([[3, 2100], [2, 1600], [2, 1600], [0, 0], [1, 500]], $this->figures());

        // Funded and on the pay list: still planned, nothing jumps back.
        $run = $this->fundMomo(5000);
        PayList::save([$a]);
        $this->assertEquals([[3, 2100], [2, 1600], [1, 700], [1, 900], [1, 500]], $this->figures());
        PayList::confirm($run, [$a]);
        $this->assertEquals([[3, 2100], [2, 1600], [1, 700], [1, 900], [1, 500]], $this->figures());

        // Paid: outstanding falls, what is left after the plan does not.
        PayList::approve($run, [$a]);
        $this->assertEquals([[2, 1200], [1, 700], [1, 700], [0, 0], [1, 500]], $this->figures());

        // Held: out of the plan, still owed.
        $this->act('hold', [$b], ['reason' => 'Uniform not returned']);
        $this->assertEquals([[2, 1200], [0, 0], [0, 0], [0, 0], [2, 1200]], $this->figures());
        $this->assertEquals(700, PaymentRuns::report('2026-12-01')['left_after']['held']['amount']);
    }

    public function test_taken_off_the_pay_list_or_the_budget_is_left_to_pay_again(): void
    {
        [$a, $b] = [$this->salary('Ama', null, 900), $this->salary('Kofi', null, 700)];
        $run = $this->fundMomo(5000);
        PayList::save([$a]);
        $this->act('budget', [$b]);
        $this->assertEquals([2, 1600], $this->figures()[1]);
        PayList::remove($run, [$a]);
        \App\Support\SalaryBudget::remove([$b]);
        $this->assertEquals([[2, 1600], [0, 0], [0, 0], [0, 0], [2, 1600]], $this->figures());
    }

    public function test_part_paid_changed_and_other_months(): void
    {
        [$part, $paid] = [$this->salary('Part', null, 900), $this->salary('Paid', null, 600)];
        $this->act('budget', [$this->salary('January', null, 5000, 'pending', ['salary_month' => '2027-01-01'])]);
        DB::table('salary_payments')->insert(['salary_month' => '2026-12-01', 'salary_id' => $part, 'kind' => 'salary', 'source' => 'creditor', 'amount' => 400, 'net_at_payment' => 900, 'created_at' => now()]);
        $this->act('budget', [$part]);
        $run = $this->fundMomo(5000);
        $this->pay($run, [$paid]);
        // Only the balance is planned.
        $this->assertEquals([[1, 500], [1, 500], [1, 500], [0, 0], [0, 0]], $this->figures());
        // His net went up after he was paid: the difference is left to pay.
        DB::table('salaries')->where('id', $paid)->update(['net_salary' => 650]);
        $this->assertEquals([[2, 550], [1, 500], [1, 500], [0, 0], [1, 50]], $this->figures());
        $this->assertEquals(50, PaymentRuns::report('2026-12-01')['left_after']['changed']['amount']);
    }

    public function test_the_cards_their_lists_and_the_budget_page_agree(): void
    {
        [$a, $b, $c] = [$this->salary('Budgeted', null, 900), $this->salary('Listed', null, 700), $this->salary('Topped', null, 400)];
        $this->salary('Free', $this->gcb, 350);
        $this->salary('Held', null, 250, 'hold');
        $run = $this->fundMomo(5000);
        $this->pay($run, [$c]);
        $this->act('topup', [$c], ['amounts' => [$c => 60], 'reason' => 'Extra duty'])->assertOk();
        PayList::save([$b]);
        $this->act('budget', [$a]);
        $this->assertEquals([[5, 2260], [2, 1600], [1, 900], [1, 700], [3, 660]], $this->figures());

        $this->assertSame(['Budgeted', 'Listed'], $this->excel('planned'));
        $this->assertSame(['Free', 'Held', 'Topped'], $this->excel('not_planned'));

        $html = $this->get(route('salary-payments.index', ['month' => '2026-12']))->assertOk()->getContent();
        foreach (['spPlannedCard' => '1,600.00', 'spLeftCard' => '660.00'] as $id => $amount) {
            $this->assertMatchesRegularExpression('/id="' . $id . '".*?<div class="v ?">' . preg_quote($amount, '/') . '</s', $html);
        }
        $this->get(route('salary-budget.index', ['month' => '2026-12']))->assertOk()->assertSeeInOrder(['id="sbAfter"', '660.00', '3 still to pay'], false);
    }
}
