<?php

namespace Modules\Finance\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Finance\Models\PaymentReconciliationMismatch as Mismatch;
use Modules\Finance\Models\PaymentReconciliationRun as Run;
use Modules\Orders\Models\Order;
use Modules\Payments\Models\Payment;
use Tests\TestCase;

/**
 * T9 — `finance:reconcile` compares a provider settlement export with the
 * payments this application recorded, stores the run and every disagreement,
 * and exits non-zero when anything needs finance review.
 */
class PaymentReconciliationCommandTest extends TestCase
{
    use RefreshDatabase;

    private string $today;

    protected function setUp(): void
    {
        parent::setUp();

        $this->today = now()->toDateString();
    }

    public function test_a_matching_settlement_reconciles_and_exits_zero(): void
    {
        $this->paidPayment('BANK-1001', 100.00);
        $this->paidPayment('BANK-1002', 250.50, 'USD');

        $file = $this->csv([
            ['BANK-1001', '100.00', 'BDT'],
            ['BANK-1002', '250.50', 'USD'],
        ]);

        $this->artisan('finance:reconcile', ['--date' => $this->today, '--file' => $file])
            ->expectsOutputToContain('Settlement reconciles with recorded payments.')
            ->assertExitCode(0);

        $run = Run::firstOrFail();
        $this->assertSame(Run::STATUS_BALANCED, $run->status);
        $this->assertSame(2, $run->provider_rows);
        $this->assertSame(2, $run->app_rows);
        $this->assertSame(2, $run->matched_rows);
        $this->assertSame(0, $run->mismatch_count);
        $this->assertSame(0, Mismatch::count());
    }

    public function test_an_amount_drift_is_recorded_and_exits_non_zero(): void
    {
        $this->paidPayment('BANK-2001', 100.00);

        $file = $this->csv([['BANK-2001', '90.00', 'BDT']]);

        $this->artisan('finance:reconcile', ['--date' => $this->today, '--file' => $file])
            ->expectsOutputToContain('mismatch(es) need finance review')
            ->assertExitCode(1);

        $run = Run::firstOrFail();
        $this->assertSame(Run::STATUS_MISMATCHED, $run->status);
        $this->assertSame(1, $run->mismatch_count);
        $this->assertSame(0, $run->matched_rows);

        $mismatch = Mismatch::firstOrFail();
        $this->assertSame(Mismatch::TYPE_AMOUNT_MISMATCH, $mismatch->type);
        $this->assertSame('BANK-2001', $mismatch->provider_transaction_id);
        $this->assertEquals(90.00, (float) $mismatch->provider_amount);
        $this->assertEquals(100.00, (float) $mismatch->app_amount);
        $this->assertEquals(-10.00, (float) $mismatch->details['difference']);
        $this->assertNull($mismatch->resolved_at);
    }

    public function test_rows_missing_on_either_side_and_duplicates_are_all_recorded(): void
    {
        $this->paidPayment('BANK-3001', 100.00);   // missing from the report
        $this->paidPayment('BANK-3002', 200.00);   // reported twice

        $file = $this->csv([
            ['BANK-3002', '200.00', 'BDT'],
            ['BANK-3002', '200.00', 'BDT'],
            ['BANK-9999', '75.00', 'BDT'],          // we never recorded this
        ]);

        $this->artisan('finance:reconcile', ['--date' => $this->today, '--file' => $file])
            ->assertExitCode(1);

        $types = Mismatch::orderBy('id')->pluck('type')->all();

        $this->assertSame([
            Mismatch::TYPE_DUPLICATE_PROVIDER_ROW,
            Mismatch::TYPE_MISSING_IN_APP,
            Mismatch::TYPE_MISSING_AT_PROVIDER,
        ], $types);

        $missingAtProvider = Mismatch::where('type', Mismatch::TYPE_MISSING_AT_PROVIDER)->firstOrFail();
        $this->assertSame('BANK-3001', $missingAtProvider->provider_transaction_id);
        $this->assertEquals(100.00, (float) $missingAtProvider->app_amount);
    }

    public function test_a_currency_difference_is_its_own_mismatch(): void
    {
        $this->paidPayment('BANK-4001', 100.00, 'BDT');

        $file = $this->csv([['BANK-4001', '100.00', 'USD']]);

        $this->artisan('finance:reconcile', ['--date' => $this->today, '--file' => $file])
            ->assertExitCode(1);

        $mismatch = Mismatch::where('type', Mismatch::TYPE_CURRENCY_MISMATCH)->firstOrFail();
        $this->assertSame('USD', $mismatch->provider_currency);
        $this->assertSame('BDT', $mismatch->app_currency);
    }

    public function test_a_csv_without_a_transaction_column_fails_without_recording_a_run(): void
    {
        $file = $this->csv([['100.00', 'BDT']], ['total', 'currency']);

        $this->artisan('finance:reconcile', ['--date' => $this->today, '--file' => $file])
            ->expectsOutputToContain('no transaction id column')
            ->assertExitCode(1);

        $this->assertSame(0, Run::count());
    }

    public function test_a_missing_scheduled_file_is_a_no_op_but_an_explicit_one_fails(): void
    {
        $this->artisan('finance:reconcile', ['--date' => $this->today])
            ->expectsOutputToContain('nothing to reconcile')
            ->assertExitCode(0);

        $this->artisan('finance:reconcile', ['--date' => $this->today, '--file' => '/tmp/does-not-exist-9f2.csv'])
            ->expectsOutputToContain('Settlement file not found')
            ->assertExitCode(1);

        $this->assertSame(0, Run::count());
    }

    public function test_common_header_aliases_are_understood(): void
    {
        $this->paidPayment('TXN-5001', 42.00);

        $file = $this->csv([['TXN-5001', '42.00', 'BDT']], ['tran_id', 'settled_amount', 'currency_type']);

        $this->artisan('finance:reconcile', ['--date' => $this->today, '--file' => $file])
            ->assertExitCode(0);

        $this->assertSame(1, Run::firstOrFail()->matched_rows);
    }

    private function paidPayment(string $transactionId, float $amount, string $currency = 'BDT'): Payment
    {
        $order = Order::create([
            'order_number'           => 'ORD-RC-' . $transactionId,
            'subtotal'               => $amount,
            'tax_amount'             => 0,
            'shipping_charge'        => 0,
            'total_amount'           => $amount,
            'status'                 => 'pending',
            'payment_method'         => 'sslcommerz',
            'payment_status'         => 'paid',
            'tracking_token'         => 'tok-' . strtolower($transactionId),
            'shipping_name'          => 'Recon Buyer',
            'shipping_phone'         => '01911000009',
            'shipping_address_line1' => 'House 9, Gulshan',
            'shipping_city'          => 'Dhaka',
            'shipping_country'       => 'Bangladesh',
        ]);

        return Payment::create([
            'order_id'         => $order->id,
            'transaction_id'   => $transactionId,
            'gateway'          => 'sslcommerz',
            'payment_method'   => 'sslcommerz',
            'amount'           => $amount,
            'fee'              => 0,
            'net'              => $amount,
            'currency'         => $currency,
            'status'           => 'completed',
            'payment_status'   => 'paid',
            'gateway_response' => [],
            'paid_at'          => now(),
        ]);
    }

    /**
     * @param  array<int, array<int, string>>  $rows
     * @param  array<int, string>  $header
     */
    private function csv(array $rows, array $header = ['transaction_id', 'amount', 'currency']): string
    {
        $path = tempnam(sys_get_temp_dir(), 'settlement-') . '.csv';
        $handle = fopen($path, 'wb');
        fputcsv($handle, $header);

        foreach ($rows as $row) {
            fputcsv($handle, $row);
        }

        fclose($handle);

        return $path;
    }
}
