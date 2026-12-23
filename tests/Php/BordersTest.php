<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Php;

use PhpParser\Node\Stmt\ClassLike;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;
use TlaPhp\Php\Run\Program;

/**
 * Of a whole application only some classes are replaced. One that is named for that and whose model is in a file that
 * is not read would be the real one, with nobody told: the races on it would not be found.
 */
final class BordersTest extends TestCase
{
    public function testEveryClassAtTheBorderHasItsModelInAFileThatIsRead(): void
    {
        $about = new \ReflectionClass(Program::class);
        $borders = $about->getConstant('BORDERS');
        $modelled = $found = [];
        foreach (glob(Program::getStubDirectory() . '/*.php') ?: [] as $file) {
            $statements = (new ParserFactory())->createForNewestSupportedVersion()->parse((string) file_get_contents($file)) ?? [];
            $statements = (new NodeTraverser(new NameResolver()))->traverse($statements);
            foreach ((new NodeFinder())->findInstanceOf($statements, ClassLike::class) as $class) {
                $name = (string) $class->namespacedName;
                if ($name !== '' && !str_starts_with($name, 'TlaPhp\\') && preg_match($borders, $name) === 1) {
                    $modelled[$name] = true;
                    if (in_array(basename($file), $about->getConstant('PACKAGE_FREE'), true)) {
                        $found[$name] = true;
                    }
                }
            }
        }
        self::assertGreaterThan(40, count($modelled));
        self::assertSame([], array_keys(array_diff_key($modelled, $found)));
    }
}
