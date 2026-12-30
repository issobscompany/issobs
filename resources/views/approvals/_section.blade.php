@use('App\Support\Dashboards\Fmt')
@use('App\Support\Approvals\ApprovalInbox')
@php
  $anchor = str_replace('.', '-', $s['key']);
  $hasAmount = $s['rows']->contains(fn ($r) => $r['amount'] !== null);
  $inline = $s['rows']->contains(fn ($r) => $r['approve']);
  $pageUrl = $s['rows']->first()['open'] ?? null;
@endphp
<section class="panel h-auto mb-3 ap-sec" id="{{ $anchor }}" data-key="{{ $s['key'] }}" data-label="{{ $s['label'] }}" data-watch="{{ $watch ? 1 : 0 }}" data-items="{{ json_encode((object) $s['amounts']) }}">
  <div class="panel-h">
    <h6>{{ $s['label'] }} <span class="fw-normal" style="color:var(--ink-2)">· {{ $s['stage'] }}</span></h6>
    <span class="hint">
      {{ Fmt::int($s['count']) }} waiting
      @if($s['count'] > $s['rows']->count()) · showing the oldest {{ $s['rows']->count() }} @endif
      @if(! $inline && $pageUrl) · <a href="{{ $pageUrl }}">details on the pending page →</a> @endif
    </span>
    <span class="ap-pick">
      <span class="ap-count" aria-live="polite"></span>
      <button type="button" class="btn btn-sm btn-outline-primary ap-sec-all">Select all {{ Fmt::int($s['count']) }}</button>
    </span>
  </div>
  <div class="panel-b table-responsive">
    <table class="dt">
      <thead>
        <tr>
          <th class="ap-tick"><input type="checkbox" class="form-check-input ap-head" autocomplete="off" aria-label="Select all {{ $s['label'] }}, {{ $s['stage'] }}"></th>
          <th>Item</th>
          <th>Office</th>
          <th>Date</th>
          @if($hasAmount)<th class="num">Amount</th>@endif
          <th>Waiting</th>
          <th class="num"></th>
        </tr>
      </thead>
      <tbody>
        @foreach($s['rows'] as $r)
          @php($days = ApprovalInbox::ageDays($r['since']))
          <tr>
            <td class="ap-tick"><input type="checkbox" class="form-check-input ap-row" value="{{ $r['id'] }}" autocomplete="off" aria-label="Select {{ $r['title'] }}"></td>
            <td>
              {{ $r['title'] }}
              @if($r['detail'])<span class="sub">{{ $r['detail'] }}</span>@endif
            </td>
            <td>{{ $r['office'] ?? '—' }}</td>
            <td class="muted" style="white-space:nowrap">{{ $r['date'] ? \Carbon\Carbon::parse($r['date'])->format('j M Y') : '—' }}</td>
            @if($hasAmount)<td class="num">{{ $r['amount'] !== null ? Fmt::money($r['amount']) : '—' }}</td>@endif
            <td>@if($days !== null)<span class="chip {{ ApprovalInbox::ageTone($days) }}">{{ ApprovalInbox::ageLabel($days) }}</span>@endif</td>
            <td>
              <div class="ap-actions">
                <a class="btn btn-sm btn-outline-secondary" href="{{ $r['open'] }}">Open</a>
                @if($actions && $r['approve'])
                  <form method="POST" action="{{ $r['approve'] }}">
                    @csrf
                    <button class="btn btn-sm btn-success" onclick="return confirm('Approve this?')">Approve</button>
                  </form>
                  <form method="POST" action="{{ $r['reject'] }}">
                    @csrf
                    @if(! empty($r['reason']))
                    <input type="hidden" name="rejection_reason">
                    <button class="btn btn-sm btn-outline-danger" onclick="var r = prompt('Why is this rejected?'); if (!r || r.trim().length < 5) { if (r !== null) alert('Please give a reason (at least 5 characters).'); return false; } this.form.rejection_reason.value = r;">Reject</button>
                    @else
                    <button class="btn btn-sm btn-outline-danger" onclick="return confirm('Reject this?')">Reject</button>
                    @endif
                  </form>
                @endif
              </div>
            </td>
          </tr>
        @endforeach
      </tbody>
    </table>
  </div>
</section>
