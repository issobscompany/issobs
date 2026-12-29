<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Client;
use App\Models\Department;
use App\Models\employee;
use App\Models\GuardPosting;
use App\Models\Role;
use App\Models\User;
use App\Support\Attendance\Employment;
use App\Support\Attendance\KioskRecorder;
use Carbon\Carbon;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Tests\TestCase;

/**
 * Two errors seen on the live server (December 2026):
 *  1. "Duplicate entry '1625-2026-12-27-day'": two saves of one guard's shift at the same moment;
 *  2. "Could not parse '20278-01'": a year typed with five figures.
 */
class LiveErrorsTest extends TestCase
{
    use RefreshDatabase;

    private User $ops;
    private Client $here;
    private Client $there;
    private employee $guard;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-27 10:00:00');
        DB::table('fields')->insert([['id' => 1, 'name' => 'Accra']]);
        $this->seed(\Database\Seeders\OrganisationSeeder::class);
        $this->seed(\Database\Seeders\AccessSeeder::class);
        $this->ops = $this->user(Department::OPERATIONS, Role::OFFICER);
        GuardPosting::create(['employee_id' => 0, 'client_id' => 0, 'started_on' => '2026-12-01', 'ended_on' => '2026-12-01', 'source' => 'start']);
        $this->here = $this->client('Harbour');
        $this->there = $this->client('Ridge');
        $this->guard = new employee();
        $this->guard->forceFill(['name' => 'Kofi', 'client_id' => $this->here->id, 'status' => 'Active', 'field_id' => 1, 'user_id' => $this->ops->id])->save();
        GuardPosting::where('employee_id', $this->guard->id)->update(['started_on' => '2026-12-01']);
        DB::table('client_employee')->insert(['client_id' => $this->here->id, 'employee_id' => $this->guard->id, 'shift' => 'day']);
        Employment::flush();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Employment::flush();
        parent::tearDown();
    }

    private function user(string $department, string $role): User
    {
        static $n = 0;
        $n++;

        return User::forceCreate(['name' => "U$n", 'email' => "live$n@example.test", 'password' => 'x', 'field_id' => 1,
            'department_id' => Department::idOf($department), 'role_id' => Role::idOf($role)]);
    }

    private function client(string $name): Client
    {
        return Client::forceCreate(['name' => $name, 'business_name' => $name, 'phone_number' => '000', 'address' => 'x',
            'field_id' => 1, 'user_id' => $this->ops->id, 'status' => 'Active', 'ho_status' => 'approved']);
    }

    /** Another request saves the same guard and shift after ours checked and before ours saves. */
    private function someoneElseSavesFirst(Client $at, string $status, string $date = '2026-12-27', array $extra = []): void
    {
        $row = $extra + ['client_id' => $at->id, 'employee_id' => $this->guard->id, 'work_date' => $date,
            'shift' => 'day', 'status' => $status, 'source' => 'manual', 'created_at' => now(), 'updated_at' => now()];
        $done = false;
        $save = function () use ($row) {
            $slot = ['employee_id' => $row['employee_id'], 'work_date' => $row['work_date'], 'shift' => 'day'];
            if (DB::table('attendances')->where($slot)->doesntExist()) {
                DB::table('attendances')->insert($row);
            }
        };
        Attendance::creating(function () use (&$done, $save) {
            if (! $done) {
                $done = true;
                $save();
            }
        });
        // It is another person's save: undoing ours does not undo theirs.
        $undone = false;
        Event::listen(TransactionRolledBack::class, function () use (&$done, &$undone, $save) {
            if ($done && ! $undone) {
                $undone = true;
                $save();
            }
        });
    }

    private function mark(string $status)
    {
        return $this->actingAs($this->ops)->postJson(route('attendance.mark', $this->here), [
            'employee_id' => $this->guard->id, 'date' => '2026-12-27', 'shift' => 'day', 'status' => $status]);
    }

    public function test_two_marks_at_once_on_the_sheet_leave_one_row(): void
    {
        $this->someoneElseSavesFirst($this->here, Attendance::PRESENT);

        $this->mark(Attendance::ABSENT)->assertOk();

        $this->assertSame([Attendance::ABSENT], Attendance::pluck('status')->all(), 'the later mark is a change to the first');
    }

    public function test_a_guard_just_marked_at_another_client_is_refused_not_an_error(): void
    {
        $this->someoneElseSavesFirst($this->there, Attendance::PRESENT);

        $this->mark(Attendance::PRESENT)->assertStatus(422)->assertJsonFragment(['message' => 'This guard is already recorded at another client for that shift.']);

        $this->assertSame([$this->there->id], Attendance::pluck('client_id')->map(fn ($v) => (int) $v)->all());
    }

    public function test_the_kiosk_survives_it(): void
    {
        $this->someoneElseSavesFirst($this->here, Attendance::PRESENT);
        $r = KioskRecorder::record($this->here, $this->guard, '2026-12-27', 'day', Attendance::ABSENT, $this->ops, []);
        $this->assertTrue($r['ok']);
        $this->assertSame([Attendance::ABSENT], Attendance::pluck('status')->all());
    }

    public function test_the_same_move_sent_twice_is_one_move(): void
    {
        $this->someoneElseSavesFirst($this->there, Attendance::PRESENT, '2026-12-27', ['moved_from_client_id' => $this->here->id]);
        $this->actingAs($this->ops)->postJson(route('attendance.move', $this->here), ['employee_id' => $this->guard->id,
            'date' => '2026-12-27', 'shift' => 'day', 'to_client_id' => $this->there->id])->assertOk();
        $this->assertSame(1, Attendance::count());
    }

    public function test_filling_blanks_leaves_a_day_someone_just_marked(): void
    {
        $this->someoneElseSavesFirst($this->here, Attendance::SICK, '2026-12-01');
        $this->actingAs($this->ops)->post(route('attendance.fill', $this->here), ['month' => '2026-12'])->assertSessionHas('success');
        $this->assertSame(27, Attendance::count());
        $this->assertSame(Attendance::SICK, Attendance::where('work_date', '2026-12-01')->value('status'), 'left as it was');
    }

    public function test_a_five_figure_year_goes_back_with_a_message(): void
    {
        Exceptions::fake();
        $fm = $this->user(Department::ACCOUNTS, Role::FINANCE_MANAGER);
        $pages = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())
            ->filter(fn ($r) => in_array('GET', $r->methods(), true) && ! str_starts_with($r->uri(), '_') && ! preg_match('/\{(?!month|date)/', $r->uri()));
        $caught = 0;
        foreach ($pages as $route) {
            $uri = '/' . preg_replace('/\{(month|date)\??\}/', '20278-01', $route->uri());
            $res = $this->actingAs($fm)->from('/home')->get($uri . '?month=20278-01');
            // Only date errors count here: some reports need MySQL or records this test has not got.
            for ($e = $res->getStatusCode() === 500 ? $res->baseResponse->exception ?? null : null; $e; $e = $e->getPrevious()) {
                $this->assertNotInstanceOf(\Carbon\Exceptions\InvalidFormatException::class, $e, $uri);
            }
            if (session()->has('bad_date')) {
                $caught++;
                $res->assertRedirect('/home');
                $this->assertStringContainsString('20278-01', session('bad_date'));
                session()->forget('bad_date');
            }
        }
        $this->assertGreaterThan(0, $caught, 'at least one page used to fail');
        fwrite(STDERR, "\n[$caught of {$pages->count()} pages would have failed]\n");
        Exceptions::assertNotReported(\Carbon\Exceptions\InvalidFormatException::class);
    }

    public function test_the_message_shows_and_date_boxes_stop_at_four_figures(): void
    {
        $fm = $this->user(Department::ACCOUNTS, Role::FINANCE_MANAGER);
        $this->actingAs($fm)->withSession(['bad_date' => 'The date "20278-01" could not be read.'])->get('/home')->assertOk()
            ->assertSee('could not be read')->assertSee("month: '9999-12'", false);
    }

    public function test_a_bad_date_that_nobody_typed_is_still_an_error(): void
    {
        \Illuminate\Support\Facades\Route::middleware('web')->get('/_bad', fn () => Carbon::parse('nonsense-from-code'));
        $this->actingAs($this->ops)->get('/_bad?month=2026-12')->assertStatus(500);
    }
}
