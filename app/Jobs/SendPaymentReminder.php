<?php

namespace App\Jobs;

use App\Mail\PaymentReminderMail;
use App\Support\PaymentReminders;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Email one client the reminders they are due. What is due is worked out again here, so a
 * payment entered since the job was queued, or a reminder already sent, stops it.
 */
class SendPaymentReminder implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public function __construct(public int $clientId)
    {
    }

    /** @return array<int, int> */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(): void
    {
        if (! PaymentReminders::on()) {
            return;
        }
        $entry = PaymentReminders::due(null, $this->clientId)->first();
        $to = $entry['client']->email ?? null;
        if (! $entry || ! $to || ! filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        Mail::to($to)->send(new PaymentReminderMail($entry));
        PaymentReminders::record($entry, 'email', $to);
    }

    public function failed(Throwable $e): void
    {
        Log::error('Payment reminder failed for client ' . $this->clientId . ': ' . $e->getMessage());
    }
}
