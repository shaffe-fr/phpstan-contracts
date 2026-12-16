<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Unit\Translate;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;
use PhpstanContracts\Translate\InitializerInterpreter;
use PHPUnit\Framework\TestCase;

/**
 * Every expression node class of the installed php-parser is classified for the syntax pass of the file
 * check: accepted under a condition ({@see InitializerInterpreter::SYNTAX_PRODUCTIONS}), or refused for a
 * reason listed here. A node class that php-parser adds fails this test until someone checks what PHP's
 * compiler does with it in a constant expression; until then the syntax pass refuses it.
 */
final class SyntaxProductionsTest extends TestCase
{
    private const REJECTED = 'PHP rejects it in a constant expression';

    private const FROM_8_5 = 'PHP accepts it in a constant expression only from PHP 8.5, in some forms';

    /** @var array<class-string<Node>, string> */
    private const REFUSED = [
        Expr\ArrowFunction::class => self::REJECTED,
        Expr\Assign::class => self::REJECTED,
        Expr\AssignOp\BitwiseAnd::class => self::REJECTED,
        Expr\AssignOp\BitwiseOr::class => self::REJECTED,
        Expr\AssignOp\BitwiseXor::class => self::REJECTED,
        Expr\AssignOp\Coalesce::class => self::REJECTED,
        Expr\AssignOp\Concat::class => self::REJECTED,
        Expr\AssignOp\Div::class => self::REJECTED,
        Expr\AssignOp\Minus::class => self::REJECTED,
        Expr\AssignOp\Mod::class => self::REJECTED,
        Expr\AssignOp\Mul::class => self::REJECTED,
        Expr\AssignOp\Plus::class => self::REJECTED,
        Expr\AssignOp\Pow::class => self::REJECTED,
        Expr\AssignOp\ShiftLeft::class => self::REJECTED,
        Expr\AssignOp\ShiftRight::class => self::REJECTED,
        Expr\AssignRef::class => self::REJECTED,
        Expr\BinaryOp\Pipe::class => self::REJECTED,
        Expr\Cast\Array_::class => self::FROM_8_5,
        Expr\Cast\Bool_::class => self::FROM_8_5,
        Expr\Cast\Double::class => self::FROM_8_5,
        Expr\Cast\Int_::class => self::FROM_8_5,
        Expr\Cast\Object_::class => self::FROM_8_5,
        Expr\Cast\String_::class => self::FROM_8_5,
        Expr\Cast\Unset_::class => 'PHP 8 rejects the cast everywhere',
        Expr\Cast\Void_::class => 'PHP accepts the cast as a statement only',
        Expr\Clone_::class => self::REJECTED,
        Expr\Closure::class => self::FROM_8_5,
        Expr\Empty_::class => self::REJECTED,
        Expr\Error::class => 'php-parser makes it only when it recovers from a parse error',
        Expr\ErrorSuppress::class => self::REJECTED,
        Expr\Eval_::class => self::REJECTED,
        Expr\Exit_::class => self::REJECTED,
        Expr\FuncCall::class => self::FROM_8_5,
        Expr\Include_::class => self::REJECTED,
        Expr\Instanceof_::class => self::REJECTED,
        Expr\Isset_::class => self::REJECTED,
        Expr\List_::class => 'it is the target of an assignment, never a value',
        Expr\Match_::class => self::REJECTED,
        Expr\MethodCall::class => self::REJECTED,
        Expr\NullsafeMethodCall::class => self::REJECTED,
        Expr\PostDec::class => self::REJECTED,
        Expr\PostInc::class => self::REJECTED,
        Expr\PreDec::class => self::REJECTED,
        Expr\PreInc::class => self::REJECTED,
        Expr\Print_::class => self::REJECTED,
        Expr\ShellExec::class => self::REJECTED,
        Expr\StaticCall::class => self::FROM_8_5,
        Expr\StaticPropertyFetch::class => self::REJECTED,
        Expr\Throw_::class => self::REJECTED,
        Expr\Variable::class => self::REJECTED,
        Expr\YieldFrom::class => self::REJECTED,
        Expr\Yield_::class => self::REJECTED,
        Scalar\InterpolatedString::class => self::REJECTED,
    ];

    public function testEveryExpressionNodeOfPhpParserIsClassified(): void
    {
        $root = dirname((string) (new \ReflectionClass(Node::class))->getFileName()) . '/Node/';
        $unclassified = [];
        $found = [];
        foreach (['Expr', 'Scalar'] as $directory) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . $directory, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                    continue;
                }
                $class = 'PhpParser\\Node\\' . str_replace('/', '\\', substr(str_replace('\\', '/', $file->getPathname()), strlen(str_replace('\\', '/', $root)), -4));
                if (!class_exists($class)) {
                    continue;
                }
                $reflection = new \ReflectionClass($class);
                // Abstract classes, and the aliases php-parser keeps for old names, are no node of a parse.
                if ($reflection->isAbstract() || $reflection->getName() !== $class) {
                    continue;
                }
                $found[] = $class;
                if (!in_array($class, InitializerInterpreter::SYNTAX_PRODUCTIONS, true) && !array_key_exists($class, self::REFUSED)) {
                    $unclassified[] = $class;
                }
            }
        }

        self::assertSame([], $unclassified, 'Check what PHP\'s compiler does with these node classes in a constant expression, then list them in SYNTAX_PRODUCTIONS with their condition, or here.');
        self::assertSame([], array_values(array_diff([...InitializerInterpreter::SYNTAX_PRODUCTIONS, ...array_keys(self::REFUSED)], $found)), 'Every class listed is a node class of the installed php-parser.');
        self::assertSame([], array_values(array_intersect(InitializerInterpreter::SYNTAX_PRODUCTIONS, array_keys(self::REFUSED))), 'No class is both accepted and refused.');
    }
}
