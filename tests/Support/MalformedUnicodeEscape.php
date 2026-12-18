<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Support;

use PhpParser\Error;
use PhpParser\Node\Scalar\String_;
use PhpParser\ParserFactory;

/**
 * php-parser 5.9.0 reads a malformed `\u{` escape such as "\u{zz}" as text and leaves the refusal to the
 * extension; 5.10.0 rejects the whole file with a parse error. PHPStan 2.3.x bundles 5.9.0 in its phar and
 * PHPStan 2.4.0 bundles 5.10.0, but a test process loads the copy in vendor, for the tests and for PHPStan's
 * reflection alike. The tests that reach such an escape through a parser ask the loaded one how it reads it.
 */
final class MalformedUnicodeEscape
{
    public const PARSE_ERROR = 'Invalid UTF-8 codepoint escape sequence';

    private static ?bool $rejected = null;

    /**
     * Whether the loaded php-parser rejects "\u{zz}" with a parse error, for the whole process.
     */
    public static function parserRejects(): bool
    {
        if (self::$rejected === null) {
            try {
                (new ParserFactory())->createForNewestSupportedVersion()->parse('<?php "\u{zz}";');
                self::$rejected = false;
            } catch (Error) {
                self::$rejected = true;
            }
        }

        return self::$rejected;
    }

    /**
     * The node php-parser 5.9.0 builds for the double-quoted literal "\u{zz}", built without a parser.
     */
    public static function node(): String_
    {
        return new String_('\u{zz}', ['kind' => String_::KIND_DOUBLE_QUOTED, 'rawValue' => '"\u{zz}"']);
    }

    /**
     * $code with the backslash of each malformed `\u{` escape removed, so that both parsers read the
     * declarations of the file. For reading names only: the text no longer holds the escape.
     */
    public static function neutralised(string $code): string
    {
        return (string) preg_replace_callback(
            '/\\\\(?:\\\\|u\{(?![0-9a-fA-F]+\}))/',
            static fn (array $match): string => $match[0] === '\\\\' ? $match[0] : 'u{',
            $code,
        );
    }
}
