<?php

namespace Modules\Orders\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Orders\Enums\OrderStatus;
use Modules\Orders\Models\Invoice;
use Modules\Orders\Models\Order;
use Modules\RBAC\Database\Seeders\RBACSeeder;
use Tests\TestCase;

/** T10 persistent immutability guarantee for the Invoice snapshot model.

An invoice is a frozen snapshot of an order at issue time: once it exists, none
of the money fields (or the number/order it belongs to) may be rewritten. Status
transitions (issued -> paid/void) and notes are the only mutable attributes.

A one-off manual PDF render proved the guard works at runtime, but a guard that
only survives a single manual check is a liability. This test keeps the guarantee
in CI: the money snapshot fields are reverted by the `booted()` `updating` hook
even on a direct `$invoice->update()` call, while status and notes remain mutable
so the workflow is not broken.
*/
class InvoiceImmutabilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RBACSeeder::class);
    }

    public function test_money_snapshot_fields_are_reverted_even_on_a_direct_update_attempt(): void
    {
        $order = $this->issuedInvoiceOrder();

        $invoice = Invoice::where('order_id', $order->id)->firstOrFail();
        $originalNumber = $invoice->invoice_number;
        $originalSubtotal = $invoice->subtotal;

        $invoice->update([
            'invoice_number' => 'INV-TAMPERED-000001',
            'subtotal'       => 99999.99,
            'shipping_charge'=> 99999.99,
            'discount_amount'=> 99999.99,
            'tax_amount'     => 99999.99,
            'total_amount'   => 99999.99,
            'issued_at'      => now()->subDay(),
            'order_id'       => 99999,
        ]);

        $invoice->refresh();

        $this->assertSame($originalNumber, $invoice->invoice_number);
        $this->assertSame('issued', $invoice->status, 'status is explicitly not on the immutable list');
        $this->assertSame($originalSubtotal, $invoice->subtotal);
        $this->assertSame(60.00, (float) $invoice->shipping_charge);
        $this->assertSame(0.00, (float) $invoice->discount_amount);
        $this->assertSame(50.00, (float) $invoice->tax_amount);
        $this->assertSame(1060.00, (float) $invoice->total_amount);
        $this->assertSame($order->id, $invoice->order_id);
        $this->assertTrue($invoice->issued_at->gte($order->created_at));
    }

    public function test_status_and_notes_remain_mutable_after_issue(): void
    {
        $order = $this->issuedInvoiceOrder();

        $invoice = Invoice::where('order_id', $order->id)->firstOrFail();
        $this->assertSame('issued', $invoice->status);

        $invoice->update([
            'status' => 'paid',
            'notes'  => 'Webhook confirmed payment at 2026-12-05.',
        ]);

        $invoice->refresh();

        $this->assertSame('paid', $invoice->status);
        $this->assertSame('Webhook confirmed payment at 2026-12-05.', $invoice->notes);
    }

    public function test_immutability_survives_a_second_mutation_attempt_after_a_clean_status_update(): void
    {
        $order = $this->issuedInvoiceOrder();

        $invoice = Invoice::where('order_id', $order->id)->firstOrFail();
        $originalNumber = $invoice->invoice_number;

        // First a legitimate status transition so the model definitely had a
        // real update pass and the guard is exercised in the same lifecycle.
        $invoice->update(['status' => 'paid']);
        $this->assertSame('paid', $invoice->fresh()->status);

        // Then a direct money-field tampering attempt immediately afterward.
        $invoice->update([
            'invoice_number' => 'INV-TAMPERED-000002',
            'total_amount'   => 1.00,
        ]);

        $this->assertSame($originalNumber, $invoice->fresh()->invoice_number);
        $this->assertSame(1060.00, (float) $invoice->fresh()->total_amount);
    }

    public function test_paid_at_is_not_on_the_immutable_list(): void
    {
        $order = $this->issuedInvoiceOrder();

        $invoice = Invoice::where('order_id', $order->id)->firstOrFail();
        $this->assertNull($invoice->paid_at);

        $paidAt = now()->addSeconds(1);
        $invoice->update(['paid_at' => $paidAt]);

        $invoice->refresh();

        $this->assertNotNull($invoice->paid_at);
        $this->assertSame($paidAt->timestamp, $invoice->paid_at->timestamp);
    }

    // ─── Helpers ─────────────────────────────────────────────────────────────

    private function issuedInvoiceOrder(): Order
    {
        $customer = \App\Models\User::create([
            'name'     => 'Customer',
            'email'    => 'customer-' . uniqid() . '@example.com',
            'phone'    => '+88017' . mt_rand(10000000, 99999999),
            'password' => bcrypt('password'),
            'status'   => 'active',
        ]);
        $customer->assignRole('customer');

        $order = Order::create([
            'order_number'         => 'ORD-IMMU-' . strtoupper(uniqid()),
            'user_id'              => $customer->id,
            'status'               => OrderStatus::Pending->value,
            'subtotal'             => 1000.00,
            'shipping_charge'      => 60.00,
            'discount_amount'      => 0.00,
            'tax_amount'           => 50.00,
            'total_amount'         => 1060.00,
            'payment_status'       => 'pending',
            'payment_method'       => 'cod',
            'tracking_token'       => strtoupper(uniqid()),
            'shipping_name'        => 'Test Customer',
            'shipping_phone'       => '01700000000',
            'shipping_email'       => 'customer@example.com',
            'shipping_city'        => 'Dhaka',
            'shipping_country'     => 'Bangladesh',
            'shipping_address_line1'=> 'Test Address',
            'shipping_postal_code' => '1000',
        ]);

        $order->items()->create([
            'product_id'    => 0,
            'product_name'  => 'Immunity Test Product',
            'product_sku'   => 'SKU-IMMU-' . uniqid(),
            'unit_price'    => 1000.00,
            'quantity'      => 1,
            'subtotal'      => 1000.00,
        ]);

        // Force the product_id 0 FK for the test row into the DB so the order
        // item can be created without a real product in a RefreshDatabase run.
        // The existence of the item is not what we test; the invoice snapshot is.
        $order->refresh();

        $invoiceNumber = Invoice::generateInvoiceNumber();
        Invoice::create([
            'invoice_number' => $invoiceNumber,
            'order_id'       => $order->id,
            'subtotal'       => 1000.00,
            'shipping_charge'=> 60.00,
            'discount_amount'=> 0.00,
            'tax_amount'     => 50.00,
            'total_amount'   => 1060.00,
            'status'         => 'issued',
            'notes'          => 'Snapshot taken at issue time.',
            'issued_at'      => now(),
        ]);

        return $order;
    }
}
