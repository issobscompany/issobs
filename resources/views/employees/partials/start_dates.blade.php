{{-- Start dates operations moved on the attendance sheet, waiting for HR (App\Support\Attendance\StartDates). --}}
@if($startDates->isNotEmpty())
<div class="card mb-4" id="start-dates">
    <div class="card-header pb-2">
        <h5 class="mb-0"><i class="icon-base bx bx-calendar-edit"></i> Start dates to confirm <span class="badge bg-warning">{{ $startDates->count() }}</span></h5>
        <div class="small text-muted">Operations say these new recruits started on another day. Confirming changes the date of joining and the start-date deduction. Absent marks before the new date are removed.</div>
    </div>
    <div class="table-responsive">
        <table class="table table-sm mb-0 align-middle">
            <thead class="table-light"><tr><th>Employee</th><th>Client</th><th>Date now</th><th>Started on</th><th>Asked by</th><th>Note</th><th></th></tr></thead>
            <tbody>
            @foreach($startDates as $c)
                <tr>
                    <td><div class="fw-semibold">{{ $c->employee?->name }}</div><div class="small text-muted">{{ employee_no($c->employee_id) }}{{ $c->employee?->field ? ' · ' . $c->employee->field->name : '' }}</div></td>
                    <td class="small">
                        @if($c->client)<a href="{{ route('attendance.show', ['client' => $c->client_id, 'month' => $c->new_date->format('Y-m')]) }}">{{ $c->client->business_name ?: $c->client->name }}</a>@endif</td>
                    <td>{{ $c->old_date?->format('j M Y') ?? '—' }}</td>
                    <td class="fw-semibold">{{ $c->new_date->format('j M Y') }}</td>
                    <td class="small">{{ $c->requester?->name }}<div class="text-muted">{{ $c->created_at->format('j M, H:i') }}</div></td>
                    <td class="small">{{ $c->note }}</td>
                    <td class="text-end text-nowrap">
                        @if($canDecideStart)
                            <form method="POST" action="{{ route('start-dates.confirm', $c) }}" class="d-inline">@csrf
                                <button class="btn btn-sm btn-success" onclick="return confirm(@js(($c->employee?->name ?? 'He') . ' started on ' . $c->new_date->format('j M Y') . '?'))">Confirm</button></form>
                            <form method="POST" action="{{ route('start-dates.decline', $c) }}" class="d-inline">@csrf
                                <input type="hidden" name="rejection_reason">
                                <button class="btn btn-sm btn-outline-danger" onclick="var r = prompt('Why is this declined?'); if (!r || r.trim().length < 5) { if (r !== null) alert('Please give a reason (at least 5 characters).'); return false; } this.form.rejection_reason.value = r;">Decline</button></form>
                        @else<span class="badge bg-label-warning">Waiting for HR</span>@endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
</div>
@endif
