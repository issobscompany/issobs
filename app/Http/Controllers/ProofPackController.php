<?php

namespace App\Http\Controllers;

use App\Jobs\SendProofPack;
use App\Models\Invoice;
use App\Models\InvoiceNotice;
use App\Services\Receipts\ProofPack;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** One invoice with its attendance and balance, to send to the client (docs/getting-paid.md). */
class ProofPackController extends Controller
{
    public function __construct(private ProofPack $packs)
    {
        $this->middleware('auth');
    }

    public function show(Invoice $invoice)
    {
        $this->authorizeInvoice($invoice);

        return view('clients.proof_pack', [
            'pack' => $this->packs->build($invoice),
            'sent' => InvoiceNotice::with('user:id,name')->where('invoice_id', $invoice->id)
                ->where('kind', InvoiceNotice::PROOF_PACK)->latest('id')->limit(5)->get(),
        ]);
    }

    public function pdf(Invoice $invoice)
    {
        $this->authorizeInvoice($invoice);
        $pack = $this->packs->build($invoice);
        $file = $this->packs->pdf($pack);
        if ($file === null) {
            return back()->with('warning', 'PDF download needs the dompdf package (composer require dompdf/dompdf). Use Print, then Save as PDF, meanwhile.');
        }

        return response($file, 200, ['Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . ProofPack::filename($pack) . '"']);
    }

    public function email(Request $request, Invoice $invoice)
    {
        $this->authorizeInvoice($invoice);
        $data = $request->validate(['to' => ['required', 'string', 'max:500'], 'note' => ['nullable', 'string', 'max:2000']]);
        $parts = array_values(array_filter(preg_split('/[,;\s]+/', $data['to'])));
        $to = array_values(array_filter($parts, fn ($a) => filter_var($a, FILTER_VALIDATE_EMAIL)));
        if (! $to || count($to) !== count($parts)) {
            return back()->withInput()->withErrors(['to' => 'Check the email address(es). Separate several with commas.']);
        }
        SendProofPack::dispatch($invoice->id, $to, $data['note'] ?? null, Auth::id());

        return back()->with('primary', 'Queued for ' . implode(', ', $to) . '. It is sent within a minute or two and then shows under "Sent".');
    }

    private function authorizeInvoice(Invoice $invoice): void
    {
        abort_unless($invoice->client, 404);
        $user = Auth::user();
        if (! $user->seesEveryOffice('invoices')) {
            abort_unless(in_array((int) $invoice->client->field_id, \App\Support\Offices::idsFor($user), true), 403);
        }
    }
}
