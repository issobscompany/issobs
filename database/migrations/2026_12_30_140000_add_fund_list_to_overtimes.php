<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Overtime entries fill up a fund (App\Services\Overtime\OvertimeFundList), like the pay list of
 * a salary payment.
 *
 *  overtimes.fund_id                  the fund whose list the entry is on; kept once it is paid,
 *                                     so the fund shows everyone it paid.
 *  overtime_fund_lines.from_fund_id   money carried forward from that fund.
 *
 * Entries already paid from a fund are put on its list. Safe to re-run.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('overtimes', 'fund_id')) {
            $this->withZeroDatesAllowed(fn () => Schema::table('overtimes', function (Blueprint $table) {
                $table->unsignedBigInteger('fund_id')->nullable()->after('payout_id')->index();
            }));
        }
        if (! Schema::hasColumn('overtime_fund_lines', 'from_fund_id')) {
            Schema::table('overtime_fund_lines', function (Blueprint $table) {
                $table->unsignedBigInteger('from_fund_id')->nullable()->after('account_transfer_id');
            });
        }
        foreach (DB::table('overtime_payouts')->whereNotNull('fund_id')->where('status', '!=', 'cancelled')->pluck('fund_id', 'id') as $payout => $fund) {
            $this->withZeroDatesAllowed(fn () => DB::table('overtimes')->where('payout_id', $payout)->whereNull('fund_id')->update(['fund_id' => $fund]));
        }
    }

    public function down(): void
    {
        $this->withZeroDatesAllowed(fn () => Schema::table('overtimes', function (Blueprint $table) {
            $table->dropIndex(['fund_id']);
            $table->dropColumn('fund_id');
        }));
        Schema::table('overtime_fund_lines', fn (Blueprint $table) => $table->dropColumn('from_fund_id'));
    }

    /** Old overtime rows can hold zero dates, which strict MySQL refuses while altering the table. */
    private function withZeroDatesAllowed(callable $change): void
    {
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $change();

            return;
        }
        $mode = DB::selectOne('SELECT @@SESSION.sql_mode AS mode')->mode;
        DB::statement('SET SESSION sql_mode = ?', [implode(',', array_diff(explode(',', $mode), ['NO_ZERO_DATE', 'NO_ZERO_IN_DATE']))]);
        try {
            $change();
        } finally {
            DB::statement('SET SESSION sql_mode = ?', [$mode]);
        }
    }
};
