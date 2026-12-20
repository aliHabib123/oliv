<?php

namespace App\Filament\Pages\Settings;

use App\Filament\Concerns\RemembersMissingUploads;
use App\Filament\Navigation\NavigationGroups;
use App\Filament\Resources\TenantResource;
use App\Filament\Schemas\SetupStepNotice;
use App\Models\AppConfiguration;
use App\Models\Tenant;
use App\Services\Setup\SetupEditing;
use App\Services\Setup\SetupStepClosed;
use Filament\Actions\Action;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions as SchemaActions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Support\Arr;
use UnitEnum;

/**
 * One slice of the client's app_configurations.config (card 2.3 split the old App Settings
 * page into Branding, Store details and Checkout options).
 *
 * Storage is unchanged: same table, same keys. Each page writes only the keys it lists in
 * fields(), so saving one page never touches what another page (or onboarding) stored.
 */
abstract class AppConfigurationPage extends Page implements HasForms
{
    use InteractsWithForms;
    use RemembersMissingUploads;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroups::SETTINGS;

    public ?array $data = [];

    /**
     * Card 10.12: the Setup step this page is behind (SetupChecklist::STEPS), or null. While the step
     * is closed (SetupEditing) the form is read-only with a banner and saving is refused.
     */
    protected static ?string $setupStep = null;

    public static function setupStep(): ?string
    {
        return static::$setupStep;
    }

    /** Card 10.12: the page's step is closed for the signed-in client user (never for staff). */
    public function setupStepClosed(): bool
    {
        $step = static::setupStep();

        return $step !== null && ! NavigationGroups::isStaff() && ! app(SetupEditing::class)->mayEdit(auth()->user(), $this->tenant(), $step);
    }

    /** Card 10.12: every field is read-only while the page's step is closed (actions keep their own rules). */
    public function defaultForm(Schema $schema): Schema
    {
        return $schema->disabled(fn (): bool => $this->setupStepClosed());
    }

    /**
     * The form is built here (InteractsWithForms builds it from getForms(), which skips defaultForm()),
     * so the read-only rule above applies.
     *
     * @return array<string, Schema>
     */
    protected function getForms(): array
    {
        return ['form' => $this->form($this->defaultForm($this->makeSchema()))];
    }

    /** Card 10.12: the banner for the page's step, closed or reopened; for the top of form(). */
    protected function setupStepNotice(): View
    {
        return SetupStepNotice::make((string) static::setupStep(), fn (): ?Tenant => auth()->user()?->tenant);
    }

    /**
     * Dotted config keys this page owns, e.g. "basic.app_name".
     *
     * @return list<string>
     */
    abstract public static function fields(): array;

    /** Notification title after a successful save. */
    abstract protected function savedMessage(): string;

    /**
     * Keys added after card 2.3 (subset of fields()). They are stored only when filled: an empty
     * one is removed, with its group when that group ends up empty, so a client who never fills
     * them keeps exactly the config (and /v1/app-config) they had.
     *
     * @return list<string>
     */
    public static function optionalFields(): array
    {
        return [];
    }

    /** Turn stored config into form state (e.g. minor units into a typed amount). */
    protected function prepareForForm(array $config): array
    {
        return $config;
    }

    /** Last chance to tidy the form state before it is written (e.g. turn an empty pair into null). */
    protected function prepareForStorage(array $state): array
    {
        return $state;
    }

    /** Store form values that don't live in app_configurations (e.g. the client's time zone). */
    protected function afterSave(array $state): void {}

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->hasAnyRole(['super_admin', 'owner', 'admin']);
    }

    public static function shouldRegisterNavigation(): bool
    {
        return NavigationGroups::isClient() && static::canAccess();
    }

    public function mount(): void
    {
        // Staff have no client of their own: send them to the Clients list, as before.
        if (NavigationGroups::isStaff()) {
            $this->redirect(TenantResource::getUrl());

            return;
        }

        $this->form->fill($this->prepareForForm($this->configuration()->config ?? []));
    }

    /**
     * The signed-in user's client. Resolved from the session on every call, never from
     * component state, so a client can only ever read or write their own settings.
     */
    protected function tenant(): Tenant
    {
        $tenant = auth()->user()?->tenant;

        if (! $tenant instanceof Tenant) {
            abort(403, 'Your account isn\'t linked to a client.');
        }

        return $tenant;
    }

    protected function configuration(): AppConfiguration
    {
        return AppConfiguration::firstOrCreate(
            ['tenant_id' => $this->tenant()->id],
            ['config' => []],
        );
    }

    public function save(): void
    {
        // Card 6.6: nothing is saved into data a store reset is about to delete.
        if ($this->tenant()->storeResetPending()) {
            Notification::make()->danger()->title('Not saved')
                ->body('Your store is being reset. Reload the page once it has finished.')->send();

            return;
        }

        // Card 10.12: a step sent to YottoCode is refused on the server too, not only shown read-only.
        $step = static::setupStep();

        try {
            if ($step !== null) {
                app(SetupEditing::class)->guard(auth()->user(), $this->tenant(), $step);
            }
        } catch (SetupStepClosed $e) {
            Notification::make()->danger()->title(SetupStepClosed::TITLE)->body($e->getMessage())->send();

            return;
        }

        $state = $this->prepareForStorage($this->form->getState());

        // Card 10.12: checked again and written together, so staff closing the step meanwhile wins.
        try {
            app(SetupEditing::class)->saving(auth()->user(), $this->tenant(), $step, fn () => $this->write($state));
        } catch (SetupStepClosed $e) {
            Notification::make()->danger()->title(SetupStepClosed::TITLE)->body($e->getMessage())->send();

            return;
        }

        Notification::make()
            ->title($this->savedMessage())
            ->success()
            ->send();
    }

    /** Writes this page's keys (and afterSave()'s values) from the form state. */
    private function write(array $state): void
    {
        $configuration = $this->configuration();
        $config = $configuration->config ?? [];

        foreach (static::fields() as $path) {
            $optional = in_array($path, static::optionalFields(), true);

            // A field that is hidden (e.g. Tabby text while Tabby is off) is not in the
            // state; the old single page dropped it on save, so this does too.
            if (Arr::has($state, $path) && ! ($optional && Arr::get($state, $path) === null)) {
                Arr::set($config, $path, Arr::get($state, $path));
            } else {
                Arr::forget($config, $path);

                if ($optional) {
                    self::forgetEmptyParents($config, $path);
                }
            }
        }

        $configuration->config = self::inFormOrder($config);
        $configuration->save();

        $this->afterSave($state);
    }

    /**
     * Keys in the order the old single App Settings form wrote them (its tabs: Basic, Contact
     * Info, Social Media, Static Pages, E-commerce, Add-ons), then any other keys as they were.
     * Keeps the stored JSON, and so /v1/app-config, identical to before the split.
     */
    private const FORM_ORDER = [
        'basic' => ['app_name', 'logo', 'primary_color', 'secondary_color', 'show_brands', 'use_multiple_home_layouts', 'show_level_0_tabs', 'show_category_selection_screen'],
        'contact' => ['email', 'phone', 'address'],
        'social_media' => ['facebook', 'instagram', 'twitter', 'tiktok'],
        'static_pages' => ['privacy_policy', 'return_policy', 'shipping_policy', 'payment_policy', 'about_us', 'terms_and_conditions', 'faq', 'contact_us'],
        'ecommerce' => ['shipping_promise', 'payment_options_image', 'tabby_enabled', 'tabby_text', 'tamara_enabled', 'tamara_text'],
        'addons' => ['whatsapp_chat_number'],
        // Card M3.1 (Grocery); only present once a client fills them.
        'checkout' => ['currency', 'minimum_order_amount', 'free_delivery_threshold'],
        'store' => ['delivery_eta_text'],
    ];

    private static function forgetEmptyParents(array &$config, string $path): void
    {
        while (str_contains($path, '.')) {
            $path = substr($path, 0, strrpos($path, '.'));

            if (Arr::get($config, $path) !== []) {
                return;
            }

            Arr::forget($config, $path);
        }
    }

    private static function inFormOrder(array $config): array
    {
        $ordered = [];

        foreach (self::FORM_ORDER as $section => $keys) {
            if (! array_key_exists($section, $config)) {
                continue;
            }

            $ordered[$section] = is_array($config[$section])
                ? array_replace(array_intersect_key(array_flip($keys), $config[$section]), $config[$section])
                : $config[$section];
        }

        return $ordered + $config;
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            $this->getFormContentComponent(),
        ]);
    }

    public function getFormContentComponent(): Component
    {
        return Form::make([EmbeddedSchema::make('form')])
            ->id('form')
            ->livewireSubmitHandler('save')
            ->footer([
                SchemaActions::make([
                    Action::make('save')
                        ->label('Save')
                        ->submit('save')
                        ->keyBindings(['mod+s'])
                        // Card 10.12: nothing to save while the page's step is closed.
                        ->hidden(fn (): bool => $this->setupStepClosed()),
                ])->key('form-actions'),
            ]);
    }
}
