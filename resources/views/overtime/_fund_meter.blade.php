{{-- How full an overtime fund is: paid, listed to be paid, still to fill (or over). $f: OvertimeFund with left_now and listed_now. --}}
@php
    $amt = max(0.01, (float) $f->amount);
    $paid = (float) $f->amount - $f->left_now;
    $fill = round($f->left_now - $f->listed_now, 2);
@endphp
<div class="progress" style="height:7px; min-width: 7rem" role="img" aria-label="{{ number_format($paid, 2) }} paid, {{ number_format($f->listed_now, 2) }} listed of {{ number_format($f->amount, 2) }}">
    <div class="progress-bar bg-success" style="width: {{ min(100, $paid / $amt * 100) }}%"></div>
    <div class="progress-bar" style="background:#818cf8; width: {{ max(0, min(100 - min(100, $paid / $amt * 100), $f->listed_now / $amt * 100)) }}%"></div>
</div>
<div class="small {{ $fill < 0 ? 'text-danger' : 'text-muted' }}">
    @if($fill > 0){{ number_format($fill, 2) }} still to fill @elseif($fill < 0){{ number_format(-$fill, 2) }} over: top up @else Filled exactly @endif
</div>
