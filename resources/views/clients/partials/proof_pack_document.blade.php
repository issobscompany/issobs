{{--
    Invoice + attendance + balance as a plain document (inline styles only): the page, the
    email body and the PDF all show exactly this. Written for the client: nothing internal here.
--}}
@php
    $p = $pack;
    $c = $p['client'];
    $inv = $p['invoice'];
    $cell = 'padding:6px;border-bottom:1px solid #e5e7eb;vertical-align:top;';
    $num = $cell . 'text-align:right;white-space:nowrap;';
    $h = 'font-size:14px;font-weight:bold;margin:20px 0 6px;';
    $guards = fn ($n) => $n . ' ' . \Illuminate\Support\Str::plural('guard', $n);
@endphp
<div style="font-family:'DejaVu Sans',Arial,Helvetica,sans-serif;font-size:12px;line-height:1.45;color:#1f2937;">
    <table style="width:100%;border-collapse:collapse;margin-bottom:14px;">
        <tr>
            <td style="vertical-align:top;">
                <div style="font-size:19px;font-weight:bold;">Invoice {{ $inv->displayNumber() }} and attendance</div>
                <div style="font-size:13px;">{{ $p['month']->format('F Y') }}</div>
                <div style="margin-top:8px;font-weight:bold;">{{ $c->business_name ?: $c->name }}{{ $c->branch ? ', ' . $c->branch : '' }}</div>
            </td>
            <td style="vertical-align:top;text-align:right;color:#374151;">
                <div style="font-weight:bold;">{{ company('legal_name') ?: config('app.name') }}</div>
                @if(company('phone'))<div>{{ company('phone') }}</div>@endif
                @if(company('tin'))<div>TIN {{ company('tin') }}</div>@endif
                <div>Prepared {{ now()->format('d M Y') }}</div>
            </td>
        </tr>
    </table>

    <table style="width:100%;border-collapse:collapse;background:#f3f4f6;">
        <tr>
            <td style="padding:10px;">To pay on this invoice<div style="font-size:18px;font-weight:bold;">GHS {{ number_format($p['owed'], 2) }}</div></td>
            <td style="padding:10px;">Due<div style="font-size:18px;font-weight:bold;">{{ $p['due']?->format('d M Y') ?? 'On receipt' }}</div></td>
            @if($p['required'] > 0 && $p['guards']->isNotEmpty())
            <td style="padding:10px;">Guard shifts covered<div style="font-size:18px;font-weight:bold;">{{ number_format($p['covered']) }} of {{ number_format($p['required']) }}</div></td>
            @endif
        </tr>
    </table>

    <div style="{{ $h }}">What we are billing</div>
    <table style="width:100%;border-collapse:collapse;">
        <tr style="background:#f3f4f6;"><th style="{{ $cell }}text-align:left;">Service</th><th style="{{ $num }}">Quantity</th><th style="{{ $num }}">Rate</th><th style="{{ $num }}">Amount</th></tr>
        @forelse($p['lines'] as $line)
        <tr>
            <td style="{{ $cell }}">{{ $line->service_name }}@if($line->description)<div style="color:#6b7280;">{{ $line->description }}</div>@endif</td>
            <td style="{{ $num }}">{{ rtrim(rtrim(number_format((float) $line->quantity, 2), '0'), '.') }}</td>
            <td style="{{ $num }}">{{ number_format((float) $line->unit_price, 2) }}</td>
            <td style="{{ $num }}">{{ number_format((float) $line->amount, 2) }}</td>
        </tr>
        @empty
        <tr><td style="{{ $cell }}" colspan="4">See invoice {{ $inv->displayNumber() }}.</td></tr>
        @endforelse
        <tr><td style="{{ $cell }}font-weight:bold;" colspan="3">Invoice total, with taxes</td><td style="{{ $num }}font-weight:bold;">GHS {{ number_format((float) $inv->total, 2) }}</td></tr>
        @if((float) $inv->total - $p['owed'] > 0.004)
        <tr><td style="{{ $cell }}" colspan="3">Already paid or withheld</td><td style="{{ $num }}">{{ number_format((float) $inv->total - $p['owed'], 2) }}</td></tr>
        @endif
    </table>

    @if($p['guards']->isNotEmpty())
    <div style="{{ $h }}">Who worked at your site</div>
    @if($p['plan'])
        <div style="margin-bottom:6px;">Agreed cover: {{ $guards($p['plan']['day']) }} by day and {{ $guards($p['plan']['night']) }} by night.</div>
    @endif
    <table style="width:100%;border-collapse:collapse;">
        <tr style="background:#f3f4f6;"><th style="{{ $cell }}text-align:left;">Guard</th><th style="{{ $cell }}text-align:left;">No.</th><th style="{{ $num }}">Day shifts</th><th style="{{ $num }}">Night shifts</th><th style="{{ $num }}">Total</th></tr>
        @foreach($p['guards'] as $g)
        <tr>
            <td style="{{ $cell }}">{{ $g['name'] }}</td><td style="{{ $cell }}white-space:nowrap;">{{ $g['no'] }}</td>
            <td style="{{ $num }}">{{ $g['day'] ?: '' }}</td><td style="{{ $num }}">{{ $g['night'] ?: '' }}</td><td style="{{ $num }}font-weight:bold;">{{ $g['worked'] }}</td>
        </tr>
        @endforeach
        <tr><td style="{{ $cell }}font-weight:bold;" colspan="2">All guards</td><td style="{{ $num }}font-weight:bold;">{{ $p['guards']->sum('day') }}</td><td style="{{ $num }}font-weight:bold;">{{ $p['guards']->sum('night') }}</td><td style="{{ $num }}font-weight:bold;">{{ $p['guards']->sum('worked') }}</td></tr>
    </table>
    @if($p['gaps'])
        <div style="margin-top:8px;"><strong>Shifts not fully covered:</strong>
        {{ collect($p['gaps'])->map(fn ($x) => $x['date']->format('j M') . ' ' . $x['shift'] . ' (' . $x['missing'] . ' short)')->implode(', ') }}.</div>
    @endif
    @endif

    @if($p['other_owed']->isNotEmpty())
    <div style="{{ $h }}">Other invoices still open</div>
    <table style="width:100%;border-collapse:collapse;">
        <tr style="background:#f3f4f6;"><th style="{{ $cell }}text-align:left;">Invoice</th><th style="{{ $cell }}text-align:left;">Month</th><th style="{{ $cell }}text-align:left;">Due</th><th style="{{ $num }}">Owed</th></tr>
        @foreach($p['other_owed'] as $o)
        <tr><td style="{{ $cell }}">{{ invoice_no($o->id) }}</td><td style="{{ $cell }}">{{ $o->invoice_month?->format('M Y') }}</td><td style="{{ $cell }}">{{ $o->due->format('d M Y') }}</td><td style="{{ $num }}">{{ number_format($o->owed, 2) }}</td></tr>
        @endforeach
        @if($p['account']['credit'] > 0)
        <tr><td style="{{ $cell }}" colspan="3">Less your credit with us</td><td style="{{ $num }}">-{{ number_format($p['account']['credit'], 2) }}</td></tr>
        @endif
        <tr><td style="{{ $cell }}font-weight:bold;" colspan="3">Total on your account, this invoice included</td><td style="{{ $num }}font-weight:bold;">GHS {{ number_format($p['account']['net'], 2) }}</td></tr>
    </table>
    @endif

    <div style="{{ $h }}">How to pay</div>
    <div>
        @if(company('momo_number'))MoMo: <strong>{{ company('momo_number') }}</strong>@if(company('momo_name')) ({{ company('momo_name') }})@endif. @endif
        For bank transfer or cheque, use the details we have agreed with you. Quote invoice {{ invoice_no($inv->id) }}.
        @if(company('invoice_email') || company('phone'))Questions: {{ implode(' or ', array_filter([company('invoice_email'), company('phone')])) }}.@endif
    </div>
</div>
