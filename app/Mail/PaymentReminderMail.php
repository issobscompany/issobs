<?php

namespace App\Mail;

use App\Support\PaymentReminders;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Reminder for the invoices a client is due to pay. Replies go to the company's invoices address. */
class PaymentReminderMail extends Mailable
{
    use Queueable;

    public function __construct(public array $entry)
    {
    }

    public function envelope(): Envelope
    {
        $reply = company('invoice_email') ?: company('email');

        return new Envelope(
            from: new Address(config('mail.from.address'), company('legal_name') ?: config('mail.from.name')),
            replyTo: $reply ? [new Address($reply)] : [],
            subject: PaymentReminders::subject($this->entry),
        );
    }

    public function content(): Content
    {
        return new Content(view: 'emails.payment_reminder', with: ['entry' => $this->entry, 'opening' => PaymentReminders::opening($this->entry)]);
    }
}
