<?php

namespace Tests\Feature;

use App\Models\FeatureFlag;
use App\Models\Profit\ProductCost;
use App\Models\Profit\ProfitSetting;
use App\Services\Profit\ProfitSync;
use App\Support\Features;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\InteractsWithShopify;
use Tests\TestCase;

/** Product and inventory webhooks are noted and answered at once; the worker reads the products; profit recalculates on the next run. */
class ProductWebhooksTest extends TestCase
{
    use InteractsWithShopify, RefreshDatabase;

    public bool $down = false;

    public function test_a_cost_changed_in_shopify_arrives_by_webhook(): void
    {
        $this->setUpShopify();
        FeatureFlag::create(['key' => 'profit', 'mode' => 'all', 'enabled' => true]);
        Features::forget();
        $store = $this->installedStore(['plan' => 'growth', 'scopes' => config('shopify.scopes').',read_inventory,read_all_orders']);
        ProfitSetting::for($store->id)->forceFill(['backfilled_at' => now(), 'costs_synced_at' => now()])->save();
        ProductCost::create(['store_id' => $store->id, 'variant_id' => 101, 'product_id' => 10, 'title' => 'Wax', 'price' => 24.95]);

        Http::fake(function (Request $r) {
            $q = $r['query'] ?? '';
            if ($this->down) {
                return Http::response('down', 500);
            }
            if (str_contains($q, 'InventoryItem')) {
                return Http::response(['data' => ['nodes' => [['id' => 'gid://shopify/InventoryItem/555', 'variant' => ['product' => ['id' => 'gid://shopify/Product/10']]], null]]]);
            }
            // Two pages of variants: the second must not be taken for deleted.
            $second = (json_decode(json_encode($r['variables']), true)['after'] ?? null) === 'p2';
            $v = fn (int $id, string $sku) => ['id' => "gid://shopify/ProductVariant/{$id}", 'displayName' => 'Wax', 'price' => '24.95', 'sku' => $sku, 'inventoryQuantity' => 7,
                'product' => ['id' => 'gid://shopify/Product/10', 'status' => 'ACTIVE', 'description' => 'Ski'], 'inventoryItem' => ['tracked' => true, 'unitCost' => ['amount' => '6.50']]];

            return Http::response(['data' => ['product' => ['variants' => ['nodes' => [$second ? $v(102, 'WAX-2') : $v(101, 'WAX')], 'pageInfo' => ['hasNextPage' => ! $second, 'endCursor' => $second ? null : 'p2']]]]]);
        });

        // A bulk edit: many webhooks, nothing sent to Shopify while answering them, one row per product.
        $sync = app(ProfitSync::class);
        foreach (range(1, 20) as $_) {
            $sync->productWebhook($store, 'inventory_levels/update', ['inventory_item_id' => 555, 'available' => 7]);
        }
        $sync->productWebhook($store, 'inventory_items/update', ['id' => 556]);
        $sync->productWebhook($store, 'products/update', ['id' => 10]);
        Http::assertNothingSent();
        $this->assertSame(3, DB::table('product_changes')->count());

        // Shopify unavailable: the changes wait, the store rests.
        $this->down = true;
        $this->artisan('orderorbit:product-changes')->assertSuccessful();
        $this->assertSame(3, DB::table('product_changes')->count());
        $sent = count(Http::recorded());
        $this->artisan('orderorbit:product-changes');
        $this->assertCount($sent, Http::recorded(), 'Resting');

        // The worker reads the product once (items looked up together), all its variants.
        $this->down = false;
        $this->travel(6)->minutes();
        $this->artisan('orderorbit:product-changes')->expectsOutput('demo.myshopify.com: 1 products read');
        $this->assertCount($sent + 3, Http::recorded(), 'One item lookup and two pages of variants');
        $this->assertSame(0, DB::table('product_changes')->count());
        $wax = ProductCost::where('variant_id', 101)->sole();
        $this->assertSame([6.5, 7, 'WAX', true], [$wax->shopify_cost, $wax->available, $wax->sku, $wax->tracked]);
        $this->assertSame(['ACTIVE', 'ACTIVE'], ProductCost::where('product_id', 10)->pluck('product_status')->all());
        $this->assertSame('recalculated after product changes', $sync->run($store->fresh()));
        $this->assertSame('up to date', $sync->run($store->fresh()), 'Recalculated once.');

        $sync->productWebhook($store, 'products/delete', ['id' => 10]);
        $this->assertSame('DELETED', $wax->fresh()->product_status);
    }
}
