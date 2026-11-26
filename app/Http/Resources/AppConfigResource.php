<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

class AppConfigResource extends JsonResource
{
    /** Page links (card 3.5) sent only when set; the older ones are a URL or null. */
    public const OPTIONAL_PAGES = ['terms_and_conditions', 'faq', 'contact_us'];

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        if (! is_array($this->resource)) {
            return [];
        }

        $data = $this->resource;

        // Transform logo to full URL
        if (! empty($data['basic']['logo'])) {
            $data['basic']['logo'] = url(Storage::url($data['basic']['logo']));
        }

        if (is_array($data['static_pages'] ?? null)) {
            $data['static_pages'] = self::securePages($data['static_pages']);
        }

        return $data;
    }

    /** The app opens only https pages: any other link is sent as null, or left out when optional. */
    public static function securePages(array $pages): array
    {
        foreach ($pages as $key => $url) {
            if (self::isHttpsUrl($url)) {
                continue;
            }

            if (in_array($key, self::OPTIONAL_PAGES, true)) {
                unset($pages[$key]);
            } else {
                $pages[$key] = null;
            }
        }

        return $pages;
    }

    public static function isHttpsUrl(mixed $url): bool
    {
        return is_string($url)
            && strlen($url) <= 255
            && preg_match('#\Ahttps://\S+\z#', $url) === 1
            && filter_var($url, FILTER_VALIDATE_URL) !== false;
    }
}
