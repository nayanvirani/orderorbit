<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Support\SiteSeason;
use App\Support\SiteTheme;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Website design: the public website's colours, fonts and corner radii (App\Support\SiteTheme),
 * with a live preview of the real pages.
 */
class WebsiteController extends Controller
{
    public function show(): View
    {
        return view('admin.website', [
            'groups' => SiteTheme::FIELDS,
            'values' => SiteTheme::get(),
            'defaults' => SiteTheme::defaults(),
            'looks' => SiteSeason::looks(),
            'festivals' => SiteSeason::FESTIVALS,
            'seasonRules' => SiteSeason::rules(),
            'countries' => require resource_path('geo/countries.php'),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $before = SiteTheme::get();
        $rejected = SiteTheme::save((array) $request->input('theme', []));
        $after = SiteTheme::get();
        $changed = array_keys(array_diff_assoc($after, $before));
        AuditLog::record('admin.website_design_saved', null, ['changed' => $changed, 'by' => $request->user()->email]);

        return back()->with('status', $rejected
            ? 'Saved, except: '.implode(', ', $rejected).'. Colours need #rrggbb, fonts must exist on Google Fonts, and sizes must be within their limits.'
            : 'Website design saved. It\'s live on every public page.');
    }

    /** Seasonal looks: which look each country sees (and when), or all off. */
    public function season(Request $request): RedirectResponse
    {
        if ($request->boolean('off')) {
            SiteSeason::off();
            AuditLog::record('admin.website_season_saved', null, ['rules' => [], 'by' => $request->user()->email]);

            return back()->with('status', 'Seasonal looks switched off. The website shows its normal design everywhere.');
        }
        $dropped = SiteSeason::saveRules(array_values((array) $request->input('rules', [])));
        $rules = SiteSeason::rules();
        AuditLog::record('admin.website_season_saved', null, ['rules' => $rules, 'by' => $request->user()->email]);

        return back()->with('status', ($rules ? 'Seasonal looks saved ('.count($rules).' '.(count($rules) === 1 ? 'rule' : 'rules').').' : 'No seasonal look is set: the website shows its normal design.')
            .($dropped ? ' Not saved: '.implode(', ', $dropped).'. Countries are two-letter codes such as US, GB or IN.' : ''));
    }

    public function reset(Request $request): RedirectResponse
    {
        SiteTheme::reset();
        AuditLog::record('admin.website_design_reset', null, ['by' => $request->user()->email]);

        return back()->with('status', 'Website design reset to the built-in look.');
    }
}
