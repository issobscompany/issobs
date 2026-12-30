<?php

namespace App\Http\Controllers;

use App\Support\Approvals\ApprovalInbox;
use App\Support\Approvals\BulkApproval;
use App\Support\Dashboards\DashboardContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * /approvals: everything waiting for the signed-in user, oldest first, grouped by type
 * and stage. Any of them can be ticked, a section or everything at a time, and approved in
 * one go (bulk()). Expenses, overtime, fuel and maintenance also have approve / reject per
 * line (the existing routes, which redirect back); receipts, clients and employees link to
 * their pending pages, where they are declined.
 */
class ApprovalController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
    }

    public function index()
    {
        $user = Auth::user();
        $inbox = ApprovalInbox::for($user);
        $summary = $inbox->summary(fresh: true);

        $sections = collect($summary['items'])->map(fn ($s) => $s + [
            'rows' => $s['count'] ? $inbox->rows($s['key']) : collect(),
            'amounts' => $s['count'] ? $inbox->amounts($s['key']) : [],
        ]);
        $watch = collect($summary['watch'])->map(fn ($s) => $s + ['rows' => $inbox->rows($s['key']), 'amounts' => $inbox->amounts($s['key'])]);

        return view('approvals.index', [
            'summary' => $summary,
            'sections' => $sections,
            'watch' => $watch,
            'nav' => DashboardContext::homeBoardFor($user) ?? DashboardContext::ACCOUNTS,
        ]);
    }

    /** Approve the ticked items: items[overtime-finance] = "12,15,19". BulkApproval checks each one. */
    public function bulk(Request $request)
    {
        // One comma list per section: hundreds of ticked rows would pass PHP's max_input_vars.
        $data = $request->validate(['items' => ['required', 'array'], 'items.*' => ['nullable', 'string', 'regex:/^[0-9,]*$/']],
            ['items.required' => 'Tick what you want to approve.']);
        $picked = array_filter(array_map(fn ($list) => array_filter(explode(',', (string) $list)), $data['items']));
        if (! $picked) {
            return back()->with('error', 'Tick what you want to approve.');
        }

        // "overtime-branch-ho" => "overtime.branch-ho": the key's dot would be a path in a field name.
        $picked = collect($picked)->mapWithKeys(fn ($ids, $key) => [Str::replaceFirst('-', '.', (string) $key) => $ids])->all();

        $r = BulkApproval::run(Auth::user(), $picked);

        $back = redirect()->route('approvals.index');
        if ($r['total']) {
            $back->with('success', 'Approved ' . number_format($r['total']) . ' ' . Str::plural('item', $r['total']) . ': '
                . collect($r['done'])->map(fn ($n, $label) => $label . ' ' . number_format($n))->implode(', ') . '.');
        }
        $notes = [];
        if ($r['gone']) {
            $notes[] = $r['gone'] . ' ' . ($r['gone'] === 1 ? 'item was' : 'items were') . ' no longer waiting for you (already decided, or changed) and left alone.';
        }
        if ($r['failed']) {
            $more = count($r['failed']) - 10;
            $notes[] = count($r['failed']) . ' not approved: ' . implode(' ', array_slice($r['failed'], 0, 10)) . ($more > 0 ? " and $more more." : '');
        }

        return $notes ? $back->with($r['total'] ? 'warning' : 'error', implode(' ', $notes)) : $back;
    }
}
