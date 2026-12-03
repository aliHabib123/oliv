<?php

namespace App\Services\Home;

use App\Models\Theme;
use App\Support\StoredImage;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Stored sections as shoppers get them, shared by /v1/home (HomeScreenService) and landing
 * pages (LandingPageService): images with their full address, and only the sections that are
 * visible, in schedule, of a type the theme allows and within its cap.
 *
 * $context is logged with every notice; $scope tells pages apart in the notice keys (e.g. the
 * home tab id); $firstNotice(string $notice) is true once per cache generation, so a notice is
 * not logged on every request; $label names the screen in the log ("Home", "Landing page").
 */
class ServedSections
{
    public function __construct(
        private SectionValidator $validator,
    ) {}

    /**
     * Stored images (disk paths) get their full address. An image whose file is gone is left
     * out; when its section then no longer matches the contract (the image was required), the
     * section is not served, as the validator would not save it.
     *
     * @param  Closure(string): bool  $firstNotice
     */
    public function withImages(array $sections, Theme $theme, array $context, string|int|null $scope, Closure $firstNotice, string $label = 'Home'): array
    {
        $served = [];

        foreach ($sections as $section) {
            if (! is_array($section)) {
                continue;
            }

            $section = StoredImage::serve($section, $missing);

            if ($missing && ($errors = $this->validator->validate([$section], $theme)) !== []) {
                $sectionId = is_string($section['id'] ?? null) ? $section['id'] : null;

                if ($firstNotice("missing_image:{$scope}:{$sectionId}")) {
                    Log::warning("{$label} section not shown: an image it needs is missing from storage", [
                        ...$context,
                        'section_id' => $sectionId,
                        'section_type' => $section['type'] ?? null,
                        'errors' => array_slice(array_map(fn (array $error): string => implode('.', $error['path']).': '.$error['message'], $errors), 0, 5),
                    ]);
                }

                continue;
            }

            $served[] = $section;
        }

        return $served;
    }

    /**
     * Visible, inside their schedule, of a type the theme allows and within its cap; order kept.
     * Sections dropped by a cap are logged, never dropped silently.
     *
     * @param  array<string, mixed>  $theme  the theme contract (Theme::toContract())
     * @param  Closure(string): bool  $firstNotice
     */
    public function visible(array $sections, array $theme, Carbon $now, array $context, string|int|null $scope, Closure $firstNotice, string $label = 'Home'): array
    {
        $caps = [];

        foreach ($theme['allowed_sections'] as $allowed) {
            $caps[$allowed['type']] = $allowed['max'];
        }

        $counts = [];
        $visible = [];

        foreach ($sections as $section) {
            $type = $section['type'] ?? null;

            if (! is_string($type) || ! array_key_exists($type, $caps) || ($section['visible'] ?? false) !== true || ! self::inSchedule($section['schedule'] ?? null, $now)) {
                continue;
            }

            $counts[$type] = ($counts[$type] ?? 0) + 1;

            if ($caps[$type] !== null && $counts[$type] > $caps[$type]) {
                $sectionId = is_string($section['id'] ?? null) ? $section['id'] : null;

                if ($firstNotice("capped:{$scope}:{$sectionId}:{$theme['key']}")) {
                    Log::warning("{$label} section not shown: over the theme cap for its type", [
                        ...$context,
                        'section_id' => $sectionId,
                        'section_type' => $type,
                        'reason' => "theme '{$theme['key']}' allows at most {$caps[$type]} {$type} section(s)",
                    ]);
                }

                continue;
            }

            $visible[] = $section;
        }

        return $visible;
    }

    public static function inSchedule(?array $schedule, Carbon $now): bool
    {
        if ($schedule === null) {
            return true;
        }

        try {
            $startsAt = isset($schedule['starts_at']) ? Carbon::parse($schedule['starts_at']) : null;
            $endsAt = isset($schedule['ends_at']) ? Carbon::parse($schedule['ends_at']) : null;
        } catch (\Throwable) {
            return false;
        }

        return ($startsAt === null || $startsAt->lte($now)) && ($endsAt === null || $endsAt->gt($now));
    }
}
