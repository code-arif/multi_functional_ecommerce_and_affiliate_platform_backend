<?php

namespace Modules\Shipping\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Modules\Core\Models\ActivityLog;
use Modules\Notifications\Notifications\DeliveryOtpNotification;
use Modules\Orders\Models\Order;
use Modules\Shipping\Models\Shipment;
use Throwable;

/**
 * P4.2 — Proof of delivery.
 *
 * The vendor (or a courier scan) must no longer be able to flip a shipment to
 * delivered on its own word: with `ecommerce.features.delivery_require_proof`
 * enabled, delivery requires either the customer's delivery code or an audited
 * admin override. Commission is released by the existing delivered listener, so
 * this is the gate that protects it.
 */
class DeliveryProofService
{
    public const PROOF_CUSTOMER_OTP = 'customer_otp';
    public const PROOF_ADMIN_OVERRIDE = 'admin_override';

    public const OTP_DIGITS = 6;
    public const MAX_ATTEMPTS = 5;
    public const DEFAULT_TTL_MINUTES = 30;

    public const BLOCKED_MESSAGE = 'Delivery must be confirmed by the customer delivery code or an authorised admin override.';

    public static function required(): bool
    {
        return (bool) config('ecommerce.features.delivery_require_proof', false);
    }

    /**
     * Issue a fresh delivery code for a parcel that just went out for delivery.
     * Returns the plain code (for tests / support tooling); only the hash is stored.
     */
    public function issueOtp(Shipment $shipment): ?string
    {
        if (! self::required() || $shipment->status !== Shipment::STATUS_OUT_FOR_DELIVERY) {
            return null;
        }

        $code = str_pad((string) random_int(0, 999999), self::OTP_DIGITS, '0', STR_PAD_LEFT);
        $ttl = max(1, (int) config('ecommerce.features.delivery_otp_ttl_minutes', self::DEFAULT_TTL_MINUTES));

        $shipment->forceFill([
            'delivery_otp_hash'         => Hash::make($code),
            'delivery_otp_sent_at'      => now(),
            'delivery_otp_expires_at'   => now()->addMinutes($ttl),
            'delivery_otp_attempts'     => 0,
        ])->save();

        $order = $shipment->order;

        if ($order?->user) {
            try {
                $order->user->notify(new DeliveryOtpNotification($code, $order, $ttl));
            } catch (Throwable $e) {
                // Never block a shipment status update because the code email failed.
                Log::channel('orders')->warning('Delivery code notification failed', [
                    'shipment_id' => $shipment->id,
                    'error'       => $e->getMessage(),
                ]);
            }
        }

        return $code;
    }

    /**
     * Buyer asks for a fresh code because the first one was missed or expired.
     *
     * Re-issuing also resets the attempt counter, so a buyer who exhausted the
     * tries still has a way through that is not an admin override. It is only
     * available to the order's own customer while the parcel is on its way.
     */
    public function reissueOtp(Shipment $shipment, User $customer): Shipment
    {
        abort_unless(self::required(), 422, 'Delivery confirmation by code is not enabled.');

        $order = $shipment->order;

        abort_unless($order && (int) $order->user_id === (int) $customer->id, 403, 'This shipment does not belong to you.');
        abort_if($shipment->status === Shipment::STATUS_DELIVERED, 422, 'This shipment is already delivered.');
        abort_if(
            $shipment->status !== Shipment::STATUS_OUT_FOR_DELIVERY,
            422,
            'A delivery code can only be issued while the shipment is out for delivery.'
        );

        $this->issueOtp($shipment->fresh());

        return $shipment->fresh([
            'courier',
            'vendor',
            'warehouse',
            'orderPackage',
            'order:id,uuid,order_number,status,total_amount',
            'shippingRate',
            'trackingHistories',
        ]);
    }

    /**
     * Customer confirms receipt with the code from their email.
     */
    public function confirmWithOtp(Shipment $shipment, string $otp, User $customer): Shipment
    {
        $order = $shipment->order;

        abort_unless($order && (int) $order->user_id === (int) $customer->id, 403, 'This shipment does not belong to you.');
        abort_if($shipment->status === Shipment::STATUS_DELIVERED, 422, 'This shipment is already delivered.');
        abort_if(empty($shipment->delivery_otp_hash), 422, 'No delivery code has been issued for this shipment.');
        abort_if(
            (int) $shipment->delivery_otp_attempts >= self::MAX_ATTEMPTS,
            422,
            'Too many incorrect delivery code attempts. Request a new delivery code and try again.'
        );
        abort_if(
            $shipment->delivery_otp_expires_at && $shipment->delivery_otp_expires_at->isPast(),
            422,
            'The delivery code has expired. Request a new code and try again.'
        );

        if (! Hash::check($otp, $shipment->delivery_otp_hash)) {
            $shipment->increment('delivery_otp_attempts');
            abort(422, 'The delivery code is incorrect.');
        }

        return $this->confirm(
            $shipment,
            self::PROOF_CUSTOMER_OTP,
            $customer,
            null,
            'Delivery confirmed with the customer delivery code'
        );
    }

    /**
     * Admin override: explicitly recorded with a reason so the decision is auditable.
     */
    public function confirmByAdmin(Shipment $shipment, User $admin, string $reason): Shipment
    {
        return $this->confirm(
            $shipment,
            self::PROOF_ADMIN_OVERRIDE,
            $admin,
            $reason,
            'Marked delivered by admin override: ' . $reason
        );
    }

    private function confirm(
        Shipment $shipment,
        string $proof,
        User $actor,
        ?string $note,
        string $description
    ): Shipment {
        return DB::transaction(function () use ($shipment, $proof, $actor, $note, $description) {
            $shipment->refresh();

            abort_if($shipment->status === Shipment::STATUS_DELIVERED, 422, 'This shipment is already delivered.');

            $order = $shipment->order;
            abort_unless($order, 422, 'This shipment is not linked to an order.');

            $previousStatus = $order->status;

            $order->forceFill([
                'delivery_proof'      => $proof,
                'delivery_proof_at'   => now(),
                'delivery_proof_by'   => $actor->id,
                'delivery_proof_note' => $note,
            ])->save();

            if ($proof === self::PROOF_ADMIN_OVERRIDE) {
                $this->logOverride($order, $shipment, $actor, $note, $previousStatus);
            }

            $shipment->forceFill(['delivery_otp_hash' => null])->save();

            // The order side is gated too; the proof written above is what lets it through.
            return app(ShippingService::class)->updateStatus(
                $shipment->id,
                Shipment::STATUS_DELIVERED,
                $description,
                null,
                null,
                null
            );
        });
    }

    private function logOverride(Order $order, Shipment $shipment, User $admin, ?string $note, string $previousStatus): void
    {
        try {
            ActivityLog::create([
                'user_id'      => $admin->id,
                'module'       => 'shipping',
                'action'       => 'delivery_override',
                'subject_type' => Shipment::class,
                'subject_id'   => $shipment->id,
                'old_values'   => ['order_status' => $previousStatus, 'delivery_proof' => null],
                'new_values'   => [
                    'order_number'   => $order->order_number,
                    'delivery_proof' => self::PROOF_ADMIN_OVERRIDE,
                    'reason'         => $note,
                ],
                'ip'           => request()->ip(),
                'user_agent'   => request()->userAgent(),
            ]);
        } catch (Throwable $e) {
            Log::channel('orders')->warning('Failed to write delivery override audit log', [
                'shipment_id' => $shipment->id,
                'error'       => $e->getMessage(),
            ]);
        }
    }
}
