<?php

namespace Tests\Feature;

use App\Models\FeatureFlag;
use App\Models\Store;
use App\Services\Analytics\Channels;
use App\Services\Analytics\Sessions;
use App\Support\Features;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\InteractsWithShopify;
use Tests\TestCase;

class InsightsReportsTest extends TestCase
{
    use InteractsWithShopify, RefreshDatabase;

    private Store $store;

    private $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpShopify();
        Http::fake(fn (Request $r) => Http::response(['data' => str_contains((string) ($r['query'] ?? ''), 'displayName')
            ? ['nodes' => [['id' => 'gid://shopify/Customer/501', 'displayName' => 'Priya Shah']]] : []]));
        $this->store = $this->installedStore(['plan' => 'growth', 'pixel_token' => str_repeat('a', 40), 'web_pixel_id' => 'gid://shopify/WebPixel/1']);
        $this->owner = $this->member($this->store, 'owner');
        FeatureFlag::create(['key' => 'insights_reports', 'mode' => 'all', 'enabled' => true]);
        Features::forget();
    }

    private function pixel(array $payload)
    {
        return $this->call('POST', '/api/pixel', [], [], [], ['CONTENT_TYPE' => 'text/plain'],
            json_encode(['t' => str_repeat('a', 40), 's' => $this->store->shop_domain] + $payload))->assertNoContent();
    }

    /**
     * Priya: Instagram ad on her phone (2 pages), then Google on her computer where she searches,
     * adds the ring and orders. Sam: one page from a newsletter, then leaves.
     */
    private function shop(): void
    {
        $iphone = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1';
        $mac = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36';
        $a = ['vid' => 'priya', 'sid' => 's1', 'dev' => 'mobile', 'src' => 'instagram', 'med' => 'paid', 'cmp' => 'bf_ring', 'tz' => 'Asia/Kolkata'];
        $this->travelTo(now()->subDays(3)->setTime(10, 0));
        $this->pixel($a + ['k' => 's', 'ua' => $iphone, 'sw' => 390, 'path' => '/products/solitaire-ring']);
        $this->pixel($a + ['k' => 'v', 'n' => 'page_viewed', 'path' => '/products/solitaire-ring?variant=1']);
        $this->pixel($a + ['k' => 'v', 'n' => 'product_viewed', 'p' => 'gid://shopify/Product/11', 'lb' => 'Solitaire ring', 'path' => '/products/solitaire-ring']);
        $this->travel(40)->seconds();
        $this->pixel($a + ['k' => 'v', 'n' => 'page_viewed', 'path' => '/collections/rings']);

        $b = ['vid' => 'priya', 'sid' => 's2', 'dev' => 'desktop', 'src' => 'google', 'med' => 'referral', 'tz' => 'Asia/Kolkata', 'cust' => 'gid://shopify/Customer/501'];
        $this->travel(2)->days();
        $this->pixel($b + ['k' => 's', 'ua' => $mac, 'sw' => 1512, 'path' => '/']);
        $this->pixel($b + ['k' => 'v', 'n' => 'page_viewed', 'path' => '/']);
        $this->pixel($b + ['k' => 'v', 'n' => 'search_submitted', 'lb' => 'Lab Grown', 'rc' => 0, 'path' => '/search']);
        $this->pixel($b + ['k' => 'v', 'n' => 'page_viewed', 'path' => '/products/solitaire-ring']);
        $this->pixel($b + ['k' => 'v', 'n' => 'product_viewed', 'p' => 'gid://shopify/Product/11', 'lb' => 'Solitaire ring', 'path' => '/products/solitaire-ring']);
        $this->pixel($b + ['k' => 'v', 'n' => 'product_added_to_cart', 'p' => 'gid://shopify/Product/11', 'lb' => 'Solitaire ring', 'v' => 1040, 'path' => '/products/solitaire-ring']);
        $this->pixel($b + ['k' => 'v', 'n' => 'checkout_started', 'v' => 1040, 'path' => '/checkouts/cn/abc123secret']);
        $this->travel(3)->minutes();
        $this->pixel($b + ['k' => 'o', 'id' => 'gid://shopify/Order/9001', 'v' => 1040, 'c' => 'USD', 'cc' => 'IN', 'path' => '/checkouts/cn/abc123secret/thank-you',
            'l' => [['q' => 1, 'v' => 1040, 'p' => 'gid://shopify/Product/11', 't' => 'Solitaire ring']]]);

        $c = ['vid' => 'sam', 'sid' => 's3', 'dev' => 'mobile', 'src' => 'klaviyo', 'med' => 'email', 'tz' => 'America/New_York'];
        $this->pixel($c + ['k' => 's', 'ua' => $iphone, 'sw' => 390, 'path' => '/']);
        $this->pixel($c + ['k' => 'v', 'n' => 'page_viewed', 'path' => '/']);
        $this->travelBack();
    }

    public function test_the_pixel_builds_visits_with_channel_landing_page_browser_and_country(): void
    {
        $this->shop();
        $v = DB::table('analytics_sessions')->where('store_id', $this->store->id)->orderBy('started_at')->get()->keyBy('session_id');

        $this->assertCount(3, $v);
        $this->assertSame('Paid social', $v['s1']->channel);
        $this->assertSame('/products/solitaire-ring', $v['s1']->landing_path);
        $this->assertSame('/collections/rings', $v['s1']->exit_path);
        $this->assertSame(['Safari', 'iOS', 'Under 480', 'IN'], [$v['s1']->browser, $v['s1']->os, $v['s1']->screen, $v['s1']->country]);
        $this->assertSame(2, (int) $v['s1']->pageviews);
        $this->assertTrue((bool) $v['s1']->engaged, '2 pages');
        $this->assertTrue((bool) $v['s1']->is_new);
        $this->assertSame('Organic search', $v['s2']->channel);
        $this->assertSame(['Chrome', 'macOS', '1440–1919'], [$v['s2']->browser, $v['s2']->os, $v['s2']->screen]);
        $this->assertFalse((bool) $v['s2']->is_new, 'Her second visit');
        $this->assertSame([1, 1040.0], [(int) $v['s2']->orders, (float) $v['s2']->revenue]);
        $this->assertSame('501', $v['s2']->customer_id);
        $this->assertSame('Email', $v['s3']->channel);
        $this->assertSame('US', $v['s3']->country);
        $this->assertFalse((bool) $v['s3']->engaged, 'One page, no time');

        // Private parts of addresses aren't kept; the order's lines are.
        $this->assertFalse(DB::table('analytics_events')->where('path', 'like', '%abc123%')->exists());
        $this->assertTrue(DB::table('analytics_events')->where('path', '/checkout')->exists());
        $this->assertSame(1, DB::table('analytics_events')->where('event', 'line')->where('product_id', '11')->count());
        $this->assertSame(0, (int) json_decode(DB::table('analytics_events')->where('name', 'search_submitted')->value('properties'), true)['results']);
    }

    public function test_bots_are_left_out_of_every_report_and_listed_by_name(): void
    {
        $this->shop();
        $send = fn (string $agent, array $payload) => $this->call('POST', '/api/pixel', [], [], [], ['CONTENT_TYPE' => 'text/plain', 'HTTP_USER_AGENT' => $agent],
            json_encode(['t' => str_repeat('a', 40), 's' => $this->store->shop_domain] + $payload))->assertNoContent();
        $storebot = 'Mozilla/5.0 (X11; Linux x86_64; Storebot-Google/1.0) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36';
        $headless = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) HeadlessChrome/120.0 Safari/537.36';
        $events = DB::table('analytics_events')->count();
        foreach (['b1', 'b2', 'b3'] as $sid) {
            $send($storebot, ['b' => [['vid' => $sid, 'sid' => $sid, 'k' => 's', 'path' => '/'], ['vid' => $sid, 'sid' => $sid, 'k' => 'v', 'n' => 'page_viewed', 'path' => '/']]]);
        }
        $send($headless, ['vid' => 'h1', 'sid' => 'h1', 'k' => 's', 'path' => '/']);
        $meta = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/159.0.0.0 Safari/537.36 (compatible; meta-webindexer/1.1 (+https://developers.facebook.com/docs/sharing/webmasters/crawler))';
        $send($meta, ['vid' => 'm1', 'sid' => 'm1', 'k' => 's', 'path' => '/collections/rings']);
        $send('Mozilla/5.0 (compatible; NewIndexer/2.0; +https://example.com/indexer)', ['vid' => 'n1', 'sid' => 'n1', 'k' => 's', 'path' => '/']);
        // A phone of the CUBOT brand is a person.
        $send('Mozilla/5.0 (Linux; Android 10; CUBOT X30) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Mobile Safari/537.36', ['vid' => 'c1', 'sid' => 'c1', 'k' => 's', 'path' => '/']);

        $this->assertSame($events + 1, DB::table('analytics_events')->count()); // only the CUBOT visit
        $this->assertSame(0, DB::table('analytics_sessions')->whereIn('session_id', ['b1', 'b2', 'b3', 'h1', 'm1', 'n1'])->count());
        $o = $this->page('/app/insights/analytics?range=today', $this->owner)->assertOk();
        $this->assertSame(1, $o->json('props.kpis.now.sessions'));
        $this->assertSame([
            ['label' => 'Google Shopping (Storebot)', 'group' => 'Page checker', 'visits' => 3, 'pageviews' => 3],
            ['label' => 'Headless browsers', 'group' => 'Scraper or headless browser', 'visits' => 1, 'pageviews' => 0],
            ['label' => 'Meta web indexer', 'group' => 'Page checker', 'visits' => 1, 'pageviews' => 0],
            ['label' => 'NewIndexer', 'group' => 'Other bot', 'visits' => 1, 'pageviews' => 0],
        ], array_map(fn ($b) => array_diff_key($b, ['user_agent' => 1]), $o->json('props.bots')));
    }

    public function test_tabs_of_one_visitor_are_one_visit_until_30_minutes_idle(): void
    {
        $open = fn (string $vid, string $sid, string $path) => $this->pixel(['b' => [
            ['vid' => $vid, 'sid' => $sid, 'k' => 's', 'path' => $path],
            ['vid' => $vid, 'sid' => $sid, 'k' => 'v', 'n' => 'page_viewed', 'path' => $path],
        ]]);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-18 14:00', 'UTC'));
        $open('ana', 'tab1', '/');
        $this->travel(5)->minutes();
        $open('ana', 'tab2', '/products/ring'); // a product in a new tab
        $open('ben', 'tab9', '/'); // someone else at the same time
        $this->travel(25)->minutes();
        $this->pixel(['vid' => 'ana', 'sid' => 'tab2', 'k' => 'v', 'n' => 'page_viewed', 'path' => '/cart']);

        $visits = fn () => DB::table('analytics_sessions')->where('visitor_id', 'ana')->orderBy('started_at')->get();
        $this->assertSame(['tab1'], $visits()->pluck('session_id')->all());
        $this->assertSame(3, (int) $visits()[0]->pageviews);
        $this->assertSame(1800, (int) $visits()[0]->duration);
        $this->assertSame(['tab1'], DB::table('analytics_events')->where('visitor_id', 'ana')->distinct()->pluck('session_id')->all());
        $this->assertSame(1, DB::table('analytics_events')->where('visitor_id', 'ana')->where('event', 'session')->count());

        $this->travel(31)->minutes(); // idle: the next tab is a new visit
        $open('ana', 'tab3', '/');
        $this->assertSame(['tab1', 'tab3'], $visits()->pluck('session_id')->all());
        $this->assertSame(1, DB::table('analytics_sessions')->where('visitor_id', 'ben')->count());
    }

    public function test_days_follow_the_store_time_zone(): void
    {
        $this->store->update(['timezone' => 'America/Toronto']);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-18 03:00', 'UTC')); // Dec 17, 22:00 in Toronto
        $this->pixel(['vid' => 'late', 'sid' => 'late', 'k' => 's', 'path' => '/']);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-18 14:00', 'UTC')); // Dec 18, 09:00 in Toronto
        $this->pixel(['vid' => 'early', 'sid' => 'early', 'k' => 's', 'path' => '/']);

        $today = $this->page('/app/insights/analytics?range=today', $this->owner)->assertOk();
        $this->assertSame(1, $today->json('props.kpis.now.sessions'));
        $this->assertSame('2026-12-18', $today->json('props.period.from'));
        $this->assertSame('America/Toronto', $today->json('props.period.tz'));
        $this->assertSame(['2026-12-18'], $today->json('props.daily.days'));
        $this->assertSame(1, $today->json('props.daily.now.0.sessions'));
        $this->assertStringEndsWith('+00:00', $today->json('props.freshest'));

        $yesterday = $this->page('/app/insights/analytics?range=yesterday', $this->owner)->assertOk();
        $this->assertSame(1, $yesterday->json('props.kpis.now.sessions'));
        $this->assertSame('2026-12-17', $yesterday->json('props.period.from'));
        $this->travelBack();
    }

    public function test_channel_groups(): void
    {
        $this->assertSame('Paid search', Channels::of('google', 'cpc'));
        $this->assertSame('Organic search', Channels::of('google.co.in', 'referral'));
        $this->assertSame('Paid social', Channels::of('facebook', 'paid_social'));
        $this->assertSame('Organic social', Channels::of('l.instagram.com', 'referral'));
        $this->assertSame('AI assistants', Channels::of('chatgpt.com', 'referral'));
        $this->assertSame('Email', Channels::of('klaviyo', null));
        $this->assertSame('Referral', Channels::of('theknot.com', 'referral'));
        $this->assertSame('Direct', Channels::of('direct', null));
        $this->assertSame('Other campaigns', Channels::of('partner_x', 'affiliate'));
        $this->assertSame('IN', Sessions::countryOf('Asia/Kolkata'));
        $this->assertNull(Sessions::countryOf('not a zone'));
    }

    public function test_every_report_opens_with_the_shared_range_compare_and_filters(): void
    {
        $this->shop();
        $base = '/app/insights/analytics';

        $o = $this->page("{$base}?range=7d", $this->owner)->assertOk()->assertJsonPath('component', 'insights/overview');
        $this->assertSame(2, $o->json('props.kpis.now.users'));
        $this->assertSame(3, $o->json('props.kpis.now.sessions'));
        $this->assertSame(1, $o->json('props.kpis.now.orders'));
        $this->assertEquals(33.33, $o->json('props.kpis.now.conversion_rate'));
        $this->assertSame(7, count($o->json('props.daily.days')));
        $this->assertSame(['Visits', 'Viewed a product', 'Added to cart', 'Started checkout', 'Added payment info', 'Ordered'], array_column($o->json('props.funnel'), 'label'));
        $this->assertSame([3, 2, 1, 1, 0, 1], array_column($o->json('props.funnel'), 'count'), 'A step Shopify did not report does not hide the order');

        $t = $this->page("{$base}/traffic?range=30d", $this->owner)->assertOk()->assertJsonPath('component', 'insights/table');
        $this->assertEqualsCanonicalizing(['Paid social', 'Organic search', 'Email'], array_column($t->json('props.rows'), 'label'));
        $this->assertSame(3, $t->json('props.totals.sessions'));
        $this->page("{$base}/traffic?tab=source_medium", $this->owner)->assertOk()->assertJsonFragment(['label' => 'google / referral']);

        // A filter applies to every report.
        $f = $this->page("{$base}/traffic?f[device]=mobile", $this->owner)->assertOk();
        $this->assertEqualsCanonicalizing(['Paid social', 'Email'], array_column($f->json('props.rows'), 'label'));

        $this->page("{$base}/campaigns", $this->owner)->assertOk()->assertJsonPath('props.rows.0.label', 'bf_ring');
        $pages = $this->page("{$base}/pages", $this->owner)->assertOk();
        $ring = collect($pages->json('props.rows'))->firstWhere('key', '/products/solitaire-ring');
        $this->assertSame(['Solitaire ring', 2, 1], [$ring['label'], $ring['views'], $ring['entrances']]);
        $this->page("{$base}/landing", $this->owner)->assertOk()->assertJsonFragment(['label' => '/products/solitaire-ring']);
        $this->page("{$base}/search", $this->owner)->assertOk()->assertJsonPath('props.rows.0.label', 'lab grown')
            ->assertJsonPath('props.rows.0.no_results', 100)->assertJsonPath('props.rows.0.ordered', 1);
        $p = $this->page("{$base}/products", $this->owner)->assertOk()->assertJsonPath('props.rows.0.label', 'Solitaire ring');
        $this->assertSame([2, 1, 1040], [$p->json('props.rows.0.views'), $p->json('props.rows.0.orders'), (int) $p->json('props.rows.0.revenue')]);
        $this->page("{$base}/geo", $this->owner)->assertOk()->assertJsonFragment(['label' => 'India']);
        $this->page("{$base}/tech?tab=browser", $this->owner)->assertOk()->assertJsonFragment(['label' => 'Safari']);
        $this->page("{$base}/loyalty", $this->owner)->assertOk()->assertJsonFragment(['label' => 'Returning']);
        $this->page("{$base}/sales", $this->owner)->assertOk();
        $this->page("{$base}/checkout?tab=desktop", $this->owner)->assertOk()->assertJsonPath('props.steps.5.count', 1);
        $this->page("{$base}/retention", $this->owner)->assertOk()->assertJsonPath('component', 'insights/retention');
        $paths = $this->page("{$base}/paths", $this->owner)->assertOk();
        $this->assertSame(['Home', '/products/solitaire-ring', '✓ Order'], $paths->json('props.paths.0.steps'));
        $this->page("{$base}/realtime", $this->owner)->assertOk()->assertJsonPath('component', 'insights/realtime');
        $this->page("{$base}/nothing", $this->owner)->assertNotFound();

        // Custom dates and no comparison.
        $c = $this->page("{$base}/traffic?range=custom&from=".now()->subDays(1)->toDateString().'&to='.now()->toDateString().'&compare=0', $this->owner)->assertOk();
        $this->assertFalse($c->json('props.period.compare'));
        $this->assertSame(2, $c->json('props.totals.sessions'), 'Only the last two visits are in these dates');

        // CSV for the app's download.
        $csv = $this->get("{$base}/traffic?export=csv", $this->as($this->owner) + ['X-OO-Download' => '1']);
        $csv->assertOk();
        $this->assertStringContainsString('Channel,Visits,Users', $csv->streamedContent());
    }

    public function test_customer_journeys_list_and_one_shopper(): void
    {
        $this->shop();
        $j = $this->page('/app/insights/analytics/journeys', $this->owner)->assertOk()->assertJsonPath('component', 'insights/journeys');
        $this->assertSame(2, $j->json('props.summary.now.shoppers'));
        $this->assertSame(1, $j->json('props.summary.now.buyers'));
        $this->assertEquals(2, $j->json('props.summary.now.visits_to_order'));
        $this->assertSame(['Paid social', 'Organic search'], $j->json('props.routes.0.route'));
        $this->assertSame('priya', $j->json('props.list.rows.0.visitor'));
        $this->assertSame('Priya Shah', $j->json('props.list.rows.0.name'), 'The name is read from Shopify');
        $this->assertSame([false, true], array_column($j->json('props.list.rows.0.strip'), 'order'));
        $this->assertSame(1, collect($j->json('props.segments'))->firstWhere('key', 'email')['count']);

        $this->page('/app/insights/analytics/journeys?segment=email', $this->owner)->assertOk()->assertJsonPath('props.list.rows.0.visitor', 'sam');
        $this->page('/app/insights/analytics/journeys?segment=all&q=501', $this->owner)->assertOk()->assertJsonPath('props.list.total', 1);

        $one = $this->page('/app/insights/analytics/journeys/priya', $this->owner)->assertOk()->assertJsonPath('component', 'insights/journey');
        $this->assertSame(2, $one->json('props.journey.facts.visits'));
        $this->assertSame(2, $one->json('props.journey.facts.visits_to_order'));
        $this->assertSame('Paid social', $one->json('props.journey.found.first_channel'));
        $this->assertSame(['Paid social' => 50, 'Organic search' => 50], $one->json('props.journey.found.credit'));
        $this->assertSame('bought', $one->json('props.journey.interests.0.state'));
        $this->assertSame(['Lab Grown'], $one->json('props.journey.searches'));
        $texts = array_column($one->json('props.journey.visits.1.events'), 'text');
        $this->assertContains('First order: Solitaire ring', $texts);
        $this->assertContains('Searched "Lab Grown" · 0 results', $texts);
        $this->page('/app/insights/analytics/journeys/nobody', $this->owner)->assertNotFound();
    }

    public function test_reports_need_the_flag_and_the_plan_and_redaction_removes_visits(): void
    {
        $this->shop();
        $this->store->update(['plan' => 'starter']);
        $this->page('/app/insights/analytics', $this->owner)->assertOk()->assertJsonPath('props.locked', false);
        $locked = $this->page('/app/insights/analytics/traffic', $this->owner)->assertOk()->assertJsonPath('props.locked', true);
        $this->assertSame([], $locked->json('props.rows'));

        FeatureFlag::where('key', 'insights_reports')->update(['mode' => 'off']);
        Features::forget();
        $this->page('/app/insights/analytics', $this->owner)->assertNotFound();
        FeatureFlag::where('key', 'insights_reports')->update(['mode' => 'all']);
        Features::forget();

        \App\Services\Analytics\Journeys::forget($this->store, '501');
        $this->assertFalse(DB::table('analytics_sessions')->where('visitor_id', 'priya')->exists());
        $this->assertTrue(DB::table('analytics_sessions')->where('visitor_id', 'sam')->exists());
    }

    public function test_visits_are_built_in_batches_from_events_recorded_before_them(): void
    {
        $this->shop();
        // An order an older pixel recorded without a visit.
        \App\Models\AnalyticsEvent::create(['store_id' => $this->store->id, 'event' => 'order', 'name' => 'checkout_completed', 'visitor_id' => 'old', 'customer_id' => '700',
            'order_ref' => 'gid://shopify/Order/1', 'value' => 50, 'occurred_at' => now()]);
        // Half-built visits from a run that stopped are replaced, not added to.
        DB::table('analytics_sessions')->where('session_id', 's2')->update(['pageviews' => 99]);
        DB::table('platform_settings')->updateOrInsert(['key' => 'insights_backfill'], ['value' => json_encode(['until' => (int) DB::table('analytics_events')->max('id')]), 'created_at' => now()]);
        $this->artisan('orderorbit:insights-backfill')->assertSuccessful();
        $this->assertNotNull(json_decode(DB::table('platform_settings')->where('key', 'insights_backfill')->value('value'), true)['finished'] ?? null);
        $this->artisan('orderorbit:insights-backfill')->assertSuccessful(); // done: nothing more

        $this->assertSame(4, DB::table('analytics_sessions')->count());
        $this->assertSame(1, (int) DB::table('analytics_sessions')->where('visitor_id', 'old')->value('orders'), 'The order without a visit gets one');
        $this->page('/app/insights/analytics/journeys', $this->owner)->assertOk()->assertJsonPath('props.summary.now.buyers', 2);
        $this->assertSame(1040.0, (float) DB::table('analytics_sessions')->where('session_id', 's2')->value('revenue'));
        $this->assertSame(2, (int) DB::table('analytics_sessions')->where('session_id', 's2')->value('pageviews'), 'Counted once');
    }
}
