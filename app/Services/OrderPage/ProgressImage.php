<?php

namespace App\Services\OrderPage;

use Illuminate\Support\Carbon;

/**
 * The order progress bar and steps as a picture, drawn like the design (circles joined by a line,
 * ✓ for done steps, the current step ringed, in the store's colour). Customer account blocks can't
 * draw shapes or use custom colours, so the block shows this picture with the texts as real text.
 * "row" is the wide layout; "column" stacks the steps for phones.
 */
class ProgressImage
{
    /** Drawn this many times larger, then scaled down for smooth edges. Sizes are the PNG's (shown at half size). */
    private const SS = 3;

    /**
     * The steps laid out from the order date: each step's dates, the current step, how far along,
     * and whether it's late or done (same rules as the customer account block).
     */
    public static function plan(array $progress, string $placed, string $today, bool $shipped): array
    {
        $business = $progress['counting'] === 'business';
        $days = OrderPage::stepDays($progress);
        $start = Carbon::parse($placed)->startOfDay();
        $now = Carbon::parse($today)->startOfDay();
        $cursor = $start->copy();
        $add = function (Carbon $d, int $n) use ($business) {
            $d = $d->copy();
            while ($n > 0) {
                $d->addDay();
                if (! $business || ! $d->isWeekend()) {
                    $n--;
                }
            }

            return $d;
        };
        $steps = [];
        foreach (array_values($progress['steps']) as $i => $s) {
            $from = $add($cursor, 1);
            $to = $add($cursor, $days[$i]);
            $cursor = $to;
            $steps[] = ['name' => (string) $s['name'], 'from' => $from, 'to' => $to];
        }
        $active = null;
        foreach ($steps as $i => $s) {
            if ($now->lte($s['to'])) {
                $active = $i;
                break;
            }
        }
        $late = ! $shipped && $active === null;
        $active ??= count($steps) - 1;
        $last = end($steps)['to'];
        $span = max(1, $start->diffInDays($last));
        $pct = $shipped ? 100 : (int) min($late ? 96 : 100, max(3, round($start->diffInDays($now, false) / $span * 100)));
        foreach ($steps as $i => &$s) {
            $s['state'] = $shipped || $i < $active ? 'done' : ($i === $active ? 'now' : 'next');
        }

        return ['steps' => $steps, 'active' => $active, 'late' => $late, 'shipped' => $shipped, 'pct' => $pct, 'ship_by' => $last];
    }

    /** PNG bytes. */
    public static function png(array $plan, string $color, bool $bar, bool $dates, string $layout): string
    {
        return $layout === 'column' ? self::column($plan, $color, $bar, $dates) : self::row($plan, $color, $bar, $dates);
    }

    /** Width and height of the wide picture (the block reserves exactly this shape). */
    public static function rowSize(bool $bar, bool $dates): array
    {
        return [720, ($bar ? 64 : 12) + 118 + ($dates ? 40 : 0)];
    }

    private static function row(array $plan, string $color, bool $bar, bool $dates): string
    {
        // 720 wide with large text: still readable when a phone shows it about 330 wide.
        $n = count($plan['steps']);
        [$w, $h] = self::rowSize($bar, $dates);
        $top = $bar ? 64 : 12;
        [$img, $c] = self::canvas($w, $h, $color);
        $s = self::SS;
        if ($bar) {
            self::bar($img, $c, 0, 8, $w, 16, $plan['pct']);
        }
        $col = $w / $n;
        $cy = $top + 30;
        // The line between circles: coloured up to the current step.
        for ($i = 0; $i < $n - 1; $i++) {
            $x1 = $col * $i + $col / 2;
            $x2 = $col * ($i + 1) + $col / 2;
            $done = $plan['steps'][$i + 1]['state'] !== 'next';
            imagefilledrectangle($img, (int) ($x1 * $s), (int) (($cy - 3) * $s), (int) ($x2 * $s), (int) (($cy + 3) * $s), $done ? $c['accent'] : $c['track']);
        }
        foreach ($plan['steps'] as $i => $step) {
            $x = $col * $i + $col / 2;
            self::dot($img, $c, $x, $cy, $step['state'], $i + 1);
            $size = $n > 4 ? 19 : 22;
            self::text($img, self::fit($step['name'], $size, true, $col - 10), $size, $x, $cy + 74, $step['state'] === 'now' ? $c['accent'] : ($step['state'] === 'next' ? $c['ink'] : $c['ink']), true, 'center');
            if ($dates) {
                self::text($img, self::fit(self::range($step), $n > 4 ? 16 : 18, false, $col - 6), $n > 4 ? 16 : 18, $x, $cy + 112, $c['muted'], false, 'center');
            }
        }

        return self::output($img, $w, $h);
    }

    private static function column(array $plan, string $color, bool $bar, bool $dates): string
    {
        $n = count($plan['steps']);
        $w = 640;
        $top = $bar ? 56 : 8;
        $rowH = $dates ? 92 : 72;
        $h = $top + $rowH * $n + 4;
        [$img, $c] = self::canvas($w, $h, $color);
        $s = self::SS;
        if ($bar) {
            self::bar($img, $c, 0, 8, $w, 16, $plan['pct']);
        }
        $x = 34;
        for ($i = 0; $i < $n - 1; $i++) {
            $y1 = $top + $rowH * $i + 32;
            $y2 = $top + $rowH * ($i + 1) + 32;
            $done = $plan['steps'][$i + 1]['state'] !== 'next';
            imagefilledrectangle($img, (int) (($x - 3) * $s), (int) ($y1 * $s), (int) (($x + 3) * $s), (int) ($y2 * $s), $done ? $c['accent'] : $c['track']);
        }
        foreach ($plan['steps'] as $i => $step) {
            $y = $top + $rowH * $i + 32;
            self::dot($img, $c, $x, $y, $step['state'], $i + 1);
            self::text($img, self::fit($step['name'], 25, true, $w - 100), 25, 88, $y + ($dates ? -2 : 9), $step['state'] === 'now' ? $c['accent'] : $c['ink'], true, 'left');
            if ($dates) {
                self::text($img, self::range($step), 20, 88, $y + 30, $c['muted'], false, 'left');
            }
        }

        return self::output($img, $w, $h);
    }

    private static function canvas(int $w, int $h, string $color): array
    {
        $s = self::SS;
        $img = imagecreatetruecolor($w * $s, $h * $s);
        imagesavealpha($img, true);
        imagealphablending($img, false);
        imagefill($img, 0, 0, imagecolorallocatealpha($img, 255, 255, 255, 127));
        imagealphablending($img, true);
        [$r, $g, $b] = sscanf(preg_match('/^#[0-9a-fA-F]{6}$/', $color) ? $color : '#5b45f0', '#%02x%02x%02x');
        $mix = fn ($v, $t) => (int) round($v + (255 - $v) * $t);

        return [$img, [
            'accent' => imagecolorallocate($img, $r, $g, $b),
            'halo' => imagecolorallocate($img, $mix($r, .85), $mix($g, .85), $mix($b, .85)),
            'track' => imagecolorallocate($img, 227, 227, 227),
            'grey' => imagecolorallocate($img, 214, 214, 214),
            'ink' => imagecolorallocate($img, 26, 26, 26),
            'muted' => imagecolorallocate($img, 112, 112, 112),
            'faint' => imagecolorallocate($img, 154, 154, 154),
            'white' => imagecolorallocate($img, 255, 255, 255),
        ]];
    }

    private static function bar($img, array $c, int $x, int $y, int $w, int $h, int $pct): void
    {
        self::pill($img, $x, $y, $w, $h, $c['track']);
        if ($pct > 0) {
            self::pill($img, $x, $y, max($h, (int) round($w * $pct / 100)), $h, $c['accent']);
        }
    }

    /** A rounded bar. */
    private static function pill($img, int $x, int $y, int $w, int $h, int $color): void
    {
        $s = self::SS;
        $r = $h / 2;
        imagefilledrectangle($img, (int) (($x + $r) * $s), $y * $s, (int) (($x + $w - $r) * $s), ($y + $h) * $s - 1, $color);
        imagefilledellipse($img, (int) (($x + $r) * $s), (int) (($y + $r) * $s), $h * $s, $h * $s, $color);
        imagefilledellipse($img, (int) (($x + $w - $r) * $s), (int) (($y + $r) * $s), $h * $s, $h * $s, $color);
    }

    private static function dot($img, array $c, float $x, float $y, string $state, int $n): void
    {
        $s = self::SS;
        $X = (int) ($x * $s);
        $Y = (int) ($y * $s);
        $d = 56 * $s;
        if ($state === 'now') {
            imagefilledellipse($img, $X, $Y, 80 * $s, 80 * $s, $c['halo']);
        }
        $ring = $state === 'next' ? $c['grey'] : $c['accent'];
        imagefilledellipse($img, $X, $Y, $d, $d, $ring);
        if ($state !== 'done') {
            imagefilledellipse($img, $X, $Y, $d - 10 * $s, $d - 10 * $s, $c['white']);
            self::text($img, (string) $n, 22, $x, $y + 8, $state === 'now' ? $c['accent'] : $c['faint'], true, 'center');

            return;
        }
        // A tick.
        imagesetthickness($img, 5 * $s);
        imageline($img, (int) (($x - 11) * $s), (int) (($y + 1) * $s), (int) (($x - 3) * $s), (int) (($y + 9) * $s), $c['white']);
        imageline($img, (int) (($x - 3) * $s), (int) (($y + 9) * $s), (int) (($x + 12) * $s), (int) (($y - 8) * $s), $c['white']);
        imagesetthickness($img, 1);
    }

    private static function text($img, string $text, int $size, float $x, float $y, int $color, bool $bold, string $align): void
    {
        $s = self::SS;
        $font = self::font($bold);
        if ($align === 'center') {
            $box = imagettfbbox($size * $s, 0, $font, $text);
            $x -= ($box[2] - $box[0]) / $s / 2;
        }
        imagettftext($img, $size * $s, 0, (int) ($x * $s), (int) ($y * $s), $color, $font, $text);
    }

    /** Shortens a text with … to fit the width. */
    private static function fit(string $text, int $size, bool $bold, float $width): string
    {
        $measure = fn ($t) => (($b = imagettfbbox($size, 0, self::font($bold), $t))[2] - $b[0]);
        if ($measure($text) <= $width) {
            return $text;
        }
        while (mb_strlen($text) > 1 && $measure($text.'…') > $width) {
            $text = mb_substr($text, 0, -1);
        }

        return rtrim($text).'…';
    }

    private static function range(array $step): string
    {
        if ($step['from']->isSameDay($step['to'])) {
            return $step['to']->format('j M');
        }

        return $step['from']->isSameMonth($step['to']) ? $step['from']->format('j').'–'.$step['to']->format('j M') : $step['from']->format('j M').'–'.$step['to']->format('j M');
    }

    private static function font(bool $bold): string
    {
        return base_path('vendor/dompdf/dompdf/lib/fonts/'.($bold ? 'DejaVuSans-Bold.ttf' : 'DejaVuSans.ttf'));
    }

    private static function output($img, int $w, int $h): string
    {
        // Drawn large and scaled down: smooth circles and lines.
        $out = imagecreatetruecolor($w, $h);
        imagesavealpha($out, true);
        imagealphablending($out, false);
        imagefill($out, 0, 0, imagecolorallocatealpha($out, 255, 255, 255, 127));
        imagecopyresampled($out, $img, 0, 0, 0, 0, $w, $h, $w * self::SS, $h * self::SS);
        ob_start();
        imagepng($out, null, 6);
        $png = (string) ob_get_clean();
        imagedestroy($img);
        imagedestroy($out);

        return $png;
    }
}
