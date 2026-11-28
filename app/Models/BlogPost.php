<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/** A blog article, managed in Internal Admin → Blog and shown at /blog/{slug}. */
class BlogPost extends Model
{
    public const CATEGORIES = ['CRO', 'AOV', 'Checkout', 'Retention', 'Testing', 'Guides', 'News'];

    protected $fillable = ['slug', 'title', 'category', 'excerpt', 'body', 'feature', 'seo_title', 'seo_description', 'status', 'published_at', 'featured', 'updated_by',
        'focus_keyword', 'canonical_url', 'og_image', 'noindex', 'faqs'];

    protected function casts(): array
    {
        return ['published_at' => 'datetime', 'featured' => 'boolean', 'noindex' => 'boolean', 'faqs' => 'array'];
    }

    /** Questions and answers with both parts filled in. */
    public function faqList(): array
    {
        return array_values(array_filter((array) $this->faqs, fn ($f) => trim((string) ($f['question'] ?? '')) !== '' && trim((string) ($f['answer'] ?? '')) !== ''));
    }

    /**
     * The SEO check shown in the editor: [label, passed (true, false, or null when it doesn't
     * apply), what to do]. Based on common search guidelines, not a guarantee of ranking.
     */
    public function seoChecks(): array
    {
        $title = (string) ($this->seo_title ?: $this->title);
        $description = (string) ($this->seo_description ?: $this->excerpt);
        $body = (string) $this->body;
        $text = trim(preg_replace('/\s+/', ' ', strip_tags((string) Str::markdown($body, ['html_input' => 'strip']))));
        $words = str_word_count($text);
        $keyword = mb_strtolower(trim((string) $this->focus_keyword));
        // The keyword's main words (search engines match words, not the exact phrase): all must appear, in any order.
        $stop = ['a', 'an', 'the', 'to', 'of', 'in', 'on', 'for', 'and', 'or', 'how', 'what', 'is', 'your', 'my', 'with', 'do', 'i', 'can'];
        $terms = array_values(array_filter(preg_split('/\s+/', $keyword) ?: [], fn ($w) => $w !== '' && ! in_array($w, $stop, true)));
        $has = fn (string $haystack) => $terms !== [] && collect($terms)->every(fn ($w) => str_contains(mb_strtolower($haystack), $w));
        $first = mb_strtolower(implode(' ', array_slice(explode(' ', $text), 0, 100)));
        preg_match_all('/^##\s+(.+)$/m', $body, $h2);
        preg_match_all('/\]\((\/[^)\s]*)\)/', $body, $internal);
        preg_match_all('/!\[([^\]]*)\]\(/', $body, $images);
        // How often the keyword's rarest main word appears.
        $count = $terms ? min(array_map(fn ($w) => substr_count(mb_strtolower($text), $w), $terms)) : 0;
        $density = $words ? round($count / $words * 100, 1) : 0;
        $len = fn ($s) => mb_strlen($s);

        return [
            ['Search title is 30–60 characters', $len($title) >= 30 && $len($title) <= 60, $len($title).' characters now. Google cuts longer titles.'],
            ['Meta description is 120–160 characters', $len($description) >= 120 && $len($description) <= 160, $len($description).' characters now.'],
            ['Focus keyword set', $keyword !== '', 'Add the phrase people search for, e.g. "how to test shopify checkout".'],
            ['Keyword in the search title', $keyword === '' ? null : $has($title), 'Put the keyword, or most of it, in the search title.'],
            ['Keyword in the meta description', $keyword === '' ? null : $has($description), 'Use the keyword once in the description.'],
            ['Keyword in the address', $keyword === '' ? null : $terms !== [] && collect($terms)->every(fn ($w) => str_contains((string) $this->slug, Str::slug($w))), 'Main words of the keyword in /blog/…'],
            ['Keyword in the first 100 words', $keyword === '' ? null : $has($first), 'Mention it early in the article.'],
            ['Keyword in a section heading (##)', $keyword === '' ? null : collect($h2[1] ?? [])->contains(fn ($h) => $has($h)), 'Use it in at least one ## heading.'],
            ['Keyword used naturally (0.5–3%)', $keyword === '' ? null : $density >= 0.5 && $density <= 3, "Main words used about {$count} times ({$density}%). Too often reads as spam."],
            ['At least 600 words', $words >= 600, number_format($words).' words now.'],
            ['Section headings', count($h2[1] ?? []) >= 2, count($h2[1] ?? []).' ## headings. They help readers and Google.'],
            ['Links to other Growvia pages', count($internal[1] ?? []) >= 2, count($internal[1] ?? []).' links like [text](/features/bundles). Aim for 2 or more.'],
            ['Images have alt text', $images[1] ? collect($images[1])->every(fn ($a) => trim($a) !== '') : null, 'Describe each image: ![what it shows](…)'],
            ['Questions and answers', count($this->faqList()) >= 2 ? true : null, 'Optional: 2 or more can show as rich results in Google.'],
            ['Shown to search engines', ! $this->noindex, 'Hidden from search engines while "noindex" is on.'],
        ];
    }

    /** Live on the website: published, with a publish date that has arrived. */
    public function scopeLive(Builder $query): Builder
    {
        return $query->where('status', 'published')->whereNotNull('published_at')->where('published_at', '<=', now());
    }

    public function isLive(): bool
    {
        return $this->status === 'published' && $this->published_at !== null && $this->published_at->lte(now());
    }

    public function url(): string
    {
        return route('site.blog.post', $this->slug);
    }

    /** About 220 words a minute, rounded up. */
    public function readingMinutes(): int
    {
        return max(1, (int) ceil(str_word_count(strip_tags((string) $this->body)) / 220));
    }

    /** The article as HTML (raw HTML in the Markdown is stripped) and a table of contents from its ## headings. */
    public function render(): array
    {
        $html = (string) Str::markdown((string) $this->body, ['html_input' => 'strip', 'allow_unsafe_links' => false]);
        $toc = [];
        $html = preg_replace_callback('/<h2>(.*?)<\/h2>/s', function ($m) use (&$toc) {
            $text = trim(html_entity_decode(strip_tags($m[1])));
            $id = Str::slug($text) ?: 'section-'.(count($toc) + 1);
            $toc[] = [$id, $text];

            return "<h2 id=\"{$id}\">{$m[1]}</h2>";
        }, $html);
        $html = str_replace(['<table>', '</table>'], ['<div class="legal-table"><table>', '</table></div>'], $html);

        return ['html' => new HtmlString($html), 'toc' => $toc];
    }
}
