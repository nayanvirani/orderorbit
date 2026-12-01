<?php

namespace Tests\Feature;

use App\Models\BlogPost;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** SEO settings for each blog article, and the checkout testing section added to the A/B testing guide. */
class BlogSeoTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::forceCreate(['name' => 'Ava', 'email' => 'ava@orderorbit.space', 'password' => 'secret-password-123', 'is_admin' => true, 'admin_role' => 'super_admin']);
    }

    public function test_the_ab_testing_guide_has_the_checkout_section_from_seo_manager(): void
    {
        $post = BlogPost::where('slug', 'how-to-run-ab-test-shopify')->firstOrFail();
        $this->assertSame(1, substr_count($post->body, '## How Growvia Helps Store Owners Test Shopify Checkout'));
        $this->assertStringNotContainsString('## How to test your Shopify checkout', $post->body);
        $this->assertSame([], $post->faqList());
        $this->assertStringEndsWith('which variation results in the highest sales for your store.', rtrim($post->body), 'Last in the article');

        $this->get('/blog/how-to-run-ab-test-shopify')->assertOk()
            ->assertSee('How Growvia Helps Store Owners Test Shopify Checkout')
            ->assertSee('create two variations of your checkout page and run an A/B test')
            ->assertSee('<meta property="og:type" content="article">', false)
            ->assertDontSee('"FAQPage"', false);
    }

    public function test_each_article_has_its_own_search_settings_and_seo_check(): void
    {
        $admin = $this->admin();
        $post = BlogPost::where('slug', 'quantity-breaks-vs-bundles')->firstOrFail();
        $this->actingAs($admin)->get('/admin/blog/'.$post->id)->assertOk()->assertSee('Focus keyword')->assertSee('SEO check')->assertSee('Questions and answers');

        $this->actingAs($admin)->post('/admin/blog/'.$post->id, [
            'title' => $post->title, 'slug' => $post->slug, 'body' => $post->body, 'excerpt' => $post->excerpt, 'intent' => 'save',
            'focus_keyword' => '  Quantity Breaks ', 'og_image' => 'https://cdn.example.com/qb.png', 'canonical_url' => 'https://example.com/original',
            'faqs' => [['question' => 'What is a quantity break?', 'answer' => 'A lower price per item when shoppers buy more.'], ['question' => 'Empty answer', 'answer' => '']],
        ])->assertRedirect();
        $post->refresh();
        $this->assertSame('quantity breaks', $post->focus_keyword);
        $this->assertCount(1, $post->faqList(), 'Rows without an answer are dropped');
        $this->assertNotEmpty(array_filter($post->seoChecks(), fn ($c) => $c[0] === 'Keyword in the address' && $c[1] === true));

        $this->get('/blog/'.$post->slug)->assertOk()
            ->assertSee('<meta property="og:image" content="https://cdn.example.com/qb.png">', false)
            ->assertSee('<link rel="canonical" href="https://example.com/original">', false)
            ->assertSee('What is a quantity break?');
        $this->assertStringContainsString('/blog/'.$post->slug, $this->get('/sitemap.xml')->getContent());

        // Hidden from search engines: noindex tag and out of the sitemap, still on the blog.
        $this->actingAs($admin)->post('/admin/blog/'.$post->id, ['title' => $post->title, 'slug' => $post->slug, 'body' => $post->body, 'intent' => 'save', 'noindex' => '1']);
        $this->get('/blog/'.$post->slug)->assertOk()->assertSee('<meta name="robots" content="noindex, follow">', false);
        $this->assertStringNotContainsString('/blog/'.$post->slug, $this->get('/sitemap.xml')->getContent());

        $this->actingAs($admin)->post('/admin/blog/'.$post->id, ['title' => $post->title, 'slug' => $post->slug, 'body' => $post->body, 'intent' => 'save', 'og_image' => 'http://insecure.example/x.png'])
            ->assertSessionHasErrors('og_image');
    }
}
