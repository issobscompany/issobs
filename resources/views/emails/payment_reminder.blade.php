@php
    $cell = 'padding:8px;border-bottom:1px solid #e5e7eb;';
    $num = $cell . 'text-align:right;white-space:nowrap;';
@endphp
<!doctype html>
<html>
<body style="margin:0;padding:16px;background:#ffffff;font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:1.5;color:#1f2937;">
    <p>Dear {{ $entry['client']->name ?: 'Sir/Madam' }},</p>
    <p>{{ $opening }}</p>
    <table style="width:100%;max-width:640px;border-collapse:collapse;">
        <tr style="background:#f3f4f6;"><th style="{{ $cell }}text-align:left;">Invoice</th><th style="{{ $cell }}text-align:left;">For</th><th style="{{ $cell }}text-align:left;">Due</th><th style="{{ $num }}">Owed (GHS)</th></tr>
        @foreach($entry['invoices'] as $i)
        <tr><td style="{{ $cell }}">{{ invoice_no($i->id) }}</td><td style="{{ $cell }}">{{ \Carbon\Carbon::parse($i->invoice_month)->format('F Y') }}</td><td style="{{ $cell }}">{{ $i->due->format('d M Y') }}</td><td style="{{ $num }}">{{ number_format($i->owed, 2) }}</td></tr>
        @endforeach
        @if($entry['invoices']->count() > 1)
        <tr><td style="{{ $cell }}font-weight:bold;" colspan="3">Total</td><td style="{{ $num }}font-weight:bold;">{{ number_format($entry['total'], 2) }}</td></tr>
        @endif
    </table>
    @if(company('momo_number'))
    <p>You can pay by MoMo to <strong>{{ company('momo_number') }}</strong>{{ company('momo_name') ? ' (' . company('momo_name') . ')' : '' }}, or in the usual way. Please quote the invoice number.</p>
    @endif
    <p>If you have already paid, thank you. Please reply with the proof and we will update your account.</p>
    <p>{{ company('legal_name') ?: config('app.name') }}@if(company('phone'))<br>{{ company('phone') }}@endif</p>
</body>
</html>
