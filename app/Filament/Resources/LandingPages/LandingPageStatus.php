<?php

namespace App\Filament\Resources\LandingPages;

use App\Models\LandingPage;
use App\Support\ClientTime;
use Illuminate\Support\Carbon;

/**
 * What a landing page's status means for shoppers, for the list and the editor: Draft (never
 * published), Live, Scheduled (published, before its start), Ended (published, past its end) or
 * Unpublished (taken down). Dates are the published ones (UTC), shown in the client's time zone.
 */
final class LandingPageStatus
{
    public const DRAFT = 'draft';

    public const LIVE = 'live';

    public const SCHEDULED = 'scheduled';

    public const ENDED = 'ended';

    public const UNPUBLISHED = 'unpublished';

    public const LABELS = [
        self::DRAFT => 'Draft',
        self::LIVE => 'Live',
        self::SCHEDULED => 'Scheduled',
        self::ENDED => 'Ended',
        self::UNPUBLISHED => 'Unpublished',
    ];

    public const COLORS = [
        self::DRAFT => 'gray',
        self::LIVE => 'success',
        self::SCHEDULED => 'info',
        self::ENDED => 'warning',
        self::UNPUBLISHED => 'danger',
    ];

    public static function of(LandingPage $page, ?Carbon $now = null): string
    {
        $now ??= Carbon::now();

        return match (true) {
            $page->status === LandingPage::STATUS_UNPUBLISHED => self::UNPUBLISHED,
            ! $page->isPublished() => self::DRAFT,
            $page->starts_at !== null && $page->starts_at->gt($now) => self::SCHEDULED,
            $page->ends_at !== null && $page->ends_at->lte($now) => self::ENDED,
            default => self::LIVE,
        };
    }

    public static function label(LandingPage $page): string
    {
        return self::LABELS[self::of($page)];
    }

    public static function color(LandingPage $page): string
    {
        return self::COLORS[self::of($page)];
    }

    /**
     * Saved changes shoppers don't see yet (only for a page that was published once).
     */
    public static function hasUnpublishedChanges(LandingPage $page): bool
    {
        return $page->hasDraft() && $page->wasEverPublished();
    }

    /**
     * "1 Aug 2026, 00:00 – 15 Sep 2026, 23:59", "From …", "Until …" or "No end date", in the
     * client's time zone. $content is a content document (published or editor), else the page's
     * published dates.
     *
     * @param  array<string, mixed>|null  $content
     */
    public static function dates(LandingPage $page, ?array $content = null): string
    {
        $timezone = $page->tenant?->timezoneName() ?? 'UTC';
        $content ??= $page->publishedContent();
        $start = ClientTime::format($content['starts_at'] ?? null, $timezone);
        $end = ClientTime::format($content['ends_at'] ?? null, $timezone);

        return match (true) {
            $start !== null && $end !== null => "{$start} – {$end}",
            $start !== null => "From {$start}",
            $end !== null => "Until {$end}",
            default => 'No end date',
        };
    }

    /**
     * One plain sentence about what shoppers see, for the editor's status line.
     */
    public static function sentence(LandingPage $page): string
    {
        $timezone = $page->tenant?->timezoneName() ?? 'UTC';
        $format = fn ($at): string => (string) ClientTime::format($at, $timezone);

        $line = match (self::of($page)) {
            self::DRAFT => 'Not published yet. Shoppers can’t open this page until you publish it.',
            self::LIVE => 'Live since '.$format($page->starts_at !== null && $page->starts_at->gt($page->published_at) ? $page->starts_at : $page->published_at)
                .($page->ends_at !== null ? ', until '.$format($page->ends_at) : '').'.',
            self::SCHEDULED => 'Scheduled: goes live on '.$format($page->starts_at).'.',
            self::ENDED => 'Ended on '.$format($page->ends_at).'. Shoppers can’t open it anymore.',
            self::UNPUBLISHED => 'Unpublished. Shoppers can’t open it. Publish to show it again.',
        };

        if (self::hasUnpublishedChanges($page)) {
            $line .= ' Draft saved '.$page->draft_updated_at?->diffForHumans().'; publish to show your changes.';
        } elseif ($page->hasDraft() && $page->draft_updated_at) {
            $line .= ' Draft saved '.$page->draft_updated_at->diffForHumans().'.';
        }

        return $line;
    }
}
