<?php

namespace App\Experiences;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * The Bundles module (MoonBundle-style): bundle types, their ready-made models
 * (templates), and the bundle config: settings, offers, mix & match slots,
 * gifts, upsells, savings summary and design.
 *
 * Pricing: offers of one product (quantity breaks, variant offers) get their
 * saving from the Growvia discount function; offers of several products and
 * mix & match merge into one cart line through the cart transform. Gifts ride
 * along in the same group and are free when the offer qualifies.
 */
class BundleSchema
{
    public const TYPES = [
        'quantity-breaks' => [
            'label' => 'Quantity breaks',
            'lead' => 'Buy more, pay less.',
            'example' => 'Buy one = normal price. Buy two = −20%.',
            'goal' => 'Encourage multiple purchases of the same product.',
            'offer_kinds' => ['quantity'],
        ],
        'quantity-gifts' => [
            'label' => 'Quantity breaks + gifts',
            'lead' => 'Buy more and unlock gifts.',
            'example' => '2 products = 1 gift. 3 products = 2 gifts.',
            'goal' => 'Boost the cart with rewards.',
            // A tier can also be a mix of products (2x serum + 1x cream): priced by the cart transform.
            'offer_kinds' => ['quantity', 'multi'],
        ],
        // A catalog entry: the tiered gift bundle templates (G36), released with the tiered_gifts flag.
        'tiered-gifts' => [
            'label' => 'Tiered gift bundle',
            'lead' => 'Buy more, unlock free gifts and free shipping.',
            'example' => 'Buy 2 = 1 gift. Buy 3 = 2 gifts and free shipping.',
            'goal' => 'Raise order value with a sale-style bundle.',
            'offer_kinds' => [],
            'catalog' => true,
            'flag' => 'tiered_gifts',
        ],
        'variant-offers' => [
            'label' => 'Variant offers',
            'lead' => 'Choose a variant and get a better price.',
            'example' => 'Pack of 10 = $15. Pack of 25 = $30 (−20%).',
            'goal' => 'Highlight high-value variants.',
            'offer_kinds' => ['mono'],
        ],
        'mix-match' => [
            'label' => 'Bundle builder & mix and match',
            'lead' => 'Let customers build their own pack.',
            'example' => 'Choose 3 products from 10 = −15%.',
            'goal' => 'Personalise the shopping experience.',
            'offer_kinds' => [],
        ],
        // G44: shoppers add any quantity of each item; tiers by total quantity, priced by the Growvia discount.
        'mix-tiers' => [
            'label' => 'Mix and match quantity tiers',
            'lead' => 'Pick any items, any quantity: the more in the box, the better the deal.',
            'example' => '2+1 free, 3+2 free, or 3 for 99€.',
            'goal' => 'Sell more units with a box shoppers fill their way.',
            'offer_kinds' => [],
            'flag' => 'mix_match_tiers',
        ],
        'fixed' => [
            'label' => 'Fixed bundle',
            'lead' => 'Buy a product pack and save.',
            'example' => 'Buy A B C together = −15%.',
            'goal' => 'Increase cart value.',
            'offer_kinds' => ['multi', 'quantity'],
        ],
        'fixed-gifts' => [
            'label' => 'Fixed bundle + gifts',
            'lead' => 'Buy a pack and unlock gifts.',
            'example' => 'A B C = 2 gifts offered.',
            'goal' => 'Increase the perceived value of the bundle.',
            'offer_kinds' => ['multi', 'quantity'],
        ],
        'byob' => [
            'label' => 'Build your own box',
            'lead' => 'Shoppers fill a box with the items and quantities they want.',
            'example' => 'Any 6 to 12 items. 12 or more = −20%.',
            'goal' => 'Sell more items per order with a box shoppers design.',
            'offer_kinds' => [],
        ],
        // A catalog entry: its models are quantity, pack and mix & match bundles with subscriptions on.
        'subscription' => [
            'label' => 'Subscription bundle',
            'lead' => 'Subscribe to a bundle and save on every delivery.',
            'example' => '2 bottles every month = −10% + subscription price.',
            'goal' => 'Turn one-time buyers into recurring revenue.',
            'offer_kinds' => [],
            'catalog' => true,
        ],
    ];

    /** How the subscribe option is shown in a bundle. */
    public const SUBSCRIPTION_LAYOUTS = ['cards' => 'Two option cards', 'toggle' => 'Toggle', 'checkbox' => 'Checkbox'];

    public const OFFER_KINDS = ['quantity' => 'Quantity break', 'multi' => 'Multi-products', 'mono' => 'Mono-product'];

    public const DISCOUNTS = ['percentage' => '% off', 'amount' => 'Amount off', 'fixed_price' => 'Fixed price', 'none' => 'No discount'];

    public const PRESETS = [
        'black' => ['accent' => '#111111', 'selected_background' => '#f4f4f4', 'button_background' => '#111111', 'label_background' => '#111111'],
        'pink' => ['accent' => '#e0147b', 'selected_background' => '#fdf0f6', 'button_background' => '#e0147b', 'label_background' => '#e0147b'],
        'orange' => ['accent' => '#f06a0f', 'selected_background' => '#fff4ec', 'button_background' => '#f06a0f', 'label_background' => '#f06a0f'],
        'yellow' => ['accent' => '#d9a400', 'selected_background' => '#fffbea', 'button_background' => '#d9a400', 'label_background' => '#d9a400'],
        'green' => ['accent' => '#12915a', 'selected_background' => '#effaf4', 'button_background' => '#12915a', 'label_background' => '#12915a'],
        'blue' => ['accent' => '#2448ff', 'selected_background' => '#eff2ff', 'button_background' => '#2448ff', 'label_background' => '#2448ff'],
        'purple' => ['accent' => '#7b2ff2', 'selected_background' => '#f5efff', 'button_background' => '#7b2ff2', 'label_background' => '#7b2ff2'],
        'red' => ['accent' => '#d92d20', 'selected_background' => '#fff1f0', 'button_background' => '#d92d20', 'label_background' => '#d92d20'],
        'night' => ['accent' => '#8b7bff', 'selected_background' => '#221d4f', 'button_background' => '#8b7bff', 'label_background' => '#8b7bff', 'background' => '#14112f', 'text' => '#ffffff', 'muted' => '#b9b5dc', 'border' => '#2e2a5a', 'gift_background' => '#1d1946', 'summary_background' => '#183a2c', 'summary_text' => '#6ee7b7', 'badge_background' => '#3a1830', 'badge_text' => '#ff8fb3'],
        'luxe' => ['accent' => '#c9a45c', 'selected_background' => '#241f1a', 'button_background' => '#c9a45c', 'button_text' => '#1a1714', 'label_background' => '#c9a45c', 'label_text' => '#1a1714', 'background' => '#1a1714', 'text' => '#f5efe4', 'muted' => '#bfb39f', 'border' => '#3a332a', 'gift_background' => '#241f1a', 'summary_background' => '#2a241c', 'summary_text' => '#e5c886', 'badge_background' => '#3a2f1c', 'badge_text' => '#e5c886'],
        'sage' => ['accent' => '#2f6f5e', 'selected_background' => '#eef6f2', 'button_background' => '#2f6f5e', 'label_background' => '#2f6f5e', 'gift_background' => '#f3f8f5', 'summary_background' => '#e6f2ec', 'summary_text' => '#1f5446'],
        'berry' => ['accent' => '#a3214f', 'selected_background' => '#fbeff3', 'button_background' => '#a3214f', 'label_background' => '#a3214f', 'background' => '#fffafb', 'border' => '#efd5de', 'summary_background' => '#fbe7ee', 'summary_text' => '#8a1c43'],
    ];

    /** Visual skins: each bundle template has its own look (header, offer cards, selection and button). */
    public const SKINS = ['classic', 'tiles', 'promo', 'spotlight', 'minimal', 'gift', 'ribbon', 'soft', 'cards', 'list', 'night', 'market', 'outline', 'fbt', 'checklist', 'luxe', 'subscribe', 'refill', 'box', 'boxgrid', 'boxlist', 'boxdark', 'tiered'];

    /**
     * Ready-made models per bundle type. "layout" and "style" pick the storefront
     * rendering; "offers" and the rest override the type defaults.
     */
    public static function models(): array
    {
        return [
            'qb-classic' => ['type' => 'quantity-breaks', 'name' => 'Classic quantity breaks', 'description' => 'Stacked tiers with a “Most popular” ribbon on the middle offer.', 'layout' => 'vertical', 'skin' => 'classic', 'design' => ['preset' => 'black']],
            'qb-horizontal' => ['type' => 'quantity-breaks', 'name' => 'Horizontal tiers', 'description' => 'Tiers side by side with progressive discounts.', 'layout' => 'horizontal', 'skin' => 'tiles', 'design' => ['preset' => 'purple', 'radius' => 16, 'border_width' => 1]],
            'qb-bogo' => ['type' => 'quantity-breaks', 'name' => '1 bought = 1 free', 'description' => 'BOGO-style offers: two for the price of one, four for the price of two.', 'layout' => 'vertical',
                'offers' => [
                    self::quantityOffer(2, 'percentage', 50, '1 bought = 1 free', '2 products for the price of one'),
                    self::quantityOffer(4, 'percentage', 50, '2 bought = 2 free', '4 products for the price of 2', label: 'Most advantageous offer', highlight: true),
                ], 'skin' => 'promo', 'design' => ['preset' => 'red', 'radius' => 6]],
            'qb-inversion' => ['type' => 'quantity-breaks', 'name' => 'Quantity inversion offer', 'description' => 'Leads with the 2-product offer and an extra-discount banner, then the single product.', 'layout' => 'vertical',
                'offers' => [
                    self::quantityOffer(2, 'percentage', 20, '2 Products', 'You save {saving}', label: '20% Additional discount', highlight: true, preselected: true),
                    self::quantityOffer(1, 'none', 0, '1 Product', 'Standard price'),
                ], 'skin' => 'spotlight', 'design' => ['preset' => 'orange', 'radius' => 14]],
            'qb-compact' => ['type' => 'quantity-breaks', 'name' => 'Compact selector', 'description' => 'A slim radio list that fits tight product pages.', 'layout' => 'vertical', 'style' => 'compact', 'skin' => 'minimal', 'design' => ['preset' => 'black', 'radius' => 8, 'border_width' => 1, 'offer_title_size' => 15, 'price_size' => 16]],

            'qg-classic' => ['type' => 'quantity-gifts', 'name' => 'Quantity breaks + gifts', 'description' => 'Each tier unlocks more free gifts, shown under the offers.', 'layout' => 'vertical', 'skin' => 'gift', 'design' => ['preset' => 'pink', 'radius' => 18]],
            'qg-tiered' => ['type' => 'quantity-gifts', 'group' => 'tiered-gifts', 'name' => 'Tiered gift bundle · Berry', 'description' => 'Ready to publish: Buy 1, Buy 2 + 1 gift, Buy 3 + 2 gifts and free shipping. Just choose your gift products.', 'layout' => 'vertical', 'skin' => 'tiered', 'design' => ['preset' => 'berry', 'radius' => 12, 'accent' => '#7d1420', 'selected_background' => '#f5e6e8', 'button_background' => '#7d1420', 'label_background' => '#7d1420', 'background' => '#ffffff', 'border' => '#e2b8bf', 'gift_background' => '#f6eaec', 'summary_background' => '#f3f2ea', 'summary_text' => '#15181c']] + self::tieredTemplate(),
            'qg-tiered-sage' => ['type' => 'quantity-gifts', 'group' => 'tiered-gifts', 'name' => 'Tiered gift bundle · Sage', 'description' => 'The same ready-made tiered gift bundle in calm greens.', 'layout' => 'vertical', 'skin' => 'tiered', 'design' => ['preset' => 'sage', 'radius' => 12, 'accent' => '#1f5446', 'selected_background' => '#e6f2ec', 'button_background' => '#1f5446', 'label_background' => '#1f5446', 'background' => '#ffffff', 'border' => '#b9d3c7', 'gift_background' => '#eef4f1', 'summary_background' => '#f3f2ea', 'summary_text' => '#15181c']] + self::tieredTemplate(),
            'qg-horizontal' => ['type' => 'quantity-gifts', 'name' => 'Gift tiers side by side', 'description' => 'Horizontal tiers with the gifts each one unlocks.', 'layout' => 'horizontal', 'skin' => 'ribbon', 'design' => ['preset' => 'yellow', 'radius' => 12]],

            'vo-classic' => ['type' => 'variant-offers', 'name' => 'Classic variant offers', 'description' => 'One card per pack size or variant, each with its own price.', 'layout' => 'vertical', 'skin' => 'soft', 'design' => ['preset' => 'blue', 'radius' => 22, 'border_width' => 1]],
            'vo-grid' => ['type' => 'variant-offers', 'name' => 'Variant cards', 'description' => 'Variant offers as a grid of cards.', 'layout' => 'grid', 'skin' => 'cards', 'design' => ['preset' => 'green', 'radius' => 16]],

            'mm-bundler' => ['type' => 'mix-match', 'name' => 'Mix & match — bundler', 'description' => 'Product slots in a list with progressive discounts as the bundle fills.', 'layout' => 'vertical', 'skin' => 'list', 'design' => ['preset' => 'purple', 'radius' => 12]],
            'mm-slots' => ['type' => 'mix-match', 'name' => 'Mix & match — slot cards', 'description' => 'A row of slot cards shoppers fill one by one.', 'layout' => 'horizontal', 'skin' => 'night', 'design' => ['preset' => 'night', 'radius' => 14]],
            'mt-grid' => ['type' => 'mix-tiers', 'name' => 'Quantity tiers · grid and slider', 'description' => 'Product tiles with Add and − / +, tiers on a slider with the price per unit. Buy 2 get 1, buy 3 get 2.', 'layout' => 'grid', 'skin' => 'mixtiers', 'design' => ['preset' => 'black', 'radius' => 12]],
            'mt-cards' => ['type' => 'mix-tiers', 'name' => 'Quantity tiers · list and cards', 'description' => 'A list with steppers and the tiers as cards: 2 = −10%, 3 = −20%.', 'layout' => 'vertical', 'skin' => 'mixtiers', 'design' => ['preset' => 'black', 'radius' => 12],
                'mt' => ['layout' => 'list', 'tier_style' => 'cards', 'rule' => 'percent', 'tiers' => [['count' => 2, 'value' => 10], ['count' => 3, 'value' => 20]]]],
            'mt-row' => ['type' => 'mix-tiers', 'name' => 'Quantity tiers · swipe row, set price', 'description' => 'Items in a swipe row and set prices: 3 for 99€, 6 for 179€.', 'layout' => 'horizontal', 'skin' => 'mixtiers', 'design' => ['preset' => 'black', 'radius' => 12],
                'mt' => ['layout' => 'row', 'rule' => 'fixed', 'tiers' => [['count' => 3, 'value' => 99], ['count' => 6, 'value' => 179]]]],
            'mm-grid' => ['type' => 'mix-match', 'name' => 'Mix & match — product grid', 'description' => 'Pick straight from a grid of products with a live bundle total.', 'layout' => 'grid', 'skin' => 'market', 'design' => ['preset' => 'orange', 'radius' => 14]],

            'fx-classic' => ['type' => 'fixed', 'name' => 'Classic fixed bundle', 'description' => 'The single product or the full pack, with the pack’s products listed.', 'layout' => 'vertical', 'skin' => 'outline', 'design' => ['preset' => 'blue', 'radius' => 4, 'selected_background' => '#ffffff']],
            'fx-fbt' => ['type' => 'fixed', 'name' => 'Frequently bought together', 'description' => 'Products side by side with plus signs and one total.', 'layout' => 'horizontal', 'style' => 'fbt', 'skin' => 'fbt', 'design' => ['preset' => 'black', 'radius' => 12]],
            'fx-checklist' => ['type' => 'fixed', 'name' => 'Complete the set', 'description' => 'A checklist of the pack’s products with the saving highlighted.', 'layout' => 'vertical', 'style' => 'checklist', 'skin' => 'checklist', 'design' => ['preset' => 'green', 'radius' => 10]],

            // Subscription bundles: listed under "Subscription bundle" (group), built on the bundle types above.
            'sb-tiers' => ['type' => 'quantity-breaks', 'group' => 'subscription', 'name' => 'Subscribe & save tiers', 'description' => 'Quantity tiers with one-time or subscribe cards; the subscription is preselected.', 'layout' => 'vertical', 'skin' => 'subscribe', 'design' => ['preset' => 'sage', 'radius' => 14],
                'offers' => [
                    self::quantityOffer(1, 'none', 0, '1 bottle', 'Every delivery'),
                    self::quantityOffer(2, 'percentage', 10, '2 bottles', 'You save {saving} on your first delivery', label: 'Most popular', highlight: true, preselected: true),
                    self::quantityOffer(3, 'percentage', 15, '3 bottles', 'You save {saving} on your first delivery'),
                ],
                'settings' => ['title' => 'Subscribe & save', 'subtitle' => 'Pick a pack and how often it arrives'],
                'subscription' => ['enabled' => true, 'layout' => 'cards', 'default' => 'subscribe']],
            'sb-set' => ['type' => 'fixed', 'group' => 'subscription', 'name' => 'Refill set subscription', 'description' => 'A product set delivered on repeat, with a subscribe toggle and its benefits.', 'layout' => 'vertical', 'style' => 'checklist', 'skin' => 'refill', 'design' => ['preset' => 'berry', 'radius' => 18],
                'offers' => [
                    self::offer(['id' => 'm1', 'kind' => 'multi', 'title' => 'The complete routine', 'subtitle' => 'You save {saving} on your first delivery', 'discount_type' => 'percentage', 'discount_value' => 10, 'label' => 'Refill set', 'highlight' => true, 'preselected' => true]),
                ],
                'settings' => ['title' => 'Your routine, on repeat', 'subtitle' => 'The full set, delivered when you need it'],
                'subscription' => ['enabled' => true, 'layout' => 'toggle', 'default' => 'subscribe']],
            'sb-box' => ['type' => 'mix-match', 'group' => 'subscription', 'name' => 'Build your subscription box', 'description' => 'Shoppers fill a box and choose how often it arrives.', 'layout' => 'grid', 'skin' => 'box', 'design' => ['preset' => 'orange', 'radius' => 16],
                'settings' => ['title' => 'Build your box', 'subtitle' => 'Choose 3 favourites, delivered on your schedule'],
                'subscription' => ['enabled' => true, 'layout' => 'checkbox', 'default' => 'subscribe', 'subscribe_label' => 'Deliver my box on repeat']],

            // Build your own box: any quantities of the box's products, between a minimum and a maximum.
            'byob-grid' => ['type' => 'byob', 'name' => 'Box builder grid', 'description' => 'Products with quantity buttons and a live box tracker.', 'layout' => 'grid', 'skin' => 'boxgrid', 'design' => ['preset' => 'purple', 'radius' => 14],
                'settings' => ['title' => 'Build your box', 'subtitle' => 'Choose {min} to {max} items. The more you add, the more you save.']],
            'byob-list' => ['type' => 'byob', 'name' => 'Box builder list', 'description' => 'A compact list with quantity buttons, for smaller ranges.', 'layout' => 'vertical', 'skin' => 'boxlist', 'design' => ['preset' => 'green', 'radius' => 12],
                'settings' => ['title' => 'Make your own set', 'subtitle' => 'Pick {min} to {max} items in any mix.']],
            'byob-exact' => ['type' => 'byob', 'name' => 'Box of 6, one price', 'description' => 'A box of exactly 6 items for one fixed price.', 'layout' => 'grid', 'skin' => 'boxdark', 'design' => ['preset' => 'night', 'radius' => 16],
                'settings' => ['title' => 'Any 6 for one price', 'subtitle' => 'Fill your box with {max} favourites.'],
                'mix' => ['min' => 6, 'slots' => 6, 'pricing' => 'fixed', 'fixed_price' => 60, 'tiers' => []]],
            'byob-subscription' => ['type' => 'byob', 'name' => 'Subscription box', 'description' => 'Shoppers build a box and choose how often it arrives.', 'layout' => 'grid', 'skin' => 'boxgrid', 'design' => ['preset' => 'sage', 'radius' => 16],
                'settings' => ['title' => 'Build your monthly box', 'subtitle' => 'Choose {min} to {max} items, delivered on your schedule.'],
                'mix' => ['min' => 4], 'subscription' => ['enabled' => true, 'layout' => 'cards', 'default' => 'subscribe']],

            'fg-classic' => ['type' => 'fixed-gifts', 'name' => 'Fixed bundle + gifts', 'description' => 'A pack that unlocks free gifts, shown as gift tiles.', 'layout' => 'vertical', 'skin' => 'luxe', 'design' => ['preset' => 'luxe', 'radius' => 6]],
        ];
    }

    /**
     * The tiered gift bundle template (G36), complete so a merchant only picks the gift products:
     * three tiers with ribbons, gifts and short descriptions, the sale header, gifts row, free
     * shipping from the top tier, the delivery bar and the price in the button.
     */
    private static function tieredTemplate(): array
    {
        $note = [['name' => '', 'desc' => 'Our best seller', 'value' => null]];
        $gift = fn (string $desc) => ['product' => [], 'quantity' => 1, 'desc' => $desc, 'value' => null];

        return [
            // A bundle for one product page (its own title leads), with what's in each tier set in the app:
            // shoppers see names and values, not variant pickers.
            'settings' => ['title' => '', 'subtitle' => '', 'button_text' => 'ADD TO CART', 'visibility' => 'products', 'show_variants' => false],
            'offers' => [
                ['id' => 'tier1', 'notes' => $note] + self::quantityOffer(1, 'none', 0, 'Buy One', 'You save {saving}'),
                ['id' => 'tier2', 'notes' => $note, 'label_style' => 'filled'] + self::quantityOffer(2, 'percentage', 10, 'Buy 2, Get 1 Free Gift', 'You save {saving}', [$gift('Free with this bundle')], 'Most Popular', true),
                // A mix the merchant picks, e.g. 2x Glow Serum + 1x Night Cream.
                ['id' => 'tier3', 'kind' => 'multi', 'notes' => [['name' => '', 'desc' => 'Our best seller', 'value' => null], ['name' => '', 'desc' => 'The perfect partner', 'value' => null]], 'label_style' => 'outlined']
                    + self::quantityOffer(3, 'percentage', 15, 'Buy 3, Get 2 Free Gifts', 'You save {saving}', [$gift('Free with this bundle'), $gift('A little extra, on us')], 'Best Value', false, true),
            ],
            'gifts' => ['enabled' => true, 'title' => 'FREE gifts with your order', 'locked_text' => 'Locked'],
            'summary' => ['enabled' => false],
            'tiers' => ['sale_badge' => 'SALE · Save {saving}', 'free_shipping' => 'tier1', 'shipping_value' => 6.99, 'gifts_title' => 'Gifts unlocked', 'unlocked_title' => 'All gifts unlocked',
                'delivery' => ['enabled' => true, 'text' => 'Order now for delivery by: {date}', 'min_days' => 3, 'max_days' => 5, 'cutoff' => '14:00', 'skip_weekends' => true, 'holidays' => '', 'timezone' => 'UTC']],
        ];
    }

    public static function model(string $key): ?array
    {
        return self::models()[$key] ?? null;
    }

    /**
     * Registry templates for the "bundles" experience type.
     */
    public static function templates(): array
    {
        return array_map(fn ($m) => ['name' => $m['name'], 'style' => $m['style'] ?? $m['layout'], 'bundle_type' => $m['type']], self::models());
    }

    public static function quantityOffer(int $quantity, string $discount, float $value, ?string $title = null, ?string $subtitle = null, array $gifts = [], string $label = '', bool $highlight = false, bool $preselected = false): array
    {
        return [
            'id' => 'o'.$quantity.substr(md5($title.$discount.$value), 0, 4),
            'kind' => 'quantity',
            'title' => $title ?? ($quantity === 1 ? '1 Product' : "{$quantity} Products"),
            'subtitle' => $subtitle ?? ($value > 0 ? 'You save {saving}' : 'Standard price'),
            'quantity' => $quantity,
            'product' => [],
            'products' => [],
            'discount_type' => $discount,
            'discount_value' => $value,
            'badge' => '',
            'label' => $label,
            'highlight' => $highlight,
            'preselected' => $preselected,
            'visible' => true,
            'gifts' => $gifts,
        ];
    }

    private static function offer(array $values): array
    {
        return array_merge(self::quantityOffer(1, 'none', 0), $values);
    }

    /**
     * Default offers per bundle type.
     */
    private static function defaultOffers(string $type): array
    {
        return match ($type) {
            'quantity-breaks' => [
                self::quantityOffer(1, 'none', 0),
                self::quantityOffer(2, 'percentage', 10, label: 'Most popular', highlight: true, preselected: true),
                self::quantityOffer(3, 'percentage', 20),
            ],
            'quantity-gifts' => [
                self::quantityOffer(1, 'none', 0),
                self::quantityOffer(2, 'percentage', 10, subtitle: '+1 free gift', gifts: [['product' => [], 'quantity' => 1]], label: 'Most popular', highlight: true, preselected: true),
                self::quantityOffer(3, 'percentage', 15, subtitle: '+2 free gifts', gifts: [['product' => [], 'quantity' => 2]]),
            ],
            'variant-offers' => [
                self::offer(['id' => 'v1', 'kind' => 'mono', 'title' => 'Pack of 1', 'subtitle' => 'Standard price', 'quantity' => 1]),
                self::offer(['id' => 'v2', 'kind' => 'mono', 'title' => 'Pack of 2', 'subtitle' => 'You save {saving}', 'quantity' => 1, 'discount_type' => 'percentage', 'discount_value' => 15, 'label' => 'Best value', 'highlight' => true, 'preselected' => true]),
            ],
            'fixed' => [
                self::quantityOffer(1, 'none', 0, '1 Product', 'Standard price'),
                self::offer(['id' => 'm1', 'kind' => 'multi', 'title' => 'Complete bundle', 'subtitle' => 'You save {saving}', 'discount_type' => 'percentage', 'discount_value' => 15, 'label' => 'Best value', 'highlight' => true, 'preselected' => true]),
            ],
            'fixed-gifts' => [
                self::quantityOffer(1, 'none', 0, '1 Product', 'Standard price'),
                self::offer(['id' => 'm1', 'kind' => 'multi', 'title' => 'Complete bundle', 'subtitle' => '+ free gifts with your pack', 'discount_type' => 'percentage', 'discount_value' => 10, 'label' => 'Most popular', 'highlight' => true, 'preselected' => true, 'gifts' => [['product' => [], 'quantity' => 1]]]),
            ],
            default => [],
        };
    }

    public static function defaults(string $modelKey, array $branding = []): array
    {
        $model = self::model($modelKey) ?? self::model('qb-classic');
        $type = $model['type'];

        $config = [
            'bundle_type' => $type,
            'settings' => [
                'visibility' => 'all',
                'products' => [],
                'collections' => [],
                'excluded' => [],
                'title' => 'BUNDLE & SAVE',
                'subtitle' => match ($type) {
                    'mix-match' => 'Choose '.($model['slots'] ?? 3).' products from our collection',
                    'byob' => 'Choose {min} to {max} items for your box',
                    'quantity-gifts', 'fixed-gifts' => 'Free gifts with your order',
                    default => 'The more you buy, the more you save',
                },
                'hide_lines' => false,
                'timer' => ['enabled' => false, 'mode' => 'end_of_day', 'ends_at' => null, 'text' => 'Offer ends in'],
                'layout' => $model['layout'],
                'style' => $model['style'] ?? 'cards',
                'skin' => $model['skin'] ?? 'classic',
                'position' => 'above_atc',
                'after_add' => 'cart',
                'show_variants' => true,
                'hide_theme_form' => true,
                'hide_selectors' => '',
                'button_text' => 'Add to cart',
                'countries' => '',
            ],
            'offers' => self::defaultOffers($type),
            'mt' => self::mixTierDefaults(),
            'mix' => $type === 'byob' ? self::boxDefaults() : [
                'slots' => 3,
                'pool' => [],
                'tiers' => [['count' => 2, 'discount' => 10], ['count' => 3, 'discount' => 15]],
                'slot_text' => 'Choose',
            ],
            // Offers carry their own gifts; mix & match and boxes use items, unlocked at a number of items.
            'gifts' => ['enabled' => in_array($type, ['quantity-gifts', 'fixed-gifts'], true), 'title' => 'FREE gifts with your order', 'locked_text' => 'Locked', 'items' => [], 'unlock' => 0],
            'upsells' => ['enabled' => false, 'title' => 'Complete your order', 'products' => [], 'discount_percent' => 10],
            'summary' => ['enabled' => true, 'text' => 'You save {saving}'],
            'subscription' => self::subscriptionDefaults(),
            // Tiered gift bundle options (G36): on only for the tiered templates; every other model keeps its look.
            'tiers' => self::tierDefaults(isset($model['tiers'])),
            'design' => array_merge(self::designDefaults($model['design']['preset'] ?? 'black'), $model['design'] ?? [], array_intersect_key($branding, array_flip(['font']))),
            'schedule' => ['starts_at' => null, 'ends_at' => null],
            'look' => ['hide' => [], 'words' => (object) []],
            'analytics' => ['track_views' => true, 'track_clicks' => true],
            'behavior' => ['priority' => 50],
        ];

        foreach (['settings', 'offers', 'mix', 'gifts', 'upsells', 'summary', 'subscription', 'tiers', 'mt'] as $section) {
            if (isset($model[$section])) {
                $config[$section] = $section === 'offers' ? $model[$section] : array_merge($config[$section], $model[$section]);
            }
        }

        return $config;
    }

    /**
     * Subscribe & save inside a bundle. Plans come from the store's subscription app (Shopify selling
     * plans on the products); shoppers pick how often, and every paid item is added on that plan.
     */
    public static function subscriptionDefaults(): array
    {
        return [
            'enabled' => false,
            'layout' => 'cards',
            'default' => 'subscribe',
            'once_label' => 'One-time purchase',
            'subscribe_label' => 'Subscribe & save',
            'frequency_label' => 'Deliver every',
            'benefits' => "Save on every delivery\nSkip, pause or cancel anytime",
            'recurring_text' => 'Then {price} per delivery',
        ];
    }

    /**
     * Build your own box: the products (a collection, or picked products), the box size (shoppers
     * can't add the box below the minimum or add more than the maximum), an optional limit per
     * product, and the price (a discount by number of items, or one price for a box of exact size).
     * "slots" is the maximum, so the shared mix & match engine stops at it.
     */
    public static function boxDefaults(): array
    {
        return [
            'source' => 'products', 'collection' => [], 'pool' => [],
            'min' => 3, 'slots' => 12, 'per_product' => 0,
            'pricing' => 'tiers', 'tiers' => [['count' => 6, 'discount' => 10], ['count' => 12, 'discount' => 20]], 'fixed_price' => 0,
            'slot_text' => 'Choose',
            'show_quantity' => true, 'add_text' => 'Add', 'remove_text' => 'Remove',
        ];
    }

    public static function designDefaults(string $preset = 'black'): array
    {
        return array_merge([
            'preset' => $preset,
            'accent' => '#111111',
            'button_background' => '#111111',
            'button_text' => '#ffffff',
            'background' => '#ffffff',
            'text' => '#111111',
            'muted' => '#6b6b6b',
            'border' => '#d4d4d4',
            'selected_background' => '#f4f4f4',
            'label_background' => '#111111',
            'label_text' => '#ffffff',
            'badge_background' => '#fde8e8',
            'badge_text' => '#c01818',
            'gift_background' => '#f7f7f7',
            'summary_background' => '#effaf4',
            'summary_text' => '#12704a',
            'radius' => 10,
            'border_width' => 2,
            'spacing' => 'comfortable',
            'title_size' => 15,
            'offer_title_size' => 17,
            'price_size' => 18,
            'font' => 'theme',
            'image_size' => 48,
            'custom_css' => '',
        ], self::PRESETS[$preset] ?? []);
    }

    /**
     * Turns raw editor input into a clean bundle config and field errors
     * ("offers.1.discount_value" style keys).
     *
     * @return array{0: array, 1: array<string, string>}
     */
    public static function normalize(array $input, string $timezone = 'UTC'): array
    {
        $input = self::migrateLegacy($input);
        $errors = [];
        $type = array_key_exists($input['bundle_type'] ?? '', self::TYPES) && empty(self::TYPES[$input['bundle_type']]['catalog']) ? $input['bundle_type'] : 'quantity-breaks';
        $defaults = self::defaults(self::firstModel($type));

        $s = (array) ($input['settings'] ?? []);
        $d = $defaults['settings'];
        $settings = [
            'visibility' => self::pick($s['visibility'] ?? null, ['all', 'products', 'collections'], 'all'),
            'products' => self::resources($s['products'] ?? [], 'Product', 100),
            'collections' => self::resources($s['collections'] ?? [], 'Collection', 50),
            'excluded' => self::resources($s['excluded'] ?? [], 'Product', 100),
            'title' => self::text($s['title'] ?? $d['title'], 80),
            'subtitle' => self::text($s['subtitle'] ?? '', 160),
            'hide_lines' => self::bool($s['hide_lines'] ?? false),
            'timer' => [
                'enabled' => self::bool($s['timer']['enabled'] ?? false),
                'mode' => self::pick($s['timer']['mode'] ?? null, ['end_of_day', 'date'], 'end_of_day'),
                'ends_at' => self::date($s['timer']['ends_at'] ?? null, $timezone),
                'text' => self::text($s['timer']['text'] ?? 'Offer ends in', 60),
            ],
            'layout' => self::pick($s['layout'] ?? null, ['vertical', 'horizontal', 'grid'], $d['layout']),
            // Columns of the horizontal and grid layouts per screen size (0 = automatic), to match the theme.
            'columns_desktop' => max(0, min(6, (int) ($s['columns_desktop'] ?? 0))),
            'columns_tablet' => max(0, min(4, (int) ($s['columns_tablet'] ?? 0))),
            'columns_mobile' => max(0, min(3, (int) ($s['columns_mobile'] ?? 0))),
            'style' => self::pick($s['style'] ?? null, ['cards', 'compact', 'fbt', 'checklist'], 'cards'),
            'skin' => self::pick($s['skin'] ?? null, self::SKINS, 'classic'),
            'position' => self::pick($s['position'] ?? null, ['above_atc', 'below_atc', 'block'], 'above_atc'),
            'after_add' => self::pick($s['after_add'] ?? null, ['cart', 'stay', 'checkout'], 'cart'),
            'show_variants' => self::bool($s['show_variants'] ?? true),
            'hide_theme_form' => self::bool($s['hide_theme_form'] ?? true),
            // Extra CSS selectors to hide for themes with custom product forms.
            'hide_selectors' => mb_substr(preg_replace('/[{}<>;]/', '', (string) ($s['hide_selectors'] ?? '')), 0, 500),
            'button_text' => self::text($s['button_text'] ?? 'Add to cart', 40) ?: 'Add to cart',
            // Mix and match, boxes and quantity tiers: the product page's product goes in as the main item,
            // and the cart shows one line (that product, with the picked items inside it).
            'main_line' => self::bool($s['main_line'] ?? true),
            // What that line costs: the picked items after the bundle's rule (main free), or the main product's price.
            // The cart line property that lists the items inside a bundle line ("Items: 2 × Cola, 1 × Cherry"); empty = none.
            'items_label' => array_key_exists('items_label', $s) ? self::text(str_replace(['_', ':'], '', (string) $s['items_label']), 40) : 'Items',
            'price_from' => self::pick($s['price_from'] ?? null, ['items', 'main'], 'items'),
            'countries' => strtoupper(preg_replace('/[^A-Za-z, ]/', '', (string) ($s['countries'] ?? ''))),
        ];
        if ($settings['visibility'] === 'products' && $settings['products'] === []) {
            $errors['settings.products'] = 'Choose the products this bundle shows on, or show it on all products.';
        }
        if ($settings['visibility'] === 'collections' && $settings['collections'] === []) {
            $errors['settings.collections'] = 'Choose at least one collection, or show the bundle on all products.';
        }
        if ($settings['timer']['enabled'] && $settings['timer']['mode'] === 'date' && ! $settings['timer']['ends_at']) {
            $errors['settings.timer.ends_at'] = 'Set when the timer ends.';
        }

        // Offers
        $allowed = self::TYPES[$type]['offer_kinds'];
        $offers = [];
        foreach (array_slice(array_values(array_filter((array) ($input['offers'] ?? []), 'is_array')), 0, 8) as $i => $o) {
            $kind = in_array($o['kind'] ?? null, $allowed, true) ? $o['kind'] : ($allowed[0] ?? 'quantity');
            $offer = [
                'id' => preg_replace('/[^a-z0-9]/i', '', (string) ($o['id'] ?? '')) ?: 'o'.$i.substr(md5(uniqid('', true)), 0, 4),
                'kind' => $kind,
                'title' => self::text($o['title'] ?? '', 80),
                'subtitle' => self::text($o['subtitle'] ?? '', 120),
                'quantity' => max(1, min(50, (int) ($o['quantity'] ?? 1))),
                'product' => $kind === 'mono' ? array_slice(self::resources($o['product'] ?? [], 'Product', 1), 0, 1) : [],
                'products' => $kind === 'multi' ? self::resources($o['products'] ?? [], 'Product', 10, quantities: true) : [],
                'discount_type' => self::pick($o['discount_type'] ?? null, array_keys(self::DISCOUNTS), 'none'),
                'discount_value' => max(0, min(100000, round((float) ($o['discount_value'] ?? 0), 2))),
                'badge' => self::text($o['badge'] ?? '', 24),
                'label' => self::text($o['label'] ?? '', 40),
                'highlight' => self::bool($o['highlight'] ?? false),
                'preselected' => self::bool($o['preselected'] ?? false),
                'visible' => self::bool($o['visible'] ?? true),
                'label_style' => self::pick($o['label_style'] ?? null, ['filled', 'outlined'], 'filled'),
                // What's in the tier, for its open list: a short description and a value per item (null = from the price).
                'notes' => array_map(fn ($n) => self::note($n), array_slice(array_values(array_filter((array) ($o['notes'] ?? []), 'is_array')), 0, 10)),
                'gifts' => [],
            ];
            foreach (array_slice(array_values(array_filter((array) ($o['gifts'] ?? []), 'is_array')), 0, 4) as $g) {
                $offer['gifts'][] = ['product' => array_slice(self::resources($g['product'] ?? [], 'Product', 1), 0, 1), 'quantity' => max(1, min(10, (int) ($g['quantity'] ?? 1)))] + self::note($g);
            }
            if ($offer['title'] === '') {
                $errors["offers.{$i}.title"] = 'Give this offer a title.';
            }
            if ($offer['discount_type'] === 'percentage' && $offer['discount_value'] > 100) {
                $errors["offers.{$i}.discount_value"] = 'A percentage can’t be more than 100.';
            }
            if ($kind === 'multi' && count($offer['products']) < 1) {
                $errors["offers.{$i}.products"] = 'Add the products in this pack.';
            }
            if ($kind === 'mono' && $offer['product'] === []) {
                $errors["offers.{$i}.product"] = 'Choose the product (and variant) for this offer.';
            }
            foreach ($offer['gifts'] as $g => $gift) {
                if ($gift['product'] === []) {
                    $errors["offers.{$i}.gifts.{$g}.product"] = 'Choose the gift product.';
                }
            }
            $offers[] = $offer;
        }
        if (! in_array($type, ['mix-match', 'byob', 'mix-tiers'], true) && ! collect($offers)->where('visible', true)->count()) {
            $errors['offers'] = 'Add at least one visible offer.';
        }
        // Exactly one offer starts selected.
        if ($offers !== [] && ! collect($offers)->contains('preselected', true)) {
            $offers[0]['preselected'] = true;
        }

        // Mix & match
        $m = (array) ($input['mix'] ?? []);
        $box = $type === 'byob';
        $mix = [
            'slots' => $box ? max(1, min(100, (int) ($m['slots'] ?? 12))) : max(2, min(8, (int) ($m['slots'] ?? 3))),
            'pool' => self::resources($m['pool'] ?? [], 'Product', $box ? 100 : 50),
            'tiers' => [],
            'slot_text' => self::text($m['slot_text'] ?? 'Choose', 24) ?: 'Choose',
        ];
        foreach (array_slice(array_values(array_filter((array) ($m['tiers'] ?? []), 'is_array')), 0, 6) as $t) {
            $mix['tiers'][] = ['count' => max(1, min($box ? 100 : 8, (int) ($t['count'] ?? 1))), 'discount' => max(0, min(100, round((float) ($t['discount'] ?? 0), 2)))];
        }
        usort($mix['tiers'], fn ($a, $b) => $a['count'] <=> $b['count']);
        if ($type === 'mix-match' && count($mix['pool']) < 2) {
            $errors['mix.pool'] = 'Add at least two products shoppers can choose from.';
        }
        if ($box) {
            $mix += [
                'source' => self::pick($m['source'] ?? null, ['products', 'collection'], 'products'),
                'collection' => array_slice(self::resources($m['collection'] ?? [], 'Collection', 1), 0, 1),
                'min' => max(1, min(100, (int) ($m['min'] ?? 3))),
                'per_product' => max(0, min(100, (int) ($m['per_product'] ?? 0))),
                'pricing' => self::pick($m['pricing'] ?? null, ['tiers', 'fixed', 'none'], 'tiers'),
                'fixed_price' => max(0, min(1000000, round((float) ($m['fixed_price'] ?? 0), 2))),
                'show_quantity' => self::bool($m['show_quantity'] ?? true),
                'add_text' => self::text($m['add_text'] ?? 'Add', 24) ?: 'Add',
                'remove_text' => self::text($m['remove_text'] ?? 'Remove', 24) ?: 'Remove',
            ];
            // Add / Remove buttons instead of quantities: one of each product, also at checkout.
            if (! $mix['show_quantity']) {
                $mix['per_product'] = 1;
            }
            if ($mix['source'] === 'collection' && $mix['collection'] === []) {
                $errors['mix.collection'] = 'Choose the collection shoppers fill the box from.';
            }
            if ($mix['source'] === 'products' && $mix['pool'] === []) {
                $errors['mix.pool'] = 'Add the products shoppers can put in the box.';
            }
            if ($mix['min'] > $mix['slots']) {
                $errors['mix.min'] = 'The minimum can\'t be more than the maximum.';
            }
            if ($mix['per_product'] && $mix['per_product'] * max(1, $mix['source'] === 'products' ? count($mix['pool']) : 100) < $mix['min']) {
                if ($mix['show_quantity']) {
                    $errors['mix.per_product'] = 'With this limit per product, shoppers can\'t reach the minimum.';
                } else {
                    $errors['mix.min'] = 'With one of each product, the box needs at least '.$mix['min'].' products to choose from.';
                }
            }
            if ($mix['pricing'] === 'fixed' && $mix['min'] !== $mix['slots']) {
                $errors['mix.fixed_price'] = 'A box price needs an exact box size: set the minimum and maximum to the same number.';
            } elseif ($mix['pricing'] === 'fixed' && $mix['fixed_price'] <= 0) {
                $errors['mix.fixed_price'] = 'Set the box price.';
            }
            if ($mix['pricing'] !== 'tiers') {
                $mix['tiers'] = [];
            } elseif ($mix['tiers'] !== [] && end($mix['tiers'])['count'] > $mix['slots']) {
                $errors['mix.tiers'] = 'A discount step needs more items than the box holds: keep each step at '.$mix['slots'].' items or fewer.';
            }
        }

        $g = (array) ($input['gifts'] ?? []);
        $u = (array) ($input['upsells'] ?? []);
        $sm = (array) ($input['summary'] ?? []);
        $sub = (array) ($input['subscription'] ?? []);
        $sd = self::subscriptionDefaults();
        $config = [
            'bundle_type' => $type,
            'settings' => $settings,
            'offers' => $offers,
            'mix' => $mix,
            'mt' => self::mixTiers((array) ($input['mt'] ?? []), $type, $errors),
            'gifts' => self::boxGifts($g, $type, $mix, $errors),
            'upsells' => [
                'enabled' => self::bool($u['enabled'] ?? false),
                'title' => self::text($u['title'] ?? '', 80),
                'products' => self::resources($u['products'] ?? [], 'Product', 4),
                'discount_percent' => max(0, min(100, round((float) ($u['discount_percent'] ?? 0), 2))),
            ],
            'summary' => ['enabled' => self::bool($sm['enabled'] ?? true), 'text' => self::text($sm['text'] ?? 'You save {saving}', 80)],
            'tiers' => self::tierOptions((array) ($input['tiers'] ?? []), $offers, $timezone, $errors),
            'subscription' => [
                'enabled' => self::bool($sub['enabled'] ?? false),
                'layout' => self::pick($sub['layout'] ?? null, array_keys(self::SUBSCRIPTION_LAYOUTS), 'cards'),
                'default' => self::pick($sub['default'] ?? null, ['subscribe', 'once'], 'subscribe'),
                'once_label' => self::text($sub['once_label'] ?? $sd['once_label'], 40) ?: $sd['once_label'],
                'subscribe_label' => self::text($sub['subscribe_label'] ?? $sd['subscribe_label'], 40) ?: $sd['subscribe_label'],
                'frequency_label' => self::text($sub['frequency_label'] ?? $sd['frequency_label'], 40),
                'benefits' => mb_substr(implode("\n", array_slice(array_filter(array_map(fn ($l) => self::text($l, 80), preg_split('/\R/', (string) ($sub['benefits'] ?? $sd['benefits'])))), 0, 4)), 0, 400),
                'recurring_text' => self::text($sub['recurring_text'] ?? $sd['recurring_text'], 80),
            ],
            'design' => self::design((array) ($input['design'] ?? [])),
            'schedule' => [
                'starts_at' => self::date($input['schedule']['starts_at'] ?? null, $timezone),
                'ends_at' => self::date($input['schedule']['ends_at'] ?? null, $timezone),
            ],
            'look' => Parts::clean('bundles', (array) ($input['look'] ?? [])),
            'analytics' => [
                'track_views' => self::bool($input['analytics']['track_views'] ?? true),
                'track_clicks' => self::bool($input['analytics']['track_clicks'] ?? true),
            ],
            'behavior' => ['priority' => max(1, min(100, (int) ($input['behavior']['priority'] ?? 50)))],
        ];
        if ($config['upsells']['enabled'] && $config['upsells']['products'] === []) {
            $errors['upsells.products'] = 'Choose the upsell products, or turn upsells off.';
        }
        if ($config['schedule']['starts_at'] && $config['schedule']['ends_at'] && $config['schedule']['ends_at'] <= $config['schedule']['starts_at']) {
            $errors['schedule.ends_at'] = 'The end must be after the start.';
        }

        return [$config, $errors];
    }

    private static function design(array $in): array
    {
        $defaults = self::designDefaults(array_key_exists($in['preset'] ?? '', self::PRESETS) ? $in['preset'] : 'black');
        $out = [];
        foreach ($defaults as $key => $default) {
            $value = $in[$key] ?? $default;
            $out[$key] = match (true) {
                $key === 'preset' => $defaults['preset'],
                $key === 'custom_css' => mb_substr(strip_tags((string) $value), 0, 6000),
                $key === 'spacing' => self::pick($value, ['compact', 'comfortable', 'spacious'], 'comfortable'),
                $key === 'font' => self::pick($value, ['theme', 'system'], 'theme'),
                is_int($default) => max(0, min(80, (int) $value)),
                default => preg_match('/^#[0-9a-f]{6}$/i', (string) $value) ? strtolower($value) : $default,
            };
        }

        return $out;
    }

    /**
     * Configs saved before the Bundles module (flat "content" with products).
     */
    private static function migrateLegacy(array $input): array
    {
        if (isset($input['bundle_type']) || ! isset($input['content'])) {
            return $input;
        }
        $c = $input['content'];
        $fixed = ($c['bundle_mode'] ?? 'mix') === 'fixed';
        $type = $fixed ? 'fixed' : 'mix-match';
        $migrated = self::defaults($fixed ? 'fx-classic' : 'mm-bundler');
        $migrated['settings']['title'] = $c['headline'] ?? $migrated['settings']['title'];
        $migrated['settings']['subtitle'] = $c['subheadline'] ?? '';
        $migrated['settings']['button_text'] = $c['cta_text'] ?? 'Add to cart';
        $discount = ($c['discount_type'] ?? 'percentage') === 'amount' ? 'amount' : (($c['discount_type'] ?? '') === 'none' ? 'none' : 'percentage');
        if ($fixed) {
            $migrated['offers'][1]['products'] = $c['products'] ?? [];
            $migrated['offers'][1]['discount_type'] = $discount;
            $migrated['offers'][1]['discount_value'] = (float) ($c['discount_value'] ?? 0);
        } else {
            $migrated['mix']['pool'] = $c['products'] ?? [];
            $migrated['mix']['slots'] = max(2, (int) ($c['max_items'] ?? 3));
            $migrated['mix']['tiers'] = [['count' => max(1, (int) ($c['min_items'] ?? 2)), 'discount' => $discount === 'percentage' ? (float) ($c['discount_value'] ?? 0) : 0]];
        }
        $migrated['bundle_type'] = $type;

        return $migrated + ['schedule' => $input['schedule'] ?? [], 'analytics' => $input['analytics'] ?? []];
    }

    public static function firstModel(string $type): string
    {
        foreach (self::models() as $key => $model) {
            if (($model['group'] ?? $model['type']) === $type) {
                return $key;
            }
        }

        return 'qb-classic';
    }

    /**
     * Gifts settings. Mix & match and boxes have their own gift items (offers carry theirs), unlocked
     * once the box holds "unlock" items (0 = any box that can be added).
     */
    private static function boxGifts(array $g, string $type, array $mix, array &$errors): array
    {
        $gifts = ['enabled' => self::bool($g['enabled'] ?? false), 'title' => self::text($g['title'] ?? '', 80), 'locked_text' => self::text($g['locked_text'] ?? 'Locked', 30), 'items' => [], 'unlock' => 0];
        if (! in_array($type, ['mix-match', 'byob'], true)) {
            return $gifts;
        }
        foreach (array_slice(array_values(array_filter((array) ($g['items'] ?? []), 'is_array')), 0, 4) as $item) {
            $gifts['items'][] = ['product' => array_slice(self::resources($item['product'] ?? [], 'Product', 1), 0, 1), 'quantity' => max(1, min(10, (int) ($item['quantity'] ?? 1)))];
        }
        $gifts['unlock'] = max(0, min(100, (int) ($g['unlock'] ?? 0)));
        if (! $gifts['enabled']) {
            return $gifts;
        }
        if ($gifts['items'] === []) {
            $errors['gifts.items'] = 'Add the gift product.';
        }
        foreach ($gifts['items'] as $i => $item) {
            if ($item['product'] === []) {
                $errors["gifts.items.{$i}.product"] = 'Choose the gift product.';
            }
        }
        if ($gifts['unlock'] > $mix['slots']) {
            $errors['gifts.unlock'] = 'The box holds at most '.$mix['slots'].' items, so the gift could never unlock.';
        }

        return $gifts;
    }

    /**
     * Storefront payload parts for a bundle config.
     *
     * @return array{content: array, design: array, behavior: array, targeting: array}
     */
    public static function payload(array $config): array
    {
        $s = $config['settings'];
        $strip = fn (array $items) => array_map(fn ($p) => array_intersect_key($p, array_flip(['id', 'title', 'handle', 'image', 'price', 'compare_at', 'variant_id', 'variants', 'quantity'])), $items);

        $offers = array_values(array_map(function ($o, $i) use ($strip) {
            $o['index'] = $i;
            $o['product'] = $strip($o['product']);
            $o['products'] = $strip($o['products']);
            $o['gifts'] = array_map(fn ($g) => ['product' => $strip($g['product']), 'quantity' => $g['quantity'], 'name' => $g['name'] ?? '', 'desc' => $g['desc'] ?? '', 'value' => $g['value'] ?? null], $o['gifts']);

            return $o;
        }, $config['offers'], array_keys($config['offers'])));

        return [
            'content' => [
                'bundle_type' => $config['bundle_type'],
                'settings' => array_diff_key($s, array_flip(['products', 'collections', 'excluded', 'countries'])),
                'offers' => array_values(array_filter($offers, fn ($o) => $o['visible'])),
                'mix' => ['slots' => $config['mix']['slots'], 'pool' => $strip($config['mix']['pool']), 'tiers' => $config['mix']['tiers'], 'slot_text' => $config['mix']['slot_text']]
                    + ($config['bundle_type'] === 'byob' ? [
                        'source' => $config['mix']['source'], 'collection' => array_map(fn ($c) => array_intersect_key($c, array_flip(['id', 'handle', 'title'])), $config['mix']['collection']),
                        'min' => $config['mix']['min'], 'per_product' => $config['mix']['per_product'], 'pricing' => $config['mix']['pricing'], 'fixed_price' => $config['mix']['fixed_price'],
                        'show_quantity' => $config['mix']['show_quantity'], 'add_text' => $config['mix']['add_text'], 'remove_text' => $config['mix']['remove_text'],
                    ] : []),
                'gifts' => ['items' => array_map(fn ($g) => ['product' => $strip($g['product']), 'quantity' => $g['quantity']], $config['gifts']['items'])] + $config['gifts'],
                'upsells' => ['enabled' => $config['upsells']['enabled'], 'title' => $config['upsells']['title'], 'products' => $strip($config['upsells']['products']), 'discount_percent' => $config['upsells']['discount_percent']],
                'summary' => $config['summary'],
                'mt' => $config['bundle_type'] === 'mix-tiers' ? ['pool' => $strip($config['mt']['pool'])] + $config['mt'] : null,
                'subscription' => $config['subscription'] ?? self::subscriptionDefaults(),
                // "on" tells the storefront to load the tier options at all.
                'hide' => $config['look']['hide'] ?? [],
                'words' => $config['look']['words'] ?? (object) [],
                'tiers' => ($tiers = $config['tiers'] ?? self::tierDefaults(false)) + ['on' => $tiers['sale_header'] || $tiers['pictures'] || $tiers['details'] || $tiers['gifts_row']
                    || $tiers['button_price'] || $tiers['second_line'] !== 'subtitle' || $tiers['delivery']['enabled'] || $tiers['free_shipping'] !== ''],
            ],
            'design' => $config['design'] + [
                // The runtime's shared variables.
                'primary_color' => $config['design']['button_background'],
                'accent_color' => $config['design']['accent'],
                'text_color' => $config['design']['text'],
                'background_color' => $config['design']['background'],
                'radius' => $config['design']['radius'],
                'border' => false,
            ],
            'behavior' => ['priority' => $config['behavior']['priority'], 'after_add' => $s['after_add'], 'position' => $s['position'], 'animation' => 'none', 'dismissible' => false],
            'targeting' => [
                'page_types' => ['product'],
                'products' => $s['visibility'] === 'products' ? $strip($s['products']) : [],
                'collections' => $s['visibility'] === 'collections' ? array_map(fn ($c) => ['id' => $c['id']], $s['collections']) : [],
                'exclude' => array_map(fn ($p) => ['id' => $p['id']], $s['excluded']),
                'countries' => $s['countries'],
                'device' => 'all',
                'customer' => 'all',
            ],
        ];
    }

    // ---------------------------------------------------------------- mix and match quantity tiers (G44)

    public const MIX_RULES = ['free' => 'Buy X, get Y free', 'percent' => '% off', 'fixed' => 'Set price'];

    /**
     * Mix and match with quantity tiers: the items (several products, or one product's variants), the
     * rule and its tiers by total quantity, the price per unit and how it's shown. A tier's "count" is
     * the items in a full set; "value" is the free items (free), the % off (percent) or the set price.
     */
    public static function mixTierDefaults(): array
    {
        return [
            'source' => 'products', 'pool' => [],
            'rule' => 'free',
            'tiers' => [['count' => 3, 'value' => 1, 'label' => '', 'badge' => ''], ['count' => 5, 'value' => 2, 'label' => '', 'badge' => '']],
            'units' => 0, 'unit_label' => 'unit',
            'layout' => 'grid', 'columns_desktop' => 4, 'columns_mobile' => 3,
            'tier_style' => 'slider', 'best_label' => 'BEST OFFER', 'first_label' => '1 item',
            'add_text' => 'ADD', 'nudge' => 'Add {count} more to unlock {tier}', 'done' => 'Best offer unlocked',
            'empty' => 'Choose your items', 'sold_text' => 'Sold out',
            'show_tiers' => true, 'show_price' => true, 'show_nudge' => true, 'show_badges' => true, 'button_price' => true,
            'max' => 0,
        ];
    }

    private static function mixTiers(array $m, string $type, array &$errors): array
    {
        $d = self::mixTierDefaults();
        $rule = self::pick($m['rule'] ?? null, array_keys(self::MIX_RULES), 'free');
        $source = self::pick($m['source'] ?? null, ['products', 'variants'], 'products');
        $tiers = [];
        foreach (array_slice(array_values(array_filter((array) ($m['tiers'] ?? $d['tiers']), 'is_array')), 0, 6) as $t) {
            $count = max(1, min(100, (int) ($t['count'] ?? 2)));
            $value = max(0, min(1000000, round((float) ($t['value'] ?? 0), 2)));
            $tiers[] = ['count' => $count, 'value' => $value, 'label' => self::text($t['label'] ?? '', 24), 'badge' => self::text($t['badge'] ?? '', 16)];
        }
        usort($tiers, fn ($a, $b) => $a['count'] <=> $b['count']);
        $out = [
            'source' => $source,
            'pool' => self::resources($m['pool'] ?? [], 'Product', $source === 'variants' ? 1 : 30),
            'rule' => $rule, 'tiers' => $tiers,
            'units' => max(0, min(100000, (int) ($m['units'] ?? 0))),
            'unit_label' => self::text($m['unit_label'] ?? 'unit', 20) ?: 'unit',
            'layout' => self::pick($m['layout'] ?? null, ['grid', 'list', 'row'], 'grid'),
            'columns_desktop' => max(2, min(6, (int) ($m['columns_desktop'] ?? 4))),
            'columns_mobile' => max(1, min(4, (int) ($m['columns_mobile'] ?? 3))),
            'tier_style' => self::pick($m['tier_style'] ?? null, ['slider', 'cards'], 'slider'),
            'best_label' => self::text($m['best_label'] ?? $d['best_label'], 24),
            'first_label' => self::text($m['first_label'] ?? $d['first_label'], 24),
            'add_text' => self::text($m['add_text'] ?? 'ADD', 16) ?: 'ADD',
            'nudge' => self::text($m['nudge'] ?? $d['nudge'], 80),
            'done' => self::text($m['done'] ?? $d['done'], 60),
            'empty' => self::text($m['empty'] ?? $d['empty'], 60),
            'sold_text' => self::text($m['sold_text'] ?? $d['sold_text'], 24) ?: 'Sold out',
            'show_tiers' => self::bool($m['show_tiers'] ?? true),
            'show_price' => self::bool($m['show_price'] ?? true),
            'show_nudge' => self::bool($m['show_nudge'] ?? true),
            'show_badges' => self::bool($m['show_badges'] ?? true),
            'button_price' => self::bool($m['button_price'] ?? true),
            'max' => max(0, min(200, (int) ($m['max'] ?? 0))),
        ];
        if ($type !== 'mix-tiers') {
            return $out;
        }
        if ($out['pool'] === []) {
            $errors['mt.pool'] = $source === 'variants' ? 'Choose the product whose variants shoppers mix.' : 'Add the products shoppers can choose from.';
        }
        if ($tiers === []) {
            $errors['mt.tiers'] = 'Add at least one tier.';
        }
        foreach ($tiers as $i => $t) {
            if ($rule === 'free' && ($t['value'] < 1 || $t['value'] >= $t['count'])) {
                $errors["mt.tiers.{$i}.value"] = 'The free items must be at least 1 and fewer than the items in the set.';
            } elseif ($rule === 'percent' && ($t['value'] <= 0 || $t['value'] > 100)) {
                $errors["mt.tiers.{$i}.value"] = 'Use a % between 1 and 100.';
            } elseif ($rule === 'fixed' && $t['value'] <= 0) {
                $errors["mt.tiers.{$i}.value"] = 'Set the price of the set.';
            }
        }
        if (count(array_unique(array_column($tiers, 'count'))) < count($tiers)) {
            $errors['mt.tiers'] = 'Each tier needs a different number of items.';
        }

        return $out;
    }

    // ---------------------------------------------------------------- tiered gift bundles (G36)

    /**
     * Options for "Buy more, get a free gift" and pack + gift bundles: the sale header, pictures and a
     * second line in each tier, the open list of what's inside, the gifts row (with free shipping as a
     * reward), the delivery date bar and the price in the button. All off when $on is false.
     */
    public const TIER_WORDS = ['free' => 'FREE', 'value' => '({amount} Value)', 'plus' => 'PLUS FREE GIFTS', 'per' => 'per', 'shipping' => 'Shipping', 'with' => 'With Buy {count}'];

    public static function tierDefaults(bool $on): array
    {
        return [
            'sale_header' => $on, 'sale_badge' => 'SALE · Save {saving}',
            'pictures' => $on,
            'second_line' => 'subtitle', 'unit' => 'item',
            'details' => $on,
            'value_price' => $on,
            'gifts_row' => $on, 'gifts_title' => 'Unlock free gifts', 'unlocked_title' => 'All gifts unlocked',
            'free_shipping' => '', 'shipping_value' => 0,
            'button_price' => $on,
            // What shoppers read and which details show; defaults are today's wording.
            'show_values' => true, 'show_desc' => true, 'show_qty' => true, 'show_clock' => true,
            'words' => self::TIER_WORDS,
            'delivery' => ['enabled' => false, 'text' => 'Order now for delivery by: {date}', 'min_days' => 3, 'max_days' => 5, 'cutoff' => '14:00', 'skip_weekends' => true, 'holidays' => '', 'timezone' => 'UTC'],
        ];
    }

    private static function tierOptions(array $t, array $offers, string $timezone, array &$errors): array
    {
        $d = self::tierDefaults(false);
        $dl = (array) ($t['delivery'] ?? []);
        $holidays = array_values(array_unique(array_filter(array_map('trim', explode(',', (string) ($dl['holidays'] ?? ''))), fn ($day) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $day))));
        $options = [
            'sale_header' => self::bool($t['sale_header'] ?? false),
            'sale_badge' => self::text($t['sale_badge'] ?? $d['sale_badge'], 60),
            'pictures' => self::bool($t['pictures'] ?? false),
            'second_line' => self::pick($t['second_line'] ?? null, ['subtitle', 'each', 'none'], 'subtitle'),
            'unit' => self::text($t['unit'] ?? 'item', 20) ?: 'item',
            'details' => self::bool($t['details'] ?? false),
            'value_price' => self::bool($t['value_price'] ?? false),
            'gifts_row' => self::bool($t['gifts_row'] ?? false),
            'gifts_title' => self::text($t['gifts_title'] ?? $d['gifts_title'], 60),
            'unlocked_title' => self::text($t['unlocked_title'] ?? $d['unlocked_title'], 60),
            // Free shipping from this offer (by id) and every offer after it; '' = no free shipping reward.
            'free_shipping' => in_array($t['free_shipping'] ?? '', array_column($offers, 'id'), true) ? $t['free_shipping'] : '',
            // What shipping is worth, shown crossed out on the free shipping slot (0 = no amount).
            'shipping_value' => max(0, min(1000, round((float) ($t['shipping_value'] ?? 0), 2))),
            'button_price' => self::bool($t['button_price'] ?? false),
            'show_values' => self::bool($t['show_values'] ?? true),
            'show_desc' => self::bool($t['show_desc'] ?? true),
            'show_qty' => self::bool($t['show_qty'] ?? true),
            'show_clock' => self::bool($t['show_clock'] ?? true),
            'words' => array_map(fn ($k) => self::text($t['words'][$k] ?? self::TIER_WORDS[$k], 40), array_combine(array_keys(self::TIER_WORDS), array_keys(self::TIER_WORDS))),
            'delivery' => [
                'enabled' => self::bool($dl['enabled'] ?? false),
                'text' => self::text($dl['text'] ?? $d['delivery']['text'], 80),
                'min_days' => max(0, min(60, (int) ($dl['min_days'] ?? 3))),
                'max_days' => max(0, min(60, (int) ($dl['max_days'] ?? 5))),
                'cutoff' => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) ($dl['cutoff'] ?? '')) ? $dl['cutoff'] : '14:00',
                'skip_weekends' => self::bool($dl['skip_weekends'] ?? true),
                'holidays' => implode(', ', array_slice($holidays, 0, 40)),
                // Re-checks without a store (publishing) keep the time zone saved with the bundle.
                'timezone' => $timezone !== 'UTC' || ! in_array($dl['timezone'] ?? '', timezone_identifiers_list(), true) ? $timezone : $dl['timezone'],
            ],
        ];
        if ($options['delivery']['enabled'] && $options['delivery']['max_days'] < $options['delivery']['min_days']) {
            $errors['tiers.delivery.max_days'] = 'The latest delivery can\'t be sooner than the earliest.';
        }
        if ($options['delivery']['enabled'] && ! str_contains($options['delivery']['text'], '{date}') && ! str_contains($options['delivery']['text'], '{time}')) {
            $errors['tiers.delivery.text'] = 'Use {date} for the delivery date (and {time} for the time left to order).';
        }

        return $options;
    }

    /** A tier item's or gift's name shown to shoppers ('' = the product's title), short description and value (null = from its price). */
    private static function note(array $n): array
    {
        $value = $n['value'] ?? null;

        return ['name' => self::text($n['name'] ?? '', 80), 'desc' => self::text($n['desc'] ?? '', 80), 'value' => $value === null || $value === '' ? null : max(0, min(1000000, round((float) $value, 2)))];
    }

    // ---------------------------------------------------------------- helpers

    private static function text(mixed $value, int $max): string
    {
        return mb_substr(trim(strip_tags((string) ($value ?? ''))), 0, $max);
    }

    private static function bool(mixed $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    private static function pick(mixed $value, array $options, string $default): string
    {
        return in_array($value, $options, true) ? $value : $default;
    }

    private static function date(mixed $value, string $timezone): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse((string) $value, $timezone)->toIso8601String();
        } catch (Throwable) {
            return null;
        }
    }

    private static function resources(mixed $raw, string $kind, int $max, bool $quantities = false): array
    {
        $items = is_string($raw) ? json_decode($raw, true) : $raw;
        $field = ['type' => $kind === 'Product' ? 'products' : 'collections', 'label' => 'Items', 'max_items' => $max, 'quantities' => $quantities];

        return Schema::resourceList($field, is_array($items) ? $items : [], $kind);
    }
}
