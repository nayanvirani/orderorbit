<?php

namespace App\Services\Experiences;

use App\Experiences\BundleSchema;
use App\Experiences\Factual;
use App\Experiences\GiftSchema;
use App\Experiences\Parts;
use App\Experiences\Registry;
use App\Experiences\Schema;
use App\Models\Experience;
use App\Models\Experiments\Experiment;
use App\Models\RecentPurchase;
use App\Models\Store;
use App\Services\SalesPop\RecentOrders;
use App\Services\Shopify\AdminApi;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Publishes the store's live experiences to an app-owned metafield on the app
 * installation. The theme app extension reads it in Liquid
 * (app.metafields.orderorbit.experiences), so nothing is injected into the theme
 * and the storefront never calls our servers to render.
 */
class StorefrontPublisher
{
    public const NAMESPACE = 'orderorbit';

    public const KEY = 'experiences';

    public function __construct(
        private readonly AdminApi $api,
        private readonly OfferSync $offers,
        private readonly BundleSync $bundles,
    ) {}

    /** Shop metafield read by the checkout UI extension ($app namespace = app-owned). */
    public const CHECKOUT_NAMESPACE = '$app';

    public const CHECKOUT_KEY = 'checkout';

    /** Shop metafield read by the customer account extension (through the Customer Account API). */
    public const ACCOUNT_KEY = 'account';

    /**
     * The theme's experiences (storefront blocks and the app embed).
     */
    public function payload(Store $store): array
    {
        $experiences = collect($this->live($store))
            ->reject(fn (array $e) => in_array(Registry::type($e['type'])['surface'], Schema::CHECKOUT_SURFACES, true))
            ->values()->all();

        // Segments and rules (oo-audiences.js), when the plan includes personalization.
        $personalization = \App\Services\Audiences\Audiences::payload($store, array_column($experiences, 'id'));

        // Review apps (G30 step 1): real star ratings for the offers' products.
        $ratings = app(\App\Services\Reviews\ProductRatings::class)->forData($store, $experiences);

        return [
            'v' => 1,
            'currency' => $store->currency,
            'updated_at' => now()->toIso8601String(),
            'experiences' => $experiences,
        ] + ($personalization ? ['p' => $personalization] : []) + ($ratings ? ['ratings' => $ratings] : [])
            // Review apps, step 2 (G30): synced reviews for the Review card and carousel blocks.
            + (($reviews = \App\Services\Integrations\ReviewSync::forStorefront($store)) ? ['reviews' => $reviews] : []);
    }

    /**
     * What the checkout UI extension reads: checkout, Thank You and Order Status blocks, plus the
     * live Progressive gifts campaign that the shipping-progress and free-gift blocks follow.
     */
    public function checkoutPayload(Store $store): array
    {
        $live = collect($this->live($store));

        return [
            'v' => 1,
            'currency' => $store->currency,
            'updated_at' => now()->toIso8601String(),
            'experiences' => $live->filter(fn (array $e) => in_array(Registry::type($e['type'])['surface'], Schema::CHECKOUT_SURFACES, true) && Registry::type($e['type'])['surface'] !== 'account')->values()->all(),
            'gifts' => ($gifts = $live->firstWhere('type', 'progressive-gifts')) ? array_intersect_key($gifts, array_flip(['id', 'content'])) : null,
            'gift_auto' => \App\Support\Features::enabled('checkout_gift_auto', $store),
            // Review apps, step 2 (G30): synced reviews for the checkout reviews block, and the review
            // app for the Thank You "Ask for a review" links.
            'reviews' => \App\Services\Integrations\ReviewSync::forStorefront($store),
            'review_app' => collect(\App\Services\Integrations\ReviewSync::connected($store))->pluck('provider')->first(),
        ];
    }

    /**
     * What the customer account extension reads: the live account blocks and the storefront URL
     * (for reorder and product links). No secrets: customers can read it.
     */
    public function accountPayload(Store $store, ?string $storefrontUrl = null): array
    {
        return [
            'v' => 1,
            'currency' => $store->currency,
            'shop_url' => rtrim($storefrontUrl ?: 'https://'.$store->shop_domain, '/'),
            'updated_at' => now()->toIso8601String(),
            'experiences' => collect($this->live($store))->filter(fn (array $e) => Registry::type($e['type'])['surface'] === 'account')
                ->map(fn (array $e) => array_diff_key($e, array_flip(['targeting', 'behavior'])) + ['targeting' => array_intersect_key($e['targeting'] ?? [], ['countries' => 1])])
                ->values()->all(),
        ] + (\App\Support\Features::killed('customer_accounts') ? [] : \App\Services\OrderPage\OrderPage::accountPayload($store));
    }

    /** Whether an emergency-off switch hides this type of experience right now. */
    public static function switchedOff(string $type): bool
    {
        $surface = Registry::type($type)['surface'] ?? '';

        return match (true) {
            $type === 'sales-pop' => \App\Support\Features::killed('sales_pop') || \App\Support\Features::killed('storefront_widgets'),
            in_array($surface, ['checkout', 'thank-you'], true) => \App\Support\Features::killed('checkout_blocks'),
            $surface === 'account' => \App\Support\Features::killed('customer_accounts'),
            $surface === 'post-purchase' => \App\Support\Features::killed('post_purchase'),
            default => \App\Support\Features::killed('storefront_widgets'),
        };
    }

    /**
     * Every live experience in the storefront payload shape, highest priority first.
     */
    private function live(Store $store): array
    {
        // Running A/B tests: the storefront picks each visitor's variant (oo-experiments.js).
        $tests = Experiment::with('variants')->where('store_id', $store->id)->where('status', 'running')->get()->keyBy('experience_id');

        return Experience::with('publishedVersion')
            ->where('store_id', $store->id)
            // No plan: nothing shows.
            ->when(! $store->hasPlanAccess(), fn ($q) => $q->whereRaw('1 = 0'))
            ->where('status', 'published')
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->get()
            ->filter(fn (Experience $e) => $e->publishedVersion !== null && Registry::has($e->type))
            // A feature removed from the plan (or from this store) stops showing at once.
            ->filter(fn (Experience $e) => $store->allowsExperience($e->type, $e->publishedVersion->config))
            // Only factual content reaches shoppers (App Store requirement 1.1.4).
            ->filter(fn (Experience $e) => Factual::allowed($e->type, $e->publishedVersion->template_key, $e->publishedVersion->config))
            // Emergency off (Internal Admin › Feature flags) hides a part of Growvia for every store.
            ->reject(fn (Experience $e) => self::switchedOff($e->type))
            ->map(function (Experience $e) use ($store, $tests) {
                $config = Factual::clean($e->type, $e->publishedVersion->config);
                if ($e->type === 'bundles') {
                    $config = BundleSchema::payload(BundleSchema::normalize($config)[0]) + ['analytics' => $config['analytics'] ?? []];
                } elseif ($e->type === 'progressive-gifts') {
                    $config = GiftSchema::payload(GiftSchema::normalize($config)[0]) + ['analytics' => $config['analytics'] ?? []];
                }

                // Texts and visibility: hidden storefront parts become a scoped CSS rule.
                if ($hidden = Parts::css($e->type, (array) ($config['content']['hide'] ?? []))) {
                    $config['design']['custom_css'] = trim(($config['design']['custom_css'] ?? '')."\n".$hidden);
                }
                // Element colours (G37) become scoped CSS too; the storefront doesn't need the list itself.
                if ($colours = \App\Experiences\Elements::css($e->type, (array) ($config['design']['elements'] ?? []))) {
                    $config['design']['custom_css'] = trim(($config['design']['custom_css'] ?? '')."\n".$colours);
                }
                // Text and layout per screen size (G37), scoped to this offer's block.
                if ($layout = \App\Experiences\Layout::css($e->type, json_decode(json_encode($config['design']['layout'] ?? []), true) ?: [], $e->handle)) {
                    $config['design']['custom_css'] = trim(($config['design']['custom_css'] ?? '')."\n".$layout);
                }
                unset($config['design']['elements'], $config['design']['layout']);

                if ($e->type === 'sales-pop') {
                    // Real recent purchases come from Growvia's public feed for this store.
                    $config['content']['feed'] = route('sales-pop.feed', ['shop' => $store->shop_domain, 'days' => $config['content']['max_age_days'] ?? 7]);
                }

                if ($e->type === 'countdown') {
                    // Daily cutoffs count in the store's time zone.
                    $config['content']['tz'] = $store->timezone ?: 'UTC';
                }

                return [
                    'id' => $e->handle,
                    'type' => $e->type,
                    'template' => $e->publishedVersion->template_key,
                    'style' => Registry::template($e->type, $e->publishedVersion->template_key)['style'] ?? 'card',
                    'version' => $e->publishedVersion->version,
                    'priority' => (int) ($config['behavior']['priority'] ?? 50),
                    'starts_at' => $e->starts_at?->toIso8601String(),
                    'ends_at' => $e->ends_at?->toIso8601String(),
                    'content' => $config['content'] ?? [],
                    'design' => $config['design'] ?? [],
                    'behavior' => $config['behavior'] ?? [],
                    'targeting' => $config['targeting'] ?? [],
                    'analytics' => $config['analytics'] ?? [],
                ] + (isset($tests[$e->id]) && $store->planIncludes('ab_testing') ? ['x' => $this->experiment($e, $tests[$e->id], $store)] : []);
            })
            ->sortByDesc('priority')
            ->values()
            ->all();
    }

    public function sync(Store $store): array
    {
        // Bundles and savings go live (or stop) before the storefront starts (or stops) promising them.
        $this->bundles->sync($store);
        $this->offers->sync($store);

        return $this->publish($store);
    }

    /**
     * Writes what the storefront, checkout and customer accounts read, without touching bundles or
     * discounts (the daily review-stars refresh uses this alone).
     */
    public function publish(Store $store): array
    {
        $payload = $this->payload($store);
        $this->primeSalesPop($store, $payload);
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if (strlen($json) > 1_500_000) {
            Log::warning('Storefront payload is close to the metafield size limit', ['store' => $store->shop_domain, 'bytes' => strlen($json)]);
        }

        $owners = $this->api->graphql($store, '{ currentAppInstallation { id } shop { id primaryDomain { url } } }');
        $metafields = [[
            'ownerId' => $owners['currentAppInstallation']['id'],
            'namespace' => self::NAMESPACE,
            'key' => self::KEY,
            'type' => 'json',
            'value' => $json,
        ]];
        // Widget translations (G22): one copy of the offers per store language; the theme picks the
        // shopper's language and falls back to the default copy above.
        $languages = [];
        if (\App\Services\Translations\OfferTranslations::enabled($store)) {
            $translator = app(\App\Services\Translations\OfferTranslations::class);
            $translations = \App\Services\Translations\OfferTranslations::forStore($store);
            foreach (array_slice(array_keys($translator->languages($store)), 0, 20) as $locale) {
                if (! preg_match('/^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,4})?$/', $locale)) {
                    continue;
                }
                $languages[] = $locale;
                $metafields[] = ['ownerId' => $owners['currentAppInstallation']['id'], 'namespace' => self::NAMESPACE, 'key' => self::KEY.'_'.$locale, 'type' => 'json',
                    'value' => json_encode(['experiences' => $translator->apply($payload['experiences'], $translations, $locale)] + $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)];
            }
        }
        $this->removeStaleLanguages($store, $owners['currentAppInstallation']['id'], $languages);
        // Checkout extensions can't read app-installation metafields, so their blocks go on the shop.
        if (! empty($owners['shop']['id'])) {
            $metafields[] = [
                'ownerId' => $owners['shop']['id'],
                'namespace' => self::CHECKOUT_NAMESPACE,
                'key' => self::CHECKOUT_KEY,
                'type' => 'json',
                'value' => json_encode($this->checkoutPayload($store), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ];
            // Customer account pages read the shop through the Customer Account API, which needs
            // a definition that lets customer accounts read this metafield.
            $this->ensureAccountDefinition($store);
            $metafields[] = [
                'ownerId' => $owners['shop']['id'],
                'namespace' => self::CHECKOUT_NAMESPACE,
                'key' => self::ACCOUNT_KEY,
                'type' => 'json',
                'value' => json_encode($this->accountPayload($store, $owners['shop']['primaryDomain']['url'] ?? null), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ];
        }

        $result = $this->api->graphql($store, <<<'GQL'
            mutation Publish($metafields: [MetafieldsSetInput!]!) {
              metafieldsSet(metafields: $metafields) { userErrors { field message } }
            }
            GQL, ['metafields' => $metafields]);

        if (! empty($result['metafieldsSet']['userErrors'])) {
            throw new RuntimeException('Publishing failed: '.$result['metafieldsSet']['userErrors'][0]['message']);
        }

        return $payload;
    }

    /** A running test in the storefront payload: its audience and each variant's changes. */
    private function experiment(Experience $experience, Experiment $test, Store $store): array
    {
        // Audience-targeted tests are Advanced experimentation; without it the test runs for everyone.
        $audience = $test->audience ?? [];
        if (! $store->planIncludes('ab_testing_advanced')) {
            unset($audience['segments']);
        }

        // Uneven splits are Traffic allocation & guardrails; without it every variant gets an equal share.
        $even = ! $store->planIncludes('ab_traffic_guardrails');
        $count = max(1, $test->variants->count());

        return [
            'id' => $test->handle,
            'audience' => (object) $audience,
            // Versions with their own prices: the storefront records the shopper's version for checkout.
            'priced' => \App\Services\Experiments\ExperimentManager::priced($experience) ?: null,
            'variants' => $test->variants->values()->map(fn ($v, $i) => $v->key !== 'A' && $v->config && ! $v->hidden ? [
                // A priced version (G39): its whole offer, and "pv" so its cart lines carry _oo_v.
                'key' => $v->key,
                'alloc' => $even ? intdiv(100, $count) + ($i < 100 % $count ? 1 : 0) : $v->allocation,
                'pv' => $v->key,
            ] + array_intersect_key($experience->type === 'progressive-gifts' ? GiftSchema::payload(GiftSchema::normalize($v->config)[0]) : BundleSchema::payload(BundleSchema::normalize($v->config)[0]), array_flip(['content', 'design'])) : array_filter([
                'key' => $v->key,
                'alloc' => $even ? intdiv(100, $count) + ($i < 100 % $count ? 1 : 0) : $v->allocation,
                // A variant that would show made-up content shows nothing instead (requirement 1.1.4).
                'hidden' => $v->hidden || ! Factual::allowed($experience->type, $v->key !== 'A' && $v->template_key ? $v->template_key : $experience->publishedVersion?->template_key,
                    ['content' => array_merge($experience->publishedVersion?->config['content'] ?? [], $v->content ?: [])]) ? true : null,
                'template' => $v->key !== 'A' ? $v->template_key : null,
                'style' => $v->key !== 'A' && $v->template_key ? (Registry::template($experience->type, $v->template_key)['style'] ?? null) : null,
                'content' => $v->content ? (Factual::clean($experience->type, ['content' => $v->content])['content'] ?: null) : null,
                'design' => $v->design ?: null,
            ], fn ($x) => $x !== null))->values()->all(),
        ];
    }

    /** Language copies written before for languages no longer published (or translations turned off) are removed. */
    private function removeStaleLanguages(Store $store, string $owner, array $languages): void
    {
        $before = (array) ($store->capability('translated_languages') ?? []);
        $stale = array_values(array_diff($before, $languages));
        if ($stale) {
            try {
                $this->api->graphql($store, 'mutation ($m: [MetafieldIdentifierInput!]!) { metafieldsDelete(metafields: $m) { userErrors { message } } }',
                    ['m' => array_map(fn ($l) => ['ownerId' => $owner, 'namespace' => self::NAMESPACE, 'key' => self::KEY.'_'.$l], $stale)]);
            } catch (\Throwable $e) {
                report($e);
            }
        }
        if ($before !== $languages) {
            $store->forceFill(['capabilities' => array_merge($store->capabilities ?? [], ['translated_languages' => $languages])])->save();
        }
    }

    private function ensureAccountDefinition(Store $store): void
    {
        $key = "account-metafield-definition:{$store->id}";
        if (Cache::get($key)) {
            return;
        }
        try {
            $result = $this->api->graphql($store, <<<'GQL'
                mutation ($definition: MetafieldDefinitionInput!) {
                  metafieldDefinitionCreate(definition: $definition) { createdDefinition { id } userErrors { code message } }
                }
                GQL, ['definition' => [
                'name' => 'Growvia account blocks', 'namespace' => self::CHECKOUT_NAMESPACE, 'key' => self::ACCOUNT_KEY,
                'ownerType' => 'SHOP', 'type' => 'json', 'access' => ['customerAccount' => 'READ'],
            ]]);
            $error = $result['metafieldDefinitionCreate']['userErrors'][0] ?? null;
            if ($error === null || ($error['code'] ?? '') === 'TAKEN') {
                Cache::forever($key, true);
            } else {
                Log::warning('Account metafield definition not created', ['store' => $store->shop_domain, 'error' => $error['message'] ?? null]);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * A newly published Sales pop starts with the store's recent orders instead of waiting
     * for the next one.
     */
    private function primeSalesPop(Store $store, array $payload): void
    {
        if (! collect($payload['experiences'])->contains('type', 'sales-pop') || ! $store->hasScope('read_orders')
            || RecentPurchase::where('store_id', $store->id)->exists()) {
            return;
        }

        try {
            app(RecentOrders::class)->import($store);
        } catch (\Throwable $e) {
            Log::info('Sales pop: importing recent orders failed', ['store' => $store->shop_domain, 'error' => $e->getMessage()]);
        }
    }
}
