<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Role;
use App\Models\User;
use App\Support\Dashboards\DashboardContext;
use App\Support\EmployeeCreator;
use App\Support\Organisation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Stable keys on departments and roles (docs/organisation.md). */
class OrganisationKeysTest extends TestCase
{
    use RefreshDatabase;

    /** Rows as they are on an install before keys: inserted straight, so nothing keys them. */
    private function existingRows(): void
    {
        DB::table('departments')->insert(array_map(fn ($id, $n) => ['id' => $id, 'name' => $n],
            [1, 2, 3, 4, 5, 6, 7], ['Accounts', 'IT', 'Guest', 'HR', 'System', 'Operations', 'Administration']));
        DB::table('roles')->insert(array_map(fn ($id, $n) => ['id' => $id, 'name' => $n],
            [1, 2, 3, 5, 7, 27, 40], ['Invoice', 'finance  MANAGER', 'Manager', 'Director', 'Guard', 'Admin Assistant', 'Cleaner']));
        Role::flushKeys();
        Department::flushKeys();
    }

    public function test_existing_rows_are_keyed_by_name(): void
    {
        $this->existingRows();
        Organisation::assignKeysByName();

        $this->assertSame(2, Role::idOf(Role::FINANCE_MANAGER), 'name match ignores case and spaces');
        $this->assertSame(27, Role::idOf(Role::ADMIN_ASSISTANT));
        $this->assertSame(7, Role::idOf(Role::GUARD));
        $this->assertSame(3, Department::idOf(Department::GUEST));
        $this->assertSame(7, Department::idOf(Department::ADMINISTRATION));
        $this->assertNull(DB::table('roles')->where('id', 40)->value('key'), 'a company\'s own role has no key');
        $this->assertNull(DB::table('departments')->where('id', 2)->value('key'));

        $this->artisan('roles:keys')->expectsOutputToContain('Keys checked')->assertExitCode(0);
    }

    public function test_a_key_on_the_wrong_row_can_be_moved(): void
    {
        $this->existingRows();
        // Someone had renamed role 27, and an unrelated new role took the name.
        DB::table('roles')->where('id', 27)->update(['name' => 'Office Assistant']);
        DB::table('roles')->insert(['id' => 41, 'name' => 'Admin Assistant']);
        Organisation::assignKeysByName();
        $this->assertSame(41, Role::idOf(Role::ADMIN_ASSISTANT));

        $this->artisan('roles:keys')->assertExitCode(0);
        $this->artisan('roles:keys', ['--set' => ['role:27=admin_assistant']])->assertExitCode(0);
        $this->assertSame(27, Role::idOf(Role::ADMIN_ASSISTANT));
        $this->assertNull(DB::table('roles')->where('id', 41)->value('key'), 'the key moves, it is never on two rows');

        $this->artisan('roles:keys', ['--set' => ['role:27=not_a_key']])->assertExitCode(1);
    }

    public function test_keys_are_never_overwritten_by_name_matching(): void
    {
        $this->existingRows();
        DB::table('roles')->where('id', 40)->update(['key' => Role::MANAGER]); // set by hand
        Organisation::assignKeysByName();

        $this->assertSame(40, Role::idOf(Role::MANAGER));
        $this->assertNull(DB::table('roles')->where('id', 3)->value('key'));
    }

    public function test_a_new_install_gets_the_standard_set_once(): void
    {
        $this->seed(\Database\Seeders\OrganisationSeeder::class);
        $this->seed(\Database\Seeders\OrganisationSeeder::class);

        $this->assertSame(count(Organisation::ROLES), Role::whereNotNull('key')->count());
        $this->assertSame(count(Organisation::DEPARTMENTS), Department::count());
        $this->assertSame(Department::idOf(Department::OPERATIONS), (int) Role::find(Role::idOf(Role::GUARD))->department_id);
        $this->artisan('roles:keys')->assertExitCode(0);
    }

    public function test_the_standard_set_keeps_existing_names(): void
    {
        $this->existingRows();
        Organisation::ensureStandardSet();

        $this->assertSame('finance  MANAGER', Role::find(2)->name);
        $this->assertSame(7, Role::idOf(Role::GUARD));
        $this->assertNotNull(Role::idOrNull(Role::RIDER), 'missing ones are added');
    }

    public function test_renaming_a_role_on_screen_keeps_its_key_and_the_routing(): void
    {
        $this->existingRows();
        Organisation::assignKeysByName();
        $this->seed(\Database\Seeders\AccessSeeder::class); // routing follows the grants
        $admin = User::create(['name' => 'A', 'email' => 'a@x.test', 'password' => Hash::make('x'), 'department_id' => 7, 'role_id' => 3, 'field_id' => 1]);

        $system = User::create(['name' => 'S', 'email' => 's@x.test', 'password' => Hash::make('x'), 'department_id' => 5, 'field_id' => 1]);
        $this->actingAs($system)->put('/role/3', ['name' => 'Branch Manager', 'key' => 'director'])->assertRedirect();

        $this->assertSame('Branch Manager', Role::find(3)->name);
        $this->assertSame(Role::MANAGER, Role::find(3)->key, 'a form never sets a key');
        $this->assertSame('pending', EmployeeCreator::workflowFor($admin->fresh())['ho_status'], 'still routed as a branch manager');
    }

    public function test_guards_are_the_guard_role(): void
    {
        $this->existingRows();
        Organisation::assignKeysByName();
        $this->assertSame(7, DashboardContext::guardRoleId());

        DB::table('roles')->where('id', 7)->update(['key' => null]);
        Role::flushKeys();
        $this->assertSame(0, DashboardContext::guardRoleId(), 'no guard role matches no one');
    }

    /** The point of the change: no role or department is referred to by a number in the code. */
    public function test_no_role_or_department_id_is_hard_coded(): void
    {
        $pattern = '/(role_id|department_id|role\??->id|department\??->id)[\'"]?\s*(==|===|!=|,|=)\s*[\'"]?\d+[\'"]?\s*[\),&|]/';
        $hits = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path()));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            foreach (file($file->getPathname()) as $n => $line) {
                if (preg_match($pattern, $line) && ! str_contains($line, "'id' =>")) {
                    $hits[] = str_replace(base_path() . '/', '', $file->getPathname()) . ':' . ($n + 1) . '  ' . trim($line);
                }
            }
        }
        $this->assertSame([], $hits, "Use Role::idOf(Role::...) / \$user->roleIs(...) instead:\n" . implode("\n", $hits));
    }

    /** Who may do what is a permission; what a role IS is its key. Never its name. */
    public function test_no_check_by_role_or_department_name(): void
    {
        $patterns = [
            '/->(hasRole|hasPermission|hasNotRole)\(/',
            '/(role|department)\??->name\s*(===?|!==?)/',
        ];
        $hits = [];
        foreach ([app_path(), resource_path('views')] as $dir) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir)) as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                foreach (file($file->getPathname()) as $n => $line) {
                    if (str_contains($line, "=== 'System'")) { // the System super user, by name as a fallback to its key
                        continue;
                    }
                    foreach ($patterns as $p) {
                        if (preg_match($p, $line)) {
                            $hits[] = str_replace(base_path() . '/', '', $file->getPathname()) . ':' . ($n + 1) . '  ' . trim($line);
                        }
                    }
                }
            }
        }
        $this->assertSame([], $hits, "Use \$user->canDo('module.action'), or roleIs() / inDepartment() by key:\n" . implode("\n", $hits));
    }
}
