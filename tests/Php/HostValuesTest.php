<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use TlaPhp\Php\Run\Obj;
use TlaPhp\Php\Run\Pictures;

/** The pictures of GD, which the host draws and an application keeps as a value: they are what GD alone makes. */
final class HostValuesTest extends TestCase
{
    /** @return iterable<string, array{\Closure}> */
    public static function providePictures(): iterable
    {
        yield 'transparent, thick lines and a smaller copy' => [static function (\Closure $gd): array {
            $picture = $gd('imagecreatetruecolor', 20, 10);
            $red = $gd('imagecolorallocatealpha', $picture, 255, 0, 0, 60);
            $gd('imagealphablending', $picture, false);
            $gd('imagesavealpha', $picture, true);
            $gd('imagefilledrectangle', $picture, 2, 2, 9, 8, $red);
            $gd('imagesetthickness', $picture, 3);
            $gd('imageline', $picture, 0, 0, 19, 9, 255);
            $small = $gd('imagescale', $picture, 8, 4);
            $gd('imagepng', $small);
            return [$gd('imagesx', $small), $gd('imagecolorat', $picture, 3, 3)];
        }];
        yield 'JPEG with a resolution' => [static function (\Closure $gd): int {
            $picture = $gd('imagecreatetruecolor', 9, 9);
            $gd('imagefill', $picture, 0, 0, 0x336699);
            $gd('imageinterlace', $picture, true);
            $gd('imageresolution', $picture, 300, 300);
            $gd('imagejpeg', $picture, null, 80);
            return $gd('imagesy', $picture);
        }];
        yield 'a filter, and turned' => [static function (\Closure $gd): int {
            $picture = $gd('imagecreatetruecolor', 9, 5);
            $gd('imagefilter', $picture, IMG_FILTER_BRIGHTNESS, 40);
            $gd('imagepng', $picture);
            return $gd('imagesx', $gd('imagerotate', $picture, 90, 0));
        }];
    }

    #[DataProvider('providePictures')]
    #[RequiresPhpExtension('gd')]
    public function testDrawsWhatGdDraws(\Closure $draw): void
    {
        $shown = '';
        $write = static function (mixed $target, string $bytes) use (&$shown): bool {
            $shown .= $bytes;
            return true;
        };
        $given = $draw(static fn (string $name, mixed ...$args) => Pictures::call($name, $args, static fn () => false, $write));
        ob_start();
        $expected = $draw(static fn (string $name, mixed ...$args) => $name(...$args));
        $bytes = (string) ob_get_clean();

        self::assertSame($expected, $given);
        self::assertNotSame('', $bytes);
        self::assertSame(md5($bytes), md5($shown));
    }

    /** Two states of a process hold the same object until one of them is copied: what is drawn on the copy stays there. */
    #[RequiresPhpExtension('gd')]
    public function testAPictureIsAValue(): void
    {
        $call = static fn (string $name, mixed ...$args) => Pictures::call($name, $args, static fn () => false, static fn () => true);
        $first = $call('imagecreatetruecolor', 3, 3);
        self::assertInstanceOf(Obj::class, $first);
        $second = clone $first;
        $call('imagesetpixel', $second, 1, 1, 0xFF0000);

        self::assertSame([0, 0xFF0000], [$call('imagecolorat', $first, 1, 1), $call('imagecolorat', $second, 1, 1)]);
    }
}
