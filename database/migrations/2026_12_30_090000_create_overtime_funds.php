<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Overtime is funded first, then paid out of the fund (App\Services\Overtime\OvertimeFunds).
 *
 *  overtime_funds       cash released for overtime: held in one cash account, for one office
 *                       (with its sub-offices) or every office, given to a named officer.
 *  overtime_fund_lines  where each amount came from: cash already in the account, or a bank it
 *                       was withdrawn from (with the transfer that recorded it).
 *  overtime_payouts     fund_id: the fund a cash pay-out draws on.
 *
 * What a fund has used is worked out from its pay-outs, never stored. Pay-outs made before this
 * keep fund_id empty and the rules they were made under. Safe to re-run.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('overtime_funds')) {
            Schema::create('overtime_funds', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('field_id')->nullable()->index();   // null = every office
                $table->unsignedBigInteger('bank_id')->index();                // the cash account it is held in
                $table->string('held_by', 120);                                // officer given the cash
                $table->decimal('amount', 15, 2)->default(0);                  // sum of its lines
                $table->date('released_on');
                $table->string('status', 10)->default('open')->index();        // open | closed
                $table->string('notes', 500)->nullable();
                $table->unsignedBigInteger('user_id')->nullable();
                $table->timestamp('closed_at')->nullable();
                $table->unsignedBigInteger('closed_by')->nullable();
                $table->decimal('handed_back', 15, 2)->nullable();             // cash counted back at closing
                $table->string('close_note', 500)->nullable();
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('overtime_fund_lines')) {
            Schema::create('overtime_fund_lines', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('overtime_fund_id')->index();
                $table->unsignedBigInteger('source_bank_id');                  // the cash account itself, or a bank
                $table->unsignedBigInteger('account_transfer_id')->nullable(); // the withdrawal, when from a bank
                $table->string('method', 12);                                  // cash | cheque | withdrawal
                $table->string('reference', 60)->nullable();
                $table->decimal('amount', 15, 2);
                $table->date('released_on');
                $table->unsignedBigInteger('user_id')->nullable();
                $table->timestamps();
            });
        }
        if (! Schema::hasColumn('overtime_payouts', 'fund_id')) {
            Schema::table('overtime_payouts', function (Blueprint $table) {
                $table->unsignedBigInteger('fund_id')->nullable()->after('bank_id')->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('overtime_payouts', 'fund_id')) {
            Schema::table('overtime_payouts', function (Blueprint $table) {
                $table->dropIndex(['fund_id']);
                $table->dropColumn('fund_id');
            });
        }
        Schema::dropIfExists('overtime_fund_lines');
        Schema::dropIfExists('overtime_funds');
    }
};
