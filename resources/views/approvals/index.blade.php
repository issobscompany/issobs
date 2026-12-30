@use('App\Support\Dashboards\Fmt')
@use('App\Support\Approvals\ApprovalInbox')
<x-sales-dashboard>

  @section('side_nav')
    @include('dashboards.nav.' . $nav)
  @endsection

  @section('css')
    @include('dashboards._styles')
    <style>
      .dash .ap-nav { display: flex; flex-wrap: wrap; gap: .5rem; }
      .dash .ap-nav a { display: inline-flex; align-items: center; gap: .4rem; padding: .3rem .7rem; border: 1px solid var(--line); border-radius: 999px; color: var(--ink); background: var(--surface); font-size: .84rem; font-weight: 600; }
      .dash .ap-nav a:hover { border-color: var(--s1); }
      .dash .ap-nav .n { font-variant-numeric: tabular-nums; color: var(--ink-2); }
      .dash .ap-sec { scroll-margin-top: 5rem; }
      .dash .ap-actions { display: flex; gap: .35rem; justify-content: flex-end; flex-wrap: nowrap; }
      .dash .ap-actions form { margin: 0; }
      .dash .ap-sec .panel-h { flex-wrap: wrap; align-items: center; }
      .dash .ap-pick { margin-left: auto; display: inline-flex; align-items: center; gap: .6rem; }
      .dash .ap-count { color: var(--ink-2); font-size: .8rem; font-weight: 600; font-variant-numeric: tabular-nums; }
      .dash .ap-tick { width: 2.1rem; }
      .dash .ap-tick input { cursor: pointer; }
      .dash tr.ap-on td { background: rgba(42, 120, 214, .06); }
      .dash .ap-bar { position: sticky; bottom: .75rem; z-index: 5; display: flex; flex-wrap: wrap; align-items: center; gap: .5rem 1rem; margin-top: 1rem; padding: .7rem 1rem; background: var(--surface); border: 1px solid var(--s1); border-radius: 10px; box-shadow: 0 6px 20px rgba(34, 48, 62, .16); }
      .dash .ap-bar .sum { font-weight: 700; color: var(--ink); font-variant-numeric: tabular-nums; }
      .dash .ap-bar .what { color: var(--ink-2); font-size: .82rem; }
      .dash .ap-bar .go { margin-left: auto; display: flex; gap: .5rem; }
      .dash table.dt td .sub { display: block; color: var(--ink-3); font-size: .78rem; }
    </style>
  @endsection

  @section('content')
  <div class="container-xxl flex-grow-1 container-p-y dash">
    @include('flash-messages')

    <div class="dash-head">
      <div>
        <h4>Waiting for your approval</h4>
        <div class="sub">
          @if($summary['total'])
            {{ Fmt::int($summary['total']) }} {{ \Illuminate\Support\Str::plural('item', $summary['total']) }}, oldest first · every date, not just this month
          @else
            Nothing is waiting for you right now.
          @endif
        </div>
      </div>
      @if($summary['total'])
        <button type="button" class="btn btn-outline-primary" id="apEverything">Select everything ({{ Fmt::int($summary['total']) }})</button>
      @endif
    </div>

    @if(! $summary['can'])
      <div class="panel h-auto"><div class="panel-b"><div class="empty">Your role does not approve anything.</div></div></div>
    @else
      @php($open = $sections->filter(fn ($s) => $s['count'] > 0))
      @if($open->isNotEmpty())
        <nav class="ap-nav mb-3" aria-label="Sections">
          @foreach($open as $s)
            <a href="#{{ str_replace('.', '-', $s['key']) }}">{{ $s['label'] }} · {{ $s['stage'] }} <span class="n">{{ $s['count'] }}</span></a>
          @endforeach
        </nav>
      @endif

      @foreach($open as $s)
        @include('approvals._section', ['s' => $s, 'actions' => true, 'watch' => false])
      @endforeach

      @if($watch->isNotEmpty())
        <h6 class="mt-4 mb-1" style="color:var(--ink)">At branch review</h6>
        <p class="small mb-3" style="color:var(--ink-2)">The branch decides these first; you can still decide one yourself, for example when it has waited too long.</p>
        @foreach($watch as $s)
          @include('approvals._section', ['s' => $s, 'actions' => true, 'watch' => true])
        @endforeach
      @endif

      {{-- What is ticked, across every section; the ids are filled in when it is sent. --}}
      <form method="POST" action="{{ route('approvals.bulk') }}" class="ap-bar" id="apBar" hidden>
        @csrf
        <div id="apItems"></div>
        <div>
          <div class="sum" id="apSum" aria-live="polite"></div>
          <div class="what" id="apWhat"></div>
        </div>
        <div class="go">
          <button type="button" class="btn btn-outline-secondary" id="apClear">Clear</button>
          <button class="btn btn-success" id="apGo" data-loading>Approve selected</button>
        </div>
      </form>
    @endif
  </div>
  @endsection

  @section('scripts')
  <script>
  (function () {
    var bar = document.getElementById('apBar');
    if (!bar) return;
    var money = function (v) { return 'GH₵ ' + v.toLocaleString('en-GH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); };
    // Each section knows every waiting item (id => amount), the ones past the rows shown included.
    var secs = Array.prototype.map.call(document.querySelectorAll('.ap-sec'), function (el) {
      return {
        el: el, key: el.dataset.key, label: el.dataset.label, watch: el.dataset.watch === '1',
        items: JSON.parse(el.dataset.items), picked: new Set(),
        head: el.querySelector('.ap-head'), rows: Array.prototype.slice.call(el.querySelectorAll('.ap-row')),
        count: el.querySelector('.ap-count'), all: el.querySelector('.ap-sec-all'),
      };
    });
    var everything = document.getElementById('apEverything');
    var mine = secs.filter(function (s) { return !s.watch; });
    var size = function (s) { return Object.keys(s.items).length; };
    var full = function (s) { return s.picked.size === size(s); };
    var sum = function (s) { var t = 0; s.picked.forEach(function (id) { t += s.items[id] || 0; }); return t; };
    var pick = function (s, on) { s.picked = new Set(on ? Object.keys(s.items) : []); };

    function show() {
      var n = 0, total = 0, what = {};
      secs.forEach(function (s) {
        s.rows.forEach(function (c) { c.checked = s.picked.has(c.value); c.closest('tr').classList.toggle('ap-on', c.checked); });
        s.head.checked = full(s);
        s.head.indeterminate = s.picked.size > 0 && !full(s);
        var hidden = s.picked.size - s.rows.filter(function (c) { return c.checked; }).length;
        s.count.textContent = s.picked.size ? s.picked.size + ' selected' + (hidden ? ' (' + hidden + ' not shown)' : '') : '';
        s.all.textContent = full(s) ? 'Clear' : 'Select all ' + size(s).toLocaleString('en-GH');
        n += s.picked.size; total += sum(s);
        if (s.picked.size) what[s.label] = (what[s.label] || 0) + s.picked.size;
      });
      bar.hidden = n === 0;
      document.getElementById('apSum').textContent = n + (n === 1 ? ' item' : ' items') + ' selected' + (total ? ' · ' + money(total) : '');
      document.getElementById('apWhat').textContent = Object.keys(what).map(function (k) { return k + ' ' + what[k]; }).join(' · ');
      document.getElementById('apGo').textContent = 'Approve ' + n + (n === 1 ? ' item' : ' items');
      if (everything) everything.textContent = mine.every(full) ? 'Clear selection' : 'Select everything (' + mine.reduce(function (t, s) { return t + size(s); }, 0).toLocaleString('en-GH') + ')';
    }

    secs.forEach(function (s) {
      s.rows.forEach(function (c) { c.addEventListener('change', function () { s.picked[c.checked ? 'add' : 'delete'](c.value); show(); }); });
      var toggle = function () { pick(s, !full(s)); show(); };
      s.head.addEventListener('change', toggle);
      s.all.addEventListener('click', toggle);
    });
    if (everything) everything.addEventListener('click', function () { var on = !mine.every(full); mine.forEach(function (s) { pick(s, on); }); show(); });
    document.getElementById('apClear').addEventListener('click', function () { secs.forEach(function (s) { pick(s, false); }); show(); });

    bar.addEventListener('submit', function (e) {
      var lines = secs.filter(function (s) { return s.picked.size; }).map(function (s) {
        return '• ' + s.label + ', ' + s.el.querySelector('h6 span').textContent.replace('·', '').trim() + ': ' + s.picked.size + (sum(s) ? ' (' + money(sum(s)) + ')' : '');
      });
      if (!lines.length || !confirm(document.getElementById('apGo').textContent + '?\n\n' + lines.join('\n'))) { e.preventDefault(); return; }
      document.getElementById('apItems').innerHTML = '';
      secs.forEach(function (s) {
        if (!s.picked.size) return;
        var i = document.createElement('input');
        i.type = 'hidden'; i.name = 'items[' + s.key.replace('.', '-') + ']'; i.value = Array.from(s.picked).join(',');
        document.getElementById('apItems').appendChild(i);
      });
    });
    window.addEventListener('pageshow', show);
    show();
  })();
  </script>
  @endsection

</x-sales-dashboard>
