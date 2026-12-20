<?php

namespace App\Enums;

use Illuminate\Support\Facades\Lang;

/**
 * Where a client's app is on its way to the stores, per platform (card 10.4, was one status for
 * both in card 5.3). The client moves a platform from Setting up to Submitted to YottoCode
 * ("Submit my app", card 10.3) and from Test version ready to Approved by you; staff move the rest
 * on the Client form. Every change goes through App\Services\AppStatusChanger, which keeps a
 * timeline and emails the owner.
 *
 * The client's overall status (tenants.app_status: Setup lock, Overview, staff lists) is worked
 * out from both platforms by overall(), the one place that rule lives.
 *
 * Words shown to the client (portal and email) live in lang/{en,ar}/app_status.php.
 */
enum AppStatus: string
{
    case SettingUp = 'setting_up';
    /** Card 10.3: the client finished Setup and pressed "Submit my app" (App\Services\AppSubmitter). */
    case Submitted = 'submitted';
    case Reviewing = 'reviewing';
    case Building = 'building';
    /** A test version is on TestFlight / a Play internal test; the client approves it or reports a problem. */
    case TestReady = 'test_ready';
    case Approved = 'approved';
    case StoreSubmitted = 'store_submitted';
    /** Apple or Google are reviewing the app ("in_review" before card 10.4 meant the same). */
    case InReview = 'in_review';
    case Live = 'live';
    /** Side state: staff need something from the client (the reason says what). */
    case NeedsAction = 'needs_action';
    /** Side state: Apple or Google rejected the app (their reason in plain words, and what we do next). */
    case Rejected = 'rejected';

    public const DEFAULT = self::SettingUp;

    /** The usual order a platform moves through; the side states can happen at any point. */
    public const STEPS = [
        self::SettingUp, self::Submitted, self::Reviewing, self::Building, self::TestReady,
        self::Approved, self::StoreSubmitted, self::InReview, self::Live,
    ];

    /** The label; with a platform, its own wording where it has one ("Submitted to the App Store"). */
    public function label(?string $locale = null, ?AppPlatform $platform = null): string
    {
        return (string) $this->text('label', $platform, $locale);
    }

    /**
     * One of the status's words in lang/{en,ar}/app_status.php (label, headline, next, usual,
     * upcoming); with a platform, its own wording where it has one (`<key>_ios`), else the shared
     * one. Null when the status has none (e.g. no usual time for Test version ready).
     */
    public function text(string $key, ?AppPlatform $platform = null, ?string $locale = null): ?string
    {
        foreach ($platform !== null ? ["{$key}_{$platform->value}", $key] : [$key] as $candidate) {
            $path = "app_status.{$this->value}.{$candidate}";

            if (Lang::has($path, $locale)) {
                return (string) __($path, [], $locale);
            }
        }

        return null;
    }

    /**
     * Card 10.11: whose turn it is at this status. "client": the client has something to do
     * (finish Setup, try the test version, answer us); "store": Apple or Google are reviewing;
     * "live": nothing left; "yottocode": we are working on it.
     */
    public function turn(): string
    {
        return match ($this) {
            self::SettingUp, self::TestReady, self::NeedsAction => 'client',
            self::StoreSubmitted, self::InReview => 'store',
            self::Live => 'live',
            default => 'yottocode',
        };
    }

    /** Card 10.11: the three phases of the usual steps, in order (keys of app_status.tracking.phases). */
    public const PHASES = [
        'preparing' => [self::SettingUp, self::Submitted, self::Reviewing],
        'building' => [self::Building, self::TestReady, self::Approved],
        'publishing' => [self::StoreSubmitted, self::InReview, self::Live],
    ];

    /** What the status means for the client, in plain words. */
    public function description(?string $locale = null): string
    {
        return (string) __("app_status.{$this->value}.description", [], $locale);
    }

    /** Filament colour for the badge. */
    public function color(): string
    {
        return match ($this) {
            self::SettingUp => 'gray',
            self::TestReady, self::NeedsAction => 'warning',
            self::Rejected => 'danger',
            self::Live => 'success',
            default => 'info',
        };
    }

    /** Needs your action (what the client must do) and Rejected (the store's reason) need a reason. */
    public function needsReason(): bool
    {
        return $this === self::NeedsAction || $this === self::Rejected;
    }

    /** Test version ready needs the TestFlight / Play internal test link. */
    public function needsTestLink(): bool
    {
        return $this === self::TestReady;
    }

    /** Set only by the client: Submitted to YottoCode ("Submit my app") and Approved by you (their test version approval). */
    public const CLIENT_ONLY = [self::Submitted, self::Approved];

    /** Statuses staff may pick: not the client's own ones (CLIENT_ONLY), unless it is the current one. */
    public static function staffOptions(?self $current = null): array
    {
        $options = [];

        foreach (self::cases() as $status) {
            if (! in_array($status, self::CLIENT_ONLY, true) || $current === $status) {
                $options[$status->value] = $status->label('en');
            }
        }

        return $options;
    }

    /**
     * The client's overall status from its platforms' statuses: Needs your action wins (the client
     * has something to do), then Rejected, then the platform furthest behind.
     *
     * @param  iterable<self>  $platforms
     */
    public static function overall(iterable $platforms): self
    {
        $statuses = [...$platforms];

        foreach ([self::NeedsAction, self::Rejected] as $side) {
            if (in_array($side, $statuses, true)) {
                return $side;
            }
        }

        $positions = array_map(fn (self $status): int => (int) array_search($status, self::STEPS, true), $statuses);

        return $positions === [] ? self::DEFAULT : self::STEPS[min($positions)];
    }
}
