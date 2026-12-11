<?php

namespace App\Console\Commands;

use App\Models\Firm;
use App\Models\Invoice;
use App\Models\InvoiceEmail;
use App\Services\InvoiceEmailService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Queues client payment reminders for invoices that are due soon, due today
 * or overdue by 7/14/30 days.
 *
 * Opt-in per firm (`firms.invoice_reminders_enabled`) so a deploy can never
 * start emailing real clients without the firm asking for it. Dedupe is per
 * invoice + milestone: once a milestone has been queued it is never sent
 * again, and only the most severe milestone reached on a given day is sent
 * (so a 40-day-old invoice gets the 30-day reminder, not three at once).
 */
class SendInvoiceReminders extends Command
{
    protected $signature = 'app:send-invoice-reminders';

    protected $description = 'Queue client payment reminders for due and overdue invoices';

    public function handle(InvoiceEmailService $service): int
    {
        $today = Carbon::today();
        $queued = 0;
        $skipped = 0;

        Firm::where('invoice_reminders_enabled', true)
            ->orderBy('id')
            ->each(function (Firm $firm) use ($service, $today, &$queued, &$skipped) {
                Invoice::acrossAllFirms()
                    ->where('firm_id', $firm->id)
                    ->whereIn('status', ['sent', 'partial'])
                    ->whereNotNull('due_date')
                    ->withSum('payments as paid_total', 'amount')
                    ->with(['matter.contacts', 'emails'])
                    ->lazy(200)
                    ->each(function (Invoice $invoice) use ($service, $today, &$queued, &$skipped) {
                        $outstanding = round((float) $invoice->total - (float) ($invoice->paid_total ?? 0), 2);

                        if ($outstanding <= 0.01) {
                            return;
                        }

                        $type = $this->milestoneFor($invoice, $today);
                        if (! $type) {
                            return;
                        }

                        if ($invoice->emails->contains(fn (InvoiceEmail $email) => $email->type === $type
                            && ($email->status === InvoiceEmail::STATUS_SENT
                                || ($email->status === InvoiceEmail::STATUS_QUEUED
                                    && $email->created_at?->gt(now()->subDay()))))) {
                            $skipped++;

                            return;
                        }

                        $contact = $invoice->emailableClientContact();
                        if (! $contact) {
                            $skipped++;

                            return;
                        }

                        // A queued row older than a day means the queue
                        // stalled. Retire it before queueing a replacement so
                        // a worker that catches up later cannot deliver the
                        // same milestone twice.
                        $staleIds = $invoice->emails
                            ->filter(fn (InvoiceEmail $email) => $email->type === $type
                                && $email->status === InvoiceEmail::STATUS_QUEUED
                                && $email->created_at?->lte(now()->subDay()))
                            ->pluck('id');

                        if ($staleIds->isNotEmpty()) {
                            InvoiceEmail::acrossAllFirms()
                                ->whereIn('id', $staleIds)
                                ->update([
                                    'status' => InvoiceEmail::STATUS_FAILED,
                                    'last_error' => 'Superseded by a newer reminder after the queue stalled.',
                                ]);
                        }

                        $email = $service->queue(
                            $invoice,
                            $type,
                            $contact->invoiceEmail(),
                            $contact->invoiceName(),
                        );

                        try {
                            $service->dispatch($email);
                            $queued++;
                        } catch (Throwable $e) {
                            report($e);
                            $skipped++;
                        }
                    });
            });

        $this->info("Queued {$queued} invoice reminder(s); skipped {$skipped}.");

        return self::SUCCESS;
    }

    private function milestoneFor(Invoice $invoice, Carbon $today): ?string
    {
        $due = $invoice->due_date?->copy()->startOfDay();

        if (! $due) {
            return null;
        }

        $daysUntilDue = (int) $today->diffInDays($due, false);

        if ($daysUntilDue < 0) {
            $daysOverdue = abs($daysUntilDue);

            return match (true) {
                $daysOverdue >= 30 => InvoiceEmail::TYPE_REMINDER_OVERDUE_30,
                $daysOverdue >= 14 => InvoiceEmail::TYPE_REMINDER_OVERDUE_14,
                $daysOverdue >= 7 => InvoiceEmail::TYPE_REMINDER_OVERDUE_7,
                default => null,
            };
        }

        return match (true) {
            $daysUntilDue === 0 => InvoiceEmail::TYPE_REMINDER_DUE_TODAY,
            $daysUntilDue <= 7 => InvoiceEmail::TYPE_REMINDER_DUE_SOON,
            default => null,
        };
    }
}
