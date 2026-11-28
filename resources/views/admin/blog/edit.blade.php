@extends('admin.layout')
@section('title', $post->exists ? $post->title : 'New article')
@section('content')
@php($live = $post->exists && $post->isLive())
<p class="ad-crumbs"><a href="{{ route('admin.blog') }}">Blog</a> / {{ $post->exists ? $post->title : 'New article' }}</p>
<div class="ad-head">
    <div>
        <h1>{{ $post->exists ? $post->title : 'New article' }}</h1>
        @if ($post->exists)
            <p>
                @if ($live)<a href="{{ $post->url() }}" target="_blank" rel="noopener">/blog/{{ $post->slug }} ↗</a> · Live since {{ $post->published_at->toFormattedDateString() }}
                @elseif ($post->status === 'published')Scheduled for {{ $post->published_at->toFormattedDateString() }}
                @else Draft: hidden from the website @endif
                · {{ $post->readingMinutes() }} min read
            </p>
        @endif
    </div>
</div>

@if ($errors->any())
    <div class="ad-note warn">{{ $errors->first() }}</div>
@endif

<form method="POST" action="{{ $post->exists ? route('admin.blog.update', $post->id) : route('admin.blog.store') }}" class="ad-form">
    @csrf
    <div class="ad-legal">
        <div>
            <section class="ad-card">
                <div class="ad-fields">
                    <label style="grid-column:1/-1">Title<input name="title" value="{{ old('title', $post->title) }}" required maxlength="160"></label>
                    <label style="grid-column:1/-1">Address<span class="ad-input-prefix"><span>/blog/</span><input name="slug" value="{{ old('slug', $post->slug) }}" pattern="[a-z0-9]+(-[a-z0-9]+)*" maxlength="120" placeholder="made from the title"></span><small>Lowercase letters, numbers and dashes. Changing it breaks links to the old address.</small></label>
                    <label style="grid-column:1/-1">Summary<input name="excerpt" value="{{ old('excerpt', $post->excerpt) }}" maxlength="300"><small>Shown on the blog list and under the title.</small></label>
                </div>
                <label style="margin-top:14px">Article (Markdown)
                    <textarea name="body" class="ad-code" rows="34" required>{{ old('body', $post->body) }}</textarea>
                    <small><code>## Heading</code> starts a section (and an "On this page" link) · <code>**bold**</code> · <code>- item</code> · <code>1. step</code> · <code>[text](https://…)</code> · tables with <code>| a | b |</code></small>
                </label>
            </section>

            {{-- Questions and answers: shown at the end of the article and marked up for Google (FAQ rich results). --}}
            @php($faqs = old('faqs', $post->faqs ?: []))
            @php($faqs = array_pad(array_values((array) $faqs), max(3, count((array) $faqs) + 1), ['question' => '', 'answer' => '']))
            <section class="ad-card">
                <h2>Questions and answers</h2>
                <p class="ad-muted" style="margin-top:0">Shown at the end of the article under "Questions", and marked up so Google can show them in results. Empty rows are skipped. Up to 10.</p>
                @foreach (array_slice($faqs, 0, 10) as $i => $f)
                    <div class="ad-fields" style="border-top:1px solid var(--line);padding-top:10px;margin-top:10px">
                        <label style="grid-column:1/-1">Question {{ $i + 1 }}<input name="faqs[{{ $i }}][question]" value="{{ $f['question'] ?? '' }}" maxlength="200"></label>
                        <label style="grid-column:1/-1">Answer<textarea name="faqs[{{ $i }}][answer]" rows="2" maxlength="1000">{{ $f['answer'] ?? '' }}</textarea></label>
                    </div>
                @endforeach
                <small class="ad-muted">Save to get another empty row.</small>
            </section>
        </div>

        <aside>
            <section class="ad-card">
                <h2>Publish</h2>
                <label>Publish date (UTC)<input type="datetime-local" name="published_at" value="{{ old('published_at', $post->published_at?->format('Y-m-d\TH:i')) }}"><small>Empty publishes now. A future date schedules the article.</small></label>
                <label class="ad-check" style="margin-top:12px"><input type="checkbox" name="featured" value="1" @checked(old('featured', $post->featured))><span>Feature at the top of the blog<small>The newest featured article leads the list.</small></span></label>
                <div class="ad-stack" style="margin-top:14px">
                    @if ($post->status === 'published')
                        <button class="ad-btn primary" type="submit" name="intent" value="save">Save changes</button>
                        <button class="ad-btn" type="submit" name="intent" value="unpublish" onclick="return confirm('Unpublish this article? It disappears from the blog until you publish it again.')">Unpublish</button>
                    @else
                        <button class="ad-btn primary" type="submit" name="intent" value="publish">Publish</button>
                        <button class="ad-btn" type="submit" name="intent" value="save">Save draft</button>
                    @endif
                    <button class="ad-btn" type="submit" formaction="{{ route('admin.blog.preview') }}" formtarget="_blank" formnovalidate>Preview ↗</button>
                </div>
            </section>

            <section class="ad-card">
                <h2>Details</h2>
                <label>Topic<input name="category" value="{{ old('category', $post->category) }}" maxlength="40" list="blog-topics"><small>Shoppers can filter the blog by topic.</small></label>
                <datalist id="blog-topics">@foreach (\App\Models\BlogPost::CATEGORIES as $cat)<option value="{{ $cat }}">@endforeach</datalist>
                <label style="margin-top:12px">Related feature
                    <select name="feature"><option value="">None</option>@foreach ($features as $slug => $name)<option value="{{ $slug }}" @selected(old('feature', $post->feature) === $slug)>{{ $name }}</option>@endforeach</select>
                    <small>Adds a link to the feature page at the end of the article.</small>
                </label>
            </section>

            <section class="ad-card">
                <h2>Search engines</h2>
                <label>Focus keyword<input name="focus_keyword" value="{{ old('focus_keyword', $post->focus_keyword) }}" maxlength="120" placeholder="how to test shopify checkout"><small>The phrase people search for. The SEO check below uses it.</small></label>
                <label style="margin-top:12px">SEO title<input name="seo_title" value="{{ old('seo_title', $post->seo_title) }}" maxlength="160"><small>Empty uses the title. Best 30–60 characters.</small></label>
                <label style="margin-top:12px">Meta description<textarea name="seo_description" rows="3" maxlength="300">{{ old('seo_description', $post->seo_description) }}</textarea><small>Empty uses the summary. Best 120–160 characters.</small></label>
                <label style="margin-top:12px">Social share image (optional)<input name="og_image" value="{{ old('og_image', $post->og_image) }}" maxlength="500" placeholder="https://…/image.png"><small>Shown when the article is shared (1200 × 630). Empty uses the website's image.</small></label>
                <label style="margin-top:12px">Canonical address (optional)<input name="canonical_url" value="{{ old('canonical_url', $post->canonical_url) }}" maxlength="300" placeholder="{{ $post->exists ? $post->url() : 'https://…' }}"><small>Only when this article was first published elsewhere. Empty uses its own address.</small></label>
                <label class="ad-check" style="margin-top:12px"><input type="checkbox" name="noindex" value="1" @checked(old('noindex', $post->noindex))><span>Hide from search engines (noindex)<small>The article stays on the blog but isn't in Google or the sitemap.</small></span></label>
            </section>

            @if ($post->exists)
                @php($checks = $post->seoChecks())
                @php($applies = array_filter($checks, fn ($c) => $c[1] !== null))
                @php($passed = count(array_filter($applies, fn ($c) => $c[1])))
                <section class="ad-card">
                    <h2>SEO check <span class="ad-badge {{ $passed === count($applies) ? 'ok' : ($passed >= count($applies) * 0.7 ? 'warn' : 'bad') }}">{{ $passed }} of {{ count($applies) }}</span></h2>
                    <p class="ad-muted" style="margin-top:0">From the saved article. Common search guidelines, not a promise of ranking.</p>
                    <ul style="list-style:none;padding:0;margin:0;display:grid;gap:8px">
                        @foreach ($checks as [$label, $ok, $tip])
                            <li style="display:flex;gap:8px;align-items:flex-start;font-size:13.5px">
                                <span aria-hidden="true" style="flex:none;width:18px;text-align:center;font-weight:700;color:{{ $ok === null ? '#8a8aa0' : ($ok ? '#0c7a43' : '#b4232c') }}">{{ $ok === null ? '–' : ($ok ? '✓' : '✗') }}</span>
                                <span><b>{{ $label }}</b>@if ($ok !== true)<br><span class="ad-muted">{{ $tip }}</span>@endif</span>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif
        </aside>
    </div>
</form>

@if ($post->exists)
    <form method="POST" action="{{ route('admin.blog.delete', $post->id) }}" style="margin-top:16px" onsubmit="return confirm('Delete this article for good? This can\'t be undone.')">
        @csrf
        <button class="ad-btn danger" type="submit">Delete article</button>
    </form>
@endif
@endsection
