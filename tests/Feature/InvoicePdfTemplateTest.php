<?php

namespace Tests\Feature;

use App\Mail\InvoiceMail;
use App\Mail\InvoiceReminderMail;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\InvoiceEmail;
use App\Models\Matter;
use App\Support\InvoicePdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class InvoicePdfTemplateTest extends TestCase
{
    use RefreshDatabase;

    private function clientWorld(array $firmAttrs = []): array
    {
        [$firm, $admin] = $this->createFirmAndAdmin(array_merge([
            'name' => 'Godwin Austen Solicitors',
            'address_line1' => '123 High Street',
            'address_line2' => '527 Moseley Road',
            'city' => 'London',
            'postcode' => 'EC1A 1BB',
            'phone' => '+44 20 7946 0958',
            'email' => 'admin@demolawfirm.co.uk',
            'company_number' => '16580461',
            'sra_number' => '8008658',
            'bank_name' => 'Metro',
            'bank_sort_code' => '23-05-80',
            'bank_account_number' => '55072027',
            'bank_account_name' => 'Godwin-Austen Ltd',
            'bank_swift_code' => 'MYMBGB2L',
            'bank_iban' => 'GB78MYMB23058055072027',
        ], $firmAttrs));

        $contact = Contact::factory()->create([
            'firm_id' => $firm->id,
            'first_name' => 'abcdd',
            'last_name' => '',
            'address' => ['line1' => '45 Oak Lane', 'city' => 'London', 'postcode' => 'SW1A 1AA'],
        ]);

        $matter = Matter::factory()->forFirm($firm, $admin)->create([
            'name' => 'Tanya Mcguire',
            'matter_number' => '20262002-JS-01000',
        ]);
        $matter->contacts()->attach($contact->id, ['role' => 'client']);

        $invoice = Invoice::factory()->forMatter($matter)->create([
            'invoice_number' => 'INV-2026-0003',
            'status' => 'draft',
            'subtotal' => 20,
            'vat_rate' => 0,
            'vat_amount' => 0,
            'total' => 20,
            'discount_amount' => 0,
            'due_date' => now()->addDays(30)->toDateString(), // present, but template must not print it
            'sent_at' => now(),
        ]);
        $invoice->forceFill(['created_at' => Carbon::parse('2026-10-08 10:00:00')])->save();
        $invoice->lineItems()->create([
            'description' => 'Legal services — Admin User (0:04)',
            'quantity' => 0.07,
            'unit_rate' => 250,
            'amount' => 20,
            'vat_amount' => 0,
            'type' => 'time',
        ]);

        return [$firm, $invoice->fresh()];
    }

    public function test_pdf_template_matches_client_layout(): void
    {
        [$firm, $invoice] = $this->clientWorld();

        $html = view('invoices.pdf', InvoicePdf::viewData($invoice, $firm))->render();

        // Header: invoice/date only — no DUE line even though due_date is set
        $this->assertStringContainsString('INV-2026-0003', $html);
        $this->assertStringContainsString('08.10.2026', $html);
        $this->assertStringNotContainsString('DUE:', $html);

        // Items header + totals: HOURS column, TOTAL only (no Subtotal row at 0% VAT)
        $this->assertStringContainsString('>Hours<', $html);
        $this->assertStringNotContainsString('Qty / Hours', $html);
        $this->assertStringNotContainsString('Subtotal', $html);
        $this->assertStringContainsString('TOTAL', $html);

        // Terms always read as on the client template
        $this->assertStringContainsString('Payment due on receipt of invoice', $html);
        $this->assertStringNotContainsString('Payment due by', $html);

        // Legal footer sentence composed from the firm record
        $this->assertStringContainsString('Godwin Austen Solicitors is a trading style of Godwin-Austen Ltd', $html);
        $this->assertStringContainsString('company registration number 16580461', $html);
        $this->assertStringContainsString('authorisation number 8008658', $html);

        // Static sections — greeting/intro, bank block and sign-off now sit
        // on page 1 (mirroring the email), assessment + signature on page 2
        $this->assertStringContainsString('Delivered via email', $html);
        $this->assertStringContainsString('Dear abcdd,', $html);
        $this->assertStringContainsString('Please find attached invoice', $html);
        $this->assertStringContainsString('Please make bank transfers to (preferred):', $html);
        $this->assertStringContainsString('Bank Name: Metro', $html);
        $this->assertStringContainsString('IMPORTANT', $html);
        $this->assertStringContainsString('Kind regards,', $html);
        $this->assertStringContainsString('Detailed Assessment by the Court', $html);
        $this->assertStringContainsString('Signed:', $html);

        // Bank block appears before the legal footer band (page-1 order)
        $this->assertLessThan(
            strpos($html, 'trading style of'),
            strpos($html, 'Bank Name: Metro'),
        );

        // Custom message (from the email send form) renders in the PDF too
        $withMessage = view('invoices.pdf', InvoicePdf::viewData($invoice, $firm, 'Pay by Friday please.'))->render();
        $this->assertStringContainsString('Pay by Friday please.', $withMessage);
        $this->assertStringNotContainsString('Pay by Friday please.', $html);

        // And it renders to a real PDF
        $this->assertStringStartsWith('%PDF', InvoicePdf::output($invoice, $firm));
    }

    public function test_email_templates_use_the_new_design(): void
    {
        [$firm, $invoice] = $this->clientWorld();
        $invoice->load(['matter.contacts', 'lineItems', 'firm']);

        $invoiceHtml = (new InvoiceMail($invoice, $firm, 'abcdd', 'ada@example.com', 'Please pay by bank transfer.'))->render();
        $reminderHtml = (new InvoiceReminderMail($invoice, $firm, 'abcdd', 'ada@example.com', InvoiceEmail::TYPE_REMINDER_OVERDUE_7))->render();

        foreach ([$invoiceHtml, $reminderHtml] as $html) {
            // New client design
            $this->assertStringContainsString('#b02a30', $html);
            $this->assertStringContainsString('>INVOICE<', $html);
            $this->assertStringContainsString('Delivered via email', $html);
            $this->assertStringContainsString('Payment due on receipt of invoice', $html);
            $this->assertStringContainsString('trading style of Godwin-Austen Ltd', $html);
            $this->assertStringContainsString('#e3bcbc', $html);

            // Old teal design must be gone
            $this->assertStringNotContainsString('#006B64', $html);
            $this->assertStringNotContainsString('linear-gradient', $html);
            $this->assertStringNotContainsString('Due Date', $html);
            $this->assertStringNotContainsString('Payment by Bank Transfer', $html);
        }

        // Invoice email mirrors the PDF items/totals exactly
        $this->assertStringContainsString('>Hours<', $invoiceHtml);
        $this->assertStringContainsString('0.07', $invoiceHtml);
        $this->assertStringContainsString('£250.00', $invoiceHtml);
        $this->assertStringContainsString('>TOTAL<', $invoiceHtml);
        $this->assertStringNotContainsString('Subtotal', $invoiceHtml);
        $this->assertStringNotContainsString('Qty / Hours', $invoiceHtml);
        $this->assertStringContainsString('Please pay by bank transfer.', $invoiceHtml);

        // Reminder keeps its overdue wording in the new frame; with nothing
        // paid yet the amount row is labelled TOTAL (as in the PDF).
        $this->assertStringContainsString('days overdue', $reminderHtml);
        $this->assertStringContainsString('>TOTAL<', $reminderHtml);
        $this->assertStringContainsString('£20.00', $reminderHtml);
    }
}
