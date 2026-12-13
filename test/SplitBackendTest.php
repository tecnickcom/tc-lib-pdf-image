<?php

/**
 * SplitBackendTest.php
 *
 * @category  Library
 * @package   PdfImage
 * @author    Nicola Asuni <info@tecnick.com>
 * @copyright 2011-2026 Nicola Asuni - Tecnick.com LTD
 * @license   https://www.gnu.org/copyleft/lesser.html GNU-LGPL v3 (see LICENSE)
 * @link      https://github.com/tecnickcom/tc-lib-pdf-image
 *
 * This file is part of tc-lib-pdf-image software library.
 */

namespace Test;

use Com\Tecnick\Pdf\Image\Exception as ImageException;
use Com\Tecnick\Pdf\Image\Import;
use Com\Tecnick\Pdf\Image\Split\AlphaMap;
use Com\Tecnick\Pdf\Image\Split\BackendInterface;
use Com\Tecnick\Pdf\Image\Split\GdBackend;
use Com\Tecnick\Pdf\Image\Split\ImagickBackend;
use Com\Tecnick\Pdf\Image\Split\PaletteSplit;
use Com\Tecnick\Pdf\Image\Split\PhpBackend;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

/**
 * Alpha split backends
 *
 * @category  Library
 * @package   PdfImage
 * @author    Nicola Asuni <info@tecnick.com>
 * @copyright 2011-2026 Nicola Asuni - Tecnick.com LTD
 * @license   https://www.gnu.org/copyleft/lesser.html GNU-LGPL v3 (see LICENSE)
 * @link      https://github.com/tecnickcom/tc-lib-pdf-image
 */
class SplitBackendTest extends TestUtil
{
    /**
     * @return array<string, array{string}>
     */
    public static function fixtureProvider(): array
    {
        return [
            'rgba 8-bit, every alpha value' => ['rgba8'],
            'rgba 16-bit' => ['rgba16'],
            'gray alpha 8-bit' => ['ga8'],
            'gray alpha 16-bit' => ['ga16'],
            'palette 2-bit' => ['pal2'],
            'palette 8-bit' => ['pal8'],
            'rgba file' => ['file'],
        ];
    }

    /**
     * The imagick and plain PHP backends give the mask and the plain pixels of the gd backend.
     *
     * @throws ImageException
     */
    #[DataProvider('fixtureProvider')]
    #[RequiresPhpExtension('gd')]
    public function testBackendsMatchGd(string $fixture): void
    {
        $png = $this->getFixture($fixture);
        $ref = (new GdBackend())->split($png, 9);
        $refpixels = $this->getRgbPixels($ref['plain']);

        $backends = ['php' => new PhpBackend()];
        if (\extension_loaded('imagick') && \ord($png[24]) !== 16) {
            $backends['imagick'] = new ImagickBackend();
        }

        foreach ($backends as $name => $backend) {
            $split = $backend->split($png, 9);
            $this->assertSame($ref['mask'], $split['mask'], $name);
            $this->assertSame($refpixels, $this->getRgbPixels($split['plain']), $name);
            $this->assertSame(2, \ord($split['plain'][25]), $name);
            $this->assertFalse(\str_contains($split['plain'], 'tRNS'), $name);
        }
    }

    /**
     * The mask maps each 8-bit alpha to the gamma-corrected 7-bit opacity and the colour
     * of a pixel with an alpha below 2 is black.
     *
     * @throws ImageException
     */
    #[RequiresPhpExtension('gd')]
    public function testGdBackendMaskAndPlainSamples(): void
    {
        $split = (new GdBackend())->split($this->getFixture('rgba8'), 9);

        $this->assertSame(AlphaMap::getTable(), $split['mask']);
        $this->assertSame([0, 0, 0, 56, 137, 255], [
            \ord($split['mask'][0]),
            \ord($split['mask'][1]),
            \ord($split['mask'][21]),
            \ord($split['mask'][128]),
            \ord($split['mask'][192]),
            \ord($split['mask'][255]),
        ]);

        $pixels = $this->getRgbPixels($split['plain']);
        $this->assertSame("\x00\x00\x00\x00", \substr($pixels, 0, 4));
        $this->assertSame("\x00\x00\x00\x00", \substr($pixels, 4, 4));
        $this->assertSame("\x00\xc8\x64\x32", \substr($pixels, 8, 4));
    }

    /**
     * The plain half of a palette source split by gd carries no colour key.
     *
     * @throws ImageException
     */
    #[RequiresPhpExtension('gd')]
    public function testGdBackendDropsThePaletteColorKey(): void
    {
        $split = (new GdBackend())->split($this->getFixture('pal8'), 9);

        $this->assertFalse(\str_contains($split['plain'], 'tRNS'));
    }

    /**
     * The gd backend rejects data that is not an image.
     *
     * @throws ImageException
     */
    #[RequiresPhpExtension('gd')]
    public function testGdBackendRejectsInvalidData(): void
    {
        $this->bcExpectException(ImageException::class);

        \set_error_handler(static fn(): bool => true);
        try {
            (new GdBackend())->split('not-image-binary', 9);
        } finally {
            \restore_error_handler();
        }
    }

    /**
     * The imagick backend does not reduce 16-bit samples.
     *
     * @throws ImageException
     */
    #[RequiresPhpExtension('imagick')]
    public function testImagickBackendRejects16BitImages(): void
    {
        $this->bcExpectException(ImageException::class);

        (new ImagickBackend())->split($this->getFixture('rgba16'), 9);
    }

    /**
     * The imagick backend rejects data that is not an image.
     *
     * @throws ImageException
     */
    #[RequiresPhpExtension('imagick')]
    public function testImagickBackendRejectsInvalidData(): void
    {
        $this->bcExpectException(ImageException::class);

        (new ImagickBackend())->split(\str_repeat('not-image-binary', 4), 9);
    }

    /**
     * An image without an alpha channel gets an opaque mask from the imagick backend.
     *
     * @throws ImageException
     */
    #[RequiresPhpExtension('imagick')]
    public function testImagickBackendMasksAnOpaqueImageAsOpaque(): void
    {
        $png = $this->getPng(3, 2, 8, 2, \str_repeat("\x10\x20\x30", 6));

        $split = (new ImagickBackend())->split($png, 9);

        $this->assertSame(\str_repeat("\xff", 6), $split['mask']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidPngProvider(): array
    {
        $sig = "\x89PNG\r\n\x1a\n";
        $hdr = static fn(int $bits, int $ctype, int $interlace = 0): string => self::chunk('IHDR', \pack(
            'NNCCCCC',
            2,
            1,
            $bits,
            $ctype,
            0,
            0,
            $interlace,
        ));
        $end = self::chunk('IEND', '');
        $idat = self::chunk('IDAT', (string) \gzcompress(\str_repeat("\x00", 9)));

        return [
            'signature' => ['GIF89a' . \str_repeat("\x00", 40)],
            'truncated chunk' => [$sig . \substr($hdr(8, 6), 0, 15)],
            'short header' => [$sig . self::chunk('IHDR', "\x00\x00\x00\x02") . $idat . $end],
            'rgb' => [$sig . $hdr(8, 2) . $idat . $end],
            'interlaced' => [$sig . $hdr(8, 6, 1) . $idat . $end],
            'palette 16-bit' => [$sig . $hdr(16, 3) . $idat . $end],
            'missing palette' => [$sig . $hdr(8, 3) . $idat . $end],
            'missing data' => [$sig . $hdr(8, 6) . $end],
            'corrupted data' => [$sig . $hdr(8, 6) . self::chunk('IDAT', 'not-zlib') . $end],
            'short data' => [$sig . $hdr(8, 6) . self::chunk('IDAT', (string) \gzcompress("\x00\x01")) . $end],
            'filter type' => [
                $sig . $hdr(8, 6) . self::chunk('IDAT', (string) \gzcompress("\x05" . \str_repeat("\x00", 8))) . $end,
            ],
        ];
    }

    /**
     * The plain PHP backend rejects invalid or unsupported images.
     *
     * @throws ImageException
     */
    #[DataProvider('invalidPngProvider')]
    public function testPhpBackendRejectsInvalidImages(string $png): void
    {
        $this->bcExpectException(ImageException::class);

        (new PhpBackend())->split($png, 9);
    }

    /**
     * The palette fast path keeps the indices, blacks out the fully transparent entries
     * and maps every index to its mask sample.
     */
    public function testPaletteSplitMapsIndices(): void
    {
        $pal = "\x10\x20\x30\x40\x50\x60\x70\x80\x90";
        $rows = "\x00\x00\x01\x02\x03\x00\x02\x01\x00\x03";

        $split = PaletteSplit::split((string) \gzcompress($rows), 4, 2, $pal, [255, 1, 128]);

        $this->assertSame("\x10\x20\x30\x00\x00\x00\x70\x80\x90", $split['pal'] ?? '');
        $this->assertSame("\xff\x00\x38\xff\x38\x00\xff\xff", $split['mask'] ?? '');
    }

    /**
     * @return array<string, array{string, int, int}>
     */
    public static function paletteFallbackProvider(): array
    {
        return [
            'filtered row' => [(string) \gzcompress("\x00\x00\x01\x01\x00\x01"), 2, 2],
            'corrupted data' => ['not-zlib', 2, 2],
            'short data' => [(string) \gzcompress("\x00\x00\x01"), 2, 2],
            'empty size' => [(string) \gzcompress("\x00"), 0, 1],
        ];
    }

    /**
     * The palette fast path declines data it cannot map directly.
     */
    #[DataProvider('paletteFallbackProvider')]
    public function testPaletteSplitDeclines(string $data, int $width, int $height): void
    {
        $this->assertNull(PaletteSplit::split($data, $width, $height, "\x00\x00\x00\xff\xff\xff", [0, 128]));
    }

    /**
     * Without gd and imagick the import splits the alpha channel in plain PHP with the same result.
     *
     * @throws ImageException
     * @throws \Com\Tecnick\File\Exception
     */
    #[RequiresPhpExtension('gd')]
    public function testImportFallsBackToPlainPhp(): void
    {
        $file = __DIR__ . '/images/200x100_RGBALPHA.png';
        $ref = $this->getImport();
        $ref->add($file);
        $refdata = $ref->getImageDataByKey($ref->getKey($file));

        $import = new class(0.75, $this->getTestEncrypt(), $this->getTestFileHelper()) extends Import {
            #[\Override]
            protected function isGdLoaded(): bool
            {
                return false;
            }

            #[\Override]
            protected function isImagickLoaded(): bool
            {
                return false;
            }
        };
        $import->add($file);
        $data = $import->getImageDataByKey($import->getKey($file));

        $this->assertSame($refdata['mask']['data'] ?? 'ref', $data['mask']['data'] ?? 'php');
        $this->assertSame(
            $this->getRgbPixels($refdata['plain']['raw'] ?? ''),
            $this->getRgbPixels($data['plain']['raw'] ?? ''),
        );
    }

    /**
     * A backend failure hands the image over to the next backend.
     *
     * @throws ImageException
     * @throws \Com\Tecnick\File\Exception
     */
    public function testImportTriesTheNextBackend(): void
    {
        $import = $this->getImportWithBackends([$this->getFailingBackend(), new PhpBackend()]);
        $import->add('@' . $this->getFixture('ga8'));

        $data = $import->getImageDataByKey($import->getKey('@' . $this->getFixture('ga8')));

        $this->assertSame('DeviceGray', $data['mask']['colspace'] ?? '');
        $this->assertSame('DeviceRGB', $data['plain']['colspace'] ?? '');
    }

    /**
     * The error of the last backend is thrown when every backend fails.
     *
     * @throws \Com\Tecnick\File\Exception
     */
    public function testImportThrowsWhenEveryBackendFails(): void
    {
        $import = $this->getImportWithBackends([$this->getFailingBackend()]);

        try {
            $import->add('@' . $this->getFixture('ga8'));
        } catch (ImageException $exc) {
            $this->assertSame('backend failure', $exc->getMessage());
            return;
        }

        $this->fail('Expected the backend failure');
    }

    /**
     * A selected backend is the only one used.
     *
     * @throws ImageException
     * @throws \Com\Tecnick\File\Exception
     */
    public function testSelectedBackendIsUsedAlone(): void
    {
        $import = $this->getImport();
        $import->setSplitBackend($this->getFailingBackend());

        $this->bcExpectException(ImageException::class);

        $import->add('@' . $this->getFixture('ga8'));
    }

    /**
     * The mask is a DeviceGray stream compressed at the selected Flate level, without predictor.
     *
     * @throws ImageException
     * @throws \Com\Tecnick\File\Exception
     */
    public function testMaskStreamUsesTheFlateLevel(): void
    {
        $png = $this->getFixture('rgba8');
        $samples = (new PhpBackend())->split($png, 9)['mask'];

        foreach ([1, 9] as $level) {
            $import = $this->getImport();
            $import->setSplitBackend(new PhpBackend());
            $import->setFlateLevel($level);
            $import->add('@' . $png);
            $mask = $import->getImageDataByKey($import->getKey('@' . $png))['mask'] ?? [];

            $this->assertSame(\gzcompress($samples, $level), $mask['data'] ?? '');
            $this->assertSame('', $mask['parms'] ?? 'unset');
            $this->assertSame('', $mask['pal'] ?? 'unset');
            $this->assertSame('DeviceGray', $mask['colspace'] ?? '');
            $this->assertTrue($mask['ismask'] ?? false);
        }
    }

    /**
     * The Flate level is clamped to the zlib range.
     *
     * @throws ImageException
     * @throws \Com\Tecnick\File\Exception
     */
    public function testFlateLevelIsClamped(): void
    {
        $png = $this->getFixture('ga8');
        $samples = (new PhpBackend())->split($png, 9)['mask'];

        foreach ([-3 => 0, 12 => 9] as $level => $expected) {
            $import = $this->getImport();
            $import->setFlateLevel($level);
            $import->add('@' . $png);
            $mask = $import->getImageDataByKey($import->getKey('@' . $png))['mask'] ?? [];

            $this->assertSame(\gzcompress($samples, $expected), $mask['data'] ?? '');
        }
    }

    /**
     * The external cache key changes with the Flate level, the in-process key does not.
     *
     * @throws ImageException
     * @throws \Com\Tecnick\File\Exception
     */
    public function testFlateLevelIsPartOfTheExternalCacheKey(): void
    {
        $spy = new SpyImageCache();
        $png = '@' . $this->getFixture('ga8');
        $keys = [];
        foreach ([1, 9] as $level) {
            $import = new Import(0.75, $this->getTestEncrypt(), $this->getTestFileHelper(), false, true, $spy);
            $import->setFlateLevel($level);
            $import->add($png);
            $keys[] = $import->getKey($png);
        }

        $this->assertCount(2, $spy->setKeys);
        $this->assertNotSame($spy->setKeys[0] ?? '', $spy->setKeys[1] ?? '');
        $this->assertSame([$keys[0]], \array_slice($keys, 1));
    }

    /**
     * An image added as a mask uses the flattened plain half of its split.
     *
     * @throws ImageException
     * @throws \Com\Tecnick\File\Exception
     */
    public function testAlphaImageAsMaskUsesThePlainHalf(): void
    {
        $png = '@' . $this->getFixture('pal8flat');
        $import = $this->getImport();
        $import->add($png, null, null, true);

        $data = $import->getImageDataByKey($import->getKey($png, 0, 0, 100, true));

        $this->assertArrayNotHasKey('plain', $data);
        $mask = $data['mask'] ?? [];
        $this->assertTrue($mask['ismask'] ?? false);
        $this->assertSame('Indexed', $mask['colspace'] ?? '');
        $this->assertSame([], $mask['trns'] ?? [null]);
    }

    /**
     * Returns an importer with the default backends.
     *
     * @throws \Com\Tecnick\File\Exception
     */
    protected function getImport(): Import
    {
        return new Import(0.75, $this->getTestEncrypt(), $this->getTestFileHelper());
    }

    /**
     * Returns an importer that uses the given backends in order.
     *
     * @param list<BackendInterface> $backends
     *
     * @throws \Com\Tecnick\File\Exception
     */
    protected function getImportWithBackends(array $backends): Import
    {
        $import = new class(0.75, $this->getTestEncrypt(), $this->getTestFileHelper()) extends Import {
            /** @var list<BackendInterface> */
            public array $backends = [];

            #[\Override]
            protected function getSplitBackends(): array
            {
                return $this->backends;
            }
        };
        $import->backends = $backends;

        return $import;
    }

    /**
     * Returns a backend that always fails.
     */
    protected function getFailingBackend(): BackendInterface
    {
        return new class implements BackendInterface {
            #[\Override]
            public function split(string $png, int $level): array
            {
                throw new ImageException('backend failure');
            }
        };
    }

    /**
     * Decode the RGB samples of a PNG image with gd, four bytes per pixel.
     */
    protected function getRgbPixels(string $png): string
    {
        $img = \imagecreatefromstring($png);
        $this->assertNotFalse($img);
        $out = '';
        for ($ypx = 0, $height = \imagesy($img); $ypx < $height; ++$ypx) {
            for ($xpx = 0, $width = \imagesx($img); $xpx < $width; ++$xpx) {
                $col = (int) \imagecolorat($img, $xpx, $ypx);
                $out .= \pack('N', $col & 0xFFFFFF);
            }
        }

        return $out;
    }

    /**
     * Build a test image.
     */
    protected function getFixture(string $name): string
    {
        return match ($name) {
            'rgba8' => $this->getPng(
                16,
                16,
                8,
                6,
                $this->getSamples(256, static fn(int $pix): string => "\xc8\x64\x32" . \chr($pix)),
            ),
            'rgba16' => $this->getPng(16, 16, 16, 6, $this->getSamples(256, static fn(int $pix): string => \pack(
                'n4',
                ($pix * 257) ^ 0x5A5A,
                $pix * 199,
                65535 - ($pix * 131),
                ($pix * 256) + ($pix % 7),
            ))),
            'ga8' => $this->getPng(
                16,
                16,
                8,
                4,
                $this->getSamples(256, static fn(int $pix): string => \chr(($pix * 37) & 0xFF) . \chr($pix)),
            ),
            'ga16' => $this->getPng(16, 16, 16, 4, $this->getSamples(256, static fn(int $pix): string => \pack(
                'n2',
                $pix * 211,
                ($pix * 256) + 255,
            ))),
            'pal2' => $this->getPng(
                9,
                3,
                2,
                3,
                "\x1b\xe4\x40\x6c\x93\x80\xb1\xc6\x00",
                "\xff\x00\x00\x00\xff\x00\x00\x00\xff\x10\x20\x30",
                "\x00\x80\xff\x01",
            ),
            'pal8' => $this->getPng(
                16,
                16,
                8,
                3,
                $this->getSamples(256, static fn(int $pix): string => \chr($pix % 6)),
                "\xff\x00\x00\x00\xff\x00\x00\x00\xff\x10\x20\x30\x40\x50\x60\x70\x80\x90",
                "\x00\x01\x80\xff\x10",
            ),
            'pal8flat' => $this->getPng(
                16,
                16,
                8,
                3,
                $this->getSamples(256, static fn(int $pix): string => \chr($pix % 6)),
                "\xff\x00\x00\x00\xff\x00\x00\x00\xff\x10\x20\x30\x40\x50\x60\x70\x80\x90",
                "\x00\x01\x80\xff\x10",
                false,
            ),
            default => (string) \file_get_contents(__DIR__ . '/images/200x100_RGBALPHA.png'),
        };
    }

    /**
     * Build the samples of a 16x16 image, one pixel at a time.
     *
     * @param int                  $count Number of pixels.
     * @param callable(int):string $pixel Samples of a pixel.
     */
    protected function getSamples(int $count, callable $pixel): string
    {
        $out = '';
        for ($pix = 0; $pix < $count; ++$pix) {
            $out .= $pixel($pix);
        }

        return $out;
    }

    /**
     * Build a PNG image whose rows cycle through the five filter types, or are not filtered.
     *
     * @param int    $width   Width in pixels.
     * @param int    $height  Height in pixels.
     * @param int    $bits    Bit depth.
     * @param int    $ctype   PNG colour type.
     * @param string $samples Unfiltered samples, rows of whole bytes.
     * @param string $pal     PLTE payload.
     * @param string $trns    tRNS payload.
     * @param bool   $filter  False to leave every row unfiltered.
     */
    protected function getPng(
        int $width,
        int $height,
        int $bits,
        int $ctype,
        string $samples,
        string $pal = '',
        string $trns = '',
        bool $filter = true,
    ): string {
        $channels = [0 => 1, 2 => 3, 3 => 1, 4 => 2, 6 => 4][$ctype] ?? 1;
        $rowbytes = \intdiv(($width * $channels * $bits) + 7, 8);
        $bpp = \max(1, \intdiv($channels * $bits, 8));
        $rows = '';
        $prev = \array_fill(0, \max(1, $rowbytes), 0);
        for ($row = 0; $row < $height; ++$row) {
            $cur = \array_values((array) \unpack('C*', \substr($samples, $row * $rowbytes, $rowbytes)));
            $type = $filter ? $row % 5 : 0;
            $rows .= \chr($type);
            foreach ($cur as $idx => $val) {
                $left = $idx >= $bpp ? (int) ($cur[$idx - $bpp] ?? 0) : 0;
                $up = (int) ($prev[$idx] ?? 0);
                $upleft = $idx >= $bpp ? (int) ($prev[$idx - $bpp] ?? 0) : 0;
                $pred = match ($type) {
                    1 => $left,
                    2 => $up,
                    3 => ($left + $up) >> 1,
                    4 => $this->getPaeth($left, $up, $upleft),
                    default => 0,
                };
                $rows .= \chr(((int) $val - $pred) & 0xFF);
            }

            $prev = $cur;
        }

        return (
            "\x89PNG\r\n\x1a\n"
            . self::chunk('IHDR', \pack('NNCCCCC', $width, $height, $bits, $ctype, 0, 0, 0))
            . ($pal === '' ? '' : self::chunk('PLTE', $pal))
            . ($trns === '' ? '' : self::chunk('tRNS', $trns))
            . self::chunk('IDAT', (string) \gzcompress($rows))
            . self::chunk('IEND', '')
        );
    }

    /**
     * Paeth predictor.
     */
    protected function getPaeth(int $left, int $up, int $upleft): int
    {
        $est = $left + $up - $upleft;
        $dleft = \abs($est - $left);
        $dup = \abs($est - $up);
        $dupleft = \abs($est - $upleft);
        if ($dleft <= $dup && $dleft <= $dupleft) {
            return $left;
        }

        return $dup <= $dupleft ? $up : $upleft;
    }

    /**
     * Build a PNG chunk.
     */
    protected static function chunk(string $type, string $payload): string
    {
        return \pack('N', \strlen($payload)) . $type . $payload . \pack('N', \crc32($type . $payload));
    }
}
