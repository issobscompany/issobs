# Getting paid: proof packs and payment reminders

Clients pay late for three reasons: they doubt the guards were there, nobody asked, or paying is a
chore. This covers the first two.

## Proof pack

*Invoice › Proof pack* (also on *Aged receivables › client*). One document with the invoice lines, the guards
who worked that month (from the attendance sheet), shifts nobody covered, and everything else the client owes.

* Built from the records each time (`App\Services\Receipts\ProofPack`). Nothing is typed in.
* It is honest: uncovered shifts are listed for the client. The yellow box above it is for staff only, and says
  what to put right first (unmarked days, sign-ins waiting for review, no shift plan, no email).
* It shows guards' names, numbers and shift counts. Never pay, phone numbers or PINs.
* The email carries the whole pack in its body. With `composer require dompdf/dompdf`, a PDF is attached too.

## Reminders

*Receipts › Payment Reminders*. **Off until head office turns them on.**

| | |
|---|---|
| When | 3 days before the due date, on it, then 7, 14 and 30 days after; each can be unticked |
| Time | `reminders:send`, 08:00 Monday to Saturday (needs the `schedule:run` cron) |
| Grouping | one email per client per day, with every invoice due a reminder |
| Once | each invoice gets each stage once (`invoice_notices`, unique) |
| Paid | the amount is worked out from receipts as the email is sent, those awaiting approval included |
| Credit | a client whose unused credit covers what they owe is not reminded |
| Old debts | stages reached before reminders were turned on are never sent |
| Missed | a stage missed for more than 3 days (server down) is skipped |
| New invoices | left alone for 2 days, whatever the due date says |
| Read-only | nothing is sent while the subscription is locked |

No email? *WhatsApp* on the page opens the chat with the message written, and marks the client as reminded.
*Stop* turns reminders off for one client. Replies go to the invoices email in Company settings.

`php artisan reminders:send --dry-run` lists who would get one, without sending.
Seeing the page needs `invoices.view`; sending needs `invoices.edit`; only someone who sees every office can
switch reminders on or off.
