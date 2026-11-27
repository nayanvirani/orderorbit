<?php

namespace App\Services\Website;

use App\Support\GeoIp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Analytics for the public website (Internal Admin › Website analytics), like a small Google
 * Analytics kept on our own server: every page view with IP, country, device, browser, where the
 * visitor came from (UTM tags or the referring site) and time on page, plus clicks on buttons such
 * as "Install app". Visitors who accept the cookie banner keep one id across visits (first-party
 * cookie gv_vid); others are counted with an anonymous key that changes every day. A visitor who
 * sends the contact form is linked to their name, email and store.
 */
class SiteAnalytics
{
    public const COOKIE = 'gv_vid';

    public const CONSENT = 'gv_consent';

    /** A session ends after this many minutes without a page view. */
    public const SESSION_MINUTES = 30;

    private const SEARCH = ['google.', 'bing.com', 'duckduckgo.com', 'yahoo.', 'yandex.', 'baidu.com', 'ecosia.org', 'search.brave.com'];

    private const SOCIAL = ['facebook.com', 'instagram.com', 'linkedin.com', 'lnkd.in', 't.co', 'twitter.com', 'x.com', 'reddit.com', 'youtube.com', 'pinterest.', 'tiktok.com', 'quora.com'];

    /** What a page view needs from the request (read before the reply, saved after it). */
    public static function capture(Request $request, ?string $visitorCookie): array
    {
        $agent = (string) $request->userAgent();
        $referrer = (string) $request->headers->get('referer', '');
        $refHost = strtolower((string) parse_url($referrer, PHP_URL_HOST));
        $own = strtolower($request->getHost());
        $external = $refHost !== '' && $refHost !== $own && ! str_ends_with($refHost, '.'.$own);
        $utm = fn ($k) => ($v = trim((string) $request->query($k))) !== '' ? mb_substr($v, 0, 120) : null;
        $source = $utm('utm_source') ?? ($external ? preg_replace('/^www\./', '', $refHost) : null);
        $medium = $utm('utm_medium') ?? match (true) {
            ! $external => null,
            collect(self::SEARCH)->contains(fn ($s) => str_contains($refHost, $s)) => 'organic',
            collect(self::SOCIAL)->contains(fn ($s) => str_contains($refHost, $s)) => 'social',
            default => 'referral',
        };
        $ip = (string) $request->ip();
        $consent = $request->cookie(self::CONSENT) === 'yes';

        return [
            'key' => $consent && $visitorCookie ? $visitorCookie : 'd:'.substr(hash('sha256', $ip.'|'.$agent.'|'.now()->toDateString().'|'.config('app.key')), 0, 40),
            'consent' => $consent && $visitorCookie !== null,
            'ip' => $ip, 'country' => GeoIp::country($ip), 'path' => '/'.ltrim(mb_substr($request->path(), 0, 250), '/'),
            'referrer' => $external ? mb_substr($referrer, 0, 255) : null, 'source' => $source, 'medium' => $medium ? mb_substr($medium, 0, 60) : null,
            'campaign' => $utm('utm_campaign'), 'language' => mb_substr(strtolower(explode(',', (string) $request->headers->get('accept-language', ''))[0]), 0, 12) ?: null,
        ] + self::device($agent);
    }

    /** Device type, browser and system from a user agent. */
    public static function device(string $agent): array
    {
        $a = strtolower($agent);

        return [
            'device' => match (true) { str_contains($a, 'ipad') || str_contains($a, 'tablet') => 'Tablet', str_contains($a, 'mobi') || str_contains($a, 'iphone') || str_contains($a, 'android') => 'Mobile', default => 'Desktop' },
            'browser' => match (true) {
                str_contains($a, 'edg/') => 'Edge', str_contains($a, 'opr/') || str_contains($a, 'opera') => 'Opera', str_contains($a, 'samsungbrowser') => 'Samsung Internet',
                str_contains($a, 'firefox') || str_contains($a, 'fxios') => 'Firefox', str_contains($a, 'chrome') || str_contains($a, 'crios') => 'Chrome',
                str_contains($a, 'safari') => 'Safari', default => 'Other',
            },
            'os' => match (true) {
                str_contains($a, 'iphone') || str_contains($a, 'ipad') => 'iOS', str_contains($a, 'android') => 'Android', str_contains($a, 'windows') => 'Windows',
                str_contains($a, 'mac os') || str_contains($a, 'macintosh') => 'macOS', str_contains($a, 'linux') => 'Linux', default => 'Other',
            },
        ];
    }

    /** Saves a page view (after the reply). */
    public static function recordView(array $c, string $token): void
    {
        try {
            DB::transaction(function () use ($c, $token) {
                $now = now();
                $visitor = DB::table('site_visitors')->where('visitor_key', $c['key'])->lockForUpdate()->first();
                $newSession = ! $visitor || ! $visitor->session_key || \Illuminate\Support\Carbon::parse($visitor->last_seen_at)->lt($now->copy()->subMinutes(self::SESSION_MINUTES));
                $session = $newSession ? Str::random(24) : $visitor->session_key;
                $fields = ['last_seen_at' => $now, 'session_key' => $session, 'ip' => $c['ip'], 'country' => $c['country'] ?? $visitor?->country,
                    'device' => $c['device'], 'browser' => $c['browser'], 'os' => $c['os'], 'language' => $c['language'], 'consent' => $c['consent']];
                if ($visitor) {
                    DB::table('site_visitors')->where('id', $visitor->id)->update($fields + ['pageviews' => $visitor->pageviews + 1, 'visits' => $visitor->visits + ($newSession ? 1 : 0)]);
                    $id = $visitor->id;
                } else {
                    $id = DB::table('site_visitors')->insertGetId($fields + ['visitor_key' => $c['key'], 'first_seen_at' => $now, 'visits' => 1, 'pageviews' => 1,
                        'first_landing' => $c['path'], 'first_source' => $c['source'], 'first_referrer' => $c['referrer']]);
                }
                DB::table('site_hits')->insert(['site_visitor_id' => $id, 'token' => $token, 'session_key' => $session, 'kind' => 'view', 'path' => $c['path'],
                    'referrer' => $c['referrer'], 'source' => $c['source'], 'medium' => $c['medium'], 'campaign' => $c['campaign'],
                    'ip' => $c['ip'], 'country' => $c['country'], 'created_at' => $now]);
            });
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** The page's beacon: time on page (when leaving) or a click on a tracked button. */
    public static function beacon(string $token, ?int $ms, ?string $event, ?string $label): void
    {
        $view = DB::table('site_hits')->where('token', $token)->where('kind', 'view')->first();
        if (! $view) {
            return;
        }
        if ($event !== null && $event !== '') {
            DB::table('site_hits')->insert(['site_visitor_id' => $view->site_visitor_id, 'session_key' => $view->session_key, 'kind' => 'event', 'path' => $view->path,
                'event' => mb_substr(preg_replace('/[^a-z0-9_]/', '', strtolower($event)), 0, 60), 'label' => $label !== null ? mb_substr(trim($label), 0, 120) : null,
                'ip' => $view->ip, 'country' => $view->country, 'created_at' => now()]);
        } elseif ($ms !== null && $ms > 0) {
            // Time on page, at most 30 minutes (a tab left open isn't reading).
            DB::table('site_hits')->where('id', $view->id)->update(['duration_ms' => min($ms, 30 * 60 * 1000)]);
        }
    }

    /** Links today's visitor to what they sent in the contact form. */
    public static function identify(Request $request, \App\Models\ContactSubmission $m): void
    {
        try {
            $c = self::capture($request, self::visitorCookie($request));
            DB::table('site_visitors')->where('visitor_key', $c['key'])->update(['name' => mb_substr($m->name, 0, 120), 'email' => mb_substr($m->email, 0, 190),
                'store_url' => $m->store_url ? mb_substr($m->store_url, 0, 190) : null, 'contact_submission_id' => $m->id]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    public static function visitorCookie(Request $request): ?string
    {
        $v = $request->cookie(self::COOKIE);

        return is_string($v) && preg_match('/^[A-Za-z0-9]{32}$/', $v) ? $v : null;
    }

    /** Old data goes: page views after 13 months, IP addresses after 90 days. */
    public static function prune(): array
    {
        $hits = DB::table('site_hits')->where('created_at', '<', now()->subMonths(13))->delete();
        DB::table('site_hits')->where('created_at', '<', now()->subDays(90))->whereNotNull('ip')->update(['ip' => null]);
        DB::table('site_visitors')->where('last_seen_at', '<', now()->subDays(90))->whereNotNull('ip')->update(['ip' => null]);
        $visitors = DB::table('site_visitors')->where('last_seen_at', '<', now()->subMonths(13))->delete();
        DB::table('crawler_hits')->where('day', '<', now()->subMonths(13)->toDateString())->delete();

        return [$hits, $visitors];
    }
}
