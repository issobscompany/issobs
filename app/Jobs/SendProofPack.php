<?php

namespace App\Jobs;

use App\Mail\ProofPackMail;
use App\Models\Invoice;
use App\Models\InvoiceNotice;
use App\Services\Receipts\ProofPack;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/** Build and email an invoice's proof pack in the background; logged only once it has gone. */
class SendProofPack implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** @param array<int, string> $to */
    public function __construct(public int $invoiceId, public array $to, public ?string $note, public ?int $userId)
    {
    }

    /** @return array<int, int> */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(ProofPack $packs): void
    {
        $invoice = Invoice::with('client')->find($this->invoiceId);
        if (! $invoice?->client) {
            return;
        }
        $pack = $packs->build($invoice);
        Mail::to($this->to)->send(new ProofPackMail($pack, $this->note, $packs->pdf($pack)));

        InvoiceNotice::create(['invoice_id' => $invoice->id, 'client_id' => $invoice->client_id, 'kind' => InvoiceNotice::PROOF_PACK,
            'via' => 'email', 'sent_to' => implode(', ', $this->to), 'amount' => $pack['owed'], 'user_id' => $this->userId]);
        if (! $invoice->client->email) {
            $invoice->client->forceFill(['email' => $this->to[0]])->save();
        }
    }

    public function failed(Throwable $e): void
    {
        Log::error('Proof pack email failed for invoice ' . $this->invoiceId . ': ' . $e->getMessage());
    }
}
