<?php

namespace App\Http\Controllers\Onboarding;

use App\Http\Controllers\Controller;
use App\Models\AppConfiguration;
use App\Models\Tenant;
use App\Rules\AppImage;
use App\Services\Branding\BrandingPreview;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Data\StoreBranding;
use App\Services\Commerce\Exceptions\CommerceException;
use App\Services\Onboarding\RemoteLogoImporter;
use App\Support\Onboarding\OnboardingLink;
use App\Support\StoredImage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\View\View;

class BrandingController extends Controller
{
    /** getimagesize() types accepted for an uploaded logo (never SVG). */
    private const UPLOAD_TYPES = [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP];

    public function __construct(
        private CommerceManager $commerce,
        private RemoteLogoImporter $logos,
        private BrandingPreview $preview,
    ) {}

    /**
     * Step 3 of onboarding — confirm app name, logo and colors.
     * Pre-fills from the store's brand where not already set.
     */
    public function show(Tenant $tenant): View|RedirectResponse
    {
        if (! $this->isShopifyConnected($tenant)) {
            return redirect()->to(ShopifyOnboardingController::signedShowUrl($tenant));
        }

        $basic = $this->basicConfig($tenant);

        // Only reach out to the store if we still need a default to suggest.
        $suggested = new StoreBranding;
        $needsSuggestion = blank($basic['app_name'] ?? null)
            || blank($basic['logo'] ?? null)
            || blank($basic['primary_color'] ?? null)
            || blank($basic['secondary_color'] ?? null);

        if ($needsSuggestion) {
            $suggested = $this->storeBranding($tenant);
        }

        $primaryColor = old('primary_color', $basic['primary_color'] ?? $suggested->primaryColor ?? '#252621');
        $secondaryColor = old('secondary_color', $basic['secondary_color'] ?? $suggested->secondaryColor ?? '#B98B69');
        $appName = $basic['app_name'] ?? $suggested->name;
        $logoPath = $basic['logo'] ?? null;
        $suggestedLogoUrl = blank($logoPath) ? $suggested->logoUrl : null;
        // Card 8.2: the app icon and splash, checked as on the Branding page (card 6.1).
        $iconUrl = AppImage::icon()->isValidStored($tenant, $tenant->app_icon) ? StoredImage::url($tenant->app_icon) : null;
        $splashUrl = AppImage::splash()->isValidStored($tenant, $tenant->app_splash) ? StoredImage::url($tenant->app_splash) : null;
        $logoUrl = $logoPath ? StoredImage::url($logoPath) : $suggestedLogoUrl;

        return view('onboarding.branding', [
            'tenant' => $tenant,
            'saveUrl' => self::signedSaveUrl($tenant),
            // Card 8.6: the same phone as the Branding page; the page script moves it as the fields change.
            'preview' => $this->preview->build($tenant, [
                'app_name' => old('app_name', $appName),
                'logo' => $logoUrl,
                'primary_color' => $primaryColor,
                'secondary_color' => $secondaryColor,
                'icon' => $iconUrl,
                'splash' => $splashUrl,
                'splash_color' => $tenant->app_splash_color,
            ]),
            'appName' => $appName,
            'primaryColor' => $primaryColor,
            'secondaryColor' => $secondaryColor,
            'logoUrl' => $logoUrl,
            'suggestedLogoUrl' => $suggestedLogoUrl,
            'iconUrl' => $iconUrl,
            'splashUrl' => $splashUrl,
        ]);
    }

    /**
     * Persist branding into the tenant's AppConfiguration.
     */
    public function save(Request $request, Tenant $tenant): RedirectResponse
    {
        if (! $this->isShopifyConnected($tenant)) {
            return redirect()->to(ShopifyOnboardingController::signedShowUrl($tenant));
        }

        $validated = $request->validate([
            'app_name' => ['required', 'string', 'max:255'],
            'primary_color' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'secondary_color' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'logo' => ['nullable', 'file', 'mimes:jpeg,jpg,png,webp', 'max:4096', $this->uploadedImageRule()],
            'use_suggested_logo' => ['nullable', 'boolean'],
            // Card 8.2: needed to finish Branding; asked for only until a good one is saved.
            'app_icon' => [AppImage::icon()->isValidStored($tenant, $tenant->app_icon) ? 'nullable' : 'required', 'file', 'max:5120', AppImage::icon()],
            'app_splash' => [AppImage::splash()->isValidStored($tenant, $tenant->app_splash) ? 'nullable' : 'required', 'file', 'max:5120', AppImage::splash()],
        ], [
            'logo.mimes' => 'Upload a JPEG, PNG or WebP image.',
            'app_icon.required' => 'Add your app icon: a square PNG, at least 1024 × 1024 px.',
            'app_splash.required' => 'Add your splash image: a square PNG, at least 960 × 960 px.',
            'app_icon.max' => 'Use an app icon under 5 MB.',
            'app_splash.max' => 'Use a splash image under 5 MB.',
        ]);

        $config = AppConfiguration::firstOrCreate(['tenant_id' => $tenant->id], ['config' => []]);
        $full = $config->config ?? [];
        $basic = $full['basic'] ?? [];

        $basic['app_name'] = $validated['app_name'];
        $basic['primary_color'] = $validated['primary_color'] ?? ($basic['primary_color'] ?? null);
        $basic['secondary_color'] = $validated['secondary_color'] ?? ($basic['secondary_color'] ?? null);

        $logoPath = $this->resolveLogo($request, $tenant, $basic['logo'] ?? null);
        if ($logoPath) {
            $basic['logo'] = $logoPath;
        }

        $full['basic'] = $basic;
        $config->config = $full;
        $config->save();

        // Card 8.2: the icon and splash live on the client, in its own app-assets folder (card 6.1).
        $assets = [];
        foreach (['app_icon', 'app_splash'] as $field) {
            if ($request->hasFile($field)) {
                $assets[$field] = $request->file($field)->store($tenant->appAssetsFolder(), StoredImage::DISK);
            }
        }
        // A replaced file is removed by the Tenant model (cards 5.1, 8.2).
        if ($assets !== []) {
            $tenant->forceFill($assets)->save();
        }

        return redirect()->to(CategoriesController::signedShowUrl($tenant))
            ->with('status', 'Your branding has been saved.');
    }

    /**
     * Decide which logo to store: an uploaded file wins, otherwise copy the logo from the
     * store's brand (looked up again here, never taken from the form),
     * otherwise keep the existing one.
     */
    private function resolveLogo(Request $request, Tenant $tenant, ?string $existing): ?string
    {
        if ($request->hasFile('logo')) {
            return $request->file('logo')->store(RemoteLogoImporter::DIRECTORY.'/'.$tenant->id, 'public');
        }

        if (blank($existing) && $request->boolean('use_suggested_logo')) {
            $url = $this->storeBranding($tenant)->logoUrl;

            return is_string($url) && $url !== '' ? $this->logos->import($tenant, $url) : null;
        }

        return $existing;
    }

    /** The upload is a JPEG, PNG or WebP image by content, at most 4000 px a side, like SectionImageUpload. */
    private function uploadedImageRule(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail): void {
            $size = $value instanceof UploadedFile ? @getimagesize($value->getRealPath()) : false;

            if ($size === false || ! in_array($size[2] ?? null, self::UPLOAD_TYPES, true)) {
                $fail('Upload a JPEG, PNG or WebP image.');

                return;
            }

            if ($size[0] > RemoteLogoImporter::MAX_SIDE || $size[1] > RemoteLogoImporter::MAX_SIDE) {
                $fail('This logo is too large ('.$size[0].' × '.$size[1].'). Use one at most '.RemoteLogoImporter::MAX_SIDE.' × '.RemoteLogoImporter::MAX_SIDE.'.');
            }
        };
    }

    /** No suggestion when the store can't be reached; the client fills the form in. */
    private function storeBranding(Tenant $tenant): StoreBranding
    {
        try {
            return $this->commerce->forTenant($tenant)->storeBranding();
        } catch (CommerceException) {
            return new StoreBranding;
        }
    }

    private function isShopifyConnected(Tenant $tenant): bool
    {
        return filled($tenant->shopify_shop_domain) && filled($tenant->shopify_admin_token);
    }

    private function basicConfig(Tenant $tenant): array
    {
        $config = AppConfiguration::where('tenant_id', $tenant->id)->first();

        return $config?->config['basic'] ?? [];
    }

    public static function signedShowUrl(Tenant $tenant): string
    {
        return OnboardingLink::to('onboarding.branding.show', $tenant);
    }

    public static function signedSaveUrl(Tenant $tenant): string
    {
        return OnboardingLink::to('onboarding.branding.save', $tenant);
    }
}
