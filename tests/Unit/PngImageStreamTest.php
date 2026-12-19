<?php

namespace Tests\Unit;

use App\Support\PngImage;
use PHPUnit\Framework\TestCase;
use Tests\Feature\AppAssets\AppAssetsSettingsTest;

/**
 * Card 8.2: a stored icon or splash is checked from its PNG header only, never read whole.
 */
class PngImageStreamTest extends TestCase
{
    /** @return resource */
    private function stream(string $bytes)
    {
        $stream = fopen('php://memory', 'r+b');
        fwrite($stream, $bytes);
        rewind($stream);

        return $stream;
    }

    public function test_the_stream_gives_the_same_answer_as_the_bytes(): void
    {
        foreach (['opaque', 'alpha', 'palette'] as $kind) {
            $bytes = AppAssetsSettingsTest::png(1024, 1024, $kind);
            $fromStream = PngImage::fromStream($this->stream($bytes));
            $fromBytes = PngImage::fromBytes($bytes);

            $this->assertEquals($fromBytes, $fromStream, $kind);
        }

        $this->assertNull(PngImage::fromStream($this->stream('\\xFF\\xD8\\xFF\\xE0 not a png at all, a jpeg header')));
    }

    public function test_only_the_header_is_read(): void
    {
        $bytes = AppAssetsSettingsTest::png(2048, 2048);
        $stream = $this->stream($bytes);

        PngImage::fromStream($stream);

        // Stops at the first image data chunk header.
        $this->assertLessThan(1024, ftell($stream));
    }

    public function test_a_transparent_colour_after_many_chunks_is_still_found(): void
    {
        // A truecolour PNG whose tRNS comes after 70 text chunks (CRCs are not checked here).
        $chunk = fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data."\0\0\0\0";
        $bytes = "\x89PNG\r\n\x1a\n"
            .$chunk('IHDR', pack('NN', 1024, 1024)."\x08\x02\x00\x00\x00")
            .str_repeat($chunk('tEXt', "Comment\0padding"), 70)
            .$chunk('tRNS', "\0\0\0\0\0\0")
            .$chunk('IDAT', str_repeat("\0", 32))
            .$chunk('IEND', '');

        $this->assertTrue(PngImage::fromStream($this->stream($bytes))->hasTransparency);
        $this->assertTrue(PngImage::fromBytes($bytes)->hasTransparency);
    }

    public function test_a_stream_that_ends_early_is_read_safely(): void
    {
        $bytes = AppAssetsSettingsTest::png(1024, 1024);
        // Cut inside the first chunk after IHDR.
        $image = PngImage::fromStream($this->stream(substr($bytes, 0, 40)));

        $this->assertSame(1024, $image?->width);
    }
}
