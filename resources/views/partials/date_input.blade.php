{{--
    Month and date boxes on every page: without a "max", browsers let a year grow to six digits
    ("20278-01"). With one, typing stops at four. Boxes added later get it when they are first used.
    If a bad date still arrives, App\Support\BadDateInput sends the user back with this message.
--}}
@if(session('bad_date'))
    <div class="alert alert-danger alert-dismissible shadow" role="alert" style="position: fixed; top: 1rem; left: 50%; transform: translateX(-50%); z-index: 2000; width: min(92vw, 34rem);">
        {{ session('bad_date') }}
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
@endif
<script>
    (function () {
        var MAX = { month: '9999-12', date: '9999-12-31', 'datetime-local': '9999-12-31T23:59' };
        function limit(el) {
            if (el && el.tagName === 'INPUT' && MAX[el.type] && !el.max) { el.max = MAX[el.type]; }
        }
        document.querySelectorAll('input').forEach(limit);
        document.addEventListener('focusin', function (e) { limit(e.target); });
    })();
</script>
