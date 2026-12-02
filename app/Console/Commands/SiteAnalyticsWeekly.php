<?php

namespace App\Console\Commands;

use App\Services\Mail\EmailSender;
use App\Services\Mail\OutgoingEmail;
use App\Services\Website\SiteAnalytics;
use App\Services\Website\SiteReport;
use App\Support\GeoIp;
use App\Support\TeamAlert;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/** Website analytics by email every Monday: last week against the week before. */
class SiteAnalyticsWeekly extends Command
{
    protected $signature = 'orderorbit:site-analytics-weekly {--force : Send even when switched off in Settings}';

    protected $description = 'Email the weekly website analytics report';

    public function handle(EmailSender $sender): int
    {
        $s = SiteAnalytics::settings();
        if (! $s['weekly_email'] && ! $this->option('force')) {
            $this->info('The weekly email is switched off.');

            return self::SUCCESS;
        }
        $to = $s['weekly_to'] ?: array_filter([TeamAlert::recipient()]);
        if (! $to) {
            $this->warn('No address to send to.');

            return self::SUCCESS;
        }
        $tz = $s['timezone'];
        $end = Carbon::now($tz)->startOfWeek()->subSecond();
        $from = $end->copy()->startOfWeek();
        $report = new SiteReport($from, $end, [], $tz);
        $now = $report->totals();
        $before = $report->previous()->totals();
        $installs = $report->installs();
        $installsBefore = $report->previous()->installs();

        $e = fn ($v) => e((string) $v);
        $change = function ($a, $b) {
            if (! $b) {
                return $a ? 'new' : '–';
            }
            $p = round(($a - $b) / $b * 100);

            return ($p > 0 ? '+' : '').$p.'%';
        };
        $kpis = [['Users', $now['users'], $before['users']], ['New users', $now['new'], $before['new']], ['Sessions', $now['sessions'], $before['sessions']],
            ['Engagement rate', $now['engagement_rate'].'%', null, $now['engagement_rate'], $before['engagement_rate']], ['Install clicks', $now['installs'], $before['installs']],
            ['App installs', $installs['total'], $installsBefore['total']], ['Contact forms', $now['conversions'] - $now['installs'], $before['conversions'] - $before['installs']]];
        $lines = [];
        $kpiHtml = '';
        foreach ($kpis as $k) {
            [$label, $shown] = $k;
            $c = isset($k[3]) ? $change($k[3], $k[4]) : $change($k[1], $k[2]);
            $kpiHtml .= '<tr><td style="padding:6px 0">'.$e($label).'</td><td style="padding:6px 0;text-align:right;font-weight:700">'.$e(is_int($shown) ? number_format($shown) : $shown).'</td><td style="padding:6px 0 6px 12px;text-align:right;color:#6b6880">'.$e($c).'</td></tr>';
            $lines[] = "{$label}: ".(is_int($shown) ? number_format($shown) : $shown)." ({$c})";
        }
        $table = function (string $title, array $rows, string $count = 'users') use ($e, &$lines) {
            $lines[] = "\n{$title}";
            $html = '<h2 style="margin:22px 0 6px;font:700 15px Arial,sans-serif">'.$e($title).'</h2><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:14px">';
            foreach ($rows as [$name, $n]) {
                $html .= '<tr><td style="padding:4px 0;border-bottom:1px solid #f0eef5;word-break:break-all">'.$e($name).'</td><td style="padding:4px 0;border-bottom:1px solid #f0eef5;text-align:right">'.$e(number_format($n)).'</td></tr>';
                $lines[] = "  {$name}: {$n}";
            }

            return $html.($rows ? '' : '<tr><td style="color:#6b6880">No data.</td></tr>').'</table>';
        };
        $body = $table('Top pages (views)', array_map(fn ($p) => [$p['name'], $p['views']], $report->pages(8)))
            .$table('Channels (users)', array_map(fn ($c) => [$c['name'] ?? '(not set)', $c['users']], $report->channels()))
            .$table('Countries (users)', array_map(fn ($c) => [GeoIp::countryName($c['name']), $c['users']], $report->countries(8)))
            .$table('App installs by channel', array_map(null, array_keys(($installs['by'])('channel')), array_values(($installs['by'])('channel'))));

        $period = $from->format('j M').' – '.$end->format('j M Y');
        $subject = "Website: {$now['users']} users, {$installs['total']} installs · week of {$period}";
        $link = route('admin.site-analytics', ['from' => $from->format('Y-m-d'), 'to' => $end->format('Y-m-d')]);
        $html = '<!doctype html><html><body style="margin:0;padding:24px 12px;background:#f4f4f8;font:15px/1.6 -apple-system,BlinkMacSystemFont,Segoe UI,Helvetica,Arial,sans-serif;color:#1b1830">'
            .'<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#fff;border:1px solid #e6e4ef;border-radius:14px">'
            .'<tr><td style="padding:18px 24px;border-bottom:1px solid #f0eef5;font:700 17px Arial,sans-serif">Growvia website · weekly report</td></tr><tr><td style="padding:24px">'
            .'<p style="margin:0 0 12px;color:#55606b">'.$e($period).' ('.$e($tz).'), compared with the week before. People only; crawlers and the team are not counted.</p>'
            .'<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:15px">'.$kpiHtml.'</table>'.$body
            .'<p style="margin:22px 0 0"><a href="'.$e($link).'" style="display:inline-block;padding:12px 20px;border-radius:10px;background:#5b45f0;color:#fff;font-weight:700;text-decoration:none">Open website analytics</a></p>'
            .'</td></tr><tr><td style="padding:14px 24px;border-top:1px solid #f0eef5;font-size:12px;color:#6b6880">Switch this email off or change who gets it in Internal Admin › Website analytics › Settings.</td></tr></table></td></tr></table></body></html>';
        $text = "Growvia website, {$period} ({$tz})\n\n".implode("\n", $lines)."\n\nOpen website analytics: {$link}";

        foreach ($to as $address) {
            $result = $sender->send(new OutgoingEmail($address, $subject, $html, $text, category: 'team_alert'));
            $this->line($address.': '.($result->ok() ? 'sent' : 'not sent: '.$result->error));
        }

        return self::SUCCESS;
    }
}
