<?php

namespace App\Http\Middleware;

use App\Services\Website\SiteAnalytics;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Website analytics: records each public page a person opens (crawlers, the Growvia team and
 * link prefetches are left out) after the page is sent, and gives the page a token for its
 * time-on-page and click beacon. The visitor cookie is set only after the cookie banner's Accept.
 */
class TrackSiteVisit
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $prefetch = str_contains(strtolower($request->headers->get('sec-purpose', '').$request->headers->get('purpose', '')), 'prefetch');
        if (! $request->isMethod('GET') || $response->getStatusCode() !== 200 || $request->attributes->get('crawler') || $prefetch
            || ! str_contains((string) $response->headers->get('Content-Type'), 'text/html') || $request->user()?->is_admin
            || in_array($request->ip(), SiteAnalytics::settings()['exclude_ips'], true)) {
            return $response;
        }

        // The cookie needs Accept, unless the settings allow it without a banner for this country.
        $country = \App\Support\GeoIp::country($request->ip());
        $visitor = SiteAnalytics::visitorCookie($request);
        if (SiteAnalytics::consents($request, $country)) {
            if (! $visitor) {
                $visitor = Str::random(32);
                Cookie::queue(Cookie::make(SiteAnalytics::COOKIE, $visitor, 60 * 24 * 365, '/', null, $request->isSecure(), true, false, 'Lax'));
            }
            if (! $request->cookie(SiteAnalytics::CONSENT)) {
                // No banner for this visit (checked again on the next one).
                Cookie::queue(Cookie::make(SiteAnalytics::CONSENT, 'auto', 0, '/', null, $request->isSecure(), false, false, 'Lax'));
            }
        }
        $capture = SiteAnalytics::capture($request, $visitor);
        $token = Str::random(20);
        $content = $response->getContent();
        if (is_string($content) && str_contains($content, '</head>')) {
            $response->setContent(preg_replace('#</head>#', '<meta name="gv-hit" content="'.$token.'"></head>', $content, 1));
        }
        defer(fn () => SiteAnalytics::recordView($capture, $token));

        return $response;
    }
}
