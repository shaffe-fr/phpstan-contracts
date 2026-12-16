<?php

declare(strict_types=1);

namespace PhpstanContracts\Tests\Rule;

use PhpstanContracts\Tests\Fixtures\RelativeNames\RelativeNames;
use PhpstanContracts\Tests\Support\RuleFixtureTestCase;
use RelativeNamesInTheGlobalNamespace;

/**
 * A contract string is not name-resolved, so a relative or qualified name arrives as written. It is read
 * as PHP reads it in the namespace of the method: in a namespace, `namespace\PHP_INT_MAX`, `namespace\true`
 * and `namespace\Lim` name that namespace's constant or class, never the built-in or global one, and
 * `\self` does not compile. In the global namespace, `namespace\` names the global namespace.
 */
final class RelativeNameRuleTest extends RuleFixtureTestCase
{
    private const NS = 'PhpstanContracts\Tests\Fixtures\RelativeNames';

    private const ONLY_IN_ITS_NAMESPACE = 'PHP reads a qualified, relative or imported name in its own namespace only, with no fallback to the global constant, and throws an Error when that namespace does not declare it.';

    public function testRelativeNamesInANamespaceAreReadInThatNamespace(): void
    {
        $this->assertOutcomes([
            RelativeNames::class => [
                'relativeConstant' => ['contracts.unsupported: Constant ' . self::NS . '\PHP_INT_MAX is not part of the verified subset: it is not the built-in constant PHP_INT_MAX. ' . self::ONLY_IN_ITS_NAMESPACE . ' Write \PHP_INT_MAX to read the built-in constant.'],
                'relativeConstantInRequires' => ['contracts.unsupported: Constant ' . self::NS . '\PHP_INT_MIN is not part of the verified subset: it is not the built-in constant PHP_INT_MIN. ' . self::ONLY_IN_ITS_NAMESPACE . ' Write \PHP_INT_MIN to read the built-in constant.'],
                'relativeIntSize' => ['contracts.unsupported: Constant ' . self::NS . '\PHP_INT_SIZE is not part of the verified subset: it is not the built-in constant PHP_INT_SIZE. ' . self::ONLY_IN_ITS_NAMESPACE . ' Writing \PHP_INT_SIZE would read the built-in constant, which is refused too: it can be read in a verified method or a contract only through a class constant. Declare private const INT_SIZE = PHP_INT_SIZE; and read self::INT_SIZE.'],
                'relativeMathConstant' => ['contracts.unsupported: Constant ' . self::NS . '\M_1_PI is not part of the verified subset: it is not the built-in constant M_1_PI. ' . self::ONLY_IN_ITS_NAMESPACE . ' Writing \M_1_PI would read the built-in constant, which is refused too: it can be read in a verified method or a contract only through a class constant. Declare private const M_1_PI = M_1_PI; and read self::M_1_PI.'],
                'relativeStrlen' => ['contracts.unsupported: Call to ' . self::NS . '\strlen() is not part of the verified subset: purity cannot be established.'],
                'relativeInArray' => ['contracts.unsupported: Call to ' . self::NS . '\in_array() is not part of the verified subset: purity cannot be established.'],
                'relativeImplies' => ['contracts.unsupported: Call to ' . self::NS . '\implies() is not part of the verified subset: purity cannot be established.'],
                'relativeTrue' => ['contracts.unsupported: Constant ' . self::NS . '\true is not part of the verified subset: it is not the built-in constant true. ' . self::ONLY_IN_ITS_NAMESPACE . ' Write true to read the built-in constant.'],
                'relativeNull' => ['contracts.unsupported: Constant ' . self::NS . '\null is not part of the verified subset: it is not the built-in constant null. ' . self::ONLY_IN_ITS_NAMESPACE . ' Write null to read the built-in constant.'],
                'relativeFalseInRequires' => ['contracts.unsupported: Constant ' . self::NS . '\false is not part of the verified subset: it is not the built-in constant false. ' . self::ONLY_IN_ITS_NAMESPACE . ' Write false to read the built-in constant.'],
                'relativeTrueInATernary' => ['contracts.unsupported: Constant ' . self::NS . '\true is not part of the verified subset'],
                'relativeTrueAsAMatchSubject' => ['contracts.unsupported: Constant ' . self::NS . '\true is not part of the verified subset'],
                'relativeClass' => ['contracts.invalidContract: Cannot resolve class ' . self::NS . '\Lim; write its fully qualified name.'],
                'fullyQualifiedSelf' => ["contracts.invalidContract: '\\self' is an invalid class name, which PHP refuses to compile; write self."],
                'relativeSelf' => ["contracts.invalidContract: 'namespace\\self' is an invalid class name, which PHP refuses to compile; write self."],
                'fullyQualifiedStatic' => ["contracts.invalidContract: '\\static' is an invalid class name, which PHP refuses to compile; write static."],
                'fullyQualifiedFunctionOfAnotherNamespace' => ['contracts.unsupported: Call to Nope\in_array() is not part of the verified subset: purity cannot be established.'],
                'qualifiedFunction' => ['contracts.unsupported: Call to ' . self::NS . '\Nope\in_array() is not part of the verified subset: purity cannot be established.'],
            ],
        ]);
    }

    public function testRelativeNamesInTheGlobalNamespaceAreTheGlobalNames(): void
    {
        $this->assertOutcomes([
            RelativeNamesInTheGlobalNamespace::class => [
                'relativeConstant' => [],
                'relativeConstantInRequires' => [],
                'relativeStrlen' => [],
                'relativeInArray' => [],
                'relativeImplies' => [],
                'relativeTrue' => [],
                'relativeNull' => [],
                'relativeFalseInRequires' => ['contracts.contradictoryRequires'],
                'relativeTrueInATernary' => [],
                'relativeTrueAsAMatchSubject' => [],
                'relativeClass' => [],
                'fullyQualifiedFunctionOfAnotherNamespace' => ['contracts.unsupported: Call to Nope\in_array() is not part of the verified subset: purity cannot be established.'],
                'qualifiedFunction' => ['contracts.unsupported: Call to Nope\in_array() is not part of the verified subset: purity cannot be established.'],
            ],
        ]);
    }
}
