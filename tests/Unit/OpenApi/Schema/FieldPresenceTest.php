<?php

declare(strict_types = 1);

namespace Tests\Unit\OpenApi\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use SineMacula\ApiToolkit\OpenApi\Schema\FieldPresence;
use Tests\TestCase;

/**
 * Tests for the field presence reader.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(FieldPresence::class)]
final class FieldPresenceTest extends TestCase
{
    /**
     * Provide token lists with the presence each one implies.
     *
     * @return iterable<string, array{0: list<string>, 1: bool, 2: bool, 3: bool}>
     */
    public static function presenceProvider(): iterable
    {
        yield from [
            'required'             => [['required', 'string'], true, true, false],
            'present'              => [['present', 'array'], true, false, false],
            'filled'               => [['filled'], false, true, false],
            'nullable'             => [['nullable', 'string'], false, false, true],
            'nullable required'    => [['nullable', 'required'], true, true, false],
            'nullable filled'      => [['filled', 'nullable'], false, true, false],
            'nullable present'     => [['present', 'nullable'], true, false, true],
            'sometimes required'   => [['sometimes', 'required', 'nullable'], false, true, false],
            'sometimes present'    => [['sometimes', 'present'], false, false, false],
            'excludable required'  => [['exclude_if:kind,a', 'required', 'nullable'], false, false, true],
            'excludable present'   => [['present', 'exclude_unless:kind,a'], false, false, false],
            'excludable filled'    => [['filled', 'exclude_with:kind'], false, false, false],
            'required with'        => [['required_with:a', 'nullable'], false, false, true],
            'accepted'             => [['accepted'], true, true, false],
            'nullable declined'    => [['nullable', 'declined'], true, true, false],
            'sometimes accepted'   => [['sometimes', 'accepted', 'nullable'], false, true, false],
            'sometimes declined'   => [['declined', 'sometimes'], false, true, false],
            'untranslatable rules' => [['timezone', 'starts_with:a'], false, false, false],
        ];
    }

    /**
     * Test that a field's rules decide its presence, emptiness and nullability.
     *
     * @param  list<string>  $tokens
     * @param  bool  $required
     * @param  bool  $rejectsEmpty
     * @param  bool  $acceptsNull
     * @return void
     */
    #[DataProvider('presenceProvider')]
    public function testRulesGovernTheFieldsPresence(array $tokens, bool $required, bool $rejectsEmpty, bool $acceptsNull): void
    {
        $presence = new FieldPresence;

        self::assertSame($required, $presence->isRequired($tokens));
        self::assertSame($rejectsEmpty, $presence->rejectsEmpty($tokens));
        self::assertSame($acceptsNull, $presence->acceptsNull($tokens));
    }

    /**
     * Provide fields beneath `address` with whether each refuses its absence.
     *
     * @return iterable<string, array{0: list<string>, 1: bool, 2: bool}>
     */
    public static function ancestorDemandProvider(): iterable
    {
        yield from [
            'required'                      => [['required', 'string'], true, true],
            'nullable required'             => [['nullable', 'required'], true, true],
            'present'                       => [['present'], true, true],
            'accepted'                      => [['accepted'], true, true],
            'declined'                      => [['declined'], true, true],
            'sometimes accepted'            => [['sometimes', 'accepted'], false, false],
            'sometimes required'            => [['sometimes', 'required'], false, false],
            'excludable required'           => [['required', 'exclude_if:a,x'], false, false],
            'optional'                      => [['nullable', 'string'], false, false],
            'filled'                        => [['filled'], false, false],
            'required with within'          => [['required_with:address.zip'], false, false],
            'required with all within'      => [['required_with_all:address.zip'], false, false],
            'required without within'       => [['required_without:address.zip'], true, true],
            'required without deeper'       => [['required_without:address.zip.code'], true, true],
            'required without the ancestor' => [['required_without:address'], true, false],
            'required without an index'     => [['required_without:address.0'], true, false],
            'required without a big index'  => [['required_without:address.12'], true, false],
            'required without beneath one'  => [['required_without:address.0.zip'], true, false],
            'required without a padded key' => [['required_without:address.01'], true, true],
            'required without outside'      => [['required_without:other'], false, false],
            'required without a lookalike'  => [['required_without:addressee,addresses.zip'], false, false],
            'required without any within'   => [['required_without:other,address.zip'], true, true],
            'required without quoted'       => [['required_without:"address.zip"'], true, true],
            'required without a colon'      => [['required_without:other:x,address.zip'], true, true],
            'required without all within'   => [['required_without_all:address.zip,address.street'], true, true],
            'required without all indexed'  => [['required_without_all:address.zip,address.0'], true, false],
            'required without all mixed'    => [['required_without_all:address.zip,other'], false, false],
            'sometimes required without'    => [['required_without:address.zip', 'sometimes'], false, false],
            'required if'                   => [['required_if:address.type,x'], false, false],
            'required unless within'        => [['required_unless:address.type,x'], true, true],
            'required unless an index'      => [['required_unless:address.0,x'], true, false],
            'required unless null'          => [['required_unless:address.type,NULL,x'], false, false],
            'required unless outside'       => [['required_unless:other,x'], false, false],
            'required if null'              => [['required_if:address.type,null'], false, false],
            'present if null'               => [['present_if:address.type,null'], true, true],
            'present if'                    => [['present_if:address.type,x'], false, false],
            'present unless within'         => [['present_unless:address.type,x'], true, true],
            'present unless an index'       => [['present_unless:address.0,x'], true, false],
            'present unless null'           => [['present_unless:address.type,null'], false, false],
            'required if accepted'          => [['required_if_accepted:address.type'], false, false],
            'missing if null'               => [['missing_if:address.type,null'], false, false],
            'missing unless'                => [['missing_unless:address.type,x'], false, false],
        ];
    }

    /**
     * Test that a field refuses bodies missing or emptying its ancestor.
     *
     * @param  list<string>  $tokens
     * @param  bool  $ancestor
     * @param  bool  $namedKey
     * @return void
     */
    #[DataProvider('ancestorDemandProvider')]
    public function testAFieldDemandsAnAncestorItsRulesRequireWhenMissing(array $tokens, bool $ancestor, bool $namedKey): void
    {
        $presence = new FieldPresence;

        self::assertSame($ancestor, $presence->demandsAncestor($tokens, 'address'));
        self::assertSame($namedKey, $presence->demandsNamedKey($tokens, 'address'));
    }

    /**
     * Test that a value rule naming a field called null compares that field
     * with its values alone.
     *
     * @return void
     */
    public function testValueRuleNamingAFieldCalledNullComparesOnlyItsValues(): void
    {
        self::assertTrue((new FieldPresence)->demandsAncestor(['present_unless:null,x'], 'null'));
    }

    /**
     * Test that any exclude rule, whatever its condition, may drop a field.
     *
     * @return void
     */
    public function testAnyExcludeRuleMayDropAField(): void
    {
        $presence = new FieldPresence;

        self::assertTrue($presence->isExcludable(['string', 'exclude_without:a']));
        self::assertTrue($presence->isExcludable(['exclude']));
        self::assertFalse($presence->isExcludable(['required', 'string']));
    }
}
