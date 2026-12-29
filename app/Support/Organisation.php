<?php

namespace App\Support;

use App\Models\Department;
use App\Models\Role;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The standard departments and roles every ISSOBS install has, each with a stable key.
 *
 * Code refers to a department or role by its key (Role::GUARD, Department::HR), never by
 * its ID (which differs at every company's install) or its name (which people rename on
 * the Departments & Roles screen). Keys say what a role IS (a guard, the Finance Manager);
 * what someone MAY DO is a permission (docs/access-control.md).
 *
 * A company can add its own departments and roles; those have no key.
 * docs/organisation.md
 */
final class Organisation
{
    /** key => [name, other names it is known by] */
    public const DEPARTMENTS = [
        Department::SYSTEM => ['System', []],
        Department::GUEST => ['Guest', ['Guests']],
        Department::ACCOUNTS => ['Accounts', ['Finance', 'Accounts Department']],
        Department::HR => ['HR', ['Human Resources', 'Human Resource']],
        Department::OPERATIONS => ['Operations', ['Operation']],
        Department::ADMINISTRATION => ['Administration', ['Admin', 'Field Offices']],
    ];

    /** key => [name, other names, department key for a new install] */
    public const ROLES = [
        Role::INVOICE_OFFICER => ['Invoice', ['Invoice Officer', 'Invoicing'], Department::ACCOUNTS],
        Role::FINANCE_MANAGER => ['Finance Manager', [], Department::ACCOUNTS],
        Role::MANAGER => ['Manager', [], null],
        Role::ADMIN_ASSISTANT => ['Admin Assistant', ['Administrative Assistant'], null],
        Role::OFFICER => ['Officer', [], null],
        Role::DIRECTOR => ['Director', [], Department::ADMINISTRATION],
        Role::INTERNAL_AUDITOR => ['Internal Auditor', ['Auditor'], Department::ACCOUNTS],
        Role::GUARD => ['Guard', ['Security Guard', 'Guards'], Department::OPERATIONS],
        Role::DRIVER => ['Driver', [], Department::OPERATIONS],
        Role::RIDER => ['Rider', ['Dispatch Rider'], Department::OPERATIONS],
    ];

    /** Lower case, single spaces: "  FINANCE  manager " == "finance manager". */
    public static function normalise(?string $name): string
    {
        return trim(preg_replace('/\s+/', ' ', Str::lower((string) $name)));
    }

    /**
     * Give every standard department and role that has no key yet its key, found by name
     * (or a known other name). Never changes a key already set, never takes a key another
     * row has. Returns what it set: ["roles" => [id => key], "departments" => [...]].
     */
    public static function assignKeysByName(): array
    {
        $set = ['departments' => [], 'roles' => []];
        foreach (['departments' => [Department::class, self::DEPARTMENTS], 'roles' => [Role::class, self::ROLES]] as $kind => [$model, $catalogue]) {
            if (! Schema::hasColumn((new $model())->getTable(), 'key')) {
                continue;
            }
            $taken = $model::whereNotNull('key')->pluck('key')->flip()->all();
            $rows = $model::whereNull('key')->get(['id', 'name']);
            foreach ($catalogue as $key => $entry) {
                if (isset($taken[$key])) {
                    continue;
                }
                $names = array_map([self::class, 'normalise'], array_merge([$entry[0]], $entry[1]));
                $match = $rows->first(fn ($r) => in_array(self::normalise($r->name), $names, true));
                if ($match) {
                    DB::table($kind)->where('id', $match->id)->update(['key' => $key]);
                    $set[$kind][$match->id] = $key;
                    $taken[$key] = true;
                    $rows = $rows->reject(fn ($r) => $r->id === $match->id);
                }
            }
        }
        Role::flushKeys();
        Department::flushKeys();

        return $set;
    }

    /**
     * Create any standard department or role that is missing (a new company's install), then
     * key the ones that exist by name. Existing names, IDs and keys are never changed.
     */
    public static function ensureStandardSet(): array
    {
        self::assignKeysByName();
        $created = ['departments' => [], 'roles' => []];

        foreach (self::DEPARTMENTS as $key => [$name]) {
            if (! Department::where('key', $key)->exists()) {
                $d = new Department();
                $d->name = self::freeName(Department::class, $name);
                $d->key = $key;
                $d->save();
                $created['departments'][] = $d->name;
            }
        }
        Department::flushKeys();
        foreach (self::ROLES as $key => [$name, , $deptKey]) {
            if (! Role::where('key', $key)->exists()) {
                $r = new Role();
                $r->name = self::freeName(Role::class, $name);
                $r->key = $key;
                $r->department_id = $deptKey ? (string) Department::idOf($deptKey) : null;
                $r->save();
                $created['roles'][] = $r->name;
            }
        }
        Role::flushKeys();

        return $created;
    }

    /**
     * Every standard key and which row has it.
     *
     * @return list<array{kind: string, key: string, name: string, id: ?int, row_name: ?string, problem: ?string}>
     */
    public static function report(): array
    {
        $out = [];
        foreach (['departments' => [Department::class, self::DEPARTMENTS], 'roles' => [Role::class, self::ROLES]] as $kind => [$model, $catalogue]) {
            $byKey = $model::whereNotNull('key')->get(['id', 'name', 'key'])->keyBy('key');
            foreach ($catalogue as $key => $entry) {
                $row = $byKey->get($key);
                $out[] = ['kind' => Str::singular($kind), 'key' => $key, 'name' => $entry[0], 'id' => $row?->id, 'row_name' => $row?->name,
                    'problem' => $row ? null : 'not at this install (php artisan roles:keys --standard adds it)'];
            }
        }

        return $out;
    }

    /** The standard key for a new row's name, when no other row has that key yet. */
    public static function freeKeyForName(Role|Department $model): ?string
    {
        $catalogue = $model instanceof Role ? self::ROLES : self::DEPARTMENTS;
        if (! Schema::hasColumn($model->getTable(), 'key')) {
            return null;
        }
        $name = self::normalise($model->name);
        foreach ($catalogue as $key => $entry) {
            $names = array_map([self::class, 'normalise'], array_merge([$entry[0]], $entry[1]));
            if (in_array($name, $names, true)) {
                return $model::query()->where('key', $key)->exists() ? null : $key;
            }
        }

        return null;
    }

    /** "Manager" taken by an unrelated row? Use "Manager (standard)". */
    private static function freeName(string $model, string $name): string
    {
        return $model::whereRaw('LOWER(name) = ?', [Str::lower($name)])->exists() ? $name . ' (standard)' : $name;
    }
}
