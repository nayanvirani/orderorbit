<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Crawlers seen on the public website (one row per crawler per day), and the website's own
 * analytics: visitors (a first-party cookie with consent, else a daily anonymous key) and their
 * page views and clicks, with IP, country, device and where they came from.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crawler_hits', function (Blueprint $table) {
            $table->id();
            $table->date('day');
            $table->string('bot', 80);
            $table->string('bot_group', 20);
            $table->unsignedInteger('hits')->default(0);
            $table->unsignedInteger('blocked_hits')->default(0);
            $table->string('last_path', 255)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->unique(['day', 'bot']);
        });

        Schema::create('site_visitors', function (Blueprint $table) {
            $table->id();
            $table->string('visitor_key', 80)->unique(); // cookie id (consent) or "d:" daily hash
            $table->boolean('consent')->default(false);
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
            $table->unsignedInteger('visits')->default(0);
            $table->unsignedInteger('pageviews')->default(0);
            $table->string('session_key', 32)->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('country', 2)->nullable();
            $table->string('device', 12)->nullable();
            $table->string('browser', 40)->nullable();
            $table->string('os', 40)->nullable();
            $table->string('language', 12)->nullable();
            $table->string('first_landing', 255)->nullable();
            $table->string('first_source', 120)->nullable();
            $table->string('first_referrer', 255)->nullable();
            $table->string('name', 120)->nullable();      // from the contact form
            $table->string('email', 190)->nullable();
            $table->string('store_url', 190)->nullable();
            $table->unsignedBigInteger('contact_submission_id')->nullable();
            $table->index('last_seen_at');
        });

        Schema::create('site_hits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_visitor_id')->constrained('site_visitors')->cascadeOnDelete();
            $table->string('token', 24)->nullable()->index(); // links the page's time-on-page beacon
            $table->string('session_key', 32);
            $table->string('kind', 8); // view | event
            $table->string('path', 255);
            $table->string('referrer', 255)->nullable();
            $table->string('source', 120)->nullable();   // utm_source or the referring site
            $table->string('medium', 60)->nullable();
            $table->string('campaign', 120)->nullable();
            $table->string('event', 60)->nullable();
            $table->string('label', 120)->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('country', 2)->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->timestamp('created_at');
            $table->index('created_at');
            $table->index(['site_visitor_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_hits');
        Schema::dropIfExists('site_visitors');
        Schema::dropIfExists('crawler_hits');
    }
};
