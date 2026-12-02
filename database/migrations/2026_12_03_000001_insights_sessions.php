<?php

use App\Services\Analytics\Channels;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Insights (advanced analytics): each event's page path and channel group.
        Schema::table('analytics_events', function (Blueprint $table) {
            $table->string('path', 300)->nullable();
            $table->string('channel', 20)->nullable();
            $table->index(['store_id', 'session_id']);
        });

        // One row per visit, kept up to date as its events arrive: what most reports count.
        Schema::create('analytics_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('session_id', 64);
            $table->string('visitor_id', 64)->nullable();
            $table->string('customer_id', 32)->nullable();
            $table->timestamp('started_at');
            $table->timestamp('last_at');
            $table->unsignedInteger('duration')->default(0); // seconds from the first to the last event
            $table->string('landing_path', 300)->nullable();
            $table->string('exit_path', 300)->nullable();
            $table->string('channel', 20)->default('Direct');
            $table->string('source', 60)->nullable();
            $table->string('medium', 60)->nullable();
            $table->string('campaign', 100)->nullable();
            $table->string('device', 10)->nullable();
            $table->string('browser', 20)->nullable();
            $table->string('os', 20)->nullable();
            $table->string('screen', 10)->nullable();
            $table->string('country', 2)->nullable();
            $table->unsignedInteger('pageviews')->default(0);
            $table->unsignedInteger('events')->default(0);
            $table->unsignedInteger('orders')->default(0);
            $table->decimal('revenue', 12, 2)->default(0);
            $table->boolean('engaged')->default(false); // 10 seconds or more, 2+ pages, or an order
            $table->boolean('is_new')->default(true); // the visitor's first visit
            $table->unique(['store_id', 'session_id']);
            $table->index(['store_id', 'started_at']);
            $table->index(['store_id', 'visitor_id']);
            $table->index(['store_id', 'customer_id']);
        });

        // Channel groups for what's already recorded.
        DB::table('analytics_events')->whereNotNull('source')->select('source', 'medium')->distinct()->get()
            ->each(fn ($r) => DB::table('analytics_events')->where('source', $r->source)
                ->where(fn ($q) => $r->medium === null ? $q->whereNull('medium') : $q->where('medium', $r->medium))
                ->update(['channel' => Channels::of($r->source, $r->medium)]));

        // Visits from the events already recorded: built in the background by the scheduler
        // (orderorbit:insights-backfill) up to this event, so deploys aren't slowed and new
        // events (which build their own visits) aren't counted twice.
        DB::table('platform_settings')->updateOrInsert(['key' => 'insights_backfill'], [
            'value' => json_encode(['until' => (int) DB::table('analytics_events')->max('id'), 'done' => 0]), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('analytics_sessions');
        DB::table('platform_settings')->where('key', 'insights_backfill')->delete();
        Schema::table('analytics_events', function (Blueprint $table) {
            $table->dropIndex(['store_id', 'session_id']);
            $table->dropColumn(['path', 'channel']);
        });
    }
};
