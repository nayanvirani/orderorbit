<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Store;
use App\Models\WebhookReceipt;
use App\Services\SalesPop\RecentOrders;
use App\Services\Shopify\Billing;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class WebhookController extends Controller
{
    public function __invoke(Request $request, Billing $billing, RecentOrders $orders): Response
    {
        $topic = (string) $request->header('X-Shopify-Topic');
        $shop = (string) $request->header('X-Shopify-Shop-Domain');
        $webhookId = (string) $request->header('X-Shopify-Webhook-Id');

        try {
            $receipt = WebhookReceipt::create(['webhook_id' => $webhookId, 'shop_domain' => $shop, 'topic' => $topic]);
        } catch (UniqueConstraintViolationException) {
            return response()->noContent(); // Already processed; Shopify retries are idempotent.
        }

        $store = Store::where('shop_domain', $shop)->first();
        $payload = $request->json()->all();

        match ($topic) {
            'app/uninstalled' => $this->uninstalled($store),
            'app/scopes_update' => $this->scopesUpdated($store, $payload, $orders),
            'app_subscriptions/update' => $store && $billing->applyWebhook($store, $payload),
            // Sales pop: products from real orders (no customer details are kept).
            'orders/create' => $store && $store->isInstalled() && $this->orderChanged($store, $payload, $orders, true),
            'orders/updated', 'orders/cancelled' => $store && $store->isInstalled() && $this->orderChanged($store, $payload, $orders, false),
            // Refunds also arrive as orders/updated, which Profit reads.
            // Workflow triggers only.
            'orders/paid', 'orders/fulfilled', 'refunds/create', 'customers/create', 'customers/update' => $store && $store->isInstalled() && $this->automation($store, $topic, $payload),
            // Profit and Protect: a product's cost, price, stock or details changed in Shopify.
            'products/create', 'products/update', 'products/delete', 'inventory_items/update', 'inventory_levels/update' => $store && $store->isInstalled() && $this->productChanged($store, $topic, $payload),
            'shop/redact' => $this->redactShop($store),
            'customers/redact' => $this->redactCustomer($store, $payload),
            'customers/data_request' => AuditLog::record("compliance.{$topic}", $store, [
                'customer_id' => $payload['customer']['id'] ?? null,
                'note' => 'Automation may hold the customer id, tags and prepared emails for this customer; analytics may hold their customer id with their storefront events (no names, emails or addresses).',
            ]),
            default => null,
        };

        $receipt->forceFill(['processed_at' => now()])->save();

        return response()->noContent();
    }

    private function productChanged(Store $store, string $topic, array $payload): void
    {
        try {
            app(\App\Services\Profit\ProfitSync::class)->productWebhook($store, $topic, $payload);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** A new or changed order: a new order's products feed Sales pop, and either can start workflows. */
    private function orderChanged(Store $store, array $payload, RecentOrders $orders, bool $created): void
    {
        // Profit (phase 3): the order's numbers and its day, kept current.
        try {
            app(\App\Services\Profit\ProfitSync::class)->orderWebhook($store, $payload);
        } catch (\Throwable $e) {
            report($e);
        }
        // Order files: the order's customer and email stay current, so the right person sees them.
        if (! $created && ! empty($payload['id'])) {
            $record = \App\Models\OrderFiles\OrderFileOrder::where('store_id', $store->id)->where('order_id', (string) $payload['id'])->first();
            if ($record) {
                $email = $payload['email'] ?? $payload['contact_email'] ?? null;
                $record->update(['customer_id' => isset($payload['customer']['id']) ? (string) $payload['customer']['id'] : $record->customer_id,
                    'email' => $email ? mb_strtolower(trim($email)) : $record->email, 'email_hash' => $email ? \App\Models\OrderFiles\OrderFileOrder::emailHash($email) : $record->email_hash]);
            }
        }
        if ($created) {
            $orders->fromWebhook($store, $payload);
            // Subscription renewals never reach checkout, so the pixel can't count them.
            app(\App\Services\Analytics\RenewalRevenue::class)->record($store, $payload);
        }
        $this->automation($store, $created ? 'orders/create' : (string) request()->header('X-Shopify-Topic'), $payload);
    }

    /** Starts matching workflows after the response is sent; paid and cancelled orders also update Order downloads. */
    private function automation(Store $store, string $topic, array $payload): void
    {
        if (in_array($topic, ['orders/paid', 'orders/cancelled'], true) && ! empty($payload['id'])) {
            defer(function () use ($store, $topic, $payload) {
                try {
                    $documents = app(\App\Services\Documents\ProductDocuments::class);
                    $topic === 'orders/paid' ? $documents->forOrderPage($store, $payload) : $documents->revoke($store, (string) $payload['id']);
                } catch (\Throwable $e) {
                    report($e);
                }
            });
        }
        defer(function () use ($store, $topic, $payload) {
            try {
                app(\App\Automation\Triggers::class)->webhook($store, $topic, $payload);
            } catch (\Throwable $e) {
                report($e);
                // Also in Railway's log, so a failing trigger is never silent.
                \Illuminate\Support\Facades\Log::channel('stderr')->error('automation trigger failed', ['store' => $store->id, 'topic' => $topic, 'error' => mb_substr($e->getMessage(), 0, 500)]);
            }
        });
    }

    private function redactCustomer(?Store $store, array $payload): void
    {
        $id = (string) ($payload['customer']['id'] ?? '');
        if ($store && $id !== '') {
            app(\App\Automation\Triggers::class)->forget($store, $id, (array) ($payload['orders_to_redact'] ?? []));
            \App\Services\Analytics\Journeys::forget($store, $id);
            // Order files: the files of the redacted orders, and anything else held for this customer.
            $orderIds = array_merge((array) ($payload['orders_to_redact'] ?? []), \App\Models\OrderFiles\OrderFileOrder::where('store_id', $store->id)->where('customer_id', $id)->pluck('order_id')->all());
            app(\App\Services\OrderPage\OrderFiles::class)->forget($store, $orderIds);
            // Profit keeps no names or contact details; the customer id is removed from their orders.
            \App\Models\Profit\ProfitOrder::where('store_id', $store->id)->where('customer_id', (int) $id)->update(['customer_id' => null]);
        }
        AuditLog::record('compliance.customers/redact', $store, ['customer_id' => $id ?: null]);
    }

    private function scopesUpdated(?Store $store, array $payload, RecentOrders $orders): void
    {
        if ($store === null) {
            return;
        }
        $store->forceFill(['scopes' => implode(',', $payload['current'] ?? [])])->save();

        // Orders just became readable: give a live Sales pop its recent orders.
        if ($store->hasScope('read_orders') && $store->experiences()->where('type', 'sales-pop')->where('status', 'published')->exists()
            && ! \App\Models\RecentPurchase::where('store_id', $store->id)->exists()) {
            try {
                $orders->import($store);
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    private function uninstalled(?Store $store): void
    {
        if ($store === null) {
            return;
        }

        $store->forceFill([
            'access_token' => null,
            'refresh_token' => null,
            'access_token_expires_at' => null,
            'plan' => null,
            'uninstalled_at' => now(),
            // Shopify removes the app's pixel, cart transform and discounts on uninstall.
            'web_pixel_id' => null,
            'cart_transform_id' => null,
        ])->save();

        // Offers stop with the app; merchants republish after reinstalling.
        $store->experiences()->where('status', 'published')->update(['status' => 'paused']);
        $store->experiences()->whereNotNull('shopify_discount_id')->update(['shopify_discount_id' => null]);

        // Sales pop data is only kept while the app is installed.
        \App\Models\RecentPurchase::where('store_id', $store->id)->delete();

        $store->subscriptions()->where('status', 'ACTIVE')->update(['status' => 'CANCELLED', 'cancelled_at' => now()]);

        AuditLog::record('store.uninstalled', $store);

        // A goodbye email with one optional question (G27), after Shopify has its answer.
        if (\App\Support\Features::enabled('lifecycle_emails', $store)) {
            $id = $store->id;
            dispatch(fn () => app(\App\Services\Lifecycle\LifecycleEmails::class)->goodbye(Store::findOrFail($id)))->afterResponse();
        }
    }

    private function redactShop(?Store $store): void
    {
        if ($store === null) {
            return;
        }

        AuditLog::record('compliance.shop_redact', null, ['shop_domain' => $store->shop_domain]);
        $store->delete();
    }
}
