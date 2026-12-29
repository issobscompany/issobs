<?php

namespace App\Services\Receipts;

use App\Models\Invoice;
use App\Support\Attendance\MonthSheet;
use App\Support\Attendance\StaffingMonth;
use Carbon\Carbon;

/**
 * What a client needs to approve an invoice: the invoice, the guards who worked that month,
 * and what the client still owes. One document, built from the records (nothing typed in),
 * so the client has no reason to wait for "proof". See docs/getting-paid.md.
 *
 * It tells the client the truth, shifts nobody covered included: "warnings" are for our own
 * staff to settle before sending, and are never part of the document.
 */
class ProofPack
{
    public function __construct(private ReceivablesAging $aging)
    {
    }

    public function build(Invoice $invoice): array
    {
        $client = $invoice->client;
        $month = Carbon::parse($invoice->invoice_month)->startOfMonth();
        $sheet = new MonthSheet($client, $month);
        $staffing = StaffingMonth::forClient($client, $month);

        $guards = [];
        foreach ($sheet->rows as $row) {
            if ($row['worked'] < 1) {
                continue;
            }
            $e = $row['employee'];
            $guards[$e->id] ??= ['no' => employee_no($e->id), 'name' => $e->name, 'day' => 0, 'night' => 0, 'worked' => 0];
            foreach ($row['cells'] as $cells) {
                foreach ($cells as $shift => $record) {
                    if ($record->status === \App\Models\Attendance::PRESENT && isset($guards[$e->id][$shift])) {
                        $guards[$e->id][$shift]++;
                    }
                }
            }
            $guards[$e->id]['worked'] += $row['worked'];
        }
        $guards = collect($guards)->sortBy('name')->values();

        // Guard-shifts the contract asks for, and how many had a guard present.
        $required = $covered = 0;
        $gaps = [];
        foreach ($staffing['slots'] as $date => $shifts) {
            foreach ($shifts as $shift => $s) {
                $required += $s['required'];
                $covered += min($s['present'], $s['required']);
                if ($s['present'] < $s['required']) {
                    $gaps[] = ['date' => Carbon::parse($date), 'shift' => $shift, 'missing' => $s['required'] - $s['present']];
                }
            }
        }

        $account = $this->aging->forClient($client);

        $pack = [
            'invoice' => $invoice,
            'client' => $client,
            'month' => $month,
            'lines' => $invoice->invoice_data()->orderBy('id')->get(),
            'owed' => $invoice->outstandingAmount(),
            'due' => $invoice->due_date ? Carbon::parse($invoice->due_date) : null,
            'plan' => $staffing['has_plan'] ? ['day' => $staffing['required_day'], 'night' => $staffing['required_night']] : null,
            'guards' => $guards,
            'required' => $required,
            'covered' => $covered,
            'gaps' => $gaps,
            'other_owed' => $account['invoices']->where('id', '!=', $invoice->id)->values(),
            'account' => $account['totals'],
        ];

        return $pack + ['warnings' => $this->warnings($pack, $sheet)];
    }

    /** For our staff only: what to put right before the client sees it. @return list<string> */
    private function warnings(array $pack, MonthSheet $sheet): array
    {
        $out = [];
        $monthName = $pack['month']->format('F Y');
        if ($pack['invoice']->isOpening()) {
            $out[] = 'This invoice came from the old system, so there may be no attendance behind it.';
        }
        if ($pack['month']->copy()->endOfMonth()->isFuture() || $pack['month']->copy()->endOfMonth()->isToday()) {
            $out[] = "$monthName is not over yet: the attendance is incomplete.";
        }
        if ($pack['guards']->isEmpty()) {
            $out[] = "No attendance is marked for this client in $monthName, so this proves nothing yet. Mark the attendance first.";
        } elseif ($sheet->totals['unmarked'] > 0) {
            $out[] = $sheet->totals['unmarked'] . " guard-day(s) in $monthName are not marked. They count as not worked until they are.";
        }
        if ($sheet->totals['pending'] > 0) {
            $out[] = $sheet->totals['pending'] . ' sign-in(s) are waiting for review and are not counted.';
        }
        if (! $pack['plan']) {
            $out[] = 'This client has no shift plan, so the pack cannot say how many guards were agreed.';
        }
        if ($pack['guards']->isNotEmpty() && $pack['required'] > $pack['covered']) {
            $out[] = 'The client will see ' . number_format($pack['required'] - $pack['covered'])
                . ' guard-shift(s) that nobody covered. Check that the invoice allows for them.';
        }
        if (! $pack['client']->email) {
            $out[] = 'This client has no email address saved.';
        }

        return $out;
    }

    /** PDF bytes, or null when dompdf is not installed. */
    public function pdf(array $pack): ?string
    {
        return app(StatementPdf::class)->fromHtml(fn () => view('clients.proof_pack_pdf', ['pack' => $pack])->render());
    }

    public static function filename(array $pack): string
    {
        $name = trim(preg_replace('/[^A-Za-z0-9]+/', '-', $pack['client']->business_name ?: $pack['client']->name ?: 'client'), '-');

        return 'Invoice-' . preg_replace('/[^A-Za-z0-9]+/', '-', invoice_no($pack['invoice']->id)) . '-' . $name . '-' . $pack['month']->format('Y-m') . '.pdf';
    }
}
