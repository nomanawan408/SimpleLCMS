<?php

namespace Tests\Feature;

use App\Mail\PaymentReceiptMail;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\InvoiceEmail;
use App\Models\Matter;
use App\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class PaymentReceiptTest extends TestCase
{
    use RefreshDatabase;

    private function world(bool $withEmailContact = true): array
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();

        if ($withEmailContact) {
            $contact = Contact::factory()->create([
                'firm_id' => $firm->id, 'first_name' => 'Ada', 'last_name' => 'Lovelace',
                'email' => 'ada@example.com',
            ]);
            $matter->contacts()->attach($contact->id, ['role' => 'client']);
        }

        $invoice = Invoice::factory()->sent()->forMatter($matter)->create([
            'subtotal' => 200, 'vat_rate' => 0, 'vat_amount' => 0, 'total' => 200, 'discount_amount' => 0,
        ]);

        return [$firm, $admin, $invoice];
    }

    public function test_recording_full_payment_emails_acknowledgement_receipt(): void
    {
        Mail::fake();
        [$firm, $admin, $invoice] = $this->world();

        $this->actingAsUser($admin)->post("/billing/{$invoice->id}/payments", [
            'amount' => 200,
            'method' => 'bank_transfer',
            'paid_at' => now()->toDateString(),
        ])->assertRedirect()->assertSessionHas('success', fn ($m) => str_contains($m, 'Receipt emailed to ada@example.com'));

        $this->assertSame('paid', $invoice->fresh()->status);

        $payment = Payment::where('invoice_id', $invoice->id)->firstOrFail();
        $log = InvoiceEmail::where('invoice_id', $invoice->id)->firstOrFail();
        $this->assertSame(InvoiceEmail::TYPE_PAYMENT_RECEIPT, $log->type);
        $this->assertSame($payment->id, $log->payment_id);
        $this->assertSame('ada@example.com', $log->recipient_email);
        $this->assertSame(InvoiceEmail::STATUS_SENT, $log->status, (string) $log->last_error);
        $this->assertStringContainsString('Payment received for invoice', $log->subject);

        Mail::assertSent(PaymentReceiptMail::class, 1);

        $html = (new PaymentReceiptMail($invoice->fresh(), $firm, 'Ada Lovelace', 'ada@example.com', $payment))->render();
        $this->assertStringContainsString('£200.00', $html);
        $this->assertStringContainsString('Bank Transfer', $html);
        $this->assertStringContainsString('This invoice is now paid in full.', $html);
        $this->assertStringContainsString('OUTSTANDING', $html);
        $this->assertStringNotContainsString('#006B64', $html);
    }

    public function test_partial_payment_receipt_shows_balance_outstanding(): void
    {
        Mail::fake();
        [$firm, $admin, $invoice] = $this->world();

        $this->actingAsUser($admin)->post("/billing/{$invoice->id}/payments", [
            'amount' => 50,
            'method' => 'cash',
            'paid_at' => now()->toDateString(),
        ])->assertRedirect();

        $this->assertSame('partial', $invoice->fresh()->status);
        Mail::assertSent(PaymentReceiptMail::class, 1);

        $payment = Payment::where('invoice_id', $invoice->id)->firstOrFail();
        $html = (new PaymentReceiptMail($invoice->fresh(), $firm, 'Ada Lovelace', 'ada@example.com', $payment))->render();
        $this->assertStringContainsString('£50.00', $html);
        $this->assertStringContainsString('Cash', $html);
        $this->assertStringContainsString('£150.00', $html);
        $this->assertStringNotContainsString('now paid in full', $html);
    }

    public function test_payment_without_client_email_records_without_receipt(): void
    {
        Mail::fake();
        [$firm, $admin, $invoice] = $this->world(withEmailContact: false);

        $this->actingAsUser($admin)->post("/billing/{$invoice->id}/payments", [
            'amount' => 200,
            'method' => 'bank_transfer',
            'paid_at' => now()->toDateString(),
        ])->assertRedirect()->assertSessionHas('success', 'Payment recorded successfully.');

        $this->assertSame('paid', $invoice->fresh()->status);
        $this->assertDatabaseCount('invoice_emails', 0);
        Mail::assertNothingSent();
    }
}
