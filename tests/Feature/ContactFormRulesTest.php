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

    private function send(array $over = [])
    {
        return $this->from('/contact')->post('/contact', array_merge(['name' => 'Ana R.', 'email' => 'ana@lumen.shop', 'topic' => 'Setup',
            'store_url' => 'lumen-skin.myshopify.com', 'message' => 'How do I add the bundle block to my product page?'], $over));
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
