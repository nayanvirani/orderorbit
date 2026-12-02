<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Crawlers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The public website's own analytics, and crawlers: seen, blockable, and kept away from app code. */
class WebsiteAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    private const CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0 Safari/537.36';

    private function admin(): User
    {
        return User::forceCreate(['name' => 'Ava', 'email' => 'ava@orderorbit.space', 'password' => 'secret-password-123', 'is_admin' => true, 'admin_role' => 'super_admin']);
    }

    private function visit(string $url, string $agent = self::CHROME, array $headers = [])
    {
        return $this->withHeaders(['User-Agent' => $agent] + $headers)->get($url);
    }

    public function test_page_views_time_on_page_and_clicks_are_counted_for_people_only(): void
    {
        $this->withoutDefer();
        $page = $this->visit('/pricing?utm_source=newsletter&utm_medium=email&utm_campaign=launch', self::CHROME, ['Referer' => 'https://www.google.com/'])->assertOk();
        preg_match('/<meta name="gv-hit" content="([A-Za-z0-9]{20})">/', $page->getContent(), $m);
        $this->assertNotEmpty($m[1] ?? null, 'The page carries its beacon token');
        $page->assertSee('data-consent', false);

        $hit = DB::table('site_hits')->sole();
        $this->assertSame(['view', '/pricing', 'newsletter', 'email', 'launch'], [$hit->kind, $hit->path, $hit->source, $hit->medium, $hit->campaign]);
        $visitor = DB::table('site_visitors')->sole();
        $this->assertSame(['Desktop', 'Chrome', 'Windows', '/pricing', 'newsletter'], [$visitor->device, $visitor->browser, $visitor->os, $visitor->first_landing, $visitor->first_source]);
        $this->assertStringStartsWith('d:', $visitor->visitor_key, 'No cookie without consent');

        // Leaving the page sends its time; clicking Install sends a click.
        $this->withHeaders(['User-Agent' => self::CHROME])->post('/t', ['h' => $m[1], 'd' => 42000])->assertNoContent();
        $this->withHeaders(['User-Agent' => self::CHROME])->post('/t', ['h' => $m[1], 'e' => 'cta_install_clicked', 'l' => 'Install app'])->assertNoContent();
        $this->assertSame(42000, (int) DB::table('site_hits')->where('kind', 'view')->value('duration_ms'));
        $this->assertSame('Install app', DB::table('site_hits')->where('kind', 'event')->value('label'));
        $this->post('/t', ['h' => 'not-a-token'])->assertSessionHasErrors('h');

        // A second page the same day is the same visitor and visit.
        $this->visit('/features');
        $this->assertSame(1, DB::table('site_visitors')->count());
        $this->assertSame(1, DB::table('site_hits')->where('kind', 'view')->distinct()->count('session_key'));

        // Crawlers and the Growvia team aren't counted as visitors; crawlers are listed.
        $this->visit('/features', 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)');
        $this->visit('/features', 'Mozilla/5.0 (compatible; NewSeoCrawler/3.1)');
        $this->actingAs($this->admin())->withHeaders(['User-Agent' => self::CHROME])->get('/about');
        $this->assertSame(2, DB::table('site_hits')->where('kind', 'view')->count());
        $this->assertEqualsCanonicalizing(['Googlebot', 'NewSeoCrawler'], DB::table('crawler_hits')->pluck('bot')->all());
    }

    public function test_accepting_the_cookie_recognises_the_visitor_and_the_contact_form_names_them(): void
    {
        $this->withoutDefer();
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $first = $this->withUnencryptedCookie('gv_consent', 'yes')->visit('/');
        $cookie = collect($first->headers->getCookies())->first(fn ($c) => $c->getName() === 'gv_vid');
        $this->assertNotNull($cookie, 'Accepting sets the visitor cookie');
        $this->assertTrue((bool) DB::table('site_visitors')->value('consent'));

        Http::fake(['lumen.myshopify.com/meta.json' => Http::response(['myshopify_domain' => 'lumen.myshopify.com'])]);
        $this->withSession(['captcha' => ['contact' => ['answer' => hash('sha256', '11'.config('app.key')), 'at' => time() - 10]]]);
        $this->withUnencryptedCookie('gv_consent', 'yes')->withCookie('gv_vid', DB::table('site_visitors')->value('visitor_key'))
            ->withHeaders(['User-Agent' => self::CHROME])->from('/contact')
            ->post('/contact', ['name' => 'Ana R.', 'email' => 'ana@lumen.shop', 'topic' => 'Setup', 'store_url' => 'lumen.myshopify.com', 'message' => 'How do I add the bundle block?', 'captcha' => '11'])
            ->assertSessionHas('contact_sent');
        $this->assertSame('ana@lumen.shop', DB::table('site_visitors')->value('email'));
    }

    public function test_admin_pages_show_visitors_and_crawlers_and_crawlers_can_be_blocked(): void
    {
        $this->withoutDefer();
        $this->visit('/pricing');
        $this->visit('/robots.txt', 'Mozilla/5.0 (compatible; GPTBot/1.2; +https://openai.com/gptbot)');
        $admin = $this->admin();
        $this->actingAs($admin)->get('/admin/website-analytics')->assertOk()->assertSee('Website analytics')->assertSee('/pricing')->assertSee('Engagement rate');
        $id = DB::table('site_visitors')->value('id');
        $this->actingAs($admin)->get('/admin/website-analytics/visitors/'.$id)->assertOk()->assertSee('Visits, newest first')->assertSee('Device and first visit');

        $this->actingAs($admin)->get('/admin/crawlers')->assertOk()->assertSee('Crawlers seen in the last 30 days')->assertSee('GPTBot');
        $this->actingAs($admin)->post('/admin/crawlers/bot', ['bot' => 'GPTBot', 'block' => 1])->assertRedirect();
        $this->assertTrue(Crawlers::settings()['blocked']['GPTBot']);
        $this->actingAs($admin)->post('/admin/crawlers/bot', ['bot' => 'NewSeoCrawler', 'block' => 1]);
        $this->assertContains('NewSeoCrawler', Crawlers::settings()['custom_blocked']);
        $this->assertTrue(Crawlers::blocks('Mozilla/5.0 (compatible; NewSeoCrawler/3.1)'));
    }

    public function test_app_code_is_hidden_from_every_crawler(): void
    {
        $robots = $this->get('/robots.txt')->assertOk()->getContent();
        foreach (['/spa/', '/storefront/', '/api/', '/app', '/admin', '/documents/'] as $path) {
            $this->assertStringContainsString('Disallow: '.$path, $robots);
        }
        $this->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; ClaudeBot/1.0)'])->get('/storefront/orderorbit.js')->assertForbidden();
        $this->withHeaders(['User-Agent' => self::CHROME])->get('/storefront/orderorbit.js')->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');
    }

    public function test_google_analytics_style_reports_channels_locations_filters_and_settings(): void
    {
        $this->withoutDefer();
        $this->assertSame('Organic Search', \App\Services\Website\SiteAnalytics::channel('google.com', 'organic', 'www.google.com'));
        $this->assertSame('AI assistants', \App\Services\Website\SiteAnalytics::channel('chatgpt.com', 'referral', 'chatgpt.com'));
        $this->assertSame('Paid Social', \App\Services\Website\SiteAnalytics::channel('facebook', 'cpc', null));
        $this->assertSame('Email', \App\Services\Website\SiteAnalytics::channel('growvia', 'email', null));
        $this->assertSame('Direct', \App\Services\Website\SiteAnalytics::channel(null, null, null));
        $this->assertSame('India', \App\Support\GeoIp::countryName('IN'));
        $this->assertSame('🇮🇳', \App\Support\GeoIp::flag('IN'));

        $page = $this->visit('/features', self::CHROME, ['Referer' => 'https://chatgpt.com/']);
        preg_match('/<meta name="gv-hit" content="([A-Za-z0-9]{20})">/', $page->getContent(), $m);
        $this->withHeaders(['User-Agent' => self::CHROME])->post('/t', ['h' => $m[1], 'sc' => '1920x1080', 'tz' => 'Asia/Kolkata', 'ti' => 'Features | Growvia'])->assertNoContent();
        $this->withHeaders(['User-Agent' => self::CHROME])->post('/t', ['h' => $m[1], 'd' => 15000, 's' => 80])->assertNoContent();
        $this->visit('/pricing');
        $hit = DB::table('site_hits')->where('path', '/features')->first();
        $this->assertSame(['AI assistants', 'Features | Growvia', 80, 1], [$hit->channel, $hit->title, (int) $hit->scroll_pct, (int) $hit->entry]);
        $this->assertSame('AI assistants', DB::table('site_hits')->where('path', '/pricing')->value('channel'), 'The visit keeps its first source');
        $visitor = DB::table('site_visitors')->first();
        $this->assertSame(['1920x1080', 'Asia/Kolkata', '140', '10/11'], [$visitor->screen, $visitor->timezone, $visitor->browser_version, $visitor->os_version]);

        $admin = $this->admin();
        foreach (['overview' => 'Users over time', 'realtime' => 'Views per minute', 'acquisition' => 'AI assistants', 'engagement' => 'Pages and screens', 'audience' => 'Screen resolutions', 'visitors' => 'Search name', 'settings' => 'Cookie banner'] as $tab => $see) {
            $this->actingAs($admin)->get('/admin/website-analytics?tab='.$tab)->assertOk()->assertSee($see);
        }
        // Many visitors: the admin's own pager, not Laravel's default one (huge arrows without its styles).
        foreach (range(1, 55) as $i) {
            $vid = DB::table('site_visitors')->insertGetId(['visitor_key' => 'many'.$i, 'first_seen_at' => now(), 'last_seen_at' => now()]);
            DB::table('site_hits')->insert(['site_visitor_id' => $vid, 'session_key' => 'm'.$i, 'kind' => 'view', 'path' => '/', 'created_at' => now()]);
        }
        $this->actingAs($admin)->get('/admin/website-analytics?tab=visitors')->assertOk()->assertSee('Page 1 of 2')->assertSee('56 visitors')->assertDontSee('relative inline-flex', false);
        // Engaged: 15 seconds on the first page and two pages in the visit.
        $this->actingAs($admin)->get('/admin/website-analytics?tab=engagement')->assertSee('100%');
        // Filtering by a value narrows every report.
        $this->actingAs($admin)->get('/admin/website-analytics?tab=engagement&f[page]=/pricing')->assertOk()->assertSee('Page: /pricing')->assertDontSee('Features | Growvia');
        $this->actingAs($admin)->get('/admin/website-analytics?from=2026-11-01&to=2026-11-02')->assertOk()->assertSee('1 Nov 2026');

        $this->actingAs($admin)->post('/admin/website-analytics/settings', ['consent' => 'eu', 'timezone' => 'Asia/Kolkata', 'exclude_ips' => "127.0.0.1\nnot-an-ip"])->assertRedirect();
        $this->assertSame(['eu', ['127.0.0.1']], [\App\Services\Website\SiteAnalytics::settings()['consent'], \App\Services\Website\SiteAnalytics::settings()['exclude_ips']]);
        $before = DB::table('site_hits')->count();
        $this->visit('/about');
        $this->assertSame($before, DB::table('site_hits')->count(), 'Excluded IP');
    }

    public function test_older_visits_get_their_channel_filled_in(): void
    {
        $id = DB::table('site_visitors')->insertGetId(['visitor_key' => 'old', 'first_seen_at' => now(), 'last_seen_at' => now()]);
        DB::table('site_hits')->insert(['site_visitor_id' => $id, 'session_key' => 's', 'kind' => 'view', 'path' => '/', 'source' => 'google.com', 'medium' => 'organic', 'referrer' => 'https://www.google.com/', 'created_at' => now()]);
        $this->artisan('orderorbit:site-analytics-fill')->assertSuccessful();
        $this->assertSame('Organic Search', DB::table('site_hits')->value('channel'));
    }
}
