<x-sales-dashboard>

    @section('side_nav')
        @include('partials.bank_side_nav')
    @endsection

    @section('css')
    <style>
        .op-num { font-variant-numeric: tabular-nums; text-align: right; white-space: nowrap; }
        .op-band { display: grid; grid-template-columns: repeat(4, 1fr); background: #fff; border: 1px solid #e5e7eb; border-radius: 10px; }
        .op-band > div { padding: .9rem 1.2rem; border-right: 1px solid #e5e7eb; }
        .op-band > div:last-child { border-right: 0; }
        .op-band .label { font-size: .8rem; color: #6b7280; }
        .op-band .value { font-size: 1.3rem; font-weight: 700; font-variant-numeric: tabular-nums; }
        @media (max-width: 767px) { .op-band { grid-template-columns: 1fr 1fr; } }
        .fl-chip { border: 1px solid #d0d5dd; border-radius: 999px; padding: .2rem .75rem; background: #fff; font-size: .85rem; cursor: pointer; }
        .fl-chip.active { background: #111827; color: #fff; border-color: #111827; }
        .fl-st { font-size: .72rem; font-weight: 600; border-radius: 999px; padding: .1rem .55rem; white-space: nowrap; }
        .fl-st.review, .fl-st.approval { background: #fef3c7; color: #92400e; }
        .fl-st.approved { background: #e0e7ff; color: #3730a3; }
        .fl-st.officer { background: #ffe4e6; color: #9f1239; }
        .fl-st.paid { background: #166534; color: #fff; }
        .fl-table td { font-size: .875rem; vertical-align: middle; }
        .fl-table tr.on td { background: #f5f7ff; }
        .fl-bar { position: sticky; bottom: 0; background: #fff; border-top: 1px solid #e5e7eb; padding: .75rem 1rem; z-index: 5; }
    </style>
    @endsection

    @section('content')
    @php
        $badge = ['open' => 'bg-label-warning', 'closed' => 'bg-label-success', 'cancelled' => 'bg-label-secondary'];
        $L = \App\Services\Overtime\OvertimeFundList::class;
        $groupOf = fn ($o) => match ($L::statusOf($o)) { 'review', 'approval' => 'waiting', default => $L::statusOf($o) };
        $groups = $entries->groupBy($groupOf);
        $open = $fund->isOpen();
        $canList = $open && ($canFund || $canEnter);
        $act = $open && ($canFund || $canEnter || $canApprove || $canUndo);
        $daily = url('overtime') . '?' . http_build_query(array_filter(['fund' => $fund->id, 'field_id' => $fund->field_id]));
    @endphp
    <div class="container-xxl flex-grow-1 container-p-y">
        <x-back-link :href="route('overtime.payouts')" label="Overtime pay-outs" />
        <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mt-1 mb-3">
            <div>
                <h3 class="text-primary mb-1">{{ $fund->label() }} <span class="badge {{ $badge[$fund->status] }} align-middle fs-6">{{ $fund->status }}</span></h3>
                <div class="text-muted small">
                    Cash given to <strong>{{ $fund->held_by }}</strong> on {{ $fund->released_on->format('d M Y') }} · held in
                    @if(\App\Support\Access\Reach::route('banks.show'))<a href="{{ route('banks.show', $fund->bank_id) }}">{{ $fund->bank?->name }}</a>@else{{ $fund->bank?->name }}@endif
                    · released by {{ $fund->user?->name }}
                    @if($fund->notes) · {{ $fund->notes }} @endif
                </div>
            </div>
            @if($canFund && $fund->isOpen())
            <div class="d-flex gap-2">
                <a href="{{ route('overtime.funds.create', ['fund' => $fund->id]) }}" class="btn {{ $toFill < 0 ? 'btn-primary' : 'btn-outline-primary' }} btn-sm">Top up{{ $toFill < 0 ? ' GH₵ ' . number_format(-$toFill, 2) : '' }}</a>
            </div>
            @endif
        </div>

        @include('flash-messages')
        @if($errors->any())<div class="alert alert-danger">@foreach($errors->all() as $e)<div>{{ $e }}</div>@endforeach</div>@endif
        @if(! $fund->isOpen())
            <div class="alert alert-secondary">Closed {{ $fund->closed_at?->format('d M Y H:i') }} by {{ $fund->closedBy?->name }}. GH₵ {{ number_format((float) $fund->handed_back, 2) }} handed back{!! $carriedTo ? ' and <a href="' . e(route('overtime.funds.show', $carriedTo)) . '">carried forward to fund #' . (int) $carriedTo . '</a>' : ' to ' . e($fund->bank?->name) !!}.@if($fund->close_note) {{ $fund->close_note }}@endif</div>
        @endif

        <div class="op-band mb-3">
            <div><div class="label">Released</div><div class="value">{{ number_format($fund->amount, 2) }}</div></div>
            <div><div class="label">Paid · {{ ($groups['paid'] ?? collect())->count() }}</div><div class="value text-success">{{ number_format($used, 2) }}</div></div>
            @if($open)
            <div><div class="label">On the list, to pay</div><div class="value">{{ number_format($listed, 2) }}</div></div>
            <div><div class="label">{{ $toFill < 0 ? 'Over the fund: top up' : ($toFill > 0 ? 'Still to fill' : 'Filled exactly') }}</div><div class="value {{ $toFill < 0 ? 'text-danger' : '' }}">{{ number_format(abs($toFill), 2) }}</div></div>
            @else
            <div><div class="label">Not used</div><div class="value">{{ number_format($left, 2) }}</div></div>
            <div><div class="label">Handed back</div><div class="value">{{ number_format((float) $fund->handed_back, 2) }}</div></div>
            @endif
        </div>

        <div class="card mb-3" id="flCard">
            <div class="card-header d-flex flex-wrap align-items-center gap-2 py-2">
                <h6 class="mb-0 me-2">Overtime on this fund</h6>
                @foreach(['all' => 'All', 'waiting' => 'To approve', 'approved' => 'Approved', 'officer' => 'Not handed over', 'paid' => 'Paid'] as $k => $t)
                    @continue($k === 'officer' && empty($groups['officer']))
                    <button type="button" class="fl-chip {{ $k === 'all' ? 'active' : '' }}" data-f="{{ $k }}">{{ $t }} {{ $k === 'all' ? $entries->count() : ($groups[$k] ?? collect())->count() }}</button>
                @endforeach
                <input type="search" class="form-control form-control-sm ms-auto" style="max-width:14rem" id="flSearch" placeholder="Search guard, client, office" aria-label="Search the list">
                @if($open && $canEnter)<a href="{{ $daily }}" class="btn btn-sm btn-outline-primary"><i class="bx bx-plus"></i> New overtime entry</a>@endif
            </div>
            <div class="table-responsive"><table class="table table-sm mb-0 fl-table">
                <thead><tr>@if($act)<th style="width:2rem"><input type="checkbox" class="form-check-input fl-all" autocomplete="off" aria-label="Tick all listed"></th>@endif
                    <th>Date</th><th>Shift</th><th>Guard</th><th>Office</th><th>Client</th><th>Covering</th><th class="op-num">Amount</th><th>Status</th></tr></thead>
                <tbody>
                @forelse($entries as $o)
                    @php $st = $L::statusOf($o); @endphp
                    <tr data-g="{{ $groupOf($o) }}">
                        @if($act)<td><input type="checkbox" class="form-check-input fl-pick" value="{{ $o->id }}" data-st="{{ $st }}" data-amount="{{ (float) $o->amount }}" autocomplete="off" aria-label="Tick {{ $o->otEmployee?->name }}"></td>@endif
                        <td class="text-nowrap"><a href="{{ route('overtime.open', $o->id) }}">{{ $o->entry_date->format('D d M') }}</a></td>
                        <td>{{ ucfirst($o->shift) }}</td>
                        <td>{{ $o->otEmployee?->name ?? '—' }}@if($o->phone_number)<div class="small text-muted">{{ $o->phone_number }}</div>@endif</td>
                        <td class="small">{{ $o->field?->name }}</td>
                        <td class="small">{{ $o->clientLabel() }}</td>
                        <td class="small">{{ $o->absentLabel() }} @if($o->checks)<i class="bx bx-error" style="color:#a16207" title="{{ implode(' ', (array) $o->checks) }}"></i>@endif</td>
                        <td class="op-num">{{ number_format($o->amount, 2) }}</td>
                        <td><span class="fl-st {{ $st }}">{{ $L::STATUSES[$st] }}</span>@if($o->disbursed_at)<div class="small text-muted">{{ $o->disbursed_at->format('d M Y') }} · <a href="{{ route('overtime.payouts.show', $o->payout_id) }}">pay-out #{{ $o->payout_id }}</a></div>@endif</td>
                    </tr>
                @empty
                    <tr><td colspan="9" class="text-muted text-center py-3">{{ $open ? 'No overtime on this fund yet. Add entries below until the fund is filled.' : 'No overtime was paid from this fund.' }}</td></tr>
                @endforelse
                </tbody>
            </table></div>
            @if($act && $entries->isNotEmpty())
            <form method="POST" action="{{ route('overtime.funds.act', $fund) }}" class="fl-bar d-flex flex-wrap align-items-center gap-2" id="flForm" data-left="{{ $left }}">
                @csrf
                {!! \App\Support\SubmissionGuard::field() !!}
                <input type="hidden" name="act"><input type="hidden" name="ids"><input type="hidden" name="reason">
                <span class="small"><strong id="flN">0</strong> ticked · GH₵ <strong id="flSum">0.00</strong> <span class="text-danger" id="flWarn"></span></span>
                <span class="ms-auto"></span>
                @if($canUndo)<button type="button" class="btn btn-sm btn-outline-danger" data-act="undo" data-for="paid" hidden>Undo payment</button>@endif
                @if($canList)<button type="button" class="btn btn-sm btn-outline-secondary" data-act="remove" data-for="review approval approved">Remove from fund</button>@endif
                @if($canApprove)<button type="button" class="btn btn-sm btn-outline-success" data-act="approve" data-for="review approval">Approve only</button>@endif
                @if($canFund)
                    <input type="date" name="paid_on" class="form-control form-control-sm" style="width: 10rem" value="{{ now()->toDateString() }}" min="{{ $fund->released_on->toDateString() }}" max="{{ now()->toDateString() }}" title="Date paid" aria-label="Date paid">
                    <button type="button" class="btn btn-sm btn-success" data-act="pay" data-for="review approval approved officer">Approve &amp; pay</button>
                @endif
            </form>
            @endif
        </div>

        @if($canList)
        <div class="card mb-3" id="addCard">
            <div class="card-header d-flex flex-wrap align-items-center gap-2 py-2">
                <h6 class="mb-0">Add overtime to this fund</h6>
                <span class="small text-muted">Cash overtime not on any fund yet, oldest first</span>
                @if($candidates->isNotEmpty() && $toFill > 0)<button type="button" class="btn btn-sm btn-outline-primary ms-auto" id="addFill">Tick enough to fill GH₵ {{ number_format($toFill, 2) }}</button>@endif
            </div>
            <div class="table-responsive" style="max-height: 24rem; overflow-y: auto;"><table class="table table-sm mb-0 fl-table">
                <thead><tr><th style="width:2rem"><input type="checkbox" class="form-check-input fl-all" autocomplete="off" aria-label="Tick all"></th>
                    <th>Date</th><th>Shift</th><th>Guard</th><th>Office</th><th>Client</th><th class="op-num">Amount</th><th>Status</th></tr></thead>
                <tbody>
                @forelse($candidates as $o)
                    @php $st = $L::statusOf($o); @endphp
                    <tr>
                        <td><input type="checkbox" class="form-check-input fl-pick" value="{{ $o->id }}" data-amount="{{ (float) $o->amount }}" autocomplete="off" aria-label="Tick {{ $o->otEmployee?->name }}"></td>
                        <td class="text-nowrap">{{ $o->entry_date->format('D d M') }}</td>
                        <td>{{ ucfirst($o->shift) }}</td>
                        <td>{{ $o->otEmployee?->name ?? '—' }}</td>
                        <td class="small">{{ $o->field?->name }}</td>
                        <td class="small">{{ $o->clientLabel() }}</td>
                        <td class="op-num">{{ number_format($o->amount, 2) }}</td>
                        <td><span class="fl-st {{ $st }}">{{ $L::STATUSES[$st] }}</span></td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="text-muted text-center py-3">No other cash overtime is waiting.@if($canEnter) <a href="{{ $daily }}">Enter overtime</a> and it goes on this fund.@endif</td></tr>
                @endforelse
                </tbody>
            </table></div>
            @if($candidates->isNotEmpty())
            <form method="POST" action="{{ route('overtime.funds.act', $fund) }}" class="fl-bar d-flex flex-wrap align-items-center gap-2" id="addForm" data-fill="{{ $toFill }}">
                @csrf
                {!! \App\Support\SubmissionGuard::field() !!}
                <input type="hidden" name="act" value="add"><input type="hidden" name="ids">
                <span class="small"><strong id="addN">0</strong> ticked · GH₵ <strong id="addSum">0.00</strong> · <span id="addAfter"></span></span>
                <button class="btn btn-sm btn-primary ms-auto" id="addBtn" data-loading disabled>Add to fund</button>
            </form>
            @endif
        </div>
        @endif

        @if($payouts->isNotEmpty())
        <div class="card mb-3">
            <div class="card-header py-2"><h6 class="mb-0">Pay-outs from this fund</h6></div>
            <div class="table-responsive"><table class="table table-sm mb-0">
                <thead><tr><th>#</th><th>Office</th><th>Period</th><th class="op-num">Total</th><th class="op-num">Returned</th><th class="op-num">Entries paid</th><th class="op-num">Still to hand out</th><th>Status</th><th></th></tr></thead>
                <tbody>
                @forelse($payouts as $p)
                    <tr>
                        <td>{{ $p->id }}</td>
                        <td>{{ $p->field?->name }}</td>
                        <td>{{ $p->period_from?->format('d M') }} – {{ $p->period_to?->format('d M Y') }}</td>
                        <td class="op-num">{{ number_format($p->total, 2) }}</td>
                        <td class="op-num">{{ (float) $p->returned > 0 ? number_format($p->returned, 2) : '' }}</td>
                        <td class="op-num">{{ $p->paid_count }} / {{ $p->entries_count }}</td>
                        <td class="op-num">{{ $p->status === 'open' && (float) $p->unpaid_amount > 0 ? number_format($p->unpaid_amount, 2) : '' }}</td>
                        <td><span class="badge {{ $badge[$p->status] ?? 'bg-label-secondary' }}">{{ $p->status }}</span></td>
                        <td class="text-end"><a href="{{ route('overtime.payouts.show', $p) }}" class="btn btn-sm btn-outline-primary py-0">Open</a></td>
                    </tr>
                @empty
                    <tr><td colspan="9" class="text-muted text-center py-3">Nothing paid from this fund yet.</td></tr>
                @endforelse
                </tbody>
            </table></div>
        </div>
        @endif

        <div class="card mb-3">
            <div class="card-header py-2"><h6 class="mb-0">Where the money came from</h6></div>
            <div class="table-responsive"><table class="table table-sm mb-0">
                <thead><tr><th>Date</th><th>From</th><th>By</th><th>Reference</th><th>Recorded by</th><th class="op-num">Amount</th></tr></thead>
                <tbody>
                @foreach($fund->lines as $l)
                    <tr>
                        <td class="text-nowrap">{{ $l->released_on->format('d M Y') }}</td>
                        <td>{{ $l->source?->name }}</td>
                        <td>{{ \App\Models\OvertimeFundLine::METHODS[$l->method] ?? $l->method }}@if($l->from_fund_id) · <a href="{{ route('overtime.funds.show', $l->from_fund_id) }}">fund #{{ $l->from_fund_id }}</a>@endif @if($l->account_transfer_id && \App\Support\Access\Reach::route('money.transfers.show')) · <a href="{{ route('money.transfers.show', $l->account_transfer_id) }}">transfer</a>@endif</td>
                        <td>{{ $l->reference }}</td>
                        <td>{{ $l->user?->name }}</td>
                        <td class="op-num">{{ number_format($l->amount, 2) }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
        </div>

        @if($canFund && $fund->isOpen())
        <div class="card mb-3 border-warning"><div class="card-body">
            <h6 class="mb-1">Close this fund</h6>
            <p class="small text-muted mb-2">Count the cash {{ $fund->held_by }} hands back: GH₵ {{ number_format($left, 2) }} should be left. Return it to {{ $fund->bank?->name }}, or carry it forward to the next day's fund. Everyone paid stays listed here.@if($listed > 0) <strong>GH₵ {{ number_format($listed, 2) }} on the list is not paid:</strong> it goes along when you carry forward; otherwise it is taken off this fund, still owed.@endif</p>
            <form method="POST" action="{{ route('overtime.funds.close', $fund) }}" class="row g-2 align-items-end" onsubmit="return confirm('Close this fund?');">
                @csrf
                {!! \App\Support\SubmissionGuard::field() !!}
                <div class="col-12">
                    <div class="form-check form-check-inline"><input class="form-check-input" type="radio" name="carry" id="carry0" value="0" @checked(! old('carry'))><label class="form-check-label" for="carry0">Return to {{ $fund->bank?->name }}</label></div>
                    @if($left > 0)
                    <div class="form-check form-check-inline"><input class="form-check-input" type="radio" name="carry" id="carry1" value="1" @checked(old('carry'))><label class="form-check-label" for="carry1">Carry forward to a new fund for</label></div>
                    <input type="date" name="carry_date" class="form-control form-control-sm d-inline-block" style="width: 10rem" aria-label="Date of the next fund"
                        value="{{ old('carry_date', ($fund->released_on->lt(today()) ? today() : today()->addDay())->toDateString()) }}" min="{{ $fund->released_on->toDateString() }}" max="{{ today()->addDay()->toDateString() }}">
                    @endif
                </div>
                <div class="col-md-3"><label class="form-label small mb-0" for="handed_back">Cash handed back (GH₵)</label><input type="number" step="0.01" min="0" name="handed_back" id="handed_back" class="form-control form-control-sm" value="{{ old('handed_back') }}" required></div>
                <div class="col-md-6"><label class="form-label small mb-0" for="close_note">Note (needed if the amount differs)</label><input name="close_note" id="close_note" class="form-control form-control-sm" maxlength="500" value="{{ old('close_note') }}"></div>
                <div class="col-md-3"><button class="btn btn-sm btn-warning w-100" data-loading>Close fund</button></div>
            </form>
        </div></div>
        @endif
    </div>
    @endsection

    @section('scripts')
    <script>
    (function () {
        var fmt = function (n) { return Number(n).toLocaleString('en-GH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); };
        var $ = function (id) { return document.getElementById(id); };
        var list = function (q, el) { return Array.prototype.slice.call(el.querySelectorAll(q)); };
        function picks(card, onChange) {
            var rows = list('.fl-pick', card), all = card.querySelector('.fl-all');
            var shown = function (c) { return !c.closest('tr').hidden; };
            var self = {
                rows: rows,
                on: function () { return rows.filter(function (c) { return c.checked; }); },
                sum: function () { return Math.round(self.on().reduce(function (t, c) { return t + parseFloat(c.dataset.amount); }, 0) * 100) / 100; },
                update: function () {
                    rows.forEach(function (c) { c.closest('tr').classList.toggle('on', c.checked); });
                    var v = rows.filter(shown), n = v.filter(function (c) { return c.checked; }).length;
                    if (all) { all.checked = n > 0 && n === v.length; all.indeterminate = n > 0 && n < v.length; }
                    onChange(self);
                },
            };
            if (all) all.addEventListener('change', function () { rows.filter(shown).forEach(function (c) { c.checked = all.checked; }); self.update(); });
            rows.forEach(function (c) { c.addEventListener('change', self.update); });
            return self;
        }

        // The fund's list
        var card = $('flCard'), form = $('flForm'), filter = 'all', search = $('flSearch');
        var mine = picks(card, function (p) {
            if (!form) return;
            var on = p.on(), kinds = {}, fresh = 0;
            on.forEach(function (c) { kinds[c.dataset.st] = 1; if (c.dataset.st !== 'officer' && c.dataset.st !== 'paid') fresh += parseFloat(c.dataset.amount); });
            var over = Math.round((fresh - parseFloat(form.dataset.left)) * 100) / 100;
            $('flN').textContent = on.length; $('flSum').textContent = fmt(p.sum());
            $('flWarn').textContent = over > 0 ? '· GH₵ ' + fmt(over) + ' more than the fund has left' : '';
            var paidOnly = on.length > 0 && Object.keys(kinds).join() === 'paid';
            list('[data-act]', form).forEach(function (b) {
                var fits = on.length > 0 && Object.keys(kinds).every(function (k) { return b.dataset.for.split(' ').indexOf(k) >= 0; });
                if (b.dataset.act === 'undo') b.hidden = !paidOnly; else b.hidden = paidOnly;
                b.disabled = !fits || (b.dataset.act === 'pay' && over > 0);
                if (b.dataset.act === 'pay') b.textContent = (kinds.review || kinds.approval ? 'Approve & pay' : 'Pay') + (on.length && !paidOnly ? ' ' + on.length + ' · GH₵ ' + fmt(p.sum()) : '');
            });
        });
        function show() {
            var q = search.value.trim().toLowerCase();
            list('tbody tr[data-g]', card).forEach(function (tr) {
                tr.hidden = (filter !== 'all' && tr.dataset.g !== filter) || (q && tr.textContent.toLowerCase().indexOf(q) < 0);
                var c = tr.querySelector('.fl-pick'); if (c && tr.hidden) c.checked = false;   // never act on a row not in view
            });
            mine.update();
        }
        list('.fl-chip', card).forEach(function (b) {
            b.addEventListener('click', function () { filter = b.dataset.f; list('.fl-chip', card).forEach(function (x) { x.classList.toggle('active', x === b); }); show(); });
        });
        search.addEventListener('input', show);
        if (form) form.addEventListener('click', function (e) {
            var b = e.target.closest('[data-act]');
            if (!b || form.dataset.sent) return;
            var on = mine.on(), n = on.length, what = n + (n === 1 ? ' entry' : ' entries') + ', GH₵ ' + fmt(mine.sum()), act = b.dataset.act;
            var review = on.filter(function (c) { return c.dataset.st === 'review'; }).length;
            if (act === 'undo') {
                var r = prompt('Undo the payment of ' + what + '? The money goes back into the fund.\nWhy?');
                if (r === null) return;
                if (r.trim().length < 5) { alert('Please give a reason (at least 5 characters).'); return; }
                form.elements.reason.value = r;
            } else if (!confirm({ pay: 'Pay ' + what + ' from this fund, and mark the guards as paid?', approve: 'Approve ' + what + '?', remove: 'Take ' + what + ' off this fund?' }[act]
                + (review && act !== 'remove' ? '\n\n' + review + ' had no branch review yet: this gives it too, if you may.' : ''))) return;
            form.elements.act.value = act;
            form.elements.ids.value = on.map(function (c) { return c.value; }).join(',');
            form.dataset.sent = '1';
            list('[data-act]', form).forEach(function (x) { x.disabled = true; });
            form.submit();
        });

        // Adding entries until the fund is filled
        var add = $('addForm');
        if (add) {
            var fill = parseFloat(add.dataset.fill);
            var more = picks($('addCard'), function (p) {
                var after = Math.round((fill - p.sum()) * 100) / 100;
                $('addN').textContent = p.on().length; $('addSum').textContent = fmt(p.sum());
                $('addAfter').textContent = after > 0 ? 'GH₵ ' + fmt(after) + ' still to fill after' : (after < 0 ? 'GH₵ ' + fmt(-after) + ' over: top up after adding' : (p.on().length ? 'fills the fund exactly' : 'the fund is full: top up to add more'));
                $('addAfter').className = after < 0 ? 'text-danger' : (after === 0 ? 'text-success fw-semibold' : '');
                if (add.dataset.submitting !== '1') $('addBtn').disabled = !p.on().length;
            });
            // Oldest first, skipping one that would go over.
            if ($('addFill')) $('addFill').addEventListener('click', function () {
                var t = 0;
                more.rows.forEach(function (c) { var a = parseFloat(c.dataset.amount); c.checked = t + a <= fill + 0.004; if (c.checked) t += a; });
                more.update();
            });
            add.addEventListener('submit', function () { add.elements.ids.value = more.on().map(function (c) { return c.value; }).join(','); });
            more.update();
        }
        window.addEventListener('pageshow', function () { if (form) delete form.dataset.sent; mine.update(); });
        mine.update();
    })();
    </script>
    @endsection
</x-sales-dashboard>
