<?php

namespace App\Services\Experiences;

use App\Experiences\BundleSchema;
use App\Experiences\GiftSchema;
use App\Experiences\Registry;
use App\Models\Experience;
use App\Models\Store;
use App\Services\Shopify\AdminApi;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Real savings at checkout. Every live experience that promises a saving
 * (quantity break, BOGO, upsell incentive, free gift, free shipping)
 * gets its own Shopify automatic discount powered by the Growvia discount
 * function (extensions/orderorbit-discounts). The discount's "offers" metafield
 * tells the function what to apply; Shopify handles the start and end dates,
 * and merchants see each offer in Shopify's Discounts list.
 */
class OfferSync
{
    public const FUNCTION_HANDLE = 'orderorbit-discounts';

    public function __construct(private readonly AdminApi $api) {}

    /**
     * Every discount-function offer for an experience (one Shopify discount carries them all).
     */
    public static function offersFor(Experience $experience, array $config): array
    {
        if ($experience->type === 'progressive-gifts') {
            [$gifts] = GiftSchema::normalize($config);
            $milestones = array_map(fn ($m) => array_filter([
                't' => $m['threshold'],
                'r' => $m['reward'],
                'v' => in_array($m['reward'], ['percent', 'amount'], true) ? $m['value'] : null,
                'q' => in_array($m['reward'], ['gift', 'choice'], true) ? $m['quantity'] : null,
            ], fn ($v) => $v !== null), $gifts['milestones']);

            return $milestones ? [['k' => 'pg', 'id' => $experience->handle, 'by' => $gifts['settings']['unlock'], 'm' => $milestones, 'n' => $gifts['settings']['title'] ?: 'Reward unlocked']] : [];
        }
        if ($experience->type !== 'bundles') {
            return array_values(array_filter([self::offer($experience, $config)]));
        }

        [$bundle] = BundleSchema::normalize($config);
        $offers = [];
        // Mix and match quantity tiers (G44): lines tagged "<id>|t|<group>"; the discount picks the best
        // tier by quantity and applies its rule (r: free | percent | fixed), only to the pool's products.
        if ($bundle['bundle_type'] === 'mix-tiers') {
            $mt = $bundle['mt'];
            $ids = array_values(array_filter(array_map(fn ($p) => preg_match('#(\d+)$#', (string) ($p['id'] ?? ''), $m) ? $m[1] : null, $mt['pool'])));

            return $ids && $mt['tiers'] ? [['k' => 'mt', 'id' => $experience->handle, 'r' => $mt['rule'], 't' => array_map(fn ($x) => [$x['count'], $x['value']], $mt['tiers']), 'p' => $ids,
                'm' => $bundle['settings']['title'] ?: 'Bundle discount']] : [];
        }
        // One-product offers (quantity breaks, variant offers) and their gifts. Offers of several
        // products are merged and priced by the cart transform, so they're null here.
        // With subscriptions on, packs and mix & match boxes bought on a subscription can't be merged
        // (Shopify's cart transform skips subscription lines), so this function prices them too:
        // "s" marks entries that apply only to groups holding subscription lines.
        $subscribed = ! empty($bundle['subscription']['enabled']);
        $ids = fn (array $items) => array_values(array_filter(array_map(fn ($p) => preg_match('#(\d+)$#', (string) ($p['id'] ?? ''), $m) ? $m[1] : null, $items)));
        $perOffer = array_map(fn ($o) => $o['kind'] === 'multi' && ! $subscribed ? null : array_filter([
            'q' => $o['kind'] === 'multi' ? array_sum(array_map(fn ($p) => max(1, (int) ($p['quantity'] ?? 1)), $o['products'])) : $o['quantity'],
            't' => $o['discount_type'],
            'v' => $o['discount_value'],
            'g' => BundleSync::giftEntry($bundle, $o['gifts'])['gq'] ?? null,
            'gp' => BundleSync::giftEntry($bundle, $o['gifts'])['gp'] ?? null,
            'p' => $o['kind'] === 'multi' ? $ids($o['products']) : null,
            's' => $o['kind'] === 'multi' ? 1 : null,
        ], fn ($v) => $v !== 0 && $v !== 0.0 && $v !== null), $bundle['offers']);
        $mix = $subscribed && (($bundle['mix']['tiers'] ?? []) || ($bundle['mix']['pricing'] ?? '') === 'fixed') ? BundleSync::mixEntry($bundle) : null;
        // Gifts of merged groups (packs, mix and match, boxes): free while the bundle line's signed _oo_free names them.
        $merged = BundleSync::mergedGifts($bundle) ?: null;
        if ($mix || $merged || array_filter($perOffer, fn ($o) => $o !== null && (($o['t'] ?? 'none') !== 'none' || ($o['g'] ?? 0) > 0))) {
            $offers[] = array_filter(['k' => 'bq', 'id' => $experience->handle, 'o' => $perOffer, 'mix' => $mix,
                'fg' => $merged, 'fk' => $merged ? BundleSync::freeKey($experience->handle) : null,
                // On a subscription the plan has its own saving; name this one so shoppers can tell them apart.
                'm' => $subscribed ? 'Bundle discount · first delivery' : ($bundle['settings']['title'] ?: 'Bundle discount')], fn ($v) => $v !== null);
        }
        // Free shipping as a tier reward (G36): from the chosen offer on. "t" maps each offer index to the
        // units its group must hold; packs merged by the cart transform carry _oo_tier = "<id>|<index>".
        $from = array_search($bundle['tiers']['free_shipping'] ?? '', array_column($bundle['offers'], 'id'), true);
        if ($from !== false) {
            $tiers = [];
            foreach (array_slice($bundle['offers'], $from, null, true) as $i => $o) {
                $tiers[(string) $i] = $o['kind'] === 'multi' ? array_sum(array_map(fn ($p) => max(1, (int) ($p['quantity'] ?? 1)), $o['products'])) : $o['quantity'];
            }
            $offers[] = ['k' => 'bship', 'id' => $experience->handle, 't' => $tiers, 'm' => 'Free shipping'];
        }
        if ($bundle['upsells']['enabled'] && $bundle['upsells']['discount_percent'] > 0 && $bundle['upsells']['products']) {
            $offers[] = ['k' => 'upsell', 'id' => $experience->handle.':u', 'v' => $bundle['upsells']['discount_percent'], 'm' => $bundle['upsells']['title'] ?: 'Add-on offer'];
        }

        return $offers;
    }

    /**
     * The function offer for a (non-bundle) experience config, or null when it gives no saving.
     */
    public static function offer(Experience $experience, array $config): ?array
    {
        $c = $config['content'] ?? [];
        $ids = fn ($list) => array_values(array_filter(array_map(
            fn ($p) => preg_match('#(\d+)$#', (string) ($p['id'] ?? ''), $m) ? $m[1] : null,
            is_array($list) ? $list : [],
        )));

        $offer = match ($experience->type) {
            'quantity-breaks' => ($tiers = collect($c['tiers'] ?? [])
                ->filter(fn ($t) => (float) ($t['discount'] ?? 0) > 0 && (int) ($t['quantity'] ?? 0) > 0)
                ->map(fn ($t) => [(int) $t['quantity'], (float) $t['discount']])
                ->values()->all()) ? [
                    'k' => 'tiers',
                    'p' => $ids($c['products'] ?? []) ?: $ids($config['targeting']['products'] ?? []),
                    'tiers' => $tiers,
                ] : null,
            'bogo' => [
                'k' => 'bogo',
                'p' => $ids($c['buy_products'] ?? []),
                'g' => $ids($c['get_products'] ?? []),
                'bq' => max(1, (int) ($c['buy_quantity'] ?? 1)),
                'gq' => max(1, (int) ($c['get_quantity'] ?? 1)),
                'v' => (float) ($c['get_discount'] ?? 100),
                'once' => ! ($c['repeat'] ?? true),
            ],
            // Checkout upsell lines are added with _oo_offer = this block, like storefront upsells.
            'product-upsells', 'cart-upsells', 'checkout-upsell' => (float) ($c['discount_percent'] ?? 0) > 0
                ? ['k' => 'upsell', 'v' => (float) $c['discount_percent']] : null,
            'free-gifts' => ! empty($c['gift_products']) && ($amounts = collect($c['thresholds'] ?? [])->pluck('amount')->filter(fn ($a) => $a !== null && $a !== '')->map(fn ($a) => (float) $a)->sort()->values()->all())
                ? ['k' => 'gift', 'th' => $amounts] : null,
            'shipping-bar' => ! empty($c['free_shipping']) && ($first = collect($c['thresholds'] ?? [])->pluck('amount')->filter(fn ($a) => $a !== null && $a !== '')->min()) !== null
                ? ['k' => 'ship', 'min' => (float) $first] : null,
            default => null,
        };

        if ($offer === null || (isset($offer['p']) && $offer['p'] === [] && $offer['k'] !== 'tiers')) {
            return null;
        }

        return $offer + array_filter(['id' => $experience->handle, 'm' => trim((string) ($c['checkout_label'] ?? '')) ?: null]);
    }

    /**
     * Creates, updates or removes the store's Growvia discounts to match its live experiences.
     */
    public function sync(Store $store): void
    {
        $experiences = Experience::with('publishedVersion')
            ->where('store_id', $store->id)
            ->where(fn ($q) => $q->whereNotNull('shopify_discount_id')->orWhere('status', 'published'))
            ->get();

        foreach ($experiences as $experience) {
            $live = $experience->status === 'published'
                && $experience->publishedVersion !== null
                && $store->allowsExperience($experience->type, $experience->publishedVersion->config)
                && Registry::has($experience->type)
                && ($experience->ends_at === null || $experience->ends_at->isFuture());
            $offers = $live ? array_merge(self::offersFor($experience, $experience->publishedVersion->config), self::versionOffers($experience, $store)) : [];

            if ($offers !== []) {
                $this->upsert($store, $experience, $offers);
            } elseif ($experience->shopify_discount_id) {
                $this->remove($store, $experience);
            }
        }
    }

    /**
     * A/B test versions of a bundle (G39): each version's own entries, marked v = "B" or "C", for
     * the lines its shoppers add (they carry _oo_v).
     */
    public static function versionOffers(Experience $experience, Store $store): array
    {
        if (! $store->planIncludes('ab_testing') || ! \App\Services\Experiments\ExperimentManager::priced($experience)) {
            return [];
        }
        $test = \App\Models\Experiments\Experiment::with('variants')->where('experience_id', $experience->id)->where('status', 'running')->first();

        return collect($test?->variants ?? [])->filter(fn ($v) => $v->key !== 'A' && $v->config && ! $v->hidden)
            ->flatMap(fn ($v) => array_map(fn ($o) => $o + ['v' => $v->key], self::offersFor($experience, $v->config)))
            ->values()->all();
    }

    private function upsert(Store $store, Experience $experience, array $offers): void
    {
        $shipping = $offers[0]['k'] === 'ship' || $offers[0]['k'] === 'bship';
        $classes = [$shipping ? 'SHIPPING' : 'PRODUCT'];
        // A bundle with a free shipping tier also needs the shipping class.
        if (! $shipping && in_array('bship', array_column($offers, 'k'), true)) {
            $classes[] = 'SHIPPING';
        }
        if ($offers[0]['k'] === 'pg') {
            $rewards = array_column($offers[0]['m'], 'r');
            $classes = array_values(array_filter([
                array_intersect($rewards, ['gift', 'choice']) ? 'PRODUCT' : null,
                array_intersect($rewards, ['percent', 'amount']) ? 'ORDER' : null,
                in_array('shipping', $rewards, true) ? 'SHIPPING' : null,
            ]));
        }
        $input = [
            // The discount's name in Shopify (and at checkout): the offer's label. For Progressive gifts
            // "m" is the list of milestones and the label is "n".
            'title' => \Illuminate\Support\Str::limit(collect([$offers[0]['m'] ?? null, $offers[0]['n'] ?? null, $experience->name])->first(fn ($v) => is_string($v) && trim($v) !== '') ?? 'Growvia offer', 250, ''),
            'startsAt' => ($experience->starts_at ?? $experience->published_at ?? now())->toIso8601String(),
            'endsAt' => $experience->ends_at?->toIso8601String(),
            'discountClasses' => $classes,
            // Growvia product offers don't stack with each other; Shopify applies the best one.
            'combinesWith' => ['productDiscounts' => $shipping || $offers[0]['k'] === 'pg', 'orderDiscounts' => true, 'shippingDiscounts' => ! $shipping],
        ];
        $value = json_encode(['offers' => $offers], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $fingerprint = 'offer:'.$experience->id.':'.md5($value.json_encode($input).$experience->shopify_discount_id);
        if (Cache::has($fingerprint)) {
            return;
        }

        if ($experience->shopify_discount_id && $this->update($store, $experience->shopify_discount_id, $input, $value)) {
            Cache::forever($fingerprint, true);

            return;
        }

        $result = $this->api->graphql($store, <<<'GQL'
            mutation Create($discount: DiscountAutomaticAppInput!) {
              discountAutomaticAppCreate(automaticAppDiscount: $discount) {
                automaticAppDiscount { discountId }
                userErrors { field message }
              }
            }
            GQL, ['discount' => $input + [
            'functionHandle' => self::FUNCTION_HANDLE,
            'metafields' => [['namespace' => '$app', 'key' => 'offers', 'type' => 'json', 'value' => $value], ['namespace' => '$app', 'key' => 'input', 'type' => 'json', 'value' => self::inputVariables($value)]],
        ]]);

        $this->assertNoErrors($result['discountAutomaticAppCreate']['userErrors'] ?? []);
        $id = $result['discountAutomaticAppCreate']['automaticAppDiscount']['discountId'] ?? null;
        if (! $id) {
            throw new RuntimeException('Shopify did not return the new discount.');
        }

        $experience->forceFill(['shopify_discount_id' => $id])->saveQuietly();
        Cache::forever('offer:'.$experience->id.':'.md5($value.json_encode($input).$id), true);
    }

    /** The function's input variables: collections that boxes are filled from, checked live at checkout. */
    public static function inputVariables(string $offersJson): string
    {
        $offers = json_decode($offersJson, true)['offers'] ?? [];

        return json_encode(['boxCollections' => array_values(array_unique(array_merge(...array_map(fn ($o) => $o['mix']['c'] ?? [], $offers ?: [[]]))))], JSON_UNESCAPED_SLASHES);
    }

    /**
     * Returns false when the discount no longer exists (deleted in Shopify admin), so it's recreated.
     */
    private function update(Store $store, string $id, array $input, string $value): bool
    {
        $result = $this->api->graphql($store, <<<'GQL'
            mutation Update($id: ID!, $discount: DiscountAutomaticAppInput!, $metafields: [MetafieldsSetInput!]!) {
              discountAutomaticAppUpdate(id: $id, automaticAppDiscount: $discount) {
                automaticAppDiscount { discountId }
                userErrors { field message }
              }
              metafieldsSet(metafields: $metafields) { userErrors { field message } }
            }
            GQL, ['id' => $id, 'discount' => $input, 'metafields' => [
            ['ownerId' => $id, 'namespace' => '$app', 'key' => 'offers', 'type' => 'json', 'value' => $value],
            ['ownerId' => $id, 'namespace' => '$app', 'key' => 'input', 'type' => 'json', 'value' => self::inputVariables($value)],
        ]]);

        $errors = $result['discountAutomaticAppUpdate']['userErrors'] ?? [];
        if ($errors !== [] && collect($errors)->contains(fn ($e) => stripos($e['message'] ?? '', 'not exist') !== false || stripos($e['message'] ?? '', 'not found') !== false)) {
            return false;
        }

        $this->assertNoErrors([...$errors, ...($result['metafieldsSet']['userErrors'] ?? [])]);

        return true;
    }

    private function remove(Store $store, Experience $experience): void
    {
        $result = $this->api->graphql($store, <<<'GQL'
            mutation Remove($id: ID!) {
              discountAutomaticDelete(id: $id) { userErrors { field message } }
            }
            GQL, ['id' => $experience->shopify_discount_id]);

        // Already deleted in Shopify admin is fine.
        $errors = collect($result['discountAutomaticDelete']['userErrors'] ?? [])
            ->reject(fn ($e) => stripos($e['message'] ?? '', 'not exist') !== false || stripos($e['message'] ?? '', 'not found') !== false)
            ->all();
        $this->assertNoErrors($errors);

        $experience->forceFill(['shopify_discount_id' => null])->saveQuietly();
    }

    private function assertNoErrors(array $errors): void
    {
        if ($errors !== []) {
            throw new RuntimeException('Discount setup failed: '.($errors[0]['message'] ?? 'unknown error'));
        }
    }
}
