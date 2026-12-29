<x-sales-dashboard>

    @section('side_nav')
        @include('partials.receipt_side_nav')
    @endsection

    @section('content')
    @php $S = \App\Support\PaymentReminders::STAGES; @endphp
    <div class="container-xxl flex-grow-1 container-p-y">
        <div class="mb-4">
            <x-back-link :href="route('receivables.aged')" label="Aged receivables" />
            <h3 class="text-primary mb-1 mt-1">Payment reminders</h3>
            <div class="text-muted small">Clients are emailed at 08:00, Monday to Saturday. Each invoice gets each reminder once, and nobody who has paid is reminded.</div>
        </div>

        @include('flash-messages')
        @if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif

        <div class="row g-4">
            <div class="col-lg-4">
                <div class="card"><div class="card-body">
                    <h6 class="mb-3">Reminders are {{ $on ? 'on' : 'off' }}</h6>
                    <form method="POST" action="{{ route('reminders.settings') }}">
                        @csrf
                        <fieldset {{ $canEdit ? '' : 'disabled' }}>
                            <div class="form-check form-switch mb-3">
                                <input class="form-check-input" type="checkbox" id="rem_on" name="on" value="1" @checked($on)>
                                <label class="form-check-label" for="rem_on">Send reminders automatically</label>
                            </div>
                            <div class="small text-muted mb-1">When</div>
                            @foreach($S as $day => [$label])
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" id="st{{ $day }}" name="stages[]" value="{{ $day }}" @checked(in_array($day, $stages, true))>
                                <label class="form-check-label" for="st{{ $day }}">{{ $label }}</label>
                            </div>
                            @endforeach
                            @if($canEdit)<button class="btn btn-primary mt-3" type="submit">Save</button>@endif
                        </fieldset>
                    </form>
                    <p class="small text-muted mt-3 mb-0">
                        @if($on && $since)On since {{ $since->format('d M Y') }}. Reminders that fell before that day are not sent.
                        @else Turning this on does not write to clients about old debts. Send those a statement or a proof pack.@endif
                    </p>
                </div></div>

                @if($stopped->isNotEmpty())
                <div class="card mt-4"><div class="card-body">
                    <h6>No reminders for</h6>
                    @foreach($stopped as $c)
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <span>{{ $c->business_name ?: $c->name }}</span>
                        @if($canSend)<form method="POST" action="{{ route('reminders.toggle', $c) }}">@csrf<button class="btn btn-sm btn-link p-0" type="submit">Restart</button></form>@endif
                    </div>
                    @endforeach
                </div></div>
                @endif
            </div>

            <div class="col-lg-8">
                <div class="card"><div class="card-body">
                    <h6>{{ $on ? 'Due a reminder now' : 'Would be due a reminder now' }}</h6>
                    @if($today->isEmpty())
                        <p class="text-muted mb-0">Nobody. Clients appear here as their invoices reach one of the times ticked.</p>
                    @else
                    <div class="table-responsive"><table class="table table-sm mb-0">
                        <thead><tr><th>Client</th><th>Invoices</th><th class="text-end">Owed (GHS)</th><th></th></tr></thead>
                        <tbody>
                        @foreach($today as $e)
                        <tr>
                            <td><a href="{{ route('receivables.aged.client', $e['client']->id) }}">{{ $e['client']->business_name ?: $e['client']->name }}</a>
                                <div class="small {{ $e['client']->email ? 'text-muted' : 'text-danger' }}">{{ $e['client']->email ?: 'No email saved' }}</div></td>
                            <td>@foreach($e['invoices'] as $i)<div class="small"><a href="{{ route('invoice.proof', $i->id) }}">{{ invoice_no($i->id) }}</a>, {{ lcfirst($S[$i->stage][0]) }}</div>@endforeach</td>
                            <td class="text-end">{{ number_format($e['total'], 2) }}</td>
                            <td class="text-end text-nowrap">
                                @if($canSend)
                                @if(\App\Support\PaymentReminders::whatsappUrl($e))
                                <form method="POST" action="{{ route('reminders.whatsapp', $e['client']) }}" target="_blank" class="d-inline">@csrf<button class="btn btn-sm btn-outline-success" type="submit"><i class="bx bxl-whatsapp"></i> WhatsApp</button></form>
                                @endif
                                <form method="POST" action="{{ route('reminders.toggle', $e['client']) }}" class="d-inline">@csrf<button class="btn btn-sm btn-outline-secondary" type="submit">Stop</button></form>
                                @endif
                            </td>
                        </tr>
                        @endforeach
                        </tbody>
                    </table></div>
                    <p class="small text-muted mt-2 mb-0">WhatsApp opens the chat with the message written. Press send there. The client is then marked as reminded, so no email follows.</p>
                    @endif
                </div></div>

                <div class="card mt-4"><div class="card-body">
                    <h6>Sent</h6>
                    @if($sent->isEmpty())
                        <p class="text-muted mb-0">No reminders sent yet.</p>
                    @else
                    <div class="table-responsive"><table class="table table-sm mb-0">
                        <thead><tr><th>When</th><th>Client</th><th>Invoice</th><th>Reminder</th><th>How</th><th class="text-end">Owed then</th></tr></thead>
                        <tbody>@foreach($sent as $s)
                        <tr><td class="text-nowrap">{{ $s->created_at->format('d M Y H:i') }}</td><td>{{ $s->client?->business_name ?: $s->client?->name }}</td><td>{{ invoice_no($s->invoice_id) }}</td>
                            <td>{{ $S[$s->stage][0] ?? '' }}</td><td>{{ $s->via === 'whatsapp' ? 'WhatsApp' : 'Email' }}{{ $s->user ? ', ' . $s->user->name : '' }}</td><td class="text-end">{{ number_format($s->amount, 2) }}</td></tr>
                        @endforeach</tbody>
                    </table></div>
                    @endif
                </div></div>
            </div>
        </div>
    </div>
    @endsection
</x-sales-dashboard>
