<?php

namespace App\Services\OrderPage;

use App\Models\Store;
use App\Support\Features;
use Illuminate\Support\Facades\DB;

/**
 * Settings for the customer's order page: the order progress tracker (one per store, worked out
 * from each order's date) and the order files box, and what's published for customer accounts.
 */
class OrderPage
{
    /** Every text the tracker shows: key => [label in the settings, default text or null when it has none]. */
    public const PROGRESS_LABELS = [
        'title' => ['Title', 'Your order progress'],
        'ordered' => ['Order date', 'Ordered {date}'],
        'ship_by' => ['Estimated ship date', 'Estimated to ship by {date}'],
        'percent' => ['Percentage', null],
        'bar' => ['Progress bar', null],
        'dates' => ['Dates of each step', null],
        'current' => ['Current step heading', '{step}'],
        'message' => ['Message', '{step} is under way (step {n} of {total}). Next: {next}.'],
        'last_next' => ['Next after the last step', 'shipping'],
        'late' => ['When it runs late', 'Your order is taking a little longer than planned. We\'ll email you as soon as it ships.'],
        'done' => ['Shipped heading', 'Shipped'],
        'done_message' => ['Shipped message', 'Your order has shipped.'],
        'track' => ['Tracking link', 'Track your package'],
    ];

    public const FILES_TEXT = [
        'title' => 'Your documents',
        'intro' => 'Certificates and cards for the items in this order.',
        'button' => 'Download',
        'empty' => 'Documents for this item will appear here when they\'re ready.',
        'guest_title' => 'Find your documents',
    ];

    public static function progress(Store $store): array
    {
        $saved = json_decode((string) DB::table('order_page_settings')->where('store_id', $store->id)->value('progress'), true) ?: [];
        $labels = [];
        foreach (self::PROGRESS_LABELS as $key => [, $text]) {
            $labels[$key] = ['show' => (bool) ($saved['labels'][$key]['show'] ?? true), 'text' => $text === null ? null : (string) ($saved['labels'][$key]['text'] ?? $text)];
        }

        return [
            'active' => (bool) ($saved['active'] ?? false),
            'color' => preg_match('/^#[0-9a-fA-F]{6}$/', (string) ($saved['color'] ?? '')) ? $saved['color'] : '#5b45f0',
            'total_days' => (int) ($saved['total_days'] ?? 12),
            'counting' => in_array($saved['counting'] ?? '', ['calendar', 'business'], true) ? $saved['counting'] : 'calendar',
            'split' => in_array($saved['split'] ?? '', ['auto', 'custom'], true) ? $saved['split'] : 'auto',
            'steps' => $saved['steps'] ?? [['name' => 'Designing', 'days' => 3], ['name' => 'Crafting', 'days' => 3], ['name' => 'Molding', 'days' => 3], ['name' => 'Finishing', 'days' => 3]],
            'labels' => $labels,
        ];
    }

    public static function files(Store $store): array
    {
        $saved = json_decode((string) DB::table('order_page_settings')->where('store_id', $store->id)->value('files'), true) ?: [];

        return [
            'account' => (bool) ($saved['account'] ?? true),
            'guest' => (bool) ($saved['guest'] ?? true),
            'show_empty' => (bool) ($saved['show_empty'] ?? true),
            'email' => (bool) ($saved['email'] ?? true),
            'show_size' => (bool) ($saved['show_size'] ?? false),
            'text' => array_map('strval', array_replace(self::FILES_TEXT, array_intersect_key((array) ($saved['text'] ?? []), self::FILES_TEXT))),
        ];
    }

    public static function save(Store $store, string $part, array $values): void
    {
        DB::table('order_page_settings')->updateOrInsert(['store_id' => $store->id], [$part => json_encode($values), 'updated_at' => now(), 'created_at' => now()]);
    }

    /** Days per step: the total split evenly (extra days to the first steps) or the merchant's own. */
    public static function stepDays(array $progress): array
    {
        $steps = array_values($progress['steps']);
        $n = max(1, count($steps));
        if ($progress['split'] === 'custom') {
            return array_map(fn ($s) => max(1, (int) $s['days']), $steps);
        }
        $base = intdiv($progress['total_days'], $n);
        $extra = $progress['total_days'] % $n;

        return array_map(fn ($i) => max(1, $base + ($i < $extra ? 1 : 0)), array_keys($steps));
    }

    /** What customer accounts read (no secrets: customers can read it). */
    public static function accountPayload(Store $store): array
    {
        $out = ['order_progress' => null, 'order_files' => null];
        if (Features::enabled('order_progress', $store)) {
            $p = self::progress($store);
            if ($p['active'] && $p['steps']) {
                $days = self::stepDays($p);
                [$w, $h] = ProgressImage::rowSize($p['labels']['bar']['show'], $p['labels']['dates']['show']);
                $out['order_progress'] = [
                    // The bar and steps as a picture in the store's colour (customer accounts can't draw them).
                    'image' => route('order-progress.image', ['shop' => OrderFiles::handle($store)]).'?v='.substr(md5(json_encode($p)), 0, 10),
                    'ratio' => round($w / $h, 4),
                    'status_api' => route('order-progress.status'),
                    'counting' => $p['counting'],
                    'steps' => array_map(fn ($s, $d) => ['name' => (string) $s['name'], 'days' => $d], $p['steps'], $days),
                    'labels' => $p['labels'],
                ];
            }
        }
        if (Features::enabled('order_files', $store)) {
            $f = self::files($store);
            if ($f['account']) {
                $out['order_files'] = ['api' => route('order-files.account'), 'show_empty' => $f['show_empty'], 'show_size' => $f['show_size'], 'text' => $f['text']];
            }
        }

        return $out;
    }

    /** Publishes the settings to customer accounts. False when Shopify couldn't be reached. */
    public static function publish(Store $store): bool
    {
        try {
            app(\App\Services\Experiences\StorefrontPublisher::class)->publish($store);

            return true;
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }
}
