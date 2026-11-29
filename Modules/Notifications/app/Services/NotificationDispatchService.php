<?php

namespace Modules\Notifications\Services;

use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Modules\Notifications\Emails\CustomerAlertMail;
use Modules\Notifications\Models\NotificationLog;
use Modules\Notifications\Notifications\CustomerAlertNotification;
use Modules\Notifications\Notifications\ProductWishlistedAdminNotification;
use Modules\Notifications\Notifications\ProductWishlistedVendorNotification;
use Modules\Notifications\Notifications\ProductQuestionAnsweredNotification;
use Modules\Notifications\Notifications\ProductQuestionAskedNotification;
use Modules\Notifications\Notifications\VendorFollowedNotification;
use Modules\Product\Models\Product;
use Modules\Product\Models\ProductQuestion;
use Modules\Vendor\Models\Vendor;
use Throwable;

class NotificationDispatchService
{
    /**
     * Dispatch dual notifications when a customer adds a product to their wishlist:
     * 1. One in-app notification to all active admins (super-admin, admin, moderator).
     * 2. One in-app notification to the product's vendor owner ONLY if the product belongs to a vendor.
     *    Platform / admin-owned products notify admins only.
     */
    public function notifyProductWishlisted(Product $product, User $customer): void
    {
        $product->loadMissing(['vendor.user']);

        // 1. Always notify active admins
        try {
            $admins = User::role(['super-admin', 'admin', 'moderator'])
                ->where('status', 'active')
                ->get();

            if ($admins->isNotEmpty()) {
                Notification::send($admins, new ProductWishlistedAdminNotification($product, $customer));

                NotificationLog::create([
                    'sender_id'       => $customer->id,
                    'recipient_id'    => $admins->first()?->id,
                    'recipient_group' => 'admins',
                    'product_id'      => $product->id,
                    'context'         => 'wishlist_admin_alert',
                    'channel'         => 'in_app',
                    'type'            => 'wishlist',
                    'title'           => 'New Customer Wishlist Activity',
                    'message'         => sprintf(
                        '%s wishlisted "%s" (%s).',
                        $customer->name,
                        $product->name,
                        $product->vendor?->shop_name ? "Vendor: {$product->vendor->shop_name}" : 'Platform Catalog'
                    ),
                    'action_url'      => '/wishlists?search=' . urlencode($product->name),
                    'in_app_sent'     => true,
                    'email_sent'      => false,
                    'status'          => 'dispatched',
                    'meta'            => [
                        'admin_count'   => $admins->count(),
                        'customer_uuid' => $customer->uuid,
                        'product_uuid'  => $product->uuid,
                        'owner_type'    => $product->isPlatformProduct() ? 'platform' : 'vendor',
                    ],
                    'sent_at'         => now(),
                ]);
            }
        } catch (Throwable $e) {
            Log::warning('Failed to notify admins on wishlist addition', [
                'product_id'  => $product->id,
                'customer_id' => $customer->id,
                'error'       => $e->getMessage(),
            ]);
        }

        // 2. Notify vendor ONLY if product belongs to a vendor (skip platform/admin-owned products)
        $vendor = $product->vendor;
        $vendorUser = $vendor?->user;

        if ($product->isPlatformProduct() || !$vendor || !$vendorUser) {
            return;
        }

        if ($vendorUser->status === 'banned' || (int) $vendorUser->id === (int) $customer->id) {
            return;
        }

        try {
            $vendorUser->notify(new ProductWishlistedVendorNotification($product, $customer));

            NotificationLog::create([
                'sender_id'       => $customer->id,
                'recipient_id'    => $vendorUser->id,
                'recipient_group' => 'vendor',
                'product_id'      => $product->id,
                'context'         => 'wishlist_vendor_alert',
                'channel'         => 'in_app',
                'type'            => 'wishlist',
                'title'           => 'Product Added to Wishlist',
                'message'         => "{$customer->name} added your product \"{$product->name}\" to their wishlist.",
                'action_url'      => "/products/{$product->uuid}",
                'in_app_sent'     => true,
                'email_sent'      => false,
                'status'          => 'dispatched',
                'meta'            => [
                    'vendor_uuid'   => $vendor->uuid,
                    'vendor_name'   => $vendor->shop_name,
                    'customer_uuid' => $customer->uuid,
                    'product_uuid'  => $product->uuid,
                ],
                'sent_at'         => now(),
            ]);
        } catch (Throwable $e) {
            Log::warning('Failed to notify vendor on wishlist addition', [
                'product_id'  => $product->id,
                'vendor_id'   => $vendor->id,
                'customer_id' => $customer->id,
                'error'       => $e->getMessage(),
            ]);
        }
    }

    /**
     * Send a manageable customer notification over in-app, email, or both,
     * and persist an audit log entry in `notification_logs`.
     *
     * @param  array{
     *     title: string,
     *     message: string,
     *     channel: string,
     *     type?: string,
     *     action_url?: ?string,
     *     meta?: array<string, mixed>
     * }  $payload
     */
    public function sendToCustomer(
        User $recipient,
        array $payload,
        ?User $sender = null,
        ?Product $product = null,
        string $context = 'general'
    ): NotificationLog {
        $channel = $payload['channel'] ?? 'both';
        $title = trim((string) $payload['title']);
        $message = trim((string) $payload['message']);
        $type = $payload['type'] ?? 'promotion';
        $actionUrl = $payload['action_url'] ?? null;

        $wantsInApp = in_array($channel, ['in_app', 'both'], true);
        $wantsEmail = in_array($channel, ['email', 'both'], true);

        $inAppSent = false;
        $emailSent = false;
        $errors = [];

        if ($wantsInApp) {
            try {
                $recipient->notify(new CustomerAlertNotification(
                    title: $title,
                    message: $message,
                    actionUrl: $actionUrl,
                    notificationType: $type,
                    product: $product,
                    context: $context
                ));
                $inAppSent = true;
            } catch (Throwable $e) {
                $errors[] = 'In-app dispatch failed: ' . $e->getMessage();
                Log::warning('Customer in-app notification failed', [
                    'recipient_id' => $recipient->id,
                    'error'        => $e->getMessage(),
                ]);
            }
        }

        if ($wantsEmail) {
            if (empty($recipient->email)) {
                $errors[] = 'Recipient has no email address.';
            } else {
                try {
                    Mail::to($recipient->email)->send(new CustomerAlertMail(
                        customer: $recipient,
                        title: $title,
                        messageBody: $message,
                        actionUrl: $actionUrl,
                        product: $product,
                        context: $context
                    ));
                    $emailSent = true;
                } catch (Throwable $e) {
                    $errors[] = 'Email dispatch failed: ' . $e->getMessage();
                    Log::warning('Customer alert email failed', [
                        'recipient_id' => $recipient->id,
                        'email'        => $recipient->email,
                        'error'        => $e->getMessage(),
                    ]);
                }
            }
        }

        $status = 'dispatched';
        if ((!$wantsInApp || !$inAppSent) && (!$wantsEmail || !$emailSent)) {
            $status = 'failed';
        } elseif (($wantsInApp && !$inAppSent) || ($wantsEmail && !$emailSent)) {
            $status = 'partial';
        }

        return NotificationLog::create([
            'sender_id'       => $sender?->id,
            'recipient_id'    => $recipient->id,
            'recipient_group' => 'user',
            'product_id'      => $product?->id,
            'context'         => $context,
            'channel'         => $channel,
            'type'            => $type,
            'title'           => $title,
            'message'         => $message,
            'action_url'      => $actionUrl,
            'in_app_sent'     => $inAppSent,
            'email_sent'      => $emailSent,
            'status'          => $status,
            'error_message'   => empty($errors) ? null : implode(' | ', $errors),
            'meta'            => $payload['meta'] ?? null,
            'sent_at'         => now(),
        ]);
    }

    /**
     * Dispatch an in-app notification to the store owner when a customer follows their store.
     */
    public function notifyVendorFollowed(Vendor $vendor, User $customer): void
    {
        $vendor->loadMissing('user');
        $vendorUser = $vendor->user;

        if (!$vendorUser || $vendorUser->status === 'banned' || (int) $vendorUser->id === (int) $customer->id) {
            return;
        }

        try {
            $vendorUser->notify(new VendorFollowedNotification($vendor, $customer));

            NotificationLog::create([
                'sender_id'       => $customer->id,
                'recipient_id'    => $vendorUser->id,
                'recipient_group' => 'vendor',
                'product_id'      => null,
                'context'         => 'vendor_follower_alert',
                'channel'         => 'in_app',
                'type'            => 'vendor',
                'title'           => 'New Store Follower',
                'message'         => "{$customer->name} started following your store \"{$vendor->shop_name}\". Total followers: " . (int) $vendor->followers_count . '.',
                'action_url'      => '/followers',
                'in_app_sent'     => true,
                'email_sent'      => false,
                'status'          => 'dispatched',
                'meta'            => [
                    'vendor_uuid'     => $vendor->uuid,
                    'vendor_name'     => $vendor->shop_name,
                    'customer_uuid'   => $customer->uuid,
                    'followers_count' => (int) $vendor->followers_count,
                ],
                'sent_at'         => now(),
            ]);
        } catch (Throwable $e) {
            Log::warning('Failed to notify vendor on new follower', [
                'vendor_id'   => $vendor->id,
                'customer_id' => $customer->id,
                'error'       => $e->getMessage(),
            ]);
        }
    }

    /**
     * Notify vendor (if vendor-owned) and admins when a customer asks a product question.
     */
    public function notifyProductQuestionAsked(ProductQuestion $question, Product $product, string $askerName): void
    {
        $product->loadMissing('vendor.user');

        // 1. Always notify admins for visibility & SLA monitoring
        try {
            $admins = User::role(['super-admin', 'admin', 'moderator'])
                ->where('status', 'active')
                ->get();

            if ($admins->isNotEmpty()) {
                Notification::send($admins, new ProductQuestionAskedNotification($question, $product, $askerName, 'admin'));
            }
        } catch (Throwable $e) {
            Log::warning('Failed to notify admins on product question', [
                'question_id' => $question->id,
                'error'       => $e->getMessage(),
            ]);
        }

        // 2. Notify vendor owner directly when product belongs to a vendor
        $vendorUser = $product->vendor?->user;
        if (!$product->isPlatformProduct() && $vendorUser && $vendorUser->status !== 'banned' && (int) $vendorUser->id !== (int) $question->user_id) {
            try {
                $vendorUser->notify(new ProductQuestionAskedNotification($question, $product, $askerName, 'vendor'));
            } catch (Throwable $e) {
                Log::warning('Failed to notify vendor on product question', [
                    'question_id' => $question->id,
                    'vendor_id'   => $product->vendor_id,
                    'error'       => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Notify the customer when their product question receives an answer.
     */
    public function notifyProductQuestionAnswered(ProductQuestion $question, Product $product, string $responderLabel): void
    {
        $question->loadMissing('user');
        $customer = $question->user;

        if (!$customer || $customer->status === 'banned') {
            return;
        }

        try {
            $customer->notify(new ProductQuestionAnsweredNotification($question, $product, $responderLabel));
        } catch (Throwable $e) {
            Log::warning('Failed to notify customer on question answer', [
                'question_id' => $question->id,
                'customer_id' => $customer->id,
                'error'       => $e->getMessage(),
            ]);
        }
    }
}
