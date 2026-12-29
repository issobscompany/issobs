<?php

namespace App\Mail;

use App\Services\Receipts\ProofPack;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Invoice, attendance and balance for one month: in the body, and as a PDF when dompdf is installed. */
class ProofPackMail extends Mailable
{
    use Queueable;

    public function __construct(public array $pack, public ?string $note = null, public ?string $pdf = null)
    {
    }

    public function envelope(): Envelope
    {
        $reply = company('invoice_email') ?: company('email');

        return new Envelope(
            from: new Address(config('mail.from.address'), company('legal_name') ?: config('mail.from.name')),
            replyTo: $reply ? [new Address($reply)] : [],
            subject: 'Invoice ' . invoice_no($this->pack['invoice']->id) . ' and attendance for ' . $this->pack['month']->format('F Y'),
        );
    }

    public function content(): Content
    {
        return new Content(view: 'emails.proof_pack', with: ['pack' => $this->pack, 'note' => $this->note, 'attached' => $this->pdf !== null]);
    }

    public function attachments(): array
    {
        return $this->pdf ? [Attachment::fromData(fn () => $this->pdf, ProofPack::filename($this->pack))->withMime('application/pdf')] : [];
    }
}
