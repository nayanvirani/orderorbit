<?php

namespace App\Services\Analytics;

use App\Models\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Customer journeys (Insights): every shopper's visits from the first click to their latest order.
 * Shoppers are Shopify's anonymous visitor id, joined by customer number once they sign in or buy.
 */
class ShopperJourneys
{
    public const SEGMENTS = [
        'bought' => 'Bought', 'repeat' => 'Bought again', 'cart' => 'Left a cart', 'checkout' => 'Left checkout',
        'big' => 'Big spenders', 'new' => 'New this period', 'email' => 'Came from email', 'all' => 'All shoppers',
    ];

    public function __construct(private readonly Reports $r) {}

    private function store(): Store
    {
        return $this->r->store;
    }

    /** Headline numbers, with the previous period. */
    public function summary(): array
    {
        $calc = function (bool $previous) {
            $v = $this->r->visits($previous);
            $shoppers = (clone $v)->distinct()->count('visitor_id');
            $buyers = (clone $v)->where('orders', '>', 0)->distinct()->count('visitor_id');
            $firsts = $this->firstOrders($previous);
            $repeat = $this->repeatBuyers($previous);

            return [
                'shoppers' => $shoppers, 'buyers' => $buyers, 'repeat' => $repeat,
                'repeat_rate' => $buyers ? round(100 * $repeat / $buyers, 1) : 0,
                'visits_to_order' => $firsts->count() ? round($firsts->avg('visits'), 1) : null,
                'days_to_order' => $firsts->count() ? round($firsts->avg('days'), 1) : null,
            ];
        };

        return ['now' => $calc(false), 'prev' => $calc(true)];
    }

    /** Shoppers whose first order is in the period: visits and days it took, and the channels of those visits. */
    public function firstOrders(bool $previous = false, int $limit = 3000): Collection
    {
        $buyers = $this->r->visits($previous)->where('orders', '>', 0)->whereNotNull('visitor_id')->distinct()->limit($limit)->pluck('visitor_id');
        $out = collect();
        foreach ($buyers->chunk(500) as $chunk) {
            DB::table('analytics_sessions')->where('store_id', $this->store()->id)->whereIn('visitor_id', $chunk->all())
                ->orderBy('started_at')->get(['visitor_id', 'started_at', 'channel', 'orders', 'revenue'])->groupBy('visitor_id')
                ->each(function ($visits, $visitor) use ($out, $previous) {
                    $route = [];
                    foreach ($visits->values() as $i => $v) {
                        $route[] = $v->channel;
                        if ($v->orders > 0) {
                            $at = Carbon::parse($v->started_at);
                            $range = $previous ? [$this->r->prevFrom, $this->r->prevTo] : [$this->r->from, $this->r->to];
                            if ($at->between($range[0], $range[1])) {
                                $first = Carbon::parse($visits->first()->started_at);
                                $out->push(['visitor' => $visitor, 'visits' => $i + 1, 'days' => round($first->diffInHours($at, true) / 24, 1),
                                    'route' => $route, 'first' => $visits->first()->channel, 'last' => $v->channel, 'revenue' => (float) $v->revenue]);
                            }

                            return;
                        }
                    }
                });
        }

        return $out;
    }

    private function repeatBuyers(bool $previous): int
    {
        $customers = $this->r->visits($previous)->where('orders', '>', 0)->whereNotNull('customer_id')->distinct()->limit(5000)->pluck('customer_id');
        if ($customers->isEmpty()) {
            return 0;
        }

        return DB::table('analytics_events')->where('store_id', $this->store()->id)->where('event', 'order')->whereIn('customer_id', $customers->all())
            ->selectRaw('customer_id, count(*) as n')->groupBy('customer_id')->havingRaw('count(*) > 1')->get()->count();
    }

    /** The commonest channel routes to a first order. */
    public function routes(int $limit = 8): array
    {
        return $this->firstOrders()->map(function ($f) {
            $route = [];
            foreach ($f['route'] as $c) {
                if ($c !== end($route)) {
                    $route[] = $c;
                }
            }

            return ['key' => implode('|', array_slice($route, -5)), 'days' => $f['days']];
        })->groupBy('key')->map(fn ($g, $k) => ['route' => explode('|', $k), 'buyers' => $g->count(), 'days' => round($g->avg('days'), 1)])
            ->sortByDesc('buyers')->take($limit)->values()->all();
    }

    /** Per channel: buyers who first came from it, and buyers whose ordering visit came from it. */
    public function startFinish(): array
    {
        $f = $this->firstOrders();
        $first = $f->groupBy('first');
        $last = $f->groupBy('last');

        return collect(Channels::ALL)->keys()->map(fn ($c) => ['key' => $c, 'label' => $c, 'first' => count($first[$c] ?? []), 'last' => count($last[$c] ?? []),
            'revenue' => round(collect($first[$c] ?? [])->sum('revenue'), 2)])->filter(fn ($r) => $r['first'] || $r['last'])->sortByDesc('first')->values()->all();
    }

    /** Count of shoppers in each group. */
    public function segmentCounts(): array
    {
        return collect(self::SEGMENTS)->map(fn ($label, $key) => ['key' => $key, 'label' => $label, 'count' => $this->shoppers($key)->count('visitor_id')])->values()->all();
    }

    /** Shoppers (visitor ids) in a group, as a query on their visits in the period. */
    private function shoppers(string $segment, ?string $search = null): \Illuminate\Database\Query\Builder
    {
        $v = $this->r->visits()->whereNotNull('visitor_id');
        $events = fn () => $this->r->events();
        $q = match ($segment) {
            'bought' => $v->where('orders', '>', 0),
            'repeat' => $v->where('orders', '>', 0)->whereIn('customer_id', DB::table('analytics_events')->where('store_id', $this->store()->id)->where('event', 'order')
                ->whereNotNull('customer_id')->select('customer_id')->groupBy('customer_id')->havingRaw('count(*) > 1')),
            'cart' => $v->whereIn('session_id', $events()->where('name', 'product_added_to_cart')->select('session_id'))
                ->whereNotIn('visitor_id', $this->r->visits()->where('orders', '>', 0)->whereNotNull('visitor_id')->select('visitor_id')),
            'checkout' => $v->whereIn('session_id', $events()->where('name', 'checkout_started')->select('session_id'))
                ->whereNotIn('visitor_id', $this->r->visits()->where('orders', '>', 0)->whereNotNull('visitor_id')->select('visitor_id')),
            'big' => $v->whereIn('visitor_id', $this->r->visits()->whereNotNull('visitor_id')->select('visitor_id')->groupBy('visitor_id')
                ->havingRaw('sum(revenue) >= ?', [$this->bigSpend()])),
            'new' => $v->where('is_new', true),
            'email' => $v->where('channel', 'Email'),
            default => $v,
        };
        if ($search !== null && $search !== '') {
            $term = ltrim(trim($search), '#');
            $q->where(fn ($w) => $w->where('customer_id', preg_replace('/\D/', '', $term) ?: '-')->orWhere('visitor_id', 'like', $term.'%')
                ->orWhereIn('session_id', DB::table('analytics_events')->where('store_id', $this->store()->id)->where('event', 'order')
                    ->where('order_ref', 'like', '%'.$term.'%')->select('session_id')));
        }

        return $q->distinct();
    }

    /** Spent at least three average orders (and $500 or more) in the period. */
    private function bigSpend(): float
    {
        $aov = (float) $this->r->visits()->where('orders', '>', 0)->selectRaw('coalesce(sum(revenue), 0) / nullif(sum(orders), 0) as aov')->value('aov');

        return max(500, round(3 * $aov, 2));
    }

    /** One page of shoppers with their visit strip, orders, revenue and tags. */
    public function list(string $segment, ?string $search, int $page = 1, int $per = 25): array
    {
        $ids = $this->shoppers($segment, $search)->select('visitor_id');
        $total = (clone $ids)->count('visitor_id');
        $visitors = DB::table('analytics_sessions')->where('store_id', $this->store()->id)->whereIn('visitor_id', $ids)
            ->selectRaw('visitor_id, max(last_at) as last')->groupBy('visitor_id')->orderByDesc('last')
            ->offset(($page - 1) * $per)->limit($per)->pluck('last', 'visitor_id');
        $visits = DB::table('analytics_sessions')->where('store_id', $this->store()->id)->whereIn('visitor_id', $visitors->keys()->all())
            ->orderBy('started_at')->get()->groupBy('visitor_id');
        $sessionIds = $visits->flatten(1)->pluck('session_id')->all();
        $carts = $sessionIds ? DB::table('analytics_events')->where('store_id', $this->store()->id)->whereIn('session_id', $sessionIds)
            ->whereIn('name', ['product_added_to_cart', 'search_submitted'])->orderByDesc('occurred_at')->get(['session_id', 'name', 'value', 'label'])->groupBy('session_id') : collect();

        $rows = $visitors->keys()->map(function ($visitor) use ($visits, $carts) {
            $vs = $visits[$visitor] ?? collect();
            $orders = (int) $vs->sum('orders');
            $firstOrder = $vs->first(fn ($v) => $v->orders > 0);
            $tags = [];
            $customer = $vs->pluck('customer_id')->filter()->first();
            if ($orders > 1) {
                $tags[] = 'Repeat';
            }
            if (! $orders) {
                $cart = $vs->flatMap(fn ($v) => $carts[$v->session_id] ?? [])->where('name', 'product_added_to_cart')->sum('value');
                if ($cart > 0) {
                    $tags[] = 'Cart left '.number_format($cart, 0);
                }
            }
            $search = $vs->flatMap(fn ($v) => $carts[$v->session_id] ?? [])->where('name', 'search_submitted')->pluck('label')->filter()->first();
            if ($search) {
                $tags[] = 'Searched "'.mb_strimwidth($search, 0, 24, '…').'"';
            }

            return [
                'visitor' => $visitor, 'customer' => $customer,
                'strip' => $vs->take(-14)->map(fn ($v) => ['channel' => $v->channel, 'order' => $v->orders > 0, 'at' => $v->started_at])->values()->all(),
                'visits' => $vs->count(), 'orders' => $orders, 'revenue' => round((float) $vs->sum('revenue'), 2),
                'to_first' => $firstOrder ? round(Carbon::parse($vs->first()->started_at)->diffInHours(Carbon::parse($firstOrder->started_at), true) / 24, 1) : null,
                'last' => $vs->max('last_at'), 'tags' => $tags,
            ];
        })->values()->all();

        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => max(1, (int) ceil($total / $per))];
    }

    // ------------------------------------------------------------------ one shopper

    /** One shopper's whole story (all their browsers once they're a known customer). */
    public function show(string $visitor): ?array
    {
        $sid = $this->store()->id;
        $customer = DB::table('analytics_sessions')->where('store_id', $sid)->where('visitor_id', $visitor)->whereNotNull('customer_id')->value('customer_id')
            ?? DB::table('analytics_events')->where('store_id', $sid)->where('visitor_id', $visitor)->whereNotNull('customer_id')->value('customer_id');
        $visitors = collect([$visitor]);
        if ($customer) {
            $visitors = $visitors->merge(DB::table('analytics_sessions')->where('store_id', $sid)->where('customer_id', $customer)->whereNotNull('visitor_id')->limit(20)->pluck('visitor_id'))->unique()->values();
        }
        $visits = DB::table('analytics_sessions')->where('store_id', $sid)->whereIn('visitor_id', $visitors->all())->orderBy('started_at')->limit(300)->get();
        if ($visits->isEmpty()) {
            return null;
        }
        $events = DB::table('analytics_events')->where('store_id', $sid)
            ->where(fn ($q) => $q->whereIn('session_id', $visits->pluck('session_id')->all())->when($customer, fn ($q) => $q->orWhere(fn ($q) => $q->where('customer_id', $customer)->where('event', 'auto'))))
            ->whereNotIn('event', ['session'])->orderBy('occurred_at')->orderBy('id')->limit(5000)->get();
        $lines = $events->where('event', 'line');
        $events = $events->where('event', '!=', 'line')->values();
        $bySession = $events->groupBy('session_id');
        $orders = $events->where('event', 'order')->values();
        $firstOrder = $orders->first();
        $first = $visits->first();

        // Visits, newest last, each with what happened.
        $n = 0;
        $items = $lines->groupBy('order_ref')->map(fn ($g) => $g->map(fn ($l) => ($l->quantity > 1 ? $l->quantity.' × ' : '').($l->label ?: 'Product '.$l->product_id))->implode(', '));
        $list = $visits->values()->map(function ($v, $i) use ($bySession, &$n, $items) {
            $rows = collect($bySession[$v->session_id] ?? []);

            return [
                'n' => $i + 1, 'session' => $v->session_id, 'channel' => $v->channel, 'color' => Channels::ALL[$v->channel] ?? '#9a9a9a',
                'from' => $this->describeSource($v), 'device' => Reports::DEVICES[$v->device] ?? $v->device, 'browser' => $v->browser, 'country' => $v->country ? Reports::countryName($v->country) : null,
                'started' => $v->started_at, 'duration' => (int) $v->duration, 'pages' => (int) $v->pageviews, 'orders' => (int) $v->orders, 'revenue' => (float) $v->revenue,
                'landing' => $v->landing_path,
                'events' => $rows->map(function ($e) use (&$n, $items) {
                    if ($e->event === 'order') {
                        $n++;
                    }

                    return $this->describeEvent($e, $n, $items[$e->order_ref] ?? null);
                })->filter()->values()->all(),
            ];
        })->all();
        // Automations outside a visit (emails sent by workflows).
        $auto = collect($bySession[''] ?? [])->merge($events->whereNull('session_id'))->unique('id')->map(fn ($e) => $this->describeEvent($e, 0))->filter()->values()->all();

        $before = $firstOrder ? $visits->filter(fn ($v) => Carbon::parse($v->started_at)->lte(Carbon::parse($firstOrder->occurred_at))) : collect();
        $credit = $before->count() ? $before->pluck('channel')->countBy()->map(fn ($c) => round(100 * $c / $before->count()))->sortDesc()->all() : [];
        $ordering = $firstOrder ? $visits->firstWhere('session_id', $firstOrder->session_id) : null;

        $viewed = $events->where('name', 'product_viewed')->whereNotNull('product_id')->groupBy('product_id');
        $bought = $lines->pluck('product_id')->flip();
        $carted = $events->where('name', 'product_added_to_cart')->pluck('product_id')->filter()->flip();
        $interests = $viewed->map(fn ($g, $id) => ['product' => (string) $id, 'title' => $g->pluck('label')->filter()->last() ?? "Product {$id}", 'views' => $g->count(),
            'state' => isset($bought[$id]) ? 'bought' : (isset($carted[$id]) ? 'added to cart' : null)])->sortByDesc('views')->take(8)->values()->all();
        $offers = $events->whereNotNull('experience_handle');

        return [
            'visitor' => $visitor, 'visitors' => $visitors->all(), 'customer' => $customer,
            'facts' => [
                'first_seen' => $first->started_at, 'first_channel' => $first->channel,
                'first_order' => $firstOrder?->occurred_at, 'days_to_order' => $firstOrder ? round(Carbon::parse($first->started_at)->diffInHours(Carbon::parse($firstOrder->occurred_at), true) / 24, 1) : null,
                'visits_to_order' => $firstOrder ? $before->count() : null,
                'orders' => $orders->count(), 'revenue' => round((float) $orders->sum('value'), 2), 'order_values' => $orders->pluck('value')->map(fn ($v) => (float) $v)->all(),
                'visits' => $visits->count(), 'pages' => (int) $visits->sum('pageviews'), 'seconds' => (int) $visits->sum('duration'),
                'offers_seen' => $offers->where('event', 'view')->pluck('experience_handle')->unique()->count(),
                'offers_taken' => $offers->whereIn('event', ['add', 'accept'])->pluck('experience_handle')->unique()->count(),
                'devices' => $visits->pluck('device')->filter()->unique()->map(fn ($d) => Reports::DEVICES[$d] ?? $d)->values()->all(),
                'country' => ($c = $visits->pluck('country')->filter()->last()) ? Reports::countryName($c) : null,
                'currency' => $orders->first()?->currency ?? $this->store()->currency,
            ],
            'timeline' => [
                'from' => $first->started_at, 'to' => $visits->max('last_at'),
                'visits' => $visits->values()->map(fn ($v, $i) => ['n' => $i + 1, 'at' => $v->started_at, 'channel' => $v->channel, 'color' => Channels::ALL[$v->channel] ?? '#9a9a9a'])->all(),
                'orders' => $orders->values()->map(fn ($o, $i) => ['n' => $i + 1, 'at' => $o->occurred_at, 'value' => (float) $o->value, 'ref' => $o->order_ref])->all(),
            ],
            'visits' => $list,
            'automations' => $auto,
            'found' => [
                'first' => $this->describeSource($first), 'first_channel' => $first->channel,
                'ordering' => $ordering ? $this->describeSource($ordering) : null, 'ordering_channel' => $ordering?->channel,
                'credit' => $credit,
            ],
            'interests' => $interests,
            'searches' => $events->where('name', 'search_submitted')->pluck('label')->filter()->unique()->take(12)->values()->all(),
            'growvia' => [
                'offers' => $offers->groupBy('experience_handle')->map(fn ($g, $h) => ['handle' => $h, 'seen' => $g->where('event', 'view')->count() > 0, 'taken' => $g->whereIn('event', ['add', 'accept'])->count() > 0,
                    'revenue' => 0])->values()->all(),
                'runs' => $events->where('event', 'auto')->map(fn ($e) => json_decode((string) $e->properties, true)['run_id'] ?? null)->filter()->unique()->values()->all(),
            ],
            'channels' => Channels::ALL,
        ];
    }

    private function describeSource(object $v): string
    {
        $source = $v->source && $v->source !== 'direct' ? $v->source : null;
        $parts = array_filter([
            $source ? ucfirst($source).($v->medium && ! in_array($v->medium, ['referral', '(none)'], true) ? ' / '.$v->medium : '') : 'Typed the address or a bookmark',
            $v->campaign ? 'campaign '.$v->campaign : null,
            $v->landing_path ? 'landed on '.$v->landing_path : null,
        ]);

        return implode(' · ', $parts);
    }

    /** One line of a visit: [time, kind, text, value]. Null for events not shown. */
    private function describeEvent(object $e, int $orderNumber, ?string $items = null): ?array
    {
        $props = json_decode((string) $e->properties, true) ?: [];
        [$kind, $text] = match (true) {
            $e->event === 'order' => ['order', ($orderNumber > 1 ? "Order {$orderNumber}" : 'First order').($items ? ': '.$items : '')],
            $e->event === 'auto' => ['automation', $e->label ?: Events::label((string) $e->name)],
            $e->experience_handle !== null => ['offer', Events::label((string) $e->name)],
            $e->name === 'page_viewed' => ['page', 'Viewed '.($e->path ?: (Events::PAGE_TYPES[$e->page_type] ?? 'a page'))],
            $e->name === 'product_viewed' => ['product', 'Viewed '.($e->label ?: 'a product')],
            $e->name === 'collection_viewed' => ['page', 'Browsed '.($e->label ?: 'a collection')],
            $e->name === 'search_submitted' => ['search', 'Searched "'.($e->label ?: '').'"'.(isset($props['results']) ? ' · '.$props['results'].' results' : '')],
            $e->name === 'product_added_to_cart' => ['cart', 'Added '.($e->label ?: 'a product').' to cart'],
            $e->name === 'product_removed_from_cart' => ['cart', 'Removed '.($e->label ?: 'a product').' from cart'],
            $e->name === 'cart_viewed' => ['cart', 'Viewed cart'],
            $e->name === 'checkout_started' => ['cart', 'Started checkout'],
            $e->name === 'payment_info_submitted' => ['cart', 'Added payment info'],
            default => ['page', Events::label((string) $e->name)],
        };

        return ['at' => $e->occurred_at, 'kind' => $kind, 'text' => $text, 'experience' => $e->experience_handle,
            'value' => in_array($kind, ['order', 'cart'], true) && (float) $e->value > 0 ? (float) $e->value : null,
            'run' => $props['run_id'] ?? null];
    }
}
