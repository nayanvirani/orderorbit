{{--
    Seasonal look (App\Support\SiteSeason), Christmas "Silent Night": the site at night (dark navy, glowing snow,
    red buttons, a starry hero), a holiday bar, a Santa hat on the logo, hanging ornaments and a snow drift on the footer.
    $part: 'head' (styles) or 'top' (ribbon above the header, snow).
--}}
@if (\App\Support\SiteSeason::current() === 'christmas')
@if ($part === 'head')
<style id="site-season">
:root {
    --c-bg: #fffaf4; --c-bg-alt: #fbf0e8; --c-surface: #ffffff;
    --c-heading: #14291e; --c-text: #1d2a23; --c-muted: #4a5a50; --c-dim: #6a786f;
    --c-line: #f0e2d8; --c-line-strong: #e2cdbf; --c-outline: #14291e;
    --c-accent: #c3272b; --c-on-accent: #ffffff;
    --c-header-bg: #fffdf9; --c-nav: #14291e; --c-nav-hover: #c3272b; --c-nav-hover-bg: #fbf0e8;
    --c-dark-bg: #0e2a1e; --c-dark-bg-alt: #153827; --c-dark-surface: #1c4531;
    --c-dark-heading: #ffffff; --c-dark-text: #eef6f0; --c-dark-muted: #c6d9cd; --c-dark-dim: #9fb9a9;
    --c-dark-accent: #f2c14e; --c-dark-on-accent: #0e2a1e;
    --c-success: #1e7a4c;
    --xmas-gold: #e9b949;
}
/* Ribbon above the header */
.xmas-ribbon { position: relative; z-index: 51; background: #0e2a1e; color: #f6efd9; font-size: 14px; line-height: 1.4; }
.xmas-ribbon .wrap { display: flex; align-items: center; justify-content: center; gap: 10px 18px; flex-wrap: wrap; padding-top: 10px; padding-bottom: 10px; text-align: center; }
.xmas-ribbon a { color: var(--xmas-gold); font-weight: 600; text-decoration: underline; text-underline-offset: 3px; }
.xmas-ribbon .xmas-star { color: var(--xmas-gold); }
.xmas-ribbon .xmas-preview { display: inline-flex; gap: 8px; align-items: center; padding: 3px 10px; border: 1px solid rgba(246, 239, 217, .35); border-radius: 999px; font-size: 12px; }
.xmas-ribbon .xmas-preview a { color: #f6efd9; font-weight: 500; }
/* Santa hat on the logo */
.site-header .logo { position: relative; }
.site-header .logo::before { content: ""; position: absolute; left: 9px; top: -15px; width: 30px; height: 24px; transform: rotate(-14deg); pointer-events: none;
    background: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 30 24'%3E%3Cpath d='M3 19 C6 8 14 2 22 4 C26 5 27 10 26 14 L23 10 C22 15 20 18 19 19 Z' fill='%23c3272b'/%3E%3Crect x='1' y='17' width='21' height='6' rx='3' fill='%23fff' stroke='%23e8e2da'/%3E%3Ccircle cx='26' cy='15' r='3.2' fill='%23fff' stroke='%23e8e2da'/%3E%3C/svg%3E") no-repeat center / contain; }
/* Buttons: a little candy cane on hover */
.btn.primary:hover { background-image: repeating-linear-gradient(-45deg, rgba(255, 255, 255, .12) 0 8px, transparent 8px 16px); }
/* Hanging ornaments in the page headers */
.home-hero, .page-hero { position: relative; }
.home-hero::after, .page-hero::after { content: ""; position: absolute; top: 0; right: clamp(8px, 4vw, 64px); width: 150px; height: 120px; pointer-events: none; transform-origin: top center; animation: xmas-sway 6s ease-in-out infinite;
    background: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 150 120'%3E%3Cg stroke='%23b9a27a' stroke-width='1.2'%3E%3Cline x1='25' y1='0' x2='25' y2='52'/%3E%3Cline x1='75' y1='0' x2='75' y2='84'/%3E%3Cline x1='122' y1='0' x2='122' y2='38'/%3E%3C/g%3E%3Crect x='21' y='50' width='8' height='6' rx='1' fill='%23e9b949'/%3E%3Ccircle cx='25' cy='67' r='12' fill='%23c3272b'/%3E%3Cpath d='M15 64 Q25 70 35 64' stroke='%23fff' stroke-opacity='.55' stroke-width='2' fill='none'/%3E%3Crect x='71' y='82' width='8' height='6' rx='1' fill='%23e9b949'/%3E%3Ccircle cx='75' cy='101' r='15' fill='%231e7a4c'/%3E%3Cpath d='M62 97 Q75 104 88 97' stroke='%23e9b949' stroke-width='2.4' fill='none'/%3E%3Ccircle cx='69' cy='95' r='3' fill='%23fff' fill-opacity='.45'/%3E%3Crect x='118' y='36' width='8' height='6' rx='1' fill='%23c3272b'/%3E%3Ccircle cx='122' cy='52' r='11' fill='%23e9b949'/%3E%3Ccircle cx='118' cy='48' r='2.6' fill='%23fff' fill-opacity='.55'/%3E%3C/svg%3E") no-repeat top right / contain; }
.page-hero.dark::after { opacity: .9; }
@keyframes xmas-sway { 0%, 100% { transform: rotate(-2deg); } 50% { transform: rotate(2deg); } }
@media (max-width: 760px) { .home-hero::after, .page-hero::after { width: 96px; height: 78px; right: 6px; } }
/* Snow drifts on the footer */
.site-footer { position: relative; margin-top: 28px; }
.site-footer::before { content: ""; position: absolute; left: 0; right: 0; top: -26px; height: 28px; pointer-events: none;
    background: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 240 28' preserveAspectRatio='none'%3E%3Cpath d='M0 28 L0 16 Q20 4 44 14 Q66 22 90 10 Q114 0 140 12 Q160 20 182 9 Q206 0 240 14 L240 28 Z' fill='%23ffffff'/%3E%3C/svg%3E") repeat-x left bottom / 480px 28px;
    filter: drop-shadow(0 -1px 0 #e8e1d8); }
/* Falling snow */
.xmas-snow { position: fixed; inset: 0; z-index: 60; pointer-events: none; overflow: hidden; }
.xmas-snow i { position: absolute; top: -12px; border-radius: 50%; background: #fff; box-shadow: 0 0 3px 1px rgba(110, 140, 175, .45); opacity: .9; animation: xmas-fall linear infinite; }
@keyframes xmas-fall { to { transform: translate3d(var(--drift, 30px), 105vh, 0); } }
@media (prefers-reduced-motion: reduce) {
    .xmas-snow { display: none; }
    .home-hero::after, .page-hero::after { animation: none; }
}
/* Silent Night: the whole site at night */
:root{--c-bg:#0b1626;--c-bg-alt:#0f1e33;--c-surface:#13243d;--c-heading:#ffffff;--c-text:#e4ebf5;--c-muted:#b3c1d4;--c-dim:#8b9db5;--c-line:#1c3150;--c-line-strong:#284366;--c-outline:#e4ebf5;--c-accent:#e0393e;--c-on-accent:#fff;--c-header-bg:#0b1626;--c-nav:#e4ebf5;--c-nav-hover:#ff8a8d;--c-nav-hover-bg:#13243d;--c-dark-bg:#060e1a;--c-dark-bg-alt:#0d1a2c;--c-dark-surface:#14253d;--c-dark-heading:#fff;--c-dark-text:#e4ebf5;--c-dark-muted:#b3c1d4;--c-dark-dim:#8b9db5;--c-dark-accent:#ffd27a;--c-dark-on-accent:#060e1a;--c-success:#4cc38a;}
.glow-hero::before{background-image:radial-gradient(rgba(255,255,255,.55) 1px,transparent 1.4px),radial-gradient(rgba(255,255,255,.25) 1px,transparent 1.4px);background-size:120px 120px,47px 47px;background-position:0 0,23px 31px;} .eyebrow{background:#13243d;color:#ffd27a;} .eyebrow.dot::before{background:#ffd27a;} .browser{--c-bg:#f6f7fb;--c-bg-alt:#f1f3f8;--c-surface:#fff;--c-heading:#0b1626;--c-text:#1a2436;--c-muted:#4a5568;--c-dim:#6b778c;--c-line:#e5e9f0;--c-line-strong:#d4dae4;--c-outline:#0b1626;--bg:#f6f7fb;--bg-2:#f1f3f8;--surface:#fff;--heading:#0b1626;--text:#1a2436;--muted:#4a5568;--dim:#6b778c;--line:#e5e9f0;--line-2:#d4dae4;--accent-soft:#fdecec;color:#1a2436;}
.xmas-ribbon{background:#060e1a;color:#e4ebf5;border-bottom:1px solid #1c3150;} .xmas-ribbon a, .xmas-ribbon .xmas-star{color:#ffd27a;}
.home-hero::after,.page-hero::after{background:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 150 120'%3E%3Cline x1='25' y1='0' x2='25' y2='44' stroke='%23b9a27a' stroke-width='1.2'/%3E%3Cpolygon points='25.0,44.0 27.9,51.0 35.5,51.6 29.7,56.5 31.5,63.9 25.0,60.0 18.5,63.9 20.3,56.5 14.5,51.6 22.1,51.0' fill='%23ffd27a'/%3E%3Cline x1='75' y1='0' x2='75' y2='70' stroke='%23b9a27a' stroke-width='1.2'/%3E%3Crect x='71' y='68' width='8' height='6' rx='1' fill='%23d9b45a'/%3E%3Ccircle cx='75' cy='87' r='15' fill='%23e0393e'/%3E%3Ccircle cx='70.0' cy='82.0' r='3.75' fill='%23fff' fill-opacity='.5'/%3E%3Cline x1='122' y1='0' x2='122' y2='30' stroke='%23b9a27a' stroke-width='1.2'/%3E%3Crect x='118' y='28' width='8' height='6' rx='1' fill='%23d9b45a'/%3E%3Ccircle cx='122' cy='43' r='11' fill='%234cc38a'/%3E%3Ccircle cx='118.33333333333333' cy='39.333333333333336' r='2.75' fill='%23fff' fill-opacity='.5'/%3E%3C/svg%3E") no-repeat top right / contain;}
.xmas-snow i{background:#fff;box-shadow:0 0 6px 2px rgba(255,255,255,.55);}
.site-footer::before{background:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 240 28' preserveAspectRatio='none'%3E%3Cpath d='M0 28 L0 16 Q20 4 44 14 Q66 22 90 10 Q114 0 140 12 Q160 20 182 9 Q206 0 240 14 L240 28 Z' fill='%2313243d'/%3E%3C/svg%3E") repeat-x left bottom / 480px 28px;}
</style>
@else
<div class="xmas-ribbon" role="region" aria-label="Holiday season">
    <div class="wrap">
        <span><span class="xmas-star" aria-hidden="true">★</span> Holiday season: gift-with-purchase, gift boxes and bundles for your festive shoppers. <a href="{{ route('site.templates') }}">See the templates</a></span>
        @if (\App\Support\SiteSeason::previewing())
            <span class="xmas-preview">Preview, only you see this <a href="{{ url()->current() }}?season=off">Exit</a></span>
        @endif
    </div>
</div>
<div class="xmas-snow" aria-hidden="true" data-xmas-snow></div>
<script>
(function () {
    if (window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches) return;
    var box = document.querySelector('[data-xmas-snow]');
    var count = window.innerWidth < 700 ? 24 : 48;
    for (var i = 0; i < count; i++) {
        var f = document.createElement('i'), size = 3 + Math.random() * 5;
        f.style.cssText = 'left:' + (Math.random() * 100) + '%;width:' + size + 'px;height:' + size + 'px;opacity:' + (0.5 + Math.random() * 0.5)
            + ';animation-duration:' + (9 + Math.random() * 10) + 's;animation-delay:-' + (Math.random() * 18) + 's;--drift:' + (Math.random() * 80 - 40) + 'px';
        box.appendChild(f);
    }
})();
</script>
@endif
@endif
