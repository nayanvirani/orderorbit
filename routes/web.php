<?php

use App\Experiences\Registry;
use App\Http\Controllers\App\ActivityController;
use App\Http\Controllers\App\BillingController;
use App\Http\Controllers\App\BrandingController;
use App\Http\Controllers\App\Api\DashboardApiController;
use App\Http\Controllers\App\BundleController;
use App\Http\Controllers\App\ExperienceController;
use App\Http\Controllers\App\FeatureController;
use App\Http\Controllers\App\GiftController;
use App\Http\Controllers\App\OnboardingController;
use App\Http\Controllers\App\StoreSettingsController;
use App\Http\Controllers\App\TemplateLibraryController;
use App\Http\Controllers\App\UsersController;
use App\Http\Controllers\SiteController;
use App\Http\Controllers\WebhookController;
use Illuminate\Support\Facades\Route;

// Shopper-facing endpoints (called on every storefront page) and Shopify's webhooks carry no
// session: no cookies in the response, no session row written. Keeps them small and cheap.
$stateless = [
    \Illuminate\Cookie\Middleware\EncryptCookies::class,
    \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
    \Illuminate\Session\Middleware\StartSession::class,
    \Illuminate\View\Middleware\ShareErrorsFromSession::class,
    \Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class,
];

Route::withoutMiddleware($stateless)->group(function () {
// Storefront analytics from the Growvia web pixel.
Route::post('/api/pixel', [\App\Http\Controllers\PixelController::class, 'collect'])->middleware('throttle:240,1')->name('pixel.collect');
Route::options('/api/pixel', fn () => response('', 204)->header('Access-Control-Allow-Origin', '*')->header('Access-Control-Allow-Methods', 'POST')->header('Access-Control-Allow-Headers', 'Content-Type'));
// Post-purchase funnel, called by the orderorbit-post-purchase extension (token signed by Shopify).
Route::middleware('throttle:300,1')->group(function () {
    Route::post('/api/post-purchase/offer', [\App\Http\Controllers\PostPurchaseController::class, 'offer'])->name('post-purchase.offer');
    Route::post('/api/post-purchase/sign', [\App\Http\Controllers\PostPurchaseController::class, 'sign'])->name('post-purchase.sign');
    Route::post('/api/post-purchase/decline', [\App\Http\Controllers\PostPurchaseController::class, 'decline'])->name('post-purchase.decline');
    Route::options('/api/post-purchase/{any}', fn () => response('', 204)->header('Access-Control-Allow-Origin', '*')->header('Access-Control-Allow-Methods', 'POST')->header('Access-Control-Allow-Headers', 'Content-Type'))->where('any', 'offer|sign|decline');
});
// Order files: the customer account block asks for the signed-in customer's files (Shopify session token).
Route::post('/api/order-files', [\App\Http\Controllers\OrderFilesPublicController::class, 'account'])->middleware('throttle:120,1')->name('order-files.account');
Route::get('/api/order-progress/{shop}.png', [\App\Http\Controllers\OrderFilesPublicController::class, 'progressImage'])->where('shop', '[a-z0-9-]+')->middleware('throttle:300,1')->name('order-progress.image');
Route::options('/api/order-files', [\App\Http\Controllers\OrderFilesPublicController::class, 'preflight']);
Route::post('/api/order-progress/status', [\App\Http\Controllers\OrderFilesPublicController::class, 'progressStatus'])->middleware('throttle:120,1')->name('order-progress.status');
Route::options('/api/order-progress/status', [\App\Http\Controllers\OrderFilesPublicController::class, 'preflight']);
Route::get('/api/sales-pop', [\App\Http\Controllers\SalesPopController::class, 'feed'])->middleware('throttle:600,1')->name('sales-pop.feed');
// Product documents (G42): private download links from emails and the certificate check its QR code opens.
Route::get('/documents/{token}', [\App\Http\Controllers\DocumentController::class, 'download'])->where('token', '[A-Za-z0-9]{48}')->middleware('throttle:60,1')->name('documents.download');
Route::get('/emails/weekly-off/{user}', [\App\Http\Controllers\LifecycleController::class, 'weeklyOff'])->whereNumber('user')->middleware('throttle:30,1')->name('weekly.off');
Route::get('/emails/off/{store}', [\App\Http\Controllers\LifecycleController::class, 'unsubscribe'])->whereNumber('store')->middleware('throttle:30,1')->name('lifecycle.unsubscribe');
// Usage insights (G27): the optional question in the goodbye email (signed link, no session).
Route::get('/goodbye/{store}', [\App\Http\Controllers\GoodbyeController::class, 'show'])->whereNumber('store')->middleware('throttle:30,1')->name('goodbye');
Route::post('/goodbye/{store}', [\App\Http\Controllers\GoodbyeController::class, 'store'])->whereNumber('store')->middleware('throttle:10,1')->name('goodbye.store');
Route::get('/verify/{code}', [\App\Http\Controllers\DocumentController::class, 'verify'])->where('code', '[a-z0-9]{1,24}')->middleware('throttle:60,1')->name('documents.verify');
});

// Order files: 5-minute download links, and "Find your documents" for guests (order email, order number, then a code).
Route::get('/order-files/{file}', [\App\Http\Controllers\OrderFilesPublicController::class, 'download'])->whereNumber('file')->middleware('throttle:60,1')->name('order-files.download');
Route::prefix('order-documents/{shop}')->name('order-documents.')->where(['shop' => '[a-z0-9-]+'])->controller(\App\Http\Controllers\OrderFilesPublicController::class)->group(function () {
    Route::get('/', 'form')->middleware('throttle:60,1')->name('form');
    Route::post('/', 'lookup')->middleware('throttle:10,1')->name('lookup');
    Route::get('/code', 'code')->middleware('throttle:60,1')->name('code');
    Route::post('/code', 'verify')->middleware('throttle:10,1')->name('verify');
    Route::post('/code/resend', 'resend')->middleware('throttle:5,1')->name('resend');
    Route::get('/documents', 'show')->middleware('throttle:60,1')->name('show');
    Route::post('/done', 'done')->middleware('throttle:30,1')->name('done');
});

// Owner access to the public website while it's "coming soon".
Route::post('/site-access', [SiteController::class, 'unlock'])->middleware('throttle:5,1')->name('site.unlock');
Route::get('/site-access/lock', [SiteController::class, 'lock'])->name('site.lock');

// Crawler rules (generated: search engines follow config site.search_engines).
Route::get('/robots.txt', [SiteController::class, 'robots'])->name('site.robots');

// Public website (Part A)
// Website analytics beacon: time on page and clicks on tracked buttons (no cookies needed).
Route::post('/t', function (\Illuminate\Http\Request $request) {
    $data = $request->validate(['h' => ['required', 'string', 'regex:/^[A-Za-z0-9]{20}$/'], 'd' => ['nullable', 'integer', 'min:0'], 's' => ['nullable', 'integer', 'min:0', 'max:100'],
        'e' => ['nullable', 'string', 'max:60'], 'l' => ['nullable', 'string', 'max:200'], 'sc' => ['nullable', 'string', 'max:16'], 'tz' => ['nullable', 'string', 'max:60'], 'ti' => ['nullable', 'string', 'max:300']]);
    if (! \App\Support\Crawlers::identify((string) $request->userAgent())) {
        \App\Services\Website\SiteAnalytics::beacon($data['h'], $data);
    }

    return response()->noContent();
})->middleware('throttle:240,1')->name('site.beacon');

Route::controller(SiteController::class)->name('site.')->middleware([\App\Http\Middleware\CompanyDomain::class, \App\Http\Middleware\BlockCrawlers::class, \App\Http\Middleware\SitePreviewGate::class, \App\Http\Middleware\TrackSiteVisit::class])->group(function () {
    Route::get('/', 'home')->name('home');
    Route::get('/how-it-works', 'how')->name('how');
    Route::get('/features', 'features')->name('features');
    Route::get('/features/{slug}', 'feature')->name('feature');
    Route::get('/solutions', 'solutions')->name('solutions');
    Route::get('/solutions/{slug}', 'solution')->name('solution');
    Route::get('/templates', 'templates')->name('templates');
    Route::get('/templates/previews.json', 'templatePreviews')->name('templates.previews');
    Route::get('/pricing', 'pricing')->name('pricing');
    Route::get('/resources', 'resources')->name('resources');
    Route::get('/blog', 'blog')->name('blog');
    Route::get('/blog/{slug}', 'blogPost')->where('slug', '[a-z0-9-]+')->name('blog.post');
    Route::get('/help', 'help')->name('help');
    Route::get('/docs', 'docsIndex')->name('docs.index');
    Route::get('/docs/{slug}', 'docs')->whereIn('slug', \App\Http\Controllers\SiteController::DOCS)->name('docs');
    Route::get('/contact', 'contact')->name('contact');
    Route::post('/contact', 'submitContact')->middleware('throttle:5,1')->name('contact.submit');
    Route::get('/about', 'about')->name('about');
    Route::get('/security', 'security')->name('security');
    Route::get('/privacy', 'privacy')->name('privacy');
    Route::get('/terms', 'terms')->name('terms');
    Route::get('/dpa', 'dpa')->name('dpa');
    Route::get('/legal', 'legalIndex')->name('legal.index');
    Route::get('/legal/{slug}', 'legal')->where('slug', '[a-z0-9-]+')->name('legal');
    Route::get('/sitemap.xml', 'sitemap')->name('sitemap');
});

// Merchant embedded app (Part B)
Route::prefix('app')->middleware(['shopify.auth', 'spa', \App\Http\Middleware\StaffModules::class])->name('app.')->group(function () {
    // Updated Terms/policies: the merchant confirms they've reviewed them (recorded per store).
    Route::post('/legal/acknowledge', function (\Illuminate\Http\Request $request) {
        $store = $request->attributes->get('store');
        $user = $request->attributes->get('storeUser');
        $slugs = array_column(\App\Support\Legal::noticeFor($store)['pages'] ?? [], 'slug');
        if ($slugs) {
            \App\Support\Legal::acknowledge($store, 'in_app', trim(($user?->first_name ?? '').' '.($user?->last_name ?? '')).($user?->email ? " <{$user->email}>" : ''), $slugs);
            \App\Models\AuditLog::record('store.legal_acknowledged', $store, ['pages' => $slugs, 'by' => $user?->email]);
        }

        return back();
    })->name('legal.acknowledge');

    // Announcements from the Growvia team (G41): close one, count a button click.
    Route::post('/announcements/{announcement}/dismiss', function (\Illuminate\Http\Request $request, int $announcement) {
        $user = $request->attributes->get('storeUser');
        $a = \App\Models\Announcement::whereKey($announcement)->where('dismissible', true)->first();
        if ($a && $user) {
            \App\Models\AnnouncementView::updateOrCreate(['announcement_id' => $a->id, 'store_user_id' => $user->id], ['store_id' => $request->attributes->get('store')->id, 'seen_at' => now(), 'dismissed_at' => now()]);
        }

        return back();
    })->whereNumber('announcement')->name('announcements.dismiss');
    Route::post('/api/announcements/{announcement}/click', function (int $announcement) {
        \App\Models\Announcement::whereKey($announcement)->increment('clicks');

        return response()->json(['ok' => true]);
    })->whereNumber('announcement')->name('announcements.click');

    // Live chat with the Growvia team (G43): the chat button on every page.
    Route::prefix('api/chat')->name('chat.')->controller(\App\Http\Controllers\App\ChatController::class)->group(function () {
        Route::get('/', 'show')->middleware('throttle:120,1')->name('show');
        Route::post('/', 'send')->middleware('throttle:30,1')->name('send');
        Route::post('/{chat}/typing', 'typing')->whereNumber('chat')->middleware('throttle:60,1')->name('typing');
        Route::post('/{chat}/rate', 'rate')->whereNumber('chat')->name('rate');
        Route::post('/{chat}/close', 'close')->whereNumber('chat')->name('close');
    });

    // Billing stays reachable without a plan: it's where plans are chosen.
    Route::get('/settings/billing', [BillingController::class, 'index'])->name('settings.billing');

    Route::middleware('store.plan')->group(function () {
        // Home is the React admin (resources/app); its cards load from the JSON API below.
        Route::get('/', fn (\App\Models\Store $store) => page('home', ['overview' => \App\Http\Controllers\App\Api\DashboardApiController::overviewData($store)]))->middleware('store.can:view_dashboard')->name('dashboard');
        // Insights › Store questions (G18), behind the store_questions flag.
        Route::get('/insights/questions', [\App\Http\Controllers\App\StoreQuestionController::class, 'index'])->middleware('store.can:view_dashboard')->name('insights.questions');
        Route::post('/api/ai/copy', [\App\Http\Controllers\App\OfferIdeasController::class, 'copy'])->middleware(['store.can:manage_experiences', 'throttle:10,1'])->name('api.ai.copy');
        Route::post('/api/questions/ask', [\App\Http\Controllers\App\StoreQuestionController::class, 'ask'])->middleware(['store.can:view_dashboard', 'throttle:60,1'])->name('api.questions.ask');
        Route::post('/api/questions/favourite', [\App\Http\Controllers\App\StoreQuestionController::class, 'favourite'])->middleware('store.can:view_dashboard')->name('api.questions.favourite');
        Route::prefix('api/dashboard')->name('api.dashboard.')->middleware('store.can:view_dashboard')->controller(DashboardApiController::class)->group(function () {
            Route::get('/overview', 'overview')->name('overview');
            Route::get('/kpis', 'kpis')->name('kpis');
            Route::get('/top', 'top')->name('top');
            Route::get('/activity', 'activity')->name('activity');
            Route::post('/review', 'review')->name('review');
        });
        Route::get('/onboarding', [OnboardingController::class, 'show'])->name('onboarding');
        Route::post('/onboarding', [OnboardingController::class, 'update'])->middleware('store.can:manage_settings')->name('onboarding.update');

        // Bundles module (MoonBundle-style): list, type, model, editor
        Route::prefix('cro/bundles')->name('bundles.')->group(function () {
            Route::get('/', [BundleController::class, 'index'])->name('index');
            Route::middleware('store.can:manage_experiences')->group(function () {
                Route::get('/new', [BundleController::class, 'types'])->name('types');
                Route::get('/new/{type}', [BundleController::class, 'models'])->name('models');
                Route::post('/', [BundleController::class, 'store'])->name('store');
                Route::get('/{bundle}', [BundleController::class, 'edit'])->whereNumber('bundle')->name('edit');
                Route::post('/{bundle}', [BundleController::class, 'update'])->whereNumber('bundle')->name('update');
                Route::post('/{bundle}/toggle', [BundleController::class, 'toggle'])->whereNumber('bundle')->name('toggle');
            });
        });

        // Progressive gifts module: list, template, editor
        Route::prefix('cro/progressive-gifts')->name('gifts.')->group(function () {
            Route::get('/', [GiftController::class, 'index'])->name('index');
            Route::middleware('store.can:manage_experiences')->group(function () {
                Route::get('/new', [GiftController::class, 'models'])->name('models');
                Route::post('/', [GiftController::class, 'store'])->name('store');
                Route::get('/{gift}', [GiftController::class, 'edit'])->whereNumber('gift')->name('edit');
                Route::post('/{gift}', [GiftController::class, 'update'])->whereNumber('gift')->name('update');
                Route::post('/{gift}/toggle', [GiftController::class, 'toggle'])->whereNumber('gift')->name('toggle');
            });
        });

        // Feature pages (app navigation): Cart upsells, Countdown timer, Sticky add to cart, Trust badges
        Route::get('/cro/features/{feature}', [FeatureController::class, 'show'])->whereIn('feature', array_keys(Registry::features()))->name('features.show');

        // CRO experiences (section 15, D2)
        Route::prefix('cro')->name('cro.')->group(function () {
            Route::get('/', [ExperienceController::class, 'overview'])->middleware('store.can:view_dashboard')->name('overview');
            // New menu: Offers › Create an offer (a picker by shopper step).
            Route::get('/create', \App\Http\Controllers\App\OfferCatalogController::class)->middleware('store.can:manage_experiences')->name('create');
            // AI offer ideas (G20).
            Route::get('/ideas', [\App\Http\Controllers\App\OfferIdeasController::class, 'show'])->middleware('store.can:view_dashboard')->name('ideas');
            // Widget translations (G22).
            Route::get('/translations', [\App\Http\Controllers\App\TranslationController::class, 'show'])->middleware('store.can:view_dashboard')->name('translations');
            Route::post('/translations', [\App\Http\Controllers\App\TranslationController::class, 'save'])->middleware('store.can:manage_experiences')->name('translations.save');

            Route::prefix('experiences')->name('experiences.')->group(function () {
                Route::get('/', [ExperienceController::class, 'index'])->name('index');
                Route::get('/export', [ExperienceController::class, 'export'])->name('export');
                Route::middleware('store.can:manage_experiences')->group(function () {
                    Route::get('/new', [ExperienceController::class, 'create'])->name('create');
                    Route::post('/', [ExperienceController::class, 'store'])->name('store');
                    Route::post('/bulk', [ExperienceController::class, 'bulk'])->name('bulk');
                    Route::get('/{experience}/edit', [ExperienceController::class, 'edit'])->whereNumber('experience')->name('edit');
                    Route::post('/{experience}', [ExperienceController::class, 'update'])->whereNumber('experience')->name('update');
                    Route::post('/{experience}/publish', [ExperienceController::class, 'publish'])->whereNumber('experience')->name('publish');
                    Route::post('/{experience}/duplicate', [ExperienceController::class, 'duplicate'])->whereNumber('experience')->name('duplicate');
                    Route::post('/{experience}/placement', [ExperienceController::class, 'checkPlacement'])->whereNumber('experience')->name('placement');
                    Route::post('/{experience}/import-orders', [ExperienceController::class, 'importOrders'])->whereNumber('experience')->name('import-orders');
                    Route::post('/{experience}/versions/{version}/restore', [ExperienceController::class, 'restoreVersion'])->whereNumber(['experience', 'version'])->name('versions.restore');
                    Route::post('/{experience}/{action}', [ExperienceController::class, 'lifecycle'])->whereNumber('experience')->whereIn('action', ['pause', 'resume', 'archive', 'unarchive', 'discard'])->name('lifecycle');
                });
                Route::get('/{experience}', [ExperienceController::class, 'show'])->whereNumber('experience')->name('show');
            });

            Route::get('/templates', [TemplateLibraryController::class, 'index'])->name('templates');
        });

        // Images for blocks, saved to the store's Shopify Files.
        Route::post('/uploads/image', [\App\Http\Controllers\App\UploadController::class, 'image'])->middleware('store.can:manage_experiences')->name('uploads.image');

        // Support tickets (section 34)
        Route::prefix('support')->name('support.')->controller(\App\Http\Controllers\App\SupportController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->middleware('throttle:10,60')->name('store');
            Route::get('/{ticket}', 'show')->whereNumber('ticket')->name('show');
            Route::post('/{ticket}/reply', 'reply')->whereNumber('ticket')->middleware('throttle:30,60')->name('reply');
            Route::post('/{ticket}/close', 'close')->whereNumber('ticket')->name('close');
            Route::get('/attachments/{attachment}', 'attachment')->whereNumber('attachment')->name('attachment');
        });

        // Audiences & Personalization (Phase 10)
        Route::prefix('audiences')->name('audiences.')->controller(\App\Http\Controllers\App\AudienceController::class)->group(function () {
            Route::get('/', fn () => redirect()->to(app_route('app.audiences.segments')))->name('index');
            Route::get('/segments', 'segments')->middleware('store.can:view_dashboard')->name('segments');
            Route::get('/rules', 'rules')->middleware('store.can:view_dashboard')->name('rules');
            Route::middleware('store.can:manage_experiences')->group(function () {
                Route::post('/segments', 'createSegment')->name('segments.store');
                Route::get('/segments/{segment}', 'editSegment')->whereNumber('segment')->name('segments.edit');
                Route::post('/segments/{segment}', 'updateSegment')->whereNumber('segment')->name('segments.update');
                Route::post('/segments/{segment}/duplicate', 'duplicateSegment')->whereNumber('segment')->name('segments.duplicate');
                Route::post('/segments/{segment}/archive', 'archiveSegment')->whereNumber('segment')->name('segments.archive');
                Route::post('/segments/{segment}/count', 'countSegment')->whereNumber('segment')->name('segments.count');
                Route::get('/rules/new', 'createRule')->name('rules.create');
                Route::post('/rules', 'saveRule')->name('rules.store');
                Route::get('/rules/{rule}', 'editRule')->whereNumber('rule')->name('rules.edit');
                Route::post('/rules/{rule}', 'saveRule')->whereNumber('rule')->name('rules.update');
                Route::post('/rules/{rule}/{action}', 'ruleAction')->whereNumber('rule')->whereIn('action', ['toggle', 'up', 'down', 'delete'])->name('rules.action');
            });
        });

        // A/B testing (Phase 9)
        Route::prefix('experiments')->name('experiments.')->controller(\App\Http\Controllers\App\ExperimentController::class)->group(function () {
            Route::get('/', 'index')->middleware('store.can:view_dashboard')->name('index');
            Route::get('/{experiment}', 'show')->whereNumber('experiment')->middleware('store.can:view_dashboard')->name('show');
            Route::get('/{experiment}/export', 'export')->whereNumber('experiment')->middleware('store.can:view_dashboard')->name('export');
            Route::middleware('store.can:manage_experiences')->group(function () {
                Route::post('/', 'store')->name('store');
                Route::get('/{experiment}/edit', 'edit')->whereNumber('experiment')->name('edit');
                Route::post('/{experiment}', 'update')->whereNumber('experiment')->name('update');
                Route::get('/{experiment}/versions/{key}', 'version')->whereNumber('experiment')->whereIn('key', ['B', 'C'])->name('version');
                Route::post('/{experiment}/versions/{key}', 'saveVersion')->whereNumber('experiment')->whereIn('key', ['B', 'C'])->name('version.save');
                Route::post('/{experiment}/duplicate', 'duplicate')->whereNumber('experiment')->name('duplicate');
                Route::post('/{experiment}/delete', 'destroy')->whereNumber('experiment')->name('destroy');
                Route::post('/{experiment}/{action}', 'action')->whereNumber('experiment')->whereIn('action', ['pause', 'resume', 'stop', 'apply'])->name('action');
            });
        });

        // Automation (Phase 7)
        Route::prefix('automation')->name('automation.')->controller(\App\Http\Controllers\App\AutomationController::class)->group(function () {
            Route::get('/', 'index')->middleware('store.can:view_dashboard')->name('index');
            Route::get('/templates', 'templates')->middleware('store.can:view_dashboard')->name('templates');
            Route::get('/runs', 'runs')->middleware('store.can:view_dashboard')->name('runs');
            Route::get('/runs/{run}', 'run')->whereNumber('run')->middleware('store.can:view_dashboard')->name('runs.show');
            Route::get('/inbox', 'inbox')->middleware('store.can:view_dashboard')->name('inbox');
            Route::get('/emails', 'emails')->middleware('store.can:view_dashboard')->name('emails');
            Route::middleware('store.can:manage_experiences')->group(function () {
                Route::post('/workflows', 'store')->name('store');
                Route::get('/workflows/{workflow}', 'edit')->whereNumber('workflow')->name('edit');
                Route::post('/workflows/{workflow}', 'update')->whereNumber('workflow')->name('update');
                Route::post('/workflows/{workflow}/toggle', 'toggle')->whereNumber('workflow')->name('toggle');
                Route::post('/workflows/{workflow}/delete', 'destroy')->whereNumber('workflow')->name('destroy');
                Route::post('/workflows/{workflow}/versions/{version}/restore', 'restore')->whereNumber(['workflow', 'version'])->name('restore');
                Route::post('/inbox/{item}/done', 'done')->whereNumber('item')->name('inbox.done');
                Route::post('/runs/{run}/retry', 'retry')->whereNumber('run')->name('runs.retry');
            });
        });
        // Protect (phase 4), behind the protect flag.
        Route::prefix('protect')->name('protect.')->middleware('store.can:view_dashboard')->controller(\App\Http\Controllers\App\ProtectController::class)->group(function () {
            Route::get('/', fn (\App\Models\Store $store) => redirect()->to(app_route(\App\Support\Features::enabled('protect_center', $store) ? 'app.protect.actions' : 'app.protect.alerts')))->name('index');
            Route::get('/actions', 'actions')->name('actions');
            Route::get('/health', 'health')->name('health');
            Route::get('/urls', 'urls')->name('urls');
            Route::get('/alerts', 'alerts')->name('alerts');
            Route::get('/inventory', 'inventory')->name('inventory');
            Route::get('/inventory/reorder', 'reorderList')->name('inventory.reorder');
            Route::get('/products', 'products')->name('products');
            Route::middleware('store.can:manage_settings')->group(function () {
                Route::post('/alerts/{alert}', 'alertAction')->whereNumber('alert')->name('alerts.action');
                Route::post('/settings', 'saveSettings')->name('settings');
                Route::post('/refresh', 'refresh')->name('refresh');
                Route::post('/urls', 'urlAdd')->name('urls.add');
                Route::post('/urls/check', 'urlCheck')->name('urls.check');
                Route::post('/urls/{url}/remove', 'urlRemove')->whereNumber('url')->name('urls.remove');
            });
        });
        // Insights › Sales (G14), behind the sales_insights flag.
        Route::get('/insights/sales', [\App\Http\Controllers\App\InsightsController::class, 'sales'])->middleware('store.can:view_dashboard')->name('insights.sales');
        // Insights › Morning Brief (G17), behind the morning_brief flag.
        Route::get('/insights/brief', [\App\Http\Controllers\App\InsightsController::class, 'brief'])->middleware('store.can:view_dashboard')->name('insights.brief');
        // Insights › Customers (G19), behind the customer_value flag.
        Route::get('/insights/customers', [\App\Http\Controllers\App\InsightsController::class, 'customers'])->middleware('store.can:view_dashboard')->name('insights.customers');
        // Insights › Monthly report (G15), behind the monthly_report flag.
        Route::get('/insights/report', [\App\Http\Controllers\App\InsightsController::class, 'report'])->middleware('store.can:view_dashboard')->name('insights.report');
        Route::get('/insights/report/pdf', [\App\Http\Controllers\App\InsightsController::class, 'reportPdf'])->middleware('store.can:view_dashboard')->name('insights.report.pdf');
        Route::post('/insights/report/email', [\App\Http\Controllers\App\InsightsController::class, 'reportEmail'])->middleware(['store.can:view_dashboard', 'throttle:5,1'])->name('insights.report.email');
        // Profit (phase 3), behind the profit flag.
        Route::prefix('profit')->name('profit.')->middleware('store.can:view_dashboard')->controller(\App\Http\Controllers\App\ProfitController::class)->group(function () {
            Route::get('/', 'dashboard')->name('dashboard');
            Route::get('/costs', 'costs')->name('costs');
            Route::get('/costs/template', 'costTemplate')->name('costs.template');
            Route::get('/ads', 'ads')->name('ads');
            Route::get('/breakdowns', 'breakdowns')->name('breakdowns');
            Route::get('/breakdowns/export', 'exportBreakdown')->name('breakdowns.export');
            Route::get('/roas', 'roas')->name('roas');
            // Profit goals and pacing (G6), behind the profit_goals flag.
            Route::get('/goals', [\App\Http\Controllers\App\ProfitGoalController::class, 'show'])->name('goals');
            Route::post('/goals', [\App\Http\Controllers\App\ProfitGoalController::class, 'save'])->middleware('store.can:manage_settings')->name('goals.save');
            Route::middleware('store.can:manage_settings')->group(function () {
                Route::post('/access', 'accessGranted')->name('access');
                Route::post('/costs', 'saveCosts')->name('costs.save');
                Route::post('/costs/rules', 'saveRules')->name('costs.rules');
                Route::post('/costs/import', 'importCosts')->name('costs.import');
                Route::post('/ads', 'saveAd')->name('ads.store');
                Route::post('/ads/import', 'importAds')->name('ads.import');
                Route::post('/ads/{ad}', 'saveAd')->whereNumber('ad')->name('ads.update');
                Route::post('/ads/{ad}/delete', 'deleteAd')->whereNumber('ad')->name('ads.delete');
            });
        });
        // Automation › Order progress and Order files.
        Route::prefix('automation')->name('automation.')->controller(\App\Http\Controllers\App\OrderPageController::class)->group(function () {
            Route::get('/order-progress', 'progress')->middleware('store.can:view_dashboard')->name('progress');
            Route::post('/order-progress', 'saveProgress')->middleware('store.can:manage_settings')->name('progress.save');
            Route::middleware('store.can:manage_order_files')->group(function () {
                Route::get('/order-files', 'files')->name('files');
                Route::get('/order-files/order', 'order')->name('files.order');
                Route::post('/order-files/types', 'saveTypes')->name('files.types');
                Route::post('/order-files/settings', 'saveFilesSettings')->name('files.settings');
                Route::post('/order-files/orders/{order}/files', 'upload')->whereNumber('order')->name('files.upload');
                Route::post('/order-files/orders/{order}/files/{file}/delete', 'remove')->whereNumber('order')->whereNumber('file')->name('files.remove');
                Route::post('/order-files/orders/{order}/notify', 'notify')->whereNumber('order')->name('files.notify');
            });
        });
        // Automation › Product documents (G42).
        Route::prefix('automation/documents')->name('automation.documents')->controller(\App\Http\Controllers\App\ProductDocumentController::class)->group(function () {
            Route::get('/', 'index')->middleware('store.can:view_dashboard');
            Route::middleware('store.can:manage_experiences')->group(function () {
                Route::post('/', 'store')->name('.store');
                Route::get('/{document}/preview', 'preview')->whereNumber('document')->name('.preview');
                Route::post('/{document}', 'update')->whereNumber('document')->name('.update');
                Route::post('/{document}/delete', 'destroy')->whereNumber('document')->name('.destroy');
                Route::post('/{document}/test', 'test')->whereNumber('document')->name('.test');
            });
        });

        Route::get('/analytics', [\App\Http\Controllers\App\AnalyticsController::class, 'index'])->middleware('store.can:view_dashboard')->name('analytics');
        Route::post('/analytics/connect', [\App\Http\Controllers\App\AnalyticsController::class, 'connect'])->middleware('store.can:manage_settings')->name('analytics.connect');
        // Insights reports (flag insights_reports): advanced analytics like Google Analytics.
        Route::prefix('insights/analytics')->name('insights.')->middleware('store.can:view_dashboard')->controller(\App\Http\Controllers\App\InsightsReportsController::class)->group(function () {
            Route::get('/', 'overview')->name('overview');
            Route::get('/realtime', 'realtime')->name('realtime');
            Route::get('/checkout', 'checkout')->name('checkout');
            Route::get('/retention', 'retention')->name('retention');
            Route::get('/paths', 'paths')->name('paths');
            Route::get('/journeys', 'journeys')->name('journeys');
            Route::get('/journeys/{visitor}', 'journey')->where('visitor', '[A-Za-z0-9_\-]{1,64}')->name('journey');
            Route::get('/{report}', 'report')->where('report', '[a-z]+')->name('view');
        });
        // Phase 8: Event Explorer, Funnels, Revenue & Attribution, Customer Journey.
        Route::prefix('analytics')->name('analytics.')->middleware('store.can:view_dashboard')->controller(\App\Http\Controllers\App\AnalyticsReportsController::class)->group(function () {
            Route::get('/events', 'events')->name('events');
            Route::get('/funnels', 'funnels')->name('funnels');
            Route::get('/funnels/{funnel}', 'funnel')->whereNumber('funnel')->name('funnel');
            Route::get('/revenue', 'revenue')->name('revenue');
            Route::get('/journeys', 'journeys')->name('journeys');
            Route::get('/journeys/{visitor}', 'journey')->where('visitor', '[A-Za-z0-9_\-]{1,64}')->name('journey');
            Route::middleware('store.can:manage_experiences')->group(function () {
                Route::post('/funnels', 'storeFunnel')->name('funnels.store');
                Route::post('/funnels/{funnel}', 'updateFunnel')->whereNumber('funnel')->name('funnels.update');
                Route::post('/funnels/{funnel}/delete', 'destroyFunnel')->whereNumber('funnel')->name('funnels.destroy');
            });
        });

        // Older links
        Route::get('/templates', fn () => redirect()->to(app_route('app.cro.templates')))->name('templates');
        Route::get('/bundles', fn () => redirect()->to(app_route('app.bundles.index')));
        Route::get('/progressive-gifts', fn () => redirect()->to(app_route('app.gifts.index')));

        Route::prefix('settings')->name('settings.')->group(function () {
            Route::get('/', fn () => redirect()->to(app_route('app.settings.store')))->name('index');
            Route::get('/store', [StoreSettingsController::class, 'show'])->name('store');
            Route::post('/store/recheck', [StoreSettingsController::class, 'recheck'])->middleware('store.can:manage_settings')->name('store.recheck');
            Route::post('/store/reconnect', [StoreSettingsController::class, 'reconnect'])->middleware('store.can:manage_settings')->name('store.reconnect');
            Route::post('/store/emails', [StoreSettingsController::class, 'emails'])->middleware('store.can:manage_settings')->name('store.emails');

            Route::middleware('store.can:manage_users')->group(function () {
                Route::get('/users', [UsersController::class, 'index'])->name('users');
                Route::post('/users', [UsersController::class, 'invite'])->name('users.invite');
                Route::post('/users/{user}/role', [UsersController::class, 'updateRole'])->name('users.role');
                Route::post('/users/{user}/remove', [UsersController::class, 'remove'])->name('users.remove');
                Route::post('/users/{user}/restore', [UsersController::class, 'restore'])->name('users.restore');
                Route::post('/users/access', [UsersController::class, 'access'])->name('users.access');
            });

            Route::get('/branding', [BrandingController::class, 'show'])->name('branding');
            Route::post('/branding', [BrandingController::class, 'update'])->middleware('store.can:manage_settings')->name('branding.update');

            Route::get('/activity', [ActivityController::class, 'index'])->middleware('store.can:view_activity')->name('activity');
            Route::get('/integrations', [\App\Http\Controllers\App\IntegrationsController::class, 'integrations'])->name('integrations');
            // Connected apps (phase 6): GA4, Klaviyo, review apps.
            Route::middleware('store.can:manage_settings')->controller(\App\Http\Controllers\App\ConnectedAppsController::class)->group(function () {
                Route::post('/integrations/{app}/connect', 'connect')->where('app', '[a-z0-9]+')->middleware('throttle:10,1')->name('integrations.connect');
                Route::post('/integrations/{app}/test', 'test')->where('app', '[a-z0-9]+')->middleware('throttle:10,1')->name('integrations.test');
                Route::post('/integrations/{app}/settings', 'settings')->where('app', '[a-z0-9]+')->name('integrations.settings');
                Route::post('/integrations/{app}/disconnect', 'disconnect')->where('app', '[a-z0-9]+')->name('integrations.disconnect');
            });
            Route::get('/privacy', [\App\Http\Controllers\App\IntegrationsController::class, 'privacy'])->name('privacy');
            Route::middleware('store.can:manage_settings')->group(function () {
                Route::post('/privacy', [\App\Http\Controllers\App\IntegrationsController::class, 'updatePrivacy'])->name('privacy.update');
                Route::get('/privacy/export', [\App\Http\Controllers\App\IntegrationsController::class, 'export'])->name('privacy.export');
                Route::post('/privacy/delete-analytics', [\App\Http\Controllers\App\IntegrationsController::class, 'destroyAnalytics'])->name('privacy.delete');
            });
        });

        // Older links before the move to Settings.
        Route::get('/billing', fn () => redirect()->to(app_route('app.settings.billing')))->name('billing');
    });
});

// The storefront runtime, served from the theme extension so the builder preview
// renders with exactly the code shoppers get.
Route::withoutMiddleware($stateless)->get('/storefront/{file}', function (string $file) {
    $path = base_path('extensions/orderorbit-theme/assets/'.$file);
    abort_unless(is_file($path), 404);
    // App code is for the builder preview, not for crawlers (counted in Crawlers & SEO).
    if ($bot = \App\Support\Crawlers::identify((string) request()->userAgent())) {
        \App\Support\Crawlers::recordHit($bot[0], $bot[1], '/storefront/'.$file, true, (string) request()->userAgent());
        abort(403);
    }

    return response()->file($path, [
        'Content-Type' => str_ends_with($file, '.css') ? 'text/css' : 'application/javascript',
        'Cache-Control' => 'public, max-age=300',
        'X-Robots-Tag' => 'noindex, nofollow, noarchive',
    ]);
})->where('file', 'orderorbit\.(js|css)|oo-[a-z\-]+\.js')->name('storefront.asset');

// Shopify webhooks (app lifecycle, billing, GDPR compliance)
Route::withoutMiddleware($stateless)->post('/webhooks/shopify', WebhookController::class)
    ->middleware('shopify.webhook')
    ->name('webhooks.shopify');

// Internal Admin (section 33): the OrderOrbit team's console, separate from the merchant app.
Route::prefix('admin')->name('admin.')->group(function () {
    Route::get('/login', [\App\Http\Controllers\Admin\AuthController::class, 'show'])->name('login');
    Route::post('/login', [\App\Http\Controllers\Admin\AuthController::class, 'login'])->middleware('throttle:5,1');
    Route::post('/logout', [\App\Http\Controllers\Admin\AuthController::class, 'logout'])->name('logout');

    Route::middleware(\App\Http\Middleware\EnsureAdmin::class)->group(function () {
        Route::controller(\App\Http\Controllers\Admin\AdminController::class)->group(function () {
            Route::get('/', 'home')->middleware('admin.can:dashboard')->name('home');
            Route::middleware('admin.can:stores')->group(function () {
                Route::get('/stores', 'stores')->name('stores');
                Route::get('/stores/{store}', 'store')->whereNumber('store')->name('store');
            });
            Route::get('/failures', 'failures')->middleware('admin.can:failures')->name('failures');
            Route::get('/ops', [\App\Http\Controllers\Admin\OpsController::class, 'index'])->middleware('admin.can:failures')->name('ops');
            // Usage insights (G27).
            Route::get('/usage', [\App\Http\Controllers\Admin\UsageInsightsController::class, 'index'])->middleware('admin.can:analytics')->name('usage');
            Route::get('/website-analytics', [\App\Http\Controllers\Admin\WebsiteAnalyticsController::class, 'index'])->middleware('admin.can:analytics')->name('site-analytics');
            Route::get('/website-analytics/export', [\App\Http\Controllers\Admin\WebsiteAnalyticsController::class, 'export'])->middleware('admin.can:analytics')->name('site-analytics.export');
            Route::post('/website-analytics/settings', [\App\Http\Controllers\Admin\WebsiteAnalyticsController::class, 'saveSettings'])->middleware('admin.can:settings')->name('site-analytics.settings');
            Route::get('/website-analytics/visitors/{visitor}', [\App\Http\Controllers\Admin\WebsiteAnalyticsController::class, 'visitor'])->whereNumber('visitor')->middleware('admin.can:analytics')->name('site-analytics.visitor');
            Route::get('/usage/export', [\App\Http\Controllers\Admin\UsageInsightsController::class, 'export'])->middleware('admin.can:analytics')->name('usage.export');
            Route::post('/ops/{alert}/resolve', [\App\Http\Controllers\Admin\OpsController::class, 'resolve'])->whereNumber('alert')->middleware('admin.can:failures')->name('ops.resolve');
            Route::get('/analytics', 'analytics')->middleware('admin.can:analytics')->name('analytics');
            Route::middleware('admin.can:templates')->group(function () {
                Route::get('/templates', 'templates')->name('templates');
                Route::post('/templates/{template}/toggle', 'toggleTemplate')->whereNumber('template')->name('templates.toggle');
            });
            Route::middleware('admin.can:flags')->group(function () {
                Route::get('/flags', 'flags')->name('flags');
                Route::post('/flags', 'saveFlag')->name('flags.save');
                Route::post('/flags/{flag}/delete', 'deleteFlag')->whereNumber('flag')->name('flags.delete');
                Route::get('/announcements', [\App\Http\Controllers\Admin\AnnouncementController::class, 'index'])->name('announcements');
                Route::get('/announcements/new', [\App\Http\Controllers\Admin\AnnouncementController::class, 'form'])->name('announcements.new');
                Route::post('/announcements', [\App\Http\Controllers\Admin\AnnouncementController::class, 'save'])->name('announcements.store');
                Route::get('/announcements/{announcement}', [\App\Http\Controllers\Admin\AnnouncementController::class, 'form'])->whereNumber('announcement')->name('announcements.edit');
                Route::post('/announcements/{announcement}', [\App\Http\Controllers\Admin\AnnouncementController::class, 'save'])->whereNumber('announcement')->name('announcements.update');
                Route::get('/announcements/{announcement}/views', [\App\Http\Controllers\Admin\AnnouncementController::class, 'show'])->whereNumber('announcement')->name('announcements.show');
                Route::post('/announcements/{announcement}/delete', [\App\Http\Controllers\Admin\AnnouncementController::class, 'delete'])->whereNumber('announcement')->name('announcements.delete');
                Route::post('/flags/kill/{key}', 'killSwitch')->where('key', 'kill\.[a-z_]+')->name('flags.kill');
            });
            Route::middleware('admin.can:support')->group(function () {
                Route::get('/tickets', 'tickets')->name('tickets');
                Route::get('/tickets/{ticket}', 'ticket')->whereNumber('ticket')->name('ticket');
                Route::post('/tickets/{ticket}/reply', 'replyTicket')->whereNumber('ticket')->name('ticket.reply');
                Route::post('/tickets/{ticket}', 'updateTicket')->whereNumber('ticket')->name('ticket.update');
                // Custom plan requests (G34): apply access for the store and tell the owner.
                Route::post('/tickets/{ticket}/custom-plan', 'applyCustomPlan')->whereNumber('ticket')->middleware('admin.can:stores.manage')->name('ticket.custom-plan');
                Route::get('/attachments/{attachment}', 'attachment')->whereNumber('attachment')->name('attachment');
            });
            Route::middleware('admin.can:support')->prefix('chat')->name('chat')->controller(\App\Http\Controllers\Admin\ChatController::class)->group(function () {
                Route::get('/', 'index');
                Route::get('/feed', 'feed')->name('.feed');
                Route::post('/status', 'status')->name('.status');
                Route::post('/hours', 'hours')->name('.hours');
                Route::post('/{chat}/send', 'send')->whereNumber('chat')->name('.send');
                Route::post('/{chat}/typing', 'typing')->whereNumber('chat')->name('.typing');
                Route::post('/{chat}/assign', 'assign')->whereNumber('chat')->name('.assign');
                Route::post('/{chat}/ticket', 'makeTicket')->whereNumber('chat')->name('.ticket');
                Route::post('/{chat}/close', 'close')->whereNumber('chat')->name('.close');
            });
            Route::middleware('admin.can:support')->controller(\App\Http\Controllers\Admin\ContactController::class)->group(function () {
                Route::get('/contact', 'index')->name('contact');
                Route::get('/contact/{message}', 'show')->whereNumber('message')->name('contact.show');
                Route::post('/contact/{message}/reply', 'reply')->whereNumber('message')->name('contact.reply');
                Route::post('/contact/{message}/status', 'status')->whereNumber('message')->name('contact.status');
            });
            Route::middleware('admin.can:support')->controller(\App\Http\Controllers\Admin\SavedReplyController::class)->group(function () {
                Route::get('/replies', 'index')->name('replies');
                Route::post('/replies', 'save')->name('replies.store');
                Route::get('/replies/{reply}', 'edit')->whereNumber('reply')->name('replies.edit');
                Route::post('/replies/{reply}', 'save')->whereNumber('reply')->name('replies.update');
                Route::post('/replies/{reply}/delete', 'delete')->whereNumber('reply')->name('replies.delete');
            });
            Route::get('/audit', 'audit')->middleware('admin.can:audit')->name('audit');
        });

        // A store's plan, modules and limits, and support actions on it.
        Route::middleware('admin.can:stores.manage')->controller(\App\Http\Controllers\Admin\StoreAccessController::class)->group(function () {
            Route::post('/stores/{store}/access', 'save')->whereNumber('store')->name('store.access');
            Route::post('/stores/{store}/actions/{action}', 'action')->whereNumber('store')->whereIn('action', ['sync-billing', 'recheck-placement', 'apply-access', 'refresh-store'])->name('store.action');
        });

        Route::controller(\App\Http\Controllers\Admin\PlanController::class)->group(function () {
            Route::get('/plans', 'index')->middleware('admin.can:plans')->name('plans');
            Route::middleware('admin.can:plans.manage')->group(function () {
                Route::get('/plans/new', 'create')->name('plans.create');
                Route::post('/plans', 'store')->name('plans.store');
                Route::post('/plans/modules', 'matrix')->name('plans.matrix');
                Route::post('/plans/catalog', 'catalog')->name('plans.catalog');
                Route::post('/plans/pricing-page', 'pricingPage')->name('plans.pricing');
                Route::get('/plans/{plan}', 'edit')->whereNumber('plan')->name('plans.edit');
                Route::post('/plans/{plan}', 'update')->whereNumber('plan')->name('plans.update');
            });
        });

        Route::middleware('admin.can:settings')->controller(\App\Http\Controllers\Admin\SettingsController::class)->group(function () {
            Route::get('/settings', 'show')->name('settings');
            Route::post('/settings', 'update')->name('settings.update');
        });

        Route::middleware('admin.can:content')->controller(\App\Http\Controllers\Admin\ContentController::class)->group(function () {
            Route::get('/content', 'index')->name('content');
            Route::get('/content/{key}', 'edit')->where('key', '[a-z_]+\.[a-z0-9_-]+')->name('content.edit');
            Route::post('/content/{key}', 'update')->where('key', '[a-z_]+\.[a-z0-9_-]+')->name('content.update');
            Route::post('/content/{key}/reset', 'reset')->where('key', '[a-z_]+\.[a-z0-9_-]+')->name('content.reset');
        });

        Route::middleware('admin.can:finance')->controller(\App\Http\Controllers\Admin\FinanceController::class)->group(function () {
            Route::get('/finance', 'show')->name('finance');
            Route::post('/finance/entries', 'store')->name('finance.store');
            Route::post('/finance/entries/{entry}', 'update')->whereNumber('entry')->name('finance.update');
            Route::post('/finance/entries/{entry}/delete', 'destroy')->whereNumber('entry')->name('finance.destroy');
            Route::post('/finance/settings', 'settings')->name('finance.settings');
            Route::post('/finance/railway', 'railway')->name('finance.railway');
            Route::post('/finance/railway/refresh', 'railwayRefresh')->name('finance.railway.refresh');
        });

        // AI providers: the services AI features use, with failover; budgets and request caps.
        Route::middleware('admin.can:settings')->controller(\App\Http\Controllers\Admin\AiController::class)->group(function () {
            Route::get('/ai', 'index')->name('ai');
            Route::post('/ai/settings', 'saveSettings')->name('ai.settings');
            Route::get('/ai/providers/new', 'create')->name('ai.create');
            Route::post('/ai/providers', 'store')->middleware('throttle:10,1')->name('ai.store');
            Route::get('/ai/providers/{provider}', 'edit')->whereNumber('provider')->name('ai.edit');
            Route::post('/ai/providers/{provider}', 'update')->whereNumber('provider')->middleware('throttle:10,1')->name('ai.update');
            Route::post('/ai/providers/{provider}/test', 'test')->whereNumber('provider')->middleware('throttle:10,1')->name('ai.test');
            Route::post('/ai/providers/{provider}/{action}', 'action')->whereNumber('provider')->whereIn('action', ['toggle', 'resume', 'up', 'down', 'delete'])->name('ai.action');
        });

        // Store questions (G18): questions added for every store.
        Route::middleware('admin.can:settings')->controller(\App\Http\Controllers\Admin\StoreQuestionController::class)->group(function () {
            Route::get('/questions', 'index')->name('questions');
            Route::post('/questions', 'store')->name('questions.store');
            Route::post('/questions/{question}/toggle', 'toggle')->whereNumber('question')->name('questions.toggle');
        });

        // Database backups, by hand: make, download (logged) and delete.
        Route::middleware('admin.can:settings')->controller(\App\Http\Controllers\Admin\BackupController::class)->group(function () {
            Route::get('/backups', 'index')->name('backups');
            Route::post('/backups', 'create')->middleware('throttle:3,1')->name('backups.create');
            Route::get('/backups/{name}', 'download')->where('name', 'growvia-[0-9-]+\.sql\.gz')->name('backups.download');
            Route::post('/backups/{name}/delete', 'destroy')->where('name', 'growvia-[0-9-]+\.sql\.gz')->name('backups.delete');
        });

        Route::middleware('admin.can:settings')->controller(\App\Http\Controllers\Admin\CrawlersController::class)->group(function () {
            Route::get('/crawlers', 'show')->name('crawlers');
            Route::post('/crawlers', 'update')->name('crawlers.update');
            Route::post('/crawlers/reset', 'reset')->name('crawlers.reset');
            Route::post('/crawlers/bot', 'bot')->name('crawlers.bot');
        });

        Route::middleware('admin.can:settings')->controller(\App\Http\Controllers\Admin\WebsiteController::class)->group(function () {
            Route::get('/website', 'show')->name('website');
            Route::post('/website', 'update')->name('website.update');
            Route::post('/website/reset', 'reset')->name('website.reset');
            Route::post('/website/season', 'season')->name('website.season');
        });

        Route::middleware('admin.can:email')->controller(\App\Http\Controllers\Admin\EmailController::class)->group(function () {
            Route::get('/email', 'index')->name('email');
            Route::post('/email/settings', 'saveSettings')->name('email.settings');
            Route::get('/email/log', 'log')->name('email.log');
            Route::get('/email/providers/new', 'create')->name('email.create');
            Route::post('/email/providers', 'store')->name('email.store');
            Route::get('/email/providers/{provider}', 'edit')->whereNumber('provider')->name('email.edit');
            Route::post('/email/providers/{provider}', 'update')->whereNumber('provider')->name('email.update');
            Route::post('/email/providers/{provider}/test', 'test')->whereNumber('provider')->middleware('throttle:10,1')->name('email.test');
            Route::post('/email/providers/{provider}/{action}', 'action')->whereNumber('provider')->whereIn('action', ['resume', 'toggle', 'up', 'down', 'delete'])->name('email.action');
        });

        Route::middleware('admin.can:legal')->controller(\App\Http\Controllers\Admin\LegalController::class)->group(function () {
            Route::get('/legal', 'index')->name('legal');
            Route::post('/legal/details', 'saveDetails')->name('legal.details');
            Route::get('/legal/new', 'create')->name('legal.create');
            Route::post('/legal', 'store')->name('legal.store');
            Route::get('/legal/{page}', 'edit')->whereNumber('page')->name('legal.edit');
            Route::post('/legal/{page}', 'update')->whereNumber('page')->name('legal.update');
            Route::post('/legal/{page}/preview', 'preview')->whereNumber('page')->name('legal.preview');
            Route::get('/legal/{page}/versions/{version}', 'version')->whereNumber(['page', 'version'])->name('legal.version');
            Route::post('/legal/{page}/versions/{version}/restore', 'restore')->whereNumber(['page', 'version'])->name('legal.restore');
        });

        Route::middleware('admin.can:content')->controller(\App\Http\Controllers\Admin\BlogController::class)->group(function () {
            Route::get('/blog', 'index')->name('blog');
            Route::get('/blog/new', 'create')->name('blog.create');
            Route::post('/blog', 'store')->name('blog.store');
            Route::post('/blog/preview', 'preview')->name('blog.preview');
            Route::get('/blog/{post}', 'edit')->whereNumber('post')->name('blog.edit');
            Route::post('/blog/{post}', 'update')->whereNumber('post')->name('blog.update');
            Route::post('/blog/{post}/delete', 'destroy')->whereNumber('post')->name('blog.delete');
        });

        Route::middleware('admin.can:team')->controller(\App\Http\Controllers\Admin\TeamController::class)->group(function () {
            Route::get('/team', 'index')->name('team');
            Route::post('/team', 'invite')->name('team.invite');
            Route::post('/team/{user}', 'update')->whereNumber('user')->name('team.update');
        });

        Route::get('/account', [\App\Http\Controllers\Admin\AuthController::class, 'account'])->name('account');
        Route::post('/account/password', [\App\Http\Controllers\Admin\AuthController::class, 'updatePassword'])->middleware('throttle:5,1')->name('account.password');
    });
});

