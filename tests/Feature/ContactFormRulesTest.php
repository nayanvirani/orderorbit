<?php

namespace Tests\Feature;

use App\Models\ContactSubmission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\InteractsWithShopify;
use Tests\TestCase;

/** The website contact form only takes messages about Growvia from real Shopify stores. */
class ContactFormRulesTest extends TestCase
{
    use InteractsWithShopify, RefreshDatabase;

    /** A form shown 10 seconds ago whose sum is 11 (unless $shownAgo says otherwise). */
    private function captcha(int $shownAgo = 10): void
    {
        $this->withSession(['captcha' => ['contact' => ['answer' => hash('sha256', '11'.config('app.key')), 'at' => time() - $shownAgo]]]);
    }

    private function send(array $over = [], int $shownAgo = 10)
    {
        $this->captcha($shownAgo);

        return $this->from('/contact')->post('/contact', array_merge(['name' => 'Ana R.', 'email' => 'ana@lumen.shop', 'topic' => 'Setup',
            'store_url' => 'lumen-skin.myshopify.com', 'message' => 'How do I add the bundle block to my product page?', 'captcha' => '11'], $over));
    }

    public function test_the_captcha_must_be_answered_once_by_a_person(): void
    {
        // More than the form's 5 posts a minute in this test.
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        Http::fake(['lumen-skin.myshopify.com/meta.json' => Http::response(['myshopify_domain' => 'lumen-skin.myshopify.com'])]);
        $this->get('/contact')->assertOk()->assertSee('Quick check: What is')->assertSessionHas('captcha.contact');

        $this->send(['captcha' => '12'])->assertSessionHasErrors(['captcha' => 'That answer isn\'t right. Please try the new question.']);
        $this->send(['captcha' => ''])->assertSessionHasErrors('captcha');
        $this->send(['captcha' => "11' OR '1'='1"])->assertSessionHasErrors('captcha');
        $this->send([], 1)->assertSessionHasErrors('captcha'); // sent within a second: a bot
        $this->send([], 3 * 3600)->assertSessionHasErrors('captcha'); // an old page
        $this->assertSame(0, ContactSubmission::count());

        // No question in the session (e.g. posted without loading the form).
        $this->from('/contact')->post('/contact', ['name' => 'Bot', 'email' => 'b@b.shop', 'topic' => 'Setup', 'store_url' => 'lumen-skin.myshopify.com',
            'message' => 'Buy our list of fifty thousand stores today', 'captcha' => '11'])->assertSessionHasErrors('captcha');

        $this->send()->assertSessionHas('contact_sent');
        $this->assertSame(1, ContactSubmission::count());
        // The answer works once.
        $this->from('/contact')->post('/contact', ['name' => 'Ana R.', 'email' => 'ana@lumen.shop', 'topic' => 'Setup', 'store_url' => 'lumen-skin.myshopify.com',
            'message' => 'How do I add the bundle block to my product page?', 'captcha' => '11'])->assertSessionHasErrors('captcha');
        $this->assertSame(1, ContactSubmission::count());
    }

    public function test_text_that_looks_like_code_is_saved_as_text_and_shown_safely(): void
    {
        Http::fake(['lumen-skin.myshopify.com/meta.json' => Http::response(['myshopify_domain' => 'lumen-skin.myshopify.com'])]);
        $evil = "Robert'); DROP TABLE contact_submissions;-- <script>alert(1)</script>";
        $this->send(['name' => $evil, 'message' => $evil])->assertSessionHas('contact_sent');
        $m = ContactSubmission::sole();
        $this->assertSame($evil, $m->message);
        $admin = \App\Models\User::forceCreate(['name' => 'Ava', 'email' => 'ava@orderorbit.space', 'password' => 'secret-password-123', 'is_admin' => true]);
        $this->actingAs($admin)->get('/admin/contact/'.$m->id)->assertOk()->assertDontSee('<script>alert(1)</script>', false)->assertSee('&lt;script&gt;', false);
    }

    public function test_store_url_topic_and_message_are_required(): void
    {
        $this->send(['store_url' => ''])->assertSessionHasErrors('store_url');
        $this->send(['topic' => 'Partnership'])->assertSessionHasErrors(['topic' => 'Choose what your message is about.']);
        $this->send(['topic' => 'Other'])->assertSessionHasErrors('topic');
        $this->send(['message' => 'Hi there'])->assertSessionHasErrors('message');
        $this->assertSame(0, ContactSubmission::count());
        $this->get('/contact')->assertOk()->assertSee('Help setting up Growvia')->assertDontSee('Partnership')->assertDontSee('Something else');
    }

    public function test_a_real_shopify_store_is_accepted_and_other_sites_are_not(): void
    {
        Http::fake([
            'lumen-skin.myshopify.com/meta.json' => Http::response(['myshopify_domain' => 'lumen-skin.myshopify.com', 'name' => 'Lumen']),
            'leadsdata.example/*' => Http::response('<html>We sell lists</html>', 200),
            'gone-shop.myshopify.com/*' => Http::response('Sorry, this shop is currently unavailable.', 404, ['powered-by' => 'Shopify']),
            'pw-shop.myshopify.com/meta.json' => Http::response('', 401),
            'pw-shop.myshopify.com/' => Http::response('Password', 401, ['x-shopid' => '123', 'powered-by' => 'Shopify']),
        ]);

        $this->send(['store_url' => 'https://leadsdata.example/'])->assertSessionHasErrors('store_url');
        $this->send(['store_url' => 'gone-shop.myshopify.com'])->assertSessionHasErrors('store_url');
        $this->send(['store_url' => 'not a url'])->assertSessionHasErrors('store_url');
        $this->assertSame(0, ContactSubmission::count());

        $this->send(['store_url' => 'https://www.lumen-skin.myshopify.com/products/x'])->assertSessionHas('contact_sent');
        $this->assertSame('lumen-skin.myshopify.com', ContactSubmission::sole()->store_url);
        $this->send(['store_url' => 'pw-shop.myshopify.com', 'email' => 'b@pw.shop'])->assertSessionHas('contact_sent', true);
        $this->assertSame(2, ContactSubmission::count(), 'A password-protected store still counts');
    }

    public function test_an_unreachable_store_doesnt_block_a_merchant(): void
    {
        Http::fake(fn () => throw new ConnectionException('timed out'));
        $this->send(['store_url' => 'slow-shop.com'])->assertSessionHas('contact_sent');
        $this->assertSame('slow-shop.com', ContactSubmission::sole()->store_url);
    }
}
