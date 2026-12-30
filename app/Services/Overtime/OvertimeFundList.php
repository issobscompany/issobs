<?php

namespace App\Services\Overtime;

use App\Models\Field;
use App\Models\Overtime;
use App\Models\OvertimeFund;
use App\Models\OvertimePayout;
use App\Models\User;
use App\Support\Access\Access;
use App\Support\Approvals\RecordApproval;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The entries that fill up an overtime fund, like the pay list of a salary payment (PayList):
 *
 *   Add       overtime entries paid in cash go on the fund's list: picked on the fund's page, or
 *             chosen on the entry itself (daily page, "Pay from fund"). Entries may add up to
 *             more than the fund holds; the page says how much to top up.
 *   Approve   whatever approval is waiting, with the user's own approval rights.
 *   Pay       approves what still needs it, takes the money out of the fund (one pay-out per
 *             office) and marks the guards paid. Never more than the fund has left.
 *   Remove    off the list: still owed, and free to go on another fund.
 *   Undo      a payment recorded by mistake: the money is back in the fund, the entry on the list.
 *
 * A paid entry stays on the list, so a fund always shows everyone it paid.
 */
class OvertimeFundList
{
    public const STATUSES = [
        'review' => 'Waiting: branch review',
        'approval' => 'Waiting: Finance / H.O',
        'approved' => 'Approved',
        'officer' => 'Taken out, not handed over',
        'paid' => 'Paid',
    ];

    public function __construct(private OvertimePayouts $payouts)
    {
    }

    public static function statusOf(Overtime $o): string
    {
        return match (true) {
            $o->disbursed_at !== null => 'paid',
            $o->payout_id !== null => 'officer',
            $o->isFullyApproved() => 'approved',
            $o->currentStage() === 3 => 'approval',
            default => 'review',
        };
    }

    /** Everything on the list: to do first, then paid. */
    public function entries(OvertimeFund $fund): Collection
    {
        return $fund->entries()->with(['otEmployee', 'client', 'field', 'absentEmployee', 'payout'])
            ->orderByRaw('CASE WHEN disbursed_at IS NULL THEN 0 ELSE 1 END')->orderBy('entry_date')->orderBy('shift')->orderBy('id')->get();
    }

    /** Cash overtime not on any fund or pay-out yet that this fund could pay, oldest first. */
    public function candidates(OvertimeFund $fund): Collection
    {
        return $this->free($fund)->with(['otEmployee', 'client', 'field', 'absentEmployee'])->orderBy('entry_date')->orderBy('shift')->orderBy('id')->get();
    }

    private function free(OvertimeFund $fund): Builder
    {
        return Overtime::query()->whereNull('fund_id')->whereNull('payout_id')->whereNull('disbursed_at')
            ->where(fn ($q) => $q->where('pay_by', '!=', 'salary')->orWhereNull('pay_by'))
            ->where('status_1', 'approved')
            ->where(fn ($q) => $q->whereNull('status_2')->orWhere('status_2', '!=', 'rejected'))
            ->where(fn ($q) => $q->whereNull('status_3')->orWhere('status_3', '!=', 'rejected'))
            ->when($fund->field_id, fn ($q) => $q->whereIn('field_id', Field::managedIds((int) $fund->field_id)));
    }

    /** Puts entries on a fund's list: whoever enters overtime for that office, and whoever funds it. */
    public static function canList(User $user, ?int $fieldId): bool
    {
        return $user->canDo('banking.create') || Access::for($user)->coversField('overtime.create', $fieldId);
    }

    /** The open fund an entry of this office may be put on, or stop. */
    public static function fundFor(int $fundId, int $fieldId): OvertimeFund
    {
        $fund = OvertimeFund::find($fundId);
        if (! $fund || ! $fund->isOpen()) {
            throw ValidationException::withMessages(['fund_id' => 'That overtime fund is closed. Choose another, or leave it for later.']);
        }
        if (! $fund->covers($fieldId)) {
            throw ValidationException::withMessages(['fund_id' => $fund->label() . ' does not cover the office of this entry.']);
        }

        return $fund;
    }

    /** @param  array<int>  $ids */
    public function add(OvertimeFund $fund, array $ids, User $user): int
    {
        return DB::transaction(function () use ($fund, $ids, $user) {
            $fund = $this->open($fund);
            $entries = $this->free($fund)->whereIn('id', $ids)->lockForUpdate()->get()
                ->filter(fn (Overtime $o) => self::canList($user, (int) $o->field_id));
            if ($entries->isEmpty()) {
                $this->stop('None of the ticked entries can go on this fund: they are on another one, paid, or not of its office.');
            }
            $this->set($entries->pluck('id')->all(), $fund->id);

            return $entries->count();
        });
    }

    /** @param  array<int>  $ids */
    public function remove(OvertimeFund $fund, array $ids, User $user): int
    {
        return DB::transaction(function () use ($fund, $ids, $user) {
            $fund = $this->open($fund);
            $entries = $fund->entries()->whereIn('id', $ids)->whereNull('payout_id')->whereNull('disbursed_at')->lockForUpdate()->get()
                ->filter(fn (Overtime $o) => self::canList($user, (int) $o->field_id));
            if ($entries->isEmpty()) {
                $this->stop('None of the ticked entries can be removed: they are paid, or not of your office.');
            }
            $this->set($entries->pluck('id')->all(), null);

            return $entries->count();
        });
    }

    /**
     * Give the approvals waiting on these entries, as far as this user's rights go.
     *
     * @param  array<int>  $ids
     */
    public function approve(OvertimeFund $fund, array $ids, User $user): int
    {
        $this->open($fund);
        $n = 0;
        foreach ($fund->entries()->whereIn('id', $ids)->get() as $o) {
            $n += $this->approveOne($o, $user) ? 1 : 0;
        }
        if (! $n) {
            $this->stop('None of the ticked entries are waiting for your approval.');
        }

        return $n;
    }

    /**
     * Approve what still needs it, and pay: the money leaves the fund and the guards are marked
     * paid. All or nothing.
     *
     * @param  array<int>  $ids
     * @return array{n: int, amount: float, approved: int, payouts: int}
     */
    public function pay(OvertimeFund $fund, array $ids, User $user, ?string $date = null): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));

        return DB::transaction(function () use ($fund, $ids, $user, $date) {
            $fund = $this->open($fund);
            $entries = $fund->entries()->with('otEmployee')->whereIn('id', $ids)->whereNull('disbursed_at')->lockForUpdate()->get();
            if (! $ids || $entries->count() !== count($ids)) {
                $this->stop($ids ? 'Some of the ticked entries are already paid or no longer on this fund. Refresh and try again.' : 'Tick the entries to pay.');
            }
            $new = $entries->whereNull('payout_id');
            $over = round((float) $new->sum('amount') - $fund->left(), 2);
            if ($over > 0.004) {
                $this->stop('The ticked entries need GH₵ ' . number_format((float) $new->sum('amount'), 2) . ' but the fund has GH₵ ' . number_format($fund->left(), 2)
                    . ' left. Untick some, or top up the fund with GH₵ ' . number_format($over, 2) . '.');
            }

            $approved = 0;
            foreach ($new as $o) {
                if ($o->isFullyApproved()) {
                    continue;
                }
                $this->approveOne($o, $user);
                if (! $o->fresh()->isFullyApproved()) {
                    $this->stop('Entry #' . $o->id . ' (' . ($o->otEmployee?->name ?? 'guard') . ') still needs an approval you cannot give. Nothing was paid.');
                }
                $approved++;
            }

            $date = $date ?: now()->toDateString();
            $made = 0;
            foreach ($new->groupBy('field_id') as $fieldId => $rows) {
                $payout = $this->payouts->create([
                    'field_id' => (int) $fieldId,
                    'period_from' => $rows->min('entry_date')->toDateString(),
                    'period_to' => $rows->max('entry_date')->toDateString(),
                    'method' => 'cash',
                    'fund_id' => $fund->id,
                    'payment_date' => $date,
                    'overtime_ids' => $rows->pluck('id')->all(),
                ]);
                $this->payouts->disburse($payout, $rows->pluck('id')->all(), $date);
                $made++;
            }
            // Taken out of the fund earlier (a pay-out raised on its own page): now handed over.
            foreach ($entries->whereNotNull('payout_id')->groupBy('payout_id') as $payoutId => $rows) {
                $this->payouts->disburse(OvertimePayout::findOrFail($payoutId), $rows->pluck('id')->all(), $date);
            }

            return ['n' => $entries->count(), 'amount' => round((float) $entries->sum('amount'), 2), 'approved' => $approved, 'payouts' => $made];
        });
    }

    /**
     * @param  array<int>  $ids  paid entries; their money goes back into the fund
     */
    public function undo(OvertimeFund $fund, array $ids, string $reason): float
    {
        if (mb_strlen(trim($reason)) < 5) {
            throw ValidationException::withMessages(['reason' => 'Say why the payment is undone (at least 5 characters).']);
        }

        return DB::transaction(function () use ($fund, $ids, $reason) {
            $fund = $this->open($fund);
            $entries = $fund->entries()->whereIn('id', $ids)->whereNotNull('disbursed_at')->whereNotNull('payout_id')->lockForUpdate()->get();
            if ($entries->isEmpty() || $entries->count() !== count(array_unique($ids))) {
                $this->stop('Tick only entries this fund has paid.');
            }

            return round($entries->groupBy('payout_id')->map(fn ($rows, $payoutId) => $this->payouts->undoPaid(
                OvertimePayout::findOrFail($payoutId), $rows->pluck('id')->all(), (int) $fund->bank_id, $reason))->sum(), 2);
        });
    }

    private function approveOne(Overtime $o, User $user): bool
    {
        $any = false;
        while (($stage = $o->currentStage()) && $o->canActOnStage($user, $stage) && RecordApproval::staged($o, $stage, $user)) {
            $any = true;
            $o = $o->fresh();
        }

        return $any;
    }

    private function set(array $ids, ?int $fundId): void
    {
        Overtime::withoutEvents(fn () => Overtime::whereIn('id', $ids)->update(['fund_id' => $fundId]));
    }

    private function open(OvertimeFund $fund): OvertimeFund
    {
        $fund = OvertimeFund::whereKey($fund->id)->lockForUpdate()->firstOrFail();
        if (! $fund->isOpen()) {
            $this->stop($fund->label() . ' is closed.');
        }

        return $fund;
    }

    private function stop(string $why): never
    {
        throw ValidationException::withMessages(['ids' => $why]);
    }
}
