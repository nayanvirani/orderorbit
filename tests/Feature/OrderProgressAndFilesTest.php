<?php

namespace Tests\Feature;

use App\Models\FeatureFlag;
use App\Models\Mail\EmailProvider;
use App\Models\OrderFiles\OrderFile;
use App\Models\OrderFiles\OrderFileOrder;
use App\Models\Store;
use App\Services\OrderPage\OrderPage;
use App\Support\EmailSettings;
use App\Support\Features;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\InteractsWithShopify;
use Tests\TestCase;

/** Order progress (one tracker per store) and order files (seen only by the order's customer). */
class OrderProgressAndFilesTest extends TestCase
{
    use InteractsWithShopify, RefreshDatabase;

    /** Emails sent through the fake provider: [to, subject, html]. */
    private array $sent = [];

    private string $customerEmail = 'priya@example.com';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpShopify();
        foreach (['order_progress', 'order_files'] as $flag) {
            FeatureFlag::create(['key' => $flag, 'mode' => 'all', 'enabled' => true]);
        }
        Features::forget();
        EmailSettings::save(['enabled' => true, 'strategy' => 'priority', 'from_email' => 'hello@orderorbit.space', 'from_name' => 'Growvia', 'reply_to' => '', 'team_email' => 'team@orderorbit.space']);
        EmailProvider::create(['name' => 'Resend', 'driver' => 'resend', 'credentials' => ['api_key' => 're_1'], 'priority' => 10, 'is_active' => true]);
        Http::fake(function (Request $r) {
            if (str_contains($r->url(), 'resend')) {
                $this->sent[] = [(array) $r['to'], (string) $r['subject'], (string) $r['html']];

                return Http::response(['id' => 'rs_'.uniqid()]);
            }
            $q = (string) ($r['query'] ?? '');

            return Http::response(['data' => match (true) {
                str_contains($q, 'orders(first') => ['shop' => ['id' => 'gid://shopify/Shop/555'], 'orders' => ['nodes' => str_contains((string) json_encode($r['variables'] ?? []), '1042') ? [[
                    'id' => 'gid://shopify/Order/9001', 'name' => '#1042', 'email' => 'Priya@Example.com', 'createdAt' => '2026-12-02T10:00:00Z',
                    'statusPageUrl' => 'https://shop.example/orders/abc', 'cancelledAt' => null, 'displayFulfillmentStatus' => 'UNFULFILLED',
                    'customer' => ['id' => 'gid://shopify/Customer/77'],
                    'lineItems' => ['nodes' => [
                        ['id' => 'gid://shopify/LineItem/501', 'title' => 'Solitaire ring', 'variantTitle' => '18k gold / 7', 'quantity' => 1, 'image' => null],
                        ['id' => 'gid://shopify/LineItem/502', 'title' => 'Tennis bracelet', 'variantTitle' => null, 'quantity' => 1, 'image' => null],
                    ]],
                ]] : []]],
                str_contains($q, 'order(id') => ['order' => ['customer' => ['id' => 'gid://shopify/Customer/77'], 'displayFulfillmentStatus' => 'PARTIALLY_FULFILLED',
                    'fulfillments' => [['displayStatus' => 'IN_TRANSIT', 'trackingInfo' => [['url' => 'https://track.example/1Z']]]]]],
                str_contains($q, 'customer(id') => ['customer' => ['defaultEmailAddress' => ['emailAddress' => $this->customerEmail]]],
                str_contains($q, 'currentAppInstallation') => ['currentAppInstallation' => ['id' => 'gid://shopify/AppInstallation/1'], 'shop' => ['id' => 'gid://shopify/Shop/1', 'primaryDomain' => ['url' => 'https://shop.example']]],
                default => ['metafieldsSet' => ['userErrors' => []], 'metafieldDefinitionCreate' => ['userErrors' => []]],
            }]);
        });
    }

    private function pdf(string $name = 'warranty.pdf'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'pdf');
        file_put_contents($path, "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n");

        return new UploadedFile($path, $name, 'application/pdf', null, true);
    }

    /** A store with two file types and order #1042 with a warranty card on the ring. */
    private function withFiles(): array
    {
        $store = $this->installedStore();
        $owner = $this->member($store, 'owner');
        $this->send('/app/automation/order-files/types', ['types' => [
            ['name' => 'Warranty card', 'accepts' => 'pdf,image', 'notify' => true], ['name' => 'IGI certificate', 'accepts' => 'pdf', 'notify' => true],
        ]], $owner)->assertOk();
        $this->page('/app/automation/order-files/order?order=%231042', $owner)->assertOk()->assertJsonPath('component', 'automation/order-files-order');
        $order = OrderFileOrder::sole();
        $type = DB::table('order_file_types')->where('name', 'Warranty card')->value('id');
        $this->post('/app/automation/order-files/orders/'.$order->id.'/files', ['line_id' => '501', 'type_id' => $type, 'file' => $this->pdf()],
            $this->as($owner) + [\App\Support\Spa\Page::HEADER => '1', 'Accept' => 'application/json'])->assertOk();

        return [$store, $owner, $order->fresh()];
    }

    private function customer(string $orderName = '#1042', string $customer = 'gid://shopify/Customer/77', ?string $token = null)
    {
        return $this->postJson('/api/order-files', ['order_id' => 'gid://shopify/Order/9001', 'order_name' => $orderName],
            ['Authorization' => 'Bearer '.($token ?? $this->extensionToken($customer))]);
    }

    /** A token as customer account blocks send it: the bare shop domain in dest and no iss. */
    private function extensionToken(string $sub): string
    {
        $claims = ['dest' => $this->shop, 'aud' => 'test-key', 'sub' => $sub, 'exp' => time() + 60, 'nbf' => time() - 1, 'iat' => time() - 1, 'jti' => uniqid()];
        $encode = fn (array $data) => rtrim(strtr(base64_encode(json_encode($data)), '+/', '-_'), '=');
        $input = $encode(['alg' => 'HS256', 'typ' => 'JWT']).'.'.$encode($claims);

        return $input.'.'.rtrim(strtr(base64_encode(hash_hmac('sha256', $input, 'test-secret', true)), '+/', '-_'), '=');
    }

    public function test_the_tracker_saves_splits_the_days_and_is_published_for_customer_accounts(): void
    {
        $store = $this->installedStore();
        $owner = $this->member($store, 'owner');
        $this->page('/app/automation/order-progress', $owner)->assertOk()->assertJsonPath('component', 'automation/order-progress')
            ->assertJsonPath('props.settings.steps.0.name', 'Designing');
        $labels = ['title' => ['show' => true, 'text' => 'Your ring is being made'], 'percent' => ['show' => false]];
        $this->send('/app/automation/order-progress', ['active' => true, 'total_days' => 13, 'counting' => 'business', 'split' => 'auto',
            'steps' => [['name' => 'Designing'], ['name' => 'Crafting'], ['name' => 'Molding'], ['name' => 'Finishing']], 'labels' => $labels], $owner)->assertOk();

        $payload = app(\App\Services\Experiences\StorefrontPublisher::class)->accountPayload($store->fresh());
        $this->assertSame([4, 3, 3, 3], array_column($payload['order_progress']['steps'], 'days'), 'Extra days go to the first steps');
        $this->assertSame('business', $payload['order_progress']['counting']);
        $this->assertSame('Your ring is being made', $payload['order_progress']['labels']['title']['text']);
        $this->assertFalse($payload['order_progress']['labels']['percent']['show']);
        $this->assertSame('Shipped', $payload['order_progress']['labels']['done']['text'], 'Untouched texts keep their default');
        Http::assertSent(fn (Request $r) => str_contains((string) json_encode($r['variables'] ?? []), 'order_progress'));

        // The bar and steps as a picture, in the store's colour, from the store's own steps.
        $this->assertStringContainsString('/api/order-progress/'.str_replace('.myshopify.com', '', $this->shop).'.png?v=', $payload['order_progress']['image']);
        $png = $this->get($payload['order_progress']['image'].'&placed='.now()->subDays(6)->format('Y-m-d').'&today='.now()->format('Y-m-d').'&shipped=0&layout=row')
            ->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->assertStringStartsWith("\x89PNG", $png->getContent());
        $this->assertSame(720, getimagesizefromstring($png->getContent())[0]);
        $this->get($payload['order_progress']['image'].'&placed='.now()->format('Y-m-d').'&today='.now()->format('Y-m-d').'&layout=column')->assertOk();
        $plan = \App\Services\OrderPage\ProgressImage::plan(OrderPage::progress($store->fresh()), '2026-12-02', '2026-12-09', false);
        $this->assertSame(['done', 'now', 'next', 'next'], array_column($plan['steps'], 'state'));
        $this->assertSame('2026-12-21', $plan['ship_by']->format('Y-m-d'), '13 working days from 2 December');
        $this->assertSame(['done', 'done', 'done', 'done'], array_column(\App\Services\OrderPage\ProgressImage::plan(OrderPage::progress($store->fresh()), '2026-12-02', '2026-12-03', true)['steps'], 'state'));
        $this->get('/api/order-progress/no-such-store.png?placed=2026-12-02&today='.now()->format('Y-m-d'))->assertNotFound();

        // One step per day at least; staff can't change it; without the flag there's no page and nothing published.
        $this->send('/app/automation/order-progress', ['active' => true, 'total_days' => 2, 'counting' => 'calendar', 'split' => 'auto', 'steps' => [['name' => 'A'], ['name' => 'B'], ['name' => 'C']]], $owner)
            ->assertStatus(422)->assertJsonPath('errors.total_days.0', 'Use at least one day for each step.');
        $this->send('/app/automation/order-progress', ['active' => true, 'total_days' => 9, 'counting' => 'calendar', 'split' => 'custom', 'steps' => [['name' => 'A', 'days' => 2], ['name' => 'B', 'days' => 5]]], $owner)->assertOk();
        $this->assertSame(7, OrderPage::progress($store)['total_days'], 'Own days per step add up to the total');
        $this->send('/app/automation/order-progress', ['active' => true, 'total_days' => 9, 'counting' => 'calendar', 'split' => 'auto', 'steps' => [['name' => 'A']]], $this->member($store, 'staff'))->assertForbidden();
        FeatureFlag::where('key', 'order_progress')->update(['mode' => 'off']);
        Features::forget();
        $this->page('/app/automation/order-progress', $owner)->assertNotFound();
        $this->assertNull(OrderPage::accountPayload($store)['order_progress']);
    }

    public function test_the_tracker_reads_shipping_for_the_signed_in_customers_own_order_only(): void
    {
        $this->installedStore();
        $status = fn (string $customer) => $this->postJson('/api/order-progress/status', ['order_id' => 'gid://shopify/Order/9001'],
            ['Authorization' => 'Bearer '.$this->extensionToken($customer)]);
        $status('gid://shopify/Customer/77')->assertOk()->assertExactJson(['shipped' => true, 'tracking' => 'https://track.example/1Z'])
            ->assertHeader('Access-Control-Allow-Origin', '*');
        $status('gid://shopify/Customer/78')->assertNotFound();
        $this->postJson('/api/order-progress/status', ['order_id' => 'gid://shopify/Order/9001'], ['Authorization' => 'Bearer bad'])->assertUnauthorized();
    }

    public function test_files_belong_to_one_order_and_item_and_the_customer_is_emailed(): void
    {
        [$store, $owner, $order] = $this->withFiles();
        $this->assertSame(['9001', '#1042', '1042', '77', 'priya@example.com'], [$order->order_id, $order->order_name, $order->name_key, $order->customer_id, $order->email]);
        $this->assertNotSame('priya@example.com', DB::table('order_file_orders')->value('email'), 'The email is stored encrypted');
        $file = OrderFile::sole();
        $this->assertSame(['501', 'Warranty card', 'application/pdf'], [$file->line_id, $file->type_name, $file->file_mime]);

        // Wrong item, wrong type for the slot, a renamed file and staff without the permission are refused.
        $igi = DB::table('order_file_types')->where('name', 'IGI certificate')->value('id');
        $headers = $this->as($owner) + [\App\Support\Spa\Page::HEADER => '1', 'Accept' => 'application/json'];
        $this->post("/app/automation/order-files/orders/{$order->id}/files", ['line_id' => '999', 'type_id' => $igi, 'file' => $this->pdf()], $headers)->assertStatus(422);
        $this->post("/app/automation/order-files/orders/{$order->id}/files", ['line_id' => '501', 'type_id' => $igi, 'file' => UploadedFile::fake()->image('ring.png')], $headers)
            ->assertStatus(422)->assertJsonPath('errors.file.0', 'IGI certificate takes a PDF.');
        $fake = tempnam(sys_get_temp_dir(), 'x');
        file_put_contents($fake, 'MZ not a pdf');
        $this->post("/app/automation/order-files/orders/{$order->id}/files", ['line_id' => '501', 'type_id' => $igi, 'file' => new UploadedFile($fake, 'igi.pdf', 'application/pdf', null, true)], $headers)->assertStatus(422);
        $this->page('/app/automation/order-files', $this->member($store, 'staff'))->assertForbidden();
        $this->page('/app/automation/order-files/order?order=%239999', $owner)->assertOk()->assertJsonPath('redirect', fn ($url) => str_contains($url, 'missing=%239999'));
        $this->assertSame(1, OrderFile::count());

        // A file on the same product in another order isn't this order's.
        $this->page('/app/automation/order-files/order?order=%231042', $owner)->assertJsonPath('props.lines.0.files.0.type', 'Warranty card')->assertJsonPath('props.lines.1.files', [])->assertJsonPath('props.pending', 1);

        $this->send("/app/automation/order-files/orders/{$order->id}/notify", ['email' => true], $owner)->assertOk();
        $this->assertCount(1, $this->sent);
        [$to, $subject, $html] = $this->sent[0];
        $this->assertSame(['priya@example.com'], $to);
        $this->assertSame('Your documents for order #1042 are ready', $subject);
        $this->assertStringContainsString('Warranty card for your Solitaire ring', $html);
        $this->assertStringContainsString('https://shopify.com/555/account/orders/9001', $html);
        $this->assertTrue(OrderFile::sole()->notified);
        $this->send("/app/automation/order-files/orders/{$order->id}/notify", ['email' => true], $owner)->assertOk();
        $this->assertCount(1, $this->sent, 'Only new files are emailed');
    }

    public function test_only_the_signed_in_customer_of_the_order_gets_its_files(): void
    {
        [$store] = $this->withFiles();
        $this->options('/api/order-files')->assertNoContent()->assertHeader('Access-Control-Allow-Origin', '*');

        $items = $this->customer()->assertOk()->assertHeader('Access-Control-Allow-Origin', '*')->json('items');
        $this->assertSame(['Solitaire ring', 'Tennis bracelet'], array_column($items, 'title'));
        $this->assertSame('Warranty card', $items[0]['files'][0]['name']);
        $this->assertSame([], $items[1]['files']);
        $url = $items[0]['files'][0]['url'];

        // Another customer, another order number, a different email or no sign-in: nothing.
        $this->customer('#1042', 'gid://shopify/Customer/78')->assertOk()->assertExactJson(['items' => []]);
        $this->customer('#1043')->assertOk()->assertExactJson(['items' => []]);
        $this->customerEmail = 'someone@else.com';
        \Illuminate\Support\Facades\Cache::flush();
        $this->customer()->assertOk()->assertExactJson(['items' => []]);
        $this->customerEmail = 'PRIYA@example.com';
        \Illuminate\Support\Facades\Cache::flush();
        $this->assertCount(1, $this->customer()->json('items.0.files'), 'Email case doesn\'t matter');
        $this->customer('#1042', '', null)->assertStatus(401);
        $this->customer('#1042', 'gid://shopify/Customer/77', 'not.a.token')->assertStatus(401);
        $forged = substr($this->sessionToken('gid://shopify/Customer/77'), 0, -4).'AAAA';
        $this->customer('#1042', 'gid://shopify/Customer/77', $forged)->assertStatus(401);

        // The link downloads the file (and is counted); a changed or expired link doesn't.
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame(1, DB::table('order_file_downloads')->where('via', 'account')->count());
        $this->get(str_replace('via=account', 'via=guest', $url))->assertForbidden();
        $this->get(preg_replace('/files\/(\d+)/', 'files/99', $url))->assertForbidden();
        $this->travel(6)->minutes();
        $this->get($url)->assertForbidden()->assertSee('This link has expired');
        $this->travelBack();

        // A removed file stops at once.
        $owner = $this->member($store, 'owner');
        $order = OrderFileOrder::sole();
        $this->send("/app/automation/order-files/orders/{$order->id}/files/".OrderFile::sole()->id.'/delete', [], $owner)->assertOk();
        $this->get($url)->assertNotFound();
    }

    public function test_guests_need_the_order_email_the_order_number_and_the_emailed_code(): void
    {
        $this->withFiles();
        $base = '/order-documents/'.str_replace('.myshopify.com', '', $this->shop);
        $this->get($base)->assertOk()->assertSee('Find your documents')->assertSee('Demo Store');

        // Details that don't match: the same message, and no code is sent.
        $this->post($base, ['email' => 'priya@example.com', 'order' => '#1043'])->assertRedirect();
        $this->get($base)->assertSee("We couldn't find documents for that order", false);
        $this->post($base, ['email' => 'other@example.com', 'order' => '1042']);
        $this->assertCount(0, $this->sent);

        $this->post($base, ['email' => ' Priya@Example.com ', 'order' => ' 1042 '])->assertRedirect($base.'/code');
        $this->assertCount(1, $this->sent);
        [$to, $subject] = $this->sent[0];
        $this->assertSame(['priya@example.com'], $to);
        preg_match('/^(\d{6}) is your code for order #1042$/', $subject, $m);
        $code = $m[1];
        $this->get($base.'/code')->assertOk()->assertSee('p•••a@example.com');
        $this->get($base.'/documents')->assertRedirect($base);

        $wrong = $code === '000000' ? '111111' : '000000';
        $this->post($base.'/code', ['code' => $wrong])->assertRedirect();
        $this->get($base.'/code')->assertSee("That code isn't right. 4 tries left.", false);
        $this->post($base.'/code', ['code' => substr($code, 0, 3).' '.substr($code, 3)])->assertRedirect($base.'/documents');
        $page = $this->get($base.'/documents')->assertOk()->assertSee('Order #1042')->assertSee('Warranty card')->assertSee('Tennis bracelet');
        preg_match('/href="([^"]+order-files\/\d+[^"]+)"/', $page->getContent(), $link);
        $url = html_entity_decode($link[1]);
        $this->get($url)->assertOk();
        $this->assertSame(1, DB::table('order_file_downloads')->where('via', 'guest')->count());
        $this->post($base.'/code', ['code' => $code]);
        $this->get($base.'/code')->assertRedirect($base, 'A code works once');

        // Done ends access, even with a link that's still within its 5 minutes.
        $this->post($base.'/done')->assertRedirect($base);
        $this->get($url)->assertForbidden();
        $this->get($base.'/documents')->assertRedirect($base);
    }

    public function test_wrong_tries_lock_guest_lookups_and_codes_expire(): void
    {
        $this->withFiles();
        $base = '/order-documents/'.str_replace('.myshopify.com', '', $this->shop);
        foreach (range(1, 5) as $i) {
            $this->post($base, ['email' => "guess{$i}@example.com", 'order' => '1042']);
        }
        // Now even the right details are locked for 30 minutes.
        $this->post($base, ['email' => 'priya@example.com', 'order' => '1042']);
        $this->get($base)->assertSee('Too many tries');
        $this->assertCount(0, $this->sent);
        $this->travel(31)->minutes();
        $this->post($base, ['email' => 'priya@example.com', 'order' => '1042'])->assertRedirect($base.'/code');
        $this->travel(11)->minutes();
        preg_match('/^(\d{6})/', $this->sent[0][1], $m);
        $this->post($base.'/code', ['code' => $m[1]]);
        $this->get($base.'/code')->assertSee('This code has expired');
    }

    public function test_the_guest_page_and_files_follow_the_settings_and_redaction_deletes_files(): void
    {
        [$store, $owner] = $this->withFiles();
        $base = '/order-documents/'.str_replace('.myshopify.com', '', $this->shop);
        $this->send('/app/automation/order-files/settings', ['account' => true, 'guest' => false, 'show_empty' => true, 'email' => true, 'show_size' => false,
            'text' => ['title' => 'Certificates']], $owner)->assertOk();
        $this->get($base)->assertNotFound();
        $this->assertSame('Certificates', OrderPage::accountPayload($store)['order_files']['text']['title']);
        $this->assertSame('Download', OrderPage::files($store)['text']['button']);
        $this->get('/order-documents/no-such-store')->assertNotFound();

        // Shopify's customer data deletion removes the customer's order files.
        $body = json_encode(['shop_domain' => $this->shop, 'customer' => ['id' => 77], 'orders_to_redact' => [9001]]);
        $this->call('POST', '/webhooks/shopify', [], [], [], [
            'HTTP_X-Shopify-Topic' => 'customers/redact', 'HTTP_X-Shopify-Shop-Domain' => $this->shop,
            'HTTP_X-Shopify-Hmac-Sha256' => base64_encode(hash_hmac('sha256', $body, 'test-secret', true)), 'CONTENT_TYPE' => 'application/json',
        ], $body)->assertSuccessful();
        $this->assertSame(0, OrderFile::count());
        $this->assertSame(0, OrderFileOrder::count());
    }
}
