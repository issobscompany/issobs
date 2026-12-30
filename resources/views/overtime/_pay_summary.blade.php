{{-- Overtime report: guards paid in cash, or with the salary (OvertimePay::paySummary). $kind: cash | salary; $sum. --}}
@php
    $m = fn ($v) => number_format((float) $v, 2);
    $t = $sum['totals'];
    $cash = $kind === 'cash';
    $title = $cash ? 'Overtime Paid in Cash' : 'Overtime Paid With Salary';
    $cols = $cash
        ? ['waiting' => 'Waiting for approval', 'approved' => 'Approved, owed', 'out' => 'Taken out, not handed over', 'paid' => 'Paid in cash']
        : ['waiting' => 'Waiting for approval', 'approved' => 'Approved, not on a salary yet', 'out' => 'On salary, not paid yet', 'paid' => 'Paid with salary'];
@endphp
<div class="card rep-card mb-4" id="ot-pay-{{ $kind }}">
    <div class="card-header d-flex flex-wrap align-items-center gap-2">
        <span>{{ $title }} <span class="fw-normal text-muted small">· worked {{ $from->format('d M Y') }} &ndash; {{ $to->format('d M Y') }}{{ $cash ? ' · MoMo included' : '' }}</span></span>
        @if($sum['guards']->isNotEmpty())
        <input type="search" id="ot-pay-{{ $kind }}-search" class="form-control form-control-sm ms-auto" style="max-width: 14rem" placeholder="Search guard or office" aria-label="Search guard or office">
        <button type="button" class="btn btn-success btn-sm" id="ot-pay-{{ $kind }}-export"><i class="bx bx-spreadsheet me-1"></i> Export Excel</button>
        @endif
    </div>
    <div class="card-body pb-2">
        <div class="row g-3">
            <div class="col-lg col-6"><small class="text-muted">{{ $cash ? 'All cash' : 'All with salary' }}</small><div class="fs-5 fw-bold">GH&#x20B5; {{ $m($t['total']) }}</div><small class="text-muted">{{ $sum['guards']->count() }} {{ \Illuminate\Support\Str::plural('guard', $sum['guards']->count()) }} · {{ $t['entries'] }} {{ $t['entries'] === 1 ? 'entry' : 'entries' }}</small></div>
            @foreach($cols as $k => $label)
            <div class="col-lg col-6"><small class="text-muted">{{ $label }}</small><div class="fs-5 fw-bold {{ $k === 'paid' ? 'text-success' : '' }}">GH&#x20B5; {{ $m($t[$k]) }}</div><small class="text-muted">{{ $t[$k . '_guards'] }} {{ \Illuminate\Support\Str::plural('guard', $t[$k . '_guards']) }}</small></div>
            @endforeach
        </div>
    </div>
    <div class="table-responsive" style="max-height: 28rem; overflow-y: auto">
        <table class="table table-sm mb-0" id="ot-pay-{{ $kind }}-table">
            <thead><tr><th>Guard</th><th>Office</th><th class="text-end">Entries</th>@foreach($cols as $label)<th class="text-end">{{ $label }}</th>@endforeach<th class="text-end">Total</th><th>{{ $cash ? 'Paid by' : 'Salary month' }}</th></tr></thead>
            <tbody>
            @forelse($sum['guards'] as $g)
                <tr><td>{{ $g['name'] }}</td><td>{{ $g['office'] }}</td><td class="text-end">{{ $g['entries'] }}</td>
                    @foreach($cols as $k => $label)<td class="text-end {{ $k === 'paid' && $g[$k] > 0 ? 'text-success' : '' }}">{{ $g[$k] > 0 ? $m($g[$k]) : '' }}</td>@endforeach
                    <td class="text-end fw-semibold">{{ $m($g['total']) }}</td><td>{{ $g['how'] }}</td></tr>
            @empty
                <tr><td colspan="9" class="text-muted text-center py-3">{{ $cash ? 'No overtime to be paid in cash in this period.' : 'No overtime to be paid with salary in this period.' }}</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>
@if($sum['guards']->isNotEmpty())
<script>
(function () {
    var table = document.getElementById('ot-pay-{{ $kind }}-table'), rows = Array.prototype.slice.call(table.querySelectorAll('tbody tr'));
    document.getElementById('ot-pay-{{ $kind }}-search').addEventListener('input', function () {
        var q = this.value.trim().toLowerCase();
        rows.forEach(function (r) { r.hidden = q && (r.cells[0].textContent + ' ' + r.cells[1].textContent).toLowerCase().indexOf(q) < 0; });
    });
    document.getElementById('ot-pay-{{ $kind }}-export').addEventListener('click', function () {
        var copy = table.cloneNode(true);
        copy.querySelectorAll('tr[hidden]').forEach(function (r) { r.remove(); });   // what the search shows
        var file = new Blob(['\ufeff', '<html><head><meta charset="utf-8"></head><body><h3>{{ $title }}, {{ $from->format('d M Y') }} to {{ $to->format('d M Y') }}</h3>' + copy.outerHTML + '</body></html>'], { type: 'application/vnd.ms-excel' });
        var a = document.createElement('a');
        a.href = URL.createObjectURL(file); a.download = 'overtime-{{ $cash ? 'cash' : 'with-salary' }}-{{ $from->format('Y-m-d') }}-{{ $to->format('Y-m-d') }}.xls'; a.click();
        URL.revokeObjectURL(a.href);
    });
})();
</script>
@endif
