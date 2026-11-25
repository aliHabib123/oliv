<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Services\Welcome\LegacyIntroConverter;
use App\Services\Welcome\WelcomeScreens;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Card 3.2: old intro (tenants.intro_config) -> welcome screens (tenants.welcome_screens, welcome/v1).
 */
class WelcomeMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_12_02_100200_convert_intro_config_to_welcome_screens.php';

    private const BANNER = ['url' => 'https://cdn.test/storage/introduction/banner.jpg', 'ratio' => 'welcome'];

    protected function setUp(): void
    {
        parent::setUp();

        config(['filesystems.disks.public.url' => 'https://cdn.test/storage']);
        Storage::forgetDisk('public');
    }

    private static function t(string $en): array
    {
        return ['en' => $en, 'ar' => null];
    }

    private static function features(array $titles, string $sectionTitle = 'WHY CHOOSE US?'): array
    {
        return [[
            'section_title' => $sectionTitle,
            'items' => array_map(fn ($title) => ['icon' => 'introduction/icons/01JABCDEF.png', 'title' => $title], $titles),
        ]];
    }

    private function assertValid(array $welcome): void
    {
        $this->assertSame([], (new WelcomeScreens)->validate($welcome));
    }

    public function test_banner_and_welcome_text_become_a_single_hero(): void
    {
        $welcome = (new LegacyIntroConverter)->convert([
            'banner_image' => 'introduction/banner.jpg',
            'welcome_title' => 'WELCOME',
            'welcome_text' => 'Shop the new season.',
            'feature_sections' => [],
        ]);

        $this->assertSame([
            'version' => 1,
            'enabled' => true,
            'preset' => 'single_hero',
            'screens' => [[
                'image' => self::BANNER,
                'title' => self::t('WELCOME'),
                'text' => self::t('Shop the new season.'),
                'button_label' => ['en' => 'Get started', 'ar' => 'ابدأ الآن'],
            ]],
        ], $welcome);
        $this->assertValid($welcome);
    }

    public function test_feature_section_with_icon_items_becomes_benefits(): void
    {
        Log::spy();

        $welcome = (new LegacyIntroConverter)->convert([
            'banner_image' => ['3f1c-uuid' => 'introduction/banner.jpg'],
            'welcome_title' => 'WELCOME',
            'welcome_text' => 'Everything you need.',
            'feature_sections' => [
                'a1b2-uuid' => [
                    'section_title' => 'WHY CHOOSE US?',
                    'items' => [
                        'i1' => ['icon' => ['x' => 'introduction/icons/01J1.png'], 'title' => 'FREE DELIVERY'],
                        'i2' => ['icon' => 'introduction/icons/01J2.png', 'title' => 'Easy Returns'],
                        'i3' => ['icon' => 'introduction/icons/secure-lock.svg', 'title' => '100% Original'],
                        'i4' => ['icon' => 'introduction/icons/01J4.png', 'title' => 'Members club'],
                    ],
                ],
            ],
        ], ['tenant_id' => 7]);

        $this->assertSame([
            'version' => 1,
            'enabled' => true,
            'preset' => 'benefits',
            'screens' => [[
                'image' => self::BANNER,
                'title' => self::t('WELCOME'),
                'text' => self::t('Everything you need.'),
                'items' => [
                    ['icon' => 'truck', 'title' => self::t('FREE DELIVERY')],
                    ['icon' => 'return', 'title' => self::t('Easy Returns')],
                    ['icon' => 'star', 'title' => self::t('100% Original')],
                    ['icon' => 'check', 'title' => self::t('Members club')],
                ],
            ]],
        ], $welcome);
        $this->assertValid($welcome);

        Log::shouldHaveReceived('warning')->withArgs(fn ($m, $c) => $c['field'] === 'feature_sections.0.items.3.icon' && $c['tenant_id'] === 7)->once();
        Log::shouldHaveReceived('warning')->withArgs(fn ($m, $c) => $c['field'] === 'feature_sections.0.section_title' && $c['value'] === 'WHY CHOOSE US?')->once();
    }

    public function test_benefits_without_banner_or_welcome_title_use_the_section_title(): void
    {
        $welcome = (new LegacyIntroConverter)->convert([
            'welcome_text' => 'Hello',
            'feature_sections' => self::features(['Fast delivery', 'Fresh produce', 'Cash on delivery']),
        ]);

        $this->assertSame('benefits', $welcome['preset']);
        $this->assertArrayNotHasKey('image', $welcome['screens'][0]);
        $this->assertSame(self::t('WHY CHOOSE US?'), $welcome['screens'][0]['title']);
        $this->assertSame(['truck', 'leaf', 'wallet'], array_column($welcome['screens'][0]['items'], 'icon'));
        $this->assertValid($welcome);
    }

    public function test_fewer_than_three_features_fall_back_to_single_hero_and_are_logged(): void
    {
        Log::spy();

        $welcome = (new LegacyIntroConverter)->convert([
            'banner_image' => 'introduction/banner.jpg',
            'welcome_title' => 'WELCOME',
            'welcome_text' => 'Hi',
            'feature_sections' => self::features(['Free shipping', 'Secure checkout']),
        ], ['tenant_id' => 3]);

        $this->assertSame('single_hero', $welcome['preset']);
        Log::shouldHaveReceived('warning')->withArgs(fn ($m, $c) => $c['field'] === 'feature_sections.0.items' && $c['value'] === 2 && str_contains($c['reason'], 'at least 3'))->once();
    }

    public function test_untitled_features_and_extra_sections_are_logged(): void
    {
        Log::spy();

        $intro = [
            'welcome_title' => 'W',
            'welcome_text' => 'T',
            'feature_sections' => [
                ...self::features(['Free delivery', '', 'Easy returns', 'Best prices']),
                ['section_title' => 'More', 'items' => []],
            ],
        ];

        $welcome = (new LegacyIntroConverter)->convert($intro);

        $this->assertSame(['truck', 'return', 'tag'], array_column($welcome['screens'][0]['items'], 'icon'));
        Log::shouldHaveReceived('warning')->withArgs(fn ($m, $c) => $c['field'] === 'feature_sections.0.items.1')->once();
        Log::shouldHaveReceived('warning')->withArgs(fn ($m, $c) => $c['field'] === 'feature_sections.1' && $c['value'] === 'More')->once();
    }

    public static function unusableIntros(): array
    {
        return [
            'empty' => [[], false],
            'title only' => [['welcome_title' => 'WELCOME'], true],
            'no banner, no features' => [['welcome_title' => 'WELCOME', 'welcome_text' => 'Hi', 'feature_sections' => []], true],
            'blank strings' => [['banner_image' => '', 'welcome_title' => ' ', 'welcome_text' => ''], true],
        ];
    }

    #[DataProvider('unusableIntros')]
    public function test_intro_without_enough_content_gives_nothing(array $intro, bool $logged): void
    {
        Log::spy();

        $this->assertNull((new LegacyIntroConverter)->convert($intro, ['tenant_id' => 9]));

        if ($logged) {
            Log::shouldHaveReceived('warning')->withArgs(fn ($m, $c) => $c['field'] === 'intro_config' && $c['tenant_id'] === 9)->once();
        } else {
            Log::shouldNotHaveReceived('warning');
        }
    }

    public static function iconTitles(): array
    {
        return [
            ['Free Delivery', 'truck'], ['Same-day shipping', 'truck'], ['Cash on delivery', 'wallet'],
            ['Pay later with Tabby', 'wallet'], ['14-day returns', 'return'], ['Free exchange', 'return'],
            ['Secure payments', 'secure'], ['24/7 Support', 'support'], ['Customer care', 'support'],
            ['Gift wrapping', 'gift'], ['Loyalty points', 'gift'], ['Best prices', 'tag'], ['Big discounts', 'tag'],
            ['Express in 30 minutes', 'clock'], ['Farm fresh', 'leaf'], ['Premium quality', 'star'],
            ['Made with love', 'heart'], ['Unbeatable', null], ['Relationship first', null],
        ];
    }

    #[DataProvider('iconTitles')]
    public function test_icon_mapping_from_titles(string $title, ?string $icon): void
    {
        $this->assertSame($icon, (new LegacyIntroConverter)->iconFor($title));
    }

    public function test_icon_mapping_falls_back_to_the_file_name(): void
    {
        $converter = new LegacyIntroConverter;

        $this->assertSame('truck', $converter->iconFor('Our promise', 'introduction/icons/free_delivery.png'));
        $this->assertNull($converter->iconFor('Our promise', 'introduction/icons/01JQ8ZK2.png'));
        $this->assertContains('check', WelcomeScreens::ICONS);
    }

    public function test_migration_converts_each_client_once_and_keeps_the_old_intro(): void
    {
        $hero = Tenant::create(['name' => 'Hero', 'status' => 'active']);
        $benefits = Tenant::create(['name' => 'Benefits', 'status' => 'active']);
        $empty = Tenant::create(['name' => 'Empty', 'status' => 'active']);
        $edited = Tenant::create(['name' => 'Edited', 'status' => 'active']);

        $heroIntro = ['banner_image' => 'introduction/banner.jpg', 'welcome_title' => 'WELCOME', 'welcome_text' => 'Hi', 'feature_sections' => []];
        $benefitsIntro = ['banner_image' => 'introduction/banner.jpg', 'welcome_title' => 'WELCOME', 'welcome_text' => 'Hi', 'feature_sections' => self::features(['Free delivery', 'Easy returns', 'Secure payment'])];
        $editedWelcome = ['version' => 1, 'enabled' => false, 'preset' => null, 'screens' => []];

        DB::table('tenants')->where('id', $hero->id)->update(['intro_config' => json_encode($heroIntro)]);
        DB::table('tenants')->where('id', $benefits->id)->update(['intro_config' => json_encode($benefitsIntro)]);
        DB::table('tenants')->where('id', $edited->id)->update(['intro_config' => json_encode($heroIntro), 'welcome_screens' => json_encode($editedWelcome)]);

        $migration = require base_path(self::MIGRATION);
        $migration->up();

        $this->assertSame('single_hero', $hero->fresh()->welcome_screens['preset']);
        $this->assertSame('benefits', $benefits->fresh()->welcome_screens['preset']);
        $this->assertNull($empty->fresh()->welcome_screens);
        $this->assertSame($editedWelcome, $edited->fresh()->welcome_screens, 'Clients that already have welcome screens are left alone.');
        $this->assertSame($heroIntro, $hero->fresh()->intro_config, 'The old intro is kept.');
        $this->assertSame($benefitsIntro, $benefits->fresh()->intro_config);

        $before = DB::table('tenants')->orderBy('id')->pluck('welcome_screens', 'id')->all();
        $migration->up();
        $this->assertSame($before, DB::table('tenants')->orderBy('id')->pluck('welcome_screens', 'id')->all(), 'Running again changes nothing.');

        $this->getJson('/api/v1/welcome', ['X-App-Key' => $benefits->app_key])
            ->assertOk()
            ->assertJsonPath('preset', 'benefits')
            ->assertJsonPath('screens.0.items.0.icon', 'truck');
    }
}
