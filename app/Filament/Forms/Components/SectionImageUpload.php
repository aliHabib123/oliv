<?php

namespace App\Filament\Forms\Components;

use App\Support\StoredImage;
use Filament\Forms\Components\BaseFileUpload;
use Filament\Forms\Components\FileUpload;
use Filament\Schemas\Components\Component;
use Illuminate\Http\UploadedFile;

/**
 * An image for a home section. Its state is the contract image {url, ratio}: the file's path on
 * the public disk (an outside URL stays a URL; the full address is built when served, StoredImage)
 * plus the name of the theme ratio it is shown at (a key of theme.image_ratios), or null when no
 * image is uploaded. A stored file that is gone loads as empty, with a note (MissingUpload).
 *
 * Uploads are cropped to the theme's ratio for that name (e.g. hero = 4:5) in the browser
 * by Filament's image editor, where the client can move the crop, then scaled down to the
 * target size (never up). The server checks the shape again and rejects images smaller than
 * half the target size. Only the cropped image is stored: the crop happens before upload.
 *
 * Only JPEG, PNG and WebP are accepted, checked on the file's content (never SVG: it can
 * carry script and would be served from the portal's domain). Images are at most 4000 px a
 * side and are stored per client under home-screen/{tenant_id}/ (or another top folder,
 * see baseDirectory()).
 */
class SectionImageUpload extends Component
{
    public const DIRECTORY = 'home-screen';

    /** MIME types accepted, as detected from the file content. */
    public const ACCEPTED_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    /** getimagesize() types matching ACCEPTED_TYPES. */
    private const IMAGE_TYPES = [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP];

    /** Largest width or height accepted, in pixels. */
    public const MAX_SIDE = 4000;

    protected ?int $tenantId = null;

    /** Top folder for this kind of image (home sections by default; welcome screens use their own). */
    protected string $baseDirectory = self::DIRECTORY;

    protected string $view = 'filament-schemas::components.grid';

    protected string $label = 'Image';

    /** Theme ratio name, or a closure giving it (e.g. from the number of banners in a row). */
    protected string|\Closure $ratio;

    /** The theme's ratios by name (theme.image_ratios). */
    protected array $themeRatios = [];

    /** Explicit ratio, e.g. "4:5"; when null the theme's ratio for the name is used. */
    protected ?string $aspectRatio = null;

    /** Target width per theme ratio name, in pixels; the height follows the ratio. */
    public const TARGET_WIDTHS = [
        'hero' => 1080,
        'banner' => 1080,
        'banner_half' => 720,
        'tile' => 540,
        'logo' => 400,
        'product' => 540,
        'banner_strip' => 1080,
        'banner_third' => 360,
        'tile_wide' => 720,
        'tile_portrait' => 540,
        'welcome' => 1080,
    ];

    private const DEFAULT_TARGET_WIDTH = 1080;

    protected bool $isRequired = false;

    /** Height of the picture shown in the field, in pixels; null = Filament's default (card 8.17: small in sections). */
    protected ?int $previewHeight = null;

    final public function __construct(string $name, string|\Closure $ratio)
    {
        $this->statePath($name);
        $this->ratio = $ratio;
    }

    public static function make(string $name = 'image', string|\Closure $ratio = 'banner'): static
    {
        $static = app(static::class, ['name' => $name, 'ratio' => $ratio]);
        $static->configure();

        return $static;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->columnSpanFull();

        $this->schema(fn (): array => [
            MissingUpload::apply(CroppedFileUpload::make('url'))
                ->label($this->label)
                ->acceptedFileTypes(self::ACCEPTED_TYPES)
                ->disk('public')
                ->directory(fn (FileUpload $component): string => self::owner($component)->directory())
                ->visibility('public')
                ->maxSize(5120)
                // Some saved values are outside URLs; MissingUpload drops paths whose file is gone.
                ->fetchFileInformation(false)
                ->required($this->isRequired)
                ->imagePreviewHeight(fn (FileUpload $component): ?string => ($height = self::owner($component)->previewHeight) !== null ? (string) $height : null)
                // Everything that depends on the ratio is read from the owning SectionImageUpload
                // when used: repeaters clone item schemas, and a banner grid's ratio follows its row.
                ->helperText(fn (FileUpload $component): ?string => self::owner($component)->sizeHint())
                ->rule(fn (FileUpload $component): \Closure => self::owner($component)->sizeRule())
                ->imageAspectRatio(fn (FileUpload $component): ?string => self::owner($component)->getAspectRatio())
                ->automaticallyCropImagesToAspectRatio(fn (FileUpload $component): bool => self::owner($component)->getAspectRatio() !== null)
                ->imageEditor(fn (FileUpload $component): bool => self::owner($component)->getAspectRatio() !== null)
                ->imageEditorAspectRatioOptions(fn (FileUpload $component): array => array_filter([self::owner($component)->getAspectRatio()]))
                ->automaticallyOpenImageEditorForAspectRatio(fn (FileUpload $component): bool => self::owner($component)->getAspectRatio() !== null)
                ->automaticallyResizeImagesMode(fn (FileUpload $component): ?string => self::owner($component)->getAspectRatio() !== null ? 'cover' : null)
                ->automaticallyResizeImagesToWidth(fn (FileUpload $component): ?string => self::owner($component)->getAspectRatio() !== null ? (string) self::owner($component)->targetSize()[0] : null)
                ->automaticallyResizeImagesToHeight(fn (FileUpload $component): ?string => self::owner($component)->getAspectRatio() !== null ? (string) self::owner($component)->targetSize()[1] : null)
                ->automaticallyUpscaleImagesWhenResizing(false)
                ->getUploadedFileUsing(fn (BaseFileUpload $component, string $file): array => [
                    'name' => basename(parse_url($file, PHP_URL_PATH) ?: $file),
                    'size' => 0,
                    'type' => null,
                    'url' => StoredImage::url(StoredImage::toPath($file), relative: true),
                ]),
        ]);

        $this->mutateDehydratedStateUsing(fn (SectionImageUpload $component, ?array $state): ?array => $component->toContract($state));
    }

    /**
     * The SectionImageUpload a file field belongs to (the copy placed in the form).
     */
    private static function owner(FileUpload $upload): self
    {
        $owner = $upload->getContainer()->getParentComponent();

        return $owner instanceof self ? $owner : throw new \LogicException('SectionImageUpload file field outside its component.');
    }

    /**
     * The client the image belongs to: uploads are stored in their own folder.
     */
    public function tenantId(?int $tenantId): static
    {
        $this->tenantId = $tenantId;

        return $this;
    }

    /**
     * The top folder uploads go to; the client's id is added below it.
     */
    public function baseDirectory(string $directory): static
    {
        $this->baseDirectory = trim($directory, '/');

        return $this;
    }

    public function directory(): string
    {
        return $this->tenantId ? $this->baseDirectory.'/'.$this->tenantId : $this->baseDirectory;
    }

    public function label(string $label): static
    {
        $this->label = $label;

        return $this;
    }

    /** Shows the picture in the field at this height (pixels), e.g. small inside a section's rows. */
    public function previewHeight(?int $pixels): static
    {
        $this->previewHeight = $pixels;

        return $this;
    }

    public function required(bool $condition = true): static
    {
        $this->isRequired = $condition;

        return $this;
    }

    /**
     * The theme's ratio for this image's ratio name (theme.image_ratios), e.g. "4:5".
     * Uploads are cropped to it; an unreadable ratio turns cropping off.
     */
    public function aspectRatio(?string $ratio): static
    {
        $this->aspectRatio = self::validRatio($ratio);

        return $this;
    }

    /**
     * The theme's ratios by name; the image uses the one for its ratio name.
     *
     * @param  array<string, string>|null  $ratios
     */
    public function themeRatios(?array $ratios): static
    {
        $this->themeRatios = $ratios ?? [];

        return $this;
    }

    public function getRatio(): string
    {
        try {
            $ratio = $this->evaluate($this->ratio);
        } catch (\Error) {
            // A closure reading sibling state, on a copy not placed in a form yet (e.g. a
            // repeater's blank item template): the real item evaluates it again in place.
            $ratio = null;
        }

        return is_string($ratio) && $ratio !== '' ? $ratio : 'banner';
    }

    /**
     * Number of items in the list this image's item belongs to (e.g. banners in a banner
     * grid row), read from the form state; 0 when it can't be told. $levelsUp: how far the item is above
     * this image's container (1 for a picture per language, which sits in the item's image_by_language).
     */
    public function siblingCount(int $levelsUp = 0): int
    {
        $path = $this->getContainer()->getStatePath();

        for ($i = 0; $i < $levelsUp && str_contains($path, '.'); $i++) {
            $path = substr($path, 0, strrpos($path, '.'));
        }

        if (! str_contains($path, '.')) {
            return 0;
        }

        $items = data_get($this->getLivewire(), substr($path, 0, strrpos($path, '.')));

        return is_array($items) ? count($items) : 0;
    }

    public function getAspectRatio(): ?string
    {
        return $this->aspectRatio ?? self::validRatio($this->themeRatios[$this->getRatio()] ?? null);
    }

    private static function validRatio(mixed $ratio): ?string
    {
        return is_string($ratio) && preg_match('/^\d{1,3}:\d{1,3}$/', $ratio) && ! str_ends_with($ratio, ':0') && ! str_starts_with($ratio, '0:')
            ? $ratio
            : null;
    }

    /**
     * Size uploads are cropped and scaled to: [width, height], exactly the ratio (the width is
     * rounded to a multiple of the ratio's width, e.g. 16:9 → 1088 × 612).
     *
     * @return array{0: int, 1: int}
     */
    public function targetSize(): array
    {
        $width = self::TARGET_WIDTHS[$this->getRatio()] ?? self::DEFAULT_TARGET_WIDTH;
        [$w, $h] = $this->ratioParts();
        $units = max(1, (int) round($width / $w));

        return [$units * $w, $units * $h];
    }

    /**
     * Smallest image accepted after cropping: half the target size.
     *
     * @return array{0: int, 1: int}
     */
    public function minimumSize(): array
    {
        [$width, $height] = $this->targetSize();

        return [(int) ceil($width / 2), (int) ceil($height / 2)];
    }

    /**
     * "wide", "tall" or "square", for the client.
     */
    public function shape(): string
    {
        [$w, $h] = $this->ratioParts();

        return match (true) {
            $w * 100 > $h * 105 => 'wide',
            $h * 100 > $w * 105 => 'tall',
            default => 'square',
        };
    }

    public function sizeHint(): ?string
    {
        if ($this->getAspectRatio() === null) {
            return null;
        }

        [$width, $height] = $this->targetSize();
        [$minWidth, $minHeight] = $this->minimumSize();

        return "Shown at {$width} × {$height}, {$this->shape()} ({$this->getAspectRatio()}). "
            .'Your image is cropped to this shape; you can move the crop before it uploads. '
            ."Smallest accepted: {$minWidth} × {$minHeight}.";
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function ratioParts(): array
    {
        $ratio = $this->getAspectRatio();

        if ($ratio === null) {
            return [16, 9];
        }

        [$w, $h] = array_map('intval', explode(':', $ratio));

        return [$w, $h];
    }

    /**
     * Server-side check of an upload, on its content: a JPEG, PNG or WebP image, at most
     * MAX_SIDE a side, of the theme's shape (within 2%: crops of small images can be a pixel
     * off) and at least half the target size.
     */
    private function sizeRule(): \Closure
    {
        $ratio = $this->getAspectRatio();
        [$minWidth, $minHeight] = $this->minimumSize();
        [$w, $h] = $this->ratioParts();
        $shape = "{$this->shape()}, {$ratio}";

        return function (string $attribute, mixed $value, \Closure $fail) use ($ratio, $minWidth, $minHeight, $w, $h, $shape): void {
            if (! $value instanceof UploadedFile) {
                return;
            }

            $size = @getimagesize($value->getRealPath());

            if ($size === false || ! in_array($size[2] ?? null, self::IMAGE_TYPES, true) || $size[0] < 1 || $size[1] < 1) {
                $fail('Upload a JPEG, PNG or WebP image.');

                return;
            }

            if ($size[0] > self::MAX_SIDE || $size[1] > self::MAX_SIDE) {
                $fail('This image is too large ('.$size[0].' × '.$size[1].'). Use one at most '.self::MAX_SIDE.' × '.self::MAX_SIDE.'.');

                return;
            }

            if ($ratio === null) {
                return;
            }

            if (abs(($size[0] / $size[1]) / ($w / $h) - 1) > 0.02) {
                $fail("This image isn’t {$shape} ({$size[0]} × {$size[1]}). Crop it to that shape when you upload it.");

                return;
            }

            if ($size[0] < $minWidth || $size[1] < $minHeight) {
                $fail("This image is too small ({$size[0]} × {$size[1]}). Use one at least {$minWidth} × {$minHeight} ({$shape}).");
            }
        };
    }

    /**
     * @param  array<string, mixed>|null  $state
     * @return array{url: string, ratio: string}|null
     */
    private function toContract(?array $state): ?array
    {
        $file = $state['url'] ?? null;

        if (is_array($file)) {
            $file = reset($file);
        }

        if (! is_string($file) || trim($file) === '') {
            return null;
        }

        return ['url' => StoredImage::toPath($file), 'ratio' => $this->getRatio()];
    }
}
