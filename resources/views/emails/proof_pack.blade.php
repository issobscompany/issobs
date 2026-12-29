<!doctype html>
<html>
<body style="margin:0;padding:16px;background:#ffffff;">
    <p style="font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#1f2937;white-space:pre-line;">@if($note){{ $note }}@else{{ 'Dear ' . ($pack['client']->name ?: 'Sir/Madam') . ',' }}

{{ 'Please find invoice ' . invoice_no($pack['invoice']->id) . ' for ' . $pack['month']->format('F Y') . ' below' . ($attached ? ' and attached' : '') . ($pack['guards']->isNotEmpty() ? ', with the guards who worked at your site.' : '.') }}@endif</p>
    @include('clients.partials.proof_pack_document', ['pack' => $pack])
</body>
</html>
