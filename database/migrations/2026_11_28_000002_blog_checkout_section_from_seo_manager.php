<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The A/B testing guide's checkout section, as written in Growvia SEO Manager ("How Growvia Helps
 * Store Owners Test Shopify Checkout"), in place of the section and questions added the day before.
 * Only the earlier text is replaced; edits made in Internal Admin › Blog are kept.
 */
return new class extends Migration
{
    private const SLUG = 'how-to-run-ab-test-shopify';

    /** The section and questions added by 2026_11_28_000001 (replaced here only while unchanged). */
    private const EARLIER = <<<'MD'

## How to test your Shopify checkout

Shopify doesn't let apps change the checkout page itself, so testing your checkout means testing what you add to it: an upsell block, trust badges, a free-shipping message or a gift offer (see [checkout and Thank You blocks](/features/checkout)). Blocks inside checkout need Shopify Plus; the Thank You and Order Status pages work on every Shopify plan.

With [Growvia's A/B tests](/features/ab-testing) you can:

- Test two or three versions of a checkout block, such as two headlines for the same upsell, or 10% off against 15% off.
- Test Thank You and Order Status blocks, such as a reorder button against an offer for the next order.
- Split visitors evenly or by the share you choose, and keep each visitor on the same version.
- Judge the result by profit per visitor, so a version that sells more only because of a bigger discount doesn't win by mistake.

A simple first checkout test:

1. Add an upsell block to checkout with one product that goes well with what's usually in the cart.
2. Create a test with two versions: the same product with a different discount.
3. Let it run for at least two full weeks, and until Growvia shows the result is reliable.
4. Apply the winning version in one click.

Keep the rest of your checkout the same while the test runs, so the block is the only thing that changes.
MD;

    private const EARLIER_FAQS = [
        ['question' => 'Can I A/B test the Shopify checkout page itself?', 'answer' => 'No. Shopify doesn\'t let apps change the checkout page. You can test the blocks you add to it, such as an upsell or trust badges, and blocks on the Thank You and Order Status pages.'],
        ['question' => 'Do I need Shopify Plus to test my checkout?', 'answer' => 'Blocks inside checkout need Shopify Plus. Thank You and Order Status page blocks work on every Shopify plan, so those can be tested on any store.'],
        ['question' => 'How long should a checkout test run?', 'answer' => 'At least two full weeks, so every day of the week is counted twice, and until the result is reliable. Checkout sees fewer visitors than product pages, so tests there usually need longer.'],
    ];

    public const SECTION = <<<'MD'

## How Growvia Helps Store Owners Test Shopify Checkout

Growvia is a Shopify app designed to help store owners optimize their online store's performance. One aspect we'll focus on today is testing Shopify checkout. By using Growvia, store owners can improve the user experience and increase sales. Growvia's A/B testing feature allows you to test different checkout variations and see which one performs better. This helps you make informed decisions and adjust your store accordingly.

With Growvia, you can easily run A/B tests on your checkout page. By testing different checkout options, you can identify which one drives the most conversions and revenue for your store. Growvia provides you with the necessary tools to analyze the results and make improvements.

For example, let's say you want to test the impact of offering free shipping on your checkout page. With Growvia, you can create two variations of your checkout page and run an A/B test to determine which one performs better. By analyzing the results, you can apply the winning variation to your store and boost sales.

By using Growvia, you can also test different product bundles on your checkout page. With our app, you can easily run A/B tests on your checkout page to identify the best bundles for your store. Based on the results, you can improve your store's performance and drive more sales.

- Growvia helps store owners run A/B tests on their checkout pages.
- By testing different checkout variations, you can identify which variation drives the most conversions and revenue for your store.
- Growvia provides you with the necessary tools to analyze the results and make improvements.
- With Growvia, you can test different product bundles on your checkout page.
- By running A/B tests on your checkout page, you can discover the best bundles for your store.
- Growvia offers you the ability to measure the results and optimize your store's performance.
- By testing different checkout options, you can identify which variation results in the highest sales for your store.
MD;

    public function up(): void
    {
        $post = DB::table('blog_posts')->where('slug', self::SLUG)->first();
        if (! $post) {
            return;
        }
        $body = (string) $post->body;
        $earlier = self::EARLIER;
        if (str_contains($body, '## How Growvia Helps Store Owners Test Shopify Checkout')) {
            // Already added by hand.
        } elseif (str_contains($body, trim($earlier))) {
            $body = rtrim(str_replace(trim($earlier), '', $body))."\n".self::SECTION;
        } elseif (! str_contains($body, '## How to test your Shopify checkout')) {
            $body = rtrim($body)."\n".self::SECTION;
        }
        $update = ['body' => $body, 'updated_at' => now()];
        // The questions added with the earlier section go too, unless they were edited.
        if (json_decode((string) $post->faqs, true) === self::EARLIER_FAQS) {
            $update['faqs'] = null;
        }
        DB::table('blog_posts')->where('id', $post->id)->update($update);
    }

    public function down(): void {}
};
