<?php

namespace Modules\Orders\Enums;

/**
 * Single source of truth for Daraz/Amazon-style marketplace order lifecycle.
 *
 * pending → confirmed → processing (packing) → ready_to_ship → shipped → out_for_delivery → delivered
 *     └→ cancelled   └→ cancelled             └→ cancelled     ├→ failed_delivery → returned
 *                                                               └→ refunded
 */
enum OrderStatus: string
{
    case Pending = 'pending';
    case Confirmed = 'confirmed';
    case Processing = 'processing';
    case ReadyToShip = 'ready_to_ship';
    case Shipped = 'shipped';
    case OutForDelivery = 'out_for_delivery';
    case Delivered = 'delivered';
    case FailedDelivery = 'failed_delivery';
    case Returned = 'returned';
    case Cancelled = 'cancelled';
    case Refunded = 'refunded';

    public function label(): string
    {
        return match ($this) {
            self::Pending        => 'Pending',
            self::Confirmed      => 'Confirmed',
            self::Processing     => 'Packing / Processing',
            self::ReadyToShip    => 'Ready to Ship',
            self::Shipped        => 'Shipped',
            self::OutForDelivery => 'Out for Delivery',
            self::Delivered      => 'Delivered',
            self::FailedDelivery => 'Failed Delivery',
            self::Returned       => 'Returned',
            self::Cancelled      => 'Cancelled',
            self::Refunded       => 'Refunded',
        };
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    public static function labels(): array
    {
        $map = [];
        foreach (self::cases() as $case) {
            $map[$case->value] = $case->label();
        }

        return $map;
    }

    public static function fromValue(?string $value): ?self
    {
        if (! $value) {
            return null;
        }

        return self::tryFrom($value);
    }

    /**
     * Allowed next states for a given state.
     *
     * @return OrderStatus[]
     */
    public static function transitionsFor(OrderStatus $from): array
    {
        return match ($from) {
            self::Pending => [
                self::Confirmed,
                self::Processing,
                self::ReadyToShip,
                self::Cancelled,
            ],
            self::Confirmed => [
                self::Processing,
                self::ReadyToShip,
                self::Shipped,
                self::Cancelled,
            ],
            self::Processing => [
                self::ReadyToShip,
                self::Shipped,
                self::Cancelled,
            ],
            self::ReadyToShip => [
                self::Shipped,
                self::OutForDelivery,
                self::Cancelled,
            ],
            self::Shipped => [
                self::OutForDelivery,
                self::Delivered,
                self::FailedDelivery,
                self::Returned,
                self::Refunded,
            ],
            self::OutForDelivery => [
                self::Delivered,
                self::FailedDelivery,
                self::Returned,
                self::Refunded,
            ],
            self::FailedDelivery => [
                self::OutForDelivery,
                self::Shipped,
                self::Returned,
                self::Cancelled,
                self::Refunded,
            ],
            self::Delivered => [
                self::Returned,
                self::Refunded,
            ],
            self::Returned => [
                self::Refunded,
            ],
            self::Cancelled => [],
            self::Refunded  => [],
        };
    }

    public function canTransitionTo(OrderStatus $to): bool
    {
        return $this === $to || in_array($to, self::transitionsFor($this), true);
    }

    public static function cancelableStatuses(): array
    {
        return [self::Pending, self::Confirmed, self::Processing, self::ReadyToShip];
    }

    public static function customerCancelableStatuses(): array
    {
        return [self::Pending, self::Confirmed];
    }

    public function isCancelable(): bool
    {
        return in_array($this, self::cancelableStatuses(), true);
    }

    public function isCustomerCancelable(): bool
    {
        return in_array($this, self::customerCancelableStatuses(), true);
    }

    public static function liveStatusValues(): array
    {
        return [
            self::Pending->value,
            self::Confirmed->value,
            self::Processing->value,
            self::ReadyToShip->value,
            self::Shipped->value,
            self::OutForDelivery->value,
            self::Delivered->value,
        ];
    }

    /**
     * Statuses whose order value counts as revenue.
     *
     * Committed money: the order survived confirmation and has not been cancelled,
     * returned, refunded or failed. `pending` is excluded because the order is not
     * confirmed yet, so it is demand, not revenue. This is the single definition
     * every revenue figure must use — before it existed, three different sets were
     * in use (live statuses for stats, three statuses on the vendor dashboard, no
     * filter at all in the admin reports) and they disagreed.
     */
    public static function committedRevenueStatusValues(): array
    {
        return [
            self::Confirmed->value,
            self::Processing->value,
            self::ReadyToShip->value,
            self::Shipped->value,
            self::OutForDelivery->value,
            self::Delivered->value,
        ];
    }
}
