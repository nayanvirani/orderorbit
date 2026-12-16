<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Insights: visits from bots (crawlers, page checkers, headless browsers) that ran the web pixel.
        // Kept out of every report, counted here per bot and day so merchants can see what was left out.
        Schema::create('analytics_bot_visits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->date('day');
            $table->string('bot', 80);
            $table->string('bot_group', 20);
            $table->unsignedInteger('visits')->default(0);
            $table->unsignedInteger('pageviews')->default(0);
            $table->unsignedInteger('events')->default(0);
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->unique(['store_id', 'day', 'bot']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('analytics_bot_visits');
    }
};
