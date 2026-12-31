<x-hr-dashboard>

  @section('css')
    <style>
        .ad-metric { background: #fff; border: 1px solid #e7e7ef; border-radius: .5rem; padding: .7rem .9rem; height: 100%; }
        .ad-metric .k { font-size: .75rem; text-transform: uppercase; letter-spacing: .03em; color: #8592a3; }
        .ad-metric .v { font-size: 1.35rem; font-weight: 600; color: #384551; }
        .ad-table td, .ad-table th { vertical-align: middle; white-space: nowrap; }
        .ad-table tr.paid td { opacity: .55; }
        .ad-table td.client { max-width: 170px; overflow: hidden; text-overflow: ellipsis; }
        .ad-rule { background: #f5f5f9; border-radius: .5rem; padding: .6rem .9rem; font-size: .9rem; }
        .wk { display: inline-block; min-width: 3.1rem; text-align: center; border-radius: .25rem; padding: .1rem .35rem; font-size: .72rem; font-weight: 600; background: #f1f2f4; color: #6b7280; }
        .wk-earned { background: #e9f7ee; color: #1b7a3a; }
        .wk-check { background: #fff4d6; color: #8a5a00; }
        .wk-entry { background: #e0f2fe; color: #0e7490; }
    </style>
  @endsection

  @section('side_nav')
    @include('partials.payroll_side_nav')
  @endsection

  @section('content')
  @php
      $m = $month->format('Y-m');
      $weekly = $kind === 'weekly';
      $toApply = $lines->filter(fn ($l) => $l['editable'] && $l['differs']);
      $money = fn ($v) => $v === null ? '—' : number_format((float) $v, 2);
      $shortWeek = ['earned' => '✓', 'off' => 'day off', 'away' => 'absent', 'entry' => 'entry', 'recruit' => 'new', 'check' => 'blank ?', 'open' => 'not over'];
      $toCheck = $weekly ? $lines->filter(fn ($l) => in_array('check', $l['facts']['weeks'], true))->count() : 0;
      $waiting = $weekly ? 0 : $lines->filter(fn ($l) => $l['facts']['waiting'])->count();
      $typed = $weekly ? $toApply->filter(fn ($l) => $l['typed'] > 0)->count() : 0;
      // Left unticked: a start date HR has not answered, and overtime typed by hand (it may be the same money).
      $tick = fn ($l) => $weekly ? $l['typed'] <= 0 : ! $l['facts']['waiting'];
  @endphp
  <div class="container-xxl flex-grow-1 container-p-y">
      @include('attendance._flash')

      <div class="d-flex flex-wrap align-items-end justify-content-between gap-3 mb-3">
          <div>
              <h4 class="mb-1">Start dates &amp; weekly overtime</h4>
              <div class="text-muted small">Worked out from start dates and guard attendance, for {{ $month->format('F Y') }} salaries.</div>
          </div>
          <form method="get" class="d-flex gap-2 align-items-end">
              <input type="hidden" name="tab" value="{{ $kind }}">
              <div><label class="form-label small mb-1">Salary month</label>
                  <input type="month" name="month" class="form-control form-control-sm" value="{{ $m }}" onchange="this.form.submit()"></div>
              <div><label class="form-label small mb-1">Field</label>
                  <select name="field_id" class="form-select form-select-sm" onchange="this.form.submit()">
                      <option value="">All fields</option>
                      @foreach($fields as $id => $name)<option value="{{ $id }}" @selected($fieldId == $id)>{{ $name }}</option>@endforeach
                  </select></div>
          </form>
      </div>

      <ul class="nav nav-tabs mb-3">
          @foreach(['start' => 'Start-date deduction', 'weekly' => 'Weekly overtime'] as $k => $label)
              <li class="nav-item"><a class="nav-link {{ $kind === $k ? 'active' : '' }}" href="{{ route('attendance-pay.index', array_filter(['tab' => $k, 'month' => $m, 'field_id' => $fieldId])) }}">{{ $label }}</a></li>
          @endforeach
      </ul>

      <div class="card mb-4">
          <div class="card-body">
              <form method="post" action="{{ route('attendance-pay.settings') }}" class="row g-3 align-items-end">
                  @csrf <input type="hidden" name="kind" value="{{ $kind }}">
                  <div class="col-12">
                      <div class="ad-rule">
                          @if($weekly)
                              <strong>Weekly overtime</strong> = GH₵ {{ number_format($settings['weekly_rate'], 2) }} for every week, Monday to Sunday, a guard worked all seven days.
                              A week is paid in the month its Sunday falls in. Not for new recruits in {{ \App\Support\Attendance\AttendancePay::RECRUITS[$settings['recruit_rule']] }}, nor a week paid by an overtime entry.
                          @else
                              <strong>Deduction</strong> = days of the month before he started × {{ \App\Support\Attendance\AttendancePay::BASES[$settings['start_basis']] }} ÷ {{ \App\Support\Attendance\AttendancePay::DIVISORS[$settings['start_divisor']] }}, never more than that pay.
                              It goes to "Amount deducted cos of start date".
                          @endif
                          @if($settingsBy)<span class="text-muted">Set by {{ $settingsBy }}, {{ \Carbon\Carbon::parse($settings['updated_at'])->format('j M Y') }}.</span>@else<span class="text-muted">(default)</span>@endif
                      </div>
                  </div>
                  @if($weekly)
                  <div class="col-md-3">
                      <label class="form-label small mb-1">Amount for a week (GH₵)</label>
                      <input type="number" step="0.01" min="0" name="weekly_rate" class="form-control form-control-sm" value="{{ $settings['weekly_rate'] }}" required>
                  </div>
                  <div class="col-md-3">
                      <label class="form-label small mb-1">New recruits don't get it in</label>
                      <select name="recruit_rule" class="form-select form-select-sm">
                          @foreach(\App\Support\Attendance\AttendancePay::RECRUITS as $k => $label)<option value="{{ $k }}" @selected($settings['recruit_rule'] === (string) $k)>{{ $label }}</option>@endforeach
                      </select>
                  </div>
                  @else
                  <div class="col-md-3">
                      <label class="form-label small mb-1">Pay a day is worked out from</label>
                      <select name="start_basis" class="form-select form-select-sm">
                          @foreach(\App\Support\Attendance\AttendancePay::BASES as $k => $label)<option value="{{ $k }}" @selected($settings['start_basis'] === $k)>{{ $label }}</option>@endforeach
                      </select>
                  </div>
                  <div class="col-md-3">
                      <label class="form-label small mb-1">Divided by</label>
                      <select name="start_divisor" class="form-select form-select-sm">
                          @foreach(\App\Support\Attendance\AttendancePay::DIVISORS as $k => $label)<option value="{{ $k }}" @selected($settings['start_divisor'] === (string) $k)>{{ $label }}</option>@endforeach
                      </select>
                  </div>
                  @endif
                  <div class="col-md-4">
                      <div class="form-check">
                          <input class="form-check-input" type="checkbox" name="{{ $kind }}_auto" value="1" id="auto" @checked($settings[$kind . '_auto'])>
                          <label class="form-check-label small" for="auto">Fill it automatically when a month's salaries are added</label>
                      </div>
                  </div>
                  <div class="col-md-2 text-md-end"><button class="btn btn-sm btn-outline-primary">Save rule</button></div>
              </form>
          </div>
      </div>

      <div class="row g-3 mb-3">
          <div class="col-6 col-md-3"><div class="ad-metric"><div class="k">{{ $weekly ? 'Guards on attendance' : 'Started in the month' }}</div><div class="v">{{ $lines->count() }}</div></div></div>
          <div class="col-6 col-md-3"><div class="ad-metric"><div class="k">{{ $weekly ? 'Full weeks' : 'Days before starting' }}</div><div class="v">{{ $lines->sum('units') }}</div></div></div>
          <div class="col-6 col-md-3"><div class="ad-metric"><div class="k">{{ $weekly ? 'Weekly overtime' : 'Deductions' }}</div><div class="v">GH₵ {{ number_format($lines->sum('new'), 2) }}</div></div></div>
          <div class="col-6 col-md-3"><div class="ad-metric"><div class="k">Salaries to update</div><div class="v">{{ $toApply->count() }}</div></div></div>
      </div>

      @if($waiting)
          <div class="alert alert-warning py-2 small">{{ $waiting }} guard(s) have a new start date waiting for HR. The figures use the date HR has now, so those guards are not ticked.</div>
      @endif
      @if($toCheck)
          <div class="alert alert-warning py-2 small">{{ $toCheck }} guard(s) have a week with blank days (<span class="wk wk-check">blank ?</span>). It is not paid until every day is marked on the attendance sheet.</div>
      @endif

      <form method="post" action="{{ route('attendance-pay.apply') }}" onsubmit="return confirm('Update the {{ $weekly ? 'weekly overtime' : 'start-date deduction' }} (and net pay) on the ticked salaries?');">
          @csrf
          <input type="hidden" name="month" value="{{ $m }}"><input type="hidden" name="kind" value="{{ $kind }}">
          @if($typed)
              <div class="alert alert-info py-2 small">
                  <strong>{{ $typed }} {{ $typed === 1 ? 'salary has' : 'salaries have' }} overtime typed in or uploaded</strong>, which may already be this weekly overtime. They are not ticked. If you tick them:
                  <div class="form-check form-check-inline ms-2"><input class="form-check-input" type="radio" name="typed" value="replace" id="typed-r" checked><label class="form-check-label" for="typed-r">replace the typed amount</label></div>
                  <div class="form-check form-check-inline"><input class="form-check-input" type="radio" name="typed" value="add" id="typed-a"><label class="form-check-label" for="typed-a">keep it and add the weekly overtime</label></div>
              </div>
          @endif
          <div class="card">
              <div class="card-header d-flex justify-content-between align-items-center py-2">
                  <div class="small text-muted">{{ $weekly ? 'Only guards with attendance in these weeks are listed. Overtime from overtime entries is kept.' : 'Only guards who started after ' . $month->format('j F') . ' are listed.' }} Paid salaries can't change.</div>
                  <button class="btn btn-sm btn-primary" @disabled($toApply->isEmpty())>Apply ticked</button>
              </div>
              <div class="table-responsive">
                  <table class="table table-sm table-hover mb-0 ad-table">
                      <thead class="table-light">
                          <tr>
                              <th><input type="checkbox" class="form-check-input" id="tick-all" @disabled($toApply->isEmpty())></th>
                              <th>Guard</th><th>Client</th><th>Status</th>
                              @if($weekly)
                                  @foreach($weeks as $mon => $sun)<th class="text-center" title="{{ \Carbon\Carbon::parse($mon)->format('D j M') }} to {{ \Carbon\Carbon::parse($sun)->format('D j M') }}">{{ \Carbon\Carbon::parse($mon)->format('j M') }}–{{ \Carbon\Carbon::parse($sun)->format('j') }}</th>@endforeach
                                  <th class="text-end">Weeks</th><th class="text-end">Typed</th>
                              @else
                                  <th>Started</th><th class="text-end">Days before</th><th class="text-end">A day</th>
                              @endif
                              <th class="text-end">Now</th><th class="text-end">Should be</th><th class="text-end">Net pay</th>
                          </tr>
                      </thead>
                      <tbody>
                      @forelse($lines as $l)
                          @php($s = $l['salary'])
                          <tr class="{{ $l['editable'] ? '' : 'paid' }}">
                              <td>@if($l['editable'] && $l['differs'])<input type="checkbox" class="form-check-input tick" name="salaries[]" value="{{ $s->id }}" @checked($tick($l))>@endif</td>
                              <td><div class="fw-semibold">{{ $s->employee_name }}</div><div class="small text-muted">{{ employee_no($s->employee_id) }}</div></td>
                              <td class="small client" title="{{ $s->client_name }}">{{ $s->client_name }}</td>
                              <td><span class="badge bg-label-{{ $l['editable'] ? 'secondary' : 'success' }}">{{ $s->payment_status === 'approved' ? 'paid' : $s->payment_status }}</span></td>
                              @if($weekly)
                                  @foreach($weeks as $mon => $sun)
                                      @php($w = $l['facts']['weeks'][$mon])
                                      <td class="text-center"><span class="wk wk-{{ $w }}" title="{{ \App\Support\Attendance\AttendancePay::WEEK[$w] }}">{{ $shortWeek[$w] }}</span></td>
                                  @endforeach
                                  <td class="text-end">{{ $l['units'] }}</td>
                                  <td class="text-end">{{ $l['typed'] ? $money($l['typed']) : '—' }}</td>
                              @else
                                  <td>{{ $l['facts']['start'] ? \Carbon\Carbon::parse($l['facts']['start'])->format('j M Y') : 'by the 1st' }}
                                      @if($l['facts']['waiting'])<span class="badge bg-warning ms-1" title="Asked for on the attendance sheet; HR has not answered">{{ $l['facts']['waiting']->format('j M') }} ?</span>@endif</td>
                                  <td class="text-end">{{ $l['units'] }}</td>
                                  <td class="text-end">{{ $money($l['rate']) }}</td>
                              @endif
                              <td class="text-end">{{ $money($l['current']) }}</td>
                              <td class="text-end fw-semibold {{ $l['differs'] ? 'text-primary' : '' }}">{{ $money($l['new']) }}</td>
                              <td class="text-end">
                                  @if($l['differs'])
                                      @php($delta = ($weekly ? 1 : -1) * ($l['new'] - (float) $l['current']))
                                      <span class="{{ $delta < 0 ? 'text-danger' : 'text-success' }}">{{ $delta < 0 ? '−' : '+' }}{{ number_format(abs($delta), 2) }}</span>
                                  @else<span class="text-muted">no change</span>@endif
                              </td>
                          </tr>
                      @empty
                          <tr><td colspan="{{ $weekly ? 9 + count($weeks) : 10 }}" class="text-center text-muted py-4">
                              {{ $weekly ? 'No ' . $month->format('F Y') . ' salaries for guards with attendance' : 'No ' . $month->format('F Y') . ' salaries for anyone who started during the month' }}{{ $fieldId ? ' in this field' : '' }}. Add the month's salaries first, or check the month.</td></tr>
                      @endforelse
                      </tbody>
                  </table>
              </div>
          </div>
      </form>

      @if($history->isNotEmpty())
          <div class="card mt-4">
              <div class="card-header py-2"><h6 class="mb-0">Changes for {{ $month->format('F Y') }}</h6></div>
              <div class="table-responsive">
                  <table class="table table-sm small mb-0">
                      <thead class="table-light"><tr><th>When</th><th>Guard</th><th class="text-end">{{ $weekly ? 'Weeks' : 'Days' }}</th><th class="text-end">Rate</th><th class="text-end">Was</th><th class="text-end">Now</th><th>Why</th><th>How</th><th>By</th></tr></thead>
                      @foreach($history as $h)
                          <tr>
                              <td>{{ \Carbon\Carbon::parse($h->created_at)->format('j M H:i') }}</td>
                              <td>{{ $h->employee_name }} <span class="text-muted">{{ employee_no($h->employee_id) }}</span></td>
                              <td class="text-end">{{ $h->units }}</td>
                              <td class="text-end">{{ number_format($h->rate, 2) }}</td>
                              <td class="text-end">{{ $money($h->old_amount) }}</td>
                              <td class="text-end">{{ number_format($h->new_amount, 2) }}</td>
                              <td>{{ $h->detail }}</td>
                              <td>{{ $h->trigger === 'salaries_added' ? 'When salaries were added' : 'Applied here' }}</td>
                              <td>{{ $h->user_name }}</td>
                          </tr>
                      @endforeach
                  </table>
              </div>
          </div>
      @endif
  </div>
  @endsection

  @section('scripts')
  <script>
      (function () {
          const all = document.getElementById('tick-all');
          all && all.addEventListener('change', () => document.querySelectorAll('.tick').forEach(c => { c.checked = all.checked; }));
      })();
  </script>
  @endsection
</x-hr-dashboard>
