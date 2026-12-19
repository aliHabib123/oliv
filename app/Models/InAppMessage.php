<?php

namespace App\Models;

use App\Support\StoredImage;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Card 8.10: a message shown inside the client's app (contracts/in-app-messages/v1).
 */
class InAppMessage extends Model
{
    public const TYPE_TOP_BANNER = 'top_banner';

    public const TYPE_POPUP = 'popup';

    public const TYPE_BOTTOM_SHEET = 'bottom_sheet';

    public const TYPE_FULL_SCREEN = 'full_screen';

    /** Type => what the portal calls it, in screen order. */
    public const TYPES = [
        self::TYPE_TOP_BANNER => 'Top banner',
        self::TYPE_POPUP => 'Pop-up',
        self::TYPE_BOTTOM_SHEET => 'Bottom sheet',
        self::TYPE_FULL_SCREEN => 'Full screen',
    ];

    /** One line under each type card. */
    public const TYPE_DESCRIPTIONS = [
        self::TYPE_TOP_BANNER => 'A small card at the top. Shoppers tap it or swipe it away.',
        self::TYPE_POPUP => 'A box in the middle of the screen, with a button.',
        self::TYPE_BOTTOM_SHEET => 'Slides up from the bottom, with a button.',
        self::TYPE_FULL_SCREEN => 'Covers the whole screen with your picture.',
    ];

    /** The picture's ratio name per type (contract image.ratio) and its shape. */
    public const RATIO_NAMES = [
        self::TYPE_TOP_BANNER => 'square',
        self::TYPE_POPUP => 'landscape',
        self::TYPE_BOTTOM_SHEET => 'wide',
        self::TYPE_FULL_SCREEN => 'portrait',
    ];

    public const RATIOS = [
        'square' => '1:1',
        'landscape' => '4:3',
        'wide' => '16:9',
        'portrait' => '9:16',
    ];

    public const AUDIENCE_EVERYONE = 'everyone';

    public const AUDIENCE_SIGNED_IN = 'signed_in';

    public const AUDIENCE_GUESTS = 'guests';

    public const AUDIENCE_LANGUAGE = 'language';

    public const AUDIENCES = [
        self::AUDIENCE_EVERYONE => 'Everyone',
        self::AUDIENCE_SIGNED_IN => 'Shoppers signed in',
        self::AUDIENCE_GUESTS => 'Shoppers not signed in',
        self::AUDIENCE_LANGUAGE => 'By language',
    ];

    public const FREQUENCY_ONCE = 'once';

    public const FREQUENCY_EVERY_OPEN = 'every_open';

    public const FREQUENCIES = [
        self::FREQUENCY_ONCE => 'Once per phone',
        self::FREQUENCY_EVERY_OPEN => 'Every time the app opens',
    ];

    /** Folder on the public disk for pictures (client id below it). */
    public const IMAGE_DIRECTORY = 'in-app-messages';

    protected $fillable = [
        'tenant_id', 'type', 'title', 'message', 'image', 'button_label', 'link',
        'audience', 'audience_language', 'frequency', 'active', 'starts_at', 'ends_at',
    ];

    protected $casts = [
        'title' => 'array',
        'message' => 'array',
        'image' => 'array',
        'button_label' => 'array',
        'link' => 'array',
        'active' => 'boolean',
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function scopeForTenant(Builder $query, Tenant $tenant): Builder
    {
        return $query->where('tenant_id', $tenant->id);
    }

    /** Turned on and inside its dates at $at. */
    public function scopeShowingAt(Builder $query, CarbonInterface $at): Builder
    {
        return $query->where('active', true)
            ->where(fn (Builder $q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $at))
            ->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $at));
    }

    /** showing, scheduled, ended or off, at $at. */
    public function state(CarbonInterface $at): string
    {
        return match (true) {
            ! $this->active => 'off',
            $this->ends_at !== null && $this->ends_at->lessThanOrEqualTo($at) => 'ended',
            $this->starts_at !== null && $this->starts_at->greaterThan($at) => 'scheduled',
            default => 'showing',
        };
    }

    /** The contract image with its full address, or null. */
    public function imageForApp(): ?array
    {
        $url = is_array($this->image) ? StoredImage::url($this->image['url'] ?? null) : null;

        return $url ? ['url' => $url, 'ratio' => (string) ($this->image['ratio'] ?? self::RATIO_NAMES[$this->type] ?? 'square')] : null;
    }
}
