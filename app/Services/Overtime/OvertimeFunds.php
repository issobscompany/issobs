<?php

namespace App\Services\Overtime;

use App\Models\Bank;
use App\Models\Field;
use App\Models\Overtime;
use App\Models\OvertimeFund;
use App\Models\OvertimeFundLine;
use App\Services\Banking\AccountBook;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Overtime is funded first, then paid: the same idea as Fund salaries (App\Support\SalaryFunding).
 *
 *   bank  --cheque / withdrawal-->  cash account  --release()-->  overtime fund  --pay-outs-->  guards
 *
 *  release()   sets cash aside for overtime and names the officer it is given to. It can use
 *              cash already in the account, withdraw more from banks (each a real transfer under
 *              Money > Transfers), or both. With a fund_id it adds to that fund.
 *  A cash pay-out (OvertimePayouts::create) takes its total from ONE open fund, and only then
 *              does the money leave the cash account: one expense and one payment, as before.
 *  close()     what was not used is handed back. It never left the account, so nothing is
 *              posted: it is simply free again for the account's other expenses. Or it is carried
 *              forward into a new fund for the next day, with the entries still to be paid.
 *
 * Until it is used or released, nothing else can spend a fund's cash (AccountBook::post()).
 */
class OvertimeFunds
{
    public function __construct(private AccountBook $book)
    {
    }

    /** Cash accounts a fund can be held in. */
    public static function cashAccounts(): Collection
    {
        return Bank::operating()->cashOnly()->orderBy('name')->get();
    }

    /** Accounts cash can be withdrawn from: the banks, and a MoMo wallet (cashed out). */
    public static function sources(): Collection
    {
        return Bank::operating()->where(fn ($q) => $q->where('kind', '!=', 'cash')->orWhereNull('kind'))->orderBy('name')->get();
    }

    /**
     * @param  array{fund_id?:?int, bank_id?:?int, field_id?:?int, held_by?:?string, released_on?:?string, notes?:?string,
     *               cash_amount?:float|string|null, lines?:array<int, array{bank_id:int, method:string, reference?:?string, amount:float|string}>}  $input
     */
    public function release(array $input): OvertimeFund
    {
        $lines = array_values(array_filter((array) ($input['lines'] ?? []), fn ($l) => ! empty($l['bank_id']) || (float) ($l['amount'] ?? 0) > 0));
        $cash = round((float) ($input['cash_amount'] ?? 0), 2);
        if ($cash <= 0 && ! $lines) {
            throw ValidationException::withMessages(['cash_amount' => 'Enter how much of the cash in hand to release, or add a bank to withdraw from (or both).']);
        }
        foreach ($lines as $i => $l) {
            if (empty($l['bank_id'])) {
                throw ValidationException::withMessages(["lines.$i.bank_id" => 'Choose the bank the cash is withdrawn from.']);
            }
            if ((float) ($l['amount'] ?? 0) <= 0) {
                throw ValidationException::withMessages(["lines.$i.amount" => 'Enter the amount withdrawn.']);
            }
        }
        $date = Carbon::parse($input['released_on'] ?? now())->startOfDay();
        if ($date->gt(now())) {
            throw ValidationException::withMessages(['released_on' => 'The date cannot be in the future.']);
        }

        return DB::transaction(function () use ($input, $lines, $cash, $date) {
            $fund = null;
            if (! empty($input['fund_id'])) {
                $fund = OvertimeFund::whereKey((int) $input['fund_id'])->lockForUpdate()->firstOrFail();
                $this->mustBeOpen($fund, 'fund_id');
            }
            $bank = Bank::whereKey($fund ? $fund->bank_id : (int) ($input['bank_id'] ?? 0))->lockForUpdate()->first();
            if (! $bank || ! $bank->isCash() || $bank->is_active === false) {
                throw ValidationException::withMessages(['bank_id' => 'Choose the cash account the overtime money is held in.']);
            }
            if ($cash - $bank->available() > 0.004) {
                throw ValidationException::withMessages(['cash_amount' => $bank->name . ' has GH₵ ' . number_format(max(0, $bank->available()), 2) . ' free'
                    . ($bank->releasedForOvertime() > 0 ? ' (GH₵ ' . number_format($bank->releasedForOvertime(), 2) . ' more is already released for overtime)' : '')
                    . '. Release less, or withdraw the rest from a bank.']);
            }

            if (! $fund) {
                $heldBy = mb_substr(trim((string) ($input['held_by'] ?? '')), 0, 120);
                if ($heldBy === '') {
                    throw ValidationException::withMessages(['held_by' => 'Who is given the cash?']);
                }
                $fund = OvertimeFund::create([
                    'field_id' => ! empty($input['field_id']) ? Field::findOrFail((int) $input['field_id'])->id : null,
                    'bank_id' => $bank->id,
                    'held_by' => $heldBy,
                    'amount' => 0,
                    'released_on' => $date,
                    'notes' => ($n = trim((string) ($input['notes'] ?? ''))) === '' ? null : mb_substr($n, 0, 500),
                    'user_id' => Auth::id(),
                ]);
            }

            $rows = [];
            if ($cash > 0) {
                $rows[] = ['source_bank_id' => $bank->id, 'method' => 'cash', 'amount' => $cash];
            }
            if ($lines) {
                // Bank -> cash account: recorded as a transfer, like any other funding of the cash box.
                $made = $this->book->transfer([
                    'to_bank_id' => $bank->id,
                    'transfer_date' => $date->toDateString(),
                    'notes' => 'For overtime · ' . $fund->label(),
                    'lines' => array_map(fn ($l) => ['from_bank_id' => (int) $l['bank_id'], 'method' => (string) ($l['method'] ?? ''),
                        'reference' => $l['reference'] ?? null, 'amount' => $l['amount']], $lines),
                ])->keyBy('leg_out');
                foreach ($lines as $i => $l) {
                    $rows[] = ['source_bank_id' => (int) $l['bank_id'], 'method' => $l['method'], 'amount' => round((float) $l['amount'], 2),
                        'reference' => mb_substr(trim((string) ($l['reference'] ?? '')), 0, 60) ?: null, 'account_transfer_id' => $made->get($i)?->id];
                }
            }
            foreach ($rows as $r) {
                $fund->lines()->create($r + ['released_on' => $date, 'user_id' => Auth::id()]);
            }
            $fund->amount = round((float) $fund->amount + array_sum(array_column($rows, 'amount')), 2);
            $fund->save();

            return $fund;
        });
    }

    /**
     * The officer hands back what was not used. A difference is kept with its explanation.
     * With $carryTo (a date, up to tomorrow) the cash goes into a new fund like this one, and so
     * do the entries not paid; otherwise those entries are off the list, still owed.
     */
    public function close(OvertimeFund $fund, ?float $handedBack, ?string $note, ?string $carryTo = null): OvertimeFund
    {
        return DB::transaction(function () use ($fund, $handedBack, $note, $carryTo) {
            $fund = OvertimeFund::whereKey($fund->id)->lockForUpdate()->firstOrFail();
            $this->mustBeOpen($fund, 'handed_back');
            $left = $fund->left();
            $handedBack = round($handedBack ?? 0, 2);
            $note = trim((string) $note);
            if (abs($handedBack - $left) > 0.004 && mb_strlen($note) < 5) {
                throw ValidationException::withMessages(['close_note' => 'GH₵ ' . number_format($left, 2) . ' should be left but GH₵ ' . number_format($handedBack, 2)
                    . ' was counted. Explain the difference (at least 5 characters).']);
            }
            $fund->status = 'closed';
            $fund->closed_at = now();
            $fund->closed_by = Auth::id();
            $fund->handed_back = $handedBack;
            $fund->close_note = $note === '' ? null : mb_substr($note, 0, 500);
            $fund->save();

            $next = $carryTo ? $this->carry($fund, min($left, $handedBack), Carbon::parse($carryTo)->startOfDay()) : null;
            Overtime::withoutEvents(fn () => $fund->entries()->whereNull('payout_id')->whereNull('disbursed_at')->update(['fund_id' => $next?->id]));

            return $fund;
        });
    }

    /** The next day's fund: same office, account and officer, starting with the money left in this one. */
    private function carry(OvertimeFund $from, float $amount, Carbon $date): OvertimeFund
    {
        if ($amount <= 0.004) {
            throw ValidationException::withMessages(['carry' => 'Nothing is left to carry forward. Close the fund, and fund overtime again when needed.']);
        }
        if ($date->gt(now()->addDay()) || $date->lt($from->released_on)) {
            throw ValidationException::withMessages(['carry_date' => 'Carry the money forward to today or tomorrow.']);
        }
        $next = OvertimeFund::create(['field_id' => $from->field_id, 'bank_id' => $from->bank_id, 'held_by' => $from->held_by, 'amount' => $amount,
            'released_on' => $date, 'notes' => 'Carried forward from fund #' . $from->id, 'user_id' => Auth::id()]);
        $next->lines()->create(['source_bank_id' => $from->bank_id, 'from_fund_id' => $from->id, 'method' => 'carry', 'reference' => 'Fund #' . $from->id,
            'amount' => $amount, 'released_on' => $date, 'user_id' => Auth::id()]);

        return $next;
    }

    /** Open funds that can pay an office's overtime, oldest first, with "left" worked out. */
    public function forOffice(?int $fieldId): Collection
    {
        return OvertimeFund::open()->with(['field', 'bank'])->orderBy('released_on')->orderBy('id')->get()
            ->filter(fn (OvertimeFund $f) => $fieldId === null || $f->covers($fieldId))
            ->each(fn (OvertimeFund $f) => $f->setAttribute('left_now', $f->left())->setAttribute('listed_now', $f->listed()))->values();
    }

    /**
     * How much to release: per office (0 = every office), cash overtime approved and owed, still
     * waiting for approval, and already covered by its open funds.
     *
     * @return array<int, array{owed: float, waiting: float, funded: float, need: float}>
     */
    public function needs(): array
    {
        $byOffice = fn ($q) => $q->where(fn ($w) => $w->where('pay_by', '!=', 'salary')->orWhereNull('pay_by'))
            ->groupBy('field_id')->selectRaw('field_id, SUM(amount) AS n')->pluck('n', 'field_id');
        $owed = $byOffice(Overtime::owed());
        $waiting = $byOffice(Overtime::where('status_1', 'approved')->whereNull('status_3')
            ->where(fn ($q) => $q->whereNull('status_2')->orWhere('status_2', '!=', 'rejected')));
        $funds = $this->forOffice(null);

        $out = [];
        foreach (Field::pluck('id')->push(0) as $id) {
            $id = (int) $id;
            $offices = $id ? Field::managedIds($id) : null;
            $sum = fn (Collection $c) => round((float) ($offices === null ? $c->sum() : $c->only($offices)->sum()), 2);
            $funded = round((float) $funds->filter(fn ($f) => ! $id || (int) $f->field_id === $id)->sum('left_now'), 2);
            $out[$id] = ['owed' => $sum($owed), 'waiting' => $sum($waiting), 'funded' => $funded,
                'need' => max(0, round($sum($owed) + $sum($waiting) - $funded, 2))];
        }

        return $out;
    }

    private function mustBeOpen(OvertimeFund $fund, string $field): void
    {
        if (! $fund->isOpen()) {
            throw ValidationException::withMessages([$field => $fund->label() . ' is closed.']);
        }
    }
}
