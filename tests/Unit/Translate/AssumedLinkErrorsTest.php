<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Unit\Translate;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * The file check accepts a class-like whose linking PHP can still reject only for the errors PHPStan
 * reports at level 0 (design section 0 and 5.3): an incompatible signature, an abstract method left
 * unimplemented, a final member overridden, and so on. This test pins that assumption to the installed
 * PHPStan: each fixture of `tests/Fixtures/LinkErrors` has one such error, and PHPStan must report it with
 * its identifier, as a user's level-0 run would. A PHPStan upgrade that stops reporting one fails here
 * before the assumption silently stops holding. PHPStan 2.3.0 to 2.3.5 do not report
 * `classConstant.nativeType`, which is why composer.json requires 2.3.6, and the CI job of the minimum runs it.
 */
final class AssumedLinkErrorsTest extends TestCase
{
    /** Fixture file (without `.php`) => the identifier PHPStan reports for it. */
    private const IDENTIFIERS = [
        'ClassConstantFinal' => 'classConstant.final',
        'ClassConstantFinal_TraitAgainstInterface' => 'classConstant.final',
        'ClassConstantNativeType' => 'classConstant.nativeType',
        'ClassConstantVisibility' => 'classConstant.visibility',
        'MethodVisibility' => 'method.visibility',
        'MethodVisibility_TraitAgainstParent' => 'method.visibility',
        'PropertyVisibility' => 'property.visibility',
        'MethodChildParameterType' => 'method.childParameterType',
        'MethodChildParameterType_AbstractTraitOwnMethod' => 'method.childParameterType',
        'MethodChildParameterType_AbstractTraitOwnMethodEnum' => 'method.childParameterType',
        'MethodChildReturnType' => 'method.childReturnType',
        'MethodAbstract' => 'method.abstract',
        'MethodAbstract_Enum' => 'method.abstract',
        'MethodAbstractOverridingNonAbstract' => 'method.abstractOverridingNonAbstract',
        'MethodStatic' => 'method.static',
        'MethodStatic_AbstractTraitOwnMethod' => 'method.static',
        'MethodNonStatic' => 'method.nonStatic',
        'PropertyStatic' => 'property.static',
        'MethodParentMethodFinal' => 'method.parentMethodFinal',
        'MethodParentMethodFinal_Trait' => 'method.parentMethodFinal',
        'PropertyReadWrite' => 'property.readWrite',
        'PropertyNativeType' => 'property.nativeType',
        'MethodTentativeReturnType' => 'method.tentativeReturnType',
        'ClassSerializable' => 'class.serializable',
        'MethodOverride' => 'method.override',
        'ClassReadOnly' => 'class.readOnly',
        'ClassNonReadOnly' => 'class.nonReadOnly',
        'ClassExtendsFinal' => 'class.extendsFinal',
        'ClassExtendsFinal_BuiltIn' => 'class.extendsFinal',
        'ClassExtendsInterface' => 'class.extendsInterface',
        'ClassExtendsTrait' => 'class.extendsTrait',
        'ClassExtendsEnum' => 'class.extendsEnum',
        'ClassImplementsClass' => 'classImplements.class',
        'ClassImplementsTrait' => 'classImplements.trait',
        'ClassImplementsEnum' => 'classImplements.enum',
        'InterfaceExtendsClass' => 'interfaceExtends.class',
        'TraitUseClass' => 'traitUse.class',
        'TraitUseInterface' => 'traitUse.interface',
        'EnumMagicMethod' => 'enum.magicMethod',
    ];

    public function testPhpStanReportsTheLinkErrorsTheFileCheckLeavesToIt(): void
    {
        $root = dirname(__DIR__, 3);
        $fixtures = $root . '/tests/Fixtures/LinkErrors';
        $files = array_map(static fn (string $path): string => basename($path, '.php'), glob($fixtures . '/*.php') ?: []);
        sort($files);
        $expected = array_keys(self::IDENTIFIERS);
        sort($expected);
        self::assertSame($expected, $files, 'Every fixture has its identifier, and every identifier its fixture.');

        $process = new Process([PHP_BINARY, $root . '/vendor/bin/phpstan', 'analyse', '--level=0', '--error-format=json', '--no-progress', '--memory-limit=1G', '-c', $root . '/tests/config/link-errors.neon', $fixtures], $root);
        $process->setTimeout(300);
        $process->run();
        /** @var array{files?: array<string, array{messages: list<array{identifier?: string}>}>, errors?: list<string>}|null $report */
        $report = json_decode($process->getOutput(), true);
        self::assertIsArray($report, 'PHPStan prints its report: ' . $process->getErrorOutput());
        self::assertSame([], $report['errors'] ?? [], 'PHPStan analyses the fixtures without an internal error.');

        $reported = [];
        foreach ($report['files'] ?? [] as $file => $result) {
            // A trait is reported in the context of each class that uses it: "T.php (in context of class C)".
            $name = basename((string) preg_replace('/ \(in context of .*\)$/', '', $file), '.php');
            foreach ($result['messages'] as $message) {
                $reported[$name][] = $message['identifier'] ?? '';
            }
        }
        $version = trim((new Process([PHP_BINARY, $root . '/vendor/bin/phpstan', '--version'], $root))->mustRun()->getOutput());
        foreach (self::IDENTIFIERS as $file => $identifier) {
            self::assertContains($identifier, $reported[$file] ?? [], sprintf('%s no longer reports %s on tests/Fixtures/LinkErrors/%s.php.', $version, $identifier, $file));
        }
    }
}
