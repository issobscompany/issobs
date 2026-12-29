<x-sales-dashboard>

    @section('side_nav')
        @include('partials.receipt_side_nav')
    @endsection

    @section('css')
    <style>
        .pp-page { max-width: 860px; }
        @media print {
            .pp-noprint, .layout-menu, .layout-navbar, .content-footer { display: none !important; }
            .layout-page { padding: 0 !important; }
            .card { box-shadow: none !important; border: 0 !important; }
        }
    </style>
    @endsection

    @section('content')
    @php
        $inv = $pack['invoice'];
        $user = Auth::user();
        $canSend = $user->canDo('invoices.create') || $user->canDo('invoices.edit');
        $pdfAvailable = \App\Services\Receipts\StatementPdf::available();
    @endphp
    <div class="container-xxl flex-grow-1 container-p-y">
        <div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4 pp-noprint">
            <div>
                <x-back-link :href="url('invoice/' . $inv->id)" :label="'Invoice ' . invoice_no($inv->id)" />
                <h3 class="text-primary mb-1 mt-1">Proof pack</h3>
                <div class="text-muted small">The invoice with its attendance, so the client has nothing left to ask for. This is what they will see.</div>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <button class="btn btn-sm btn-outline-secondary" type="button" onclick="window.print()"><i class="bx bx-printer"></i> Print</button>
                @if($pdfAvailable)<a class="btn btn-sm btn-outline-secondary" href="{{ route('invoice.proof.pdf', $inv) }}"><i class="bx bxs-file-pdf"></i> PDF</a>@endif
            </div>
        </div>

        <div class="pp-noprint">@include('flash-messages')</div>

        @if($pack['warnings'])
        <div class="alert alert-warning pp-noprint">
            <strong>Check before you send</strong>
            <ul class="mb-0">@foreach($pack['warnings'] as $w)<li>{{ $w }}</li>@endforeach</ul>
            <a href="{{ route('attendance.show', ['client' => $pack['client']->id, 'month' => $pack['month']->format('Y-m')]) }}" class="alert-link">Open the attendance sheet</a>
        </div>
        @endif

        <div class="row g-4">
            <div class="col-xl-8"><div class="card pp-page"><div class="card-body p-4" style="overflow-x:auto;">
                @include('clients.partials.proof_pack_document', ['pack' => $pack])
            </div></div></div>
            <div class="col-xl-4 pp-noprint">
                @if($canSend)
                <div class="card mb-4"><div class="card-body">
                    <h6>Send to the client</h6>
                    <form method="POST" action="{{ route('invoice.proof.email', $inv) }}">
                        @csrf
                        <label class="form-label" for="pp_to">Email</label>
                        <input type="text" class="form-control @error('to') is-invalid @enderror" id="pp_to" name="to" value="{{ old('to', $pack['client']->email) }}" placeholder="accounts@client.com" required>
                        @error('to')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        <label class="form-label mt-3" for="pp_note">Message <small class="text-muted">(optional)</small></label>
                        <textarea class="form-control" id="pp_note" name="note" rows="3" placeholder="A standard greeting is used if this is empty.">{{ old('note') }}</textarea>
                        <button class="btn btn-primary w-100 mt-3" type="submit">Send proof pack</button>
                        <small class="text-muted d-block mt-2">{{ $pdfAvailable ? 'A PDF copy is attached.' : 'The whole pack is in the email itself. Install dompdf to attach a PDF too.' }}</small>
                    </form>
                </div></div>
                @endif
                @if($sent->isNotEmpty())
                <div class="card"><div class="card-body">
                    <h6>Sent</h6>
                    @foreach($sent as $s)<div class="small mb-1">{{ $s->created_at->format('d M Y H:i') }}, {{ $s->sent_to }}{{ $s->user ? ', by ' . $s->user->name : '' }}</div>@endforeach
                </div></div>
                @endif
            </div>
        </div>
    </div>
    @endsection
</x-sales-dashboard>
