<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\InvoiceNotice;
use App\Support\Offices;
use App\Support\PaymentReminders;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Switch reminders on or off, see who is next, and send by WhatsApp where there is no email. */
class PaymentReminderController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
    }

    public function index()
    {
        $offices = $this->offices();
        $mine = fn ($entries) => $offices === null ? $entries
            : $entries->filter(fn ($e) => in_array((int) $e['client']->field_id, $offices, true))->values();

        return view('receivables.reminders', [
            'on' => PaymentReminders::on(),
            'since' => PaymentReminders::since(),
            'stages' => PaymentReminders::stages(),
            'canEdit' => $offices === null && Auth::user()->canDo('invoices.edit'),
            'canSend' => Auth::user()->canDo('invoices.edit'),
            'today' => $mine(PaymentReminders::due()),
            'stopped' => Client::where('payment_reminders', false)
                ->when($offices !== null, fn ($q) => $q->whereIn('field_id', $offices ?: [0]))
                ->orderByRaw('COALESCE(business_name, name)')->get(['id', 'name', 'business_name']),
            'sent' => InvoiceNotice::with(['client:id,name,business_name,field_id', 'user:id,name'])
                ->where('kind', InvoiceNotice::REMINDER)
                ->when($offices !== null, fn ($q) => $q->whereHas('client', fn ($c) => $c->whereIn('field_id', $offices ?: [0])))
                ->latest('id')->limit(50)->get(),
        ]);
    }

    public function settings(Request $request)
    {
        abort_unless($this->offices() === null, 403, 'Reminders cover every office, so head office sets them.');
        $data = $request->validate([
            'on' => ['nullable', 'boolean'],
            'stages' => ['required_with:on', 'array'],
            'stages.*' => ['integer', \Illuminate\Validation\Rule::in(array_keys(PaymentReminders::STAGES))],
        ], ['stages.required_with' => 'Tick at least one time to send reminders.']);
        $on = $request->boolean('on');
        PaymentReminders::save($on, array_map('intval', $data['stages'] ?? PaymentReminders::stages()), Auth::id());

        return back()->with('success', $on ? 'Reminders are on. They go out at 08:00, Monday to Saturday.' : 'Reminders are off.');
    }

    /** Stop or restart reminders for one client. */
    public function toggle(Client $client)
    {
        $this->authorizeClient($client);
        $client->forceFill(['payment_reminders' => ! $client->payment_reminders])->save();

        return back()->with('success', ($client->business_name ?: $client->name) . ($client->payment_reminders ? ' gets reminders again.' : ' will not get reminders.'));
    }

    /** Note that a client was reminded on WhatsApp, and open the chat with the message ready. */
    public function whatsapp(Client $client)
    {
        $this->authorizeClient($client);
        $entry = PaymentReminders::due(null, $client->id)->first();
        $url = $entry ? PaymentReminders::whatsappUrl($entry) : null;
        if (! $url) {
            return back()->with('error', $entry ? 'This client has no usable phone number.' : 'Nothing is due for this client now: they were already reminded, or have paid.');
        }
        PaymentReminders::record($entry, 'whatsapp', $client->phone_number, Auth::id());

        return redirect()->away($url);
    }

    /** null = every office. @return list<int>|null */
    private function offices(): ?array
    {
        return Auth::user()->seesEveryOffice('invoices') ? null : Offices::idsFor(Auth::user());
    }

    private function authorizeClient(Client $client): void
    {
        $offices = $this->offices();
        abort_unless($offices === null || in_array((int) $client->field_id, $offices, true), 403);
    }
}
