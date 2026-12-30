<?php

namespace App\Http\Controllers;

use App\Models\Field;
use App\Models\OvertimeFund;
use App\Services\Overtime\OvertimeFundList;
use App\Services\Overtime\OvertimeFunds;
use App\Support\Access\Access;
use App\Support\SubmissionGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * Overtime > Fund overtime: release cash for overtime before paying it, fill the fund with
 * entries, approve and pay them there (act(), OvertimeFundList), and close it when the officer
 * hands back the rest, or carry that forward to the next day. See OvertimeFunds.
 */
class OvertimeFundController extends Controller
{
    public function __construct(private OvertimeFunds $funds, private OvertimeFundList $list)
    {
        $this->middleware('auth');
    }

    /** ?fund=ID adds money to that open fund; otherwise a new one, ?field=ID for an office. */
    public function create(Request $request)
    {
        $this->allow();
        $fund = $request->integer('fund') ? OvertimeFund::with(['field', 'bank'])->findOrFail($request->integer('fund')) : null;
        if ($fund && ! $fund->isOpen()) {
            return redirect()->route('overtime.funds.show', $fund)->with('error', 'This fund is closed. Start a new one.');
        }

        return view('overtime.fund_create', [
            'fund' => $fund,
            'topUp' => $fund ? max(0, -$fund->toFill()) : 0,
            'fieldId' => $fund ? (int) $fund->field_id : ($request->integer('field') ?: null),
            'fields' => Field::orderBy('name')->get(),
            'cashAccounts' => $fund ? collect([$fund->bank]) : OvertimeFunds::cashAccounts(),
            'sources' => OvertimeFunds::sources(),
            'needs' => $this->funds->needs(),
            'open' => $fund ? collect() : $this->funds->forOffice(null),
        ]);
    }

    public function store(Request $request, SubmissionGuard $guard)
    {
        $this->allow();
        $data = $request->validate([
            'fund_id' => ['nullable', 'integer', 'exists:overtime_funds,id'],
            'bank_id' => ['required_without:fund_id', 'nullable', 'integer', 'exists:banks,id'],
            'field_id' => ['nullable', 'integer', 'exists:fields,id'],
            'held_by' => ['required_without:fund_id', 'nullable', 'string', 'max:120'],
            'released_on' => ['required', 'date', 'before_or_equal:today'],
            'notes' => ['nullable', 'string', 'max:500'],
            'cash_amount' => ['nullable', 'numeric', 'min:0'],
            'lines' => ['nullable', 'array'],
            'lines.*.bank_id' => ['nullable', 'integer', 'exists:banks,id'],
            'lines.*.method' => ['nullable', Rule::in(['cheque', 'withdrawal'])],
            'lines.*.reference' => ['nullable', 'string', 'max:60'],
            'lines.*.amount' => ['nullable', 'numeric', 'min:0'],
        ], ['bank_id.required_without' => 'Choose the cash account the overtime money is held in.', 'held_by.required_without' => 'Who is given the cash?']);

        return $guard->once($request, 'overtime_fund', function () use ($data) {
            $adding = ! empty($data['fund_id']);
            $before = $adding ? (float) OvertimeFund::findOrFail($data['fund_id'])->amount : 0.0;
            $fund = $this->funds->release($data);

            return redirect()->route('overtime.funds.show', $fund)->with('success', 'GH₵ ' . number_format((float) $fund->amount - $before, 2)
                . ($adding ? ' added to ' : ' released: ') . $fund->label() . ' has GH₵ ' . number_format($fund->left(), 2) . ' to pay overtime with.');
        });
    }

    public function show(OvertimeFund $fund)
    {
        $user = Auth::user();
        abort_unless($fund->visibleTo($user), 403);
        $fund->load(['field', 'bank', 'user', 'closedBy', 'lines.source', 'lines.user']);
        $payouts = $fund->payouts()->with(['field'])
            ->withCount(['entries', 'entries as paid_count' => fn ($q) => $q->whereNotNull('disbursed_at')])
            ->withSum(['entries as unpaid_amount' => fn ($q) => $q->whereNull('disbursed_at')], 'amount')
            ->orderByDesc('id')->get();

        $entries = $this->list->entries($fund);
        $open = $fund->isOpen();

        return view('overtime.fund_show', [
            'fund' => $fund, 'payouts' => $payouts, 'left' => $fund->left(), 'used' => $fund->used(), 'listed' => $fund->listed(), 'toFill' => $fund->toFill(),
            'entries' => $entries,
            'candidates' => $open ? $this->list->candidates($fund)->filter(fn ($o) => OvertimeFundList::canList($user, (int) $o->field_id))->values() : collect(),
            'canFund' => $user->canDo('banking.create'),
            'canApprove' => $entries->contains(fn ($o) => ($s = $o->currentStage()) && $o->canActOnStage($user, $s)),
            'canUndo' => $user->canDo('banking.reverse'),
            'canEnter' => Access::for($user)->allows('overtime.create'),
            'carriedTo' => \App\Models\OvertimeFundLine::where('from_fund_id', $fund->id)->value('overtime_fund_id'),
        ]);
    }

    /** The ticked entries of the fund's list: add, remove, approve, pay, undo. */
    public function act(Request $request, OvertimeFund $fund, SubmissionGuard $guard)
    {
        $user = Auth::user();
        abort_unless($fund->visibleTo($user), 403);
        $data = $request->validate([
            'act' => ['required', Rule::in(['add', 'remove', 'approve', 'pay', 'undo'])],
            // One comma list: hundreds of ticked rows would pass PHP's max_input_vars.
            'ids' => ['required', 'string', 'regex:/^[0-9,]+$/'],
            'paid_on' => ['nullable', 'date', 'before_or_equal:today'],
            'reason' => ['nullable', 'string', 'max:300'],
        ], ['ids.required' => 'Tick the entries first.']);
        abort_if($data['act'] === 'pay' && ! $user->canDo('banking.create'), 403, 'Only Finance pays out of a fund.');
        abort_if($data['act'] === 'undo' && ! $user->canDo('banking.reverse'), 403, 'Only a Finance Manager can undo a payment.');
        $ids = array_values(array_unique(array_map('intval', array_filter(explode(',', $data['ids'])))));

        return $guard->once($request, 'overtime_fund_' . $data['act'], function () use ($data, $fund, $ids, $user) {
            $some = fn (int $n) => $n . ' ' . ($n === 1 ? 'entry' : 'entries');
            $done = match ($data['act']) {
                'add' => $some($this->list->add($fund, $ids, $user)) . ' added to the fund.',
                'remove' => $some($this->list->remove($fund, $ids, $user)) . ' taken off the fund. Still owed: they can go on another one.',
                'approve' => $some($this->list->approve($fund, $ids, $user)) . ' approved.',
                'pay' => (function () use ($fund, $ids, $user, $data, $some) {
                    $r = $this->list->pay($fund, $ids, $user, $data['paid_on'] ?? null);

                    return $some($r['n']) . ' paid: GH₵ ' . number_format($r['amount'], 2) . '.' . ($r['approved'] ? ' ' . $r['approved'] . ' approved with it.' : '')
                        . ' GH₵ ' . number_format($fund->left(), 2) . ' left in the fund.';
                })(),
                'undo' => 'Payment undone: GH₵ ' . number_format($this->list->undo($fund, $ids, (string) ($data['reason'] ?? '')), 2) . ' is back in the fund.',
            };
            $back = redirect()->route('overtime.funds.show', $fund)->with('success', $done);
            $fill = $fund->toFill();

            return $data['act'] === 'add' && $fill < -0.004
                ? $back->with('warning', 'The entries now need GH₵ ' . number_format(-$fill, 2) . ' more than the fund has. Top it up, or take some off.') : $back;
        });
    }

    public function close(Request $request, OvertimeFund $fund, SubmissionGuard $guard)
    {
        $this->allow();
        $data = $request->validate(['handed_back' => ['required', 'numeric', 'min:0'], 'close_note' => ['nullable', 'string', 'max:500'],
            'carry' => ['nullable', 'boolean'], 'carry_date' => ['required_if:carry,1', 'nullable', 'date']],
            ['handed_back.required' => 'Count the cash handed back and enter it (0 if none).']);

        return $guard->once($request, 'overtime_fund_close', function () use ($fund, $data) {
            $left = $fund->left();
            $fund = $this->funds->close($fund, (float) $data['handed_back'], $data['close_note'] ?? null, ! empty($data['carry']) ? $data['carry_date'] : null);
            $off = round((float) $fund->handed_back - $left, 2);
            $next = ! empty($data['carry']) ? OvertimeFund::whereHas('lines', fn ($q) => $q->where('from_fund_id', $fund->id))->latest('id')->first() : null;
            $back = redirect()->route('overtime.funds.show', $next ?? $fund)->with('success', $fund->label() . ' closed. ' . ($next
                ? 'GH₵ ' . number_format((float) $next->amount, 2) . ' carried forward to fund #' . $next->id . ' (' . $next->released_on->format('d M Y') . '), with the entries still to be paid.'
                : 'GH₵ ' . number_format($left, 2) . ' is back in ' . $fund->bank->name . '.'));

            return abs($off) < 0.005 ? $back : $back->with('warning', 'The cash handed back is GH₵ ' . number_format(abs($off), 2) . ($off < 0 ? ' short.' : ' over.')
                . ' ' . $fund->bank->name . ' still shows the full amount: once explained, post an adjustment on that account.');
        });
    }

    /** Releasing money is paying out of an account, as for Fund salaries and pay-outs. */
    private function allow(): void
    {
        abort_unless(Auth::user()?->canDo('banking.create'), 403);
    }
}
