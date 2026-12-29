<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Field;
use App\Models\ProformaClient;
use App\Models\Role;
use App\Models\Service;
use App\Models\User;
use App\Support\Access\Access;
use Database\Seeders\AccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** No page opens to a stranger unless it is meant to, and a Guest cannot change the company's set-up. */
class LoginRequiredTest extends TestCase
{
    use RefreshDatabase;

    /** Routes that open without signing in, on purpose. Adding one here is a security decision. */
    private const PUBLIC = [
        'GET /', 'GET login', 'POST login', 'POST logout',
        'GET password/reset', 'POST password/email', 'GET password/reset/{token}', 'POST password/reset',
        'GET password/confirm', 'POST password/confirm',   // these two ask for "auth" themselves
        'GET attend/{token}', 'POST attend/{token}', 'POST attend/{token}/sync',
        'POST billing/hubtel/callback',
        'GET up', 'GET storage/{path}', 'PUT storage/{path}',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['System', 'Accounts', 'Guest', 'HR', 'Operations', 'Administration'] as $name) {
            Department::firstOrCreate(['name' => $name]);
        }
        foreach (['Finance Manager', 'Director', 'Invoice'] as $name) {
            Role::firstOrCreate(['name' => $name]);
        }
        $this->seed(AccessSeeder::class);
        Access::flush();
    }

    private function user(string $department, ?string $role = null): User
    {
        static $n = 0;
        $n++;
        $user = new User();
        $user->forceFill([
            'name' => "$department $n", 'email' => "u$n@example.test", 'password' => 'x', 'phone_number' => sprintf('02%08d', $n),
            'department_id' => Department::where('name', $department)->value('id'),
            'role_id' => $role ? Role::where('name', $role)->value('id') : null,
        ])->save();

        return $user;
    }

    private function proformaClient(): int
    {
        $row = [];
        foreach (Schema::getColumns('proforma_clients') as $c) {
            if (! $c['nullable'] && ! $c['auto_increment'] && $c['default'] === null) {
                $row[$c['name']] = 1;
            }
        }

        return DB::table('proforma_clients')->insertGetId(array_merge($row, ['name' => 'Acme Quote']));
    }

    public function test_every_route_asks_a_stranger_to_sign_in(): void
    {
        $open = [];
        foreach (Route::getRoutes() as $route) {
            foreach (array_diff($route->methods(), ['HEAD', 'OPTIONS']) as $method) {
                $name = $method . ' ' . $route->uri();
                if (in_array($name, self::PUBLIC, true)) {
                    continue;
                }
                $path = '/' . ltrim(preg_replace('/\{[^}]+\}/', '1', str_replace('{board}', 'executive', $route->uri())), '/');
                $response = $this->call($method, $path, [], [], [], ['HTTP_ACCEPT' => str_starts_with($path, '/api/') ? 'application/json' : 'text/html']);
                $refused = $response->getStatusCode() === 401 || $response->headers->get('Location') === route('login');
                if (! $refused) {
                    $open[] = $name . ' => ' . $response->getStatusCode();
                }
            }
        }

        $this->assertSame([], $open, "Open without signing in:\n" . implode("\n", $open));
    }

    public function test_a_page_whose_controller_forgets_auth_is_still_private(): void
    {
        Route::middleware('web')->get('forgot-auth', fn () => 'secret');

        $this->get('/forgot-auth')->assertRedirect(route('login'))->assertDontSee('secret');
        $this->getJson('/forgot-auth')->assertUnauthorized();
    }

    public function test_a_stranger_cannot_touch_proforma_clients_or_services(): void
    {
        $id = $this->proformaClient();
        $service = new Service();
        $service->forceFill(['name' => 'Guarding', 'user_id' => $this->user('System')->id])->save();

        $this->get('/proformaClient')->assertRedirect(route('login'));
        $this->post('/proformaClient', ['name' => 'Mine'])->assertRedirect(route('login'));
        $this->delete("/proformaClient/$id")->assertRedirect(route('login'));
        $this->put("/service/{$service->id}", ['name' => 'Hacked'])->assertRedirect(route('login'));
        $this->get('/cheques')->assertRedirect(route('login'));

        $this->assertSame(['Acme Quote'], ProformaClient::pluck('name')->all());
        $this->assertSame('Guarding', $service->fresh()->name);
    }

    public function test_the_public_pages_still_open(): void
    {
        $this->get('/')->assertOk();
        $this->get('/login')->assertOk();
        $this->get('/password/reset')->assertOk();
        $this->assertStringNotContainsString('/login', (string) $this->get('/attend/unknown-token')->headers->get('Location'));
        $this->assertStringNotContainsString('/login', (string) $this->post('/billing/hubtel/callback', [])->headers->get('Location'));
    }

    public function test_nobody_can_sign_themselves_up(): void
    {
        $this->assertFalse(Route::has('register'));
        $this->post('/register', [
            'name' => 'G', 'email' => 'g@example.test', 'phone_number' => '0200000009',
            'password' => 'password1', 'password_confirmation' => 'password1',
        ]);
        $this->assertDatabaseMissing('users', ['email' => 'g@example.test']);
        $this->assertGuest();
    }

    public function test_a_guest_account_cannot_change_offices_or_see_company_setup(): void
    {
        $guest = $this->user('Guest');

        $this->actingAs($guest)->get('/field')->assertForbidden();
        $this->actingAs($guest)->post('/field', ['name' => 'Rogue'])->assertForbidden();
        $this->actingAs($guest)->get('/company/settings')->assertForbidden();
        $this->actingAs($guest)->get('/setup/import')->assertForbidden();
        $this->assertDatabaseMissing('fields', ['name' => 'Rogue']);
    }

    public function test_the_right_staff_keep_their_access(): void
    {
        $fm = $this->user('Accounts', 'Finance Manager');
        $this->actingAs($fm)->get('/company/settings')->assertOk();
        $this->actingAs($fm)->get('/setup/import')->assertOk();
        $this->actingAs($this->user('Accounts', 'Director'))->get('/setup/go-live')->assertOk();

        $this->actingAs($this->user('System'))->post('/field', ['name' => 'Ho'])->assertRedirect(route('field.index'));
    }

    /** Offices follow the permission, not the role: no role is given it by the code. */
    public function test_whoever_has_the_permission_adds_offices(): void
    {
        Field::forceCreate(['name' => 'Tema']);
        foreach (['Finance Manager', 'Invoice'] as $role) {
            $user = $this->user('Accounts', $role);
            // View only: the list, without the form or the buttons.
            $this->actingAs($user)->get('/field')->assertOk()->assertSee('Tema')
                ->assertDontSee('Add Field Office')->assertDontSee('bx-trash');
            $this->actingAs($user)->post('/field', ['name' => 'Wa'])->assertForbidden();
        }

        DB::table('role_permission')->insert(['role_id' => Role::where('name', 'Invoice')->value('id'),
            'permission_id' => DB::table('permissions')->where('key', 'offices.create')->value('id'), 'scope' => 'all']);
        \App\Support\Access\Access::flush();

        $invoice = $this->user('Accounts', 'Invoice');
        $this->actingAs($invoice)->get('/field')->assertOk()->assertSee('Add Field Office')->assertDontSee('bx-trash');
        $this->actingAs($invoice)->post('/field', ['name' => 'Wa'])->assertRedirect(route('field.index'));
        $this->assertTrue(Field::where('name', 'Wa')->exists());
        $this->actingAs($this->user('Accounts', 'Finance Manager'))->post('/field', ['name' => 'Ho'])->assertForbidden();
    }

    public function test_a_new_install_tells_other_staff_whom_to_ask(): void
    {
        config(['company.require_setup' => true]);

        $this->actingAs($this->user('Accounts', 'Invoice'))->get('/invoice/create')
            ->assertRedirect(route('home'))->assertSessionHas('warning');
        $this->actingAs($this->user('Accounts', 'Finance Manager'))->get('/invoice/create')
            ->assertRedirect(route('company.settings'));
    }
}
