<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Upload;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Pierotto\SymfonyCore\Domain\Exception\FileAlreadyExistsException;
use Pierotto\SymfonyCore\Domain\Exception\ImageProcessingException;
use Pierotto\SymfonyCore\Domain\Exception\ImageVariantsException;
use Pierotto\SymfonyCore\Domain\Exception\InvalidUploadPathException;
use Pierotto\SymfonyCore\Domain\Exception\StoredFileNotFoundException;
use Pierotto\SymfonyCore\Domain\Exception\TooManyPixelsException;
use Pierotto\SymfonyCore\Domain\Exception\UnreadableImageException;
use Pierotto\SymfonyCore\Domain\Upload\ImageFormat;
use Pierotto\SymfonyCore\Domain\Upload\ImageVariant;
use Pierotto\SymfonyCore\Domain\Upload\StoredFile;
use Pierotto\SymfonyCore\Domain\Upload\UploadSource;
use Pierotto\SymfonyCore\Infrastructure\Upload\ImageDecoder;
use Pierotto\SymfonyCore\Infrastructure\Upload\ImageDimensions;
use Pierotto\SymfonyCore\Infrastructure\Upload\ImageProcessor;
use Pierotto\SymfonyCore\Infrastructure\Upload\ImageResources;
use Pierotto\SymfonyCore\Infrastructure\Upload\LocalImageVariants;
use Pierotto\SymfonyCore\Infrastructure\Upload\LocalUpload;
use Pierotto\SymfonyCore\Infrastructure\Upload\UploadProfile;
use Pierotto\SymfonyCore\Tests\Infrastructure\Upload\Fixture\ImageSample;
use Pierotto\SymfonyCore\Tests\Infrastructure\Upload\Fixture\ProfileFactory;
use Symfony\Component\Filesystem\Filesystem;

final class ImageUploadTest extends TestCase
{
    private const array FORMATS = ['jpeg', 'png', 'webp', 'avif'];
    private const string PDF = "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n";

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = \sys_get_temp_dir() . '/images_' . \bin2hex(\random_bytes(6));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    #[DataProvider('orientedImages')]
    public function testTurnsThePhotoExactlyOnce(string $content): void
    {
        $profile = $this->profile(['formats' => ['png'], 'variants' => ['small' => ['width' => 32]]]);

        $stored = $this->store($profile, $content);
        new LocalImageVariants($profile)->make($stored->path);
        // The second pass must find nothing more to turn.
        $again = $this->store($profile, $this->read($stored->path));

        $this->assertQuadrants($stored->path, ImageSample::WIDTH, ImageSample::HEIGHT);
        $this->assertQuadrants($stored->pathWithoutExtension . '_small.png', 32, 16);
        $this->assertQuadrants($again->path, ImageSample::WIDTH, ImageSample::HEIGHT);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function orientedImages(): iterable
    {
        foreach (['jpeg', 'png', 'webp'] as $format) {
            foreach ('jpeg' === $format ? \range(1, 8) : [6, 7] as $orientation) {
                yield $format . ' ' . $orientation => [ImageSample::oriented($format, $orientation)];
            }
        }
    }

    #[DataProvider('turnedPhotos')]
    public function testAppliesTheRotationOfHeifOnce(string $name, string $extension): void
    {
        $profile = $this->profile();
        $stored = $this->store($profile, self::fixture($name));

        self::assertSame($extension, $stored->extension);
        $this->assertQuadrants($stored->path, 32, 16);

        $keeping = $this->profile(['keep_original' => true, 'formats' => ['png'], 'variants' => ['full' => []]]);
        $kept = $this->store($keeping, self::fixture($name));
        $variants = new LocalImageVariants($keeping);
        $variants->make($kept->path);

        $image = $variants->find($kept->path);
        self::assertSame([32, 16], [$image?->width, $image?->height]);
        $this->assertQuadrants($kept->pathWithoutExtension . '_full.png', 32, 16);
    }

    /**
     * The HEIC says it twice, in its own property and in EXIF.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function turnedPhotos(): iterable
    {
        yield 'heic' => ['turned.heic', 'jpg'];
        yield 'avif' => ['turned.avif', 'avif'];
        yield 'mirrored avif' => ['mirrored.avif', 'avif'];
    }

    public function testConvertsAPhotoOfManyTilesFromHeic(): void
    {
        $profile = $this->profile(['max_width' => 200, 'variants' => ['small' => ['width' => 100]]]);

        $stored = $this->store($profile, self::fixture('photo.heic'), 'IMG_1.HEIC');

        self::assertSame(['jpg', 'image/jpeg', 'IMG_1.HEIC'], [$stored->extension, $stored->mimeType, $stored->originalName]);
        self::assertSame(\filesize($this->directory . '/' . $stored->path), $stored->size);
        self::assertSame([200, 150], $this->dimensions($stored->path));
    }

    /**
     * Tiles of 512 pixels reach out of the photo, so more pixels are decoded than the photo has.
     */
    #[DataProvider('tiledPhotos')]
    public function testReadsAPhotoLargerInItsTiles(string $name, string $mimeType, int $width, int $height): void
    {
        $path = __DIR__ . '/Fixture/' . $name;

        $image = ImageDecoder::decode($path, $mimeType, ImageDimensions::read($path, $mimeType) ?? [0, 0]);

        self::assertSame([$width, $height], [$image->getImageWidth(), $image->getImageHeight()]);
    }

    /**
     * @return iterable<string, array{string, string, int, int}>
     */
    public static function tiledPhotos(): iterable
    {
        yield 'square' => ['tiles-square.heic', 'image/heic', 2100, 2100];
        yield 'square with transparency' => ['tiles-square-alpha.avif', 'image/avif', 2100, 2100];
        yield 'narrower than a tile' => ['tiles-narrow.heic', 'image/heic', 4000, 60];
    }

    #[DataProvider('smallTiledPhotos')]
    public function testAPhotoSmallerThanItsTileIsNotEnlarged(string $name): void
    {
        $profile = $this->profile(['keep_original' => true, 'formats' => ['png'], 'variants' => ['large' => ['width' => 100]]]);
        $stored = $this->store($profile, self::fixture($name));
        $variants = new LocalImageVariants($profile);
        $variants->make($stored->path);

        $image = $variants->find($stored->path);

        self::assertSame([40, 60], [$image?->width, $image?->height]);
        self::assertSame([40, 60], $this->dimensions($stored->pathWithoutExtension . '_large.png'));
    }

    /**
     * Photos of 60 × 40 pixels in one tile of 512 × 512, turned by a quarter. The HEIC has a thumbnail too.
     *
     * @return iterable<array{string}>
     */
    public static function smallTiledPhotos(): iterable
    {
        yield ['tiles-small-turned.heic'];
        yield ['tiles-small-turned.avif'];
    }

    #[DataProvider('unknownPrimaryImages')]
    public function testUsesTheLargestImageWhenThePrimaryOneIsUnknown(string $box, string $replacement): void
    {
        $path = $this->directory . '/photo.avif';
        new Filesystem()->dumpFile($path, \str_replace($box, $replacement, self::fixture('tiles-small-turned.avif')));

        self::assertSame([512, 512], ImageDimensions::displayed($path, 'image/avif'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unknownPrimaryImages(): iterable
    {
        yield 'no primary image' => ['pitm', 'free'];
        yield 'no associations' => ['ipma', 'free'];
        yield 'an image that does not exist' => ["pitm\0\0\0\0\0\1", "pitm\0\0\0\0\0\xFF"];
    }

    public function testRefusesAPhotoMuchLargerThanItsHeaderSays(): void
    {
        $content = \preg_replace('/ispe.{12}/s', 'ispe' . \pack('N3', 0, 16, 16), self::fixture('photo.heic'));
        $path = $this->directory . '/photo.heic';
        new Filesystem()->dumpFile($path, (string) $content);
        self::assertSame([16, 16], ImageDimensions::read($path, 'image/heic'));

        $this->expectException(UnreadableImageException::class);

        ImageDecoder::decode($path, 'image/heic', [16, 16]);
    }

    public function testALimitOfTheServerIsNotAFaultOfThePhoto(): void
    {
        // @phpstan-ignore cast.useless (the extension returns a float)
        $limit = (int) \Imagick::getResourceLimit(\Imagick::RESOURCETYPE_WIDTH);
        \Imagick::setResourceLimit(\Imagick::RESOURCETYPE_WIDTH, 2112);

        try {
            $width = ImageDecoder::decode(__DIR__ . '/Fixture/tiles-square.heic', 'image/heic', [2100, 2100])->getImageWidth();
            // ImageMagick 6 does not pass the limit to libheif.
            self::assertSame(2100, $width);
        } catch (ImageProcessingException $exception) {
            self::assertStringContainsString('Security limit exceeded', $exception->getMessage());
        } finally {
            \Imagick::setResourceLimit(\Imagick::RESOURCETYPE_WIDTH, $limit);
        }
    }

    #[DataProvider('formats')]
    public function testLeavesNoMetadata(string $format): void
    {
        $content = ImageSample::withMetadata(ImageSample::quadrants(), $format);
        self::assertStringContainsString(ImageSample::SECRET, $content);
        $profile = $this->profile(['formats' => self::FORMATS, 'variants' => ['small' => ['width' => 32]]]);

        $stored = $this->store($profile, $content);
        new LocalImageVariants($profile)->make($stored->path);

        $files = $this->files();
        self::assertCount(5, $files);
        foreach ($files as $file) {
            self::assertDoesNotMatchRegularExpression('/SECRET|Exif|EXIF|eXIf|tEXt|iTXt|zTXt|xmpmeta|ICC_PROFILE|iCCP/', $this->read($file), $file);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function formats(): iterable
    {
        foreach (self::FORMATS as $format) {
            yield $format => [$format];
        }
    }

    public function testTransparencyBecomesWhiteOnlyInJpeg(): void
    {
        $image = new \Imagick();
        $image->newImage(40, 40, 'transparent');
        $image->setImageBackgroundColor('black');
        $draw = new \ImagickDraw();
        $draw->setFillColor('rgba(0, 0, 255, 0.5)');
        $draw->rectangle(20, 0, 39, 39);
        $image->drawImage($draw);
        $content = ImageSample::encode($image, 'png32');
        self::assertStringContainsString('bKGD', $content);
        $profile = $this->profile(['formats' => self::FORMATS, 'variants' => ['small' => ['width' => 20]]]);

        $stored = $this->store($profile, $content);
        new LocalImageVariants($profile)->make($stored->path);

        self::assertSame('png', $stored->extension);
        $this->assertColor($this->store($this->profile(['format' => 'jpeg']), $content)->path, 5, 20, [255, 255, 255], 1.0);
        foreach (self::FORMATS as $format) {
            $path = $stored->pathWithoutExtension . '_small.' . ImageFormat::from($format)->extension();
            if ('jpeg' === $format) {
                $this->assertColor($path, 4, 10, [255, 255, 255], 1.0);
                $this->assertColor($path, 15, 10, [127, 127, 255], 1.0);
            } else {
                $this->assertColor($path, 4, 10, null, 0.0);
                $this->assertColor($path, 15, 10, [0, 0, 255], 0.5);
            }
        }
    }

    #[DataProvider('images')]
    public function testKeepsTheColors(string $content): void
    {
        $profile = $this->profile(['formats' => ['png'], 'variants' => ['small' => ['width' => 32]]]);

        $stored = $this->store($profile, $content);
        new LocalImageVariants($profile)->make($stored->path);

        $this->assertQuadrants($stored->path, ImageSample::WIDTH, ImageSample::HEIGHT);
        $this->assertQuadrants($stored->pathWithoutExtension . '_small.png', 32, 16);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function images(): iterable
    {
        $contents = [
            'palette' => ImageSample::encode(ImageSample::quadrants(), 'png8'),
            '16 bits' => ImageSample::encode(ImageSample::quadrants(), 'png48'),
        ];

        $cmyk = ImageSample::quadrants();
        $cmyk->transformImageColorspace(\Imagick::COLORSPACE_CMYK);
        $contents['CMYK'] = ImageSample::encode($cmyk, 'jpeg');

        $segment = "\xFF\xE2\0\x18ICC_PROFILE\0\1\1damaged!";
        $contents['damaged profile'] = \substr_replace(ImageSample::encode(ImageSample::quadrants(), 'jpeg'), $segment, 2, 0);

        foreach (['display-p3', 'adobe-rgb'] as $profile) {
            foreach (self::FORMATS as $format) {
                $image = ImageSample::quadrants();
                $image->profileImage('icc', new Filesystem()->readFile(ImageResources::SRGB_PROFILE));
                $image->profileImage('icc', self::fixture($profile . '.icc'));
                $contents[$profile . ' ' . $format] = ImageSample::encode($image, $format);
            }
        }

        foreach ($contents as $name => $content) {
            yield $name => [$content];
        }
    }

    public function testKeepsAGreyscaleImageGrey(): void
    {
        $image = new \Imagick();
        $image->newImage(20, 20, 'rgb(100, 100, 100)');
        $image->transformImageColorspace(\Imagick::COLORSPACE_GRAY);

        foreach (['jpeg', 'png'] as $format) {
            $this->assertColor($this->store($this->profile(), ImageSample::encode($image, $format))->path, 10, 10, [100, 100, 100], 1.0);
        }
    }

    /**
     * ImageMagick writes the orientation it remembers into AVIF, where viewers would turn it once more.
     */
    #[DataProvider('formats')]
    public function testWritesATurnedPhotoInEveryFormat(string $format): void
    {
        $output = ImageFormat::from($format);
        $stored = $this->store($this->profile(['format' => $format]), ImageSample::oriented('jpeg', 6));
        $path = $this->directory . '/' . $stored->path;

        self::assertSame($output->mimeType(), \mime_content_type($path));
        self::assertSame([ImageSample::WIDTH, ImageSample::HEIGHT], ImageDimensions::displayed($path, $output->mimeType()));
        $this->assertQuadrants($stored->path, ImageSample::WIDTH, ImageSample::HEIGHT);
        self::assertSame(ImageFormat::Png === $output, new \Imagick($path)->getImageAlphaChannel());
    }

    #[DataProvider('lossyFormats')]
    public function testUsesTheQuality(string $format): void
    {
        if ('webp' === $format && \Imagick::getVersion()['versionNumber'] < 0x700) {
            self::markTestSkipped('ImageMagick 6.9.12 ignores the quality of WebP.');
        }

        $sizes = [];
        foreach ([10, 60, 100] as $quality) {
            $sizes[] = $this->store($this->profile(['format' => $format, 'quality' => [$format => $quality]]), $this->noise())->size;
        }

        self::assertGreaterThan(1.5 * $sizes[0], $sizes[1]);
        self::assertGreaterThan(1.5 * $sizes[1], $sizes[2]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function lossyFormats(): iterable
    {
        yield 'jpeg' => ['jpeg'];
        yield 'webp' => ['webp'];
        yield 'avif' => ['avif'];
    }

    public function testWebpOfTheHighestQualityIsLossless(): void
    {
        $stored = $this->store($this->profile(['format' => 'webp', 'quality' => ['webp' => 100]]), $this->noise());

        // The lossy one is "VP8 " or "VP8X".
        self::assertSame('VP8L', \substr($this->read($stored->path), 12, 4));
    }

    public function testWritesEveryPngInFullColor(): void
    {
        $grey = new \Imagick();
        $grey->newImage(20, 10, 'rgb(100, 100, 100)');

        $content = $this->read($this->store($this->profile(), ImageSample::encode($grey, 'png'))->path);

        // The depth and the type of colours, 6 is red, green, blue and alpha.
        self::assertSame("\x08\x06", \substr($content, 24, 2));
    }

    public function testWritesEightBitsForEachColor(): void
    {
        $stored = $this->store($this->profile(['format' => 'avif']), ImageSample::encode(ImageSample::quadrants(), 'png48'));

        self::assertSame(8, new \Imagick($this->directory . '/' . $stored->path)->getImageDepth());
    }

    #[DataProvider('damagedImages')]
    public function testRefusesADamagedImage(string $content): void
    {
        $upload = new LocalUpload($this->profile());
        $file = $upload->accept(UploadSource::base64(\base64_encode($content)));
        $limit = \Imagick::getResourceLimit(\Imagick::RESOURCETYPE_WIDTH);

        try {
            $upload->store($file);
            self::fail('The image was stored.');
        } catch (UnreadableImageException $exception) {
            self::assertNotNull($exception->reason);
            self::assertNull($exception->getPrevious());
        }

        self::assertSame([], $this->files());
        self::assertSame($limit, \Imagick::getResourceLimit(\Imagick::RESOURCETYPE_WIDTH));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function damagedImages(): iterable
    {
        foreach (self::FORMATS as $format) {
            $noise = new \Imagick();
            $noise->newPseudoImage(80, 60, 'plasma:red-blue');
            $content = ImageSample::encode($noise, $format);
            // Without its scan a JPEG has the dimensions and nothing to decode, the others miss a half of the data.
            $length = 'jpeg' === $format ? (int) \strpos($content, "\xFF\xDA") : \intdiv(\strlen($content), 2);
            yield $format => [\substr($content, 0, $length)];
        }
    }

    public function testDecodesOnlyTheGivenType(): void
    {
        new Filesystem()->dumpFile($this->directory . '/image.jpg', '<svg xmlns="http://www.w3.org/2000/svg" width="30" height="20"/>');

        $this->expectException(UnreadableImageException::class);

        ImageDecoder::decode($this->directory . '/image.jpg', 'image/jpeg', [30, 20]);
    }

    public function testRefusesDataLargerThanTheHeaderSaid(): void
    {
        new Filesystem()->dumpFile($this->directory . '/image.png', ImageSample::encode(ImageSample::quadrants(65, 20), 'png'));

        $this->expectException(UnreadableImageException::class);

        ImageDecoder::decode($this->directory . '/image.png', 'image/png', [30, 20]);
    }

    /**
     * What works is remembered for the whole process.
     */
    #[RunInSeparateProcess]
    public function testReportsATypeTheServerCannotRead(): void
    {
        \Imagick::setResourceLimit(\Imagick::RESOURCETYPE_WIDTH, 1);

        $this->expectException(ImageProcessingException::class);
        $this->expectExceptionMessage('ImageMagick cannot read image/heic on this server.');

        new ImageProcessor([])->assertSupports(['image/heic'], []);
    }

    public function testUsesTheFirstFrameOfAnAnimation(): void
    {
        $content = self::fixture('animation.webp');
        self::assertStringContainsString('ANIM', $content);

        $this->assertQuadrants($this->store($this->profile(), $content)->path, ImageSample::WIDTH, ImageSample::HEIGHT);
    }

    /**
     * @param array<string, mixed> $image
     * @param array<string, string> $expected dimensions by the suffix of the file
     */
    #[DataProvider('variants')]
    public function testMakesTheConfiguredVariants(array $image, int $width, int $height, array $expected): void
    {
        $profile = $this->profile($image);
        $stored = $this->store($profile, ImageSample::encode(ImageSample::quadrants($width, $height), 'jpeg'));
        $variants = new LocalImageVariants($profile);
        $variants->make($stored->path);

        $storedImage = $variants->find($stored->path);
        self::assertNotNull($storedImage);
        $found = [];
        foreach ($storedImage->variants as $variant) {
            $found[\substr($variant->path, \strlen($stored->pathWithoutExtension))] = $variant->width . 'x' . $variant->height;
            self::assertSame([$variant->width, $variant->height], $this->dimensions($variant->path));
        }
        self::assertSame($expected, $found);
        self::assertCount(\count($expected) + 1, $this->files());
        new LocalUpload($profile)->delete($stored->path);
        self::assertSame([], $this->files());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, int, int, array<string, string>}>
     */
    public static function variants(): iterable
    {
        $scaled = ['variants' => ['list' => ['width' => 50, 'scales' => [1, 2]]]];
        yield 'both scales' => [$scaled, 100, 60, ['_list.jpg' => '50x30', '_list@2x.jpg' => '100x60']];
        yield 'too narrow for the double' => [$scaled, 99, 60, ['_list.jpg' => '50x30']];
        yield 'smaller than the variant' => [$scaled, 40, 20, ['_list.jpg' => '40x20']];
        yield 'extremely wide' => [['variants' => ['list' => ['width' => 10]]], 400, 2, ['_list.jpg' => '10x1']];
        yield 'numeric name' => [['variants' => ['500' => ['width' => 10]]], 400, 200, ['_500.jpg' => '10x5']];

        $box = ['variants' => ['box' => ['width' => 40, 'height' => 40, 'scales' => [1, 2]]]];
        yield 'wide in a box' => [$box, 160, 40, ['_box.jpg' => '40x10', '_box@2x.jpg' => '80x20']];
        yield 'tall in a box' => [$box, 40, 160, ['_box.jpg' => '10x40', '_box@2x.jpg' => '20x80']];
        yield 'smaller than the box' => [$box, 30, 20, ['_box.jpg' => '30x20']];
        yield 'height only' => [['variants' => ['row' => ['height' => 20]]], 60, 40, ['_row.jpg' => '30x20']];

        $srcset = [
            'variant_path' => '{path}-{variant}',
            'formats' => ['webp'],
            'skip_full_size' => true,
            'variants' => ['w40' => ['width' => 40], 'w80' => ['width' => 80], 'w120' => ['width' => 120]],
        ];
        yield 'not narrower than the original' => [$srcset, 80, 40, ['-w40.webp' => '40x20']];

        yield 'a format given twice' => [['formats' => ['original', 'jpeg', 'webp'], 'variants' => ['small' => ['width' => 20]]], 40, 20, ['_small.jpg' => '20x10', '_small.webp' => '20x10']];
        yield 'formats of its own' => [['formats' => ['webp'], 'variants' => ['a' => ['width' => 20], 'b' => ['width' => 10, 'formats' => ['png']]]], 40, 20, ['_a.webp' => '20x10', '_b.png' => '10x5']];
    }

    public function testStoresFullSizeFormatsNextToTheOriginal(): void
    {
        $profile = $this->profile([
            'format' => 'jpeg',
            'max_width' => 40,
            'variant_path' => '{folder}/{variant}',
            'formats' => ['jpeg', 'webp', 'avif'],
            'variants' => ['original' => ['formats' => ['webp', 'avif']], 'list' => ['width' => 20]],
        ], '{hash}/original');

        $stored = $this->store($profile, ImageSample::encode(ImageSample::quadrants(), 'png'));
        $variants = new LocalImageVariants($profile);
        $variants->make($stored->path);

        $folder = \dirname($stored->path);
        self::assertSame($folder . '/original.jpg', $stored->path);
        self::assertSame(
            [$folder . '/original.webp', $folder . '/original.avif', $folder . '/list.jpg', $folder . '/list.webp', $folder . '/list.avif'],
            $this->paths($variants->find($stored->path)->variants ?? []),
        );
        self::assertSame([40, 20], $this->dimensions($folder . '/original.webp'));

        new LocalUpload($profile)->delete($stored->path);
        self::assertSame([], $this->files());
    }

    public function testConvertsTheOriginalToOneFormat(): void
    {
        $profile = $this->profile(['format' => 'webp', 'max_height' => 16], '{slug}-{hash:12}');

        $stored = $this->store($profile, ImageSample::encode(ImageSample::quadrants(), 'jpeg'), 'My photo.jpg');

        self::assertMatchesRegularExpression('/\Amy-photo-[0-9a-f]{12}\.webp\z/', $stored->path);
        self::assertSame('image/webp', $stored->mimeType);
        $this->assertQuadrants($stored->path, 32, 16);
    }

    public function testKeepsTheOriginalUntouchedOnRequest(): void
    {
        $content = ImageSample::oriented('jpeg', 6);
        $profile = $this->profile(['keep_original' => true, 'variants' => ['thumb' => ['width' => 32]]]);

        $stored = $this->store($profile, $content);
        $variants = new LocalImageVariants($profile);
        $variants->make($stored->path);

        self::assertSame($content, $this->read($stored->path));
        $image = $variants->find($stored->path);
        self::assertSame([ImageSample::WIDTH, ImageSample::HEIGHT], [$image?->width, $image?->height]);
        $this->assertQuadrants($stored->pathWithoutExtension . '_thumb.jpg', 32, 16);
    }

    public function testADocumentInTheSameProfileIsOnlyStored(): void
    {
        $profile = $this->profile(['variants' => ['thumb' => ['width' => 20]]], '{recordId}');
        $variants = new LocalImageVariants($profile);

        $stored = $this->store($profile, self::PDF, values: ['recordId' => '5_thumb']);
        $variants->make($stored->path);

        self::assertSame('5_thumb.pdf', $stored->path);
        self::assertSame(self::PDF, $this->read($stored->path));
        self::assertNull($variants->find($stored->path));
        new LocalUpload($profile)->delete($stored->path);
        self::assertSame([], $this->files());
    }

    public function testMakesOnlyWhatIsMissing(): void
    {
        $profile = $this->profile(['formats' => ['jpeg', 'webp'], 'variants' => ['small' => ['width' => 20]]]);
        $variants = new LocalImageVariants($profile);
        $stored = $this->storeQuadrants($profile);
        $variants->make($stored->path);
        $jpeg = $stored->pathWithoutExtension . '_small.jpg';
        new Filesystem()->dumpFile($this->directory . '/' . $jpeg, 'kept');
        new Filesystem()->remove($this->directory . '/' . $stored->pathWithoutExtension . '_small.webp');

        $variants->make($stored->path);
        self::assertSame('kept', $this->read($jpeg));
        self::assertSame([20, 10], $this->dimensions($stored->pathWithoutExtension . '_small.webp'));

        $variants->make($stored->path, overwrite: true);
        self::assertSame([20, 10], $this->dimensions($jpeg));
    }

    public function testAFailedVariantDoesNotStopTheOthers(): void
    {
        $profile = $this->profile(['formats' => ['webp', 'jpeg'], 'variants' => ['full' => [], 'small' => ['width' => 20]]]);
        $variants = new LocalImageVariants($profile);
        // WebP ends at 16,383 pixels.
        $stored = $this->store($profile, ImageSample::encode(ImageSample::quadrants(16_400, 2), 'png'));
        $path = $stored->pathWithoutExtension;

        try {
            $variants->make($stored->path);
            self::fail('Nothing failed.');
        } catch (ImageVariantsException $exception) {
            self::assertSame([$path . '_full.webp'], \array_keys($exception->failures));
            self::assertInstanceOf(ImageProcessingException::class, $exception->getPrevious());
            self::assertNull($exception->getPrevious()->getPrevious());
        }

        self::assertSame([$path . '_full.jpg', $path . '_small.webp', $path . '_small.jpg'], $this->paths($variants->find($stored->path)->variants ?? []));
    }

    public function testReportsAnOriginalThatCannotBeUsed(): void
    {
        $profile = $this->profile(['variants' => ['small' => ['width' => 20]]]);
        $variants = new LocalImageVariants($profile);
        new Filesystem()->dumpFile($this->directory . '/large.png', ImageSample::encode(ImageSample::quadrants(2000, 1000), 'png'));
        new Filesystem()->dumpFile($this->directory . '/cut.jpg', "\xFF\xD8\xFF\xE0\0\x10JFIF");

        self::assertNull($variants->find('missing.jpg'));
        self::assertNull($variants->find('cut.jpg'));
        foreach (['missing.jpg' => StoredFileNotFoundException::class, 'cut.jpg' => UnreadableImageException::class, 'large.png' => TooManyPixelsException::class, '../a.jpg' => InvalidUploadPathException::class] as $path => $expected) {
            try {
                $variants->make($path);
                self::fail('The variants were made.');
            } catch (\Throwable $exception) {
                self::assertSame($expected, $exception::class);
            }
        }
    }

    public function testRefusesToReadAndWriteThroughASymlink(): void
    {
        $profile = $this->profile(['variants' => ['small' => ['width' => 20]]]);
        $variants = new LocalImageVariants($profile);
        $stored = $this->storeQuadrants($profile);
        $outside = $this->directory . '_outside.jpg';
        \symlink($outside, $this->directory . '/' . $stored->pathWithoutExtension . '_small.jpg');
        \symlink(__DIR__ . '/Fixture/image.jpg', $this->directory . '/link.jpg');

        try {
            $variants->make($stored->path, overwrite: true);
            self::fail('The variant was written.');
        } catch (ImageVariantsException) {
            self::assertFileDoesNotExist($outside);
        }

        $this->expectException(InvalidUploadPathException::class);
        $variants->find('link.jpg');
    }

    public function testDeletesTheVariantsOfOneOriginalOnly(): void
    {
        $image = ['formats' => ['jpeg', 'webp'], 'variants' => ['small' => ['width' => 20, 'scales' => [1, 2]], 'old' => ['width' => 10]]];
        $profile = $this->profile($image, '{recordId}');
        foreach (['photo-1', 'photo-10', 'photo'] as $recordId) {
            new LocalImageVariants($profile)->make($this->storeQuadrants($profile, ['recordId' => $recordId])->path);
        }
        self::assertCount(21, $this->files());

        // Another configuration than the one that made them: the formats and scales do not matter, the names do.
        $changed = $this->profile(['variants' => ['small' => ['width' => 20]]], '{recordId}');
        new LocalUpload($changed)->delete('photo-1.jpg');

        self::assertSame(['photo-1_old.jpg', 'photo-1_old.webp'], $this->files('photo-1_*'));
        self::assertCount(7, [...$this->files('photo-10.*'), ...$this->files('photo-10_*')]);
        self::assertCount(7, [...$this->files('photo.*'), ...$this->files('photo_*')]);

        new LocalUpload($profile)->delete('photo-1.jpg');
        self::assertCount(14, $this->files());
    }

    /**
     * @param array<string, mixed> $image
     */
    #[DataProvider('ambiguousNames')]
    public function testRefusesAnOriginalNamedLikeAVariant(array $image, string $recordId): void
    {
        $profile = $this->profile($image, '{recordId}');

        $this->storeQuadrants($profile, ['recordId' => 'photo']);
        $this->expectException(InvalidUploadPathException::class);
        $this->storeQuadrants($profile, ['recordId' => $recordId]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function ambiguousNames(): iterable
    {
        yield 'a variant of photo' => [['variants' => ['thumb' => ['width' => 20]]], 'photo_thumb'];
        yield 'its variant "a" would be "b_a" of photo' => [['variants' => ['a' => ['width' => 20], 'b_a' => ['width' => 10]]], 'photo_b'];
    }

    public function testRefusesASecondImageWithTheSameVariants(): void
    {
        $profile = $this->profile(['formats' => ['jpeg'], 'variants' => ['thumb' => ['width' => 20]]], '{recordId}');
        $upload = new LocalUpload($profile);
        $stored = $this->storeQuadrants($profile, ['recordId' => 5]);
        new LocalImageVariants($profile)->make($stored->path);
        // A document has no variants to share.
        $this->store($profile, self::PDF, values: ['recordId' => 5]);
        $png = ImageSample::encode(ImageSample::quadrants(), 'png');

        try {
            $this->store($profile, $png, values: ['recordId' => 5]);
            self::fail('The image was stored.');
        } catch (FileAlreadyExistsException) {
            self::assertSame(['5.jpg', '5.pdf', '5_thumb.jpg'], $this->files());
        }

        $upload->delete('5.jpg');
        self::assertSame('5.png', $this->store($profile, $png, values: ['recordId' => 5])->path);

        // The variant belongs to the image that is there, whatever happened to the other one.
        new LocalImageVariants($profile)->make('5.png');
        $upload->delete('5.jpg');
        self::assertSame(['5.pdf', '5.png', '5_thumb.jpg'], $this->files());
    }

    public function testRefusesToMakeVariantsOfAVariant(): void
    {
        $profile = $this->profile(['variants' => ['thumb' => ['width' => 20]]]);
        $stored = $this->storeQuadrants($profile);
        new LocalImageVariants($profile)->make($stored->path);

        $this->expectException(InvalidUploadPathException::class);
        new LocalImageVariants($profile)->make($stored->pathWithoutExtension . '_thumb.jpg');
    }

    public function testConcurrentWorkersLeaveCompleteFiles(): void
    {
        $image = ['variants' => ['large' => ['width' => 600]]];
        $profile = $this->profile($image);
        $stored = $this->store($profile, $this->noise());
        new LocalImageVariants($profile)->make($stored->path);
        $path = $stored->pathWithoutExtension . '_large.jpg';
        $expected = $this->read($path);

        $workers = [$this->worker($image, $stored->path, 15), $this->worker($image, $stored->path, 15)];
        $reads = 0;
        while (\array_any($workers, static fn (mixed $worker): bool => \proc_get_status($worker[0])['running'])) {
            self::assertSame($expected, $this->read($path));
            ++$reads;
        }

        foreach ($workers as [$process, $output]) {
            self::assertSame(\str_repeat('.', 15), \stream_get_contents($output));
            \proc_close($process);
        }
        self::assertGreaterThan(10, $reads);
        self::assertCount(2, $this->files());
    }

    public function testAWorkerLeavesNothingAfterADeletedOriginal(): void
    {
        $image = ['formats' => self::FORMATS, 'variants' => ['large' => ['width' => 600], 'small' => ['width' => 300]]];
        $profile = $this->profile($image);
        $stored = $this->store($profile, $this->noise());

        [$process, $output] = $this->worker($image, $stored->path, 1000);
        self::assertSame('.', \fread($output, 1));
        new LocalUpload($profile)->delete($stored->path);

        self::assertStringEndsWith('deleted', (string) \stream_get_contents($output));
        \proc_close($process);
        self::assertSame([], $this->files());
    }

    public function testRestoresTheLimitsOfImageMagick(): void
    {
        $limits = static fn (): array => [
            \Imagick::getResourceLimit(\Imagick::RESOURCETYPE_WIDTH),
            \Imagick::getResourceLimit(\Imagick::RESOURCETYPE_HEIGHT),
        ];
        $before = $limits();

        $this->storeQuadrants($this->profile());

        self::assertSame($before, $limits());
    }

    /**
     * @param array<string, mixed> $image
     */
    private function profile(array $image = [], string $path = '{hash}'): UploadProfile
    {
        return ProfileFactory::create($this->config($image, $path));
    }

    /**
     * @param array<string, mixed> $image
     *
     * @return array<string, mixed>
     */
    private function config(array $image, string $path): array
    {
        return [
            'max_size' => '5M',
            'mime_types' => ['image/jpeg', 'image/png', 'image/webp', 'image/avif', 'image/heic', 'application/pdf'],
            'max_pixels' => isset($image['max_width']) ? 13_000_000 : 1_000_000,
            'directory' => $this->directory,
            'path' => $path,
            'image' => $image,
        ];
    }

    /**
     * @param array<string, int|string> $values
     */
    private function store(UploadProfile $profile, string $content, ?string $originalName = null, array $values = []): StoredFile
    {
        $upload = new LocalUpload($profile);

        return $upload->store($upload->accept(UploadSource::base64(\base64_encode($content), $originalName)), $values);
    }

    /**
     * @param array<string, int|string> $values
     */
    private function storeQuadrants(UploadProfile $profile, array $values = []): StoredFile
    {
        return $this->store($profile, ImageSample::encode(ImageSample::quadrants(), 'jpeg'), values: $values);
    }

    private function noise(): string
    {
        $image = new \Imagick();
        $image->newPseudoImage(800, 600, 'plasma:red-blue');

        return ImageSample::encode($image, 'jpeg');
    }

    /**
     * @param array<string, mixed> $image
     *
     * @return array{resource, resource}
     */
    private function worker(array $image, string $path, int $count): array
    {
        $config = \json_encode($this->config($image, '{hash}'), \JSON_THROW_ON_ERROR);
        $process = \proc_open([\PHP_BINARY, __DIR__ . '/Fixture/make_concurrently.php', $config, $path, (string) $count], [1 => ['pipe', 'w']], $pipes);
        \assert(\is_resource($process));

        return [$process, $pipes[1]];
    }

    private static function fixture(string $name): string
    {
        return new Filesystem()->readFile(__DIR__ . '/Fixture/' . $name);
    }

    private function read(string $path): string
    {
        return new Filesystem()->readFile($this->directory . '/' . $path);
    }

    /**
     * @return list<string>
     */
    private function files(string $pattern = '*'): array
    {
        $files = \array_filter([...\glob($this->directory . '/' . $pattern) ?: [], ...\glob($this->directory . '/*/' . $pattern) ?: []], \is_file(...));

        return \array_values(\array_map(fn (string $file): string => \substr($file, \strlen($this->directory) + 1), $files));
    }

    /**
     * @param list<ImageVariant> $variants
     *
     * @return list<string>
     */
    private function paths(array $variants): array
    {
        return \array_map(static fn (ImageVariant $variant): string => $variant->path, $variants);
    }

    /**
     * @return array{int, int}
     */
    private function dimensions(string $path): array
    {
        $image = new \Imagick($this->directory . '/' . $path);

        return [$image->getImageWidth(), $image->getImageHeight()];
    }

    private function assertQuadrants(string $path, int $width, int $height): void
    {
        self::assertSame([$width, $height], $this->dimensions($path));
        foreach (ImageSample::COLORS as $index => $color) {
            $x = \intdiv($width, 4) + $index % 2 * \intdiv($width, 2);
            $y = \intdiv($height, 4) + \intdiv($index, 2) * \intdiv($height, 2);
            $this->assertColor($path, $x, $y, $color, 1.0);
        }
    }

    /**
     * @param array{int, int, int}|null $expected
     */
    private function assertColor(string $path, int $x, int $y, ?array $expected, float $opacity): void
    {
        $image = new \Imagick($this->directory . '/' . $path);
        // ImageMagick 6 leaves AVIF in YCbCr.
        if (\Imagick::COLORSPACE_YCBCR === $image->getImageColorspace()) {
            $image->transformImageColorspace(\Imagick::COLORSPACE_SRGB);
        }
        $pixel = $image->getImagePixelColor($x, $y);
        $message = $path . ' ' . $pixel->getColorAsString();

        // ImageMagick 6 returns any number for an image without an alpha channel.
        $actualOpacity = $image->getImageAlphaChannel() ? $pixel->getColorValue(\Imagick::COLOR_ALPHA) : 1.0;
        self::assertEqualsWithDelta($opacity, $actualOpacity, 0.02, $message);
        foreach ($expected ?? [] as $index => $value) {
            $channel = [\Imagick::COLOR_RED, \Imagick::COLOR_GREEN, \Imagick::COLOR_BLUE][$index];
            self::assertEqualsWithDelta($value, 255 * $pixel->getColorValue($channel), 7, $message);
        }
    }
}
