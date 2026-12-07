<?php

namespace Modules\Shipping\Services;

use Barryvdh\DomPDF\PDF;
use Barryvdh\DomPDF\Facade\Pdf as PdfFacade;
use Illuminate\Support\Collection;
use Modules\Orders\Models\OrderPackage;
use Modules\Shipping\Models\Shipment;
use Modules\Shipping\Support\Code128;

/**
 * P4.5 — printable AWB (shipping label) and packing slip for a shipment.
 *
 * Both documents are generated from `order_packages`: a shipment that is
 * attached to a package prints that package only, so a multi-box order produces
 * one label and one packing slip per box instead of one order-wide sheet. An
 * order where items were never assigned to packages falls back to the order's
 * items, which is the state most legacy rows are still in.
 */
class ShipmentDocumentService
{
    /** 4" × 6" label, in PDF points (72 pt per inch). */
    private const AWB_PAPER = [0, 0, 288, 432];

    /**
     * Render the AWB as a 4×6 label and record that the label was printed.
     */
    public function awb(Shipment $shipment): PDF
    {
        $data = $this->documentData($shipment);

        // A scannable Code 128 of the tracking number sits on the label itself.
        $data['barcode_html'] = Code128::html((string) $data['tracking'], 34);

        $this->markLabelPrinted($data['package']);

        return PdfFacade::loadView('shipping::documents.awb', $data)
            ->setPaper(self::AWB_PAPER, 'portrait');
    }

    /**
     * Render the packing slip on A4.
     */
    public function packingSlip(Shipment $shipment): PDF
    {
        return PdfFacade::loadView('shipping::documents.packing-slip', $this->documentData($shipment))
            ->setPaper('a4');
    }

    public function awbFileName(Shipment $shipment): string
    {
        return 'AWB-' . $this->fileReference($shipment) . '.pdf';
    }

    public function packingSlipFileName(Shipment $shipment): string
    {
        return 'PACKING-SLIP-' . $this->fileReference($shipment) . '.pdf';
    }

    /**
     * The package a shipment prints for: its own package, or the order's first
     * package when the shipment was created without one.
     */
    public function packageFor(Shipment $shipment): ?OrderPackage
    {
        $shipment->loadMissing(['orderPackage', 'order.packages']);

        return $shipment->orderPackage ?: $shipment->order?->packages->first();
    }

    /**
     * Everything both templates need, resolved once so the two documents can
     * never disagree about the parcel they describe.
     *
     * @return array<string, mixed>
     */
    public function documentData(Shipment $shipment): array
    {
        $shipment->loadMissing([
            'courier',
            'warehouse',
            'vendor',
            'orderPackage.items',
            'order.items',
            'order.packages',
        ]);

        $order = $shipment->order;
        $package = $this->packageFor($shipment);
        $packages = $order?->packages ?? collect();
        $index = $package ? $packages->search(fn (OrderPackage $row) => $row->id === $package->id) : false;

        $items = $package?->items ?? collect();

        if ($items->isEmpty()) {
            $items = $order?->items ?? collect();
        }

        return [
            'shipment'       => $shipment,
            'order'          => $order,
            'package'        => $package,
            'package_number' => $package?->package_number,
            'package_index'  => $index === false ? 1 : $index + 1,
            'package_total'  => max(1, $packages->count()),
            'tracking'       => $shipment->carrier_tracking_code ?: ($shipment->tracking_number ?: $package?->tracking_number),
            'courier_name'   => $shipment->courier?->display_name
                ?: ($shipment->courier?->name ?: ($order?->shipping_carrier ?: 'Courier')),
            'sender'         => [
                'shop_name' => $shipment->vendor?->shop_name ?? config('ecommerce.store_name'),
                'name'      => $shipment->sender_name ?: ($shipment->warehouse?->contact_name ?? $shipment->warehouse?->name),
                'phone'     => $shipment->sender_phone ?: $shipment->warehouse?->contact_phone,
                'address'   => $shipment->sender_address ?: $shipment->warehouse?->full_address,
            ],
            'recipient'      => [
                'name'    => $shipment->recipient_name ?: $order?->shipping_name,
                'phone'   => $shipment->recipient_phone ?: $order?->shipping_phone,
                'email'   => $order?->shipping_email,
                'address' => $shipment->recipient_address ?: $this->formatOrderAddress($order),
            ],
            'items'          => $this->mapItems($items),
            'pieces'         => (int) $items->sum(fn ($item) => (int) $item->quantity),
            'weight'         => $package?->weight !== null ? (float) $package->weight : ($shipment->weight !== null ? (float) $shipment->weight : null),
            'dimensions'     => $package?->dimensions,
            'cod_amount'     => $this->codAmount($order),
            'notes'          => $shipment->notes ?: $package?->notes,
            'order_number'   => $order?->order_number,
            'generated_at'   => now(),
        ];
    }

    private function markLabelPrinted(?OrderPackage $package): void
    {
        if ($package && $package->label_printed_at === null) {
            $package->update(['label_printed_at' => now()]);
        }
    }

    private function fileReference(Shipment $shipment): string
    {
        $shipment->loadMissing('orderPackage');

        return $shipment->orderPackage?->package_number
            ?: ($shipment->tracking_number ?: (string) $shipment->uuid);
    }

    /**
     * @param  Collection<int, \Modules\Orders\Models\OrderItem>  $items
     * @return array<int, array{sku: ?string, name: string, variant: ?string, quantity: int}>
     */
    private function mapItems(Collection $items): array
    {
        return $items->map(fn ($item) => [
            'sku'      => $item->product_sku,
            'name'     => (string) $item->product_name,
            'variant'  => $this->formatVariant($item->variant_attributes),
            'quantity' => (int) $item->quantity,
        ])->values()->all();
    }

    private function formatVariant(mixed $attributes): ?string
    {
        if (! is_array($attributes) || $attributes === []) {
            return null;
        }

        return collect($attributes)
            ->map(fn ($value, $key) => is_scalar($value) ? "{$key}: {$value}" : null)
            ->filter()
            ->implode(', ') ?: null;
    }

    /** Cash the courier must collect: COD orders that are not paid yet. */
    private function codAmount(?object $order): float
    {
        if (! $order || $order->payment_method !== 'cod' || $order->payment_status === 'paid') {
            return 0.0;
        }

        return (float) $order->total_amount;
    }

    private function formatOrderAddress(?object $order): string
    {
        if (! $order) {
            return '';
        }

        return collect([
            $order->shipping_address_line1,
            $order->shipping_address_line2,
            $order->shipping_city,
            $order->shipping_state,
            $order->shipping_postal_code,
            $order->shipping_country,
        ])->filter()->implode(', ');
    }
}
