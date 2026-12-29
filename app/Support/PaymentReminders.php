<?php

namespace App\Support;

use App\Models\Client;
use App\Models\InvoiceNotice;
use App\Models\Receipt;
use App\Services\Receipts\ReceivablesAging;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Automatic payment reminders (docs/getting-paid.md). Off until someone turns them on.
 *
 * A reminder goes out at each stage, counted in days from an invoice's due date. Each invoice
 * gets each stage once, and everything a client is due that morning goes in one message.
 * What is owed is worked out from receipts at the moment of sending, so a client who has paid
 * (even if head office has not approved the receipt yet) is not reminded.
 *
 * Turning reminders on never writes to clients about old stages: only stages reached on or
 * after that day count. Older debts are chased with statements and proof packs.
 */
final class PaymentReminders
{
    /** Days from the due date => [label, tone]. */
    public const STAGES = [
        -3 => ['3 days before it is due', 'early'],
        0 => ['On the due date', 'due'],
        7 => ['7 days overdue', 'late'],
        14 => ['14 days overdue', 'late'],
        30 => ['30 days overdue', 'final'],
    ];

    /** A stage missed for longer than this (server down, Sunday) is skipped, not sent late. */
    private const CATCH_UP_DAYS = 3;

    /** Leave a new invoice alone this long, whatever its due date says. */
    private const NEW_INVOICE_DAYS = 2;

    public static function on(): bool
    {
        return Company::get('reminders_on') === '1';
    }

    /** @return list<int> */
    public static function stages(): array
    {
        $saved = Company::get('reminders_stages');
        if ($saved === '') {
            return array_keys(self::STAGES);
        }

        return array_values(array_filter(array_keys(self::STAGES), fn ($s) => in_array((string) $s, explode(',', $saved), true)));
    }

    /** @param list<int> $stages */
    public static function save(bool $on, array $stages, ?int $userId): void
    {
        $values = ['reminders_on' => $on ? '1' : '0', 'reminders_stages' => implode(',', $stages)];
        if ($on && ! self::on()) {
            $values['reminders_since'] = now()->toDateString();
        }
        Company::save($values, $userId);
    }

    public static function since(): ?Carbon
    {
        $since = Company::get('reminders_since');

        return $since === '' ? null : Carbon::parse($since)->startOfDay();
    }

    /**
     * Who is due a reminder on a day: one entry per client.
     *
     * @return Collection<int, array{client: Client, invoices: Collection, total: float, tone: string}>
     */
    public static function due(?Carbon $day = null, ?int $clientId = null): Collection
    {
        $day = ($day ?? now())->copy()->startOfDay();
        $stages = self::stages();
        if (! $stages) {
            return collect();
        }
        $floor = $day->copy()->subDays(self::CATCH_UP_DAYS);
        if ($since = self::since()) {
            $floor = $floor->max($since);
        }

        $open = app(ReceivablesAging::class)->open($clientId);
        if ($open->isEmpty()) {
            return collect();
        }
        $sent = InvoiceNotice::where('kind', InvoiceNotice::REMINDER)
            ->when($clientId, fn ($q) => $q->where('client_id', $clientId))
            ->get(['invoice_id', 'stage'])->mapWithKeys(fn ($n) => [$n->invoice_id . '|' . $n->stage => true]);
        $credit = Receipt::where('unapplied_amount', '>', 0)
            ->when($clientId, fn ($q) => $q->where('client_id', $clientId))
            ->selectRaw('client_id, SUM(unapplied_amount) as credit')->groupBy('client_id')->pluck('credit', 'client_id');

        $byClient = [];
        foreach ($open->groupBy('client_id') as $id => $invoices) {
            // Their own money, not yet applied, already covers what they owe.
            if ($invoices->sum('owed') - (float) ($credit[$id] ?? 0) < 0.01) {
                continue;
            }
            foreach ($invoices as $inv) {
                if ($inv->created_at && Carbon::parse($inv->created_at)->startOfDay()->diffInDays($day, false) < self::NEW_INVOICE_DAYS) {
                    continue;
                }
                $days = (int) round($inv->due->diffInDays($day, false));
                $reached = array_filter($stages, fn ($s) => $s <= $days);
                if (! $reached) {
                    continue;
                }
                $stage = max($reached);
                if ($inv->due->copy()->addDays($stage)->lt($floor) || isset($sent[$inv->id . '|' . $stage])) {
                    continue;
                }
                $inv->stage = $stage;
                $inv->days = $days;
                $byClient[$id][] = $inv;
            }
        }
        if (! $byClient) {
            return collect();
        }

        return Client::whereIn('id', array_keys($byClient))->where('payment_reminders', true)
            ->orderByRaw('COALESCE(business_name, name)')->get()
            ->map(function (Client $c) use ($byClient) {
                $invoices = collect($byClient[$c->id])->sortBy(fn ($i) => $i->due->timestamp)->values();

                return ['client' => $c, 'invoices' => $invoices, 'total' => round($invoices->sum('owed'), 2),
                    'tone' => self::STAGES[$invoices->max('stage')][1]];
            })->values();
    }

    /** Remember what was sent, so the same stage never goes twice. */
    public static function record(array $entry, string $via, ?string $to, ?int $userId = null): void
    {
        foreach ($entry['invoices'] as $inv) {
            InvoiceNotice::firstOrCreate(
                ['invoice_id' => $inv->id, 'kind' => InvoiceNotice::REMINDER, 'stage' => $inv->stage],
                ['client_id' => $entry['client']->id, 'via' => $via, 'sent_to' => $to, 'amount' => $inv->owed, 'user_id' => $userId],
            );
        }
    }

    public static function subject(array $entry): string
    {
        $who = company('short_name') ?: company('legal_name') ?: config('app.name');
        $n = $entry['invoices']->count();
        $what = $n === 1 ? 'Invoice ' . invoice_no($entry['invoices'][0]->id) : "$n invoices";

        return $who . ': ' . $what . match ($entry['tone']) {
            'early' => ($n === 1 ? ' is' : ' are') . ' due soon',
            'due' => ($n === 1 ? ' is' : ' are') . ' due for payment',
            default => ($n === 1 ? ' is' : ' are') . ' overdue',
        };
    }

    /** The opening sentence, by how late the client is. */
    public static function opening(array $entry): string
    {
        $one = $entry['invoices']->count() === 1;

        return match ($entry['tone']) {
            'early' => 'This is a friendly note that the invoice' . ($one ? '' : 's') . ' below will be due soon.',
            'due' => 'The invoice' . ($one ? '' : 's') . ' below ' . ($one ? 'is' : 'are') . ' due for payment.',
            'late' => 'Our records show that payment is late on the account below. Please let us know the date we can expect it.',
            default => 'Payment on the account below is now seriously overdue. Please pay, or call us this week to agree a date.',
        };
    }

    /** The same reminder as a WhatsApp message. */
    public static function text(array $entry): string
    {
        $lines = $entry['invoices']->map(fn ($i) => '- ' . invoice_no($i->id) . ' (' . Carbon::parse($i->invoice_month)->format('M Y') . '): GHS '
            . number_format($i->owed, 2) . ', due ' . $i->due->format('j M Y'))->implode("\n");
        $momo = company('momo_number') ? "\n\nMoMo: " . company('momo_number') . (company('momo_name') ? ' (' . company('momo_name') . ')' : '') : '';

        return 'Good day ' . ($entry['client']->name ?: '') . ".\n\n" . self::opening($entry) . "\n\n" . $lines
            . ($entry['invoices']->count() > 1 ? "\nTotal: GHS " . number_format($entry['total'], 2) : '') . $momo
            . "\n\nIf you have already paid, please send us the proof and we will update your account.\n\n"
            . (company('legal_name') ?: config('app.name'));
    }

    /** wa.me link to the client's phone, or null when there is no usable number. */
    public static function whatsappUrl(array $entry): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $entry['client']->phone_number);
        $digits = str_starts_with($digits, '00') ? substr($digits, 2) : $digits;
        $intl = str_starts_with($digits, '0') ? '233' . substr($digits, 1) : $digits;

        return strlen($intl) < 11 ? null : 'https://wa.me/' . $intl . '?text=' . rawurlencode(self::text($entry));
    }
}
