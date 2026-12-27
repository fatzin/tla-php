<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/**
 * The pictures of GD. The host draws them, and between two calls a picture is only its bytes
 * and how it is drawn on, so that the copies of it in many states share nothing.
 */
final class Pictures
{
    private const string FUNCTIONS = 'imagecreatetruecolor imagecreatefromstring imagesx imagesy imageistruecolor imagepalettetotruecolor imagetruecolortopalette imagecolorallocate imagecolorallocatealpha imagecolorat imagecolorsforindex imagecolorstotal imagecolortransparent imagecolorclosest imagecolorclosestalpha imagecolorexact imagecolorexactalpha imagecolorresolve imagecolorresolvealpha imagecolordeallocate imagecolorset imagefill imagefilltoborder imagefilledrectangle imagerectangle imagefilledellipse imageellipse imagefilledpolygon imagepolygon imageopenpolygon imageline imagedashedline imagearc imagefilledarc imagesetpixel imagestring imagestringup imagechar imagecharup imagefontwidth imagefontheight imagecopy imagecopymerge imagecopymergegray imagecopyresampled imagecopyresized imagescale imagerotate imageflip imagecrop imagecropauto imagefilter imageconvolution imagegammacorrect imagepalettecopy imageaffine imagelayereffect imagegetclip imagesetclip imageantialias imagedestroy';
    /** What the bytes of a picture do not say, and how to ask for it. */
    private const array SETTINGS = ['imagealphablending', 'imagesavealpha', 'imageinterlace', 'imagesetthickness', 'imageresolution'];
    private const array READING = ['imagecreatefrompng', 'imagecreatefromjpeg', 'imagecreatefromgif', 'imagecreatefromwebp', 'imagecreatefromavif', 'imagecreatefrombmp'];
    private const array WRITING = ['imagepng', 'imagejpeg', 'imagegif', 'imagewebp', 'imageavif', 'imagebmp'];

    /** @return list<string> */
    public static function getFunctions(): array
    {
        return [...explode(' ', self::FUNCTIONS), ...self::SETTINGS, ...self::READING, ...self::WRITING];
    }

    /**
     * @param list<mixed> $args
     * @param \Closure(string): (string|false) $read the bytes of a file of the program
     * @param \Closure(mixed, string): bool $write puts bytes in a file of the program, or shows them without one
     */
    public static function call(string $name, array $args, \Closure $read, \Closure $write): mixed
    {
        if ($name === 'imagesetclip' || $name === 'imagelayereffect' || $name === 'imageantialias') {
            return true; // seen on a drawing only, which nobody compares
        }
        if (in_array($name, self::READING, true)) {
            $bytes = $read((string) $args[0]);
            return $bytes === false ? false : self::keep(@imagecreatefromstring($bytes));
        }
        [$given, $pictures] = [$args, []];
        foreach ($args as $key => $arg) {
            if ($arg instanceof Obj && $arg->class === 'GdImage') {
                $args[$key] = $pictures[$key] = self::draw($arg);
            }
        }
        $first = array_key_first($pictures);
        if (in_array($name, self::WRITING, true) && $first !== null) {
            $target = $args[1] ?? null;
            $args[1] = null;
            ob_start();
            try {
                $isDone = $name(...$args);
            } finally {
                $bytes = (string) ob_get_clean();
            }
            return $isDone && $write($target, $bytes);
        }
        if (in_array($name, self::SETTINGS, true) && $first !== null) {
            /** @var Obj $picture */
            $picture = $given[$first];
            $rest = array_slice($args, 1);
            if ($rest !== [] && $rest !== [null]) {
                $picture->props['set_'] = [...$picture->props['set_'], $name => $rest];
            }
            return $name(...$args);
        }
        $result = $name(...$args);
        foreach ($pictures as $key => $picture) {
            $given[$key]->props['bytes_'] = self::write($picture);
        }
        return $result instanceof \GdImage ? self::keep($result) : $result;
    }

    private static function keep(\GdImage|false $picture): Obj|false
    {
        return $picture === false ? false : new Obj('GdImage', ['bytes_' => self::write($picture), 'set_' => []]);
    }

    private static function write(\GdImage $picture): string
    {
        imagesavealpha($picture, true);
        ob_start();
        imagepng($picture, null, 1);
        return (string) ob_get_clean();
    }

    private static function draw(Obj $object): \GdImage
    {
        $picture = imagecreatefromstring($object->props['bytes_']);
        if ($picture === false) {
            throw new \LogicException('The bytes of a picture were lost');
        }
        // What was read back has the settings of a new one.
        foreach ($object->props['set_'] as $name => $rest) {
            $name($picture, ...$rest);
        }
        return $picture;
    }
}
