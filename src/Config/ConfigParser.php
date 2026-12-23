<?php

declare(strict_types=1);

namespace TlaPhp\Config;

use TlaPhp\Error\TlaConfigError;
use TlaPhp\Error\TlaSyntaxError;
use TlaPhp\Syntax\Lexer;
use TlaPhp\Syntax\Token;
use TlaPhp\Syntax\TokenKind;

/** Parses a TLC model configuration file. */
final class ConfigParser
{
    private const array SINGLE = [
        'INIT' => 'init', 'NEXT' => 'next', 'SPECIFICATION' => 'specification',
        'SYMMETRY' => 'symmetry', 'VIEW' => 'view', 'ALIAS' => 'alias', 'POSTCONDITION' => 'postcondition',
    ];
    private const array LISTS = [
        'INVARIANT' => 'invariants', 'INVARIANTS' => 'invariants',
        'PROPERTY' => 'properties', 'PROPERTIES' => 'properties',
        'CONSTRAINT' => 'constraints', 'CONSTRAINTS' => 'constraints',
        'ACTION_CONSTRAINT' => 'actionConstraints', 'ACTION_CONSTRAINTS' => 'actionConstraints',
    ];
    private const array CONSTANT_KEYWORDS = ['CONSTANT', 'CONSTANTS'];

    /** @var list<Token> */
    private array $tokens;
    private int $position = 0;

    /** @param list<Token> $tokens */
    private function __construct(array $tokens)
    {
        $this->tokens = $tokens;
    }

    public static function parse(string $source, string $file = '<input>'): ModelConfig
    {
        try {
            $tokens = Lexer::tokenizeConfig($source, $file);
        } catch (TlaSyntaxError $error) {
            throw new TlaConfigError($error->getMessage());
        }
        return (new self($tokens))->parseConfig();
    }

    private function parseConfig(): ModelConfig
    {
        $config = new ModelConfig();
        while (!$this->peek()->is(TokenKind::Eof)) {
            $token = $this->advance();
            $word = $token->text;
            if (isset(self::SINGLE[$word]) && $this->isSectionWord($token)) {
                $property = self::SINGLE[$word];
                $config->{$property} = $this->expectName();
                continue;
            }
            if (isset(self::LISTS[$word]) && $this->isSectionWord($token)) {
                $property = self::LISTS[$word];
                while ($this->isName($this->peek())) {
                    $config->{$property}[] = $this->advance()->text;
                }
                continue;
            }
            if (in_array($word, self::CONSTANT_KEYWORDS, true)) {
                while ($this->isName($this->peek())) {
                    $config->constants[] = $this->parseConstant();
                }
                continue;
            }
            if ($word === 'CHECK_DEADLOCK') {
                $value = $this->advance();
                if (!$value->isKeyword('TRUE') && !$value->isKeyword('FALSE')) {
                    throw new TlaConfigError("CHECK_DEADLOCK takes TRUE or FALSE, found {$value->describe()}", $value->span);
                }
                $config->checkDeadlock = $value->text === 'TRUE';
                continue;
            }
            throw new TlaConfigError("Unexpected {$token->describe()}", $token->span);
        }
        return $config;
    }

    private function parseConstant(): ConstantOverride
    {
        $name = $this->advance();
        if ($this->accept('<-')) {
            $module = null;
            if ($this->accept('[')) {
                $module = $this->expectName();
                $this->expect(']');
            }
            return new ConstantOverride($name->text, null, $this->expectName(), $module);
        }
        $this->expect('=');
        $module = null;
        if ($this->accept('[')) {
            $module = $this->expectName();
            $this->expect(']');
        }
        return new ConstantOverride($name->text, $this->parseValue(), null, $module);
    }

    private function parseValue(): ConfigValue
    {
        $token = $this->advance();
        if ($token->isSymbol('-') && $this->peek()->is(TokenKind::Number)) {
            return new ConfigValue(ConfigValueKind::Int, '-' . $this->advance()->value);
        }
        if ($token->is(TokenKind::Number)) {
            if (str_contains($token->text, '.')) {
                throw new TlaConfigError("TLC has no real numbers: {$token->text}", $token->span);
            }
            return new ConfigValue(ConfigValueKind::Int, (string) $token->value);
        }
        if ($token->is(TokenKind::String)) {
            return new ConfigValue(ConfigValueKind::String, (string) $token->value);
        }
        if ($token->isKeyword('TRUE') || $token->isKeyword('FALSE')) {
            return new ConfigValue(ConfigValueKind::Bool, $token->text === 'TRUE');
        }
        if ($token->is(TokenKind::Identifier)) {
            return new ConfigValue(ConfigValueKind::Model, $token->text);
        }
        if ($token->isSymbol('{') || $token->isSymbol('<<')) {
            $closer = $token->isSymbol('{') ? '}' : '>>';
            $elements = [];
            if (!$this->accept($closer)) {
                do {
                    $elements[] = $this->parseValue();
                } while ($this->accept(','));
                $this->expect($closer);
            }
            return new ConfigValue($closer === '}' ? ConfigValueKind::Set : ConfigValueKind::Tuple, $elements);
        }
        throw new TlaConfigError("Expected a value, found {$token->describe()}", $token->span);
    }

    /** A section keyword only counts at the start of a section, not as a constant's name. */
    private function isSectionWord(Token $token): bool
    {
        return !$this->peek()->isSymbol('=') && !$this->peek()->isSymbol('<-');
    }

    private function isName(Token $token): bool
    {
        if ($token->kind === TokenKind::Symbol) {
            return false;
        }
        if ($token->kind !== TokenKind::Identifier) {
            return false;
        }
        $isSection = isset(self::SINGLE[$token->text]) || isset(self::LISTS[$token->text])
            || $token->text === 'CHECK_DEADLOCK';
        return !$isSection || $this->peekAt(1)->isSymbol('=') || $this->peekAt(1)->isSymbol('<-');
    }

    private function expectName(): string
    {
        $token = $this->advance();
        if ($token->kind !== TokenKind::Identifier) {
            throw new TlaConfigError("Expected a name, found {$token->describe()}", $token->span);
        }
        return $token->text;
    }

    private function expect(string $symbol): void
    {
        $token = $this->advance();
        if (!$token->isSymbol($symbol)) {
            throw new TlaConfigError("Expected `{$symbol}`, found {$token->describe()}", $token->span);
        }
    }

    private function accept(string $symbol): bool
    {
        if ($this->peek()->isSymbol($symbol)) {
            $this->position++;
            return true;
        }
        return false;
    }

    private function peek(): Token
    {
        return $this->tokens[$this->position];
    }

    private function peekAt(int $ahead): Token
    {
        return $this->tokens[min($this->position + $ahead, count($this->tokens) - 1)];
    }

    private function advance(): Token
    {
        $token = $this->tokens[$this->position];
        if ($token->kind !== TokenKind::Eof) {
            $this->position++;
        }
        return $token;
    }
}
