<?php

namespace App\Console\Commands;

use App\Models\Store;
use App\Services\Profit\ProfitSync;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Reads the products that changed in Shopify (noted by webhooks). Run every minute by the worker. */
class ProductChanges extends Command
{
    /** Seconds one run may take; the rest waits for the next minute. */
    public const BUDGET = 50;

    protected $signature = 'orderorbit:product-changes';

    protected $description = 'Read products that changed in Shopify for Profit and Protect';

    public function handle(ProfitSync $sync): int
    {
        $deadline = microtime(true) + self::BUDGET;
        $stores = DB::table('product_changes')->distinct()->pluck('store_id')->shuffle(); // so one busy store never always goes first
        foreach ($stores as $i => $id) {
            if (microtime(true) >= $deadline || ! ($store = Store::find($id))) {
                continue;
            }
            // An equal share of the time that's left.
            $share = microtime(true) + ($deadline - microtime(true)) / ($stores->count() - $i);
            if ($n = $sync->readChanges($store, $share)) {
                $this->line("{$store->shop_domain}: {$n} products read");
            }
        }

        return self::SUCCESS;
    }
}
