<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * SEO settings for each blog article (Internal Admin › Blog): a focus keyword for the SEO check,
 * questions and answers (shown in the article and marked up for Google), a social share image,
 * a canonical address and "hide from search engines". Also adds an accurate "How to test your
 * Shopify checkout" section and its questions to the A/B testing article, unless it's there already.
 */
return new class extends Migration
{
    private const SLUG = 'how-to-run-ab-test-shopify';

    public const SECTION = <<<'MD'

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

    public const FAQS = [
        ['question' => 'Can I A/B test the Shopify checkout page itself?', 'answer' => 'No. Shopify doesn\'t let apps change the checkout page. You can test the blocks you add to it, such as an upsell or trust badges, and blocks on the Thank You and Order Status pages.'],
        ['question' => 'Do I need Shopify Plus to test my checkout?', 'answer' => 'Blocks inside checkout need Shopify Plus. Thank You and Order Status page blocks work on every Shopify plan, so those can be tested on any store.'],
        ['question' => 'How long should a checkout test run?', 'answer' => 'At least two full weeks, so every day of the week is counted twice, and until the result is reliable. Checkout sees fewer visitors than product pages, so tests there usually need longer.'],
    ];

    public function up(): void
    {
        Schema::table('blog_posts', function (Blueprint $table) {
            $table->string('focus_keyword', 120)->nullable()->after('seo_description');
            $table->string('canonical_url', 300)->nullable()->after('focus_keyword');
            $table->string('og_image', 500)->nullable()->after('canonical_url');
            $table->boolean('noindex')->default(false)->after('og_image');
            $table->json('faqs')->nullable()->after('noindex');
        });

        $post = DB::table('blog_posts')->where('slug', self::SLUG)->first();
        if ($post) {
            $update = ['faqs' => json_encode(self::FAQS), 'focus_keyword' => $post->focus_keyword ?? 'shopify a/b test'];
            if (! str_contains((string) $post->body, '## How to test your Shopify checkout')) {
                $update['body'] = rtrim((string) $post->body)."\n".self::SECTION;
            }
            DB::table('blog_posts')->where('id', $post->id)->update($update + ['updated_at' => now()]);
        }
    }

    public function down(): void
    {
        Schema::table('blog_posts', fn (Blueprint $table) => $table->dropColumn(['focus_keyword', 'canonical_url', 'og_image', 'noindex', 'faqs']));
    }
};
