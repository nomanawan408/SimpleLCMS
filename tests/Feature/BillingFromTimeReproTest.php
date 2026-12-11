<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Matter;
use App\Models\TimeEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class BillingFromTimeReproTest extends TestCase
{
    use RefreshDatabase;

    public function test_generate_from_time_then_open_in_billing(): void
    {
        [$firm, $admin] = $this->createFirmAndAdmin();
        $matter = Matter::factory()->forFirm($firm, $admin)->create();
        $entry = TimeEntry::factory()->forMatter($matter)->forUser($admin)->create([
            'duration_minutes' => 60, 'rate' => 200.00, 'amount' => 200.00,
            'billable' => true, 'billed' => false,
        ]);

        $this->actingAsUser($admin)->post('/time/invoice', [
            'entry_ids' => [$entry->id],
            'due_date' => now()->addDays(30)->toDateString(),
        ])->assertRedirect();

        $invoice = Invoice::where('firm_id', $firm->id)->firstOrFail();

        // 1) Open the generated invoice (what the user clicks in Billing)
        $this->actingAsUser($admin)->get("/billing/{$invoice->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Billing/Show')
                ->has('invoice.lineItems', 1)
                ->where('invoice.id', $invoice->id)
            );

        // 2) Billing index (screenshot URL is /billing)
        $this->actingAsUser($admin)->get('/billing')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Billing/Index'));

        // 3) PDF download for the generated invoice
        $res = $this->actingAsUser($admin)->get("/billing/{$invoice->id}/pdf");
        $res->assertOk();
        $this->assertStringStartsWith('%PDF', $res->getContent() ?: '');
    }

}
