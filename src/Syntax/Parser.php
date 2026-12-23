<?php

declare(strict_types=1);

namespace TlaPhp\Syntax;

use TlaPhp\Eval\Selectors;
use TlaPhp\Error\TlaSyntaxError;
use TlaPhp\Error\TlaUnsupportedError;
use TlaPhp\Syntax\Ast\AngleAction;
use TlaPhp\Syntax\Ast\Assume;
use TlaPhp\Syntax\Ast\At;
use TlaPhp\Syntax\Ast\Binary;
use TlaPhp\Syntax\Ast\BoolLiteral;
use TlaPhp\Syntax\Ast\Bound;
use TlaPhp\Syntax\Ast\BoxAction;
use TlaPhp\Syntax\Ast\CartesianProduct;
use TlaPhp\Syntax\Ast\CaseArm;
use TlaPhp\Syntax\Ast\CaseExpr;
use TlaPhp\Syntax\Ast\Choose;
use TlaPhp\Syntax\Ast\ConstantDecl;
use TlaPhp\Syntax\Ast\Except;
use TlaPhp\Syntax\Ast\ExceptUpdate;
use TlaPhp\Syntax\Ast\Expr;
use TlaPhp\Syntax\Ast\Fairness;
use TlaPhp\Syntax\Ast\FieldAccess;
use TlaPhp\Syntax\Ast\FunctionApply;
use TlaPhp\Syntax\Ast\FunctionCtor;
use TlaPhp\Syntax\Ast\FunctionDef;
use TlaPhp\Syntax\Ast\FunctionSet;
use TlaPhp\Syntax\Ast\IfThenElse;
use TlaPhp\Syntax\Ast\Instance;
use TlaPhp\Syntax\Ast\Junction;
use TlaPhp\Syntax\Ast\Label;
use TlaPhp\Syntax\Ast\Lambda;
use TlaPhp\Syntax\Ast\LetIn;
use TlaPhp\Syntax\Ast\Module;
use TlaPhp\Syntax\Ast\NestedModule;
use TlaPhp\Syntax\Ast\NumberLiteral;
use TlaPhp\Syntax\Ast\OpApply;
use TlaPhp\Syntax\Ast\OpDecl;
use TlaPhp\Syntax\Ast\OperatorDef;
use TlaPhp\Syntax\Ast\Postfix;
use TlaPhp\Syntax\Ast\Proof\Citations;
use TlaPhp\Syntax\Ast\Proof\NewSymbol;
use TlaPhp\Syntax\Ast\Proof\Proof;
use TlaPhp\Syntax\Ast\Proof\Sequent;
use TlaPhp\Syntax\Ast\Proof\Step;
use TlaPhp\Syntax\Ast\Proof\StepName;
use TlaPhp\Syntax\Ast\Proof\UseUnit;
use TlaPhp\Syntax\Ast\Quantified;
use TlaPhp\Syntax\Ast\RecordCtor;
use TlaPhp\Syntax\Ast\RecordSet;
use TlaPhp\Syntax\Ast\RecursiveDecl;
use TlaPhp\Syntax\Ast\SetEnum;
use TlaPhp\Syntax\Ast\SetFilter;
use TlaPhp\Syntax\Ast\SetMap;
use TlaPhp\Syntax\Ast\StringLiteral;
use TlaPhp\Syntax\Ast\TemporalQuantified;
use TlaPhp\Syntax\Ast\Theorem;
use TlaPhp\Syntax\Ast\Tuple;
use TlaPhp\Syntax\Ast\Unary;
use TlaPhp\Syntax\Ast\Unit;
use TlaPhp\Syntax\Ast\VariableDecl;

/**
 * Parses a TLA+ module.
 *
 * Bulleted `/\` and `\/` lists follow SANY's offside rule: inside an item, a
 * token at or left of the bullet's column ends the item.
 */
final class Parser
{
    private const array THEOREM_KEYWORDS = ['THEOREM', 'LEMMA', 'PROPOSITION', 'COROLLARY'];
    private const array ASSUME_KEYWORDS = ['ASSUME', 'ASSUMPTION', 'AXIOM'];
    private const array PROOF_KEYWORDS = ['PROOF', 'BY', 'OBVIOUS', 'OMITTED', 'USE', 'HIDE', 'QED'];
    /** Keywords that may start a line of a proof. */
    private const array PROOF_LINE_KEYWORDS = [
        'PROOF', 'BY', 'OBVIOUS', 'OMITTED', 'USE', 'HIDE', 'QED', 'DEF', 'DEFS', 'ONLY',
        'HAVE', 'TAKE', 'WITNESS', 'PICK', 'SUFFICES', 'PROVE', 'NEW', 'DEFINE',
    ];

    /** @var list<Token> */
    private array $tokens;
    private int $position = 0;
    /** @var list<int> Columns of the enclosing bullets, innermost last. */
    private array $offside = [];

    /**
     * @param list<Token> $tokens
     * @param Extents|null $extents receives where each expression starts and ends
     * @param list<array{int, int}> $ends where each token ends; only needed with $extents
     */
    public function __construct(array $tokens, private readonly bool $withProofs = false, private readonly ?Extents $extents = null, private readonly array $ends = [])
    {
        $this->tokens = $tokens;
    }

    /** @param bool $withProofs whether to read the proofs, which only the prover needs, or skip them */
    public static function parseModule(string $source, string $file = '<input>', bool $withProofs = false, ?Extents $extents = null): Module
    {
        $lexer = new Lexer($source, $file);
        $tokens = $lexer->getTokens();
        return (new self($tokens, $withProofs, $extents, $lexer->getEnds()))->parseModuleTokens();
    }

    /** Parses one expression, for tests and the REPL. The text needs no module around it. */
    public static function parseExpression(string $source, string $file = '<expression>'): Expr
    {
        $parser = new self(Lexer::tokenizeConfig($source, $file));
        $expr = $parser->parseExpr();
        if (!$parser->peek()->is(TokenKind::Eof)) {
            throw $parser->error("Unexpected {$parser->peek()->describe()} after the expression");
        }
        return $expr;
    }

    public function parseModuleTokens(): Module
    {
        $this->expectKind(TokenKind::Separator, 'module header');
        $start = $this->expectKeyword('MODULE');
        $name = $this->expectIdentifier()->text;
        $this->expectKind(TokenKind::Separator, 'line of dashes after the module name');

        $extends = [];
        if ($this->peek()->isKeyword('EXTENDS')) {
            $this->advance();
            do {
                $extends[] = $this->expectIdentifier()->text;
            } while ($this->accept(TokenKind::Symbol, ','));
        }

        $units = [];
        while (!$this->peek()->is(TokenKind::End)) {
            if ($this->peek()->is(TokenKind::Eof)) {
                throw $this->error('Missing `====` at the end of the module');
            }
            if ($this->peek()->is(TokenKind::Separator)) {
                if ($this->peekAt(1)->isKeyword('MODULE')) {
                    $span = $this->peek()->span;
                    $units[] = new NestedModule($this->parseModuleTokens(), $span);
                    $this->expectKind(TokenKind::End, '`====` at the end of the nested module');
                    continue;
                }
                $this->advance();
                continue;
            }
            array_push($units, ...$this->parseUnit());
        }
        return new Module($name, $extends, $units, $start->span);
    }

    /** @return list<Unit> */
    private function parseUnit(): array
    {
        $token = $this->peek();
        if ($token->kind === TokenKind::Keyword) {
            $keyword = $token->text;
            if ($keyword === 'CONSTANT' || $keyword === 'CONSTANTS') {
                $this->advance();
                $constants = [];
                do {
                    $constants[] = $this->parseOpDecl();
                } while ($this->accept(TokenKind::Symbol, ','));
                return [new ConstantDecl($constants, $token->span)];
            }
            if ($keyword === 'VARIABLE' || $keyword === 'VARIABLES') {
                $this->advance();
                $names = [];
                $first = $this->position;
                do {
                    $names[] = $this->expectIdentifier()->text;
                } while ($this->accept(TokenKind::Symbol, ','));
                $declaration = new VariableDecl($names, $token->span);
                foreach ($names as $index => $_) {
                    $this->markPart($declaration, $index, $first + 2 * $index, $first + 2 * $index + 1);
                }
                return [$declaration];
            }
            if (in_array($keyword, self::ASSUME_KEYWORDS, true)) {
                $this->advance();
                $name = $this->parseOptionalStatementName();
                return [new Assume($name, $this->parseExpr(), $token->span)];
            }
            if (in_array($keyword, self::THEOREM_KEYWORDS, true)) {
                $this->advance();
                $name = $this->parseOptionalStatementName();
                if ($this->withProofs) {
                    $sequent = $this->parseSequent();
                    return [new Theorem($name, $sequent->goal, $token->span, $sequent, $this->parseOptionalProof(0))];
                }
                if ($this->peek()->isKeyword('ASSUME')) {
                    // ASSUME ... PROVE only matters to the prover.
                    $this->skipProof();
                    return [];
                }
                $theorem = new Theorem($name, $this->parseExpr(), $token->span);
                if ($this->isProofStart()) {
                    $this->skipProof();
                }
                return [$theorem];
            }
            if ($keyword === 'LOCAL') {
                $this->advance();
                if ($this->peek()->isKeyword('INSTANCE')) {
                    return [$this->parseInstance(isLocal: true, name: null, params: [])];
                }
                return [$this->parseDefinition(isLocal: true)];
            }
            if ($keyword === 'INSTANCE') {
                return [$this->parseInstance(isLocal: false, name: null, params: [])];
            }
            if ($keyword === 'RECURSIVE') {
                return [$this->parseRecursive()];
            }
            if ($this->withProofs && ($keyword === 'USE' || $keyword === 'HIDE')) {
                $this->advance();
                return [new UseUnit($keyword === 'HIDE', $this->parseCitations($token->span), $token->span)];
            }
            if (in_array($keyword, self::PROOF_KEYWORDS, true)) {
                $this->skipProof();
                return [];
            }
        }
        return [$this->parseDefinition(isLocal: false)];
    }

    private function parseOptionalStatementName(): ?string
    {
        if ($this->peek()->is(TokenKind::Identifier) && $this->peekAt(1)->isSymbol('==')) {
            $name = $this->advance()->text;
            $this->advance();
            return $name;
        }
        return null;
    }

    /**
     * Skips a proof, a USE or HIDE, or an ASSUME ... PROVE statement, as TLC
     * does: only the prover reads them. The skipped text ends at the
     * next line that starts in column 1 with something other than a proof step.
     */
    private function skipProof(): void
    {
        $this->position++;
        while (true) {
            $token = $this->peekRaw();
            if (in_array($token->kind, [TokenKind::End, TokenKind::Eof, TokenKind::Separator], true)) {
                return;
            }
            if ($token->span->column === 1 && $token->kind !== TokenKind::ProofStep
                && !($token->kind === TokenKind::Keyword && in_array($token->text, self::PROOF_LINE_KEYWORDS, true))) {
                return;
            }
            $this->position++;
        }
    }

    private function isProofStart(): bool
    {
        $token = $this->peekRaw();
        if ($token->kind === TokenKind::Keyword && in_array($token->text, self::PROOF_KEYWORDS, true)) {
            return true;
        }
        return $token->kind === TokenKind::ProofStep;
    }

    // Proofs

    /** `ASSUME ... PROVE ...` or a formula. */
    private function parseSequent(): Sequent
    {
        $start = $this->peek();
        if (!$this->accept(TokenKind::Keyword, 'ASSUME')) {
            return new Sequent([], $this->parseExpr(), $start->span);
        }
        $assumptions = [];
        do {
            $assumptions[] = $this->parseAssumption();
        } while ($this->accept(TokenKind::Symbol, ','));
        $this->expectKeyword('PROVE');
        return new Sequent($assumptions, $this->parseExpr(), $start->span);
    }

    private function parseAssumption(): NewSymbol|Sequent
    {
        $token = $this->peek();
        $isNew = $this->accept(TokenKind::Keyword, 'NEW');
        $kind = $this->peek();
        if ($kind->kind === TokenKind::Keyword && in_array($kind->text, ['CONSTANT', 'VARIABLE', 'STATE', 'ACTION', 'TEMPORAL'], true)) {
            $this->advance();
        } elseif ($isNew) {
            $kind = null;
        } else {
            if ($this->peek()->is(TokenKind::Identifier) && $this->peekAt(1)->isSymbol('::')) {
                $this->advance();
                $this->advance();
            }
            return $this->parseSequent();
        }
        $symbol = $this->parseOpDecl();
        $set = $this->accept(TokenKind::Symbol, '\in') ? $this->parseExpr() : null;
        return new NewSymbol($kind === null ? 'CONSTANT' : $kind->text, $symbol, $set, $token->span);
    }

    /** @param int $level of the step or theorem that is proved, 0 for a theorem */
    private function parseOptionalProof(int $level): ?Proof
    {
        $start = $this->peek();
        $this->accept(TokenKind::Keyword, 'PROOF');
        $token = $this->peek();
        if ($this->accept(TokenKind::Keyword, 'OBVIOUS')) {
            return new Proof(Proof::OBVIOUS, null, [], $token->span);
        }
        if ($this->accept(TokenKind::Keyword, 'OMITTED')) {
            return new Proof(Proof::OMITTED, null, [], $token->span);
        }
        if ($this->accept(TokenKind::Keyword, 'BY')) {
            return new Proof(Proof::BY, $this->parseCitations($token->span), [], $token->span);
        }
        if (!$token->is(TokenKind::ProofStep)) {
            return null;
        }
        // `<*>` is the level of the steps around it, and `<+>` one more.
        $inner = self::splitStep($token)[0];
        $inner = match ($inner) {
            '*', '+' => $level + 1,
            default => (int) $inner,
        };
        if ($inner <= $level) {
            return null;
        }
        $steps = [];
        while ($this->peek()->is(TokenKind::ProofStep)) {
            $found = self::splitStep($this->peek())[0];
            if ($found !== '*' && (int) $found !== $inner && !($found === '+' && $steps === [])) {
                break;
            }
            $steps[] = $step = $this->parseStep($inner);
            if ($step->kind === 'QED') {
                return new Proof(Proof::STEPS, null, $steps, $start->span);
            }
        }
        throw $this->error("The proof at level <{$inner}> needs a QED step");
    }

    /** @return array{string, string} the level and the name after it */
    private static function splitStep(Token $token): array
    {
        preg_match('/^<([^>]+)>(\w*)/', $token->text, $match);
        return [$match[1], $match[2]];
    }

    private function parseStep(int $level): Step
    {
        $token = $this->advance();
        [, $label] = self::splitStep($token);
        $name = $label === '' ? null : "<{$level}>{$label}";
        $span = $token->span;
        $first = $this->peek();
        $step = null;
        if ($first->kind === TokenKind::Keyword) {
            switch ($first->text) {
                case 'QED':
                    $this->advance();
                    $step = new Step($level, $name, 'QED', $span);
                    break;
                case 'USE':
                case 'HIDE':
                    $this->advance();
                    return new Step($level, $name, $first->text, $span, citations: $this->parseCitations($first->span));
                case 'SUFFICES':
                    $this->advance();
                    $step = new Step($level, $name, 'SUFFICES', $span, $this->parseSequent());
                    break;
                case 'CASE':
                    // `CASE p` is a step, `CASE p -> e` an expression.
                    $position = $this->position;
                    $isExpression = $this->attempt(fn () => $this->parseCase()) !== null;
                    $this->position = $position;
                    if (!$isExpression) {
                        $this->advance();
                        $step = new Step($level, $name, 'CASE', $span, expressions: [$this->parseExpr()]);
                    }
                    break;
                case 'HAVE':
                    $this->advance();
                    return new Step($level, $name, 'HAVE', $span, expressions: [$this->parseExpr()], proof: $this->parseOptionalProof($level));
                case 'TAKE':
                    $this->advance();
                    return new Step($level, $name, 'TAKE', $span, bounds: $this->parseBounds(requireSet: false));
                case 'WITNESS':
                    $this->advance();
                    $witnesses = [];
                    do {
                        $witnesses[] = $this->parseExpr();
                    } while ($this->accept(TokenKind::Symbol, ','));
                    return new Step($level, $name, 'WITNESS', $span, expressions: $witnesses, proof: $this->parseOptionalProof($level));
                case 'PICK':
                    $this->advance();
                    $bounds = $this->parseBounds(requireSet: false);
                    $this->expectSymbol(':');
                    $step = new Step($level, $name, 'PICK', $span, expressions: [$this->parseExpr()], bounds: $bounds);
                    break;
                case 'INSTANCE':
                    return new Step($level, $name, 'INSTANCE', $span, definitions: [$this->parseInstance(false, null, [])]);
                case 'DEFINE':
                    $this->advance();
                    return new Step($level, $name, 'DEFINE', $span, definitions: $this->parseStepDefinitions());
            }
        } elseif ($first->is(TokenKind::Identifier) && $this->isDefinitionAhead()) {
            return new Step($level, $name, 'DEFINE', $span, definitions: $this->parseStepDefinitions());
        }
        $step ??= new Step($level, $name, 'ASSERT', $span, $this->parseSequent());
        return $step->withProof($this->parseOptionalProof($level));
    }

    /** @return list<Unit> */
    private function parseStepDefinitions(): array
    {
        $definitions = [];
        do {
            $definitions[] = $this->parseDefinition(isLocal: false);
        } while ($this->peek()->is(TokenKind::Identifier) || $this->peek()->isSymbol('-'));
        return $definitions;
    }

    /** `Op ==`, `Op(a, b) ==`, `f[x \in S] ==` or `a ++ b ==`, where a formula could also be. */
    private function isDefinitionAhead(): bool
    {
        $position = $this->position;
        try {
            $this->parseDefinitionHead();
            return $this->peek()->isSymbol('==');
        } catch (TlaSyntaxError) {
            return false;
        } finally {
            $this->position = $position;
        }
    }

    private function parseDefinitionHead(): void
    {
        $this->expectIdentifier();
        if ($this->accept(TokenKind::Symbol, '(')) {
            do {
                $this->parseOpDecl();
            } while ($this->accept(TokenKind::Symbol, ','));
            $this->expectSymbol(')');
        } elseif ($this->accept(TokenKind::Symbol, '[')) {
            $this->parseBounds(requireSet: true);
            $this->expectSymbol(']');
        } elseif ($this->peek()->kind === TokenKind::Symbol && isset(Operators::INFIX[$this->peek()->text]) && $this->peekAt(1)->is(TokenKind::Identifier)) {
            $this->advance();
            $this->advance();
        }
    }

    /** What follows BY, USE or HIDE. */
    private function parseCitations(Span $span): Citations
    {
        $this->accept(TokenKind::Keyword, 'ONLY');
        [$facts, $modules, $definitions, $definitionModules] = [[], [], [], []];
        if (!$this->peek()->isKeyword('DEF') && !$this->peek()->isKeyword('DEFS')) {
            do {
                $token = $this->peek();
                if ($this->accept(TokenKind::Keyword, 'MODULE')) {
                    $modules[] = $this->expectIdentifier()->text;
                } elseif ($token->is(TokenKind::ProofStep)) {
                    $this->advance();
                    [$level, $label] = self::splitStep($token);
                    $facts[] = new StepName("<{$level}>{$label}", $token->span);
                } else {
                    $facts[] = $this->parseExpr();
                }
            } while ($this->accept(TokenKind::Symbol, ','));
        }
        if ($this->accept(TokenKind::Keyword, 'DEF') || $this->accept(TokenKind::Keyword, 'DEFS')) {
            do {
                if ($this->accept(TokenKind::Keyword, 'MODULE')) {
                    $definitionModules[] = $this->expectIdentifier()->text;
                    continue;
                }
                $name = '';
                do {
                    $token = $this->advance();
                    if (!in_array($token->kind, [TokenKind::Identifier, TokenKind::Symbol], true)) {
                        throw $this->error("Expected the name of a definition, found {$token->describe()}", $token);
                    }
                    $name .= ($name === '' ? '' : '!') . $token->text;
                } while ($this->accept(TokenKind::Symbol, '!'));
                $definitions[] = $name;
            } while ($this->accept(TokenKind::Symbol, ','));
        }
        return new Citations($facts, $modules, $definitions, $definitionModules, $span);
    }

    private function parseRecursive(): RecursiveDecl
    {
        $start = $this->advance();
        $operators = [];
        do {
            $operators[] = $this->parseOpDecl();
        } while ($this->accept(TokenKind::Symbol, ','));
        return new RecursiveDecl($operators, $start->span);
    }

    /** `x`, `F(_, _)`, `_ + _`, `-. _` or `_ ^+`. */
    private function parseOpDecl(): OpDecl
    {
        $token = $this->peek();
        if ($token->isSymbol('_')) {
            $this->advance();
            $operator = $this->advance();
            if (in_array($operator->text, Operators::POSTFIX, true)) {
                return new OpDecl($operator->text, 1, $token->span);
            }
            if (!isset(Operators::INFIX[$operator->text])) {
                throw $this->error("Expected an infix or postfix operator after `_`, found {$operator->describe()}", $operator);
            }
            $this->expectSymbol('_');
            return new OpDecl($operator->text, 2, $token->span);
        }
        if ($token->kind === TokenKind::Symbol && in_array($token->text, ['-', '-.', '~', '[]', '<>'], true)) {
            $this->advance();
            $this->expectSymbol('_');
            return new OpDecl($token->text === '-' ? '-.' : $token->text, 1, $token->span);
        }
        $name = $this->expectIdentifier();
        $arity = 0;
        if ($this->accept(TokenKind::Symbol, '(')) {
            do {
                $this->expectSymbol('_');
                $arity++;
            } while ($this->accept(TokenKind::Symbol, ','));
            $this->expectSymbol(')');
        }
        return new OpDecl($name->text, $arity, $name->span);
    }

    private function parseDefinition(bool $isLocal): Unit
    {
        $start = $this->position;
        $definition = $this->readDefinition($isLocal);
        if ($this->extents !== null) {
            for ($end = $start; !$this->tokens[$end]->isSymbol('=='); $end++);
            $this->markPart($definition, 'head', $start, $end);
            $this->mark($definition, $start);
        }
        return $definition;
    }

    private function readDefinition(bool $isLocal): Unit
    {
        $first = $this->peek();
        $second = $this->peekAt(1);

        // Prefix operator definition: `-. a == ...`
        if ($first->kind === TokenKind::Symbol && in_array($first->text, Operators::DEFINABLE_PREFIX, true)) {
            $this->advance();
            $param = $this->expectIdentifier();
            $this->expectSymbol('==');
            $params = [new OpDecl($param->text, 0, $param->span)];
            return new OperatorDef($first->text, $params, $this->parseExpr(), $isLocal, $first->span);
        }
        if ($first->kind !== TokenKind::Identifier) {
            throw $this->error("Expected a definition, found {$first->describe()}", $first);
        }

        // Postfix operator definition: `a ^+ == ...`
        if ($second->kind === TokenKind::Symbol && in_array($second->text, Operators::POSTFIX, true)
            && $this->peekAt(2)->isSymbol('==')) {
            $this->advance();
            $this->advance();
            $this->advance();
            $params = [new OpDecl($first->text, 0, $first->span)];
            return new OperatorDef($second->text, $params, $this->parseExpr(), $isLocal, $first->span);
        }
        // Infix operator definition: `a ++ b == ...`
        if ($second->kind === TokenKind::Symbol && isset(Operators::INFIX[$second->text])
            && $this->peekAt(2)->is(TokenKind::Identifier) && $this->peekAt(3)->isSymbol('==')) {
            $this->advance();
            $this->advance();
            $right = $this->advance();
            $this->advance();
            $params = [new OpDecl($first->text, 0, $first->span), new OpDecl($right->text, 0, $right->span)];
            return new OperatorDef($second->text, $params, $this->parseExpr(), $isLocal, $first->span);
        }

        $this->advance();
        if ($this->accept(TokenKind::Symbol, '[')) {
            $bounds = $this->parseBounds(requireSet: true);
            $this->expectSymbol(']');
            $this->expectSymbol('==');
            return new FunctionDef($first->text, $bounds, $this->parseExpr(), $isLocal, $first->span);
        }
        $params = [];
        if ($this->accept(TokenKind::Symbol, '(')) {
            do {
                $params[] = $this->parseOpDecl();
            } while ($this->accept(TokenKind::Symbol, ','));
            $this->expectSymbol(')');
        }
        $this->expectSymbol('==');
        if ($this->peek()->isKeyword('INSTANCE')) {
            return $this->parseInstance($isLocal, $first->text, $params);
        }
        return new OperatorDef($first->text, $params, $this->parseExpr(), $isLocal, $first->span);
    }

    /** @param list<OpDecl> $params */
    private function parseInstance(bool $isLocal, ?string $name, array $params): Instance
    {
        $start = $this->expectKeyword('INSTANCE');
        $module = $this->expectIdentifier()->text;
        $substitutions = [];
        if ($this->accept(TokenKind::Keyword, 'WITH')) {
            do {
                $target = $this->advance();
                if (!in_array($target->kind, [TokenKind::Identifier, TokenKind::Symbol], true)) {
                    throw $this->error("Expected a name to substitute, found {$target->describe()}", $target);
                }
                $this->expectSymbol('<-');
                $substitutions[$target->text] = $this->parseExpr();
            } while ($this->accept(TokenKind::Symbol, ','));
        }
        return new Instance($module, $substitutions, $isLocal, $name, $params, $start->span);
    }

    // Expressions

    /** @param array{string, int, int, bool}|null $left the operator to the left, as [name, low, high, isLeftAssociative] */
    private function parseExpr(?array $left = null): Expr
    {
        $start = $this->position;
        $expr = $this->mark($this->parseOperand($left), $start);
        while (true) {
            $token = $this->peek();
            if ($token->kind !== TokenKind::Symbol || !isset(Operators::INFIX[$token->text])) {
                return $expr;
            }
            $name = $token->text;
            [$low, $high, $isLeftAssociative] = Operators::INFIX[$name];
            if ($left !== null) {
                if ($high < $left[1]) {
                    return $expr;
                }
                if ($low <= $left[2]) {
                    if ($name === $left[0] && $isLeftAssociative) {
                        return $expr;
                    }
                    throw $this->error("`{$left[0]}` and `{$name}` need parentheses: their precedence ranges overlap", $token);
                }
            }
            $operator = [$name, $low, $high, $isLeftAssociative];
            if ($name === '\X') {
                $sets = [$expr];
                while ($this->peek()->isSymbol('\X')) {
                    $this->advance();
                    $sets[] = $this->parseExpr($operator);
                }
                $expr = $this->mark(new CartesianProduct($sets, $token->span), $start);
                continue;
            }
            $this->advance();
            $expr = $this->mark(new Binary($name, $expr, $this->parseExpr($operator), $token->span), $start);
        }
    }

    /** @param array{string, int, int, bool}|null $left the operator to the left, as in parseExpr */
    private function parseOperand(?array $left = null): Expr
    {
        $token = $this->peek();
        $prefix = $this->getPrefixOperator($token);
        if ($prefix !== null) {
            $this->advance();
            [$low, $high] = Operators::PREFIX[$prefix];
            if ($prefix === '-.' && $left !== null && $left[1] > $high) {
                throw $this->error("`{$left[0]}` and unary `-` need parentheses: `{$left[0]}` binds tighter", $token);
            }
            return new Unary($prefix, $this->parseExpr([$prefix, $low, $high, false]), $token->span);
        }
        if ($token->isSymbol('/\\') || $token->isSymbol('\/')) {
            return $this->parseJunction();
        }
        if ($token->kind === TokenKind::Symbol) {
            switch ($token->text) {
                case '\A':
                case '\E':
                    $this->advance();
                    $bounds = $this->parseBounds(requireSet: false);
                    $this->expectSymbol(':');
                    return new Quantified($token->text, $bounds, $this->parseExpr(), $token->span);
                case '\AA':
                case '\EE':
                    $this->advance();
                    $names = $this->parseIdentifierList();
                    $this->expectSymbol(':');
                    return new TemporalQuantified($token->text, $names, $this->parseExpr(), $token->span);
            }
        }
        if ($token->kind === TokenKind::Identifier && $this->isLabelAhead()) {
            $this->advance();
            $params = [];
            if ($this->accept(TokenKind::Symbol, '(')) {
                $params = $this->parseIdentifierList();
                $this->expectSymbol(')');
            }
            $this->expectSymbol('::');
            return new Label($token->text, $params, $this->parseExpr(), $token->span);
        }
        if ($token->kind === TokenKind::Keyword) {
            switch ($token->text) {
                case 'IF':
                    $this->advance();
                    $condition = $this->parseExpr();
                    $this->expectKeyword('THEN');
                    $then = $this->parseExpr();
                    $this->expectKeyword('ELSE');
                    return new IfThenElse($condition, $then, $this->parseExpr(), $token->span);
                case 'CASE':
                    return $this->parseCase();
                case 'LET':
                    return $this->parseLet();
                case 'CHOOSE':
                    $this->advance();
                    $bound = $this->parseSingleBound(requireSet: false);
                    $this->expectSymbol(':');
                    return new Choose($bound, $this->parseExpr(), $token->span);
                case 'LAMBDA':
                    $this->advance();
                    $params = $this->parseIdentifierList();
                    $this->expectSymbol(':');
                    return new Lambda($params, $this->parseExpr(), $token->span);
                case 'WF_':
                case 'SF_':
                    $this->advance();
                    $subscript = $this->parseSubscript();
                    $this->expectSymbol('(');
                    $action = $this->parseExpr();
                    $this->expectSymbol(')');
                    return new Fairness(substr($token->text, 0, 2), $subscript, $action, $token->span);
            }
        }
        $start = $this->position;
        return $this->parsePostfix($this->mark($this->parsePrimary(), $start), $start);
    }

    /** `lbl ::` or `lbl(a, b) ::` */
    private function isLabelAhead(): bool
    {
        if ($this->peekAt(1)->isSymbol('::')) {
            return true;
        }
        if (!$this->peekAt(1)->isSymbol('(')) {
            return false;
        }
        $ahead = 2;
        while ($this->peekAt($ahead)->is(TokenKind::Identifier)) {
            if ($this->peekAt($ahead + 1)->isSymbol(')')) {
                return $this->peekAt($ahead + 2)->isSymbol('::');
            }
            if (!$this->peekAt($ahead + 1)->isSymbol(',')) {
                return false;
            }
            $ahead += 2;
        }
        return false;
    }

    private function getPrefixOperator(Token $token): ?string
    {
        if ($token->kind === TokenKind::Symbol) {
            return match ($token->text) {
                '~', '[]', '<>' => $token->text,
                '-' => '-.',
                default => null,
            };
        }
        if ($token->kind === TokenKind::Keyword && isset(Operators::PREFIX[$token->text])) {
            return $token->text;
        }
        return null;
    }

    private function parseJunction(): Junction
    {
        $bullet = $this->peek();
        $column = $bullet->span->column;
        $items = [];
        do {
            $this->advance();
            $this->offside[] = $column;
            try {
                $items[] = $this->parseExpr();
            } finally {
                array_pop($this->offside);
            }
            $next = $this->peek();
        } while ($next->isSymbol($bullet->text) && $next->span->column === $column);
        return new Junction($bullet->text, $items, $bullet->span);
    }

    private function parseCase(): CaseExpr
    {
        $start = $this->advance();
        $arms = [];
        $other = null;
        $pairs = [];
        do {
            $first = $this->position;
            if ($this->accept(TokenKind::Keyword, 'OTHER')) {
                $this->expectSymbol('->');
                $other = $this->parseExpr();
                $pairs[] = [$first, $this->position];
                break;
            }
            $condition = $this->parseExpr();
            $arrow = $this->expectSymbol('->');
            $arms[] = new CaseArm($condition, $this->parseExpr(), $arrow->span);
            $pairs[] = [$first, $this->position];
        } while ($this->accept(TokenKind::Symbol, '[]'));
        return $this->markParts(new CaseExpr($arms, $other, $start->span), $pairs);
    }

    private function parseLet(): LetIn
    {
        $start = $this->advance();
        $definitions = [];
        while (!$this->peek()->isKeyword('IN')) {
            if ($this->peek()->isKeyword('RECURSIVE')) {
                $definitions[] = $this->parseRecursive();
                continue;
            }
            $definitions[] = $this->parseDefinition(isLocal: false);
        }
        $this->advance();
        return new LetIn($definitions, $this->parseExpr(), $start->span);
    }

    private function parsePrimary(): Expr
    {
        $token = $this->peek();
        switch ($token->kind) {
            case TokenKind::Number:
                $this->advance();
                return new NumberLiteral((string) $token->value, str_contains($token->text, '.'), $token->span);
            case TokenKind::String:
                $this->advance();
                return new StringLiteral((string) $token->value, $token->span);
            case TokenKind::Identifier:
                return $this->parseName();
            case TokenKind::ProofStep:
                if ($this->withProofs) {
                    // The formula that a step proved, as in `P <=> <4>4`.
                    $this->advance();
                    return new OpApply(vsprintf('<%s>%s', self::splitStep($token)), [], [], $token->span);
                }
                break;
            case TokenKind::Keyword:
                if ($token->text === 'TRUE' || $token->text === 'FALSE') {
                    $this->advance();
                    return new BoolLiteral($token->text === 'TRUE', $token->span);
                }
                if ($token->text === 'BOOLEAN' || $token->text === 'STRING') {
                    $this->advance();
                    return new OpApply($token->text, [], [], $token->span);
                }
                break;
            case TokenKind::Symbol:
                switch ($token->text) {
                    case '(':
                        $this->advance();
                        $expr = $this->parseExpr();
                        $this->expectSymbol(')');
                        return $expr;
                    case '{':
                        return $this->parseBrace();
                    case '[':
                        return $this->parseBracket();
                    case '<<':
                        return $this->parseAngle();
                    case '@':
                        $this->advance();
                        return new At($token->span);
                }
                break;
            default:
                break;
        }
        throw $this->error("Expected an expression, found {$token->describe()}", $token);
    }

    /**
     * `x`, `Op(a, b)`, `M!Op(a)`, `M(1)!N!x`, `R!+(a, b)`, and names of
     * subexpressions such as `Init!1` and `Inv!2!(p)`, whose steps become part
     * of the name; see Selectors.
     */
    private function parseName(bool $hasArgs = true): OpApply
    {
        $segments = [];
        $selected = null;
        while (true) {
            $name = $this->peek();
            if (($segments !== [] || $selected !== null) && $hasArgs && $name->isSymbol('(')) {
                $this->advance();
                $segment = new OpApply('()', $this->parseArguments(), [], $name->span);
                $selected ??= array_pop($segments);
                $selected = self::joinSelector($selected, $segment);
                if (!$this->accept(TokenKind::Symbol, '!')) {
                    return new OpApply($selected->name, $selected->args, $segments, $selected->span);
                }
                continue;
            }
            $isQualified = $segments !== [] || $selected !== null;
            $isOperatorSymbol = $name->kind === TokenKind::Symbol
                && (isset(Operators::INFIX[$name->text]) || in_array($name->text, [...Operators::POSTFIX, ':', '<<', '>>', '@'], true));
            if (!($isQualified && ($name->is(TokenKind::Number) || $isOperatorSymbol))) {
                $this->expectIdentifier();
            } else {
                $this->advance();
            }
            $args = [];
            if ($hasArgs && $this->peek()->isSymbol('(')) {
                $this->advance();
                $args = $this->parseArguments();
            }
            $segment = new OpApply($name->text, $args, [], $name->span);
            if ($selected !== null || ($segments !== [] && Selectors::isStep($name->text))) {
                $selected ??= array_pop($segments);
                $selected = self::joinSelector($selected, $segment);
                if (!$this->accept(TokenKind::Symbol, '!')) {
                    return new OpApply($selected->name, $selected->args, $segments, $selected->span);
                }
                continue;
            }
            if (!$this->peek()->isSymbol('!')) {
                return new OpApply($segment->name, $segment->args, $segments, $segment->span);
            }
            $this->advance();
            $segments[] = $segment;
        }
    }

    private static function joinSelector(OpApply $selected, OpApply $step): OpApply
    {
        return new OpApply("{$selected->name}!{$step->name}", [...$selected->args, ...$step->args], [], $selected->span);
    }

    /** @param int $start the position of the first token of the expression */
    private function parsePostfix(Expr $expr, int $start): Expr
    {
        while (true) {
            $this->mark($expr, $start);
            $token = $this->peek();
            if ($token->isSymbol('[')) {
                $this->advance();
                $first = $this->position;
                $expr = new FunctionApply($expr, $this->parseExprList(']'), $token->span);
                $this->markPart($expr, 'arguments', $first, $this->position - 1);
                continue;
            }
            if ($token->isSymbol('.') && $this->peekAt(1)->is(TokenKind::Identifier)) {
                $this->advance();
                $expr = new FieldAccess($expr, $this->advance()->text, $token->span);
                continue;
            }
            if ($token->kind === TokenKind::Symbol && in_array($token->text, Operators::POSTFIX, true)) {
                $this->advance();
                $expr = new Postfix($token->text, $expr, $token->span);
                continue;
            }
            return $expr;
        }
    }

    private function parseBrace(): Expr
    {
        $start = $this->advance();
        if ($this->accept(TokenKind::Symbol, '}')) {
            return new SetEnum([], $start->span);
        }
        $filter = $this->attempt(function () use ($start): SetFilter {
            $bound = $this->parseSingleBound(requireSet: true);
            $this->expectSymbol(':');
            $predicate = $this->parseExpr();
            $this->expectSymbol('}');
            return new SetFilter($bound, $predicate, $start->span);
        });
        if ($filter !== null) {
            return $filter;
        }
        $first = $this->parseExpr();
        if ($this->accept(TokenKind::Symbol, ':')) {
            $bounds = $this->parseBounds(requireSet: true);
            $this->expectSymbol('}');
            return new SetMap($first, $bounds, $start->span);
        }
        $elements = [$first];
        while ($this->accept(TokenKind::Symbol, ',')) {
            $elements[] = $this->parseExpr();
        }
        $this->expectSymbol('}');
        return new SetEnum($elements, $start->span);
    }

    private function parseBracket(): Expr
    {
        $start = $this->advance();
        if ($this->peek()->is(TokenKind::Identifier) && $this->peekAt(1)->isSymbol('|->')) {
            [$fields, $pairs] = $this->parseFields('|->');
            return $this->markParts(new RecordCtor($fields, $start->span), $pairs);
        }
        if ($this->peek()->is(TokenKind::Identifier) && $this->peekAt(1)->isSymbol(':')) {
            [$fields, $pairs] = $this->parseFields(':');
            return $this->markParts(new RecordSet($fields, $start->span), $pairs);
        }
        $function = $this->attempt(function () use ($start): FunctionCtor {
            $bounds = $this->parseBounds(requireSet: true);
            $this->expectSymbol('|->');
            $body = $this->parseExpr();
            $this->expectSymbol(']');
            return new FunctionCtor($bounds, $body, $start->span);
        });
        if ($function !== null) {
            return $function;
        }
        $expr = $this->parseExpr();
        if ($this->accept(TokenKind::Keyword, 'EXCEPT')) {
            $updates = [];
            do {
                $first = $this->position;
                $bang = $this->expectSymbol('!');
                $path = [];
                do {
                    if ($this->accept(TokenKind::Symbol, '.')) {
                        $path[] = $this->expectIdentifier()->text;
                        continue;
                    }
                    $this->expectSymbol('[');
                    $path[] = $this->parseExprList(']');
                } while ($this->peek()->isSymbol('.') || $this->peek()->isSymbol('['));
                $this->expectSymbol('=');
                $updates[] = $update = new ExceptUpdate($path, $this->parseExpr(), $bang->span);
                $this->mark($update, $first);
            } while ($this->accept(TokenKind::Symbol, ','));
            $this->expectSymbol(']');
            return new Except($expr, $updates, $start->span);
        }
        if ($this->accept(TokenKind::Symbol, '->')) {
            $range = $this->parseExpr();
            $this->expectSymbol(']');
            return new FunctionSet($expr, $range, $start->span);
        }
        $this->expectSymbol(']_');
        return new BoxAction($expr, $this->parseSubscript(), $start->span);
    }

    /** @return array{array<string, Expr>, array<string, array{int, int}>} the fields, and the tokens of each with its name */
    private function parseFields(string $separator): array
    {
        $fields = [];
        $pairs = [];
        do {
            $first = $this->position;
            $name = $this->expectIdentifier();
            if (isset($fields[$name->text])) {
                throw $this->error("Field `{$name->text}` appears twice", $name);
            }
            $this->expectSymbol($separator);
            $fields[$name->text] = $this->parseExpr();
            $pairs[$name->text] = [$first, $this->position];
        } while ($this->accept(TokenKind::Symbol, ','));
        $this->expectSymbol(']');
        return [$fields, $pairs];
    }

    private function parseAngle(): Expr
    {
        $start = $this->advance();
        $elements = [];
        if (!$this->peek()->isSymbol('>>') && !$this->peek()->isSymbol('>>_')) {
            do {
                $elements[] = $this->parseExpr();
            } while ($this->accept(TokenKind::Symbol, ','));
        }
        if ($this->accept(TokenKind::Symbol, '>>_')) {
            if (count($elements) !== 1) {
                throw $this->error('`<<A>>_v` takes exactly one action', $start);
            }
            return new AngleAction($elements[0], $this->parseSubscript(), $start->span);
        }
        $this->expectSymbol('>>');
        return new Tuple($elements, $start->span);
    }

    /** The `v` in `[A]_v`, `<<A>>_v` and `WF_v(A)`: a name, a tuple or a parenthesized expression. */
    private function parseSubscript(): Expr
    {
        $token = $this->peek();
        $start = $this->position;
        if ($token->is(TokenKind::Identifier)) {
            return $this->mark($this->parseName(hasArgs: false), $start);
        }
        if ($token->isSymbol('<<') || $token->isSymbol('(')) {
            return $this->mark($this->parsePrimary(), $start);
        }
        throw $this->error("Expected a subscript, found {$token->describe()}", $token);
    }

    /**
     * `x \in S, y, z \in T`, `<<a, b>> \in S`, or unbounded `x, y` when the set is optional.
     *
     * @return list<Bound>
     */
    private function parseBounds(bool $requireSet): array
    {
        $bounds = [];
        do {
            $start = $this->peek();
            if ($this->accept(TokenKind::Symbol, '<<')) {
                $names = $this->parseIdentifierList();
                $this->expectSymbol('>>');
                $this->expectSymbol('\in');
                $bounds[] = new Bound($names, true, $this->parseExpr(), $start->span);
                continue;
            }
            $names = [$this->expectIdentifier()->text];
            while ($this->peek()->isSymbol(',') && $this->peekAt(1)->is(TokenKind::Identifier)) {
                $this->advance();
                $names[] = $this->advance()->text;
            }
            if ($this->accept(TokenKind::Symbol, '\in')) {
                $bounds[] = new Bound($names, false, $this->parseExpr(), $start->span);
                continue;
            }
            if ($requireSet) {
                throw $this->error("Expected `\\in`, found {$this->peek()->describe()}");
            }
            $bounds[] = new Bound($names, false, null, $start->span);
        } while ($this->accept(TokenKind::Symbol, ','));
        return $bounds;
    }

    private function parseSingleBound(bool $requireSet): Bound
    {
        $start = $this->peek();
        if ($this->accept(TokenKind::Symbol, '<<')) {
            $names = $this->parseIdentifierList();
            $this->expectSymbol('>>');
            $isTuple = true;
        } else {
            $names = [$this->expectIdentifier()->text];
            $isTuple = false;
        }
        if ($this->accept(TokenKind::Symbol, '\in')) {
            return new Bound($names, $isTuple, $this->parseExpr(), $start->span);
        }
        if ($requireSet || $isTuple) {
            throw $this->error("Expected `\\in`, found {$this->peek()->describe()}");
        }
        return new Bound($names, false, null, $start->span);
    }

    /** @return list<string> */
    private function parseIdentifierList(): array
    {
        $names = [];
        do {
            $names[] = $this->expectIdentifier()->text;
        } while ($this->accept(TokenKind::Symbol, ','));
        return $names;
    }

    /**
     * Arguments of an operator call. An argument may be an operator symbol, as
     * in `FoldSet(+, 0, S)`.
     *
     * @return list<Expr>
     */
    private function parseArguments(): array
    {
        $args = [];
        do {
            $token = $this->peek();
            $following = $this->peekAt(1);
            $isOperator = $token->kind === TokenKind::Symbol
                && (isset(Operators::INFIX[$token->text]) || in_array($token->text, ['-', '~', '[]', '<>'], true));
            if ($isOperator && ($following->isSymbol(',') || $following->isSymbol(')'))) {
                $this->advance();
                $args[] = $this->mark(new OpApply($token->text, [], [], $token->span), $this->position - 1);
                continue;
            }
            $args[] = $this->parseExpr();
        } while ($this->accept(TokenKind::Symbol, ','));
        $this->expectSymbol(')');
        return $args;
    }

    /** @return list<Expr> */
    private function parseExprList(string $closer): array
    {
        $items = [];
        do {
            $items[] = $this->parseExpr();
        } while ($this->accept(TokenKind::Symbol, ','));
        $this->expectSymbol($closer);
        return $items;
    }

    /**
     * Runs a parse that may not apply and rewinds when it fails.
     *
     * @template T
     * @param callable(): T $parse
     * @return T|null
     */
    private function attempt(callable $parse): mixed
    {
        $position = $this->position;
        $offside = $this->offside;
        try {
            return $parse();
        } catch (TlaSyntaxError) {
            $this->position = $position;
            $this->offside = $offside;
            return null;
        }
    }

    // Extents

    /**
     * Records that a node goes from a token to the last one read.
     *
     * @template T of object
     * @param T $node
     * @return T
     */
    private function mark(object $node, int $start): object
    {
        $this->extents?->add($node, $this->extent($start, $this->position));
        return $node;
    }

    /** @param int $end the position after its last token */
    private function markPart(object $node, int|string $part, int $start, int $end): void
    {
        $this->extents?->addPart($node, $part, $this->extent($start, $end));
    }

    /**
     * @template T of object
     * @param T $node
     * @param array<array-key, array{int, int}> $parts first token of each, and the one after it
     * @return T
     */
    private function markParts(object $node, array $parts): object
    {
        foreach ($this->extents === null ? [] : $parts as $part => [$start, $end]) {
            $this->markPart($node, $part, $start, $end);
        }
        return $node;
    }

    /** @return array{int, int, int, int} */
    private function extent(int $start, int $end): array
    {
        $first = $this->tokens[$start]->span;
        return [$first->line, $first->column, ...$this->ends[max($start, $end - 1)]];
    }

    // Tokens

    /** The next token, or a virtual end of input when the token is offside of the current bullet. */
    private function peek(): Token
    {
        $token = $this->tokens[$this->position];
        if ($this->offside !== [] && $token->span->column <= $this->offside[array_key_last($this->offside)]
            && $token->kind !== TokenKind::Eof) {
            return new Token(TokenKind::Eof, '', $token->span);
        }
        return $token;
    }

    private function peekRaw(): Token
    {
        return $this->tokens[$this->position];
    }

    private function peekAt(int $ahead): Token
    {
        return $this->tokens[min($this->position + $ahead, count($this->tokens) - 1)];
    }

    private function advance(): Token
    {
        $token = $this->peek();
        if ($token->kind !== TokenKind::Eof) {
            $this->position++;
        }
        return $token;
    }

    private function accept(TokenKind $kind, string $text): bool
    {
        if ($this->peek()->is($kind, $text)) {
            $this->advance();
            return true;
        }
        return false;
    }

    private function expectSymbol(string $text): Token
    {
        $token = $this->peek();
        if (!$token->isSymbol($text)) {
            throw $this->error("Expected `{$text}`, found {$token->describe()}", $token);
        }
        return $this->advance();
    }

    private function expectKeyword(string $text): Token
    {
        $token = $this->peek();
        if (!$token->isKeyword($text)) {
            throw $this->error("Expected `{$text}`, found {$token->describe()}", $token);
        }
        return $this->advance();
    }

    private function expectKind(TokenKind $kind, string $what): Token
    {
        $token = $this->peek();
        if ($token->kind !== $kind) {
            throw $this->error("Expected {$what}, found {$token->describe()}", $token);
        }
        return $this->advance();
    }

    private function expectIdentifier(): Token
    {
        return $this->expectKind(TokenKind::Identifier, 'a name');
    }

    private function error(string $message, ?Token $token = null): TlaSyntaxError
    {
        return new TlaSyntaxError($message, ($token ?? $this->peek())->span);
    }
}
