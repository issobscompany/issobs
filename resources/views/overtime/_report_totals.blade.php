{{-- Overtime report: the headline figures, each split into cash and with salary ($byPay, OvertimeController@report). --}}
@php
    $avg = fn ($sum, $n) => $n ? $sum / $n : 0;
    $cards = [
        ['TOTAL OVERTIME', $total, $byPay['cash']['total'], $byPay['salary']['total'], true],
        ['ENTRIES', $count, $byPay['cash']['count'], $byPay['salary']['count'], false],
        ['AVG PER ENTRY', $avg($total, $count), $avg($byPay['cash']['total'], $byPay['cash']['count']), $avg($byPay['salary']['total'], $byPay['salary']['count']), true],
        ['PROJECTED NEXT ' . strtoupper($period), $projection, $byPay['cash']['projection'], $byPay['salary']['projection'], true],
    ];
@endphp
<div class="row g-3 mb-4">
    @foreach($cards as $i => [$label, $all, $cash, $salary, $money])
    @php($f = fn ($v) => $money ? 'GH₵ ' . number_format($v, 2) : number_format($v))
    <div class="col-lg-3 col-6"><div class="rep-kpi h-100"><small class="text-muted">{{ $label }}</small>
        <div class="value {{ $i === 3 ? 'text-primary' : '' }}">{{ $f($all) }}</div>
        <div class="d-flex justify-content-between small mt-1"><span class="text-muted">Cash</span><strong>{{ $f($cash) }}</strong></div>
        <div class="d-flex justify-content-between small"><span class="text-muted">With salary</span><strong>{{ $f($salary) }}</strong></div>
        @if($i === 3)<small class="text-muted">avg of last 4 {{ $period }} periods</small>@endif
        @if($i === 0 && $rejectedTotal > 0)<small class="text-muted">Includes GH₵ {{ number_format($rejectedTotal, 2) }} rejected, not in the lists below</small>@endif
    </div></div>
    @endforeach
</div>
