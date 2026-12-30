<?php

namespace App\Support\Approvals;

use App\Models\Client;
use App\Models\employee;
use App\Models\EmployeeMovement;
use App\Models\Receipt;
use App\Models\Role;
use App\Models\User;
use App\Models\VehicleMaintenance;
use App\Services\Fleet\MaintenanceExpenses;
use App\Services\Receipts\BankPosting;
use App\Support\Access\Access;
use App\Support\EmployeeMovements;
use Illuminate\Support\Facades\DB;

/**
 * What approving ONE record changes, per type. Used by the pending pages and by the bulk
 * approval on /approvals (BulkApproval), so a record ends up the same wherever it is approved.
 *
 * The caller checks who may approve. Each method returns false when somebody already did.
 */
final class RecordApproval
{
    /** Expenses, overtime, fuel, maintenance: the stage that is waiting (2 branch, 3 head office). */
    public static function staged($record, int $stage, User $user): bool
    {
        return DB::transaction(function () use ($record, $stage, $user) {
            $record = $record->newQuery()->whereKey($record->getKey())->lockForUpdate()->first();
            if (! $record || $record->currentStage() !== $stage || ! $record->canActOnStage($user, $stage)) {
                return false;
            }
            $record->update(["user_{$stage}" => $user->id, "status_{$stage}" => 'approved', "date_{$stage}" => now()]);
            if ($record instanceof VehicleMaintenance) {
                app(MaintenanceExpenses::class)->sync($record);   // an approved job becomes one approved expense
            }

            return true;
        });
    }

    public static function receiptBranch(Receipt $receipt, User $user): bool
    {
        return DB::transaction(function () use ($receipt, $user) {
            $receipt = Receipt::whereKey($receipt->id)->lockForUpdate()->firstOrFail();
            if ($receipt->bran_status === 'approved') {
                return false;
            }
            $receipt->bran_status = 'approved';
            $receipt->user_id1 = $user->id;
            $receipt->bran_date = now();
            $receipt->coll_status = 'approved';
            // Next stop head office — unless head office has already approved it
            // (its money is then already on the bank accounts and stays there).
            if ($receipt->ho_status !== 'approved') {
                $receipt->ho_status = 'pending';
            }
            $receipt->save();

            return true;
        });
    }

    /**
     * Head-office approval is what puts the receipt's cheque / transfer / MoMo on the bank
     * accounts and releases its cash and MoMo to Bank Deposit.
     */
    public static function receiptHeadOffice(Receipt $receipt, User $user): bool
    {
        return DB::transaction(function () use ($receipt, $user) {
            $receipt = Receipt::whereKey($receipt->id)->lockForUpdate()->firstOrFail();
            if ($receipt->ho_status === 'approved') {
                return false;
            }
            $receipt->ho_status = 'approved';
            $receipt->user_id2 = $user->id;
            $receipt->ho_date = now();
            $receipt->save();
            app(BankPosting::class)->sync($receipt);

            return true;
        });
    }

    public static function clientBranch(Client $client, User $user): bool
    {
        return DB::transaction(function () use ($client, $user) {
            $client = Client::whereKey($client->id)->lockForUpdate()->firstOrFail();
            if ($client->bran_status === 'approved') {
                return false;
            }
            // Who it goes to next: a head-office approver for clients (the invoice officer first).
            $next = once(fn () => Access::holders('clients.approve_ho')->sortBy(fn ($u) => $u->roleIs(Role::INVOICE_OFFICER) ? 0 : 1)->first()?->id);
            $client->bran_status = 'approved';
            $client->user_id1 = $user->id;
            $client->bran_date = now();
            $client->coll_status = 'approved';
            $client->ho_status = 'pending';
            $client->user_id2 = $next ?? $client->user_id2;
            $client->save();

            return true;
        });
    }

    public static function clientHeadOffice(Client $client, User $user): bool
    {
        return DB::transaction(function () use ($client, $user) {
            $client = Client::whereKey($client->id)->lockForUpdate()->firstOrFail();
            if ($client->ho_status === 'approved') {
                return false;
            }
            $client->ho_status = 'approved';
            $client->user_id2 = $user->id;
            $client->ho_date = now();
            if (in_array($client->status, ['pending', 're-instate'], true)) {   // a termination stays terminated
                $client->status = 'active';
            }
            $client->save();

            return true;
        });
    }

    public static function employeeBranch(employee $employee, User $user): bool
    {
        return DB::transaction(function () use ($employee, $user) {
            $employee = employee::whereKey($employee->id)->lockForUpdate()->firstOrFail();
            if ($employee->bran_status === 'approved') {
                return false;
            }
            $employee->bran_status = 'approved';
            $employee->user_id1 = $user->id;
            $employee->bran_date = now();
            $employee->assit_status = 'approved';
            $employee->ho_status = 'pending';
            $employee->user_id2 = once(fn () => EmployeeMovements::defaultApprover()) ?? $employee->user_id2;
            $employee->save();

            return true;
        });
    }

    /** @param  EmployeeMovement|null  $movement  set to the HR movement this approved, if any */
    public static function employeeHeadOffice(employee $employee, User $user, ?EmployeeMovement &$movement = null): bool
    {
        return DB::transaction(function () use ($employee, $user, &$movement) {
            $employee = employee::whereKey($employee->id)->lockForUpdate()->firstOrFail();
            if ($employee->ho_status === 'approved') {
                return false;
            }
            $employee->ho_status = 'approved';
            $employee->user_id2 = $user->id;
            $employee->ho_date = now();

            // HR movements: approve what was waiting. A re-instatement is a re-instatement,
            // never a new recruit (nrrit used to log both).
            $type = match (true) {
                $employee->status === 'Re-Instate' => EmployeeMovements::REINSTATEMENT,
                $employee->status === 'Terminated' => EmployeeMovements::TERMINATION,
                // An edit of someone already employed also comes back as Pending: that is
                // approving the edit, not a new recruit (no second hire).
                in_array($employee->status, ['Pending', null, ''], true)
                    && ! EmployeeMovement::where('employee_id', $employee->id)->where('type', 'hire')->where('status', 'approved')->exists()
                    => EmployeeMovements::HIRE,
                default => null,
            };
            if (in_array($employee->status, ['Pending', 'Re-Instate', null, ''], true)) {
                $employee->status = 'Active';
            }
            $employee->save();
            $movement = $type ? EmployeeMovements::approve($employee, $type) : null;

            return true;
        });
    }
}
