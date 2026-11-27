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
        $this->actingAs($admin)->get('/admin/website-analytics')->assertOk()->assertSee('Website analytics')->assertSee('/pricing')->assertSee('Install clicks');
        $id = DB::table('site_visitors')->value('id');
        $this->actingAs($admin)->get('/admin/website-analytics/visitors/'.$id)->assertOk()->assertSee('Everything this visitor did');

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
}
