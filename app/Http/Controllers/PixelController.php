<?php

namespace App\Http\Controllers;

use App\Models\AnalyticsEvent;
use App\Models\Store;
use App\Services\Analytics\Events;
use App\Services\SalesPop\RecentOrders;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Collects events from the Growvia web pixel: sessions, Shopify's standard storefront
 * events, experience views, clicks and adds to cart, and completed checkouts attributed to the
 * offers that added each line. Posts are plain text (no CORS preflight) and carry the store's
 * pixel token. Every event carries the anonymous visitor and session, device and traffic source.
 */
class PixelController extends Controller
{
    public function collect(Request $request): Response
    {
        // The controller can be reused across requests (long-running workers): start clean.
        $this->ga = [];
        $this->kl = [];
        $this->visits = [];
        $data = json_decode($request->getContent(), true);
        $ok = response('', 204)->header('Access-Control-Allow-Origin', '*');
        if (! is_array($data) || \App\Support\Features::killed('web_pixel')) {
            return $ok;
        }

        $store = Store::where('shop_domain', (string) ($data['s'] ?? ''))->first();
        if (! $store || ! $store->pixel_token || ! hash_equals($store->pixel_token, (string) ($data['t'] ?? ''))) {
            return $ok;
        }

        // Events that fire together at page load arrive as one batch: {t, s, b: [event, …]}.
        $events = isset($data['b']) && is_array($data['b']) ? array_slice(array_filter($data['b'], 'is_array'), 0, 25) : [$data];
        // Bots (crawlers, page checkers, headless browsers) run the pixel too: Shopify leaves them out
        // of its sessions, so they're kept out of every report and only counted per bot for Insights.
        // Orders always count.
        if ($bot = \App\Services\Analytics\Sessions::bot($request->userAgent())) {
            \App\Services\Analytics\Sessions::recordBot($store->id, $bot, $events, (string) $request->userAgent(), \App\Services\Analytics\Reports::zone($store));
            $events = array_values(array_filter($events, fn ($e) => ($e['k'] ?? null) === 'o'));
        }
        // TEMPORARY (bot diagnosis, store 17, stops by itself on 2026-12-21): what visitors still counted
        // as people send, to tell shoppers from bots posing as browsers. No full IP or visitor id.
        if ($store->id === 17 && app()->environment('production') && now()->lt('2026-12-21')) {
            foreach ($events as $e) {
                $vid = is_string($e['vid'] ?? null) ? $e['vid'] : '';
                $sid = is_string($e['sid'] ?? null) ? $e['sid'] : '';
                $line = ['vid' => substr($vid, 0, 6), 'k' => $e['k'] ?? null, 'n' => $e['n'] ?? $e['e'] ?? null];
                if ($line['k'] === 's') {
                    $line += ['tab' => \App\Services\Analytics\Sessions::current($store->id, $vid, $sid) !== $sid,
                        'ua' => mb_substr((string) $request->userAgent(), 0, 220), 'ip' => implode('.', array_slice(explode('.', (string) $request->ip()), 0, 2)),
                        'sw' => $e['sw'] ?? null, 'tz' => $e['tz'] ?? null, 'src' => $e['src'] ?? null, 'path' => is_string($e['path'] ?? null) ? mb_substr($e['path'], 0, 60) : null,
                        'lang' => mb_substr((string) $request->header('Accept-Language'), 0, 20)];
                }
                file_put_contents('php://stderr', '[pixel-diag] '.json_encode($line)."\n");
            }
        }
        foreach ($events as $event) {
            $this->one($store, $event);
        }
        // Google Analytics 4 (G32): this request's offer events, after the response.
        if ($this->ga && ($ga4 = \App\Services\Integrations\Ga4::for($store))) {
            $batches = $this->ga;
            defer(function () use ($ga4, $batches) {
                foreach ($batches as $clientId => $list) {
                    app(\App\Services\Integrations\Ga4::class)->send($ga4, (string) $clientId, $list);
                }
            });
        }

        // Klaviyo (G31): signed-in customers' events, with their email read from Shopify.
        if ($this->kl && ($klaviyo = \App\Services\Integrations\Klaviyo::for($store))) {
            $events = $this->kl;
            defer(function () use ($store, $klaviyo, $events) {
                $service = app(\App\Services\Integrations\Klaviyo::class);
                $bundles = \App\Models\Experience::where('store_id', $store->id)->where('type', 'bundles')->pluck('handle')->all();
                foreach ($events as [$customer, $metric, $props, $unique]) {
                    if ($metric === 'bundle_bought' && ! in_array($props['offer'], $bundles, true)) {
                        continue;
                    }
                    if ($email = $service->email($store, $customer)) {
                        $service->event($klaviyo, $email, $metric, $props, $unique);
                    }
                }
            });
        }

        return $ok;
    }

    /** [customer id, metric, properties, unique id] collected from this request (G31). */
    private array $kl = [];

    private function toKlaviyo(array $base, string $metric, array $props, string $unique): void
    {
        if (! empty($base['customer_id'])) {
            $this->kl[] = [(string) $base['customer_id'], $metric, array_filter($props, fn ($v) => $v !== null), $unique];
        }
    }

    /** GA client id => [[event name, params]] collected from this request (G32). */
    private array $ga = [];

    private function toGa(array $data, string $name, array $params): void
    {
        $id = \App\Services\Integrations\Ga4::clientId(is_string($data['ga'] ?? null) ? $data['ga'] : null);
        if ($id) {
            $this->ga[$id][] = [$name, array_filter($params, fn ($v) => $v !== null)];
        }
    }

    /** Pixel session id => the visit it belongs to, for this request's events. */
    private array $visits = [];

    /** One event from the pixel. */
    private function one(Store $store, array $data): void
    {
        $base = ['store_id' => $store->id, 'occurred_at' => now()] + $this->context($data);
        // Each browser tab has its own session id; a visitor's tabs are one visit, as in Shopify.
        if (isset($base['session_id'], $base['visitor_id'])) {
            $sent = $base['session_id'];
            $key = $base['visitor_id'].'|'.$sent;
            $base['session_id'] = $this->visits[$key] ??= \App\Services\Analytics\Sessions::current($store->id, $base['visitor_id'], $sent);
            // Another tab of a visit that's already recorded doesn't start a new one.
            if ($base['session_id'] !== $sent && ($data['k'] ?? null) === 's') {
                return;
            }
        }
        // Settings → Privacy: without customer journeys, no customer ids are kept.
        if (! $store->privacy('journeys')) {
            unset($base['customer_id']);
        }
        $data['e'] = preg_replace('/^(growvia|orderorbit):/', '', (string) ($data['e'] ?? ''));

        // Growvia events can start workflows ("Growvia event" trigger).
        if (($data['k'] ?? null) === 'e' && in_array($data['e'], ['survey_answered', 'reward_unlocked', 'upsell_accepted', 'added_to_cart'], true)) {
            $label = isset($data['a']) ? mb_substr(trim(strip_tags((string) $data['a'])), 0, 120) : null;
            defer(fn () => app(\App\Automation\Triggers::class)->event($store, $data['e'], $label, self::handle($data['x'] ?? null)));
        }

        $event = match ($data['k'] ?? null) {
            's' => AnalyticsEvent::create($base + ['event' => 'session', 'name' => 'session_started']),
            'v' => $store->privacy('browsing_events') ? $this->standard($data, $base) : null,
            'e' => $this->experience($data, $base),
            'o' => $this->order($store, $data, $base),
            default => null,
        };
        // Insights: the visit this event belongs to (pages, time, landing page, browser…).
        if ($event instanceof AnalyticsEvent) {
            \App\Services\Analytics\Sessions::touch($event->getAttributes(), ($data['k'] ?? null) === 's' ? \App\Services\Analytics\Sessions::client($data['ua'] ?? null, $data['sw'] ?? null) : []);
        }
    }

    /** Visitor, session, customer, device, page and traffic source, cleaned. */
    private function context(array $data): array
    {
        $id = fn ($v, $len = 64) => is_string($v) && preg_match('/^[A-Za-z0-9_\-]{1,'.$len.'}$/', $v) ? $v : null;
        $text = fn ($v, $len) => is_scalar($v) && trim((string) $v) !== '' ? mb_substr(mb_strtolower(trim(strip_tags((string) $v))), 0, $len) : null;
        $customer = preg_match('/(\d{1,20})$/', (string) ($data['oc'] ?? $data['cust'] ?? ''), $m) ? $m[1] : null;
        $source = $text($data['src'] ?? null, 60);
        $medium = $text($data['med'] ?? null, 60);
        // The market country at checkout, else the country of the browser's time zone.
        $country = is_string($data['cc'] ?? null) && preg_match('/^[A-Z]{2}$/', $data['cc']) ? $data['cc'] : \App\Services\Analytics\Sessions::countryOf($data['tz'] ?? null);

        return array_filter([
            'visitor_id' => $id($data['vid'] ?? null),
            'session_id' => $id($data['sid'] ?? null),
            'customer_id' => $customer,
            'device' => in_array($data['dev'] ?? null, ['mobile', 'tablet', 'desktop'], true) ? $data['dev'] : null,
            'page_type' => isset($data['path']) && is_string($data['path']) ? Events::pageType(mb_substr($data['path'], 0, 300)) : null,
            'source' => $source,
            'medium' => $medium,
            'campaign' => $text($data['cmp'] ?? null, 100),
            'path' => \App\Services\Analytics\Sessions::path($data['path'] ?? null),
            'country' => $country,
            'channel' => $source !== null || $medium !== null ? \App\Services\Analytics\Channels::of($source, $medium) : null,
        ], fn ($v) => $v !== null);
    }

    private static function handle(mixed $v): ?string
    {
        return is_string($v) && preg_match('/^[A-Za-z0-9_\-:]{1,64}$/', $v) ? explode(':', $v)[0] : null;
    }

    private static function numericId(mixed $v): ?string
    {
        return preg_match('/(\d{1,20})$/', (string) $v, $m) ? $m[1] : null;
    }

    /** Shopify's standard storefront events. */
    private function standard(array $data, array $base): ?AnalyticsEvent
    {
        $name = (string) ($data['n'] ?? '');
        if (! isset(Events::STANDARD[$name]) || in_array($name, ['session_started', 'checkout_completed'], true)) {
            return null;
        }
        $label = isset($data['lb']) && is_scalar($data['lb']) ? mb_substr(trim(strip_tags((string) $data['lb'])), 0, 120) : null;

        return AnalyticsEvent::create($base + [
            'event' => 'std',
            'name' => $name,
            'product_id' => self::numericId($data['p'] ?? null),
            'variant_id' => self::numericId($data['va'] ?? null),
            'quantity' => max(1, min(1000, (int) ($data['q'] ?? 1))),
            'value' => isset($data['v']) && is_numeric($data['v']) ? round(max(0, (float) $data['v']), 2) : 0,
            // The product, collection or search term (public catalogue data, or what was searched).
            'label' => $label ?: null,
            'properties' => array_filter([
                'collection_id' => isset($data['cid']) ? self::numericId($data['cid']) : null,
                // Site search: how many products the search found.
                'results' => $name === 'search_submitted' && isset($data['rc']) && is_numeric($data['rc']) ? max(0, min(10000, (int) $data['rc'])) : null,
            ], fn ($v) => $v !== null) ?: null,
        ]);
    }

    /** Growvia events from experiences. */
    private function experience(array $data, array $base): ?AnalyticsEvent
    {
        $code = Events::CODES[$data['e']] ?? null;
        $handle = self::handle($data['x'] ?? null);
        if (! $code || ! $handle) {
            return null;
        }
        $type = is_string($data['ty'] ?? null) && preg_match('/^[a-z0-9\-]{1,40}$/', $data['ty']) ? $data['ty'] : null;

        $created = AnalyticsEvent::create($base + [
            'event' => $code,
            'name' => Events::nameFor($data['e'], $type),
            'experience_handle' => $handle,
            'experience_type' => $type,
            'template' => is_string($data['tp'] ?? null) && preg_match('/^[a-z0-9\-]{1,64}$/', $data['tp']) ? $data['tp'] : null,
            'quantity' => max(1, min(100, (int) ($data['q'] ?? 1))),
            'experiment_handle' => is_string($data['xp'] ?? null) && preg_match('/^x[a-z0-9]{1,31}$/', $data['xp']) ? $data['xp'] : null,
            'variant' => in_array($data['xv'] ?? null, ['A', 'B', 'C'], true) ? $data['xv'] : null,
            // Survey answers (the only events with a label); plain text, trimmed.
            'label' => isset($data['a']) ? mb_substr(trim(strip_tags((string) $data['a'])), 0, 120) ?: null : null,
        ]);
        $metric = ['view' => 'offer_viewed', 'add' => 'offer_added', 'unlock' => 'reward_unlocked', 'survey' => 'survey_answered'][$code] ?? null;
        if ($metric) {
            $this->toKlaviyo($base, $metric, ['offer' => $handle, 'offer_type' => $type, 'answer' => $code === 'survey' && isset($data['a']) ? mb_substr(trim(strip_tags((string) $data['a'])), 0, 120) : null],
                $metric.':'.$handle.':'.($base['session_id'] ?? '').':'.now()->format('YmdHi'));
        }
        if ($code === 'view' || $code === 'add') {
            $this->toGa($data, $code === 'view' ? 'growvia_offer_view' : 'growvia_offer_add', ['offer_id' => $handle, 'offer_type' => $type, 'quantity' => $code === 'add' ? max(1, (int) ($data['q'] ?? 1)) : null]);
        }
        if ($code === 'view' && is_string($data['xp'] ?? null) && in_array($data['xv'] ?? null, ['A', 'B', 'C'], true)) {
            $this->toGa($data, 'growvia_experiment_variant', ['experiment_id' => $data['xp'], 'variant' => $data['xv'], 'offer_id' => $handle]);
        }

        return $created;
    }

    private function order(Store $store, array $data, array $base): ?AnalyticsEvent
    {
        $ref = mb_substr((string) ($data['id'] ?? ''), 0, 120);
        if ($ref === '') {
            return null;
        }
        $currency = strtoupper(mb_substr((string) ($data['c'] ?? ''), 0, 3)) ?: null;
        $country = is_string($data['cc'] ?? null) && preg_match('/^[A-Z]{2}$/', $data['cc']) ? $data['cc'] : null;

        // Record each order once (the thank-you page can fire twice).
        if (AnalyticsEvent::where('store_id', $store->id)->where('event', 'order')->where('order_ref', $ref)->exists()) {
            return null;
        }
        try {
            $created = AnalyticsEvent::create($base + ['event' => 'order', 'name' => 'checkout_completed', 'order_ref' => $ref, 'value' => round((float) ($data['v'] ?? 0), 2), 'currency' => $currency, 'country' => $country,
                'quantity' => max(1, (int) array_sum(array_map(fn ($l) => (int) ($l['q'] ?? 1), array_slice((array) ($data['l'] ?? []), 0, 250))))]);
        } catch (UniqueConstraintViolationException) {
            return null;
        }

        // Insights › Product performance: what was bought (product, quantity, line value).
        foreach (array_slice((array) ($data['l'] ?? []), 0, 250) as $line) {
            if (is_array($line) && ($product = self::numericId($line['p'] ?? null))) {
                AnalyticsEvent::create(array_diff_key($base, ['path' => 1]) + ['event' => 'line', 'order_ref' => $ref, 'product_id' => $product,
                    'quantity' => max(1, min(1000, (int) ($line['q'] ?? 1))), 'value' => round(max(0, (float) ($line['v'] ?? 0)), 2), 'currency' => $currency,
                    'label' => isset($line['t']) && is_scalar($line['t']) ? mb_substr(trim(strip_tags((string) $line['t'])), 0, 120) ?: null : null]);
            }
        }

        // Revenue per experience: the lines each offer added.
        $credited = [];
        foreach (array_slice((array) ($data['l'] ?? []), 0, 250) as $line) {
            $who = self::handle($line['o'] ?? null) ?? self::handle($line['b'] ?? null);
            if ($who) {
                $credited[$who]['value'] = ($credited[$who]['value'] ?? 0) + (float) ($line['v'] ?? 0);
                $credited[$who]['quantity'] = ($credited[$who]['quantity'] ?? 0) + (int) ($line['q'] ?? 1);
            }
        }
        foreach ($credited as $who => $c) {
            AnalyticsEvent::create($base + ['event' => 'attributed', 'name' => 'growvia:revenue_attributed', 'experience_handle' => $who, 'order_ref' => $ref, 'value' => round($c['value'], 2), 'quantity' => max(1, $c['quantity']), 'currency' => $currency, 'country' => $country]);
            $this->toKlaviyo($base, 'bundle_bought', ['offer' => $who, 'order' => $ref, 'value' => round($c['value'], 2), 'currency' => $currency], "bundle:{$ref}:{$who}");
            $this->toGa($data, 'growvia_purchase', ['offer_id' => $who, 'transaction_id' => $ref, 'value' => round($c['value'], 2), 'currency' => $currency]);
        }

        $this->purchases($store, $ref, $data);

        return $created;
    }

    /**
     * Products from the order for Sales pop: title, link, image and the order's market country.
     */
    private function purchases(Store $store, string $ref, array $data): void
    {
        $products = array_map(fn ($line) => [
            'id' => (string) ($line['p'] ?? ''),
            'title' => (string) ($line['t'] ?? ''),
            'url' => $line['u'] ?? null,
            'image' => $line['i'] ?? null,
        ], array_slice((array) ($data['l'] ?? []), 0, 50));

        RecentOrders::record($store, $ref, $products, $data['cc'] ?? null);
    }
}
