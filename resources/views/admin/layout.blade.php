<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>@yield('title', 'Admin') · Growvia Admin</title>
    @include('partials.favicons')
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="{{ asset('css/admin.css') }}?v={{ filemtime(public_path('css/admin.css')) }}">
</head>
<body>
@auth
    @php
        $me = auth()->user();
        $openTickets = \App\Support\AdminRoles::can($me, 'support') ? \App\Models\Support\Ticket::where('channel', 'ticket')->where('status', 'open')->count() : 0;
        $openAlerts = \App\Support\AdminRoles::can($me, 'failures') ? \App\Models\OpsAlert::whereNull('resolved_at')->count() : 0;
        $waitingChats = \App\Support\AdminRoles::can($me, 'support') ? \App\Models\Support\Ticket::where('channel', 'chat')->where('chat_state', 'waiting')->count() : 0;
        $newContacts = \App\Support\AdminRoles::can($me, 'support') ? \App\Models\ContactSubmission::where('status', 'new')->count() : 0;
        $nav = [
            null => [['admin.home', 'Dashboard', 'home', 'dashboard']],
            'Customers' => [['admin.stores', 'Stores', 'store', 'stores'], ['admin.tickets', 'Support', 'message', 'support'], ['admin.chat', 'Live chat', 'message', 'support'], ['admin.contact', 'Contact inbox', 'mail', 'support'], ['admin.replies', 'Saved replies', 'doc', 'support']],
            'Billing' => [['admin.plans', 'Plans & features', 'card', 'plans'], ['admin.finance', 'Finance', 'chart', 'finance']],
            'Product' => [['admin.templates', 'Templates', 'palette', 'templates'], ['admin.flags', 'Feature flags', 'flag', 'flags'], ['admin.announcements', 'Announcements', 'message', 'flags']],
            'Operations' => [['admin.usage', 'Usage insights', 'chart', 'analytics'], ['admin.site-analytics', 'Website analytics', 'chart', 'analytics'], ['admin.ops', 'Ops alerts', 'alert', 'failures'], ['admin.failures', 'Workflow failures', 'alert', 'failures'], ['admin.analytics', 'Event processing', 'chart', 'analytics'], ['admin.audit', 'Audit log', 'list', 'audit']],
            'Admin' => [['admin.email', 'Email providers', 'mail', 'email'], ['admin.ai', 'AI providers', 'key', 'settings'], ['admin.legal', 'Legal & policies', 'doc', 'legal'], ['admin.content', 'Website content', 'doc', 'content'], ['admin.blog', 'Blog', 'doc', 'content'], ['admin.website', 'Website design', 'palette', 'settings'], ['admin.crawlers', 'Crawlers & SEO', 'key', 'settings'], ['admin.settings', 'Platform settings', 'settings', 'settings'], ['admin.backups', 'Database backups', 'key', 'settings'], ['admin.questions', 'Store questions', 'doc', 'settings'], ['admin.team', 'Team', 'users', 'team']],
        ];
    @endphp
    <div class="ad-app">
        <aside class="ad-side">
            <a class="ad-brand" href="{{ route('admin.home') }}"><img src="/brand/growvia-icon.svg" alt="" width="30" height="30"><span>Growvia<small>Internal admin</small></span></a>
            @foreach ($nav as $group => $items)
                @php($items = array_filter($items, fn ($i) => \App\Support\AdminRoles::can($me, $i[3])))
                @continue(! $items)
                @if ($group)<h6>{{ $group }}</h6>@endif
                @foreach ($items as [$route, $label, $icon])
                    <a class="ad-link" href="{{ route($route) }}" @if (request()->routeIs($route, $route.'.*', rtrim($route, 's'), rtrim($route, 's').'.*')) aria-current="page" @endif>
                        <x-admin.icon :name="$icon" /><span>{{ $label }}</span>
                        @if ($route === 'admin.tickets' && $openTickets)<span class="ad-count">{{ $openTickets }}</span>@endif
                        @if ($route === 'admin.ops' && $openAlerts)<span class="ad-count">{{ $openAlerts }}</span>@endif
                        @if ($route === 'admin.chat' && $waitingChats)<span class="ad-count">{{ $waitingChats }}</span>@endif
                        @if ($route === 'admin.contact' && $newContacts)<span class="ad-count">{{ $newContacts }}</span>@endif
                    </a>
                @endforeach
            @endforeach
            <div class="ad-side-foot">
                <a href="{{ route('admin.account') }}">{{ $me->name ?: $me->email }}</a>
                <div style="color:#8f91b5">{{ \App\Support\AdminRoles::label($me->admin_role) }}</div>
                <form method="POST" action="{{ route('admin.logout') }}">@csrf<button type="submit">Sign out</button></form>
            </div>
        </aside>
        <main class="ad-main">
            @if (session('status'))<div class="ad-flash">✓ {{ session('status') }}</div>@endif
            @if ($errors->any() && ! request()->routeIs('admin.login'))<div class="ad-flash bad">{{ $errors->first() }}</div>@endif
            @yield('content')
        </main>
    </div>
@else
    @yield('content')
@endauth
</body>
</html>
