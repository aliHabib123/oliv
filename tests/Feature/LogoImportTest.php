<?php

namespace Tests\Feature;

use App\Http\Controllers\Onboarding\BrandingController;
use App\Models\AppConfiguration;
use App\Models\Tenant;
use App\Services\Onboarding\RemoteLogoImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ChoosesTemplate;
use Tests\Support\StoresAppAssets;
use Tests\TestCase;

/**
 * Card S1, item 2: the onboarding logo import fetched any URL from the form server-side and
 * stored the body (SVG included) on the public disk. Now the URL comes from the store's own
 * brand assets, only Shopify hosts with public addresses are fetched, and only JPEG, PNG or
 * WebP images (by content) are stored, in the client's folder.
 */
class LogoImportTest extends TestCase
{
    use ChoosesTemplate;
    use RefreshDatabase;
    use StoresAppAssets;

    private Tenant $tenant;

    /** @var array<string, list<string>> */
    private array $dns = [
        'cdn.shopify.com' => ['151.101.1.1'],
        'mystore.myshopify.com' => ['23.227.38.65'],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');

        $this->tenant = Tenant::create([
            'name' => 'Test Store',
            'status' => 'active',
            'shopify_shop_domain' => 'mystore.myshopify.com',
            'shopify_admin_token' => 'shpat_x',
            'shopify_storefront_token' => 'sft_x',
        ]);
        $this->seedConfig($this->tenant);
        // Card 8.2: the step also needs an icon and splash; already saved here, so only the logo is tested.
        $this->appAssets($this->tenant);

        // DNS answers come from $this->dns, so a test can point a host at any address.
        $this->app->instance(RemoteLogoImporter::class, new class(fn (string $host): array => $this->dns[$host] ?? []) extends RemoteLogoImporter
        {
            public function __construct(private \Closure $lookup) {}

            protected function resolve(string $host): array
            {
                return filter_var($host, FILTER_VALIDATE_IP) ? [$host] : ($this->lookup)($host);
            }
        });
    }

    public function test_a_valid_png_is_stored_in_the_clients_folder(): void
    {
        $this->fakeStore('https://cdn.shopify.com/s/files/1/logo.png', Http::response($this->png(), 200));

        $this->saveBranding();

        $path = $this->storedLogo();
        $this->assertMatchesRegularExpression('#^app-settings/'.$this->tenant->id.'/[0-9a-f-]{36}\.png$#', $path);
        Storage::disk('public')->assertExists($path);
    }

    public function test_the_clients_own_myshopify_host_is_allowed(): void
    {
        $this->fakeStore('https://mystore.myshopify.com/cdn/shop/files/logo.webp', Http::response($this->webp(), 200));

        $this->saveBranding();

        $this->assertStringEndsWith('.webp', $this->storedLogo());
    }

    public function test_the_extension_follows_the_content_not_the_url(): void
    {
        $this->fakeStore('https://cdn.shopify.com/logo.svg', Http::response($this->png(), 200));

        $this->saveBranding();

        $this->assertStringEndsWith('.png', $this->storedLogo());
    }

    public static function internalAddresses(): array
    {
        return [
            'cloud metadata literal' => ['https://169.254.169.254/latest/meta-data/', null],
            'loopback literal' => ['https://127.0.0.1/logo.png', null],
            'cdn resolving to a private ip' => ['https://cdn.shopify.com/logo.png', ['10.0.0.5']],
            'cdn resolving to loopback' => ['https://cdn.shopify.com/logo.png', ['127.0.0.1']],
            'cdn resolving to link-local' => ['https://cdn.shopify.com/logo.png', ['169.254.169.254']],
            'cdn resolving to ipv6 loopback' => ['https://cdn.shopify.com/logo.png', ['::1']],
            'cdn resolving to nat64 of the metadata ip' => ['https://cdn.shopify.com/logo.png', ['64:ff9b::a9fe:a9fe']],
            'cdn resolving to nat64 of a public ip' => ['https://cdn.shopify.com/logo.png', ['64:ff9b::9765:101']],
            'cdn resolving to local-use nat64' => ['https://cdn.shopify.com/logo.png', ['64:ff9b:1::a00:5']],
            'cdn resolving to ipv4-mapped private ip' => ['https://cdn.shopify.com/logo.png', ['::ffff:10.0.0.5']],
            'cdn with one private address among public ones' => ['https://cdn.shopify.com/logo.png', ['151.101.1.1', '192.168.1.10']],
            'shop host resolving to a private ip' => ['https://mystore.myshopify.com/logo.png', ['172.16.0.1']],
            'host that does not resolve' => ['https://cdn.shopify.com/logo.png', []],
        ];
    }

    /**
     * @param  list<string>|null  $addresses
     */
    #[DataProvider('internalAddresses')]
    public function test_internal_addresses_are_refused(string $url, ?array $addresses): void
    {
        if ($addresses !== null) {
            $this->dns[parse_url($url, PHP_URL_HOST)] = $addresses;
        }
        $this->fakeStore($url, Http::response($this->png(), 200));

        $this->saveBranding();

        $this->assertLogoNotFetched($url);
    }

    public static function foreignHosts(): array
    {
        return [
            'another site' => ['https://evil.example.com/logo.png'],
            'another shop' => ['https://othershop.myshopify.com/logo.png'],
            'look-alike host' => ['https://cdn.shopify.com.evil.example/logo.png'],
            'plain http' => ['http://cdn.shopify.com/logo.png'],
            'other port' => ['https://cdn.shopify.com:8443/logo.png'],
            'credentials in url' => ['https://user:pass@cdn.shopify.com/logo.png'],
            'file scheme' => ['file:///etc/passwd'],
        ];
    }

    #[DataProvider('foreignHosts')]
    public function test_non_shopify_hosts_are_refused(string $url): void
    {
        $this->fakeStore($url, Http::response($this->png(), 200));

        $this->saveBranding();

        $this->assertLogoNotFetched($url);
    }

    public function test_svg_is_refused(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';
        $this->fakeStore('https://cdn.shopify.com/logo.svg', Http::response($svg, 200, ['Content-Type' => 'image/svg+xml']));

        $this->saveBranding();

        $this->assertNoLogo();
    }

    public function test_other_content_is_refused(): void
    {
        $this->fakeStore('https://cdn.shopify.com/logo.png', Http::response('<html>not an image</html>', 200));

        $this->saveBranding();

        $this->assertNoLogo();
    }

    public function test_redirects_are_not_followed(): void
    {
        $this->fakeStore('https://cdn.shopify.com/logo.png', Http::response('', 302, ['Location' => 'http://169.254.169.254/']));

        $this->saveBranding();

        $this->assertNoLogo();
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '169.254.169.254'));
    }

    public function test_files_over_2_mb_are_refused(): void
    {
        $this->fakeStore('https://cdn.shopify.com/logo.png', Http::response($this->png().str_repeat("\0", RemoteLogoImporter::MAX_BYTES), 200));

        $this->saveBranding();

        $this->assertNoLogo();
    }

    public function test_the_url_in_the_form_is_ignored(): void
    {
        $this->fakeStore('https://cdn.shopify.com/real-logo.png', Http::response($this->png(), 200));

        $this->saveBranding(['suggested_logo_url' => 'https://169.254.169.254/latest/meta-data/']);

        $this->assertNotNull($this->storedLogo());
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '169.254.169.254'));
        Http::assertSent(fn (Request $request) => $request->url() === 'https://cdn.shopify.com/real-logo.png');
    }

    public function test_nothing_is_fetched_without_the_suggested_logo_flag(): void
    {
        $this->fakeStore('https://cdn.shopify.com/logo.png', Http::response($this->png(), 200));

        $this->post(BrandingController::signedSaveUrl($this->tenant), ['app_name' => 'My App'])->assertRedirect();

        $this->assertLogoNotFetched('https://cdn.shopify.com/logo.png');
    }

    public function test_uploaded_svg_is_refused(): void
    {
        $svg = UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>');

        $this->post(BrandingController::signedSaveUrl($this->tenant), ['app_name' => 'My App', 'logo' => $svg])
            ->assertSessionHasErrors('logo');

        // Named .png, SVG inside: refused on content.
        $disguised = UploadedFile::fake()->createWithContent('logo.png', '<svg xmlns="http://www.w3.org/2000/svg"></svg>');

        $this->post(BrandingController::signedSaveUrl($this->tenant), ['app_name' => 'My App', 'logo' => $disguised])
            ->assertSessionHasErrors('logo');

        $this->assertSame(['onboarding' => ['template' => ['preset_id' => 1]]], AppConfiguration::where('tenant_id', $this->tenant->id)->sole()->config);
    }

    public function test_uploaded_logos_over_4000_px_a_side_are_refused(): void
    {
        foreach ([[4001, 10], [10, 4001]] as [$width, $height]) {
            $this->post(BrandingController::signedSaveUrl($this->tenant), [
                'app_name' => 'My App',
                'logo' => UploadedFile::fake()->image('logo.png', $width, $height),
            ])->assertSessionHasErrors('logo');
        }

        $this->post(BrandingController::signedSaveUrl($this->tenant), [
            'app_name' => 'My App',
            'logo' => UploadedFile::fake()->image('logo.png', 4000, 10),
        ])->assertSessionHasNoErrors();

        $this->assertNotNull($this->storedLogo());
    }

    public function test_uploaded_png_is_stored_in_the_clients_folder(): void
    {
        $this->post(BrandingController::signedSaveUrl($this->tenant), [
            'app_name' => 'My App',
            'logo' => UploadedFile::fake()->image('logo.png', 200, 200),
        ])->assertRedirect();

        $this->assertStringStartsWith('app-settings/'.$this->tenant->id.'/', $this->storedLogo());
    }

    // ---------- Helpers ----------

    private function fakeStore(string $logoUrl, mixed $logoResponse): void
    {
        Http::fake(function (Request $request) use ($logoUrl, $logoResponse) {
            if (str_contains($request->url(), '/api/') && str_ends_with($request->url(), '/graphql.json')) {
                return Http::response(['data' => ['shop' => [
                    'name' => 'Store',
                    'brand' => ['logo' => ['image' => ['url' => $logoUrl]]],
                ]]]);
            }

            return $request->url() === $logoUrl ? $logoResponse : Http::response('', 404);
        });
    }

    private function saveBranding(array $extra = []): void
    {
        $this->post(BrandingController::signedSaveUrl($this->tenant), ['app_name' => 'My App', 'use_suggested_logo' => '1'] + $extra)
            ->assertRedirectContains('/onboarding/'.$this->tenant->id.'/categories');
    }

    private function storedLogo(): ?string
    {
        return AppConfiguration::where('tenant_id', $this->tenant->id)->first()?->config['basic']['logo'] ?? null;
    }

    private function assertNoLogo(): void
    {
        $this->assertNull($this->storedLogo());
        $this->assertSame([], Storage::disk('public')->allFiles(RemoteLogoImporter::DIRECTORY));
    }

    private function assertLogoNotFetched(string $url): void
    {
        $this->assertNoLogo();
        Http::assertNotSent(fn (Request $request) => ! str_ends_with($request->url(), '/graphql.json'));
    }

    private function png(): string
    {
        return UploadedFile::fake()->image('logo.png', 64, 64)->getContent();
    }

    private function webp(): string
    {
        $image = imagecreatetruecolor(64, 64);
        ob_start();
        imagewebp($image);

        return (string) ob_get_clean();
    }
}
