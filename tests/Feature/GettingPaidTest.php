<?php

namespace Tests\Feature;

use App\Jobs\SendPaymentReminder;
use App\Mail\PaymentReminderMail;
use App\Mail\ProofPackMail;
use App\Models\Attendance;
use App\Models\Client;
use App\Models\Department;
use App\Models\employee;
use App\Models\GuardPosting;
use App\Models\Invoice;
use App\Models\InvoiceNotice;
use App\Models\Role;
use App\Models\User;
use App\Services\Receipts\ProofPack;
use App\Support\Company;
use App\Support\PaymentReminders;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Proof packs and payment reminders (docs/getting-paid.md). */
class GettingPaidTest extends TestCase
{
    use RefreshDatabase;

    private User $fm;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-02-10 08:00:00');
        Company::flush();
        config(['subscription.enforce' => false]);
        DB::table('fields')->insert([['id' => 1, 'name' => 'Accra'], ['id' => 2, 'name' => 'Tema']]);
        $this->seed(\Database\Seeders\OrganisationSeeder::class);
        $this->seed(\Database\Seeders\AccessSeeder::class);
        $this->fm = $this->user(Role::FINANCE_MANAGER, Department::ACCOUNTS, 1);
        GuardPosting::create(['employee_id' => 0, 'client_id' => 0, 'started_on' => '2027-01-01', 'ended_on' => '2027-01-01', 'source' => 'start']);
        Mail::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Company::flush();
        parent::tearDown();
    }

    private function user(string $role, string $dept, int $office): User
    {
        static $n = 0;
        $n++;

        return User::create(['name' => "User $n", 'email' => "gp$n@example.test", 'password' => 'x', 'field_id' => $office,
            'role_id' => Role::idOf($role), 'department_id' => Department::idOf($dept)]);
    }

    private function client(string $name, array $extra = []): Client
    {
        return Client::forceCreate($extra + ['name' => 'Mr ' . $name, 'business_name' => $name, 'phone_number' => '0244000111', 'address' => 'x',
            'field_id' => 1, 'user_id' => $this->fm->id, 'status' => 'Active', 'ho_status' => 'approved', 'email' => strtolower($name) . '@client.test']);
    }

    private function invoice(Client $c, string $due, float $total = 5000, string $month = '2027-01-01'): Invoice
    {
        $inv = new Invoice();
        $inv->forceFill(['client_id' => $c->id, 'invoice_month' => $month, 'due_date' => $due, 'total' => $total, 'sub_amount' => $total,
            'balance' => $total, 'status' => 'uncompleted', 'user_id' => $this->fm->id, 'created_at' => '2027-01-02 09:00:00'])->save();

        return $inv;
    }

    private function pay(Invoice $inv, float $amount, string $status = 'approved'): void
    {
        $cols = array_flip(\Schema::getColumnListing('receipts'));
        $receipt = DB::table('receipts')->insertGetId(array_intersect_key(['client_id' => $inv->client_id, 'invoice_id' => $inv->id, 'total' => $amount,
            'amount_received' => $amount, 'receipt_month' => '2027-02-01', 'status' => 'completed', 'ho_status' => $status, 'user_id' => $this->fm->id,
            'unapplied_amount' => 0, 'created_at' => now(), 'updated_at' => now()], $cols));
        $cols = array_flip(\Schema::getColumnListing('receipt_allocations'));
        DB::table('receipt_allocations')->insert(array_intersect_key(['receipt_id' => $receipt, 'invoice_id' => $inv->id, 'amount_applied' => $amount,
            'settled' => $amount, 'source' => 'receipt', 'created_at' => now(), 'updated_at' => now()], $cols));
    }

    private function turnOn(string $since = '2027-01-01'): void
    {
        PaymentReminders::save(true, array_keys(PaymentReminders::STAGES), null);
        Company::save(['reminders_since' => $since]);
    }

    /* ---------------- reminders ---------------- */

    public function test_nothing_is_sent_until_reminders_are_turned_on(): void
    {
        $this->invoice($this->client('Harbour'), '2027-02-10');
        $this->artisan('reminders:send')->expectsOutputToContain('off')->assertExitCode(0);
        Mail::assertNothingSent();
    }

    public function test_turning_on_does_not_write_about_old_debts(): void
    {
        $c = $this->client('Harbour');
        $this->invoice($c, '2026-11-30');   // long overdue
        $this->invoice($c, '2027-02-02');   // 7 days overdue was yesterday
        $new = $this->invoice($c, '2027-02-10');
        $this->actingAs($this->fm)->post(route('reminders.settings'), ['on' => 1, 'stages' => [-3, 0, 7, 14, 30]])->assertSessionHas('success');

        $due = PaymentReminders::due();
        $this->assertSame([$new->id], $due->first()['invoices']->pluck('id')->all());
    }

    public function test_one_email_per_client_and_each_stage_once(): void
    {
        $this->turnOn();
        $c = $this->client('Harbour');
        $a = $this->invoice($c, '2027-02-10', 5000);
        $b = $this->invoice($c, '2027-02-03', 1200.50);
        $this->invoice($this->client('Later'), '2027-03-20');

        $this->artisan('reminders:send')->assertExitCode(0);
        Mail::assertSent(PaymentReminderMail::class, 1);
        Mail::assertSent(PaymentReminderMail::class, function ($m) {
            $m->assertHasTo('harbour@client.test');
            $m->assertSeeInHtml('6,200.50');

            return $m->entry['tone'] === 'late';
        });
        $this->assertEqualsCanonicalizing([[$a->id, 0], [$b->id, 7]], InvoiceNotice::get()->map(fn ($n) => [$n->invoice_id, $n->stage])->all());

        $this->artisan('reminders:send');
        Mail::assertSent(PaymentReminderMail::class, 1);   // not twice

        Carbon::setTestNow('2027-02-17 08:00:00');          // a: 7 days late, b: 14
        $this->artisan('reminders:send');
        Mail::assertSent(PaymentReminderMail::class, 2);
        $this->assertSame(4, InvoiceNotice::count());
    }

    public function test_whoever_has_paid_is_left_alone(): void
    {
        $this->turnOn();
        $paid = $this->invoice($this->client('Paid'), '2027-02-10');
        $this->pay($paid, 5000, 'pending');                 // receipt entered, head office has not approved it yet
        $part = $this->invoice($this->client('Part'), '2027-02-10');
        $this->pay($part, 2000);
        $credit = $this->client('Credit');
        $this->invoice($credit, '2027-02-10', 300);
        DB::table('receipts')->insert(array_intersect_key(['client_id' => $credit->id, 'total' => 400, 'amount_received' => 400, 'unapplied_amount' => 400,
            'receipt_month' => '2027-02-01', 'user_id' => $this->fm->id, 'status' => 'completed', 'created_at' => now()], array_flip(\Schema::getColumnListing('receipts'))));

        $due = PaymentReminders::due();
        $this->assertSame(['Part'], $due->map(fn ($e) => $e['client']->business_name)->all());
        $this->assertSame(3000.0, $due->first()['total']);
    }

    public function test_a_payment_entered_after_queueing_stops_the_email(): void
    {
        $this->turnOn();
        $inv = $this->invoice($this->client('Harbour'), '2027-02-10');
        $job = new SendPaymentReminder($inv->client_id);
        $this->pay($inv, 5000);
        $job->handle();
        Mail::assertNothingSent();
    }

    public function test_new_invoices_stopped_clients_and_missed_stages(): void
    {
        $this->turnOn();
        $fresh = $this->invoice($this->client('Fresh'), '2027-02-10');
        DB::table('invoices')->where('id', $fresh->id)->update(['created_at' => '2027-02-09 16:00:00']);
        $this->invoice($this->client('Stopped', ['payment_reminders' => false]), '2027-02-10');
        $this->invoice($this->client('Missed'), '2027-02-05');       // "due" was 5 days ago, 7 days late not reached
        $this->invoice($this->client('Sunday'), '2027-02-08');       // missed by two days: still sent

        $this->assertSame(['Sunday'], PaymentReminders::due()->map(fn ($e) => $e['client']->business_name)->all());
    }

    public function test_a_locked_subscription_sends_nothing_and_a_dry_run_only_lists(): void
    {
        $this->turnOn();
        $this->invoice($this->client('Harbour'), '2027-02-10');
        $this->artisan('reminders:send --dry-run')->expectsOutputToContain('Harbour: GHS 5,000.00')->assertExitCode(0);
        $this->mock(\App\Support\Subscription::class, fn ($m) => $m->shouldReceive('locked')->andReturn(true));
        $this->artisan('reminders:send')->expectsOutputToContain('read-only');
        Mail::assertNothingSent();
        $this->assertSame(0, InvoiceNotice::count());
    }

    public function test_whatsapp_for_a_client_without_email(): void
    {
        $this->turnOn();
        $c = $this->client('Harbour', ['email' => null]);
        $inv = $this->invoice($c, '2027-02-10');
        $this->artisan('reminders:send')->expectsOutputToContain('no email');
        Mail::assertNothingSent();

        $this->actingAs($this->fm)->get(route('reminders.index'))->assertOk()->assertSee('No email saved')->assertSee('WhatsApp');
        $to = $this->actingAs($this->fm)->post(route('reminders.whatsapp', $c))->headers->get('Location');
        $this->assertStringStartsWith('https://wa.me/233244000111?text=', $to);
        $this->assertStringContainsString('GHS 5,000.00', rawurldecode($to));
        $this->assertDatabaseHas('invoice_notices', ['invoice_id' => $inv->id, 'via' => 'whatsapp', 'user_id' => $this->fm->id]);
        $this->actingAs($this->fm)->post(route('reminders.whatsapp', $c))->assertSessionHas('error');
    }

    public function test_who_may_do_what(): void
    {
        $c = $this->client('Harbour');
        $inv = $this->invoice($c, '2027-02-10');
        $far = $this->invoice($this->client('Far', ['field_id' => 2]), '2027-02-10');
        $assistant = $this->user(Role::ADMIN_ASSISTANT, Department::ADMINISTRATION, 1);   // invoices.view, own office

        $this->actingAs($assistant)->get(route('reminders.index'))->assertOk()->assertSee('Harbour')->assertDontSee('>Far<', false);
        $this->actingAs($assistant)->get(route('invoice.proof', $inv))->assertOk()->assertDontSee('Send proof pack');
        $this->actingAs($assistant)->get(route('invoice.proof', $far))->assertForbidden();
        $this->actingAs($assistant)->post(route('reminders.settings'), ['on' => 1, 'stages' => [0]])->assertForbidden();
        $this->actingAs($assistant)->post(route('invoice.proof.email', $inv), ['to' => 'a@b.test'])->assertForbidden();
        $this->actingAs($this->user(Role::DIRECTOR, Department::ACCOUNTS, 1))->post(route('reminders.toggle', $c))->assertForbidden();
        $this->assertFalse(PaymentReminders::on());

        $this->actingAs($this->fm)->post(route('reminders.settings'), ['on' => 1])->assertSessionHasErrors('stages');
        $this->actingAs($this->fm)->post(route('reminders.toggle', $c))->assertSessionHas('success');
        $this->assertFalse($c->fresh()->payment_reminders);
    }

    /* ---------------- proof pack ---------------- */

    /** One day guard and one night guard agreed; the night guard misses 2 of January's 31 nights. */
    private function january(): Invoice
    {
        $c = $this->client('Harbour');
        DB::table('client_shift_plans')->insert(['client_id' => $c->id, 'effective_month' => '2026-12-01', 'day_guards' => 1, 'night_guards' => 1, 'created_at' => now()]);
        foreach (['day' => 'Kofi Mensah', 'night' => 'Yaw Boateng'] as $shift => $name) {
            $g = new employee();
            $g->forceFill(['name' => $name, 'client_id' => $c->id, 'status' => 'Active', 'field_id' => 1, 'user_id' => $this->fm->id, 'phone_number' => '0209998887'])->save();
            GuardPosting::where('employee_id', $g->id)->update(['started_on' => '2026-12-01']);
            DB::table('client_employee')->insert(['client_id' => $c->id, 'employee_id' => $g->id, 'shift' => $shift]);
            for ($d = 1; $d <= 31; $d++) {
                $away = $shift === 'night' && in_array($d, [10, 11], true);
                DB::table('attendances')->insert(['client_id' => $c->id, 'employee_id' => $g->id, 'work_date' => sprintf('2027-01-%02d', $d), 'shift' => $shift,
                    'status' => $away ? Attendance::ABSENT : Attendance::PRESENT, 'source' => 'manual']);
            }
        }
        $inv = $this->invoice($c, '2027-02-15', 5280);
        DB::table('invoice_data')->insert(['invoice_id' => $inv->id, 'service_name' => 'Security guard', 'quantity' => 2, 'unit_price' => 2200, 'amount' => 4400, 'counts_as_guards' => true]);

        return $inv;
    }

    public function test_the_pack_tells_the_client_exactly_what_was_covered(): void
    {
        $inv = $this->january();
        $this->pay($inv, 280);
        $pack = app(ProofPack::class)->build($inv->fresh());

        $this->assertSame([62, 60], [$pack['required'], $pack['covered']]);
        $this->assertSame([['Kofi Mensah', 31, 0, 31], ['Yaw Boateng', 0, 29, 29]], $pack['guards']->map(fn ($g) => [$g['name'], $g['day'], $g['night'], $g['worked']])->all());
        $this->assertEquals(5000.0, $pack['owed']);
        $this->assertSame(['The client will see 2 guard-shift(s) that nobody covered. Check that the invoice allows for them.'], $pack['warnings']);

        $this->actingAs($this->fm)->get(route('invoice.proof', $inv))->assertOk()
            ->assertSee('60 of 62')->assertSee('10 Jan night (1 short), 11 Jan night (1 short)')->assertSee('Check before you send')
            ->assertDontSee('0209998887');
    }

    public function test_the_email_carries_the_pack_but_not_our_own_notes(): void
    {
        $inv = $this->january();
        $this->actingAs($this->fm)->post(route('invoice.proof.email', $inv), ['to' => 'bad address'])->assertSessionHasErrors('to');
        $this->actingAs($this->fm)->post(route('invoice.proof.email', $inv), ['to' => 'pay@harbour.test, boss@harbour.test'])->assertSessionHas('primary');

        Mail::assertSent(ProofPackMail::class, function ($m) {
            $m->assertHasTo('pay@harbour.test');
            $m->assertSeeInHtml('Yaw Boateng');
            $m->assertDontSeeInHtml('Check before you send');
            $m->assertDontSeeInHtml('0209998887');

            return true;
        });
        $this->assertDatabaseHas('invoice_notices', ['invoice_id' => $inv->id, 'kind' => 'proof_pack', 'sent_to' => 'pay@harbour.test, boss@harbour.test']);
    }

    public function test_staff_are_warned_when_there_is_no_proof(): void
    {
        $inv = $this->invoice($this->client('Empty', ['email' => null]), '2027-02-20', 1000, '2027-02-01');
        $w = implode(' ', app(ProofPack::class)->build($inv)['warnings']);
        foreach (['not over yet', 'No attendance is marked', 'no shift plan', 'no email'] as $expected) {
            $this->assertStringContainsString($expected, $w);
        }
        $this->actingAs($this->fm)->get(route('invoice.proof', $inv))->assertOk()->assertDontSee('Who worked at your site');
        $this->actingAs($this->fm)->get(url('invoice/' . $inv->id))->assertOk()->assertSee('Proof pack');
        $this->actingAs($this->fm)->get(route('receivables.aged.client', $inv->client_id))->assertOk()->assertSee('Proof pack');
    }
}
