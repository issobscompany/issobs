<x-sales-dashboard>

    @section('side_nav')
        @include('partials.bank_side_nav')
    @endsection

    @section('css')
    <style>
        .sf-num { font-variant-numeric: tabular-nums; text-align: right; white-space: nowrap; }
        .sf-total { font-size: 1.5rem; font-weight: 700; }
        .sf-need { background: #f6f7fb; border-radius: .5rem; padding: .6rem .8rem; }
    </style>
    @endsection

    @section('content')
    @php
        $old = array_values((array) old('lines', [['bank_id' => '', 'method' => 'cheque', 'reference' => '', 'amount' => '']]));
        $cashSel = (string) ($fund ? $fund->bank_id : old('bank_id', $cashAccounts->count() === 1 ? $cashAccounts->first()->id : ''));
        // Topping up an over-filled fund: free cash first, the rest from a bank.
        $topCash = $topUp > 0 && ! old('_token') ? min($topUp, max(0, $cashAccounts->first()->available())) : 0;
        if ($topUp > $topCash && ! old('_token')) {
            $old[0]['amount'] = number_format($topUp - $topCash, 2, '.', '');
        }
        $fieldSel = (string) old('field_id', $fieldId ?: '');
        $cashJs = $cashAccounts->map(fn ($b) => ['id' => $b->id, 'name' => $b->name, 'balance' => round((float) $b->total, 2), 'released' => $b->releasedForOvertime(), 'free' => max(0, $b->available())])->values();
        $sourcesJs = $sources->map(fn ($b) => ['id' => $b->id, 'wallet' => $b->isWallet(), 'free' => $b->available()])->values();
    @endphp
    <div class="container-xxl flex-grow-1 container-p-y">
        @if($fund)<x-back-link :href="route('overtime.funds.show', $fund)" :label="$fund->label()" />@else<x-back-link :href="route('overtime.payouts')" label="Overtime pay-outs" />@endif
        <h3 class="text-primary mt-1 mb-1"><i class="bx bx-wallet me-1"></i> {{ $fund ? 'Add money to ' . $fund->label() : 'Fund overtime' }}</h3>
        <p class="text-muted small mb-3">Release the cash first; overtime is then paid out of it. The money stays on the cash account until a pay-out takes it, and nothing else can spend it meanwhile.</p>

        @include('flash-messages')
        @if($errors->any())<div class="alert alert-danger">@foreach($errors->all() as $e)<div>{{ $e }}</div>@endforeach</div>@endif

        @if($topUp > 0)<div class="alert alert-info py-2 small">The entries on this fund need GH₵ {{ number_format($topUp, 2) }} more than it has. That amount is filled in below.</div>@endif

        @if($cashAccounts->isEmpty())
            <div class="alert alert-warning">There is no cash account yet. Add one under <a href="{{ route('banks.index') }}">Accounts › Bank &amp; cash</a> (Cash on hand), then fund overtime from it.</div>
        @else
        @if($open->isNotEmpty())
            <div class="alert alert-info py-2 small">Already open:
                @foreach($open as $f)<a href="{{ route('overtime.funds.show', $f) }}">{{ $f->label() }}</a> ({{ $f->held_by }}, GH₵ {{ number_format($f->left_now, 2) }} left){{ $loop->last ? "." : "," }} @endforeach
                You can add money to one of these instead of starting another.</div>
        @endif

        <form method="POST" action="{{ route('overtime.funds.store') }}" id="ofForm" autocomplete="off">
            @csrf
            {!! \App\Support\SubmissionGuard::field() !!}
            @if($fund)<input type="hidden" name="fund_id" value="{{ $fund->id }}">@endif
            <div class="card mb-3"><div class="card-body">
                <div class="row g-3 align-items-end">
                    <div class="col-md-4">
                        <label class="form-label small mb-1" for="field_id">For the overtime of</label>
                        @if($fund)
                            <input class="form-control" value="{{ $fund->officeLabel() }}" disabled>
                        @else
                            <select name="field_id" id="field_id" class="form-select">
                                <option value="">All offices</option>
                                @foreach($fields as $f)<option value="{{ $f->id }}" @selected($fieldSel === (string) $f->id)>{{ $f->name }}</option>@endforeach
                            </select>
                        @endif
                    </div>
                    <div class="col-md-5">
                        <label class="form-label small mb-1" for="held_by">Cash given to (officer) @unless($fund)<span class="text-danger">*</span>@endunless</label>
                        <input name="held_by" id="held_by" class="form-control" maxlength="120" value="{{ $fund ? $fund->held_by : old('held_by') }}" placeholder="who pays the guards" @if($fund) disabled @else required @endif>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small mb-1" for="released_on">Date</label>
                        <input type="date" name="released_on" id="released_on" class="form-control" value="{{ old('released_on', now()->toDateString()) }}" max="{{ now()->toDateString() }}" required>
                    </div>
                </div>
                <div class="sf-need mt-3 small">
                    <strong>Cash overtime:</strong> approved and owed <strong>GH₵ <span id="nOwed">0.00</span></strong> · waiting for approval <strong>GH₵ <span id="nWait">0.00</span></strong> · already released, not used <strong>GH₵ <span id="nFund">0.00</span></strong>
                    <span id="nUseBox">· still to fund <strong>GH₵ <span id="nNeed">0.00</span></strong> <a href="#" class="btn btn-sm btn-primary py-0 ms-1" id="nUse">Use</a></span>
                </div>
            </div></div>

            <div class="card mb-3"><div class="card-body row g-3 align-items-end">
                <div class="col-sm-5">
                    <label class="form-label small mb-1" for="bank_id">Held in cash account</label>
                    <select @unless($fund) name="bank_id" @endunless id="bank_id" class="form-select" @if($fund) disabled @else required @endif>
                        @if($cashAccounts->count() !== 1)<option value="">Choose…</option>@endif
                        @foreach($cashAccounts as $a)<option value="{{ $a->id }}" @selected($cashSel === (string) $a->id)>{{ $a->label }}</option>@endforeach
                    </select>
                </div>
                <div class="col-sm-7 small text-muted" id="ofBal"></div>
                <div class="col-12"><hr class="my-1"></div>
                <div class="col-sm-5">
                    <label class="form-label small mb-1 fw-semibold" for="cash_amount">1 · Release cash already in it</label>
                    <div class="input-group input-group-sm"><span class="input-group-text">GH₵</span>
                        <input type="number" step="0.01" min="0" name="cash_amount" id="cash_amount" class="form-control sf-num" value="{{ old('cash_amount', $topCash > 0 ? number_format($topCash, 2, '.', '') : '') }}" placeholder="0.00"></div>
                    <div class="small text-danger" id="ofShort"></div>
                </div>
                <div class="col-sm-7 small text-muted">For money withdrawn from the bank earlier (Money › Transfers). Leave it empty if there is none.</div>
            </div></div>

            <div class="card mb-3">
                <div class="card-header py-2"><strong>2 · Withdraw from a bank <span class="fw-normal text-muted">(optional)</span></strong>
                    <span class="text-muted small">· one line per cheque or withdrawal; each is recorded as a transfer into the cash account</span></div>
                <div class="table-responsive">
                    <table class="table table-sm mb-0 align-middle">
                        <thead><tr><th style="width:36%">Bank</th><th>By</th><th>Cheque / ref no.</th><th class="sf-num" style="width:20%">Amount (GH₵)</th><th></th></tr></thead>
                        <tbody id="ofLines">
                        @foreach($old as $i => $l)
                            <tr class="of-line">
                                <td><select name="lines[{{ $i }}][bank_id]" class="form-select form-select-sm of-bank" aria-label="Bank">
                                        <option value="">Choose bank…</option>
                                        @foreach($sources as $b)<option value="{{ $b->id }}" @selected((string) ($l['bank_id'] ?? '') === (string) $b->id)>{{ $b->label }} · {{ number_format($b->total, 2) }}</option>@endforeach
                                    </select></td>
                                <td><select name="lines[{{ $i }}][method]" class="form-select form-select-sm of-how" aria-label="By">
                                        <option value="cheque" @selected(($l['method'] ?? '') === 'cheque')>Cheque</option>
                                        <option value="withdrawal" @selected(($l['method'] ?? '') === 'withdrawal')>Cash withdrawal</option>
                                    </select></td>
                                <td><input name="lines[{{ $i }}][reference]" class="form-control form-control-sm" maxlength="60" value="{{ $l['reference'] ?? '' }}" aria-label="Cheque or reference number"></td>
                                <td><input type="number" step="0.01" min="0" name="lines[{{ $i }}][amount]" class="form-control form-control-sm sf-num of-amt" value="{{ $l['amount'] ?? '' }}" aria-label="Amount"><div class="small text-warning of-low"></div></td>
                                <td class="text-end"><button type="button" class="btn btn-sm btn-link text-danger of-del" title="Remove">&times;</button></td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="card-body py-2 d-flex flex-wrap align-items-center gap-3">
                    <button type="button" class="btn btn-sm btn-outline-secondary" id="ofAdd"><i class="bx bx-plus"></i> Add line</button>
                    @unless($fund)<input name="notes" class="form-control form-control-sm" style="max-width:320px" maxlength="500" placeholder="Note (optional)" value="{{ old('notes') }}">@endunless
                    <div class="ms-auto text-end"><div class="small text-muted">{{ $fund ? 'Added to the fund' : 'Released for overtime' }}</div><div class="sf-total">GH₵ <span id="ofTotal">0.00</span></div></div>
                </div>
            </div>

            <button class="btn btn-primary" id="ofBtn" data-loading>{{ $fund ? 'Add to fund' : 'Release money' }}</button>
        </form>
        @endif
    </div>
    @endsection

    @section('scripts')
    <script>
    (function () {
        var form = document.getElementById('ofForm');
        if (!form) return;
        var cash = @json($cashJs), sources = @json($sourcesJs), needs = @json($needs), fixed = @json($fund ? (int) $fund->field_id : null);
        var body = document.getElementById('ofLines'), amount = document.getElementById('cash_amount'), office = document.getElementById('field_id'), box = document.getElementById('bank_id');
        var $ = function (id) { return document.getElementById(id); };
        var fmt = function (n) { return Number(n).toLocaleString('en-GH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); };
        var byId = function (list, id) { return list.find(function (x) { return String(x.id) === String(id); }); };
        var need = function () { return needs[fixed !== null ? fixed : (office.value || 0)] || { owed: 0, waiting: 0, funded: 0, need: 0 }; };
        function total() { var t = parseFloat(amount.value) || 0; body.querySelectorAll('.of-amt').forEach(function (i) { t += parseFloat(i.value) || 0; }); return t; }
        function show() {
            var n = need(), a = byId(cash, box.value), c = parseFloat(amount.value) || 0;
            $('nOwed').textContent = fmt(n.owed); $('nWait').textContent = fmt(n.waiting); $('nFund').textContent = fmt(n.funded); $('nNeed').textContent = fmt(n.need);
            $('nUseBox').style.display = n.need > 0 ? '' : 'none';
            $('ofBal').textContent = a ? a.name + ' holds GH₵ ' + fmt(a.balance) + (a.released > 0 ? ', of which GH₵ ' + fmt(a.released) + ' is already released for overtime' : '') + '. Free: GH₵ ' + fmt(a.free) + '.' : '';
            var over = a && c - a.free > 0.004;
            $('ofShort').textContent = over ? 'More than the GH₵ ' + fmt(a.free) + ' free. Withdraw the rest from a bank below.' : '';
            body.querySelectorAll('.of-line').forEach(function (tr) {
                var b = byId(sources, tr.querySelector('.of-bank').value), v = parseFloat(tr.querySelector('.of-amt').value) || 0, how = tr.querySelector('.of-how');
                how.querySelector('[value=cheque]').disabled = !!(b && b.wallet);
                if (b && b.wallet) how.value = 'withdrawal';
                tr.querySelector('.of-low').textContent = b && v - b.free > 0.004 ? 'More than the GH₵ ' + fmt(b.free) + ' it shows.' : '';
            });
            $('ofTotal').textContent = fmt(total());
            if (form.dataset.submitting !== '1') $('ofBtn').disabled = total() <= 0 || !a || over;
        }
        function renumber() { body.querySelectorAll('.of-line').forEach(function (tr, i) { tr.querySelectorAll('[name]').forEach(function (el) { el.name = el.name.replace(/lines\[\d+\]/, 'lines[' + i + ']'); }); }); }
        $('ofAdd').addEventListener('click', function () {
            var tr = body.querySelector('.of-line').cloneNode(true);
            tr.querySelectorAll('input').forEach(function (i) { i.value = ''; });
            tr.querySelectorAll('select').forEach(function (s) { s.selectedIndex = 0; });
            body.appendChild(tr); renumber(); show();
        });
        body.addEventListener('click', function (e) {
            if (!e.target.matches('.of-del')) return;
            var tr = e.target.closest('tr');
            if (body.querySelectorAll('.of-line').length > 1) tr.remove(); else { tr.querySelectorAll('input').forEach(function (i) { i.value = ''; }); tr.querySelector('.of-bank').value = ''; }
            renumber(); show();
        });
        // "Use": what is free in the cash account first, the rest on the first bank line.
        $('nUse').addEventListener('click', function (e) {
            e.preventDefault();
            var n = need().need, a = byId(cash, box.value), from = Math.min(n, a ? a.free : 0), rest = Math.round((n - from) * 100) / 100;
            amount.value = from > 0 ? from.toFixed(2) : '';
            body.querySelector('.of-amt').value = rest > 0 ? rest.toFixed(2) : '';
            show();
        });
        form.addEventListener('input', show);
        form.addEventListener('change', show);
        form.addEventListener('submit', function (e) { if (!confirm('Release GH₵ ' + fmt(total()) + ' for overtime' + ($('held_by').value ? ' to ' + $('held_by').value : '') + '?')) e.preventDefault(); });
        show();
    })();
    </script>
    @endsection
</x-sales-dashboard>
