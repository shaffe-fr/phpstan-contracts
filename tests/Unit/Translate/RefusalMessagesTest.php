<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Unit\Translate;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\ParentConnectingVisitor;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;

/**
 * Every refusal of a constant says what to write instead: the last sentence of each message that a
 * `new ConstantRefusal(...)` in src can build is an instruction. The test reads the source, so it covers
 * the messages that no fixture or corpus entry reaches. A message is followed through sprintf(), `.`,
 * ternaries, match arms, local variables and the arguments of local closures that build the refusal.
 */
final class RefusalMessagesTest extends TestCase
{
    /** The verbs an instruction starts with. */
    private const VERBS = [
        'Add', 'Back', 'Break', 'Compare', 'Create', 'Declare', 'Extend', 'Fix', 'Give', 'Import', 'Implement', 'Keep', 'Let',
        'Make', 'Move', 'Name', 'Read', 'Remove', 'Rename', 'Shift', 'Spread', 'Split', 'Use', 'Write',
    ];

    /** A refusal that reports a bug of the extension, not a construct of the user's code. */
    private const BUG_REPORT = 'This is a bug of phpstan-contracts; please report it.';

    public function testEveryRefusalOfAConstantSaysWhatToWrite(): void
    {
        $parser = (new ParserFactory())->createForHostVersion();
        $finder = new NodeFinder();
        $sites = 0;
        $failures = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__ . '/../../../src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $ast = $parser->parse((string) file_get_contents($file->getPathname())) ?? [];
            $traverser = new NodeTraverser(new ParentConnectingVisitor());
            $ast = $traverser->traverse($ast);
            foreach ($finder->findInstanceOf($ast, Expr\New_::class) as $new) {
                if (!$new->class instanceof Node\Name || $new->class->getLast() !== 'ConstantRefusal') {
                    continue;
                }
                $sites++;
                $where = $file->getFilename() . ':' . $new->getStartLine();
                $message = self::argument($new->args, 1, 'message');
                $tails = $message === null ? [null] : $this->tails($message, $finder);
                foreach ($tails as $tail) {
                    $failure = self::check($tail);
                    if ($failure !== null) {
                        $failures[] = $where . ': ' . $failure;
                    }
                }
            }
        }

        self::assertGreaterThan(80, $sites, 'The test finds the refusals of the constant evaluator.');
        self::assertSame([], array_values(array_unique($failures)));
    }

    private static function check(?string $tail): ?string
    {
        if ($tail === null) {
            return 'the end of the message cannot be followed to a string literal';
        }
        $text = rtrim($tail);
        if (str_ends_with($text, self::BUG_REPORT)) {
            return null;
        }
        if (!str_ends_with($text, '.')) {
            return sprintf('the message ends with "%s", not with a sentence', substr($text, -60));
        }
        $sentences = preg_split('/(?<=[.:])\s+(?=[A-Z])/', $text) ?: [$text];
        $last = (string) end($sentences);
        $verb = strtok($last, ' ,');
        if (!in_array($verb, self::VERBS, true)) {
            return sprintf('the last sentence "%s" does not say what to write', $last);
        }

        return null;
    }

    /**
     * The texts the expression can end with; null for an end that cannot be followed.
     *
     * @return list<?string>
     */
    private function tails(Expr $expr, NodeFinder $finder): array
    {
        if ($expr instanceof Node\Scalar\String_) {
            return [$expr->value];
        }
        if ($expr instanceof Expr\BinaryOp\Concat) {
            $right = $this->tails($expr->right, $finder);
            // An empty right side, such as `$x ? '' : ...`, leaves the end to the left side.
            return array_merge(...array_map(fn (?string $tail): array => $tail === '' ? $this->tails($expr->left, $finder) : [$tail], $right));
        }
        if ($expr instanceof Expr\Ternary) {
            return [...$this->tails($expr->if ?? $expr->cond, $finder), ...$this->tails($expr->else, $finder)];
        }
        if ($expr instanceof Expr\Match_) {
            return array_merge(...array_map(fn (Node\MatchArm $arm): array => $arm->body instanceof Expr\Throw_ ? [] : $this->tails($arm->body, $finder), $expr->arms));
        }
        if ($expr instanceof Expr\FuncCall && $expr->name instanceof Node\Name && $expr->name->toLowerString() === 'sprintf') {
            $format = self::argument($expr->args, 0, 'format');
            if ($format === null) {
                return [null];
            }
            $tails = [];
            foreach ($this->tails($format, $finder) as $tail) {
                if ($tail !== null && preg_match('/%s\s*$/', $tail) === 1) {
                    // The format ends with its last argument.
                    $last = $expr->args[count($expr->args) - 1] ?? null;
                    $tails = [...$tails, ...($last instanceof Node\Arg ? $this->tails($last->value, $finder) : [null])];
                    continue;
                }
                $tails[] = $tail;
            }

            return $tails;
        }
        if ($expr instanceof Expr\Variable && is_string($expr->name)) {
            return $this->variable($expr, $expr->name, null, $finder);
        }
        if ($expr instanceof Expr\ArrayDimFetch && $expr->var instanceof Expr\Variable && is_string($expr->var->name) && $expr->dim instanceof Node\Scalar\Int_) {
            return $this->variable($expr, $expr->var->name, $expr->dim->value, $finder);
        }

        return [null];
    }

    /**
     * A local variable (or an element of it) through its assignments in the enclosing function, or the
     * parameter of a local closure through the arguments of its calls.
     *
     * @return list<?string>
     */
    private function variable(Node $use, string $name, ?int $dim, NodeFinder $finder): array
    {
        $function = $use->getAttribute('parent');
        while ($function instanceof Node && !$function instanceof Node\FunctionLike) {
            $function = $function->getAttribute('parent');
        }
        if (!$function instanceof Node\FunctionLike) {
            return [null];
        }
        foreach ($function->getParams() as $position => $param) {
            if (!$param->var instanceof Expr\Variable || $param->var->name !== $name || $dim !== null) {
                continue;
            }
            $assign = $function->getAttribute('parent');
            if (!$function instanceof Expr || !$assign instanceof Expr\Assign || !$assign->var instanceof Expr\Variable || !is_string($assign->var->name)) {
                return [null];
            }
            $closure = $assign->var->name;
            $scope = $assign->getAttribute('parent');
            while ($scope instanceof Node && !$scope instanceof Node\FunctionLike) {
                $scope = $scope->getAttribute('parent');
            }
            $tails = [];
            foreach ($scope instanceof Node ? $finder->find($scope, static fn (Node $node): bool => $node instanceof Expr\FuncCall && $node->name instanceof Expr\Variable && $node->name->name === $closure) : [] as $call) {
                assert($call instanceof Expr\FuncCall);
                $argument = self::argument($call->args, $position, $name);
                $tails = [...$tails, ...($argument === null ? [null] : $this->tails($argument, $finder))];
            }

            return $tails === [] ? [null] : $tails;
        }
        $tails = [];
        foreach ($finder->find($function->getStmts() ?? [], static fn (Node $node): bool => $node instanceof Expr\Assign && $node->var instanceof Expr\Variable && $node->var->name === $name) as $assign) {
            assert($assign instanceof Expr\Assign);
            $values = $dim === null ? [$assign->expr] : self::elements($assign->expr, $dim);
            foreach ($values as $value) {
                $tails = [...$tails, ...($value === null ? [null] : $this->tails($value, $finder))];
            }
        }

        return $tails === [] ? [null] : $tails;
    }

    /**
     * The element $dim of each array literal the expression can be.
     *
     * @return list<?Expr>
     */
    private static function elements(Expr $expr, int $dim): array
    {
        if ($expr instanceof Expr\Match_) {
            return array_merge(...array_map(static fn (Node\MatchArm $arm): array => self::elements($arm->body, $dim), $expr->arms));
        }
        if ($expr instanceof Expr\Array_) {
            return [isset($expr->items[$dim]) ? $expr->items[$dim]->value : null];
        }

        return [null];
    }

    /**
     * @param array<Node> $args
     */
    private static function argument(array $args, int $position, string $name): ?Expr
    {
        foreach ($args as $index => $arg) {
            if (!$arg instanceof Node\Arg) {
                return null;
            }
            if ($arg->name !== null ? $arg->name->toString() === $name : $index === $position) {
                return $arg->value;
            }
        }

        return null;
    }
}
