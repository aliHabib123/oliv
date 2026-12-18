<?php

namespace App\Http\Controllers\Onboarding;

use App\Http\Controllers\Controller;
use App\Models\Preset;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\Home\StarterHome;
use App\Services\Home\StarterHomeException;
use App\Services\Onboarding\WizardPreview;
use App\Services\StaffAlerts;
use App\Support\Onboarding\OnboardingLink;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/**
 * Step 2 of onboarding (card 6.13) — the client picks an industry (one per theme) and then a
 * template of that industry. Saving sets their theme and fills their Home screen with the
 * template's starter content, so Home is never empty. A template is always chosen: one is
 * preselected (the saved choice, else the first template of the theme staff set on the Client
 * form, else of the default theme) and the form needs one to continue. With no template at all
 * (card 8.1) the page says templates are being prepared instead of showing an empty form, and staff are alerted.
 *
 * Both routes are signed, so a client can only set up the account in their link.
 */
class TemplateController extends Controller
{
    public function __construct(
        private WizardPreview $preview,
        private StarterHome $starter,
        private StaffAlerts $alerts,
    ) {}

    public function show(Tenant $tenant): View|RedirectResponse
    {
        if (! $this->isShopifyConnected($tenant)) {
            return redirect()->to(ShopifyOnboardingController::signedShowUrl($tenant));
        }

        $industries = $this->industries();
        $selected = $this->selected($tenant, $industries, old('template'));

        if ($industries->isEmpty()) {
            $this->alerts->starterTemplatesMissing($tenant);
        }

        return view('onboarding.template', [
            'tenant' => $tenant,
            'saveUrl' => self::signedSaveUrl($tenant),
            'industries' => $industries->map(fn (array $industry): array => [
                ...$industry,
                'templates' => $industry['templates']->map(fn (Preset $preset): array => [
                    'preset' => $preset,
                    'screen' => $this->preview->template($tenant, $preset),
                ])->all(),
            ])->all(),
            'selectedTemplate' => $selected?->id,
            'selectedIndustry' => $selected?->theme_id,
        ]);
    }

    public function save(Request $request, Tenant $tenant): RedirectResponse
    {
        if (! $this->isShopifyConnected($tenant)) {
            return redirect()->to(ShopifyOnboardingController::signedShowUrl($tenant));
        }

        $available = $this->industries()->pluck('templates')->flatten(1)->keyBy('id');

        $validated = $request->validate([
            'template' => ['required', 'integer', fn (string $attribute, mixed $value, \Closure $fail) => $available->has((int) $value) ?: $fail('Pick one of the templates shown.')],
        ], [
            'template.required' => 'Pick the template you want to start from.',
            'template.integer' => 'Pick one of the templates shown.',
        ]);

        try {
            $filled = $this->starter->apply($tenant, $available->get((int) $validated['template']));
        } catch (StarterHomeException) {
            return back()->withInput()->withErrors(['template' => "We couldn't set up your Home screen with this template. Try another one, or contact support if it keeps happening."]);
        }

        // A Home the client has already edited is kept as it is.
        return redirect()->to(BrandingController::signedShowUrl($tenant))
            ->with('status', $filled ? 'Your template has been saved.' : 'Your template has been saved. Your Home screen was left as you edited it.');
    }

    /**
     * Industries (themes) that have at least one ready template, with their templates, in the order added.
     *
     * @return Collection<int, array{theme: Theme, templates: Collection<int, Preset>}>
     */
    private function industries(): Collection
    {
        return Theme::query()->orderBy('id')->get()
            ->map(fn (Theme $theme): array => [
                'theme' => $theme,
                'templates' => Preset::query()->with('theme')->availableForTheme($theme->id)->orderBy('id')->get(),
            ])
            ->filter(fn (array $industry): bool => $industry['templates']->isNotEmpty())
            ->values();
    }

    /**
     * The template ticked when the page opens: the one just submitted or saved if it is still
     * offered, else the first template of the client's theme (staff's choice or the default), else the first of all.
     *
     * @param  Collection<int, array{theme: Theme, templates: Collection<int, Preset>}>  $industries
     */
    private function selected(Tenant $tenant, Collection $industries, mixed $submitted): ?Preset
    {
        $templates = $industries->pluck('templates')->flatten(1)->keyBy('id');
        $saved = $this->starter->chosenPreset($tenant)?->id;

        foreach ([$submitted, $saved] as $id) {
            if (is_numeric($id) && $templates->has((int) $id)) {
                return $templates->get((int) $id);
            }
        }

        $themeId = $tenant->theme_id ?? Theme::default()?->id;

        return $templates->firstWhere('theme_id', $themeId) ?? $templates->first();
    }

    private function isShopifyConnected(Tenant $tenant): bool
    {
        return filled($tenant->shopify_shop_domain) && filled($tenant->shopify_admin_token);
    }

    public static function signedShowUrl(Tenant $tenant): string
    {
        return OnboardingLink::to('onboarding.template.show', $tenant);
    }

    public static function signedSaveUrl(Tenant $tenant): string
    {
        return OnboardingLink::to('onboarding.template.save', $tenant);
    }
}
