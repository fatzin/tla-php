<?php

declare(strict_types=1);

namespace TlaPhp\Tests\Config;

use PHPUnit\Framework\TestCase;
use TlaPhp\Config\ConfigParser;
use TlaPhp\Config\ConfigValue;
use TlaPhp\Config\ConfigValueKind;
use TlaPhp\Error\TlaConfigError;

final class ConfigParserTest extends TestCase
{
    public function testParsesSections(): void
    {
        $config = ConfigParser::parse((string) file_get_contents(__DIR__ . '/../fixtures/Counter.cfg'));
        self::assertSame('Spec', $config->specification);
        self::assertSame(['TypeOK'], $config->invariants);
        self::assertSame(['Terminates'], $config->properties);
        self::assertFalse($config->checkDeadlock);
        self::assertSame('Limit', $config->constants[0]->name);
        self::assertEquals(new ConfigValue(ConfigValueKind::Int, '3'), $config->constants[0]->value);
    }

    public function testParsesConstantValuesAndReplacements(): void
    {
        $config = ConfigParser::parse(<<<'CFG'
            CONSTANTS
              Procs = {p1, p2}
              Max = -2
              Name = "a"
              Flag = TRUE
              Pairs = {<<1, 2>>}
              Nat <- MyNat
              Hash = [Chain] NoHash
              Op <- [Inner] Def
            INIT Init
            NEXT Next
            INVARIANTS TypeOK Safe
            Other
            SYMMETRY Perms
            CFG);
        self::assertSame('Init', $config->init);
        self::assertSame('Next', $config->next);
        self::assertSame(['TypeOK', 'Safe', 'Other'], $config->invariants);
        self::assertSame('Perms', $config->symmetry);
        [$procs, $max, $name, $flag, $pairs, $nat, $hash, $op] = $config->constants;
        self::assertEquals(new ConfigValue(ConfigValueKind::Set, [
            new ConfigValue(ConfigValueKind::Model, 'p1'),
            new ConfigValue(ConfigValueKind::Model, 'p2'),
        ]), $procs->value);
        self::assertSame('-2', $max->value?->value);
        self::assertSame('a', $name->value?->value);
        self::assertTrue($flag->value?->value);
        self::assertSame(ConfigValueKind::Tuple, $pairs->value?->value[0]->kind ?? null);
        self::assertSame('MyNat', $nat->replacement);
        self::assertSame('Chain', $hash->module);
        self::assertSame(['Def', 'Inner'], [$op->replacement, $op->module]);
    }

    public function testRejectsUnknownSections(): void
    {
        $this->expectException(TlaConfigError::class);
        ConfigParser::parse('INVARIANT TypeOK 3');
    }
}
