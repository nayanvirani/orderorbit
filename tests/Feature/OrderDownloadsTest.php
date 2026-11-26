<?php

namespace Tests\Feature;

use App\Services\Experiences\ExperienceManager;
use App\Models\Documents\IssuedDocument;
use App\Models\Documents\ProductDocument;
use App\Models\FeatureFlag;
use App\Support\Features;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\InteractsWithShopify;
use Tests\TestCase;

/**
 * Order downloads: files (images, ZIPs, ebooks…) kept in the storage bucket, made for paid orders
 * with the chosen products without a workflow, listed on the customer's order page, and ended
 * when the order is cancelled.
 */
class OrderDownloadsTest extends TestCase
{
    use InteractsWithShopify, RefreshDatabase;

    public array $metafields = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpShopify();
        config(['filesystems.disks.documents.bucket' => 'growvia-test']);
        Storage::fake('documents');
        FeatureFlag::create(['key' => 'product_documents', 'mode' => 'all', 'enabled' => true]);
        Features::forget();
        Http::fake(function (Request $r) {
            if (str_contains($r['query'] ?? '', 'metafieldsSet')) {
                $this->metafields[] = json_decode(json_decode(json_encode($r['variables']), true)['m'][0]['value'], true);
            }

            return Http::response(['data' => ['metafieldsSet' => ['userErrors' => []], 'metafieldDefinitionCreate' => ['createdDefinition' => ['id' => 'x'], 'userErrors' => []]]]);
        });
    }

    private function webhook(string $topic, array $payload, string $id)
    {
        $body = json_encode($payload);

        return $this->call('POST', '/webhooks/shopify', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_SHOPIFY_TOPIC' => $topic, 'HTTP_X_SHOPIFY_SHOP_DOMAIN' => $this->shop,
            'HTTP_X_SHOPIFY_WEBHOOK_ID' => $id, 'HTTP_X_SHOPIFY_HMAC_SHA256' => base64_encode(hash_hmac('sha256', $body, 'test-secret', true)),
        ], $body);
    }

    private function upload(array $data, ?UploadedFile $file, $owner)
    {
        return $this->post('/app/automation/documents', array_filter(['data' => json_encode($data), 'file' => $file]), $this->as($owner));
    }

    public function test_a_paid_order_with_the_product_gets_its_downloads_on_the_order_page(): void
    {
        $this->withoutDefer();
        $store = $this->installedStore(['plan' => 'growth']);
        $owner = $this->member($store, 'owner');
        $base = ['kind' => 'file', 'match' => 'products', 'per' => 'order', 'show_on_order_page' => true, 'link_days' => 0,
            'match_items' => [['id' => 'gid://shopify/Product/10', 'title' => 'Wallpaper pack']]];

        // A renamed program isn't accepted; a real ZIP is, and goes to the bucket.
        $bad = $this->upload(['name' => 'Bonus pack'] + $base, UploadedFile::fake()->createWithContent('pack.zip', 'MZ this is not a zip'), $owner);
        $bad->assertSessionHasErrors('file');
        $this->assertSame(0, ProductDocument::count());
        $zip = tempnam(sys_get_temp_dir(), 'z');
        $archive = new \ZipArchive;
        $archive->open($zip, \ZipArchive::OVERWRITE);
        $archive->addFromString('wallpaper.txt', 'pixels');
        $archive->close();
        $this->upload(['name' => 'Bonus pack'] + $base, new UploadedFile($zip, 'Bonus pack.zip', null, null, true), $owner)->assertRedirectContains('document_saved');
        $doc = ProductDocument::sole();
        $this->assertSame('application/zip', $doc->file_mime);
        $this->assertNull($doc->file_data, 'Not in the database');
        Storage::disk('documents')->assertExists($doc->file_path);
        $this->page('/app/automation/documents', $owner)->assertJsonPath('props.documents.0.file_type', 'ZIP')->assertJsonPath('props.documents.0.show_on_order_page', true);

        // A paid order with another product gets nothing; one with the product gets the file.
        $order = fn (int $id, int $product) => ['id' => $id, 'name' => "#{$id}", 'created_at' => now()->toIso8601String(), 'current_total_price' => '40.00',
            'line_items' => [['product_id' => $product, 'variant_id' => $product * 10, 'title' => 'Wallpaper pack', 'quantity' => 1]], 'customer' => ['id' => 900]];
        $this->webhook('orders/paid', $order(1001, 99), 'wh-a')->assertNoContent();
        $this->assertSame(0, IssuedDocument::count());
        $this->webhook('orders/paid', $order(1002, 10), 'wh-b')->assertNoContent();
        $issued = IssuedDocument::sole();
        $this->assertTrue($issued->expires_at->isAfter(now()->addYears(50)), 'As long as the order exists');
        $listed = end($this->metafields);
        $this->assertSame('Bonus pack', $listed[0]['name']);
        $this->assertSame('ZIP', $listed[0]['type']);
        $this->assertArrayNotHasKey('expires', $listed[0]);

        // The link downloads the ZIP itself (not shown in the browser).
        $download = $this->get('/documents/'.$issued->token)->assertOk();
        $this->assertSame('application/zip', $download->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment', (string) $download->headers->get('Content-Disposition'));
        $this->assertStringContainsString('Bonus-pack.zip', (string) $download->headers->get('Content-Disposition'));

        // Cancelled: the link ends and the order page lists nothing.
        $this->webhook('orders/cancelled', $order(1002, 10), 'wh-c')->assertNoContent();
        $this->get('/documents/'.$issued->token)->assertStatus(410);
        $this->assertSame([], end($this->metafields));
    }

    public function test_documents_not_marked_for_the_order_page_wait_for_a_workflow(): void
    {
        $this->withoutDefer();
        $store = $this->installedStore(['plan' => 'growth']);
        ProductDocument::create(['store_id' => $store->id, 'name' => 'Guide', 'kind' => 'file', 'file_data' => base64_encode('%PDF-1.4'), 'file_mime' => 'application/pdf',
            'match' => 'all', 'per' => 'order', 'active' => true, 'show_on_order_page' => false]);
        $this->webhook('orders/paid', ['id' => 2001, 'name' => '#2001', 'line_items' => [['product_id' => 1, 'variant_id' => 2, 'title' => 'X', 'quantity' => 1]]], 'wh-d');
        $this->assertSame(0, IssuedDocument::count());

        // A plan without product documents gets none either.
        $starter = $this->installedStore(['plan' => 'starter', 'shop_domain' => 'other.myshopify.com']);
        ProductDocument::create(['store_id' => $starter->id, 'name' => 'Guide', 'kind' => 'file', 'file_data' => base64_encode('%PDF-1.4'), 'match' => 'all', 'per' => 'order', 'active' => true, 'show_on_order_page' => true]);
        $this->assertSame(0, app(\App\Services\Documents\ProductDocuments::class)->forOrderPage($starter, ['id' => 3001, 'line_items' => [['product_id' => 1, 'variant_id' => 2, 'quantity' => 1]]]));
    }

    public function test_the_order_downloads_block_is_an_account_block_on_the_product_documents_plan(): void
    {
        $store = $this->installedStore(['plan' => 'growth']);
        $this->assertSame(['product_documents'], \App\Support\Modules::forExperience('account-downloads'));
        $this->assertTrue($store->allowsExperience('account-downloads'));
        $this->assertFalse($store->allowsExperience('account-support'), 'Other account blocks stay on Scale');
        $exp = app(ExperienceManager::class)->create($store, 'account-downloads', 'download-list', null);
        $this->assertSame('Your downloads', $exp->draft_config['content']['headline']);
    }
}
