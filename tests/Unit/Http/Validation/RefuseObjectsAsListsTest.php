<?php

declare(strict_types = 1);

namespace Tests\Unit\Http\Validation;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use SineMacula\ApiToolkit\Exceptions\BadRequestException;
use SineMacula\ApiToolkit\Http\Validation\RefuseObjectsAsLists;
use Tests\Fixtures\Input\ListPayload;
use Tests\Fixtures\Input\SampleInput;
use Tests\TestCase;

/**
 * Tests for refusing a JSON object sent for a list, through a payload.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(RefuseObjectsAsLists::class)]
final class RefuseObjectsAsListsTest extends TestCase
{
    /**
     * Provide JSON bodies sending an object where a list is ruled, with the
     * errors expected.
     *
     * @return iterable<string, array{string, array<string, list<string>>}>
     */
    public static function objectForListProvider(): iterable
    {
        $items = ['items' => ['Send the items as a list.']];

        yield 'empty object' => ['{"items":{}}', $items];
        yield 'numerically keyed object' => ['{"items":{"0":"a","1":"b"}}', $items];
        yield 'named keys, reported once' => ['{"items":{"a":1}}', $items];
        yield 'below a wildcard' => ['{"items":[],"groups":[{"tags":[]},{"tags":{}}]}', ['groups.1.tags' => ['The groups.1.tags field must be a list.']]];
        yield 'below an object' => ['{"items":[],"groups":{"a":{"tags":{"0":1}}}}', ['groups.a.tags' => ['The groups.a.tags field must be a list.']]];
        yield 'key holding a dot' => ['{"items":[],"labels.all":{}}', ['labels.all' => ['The labels.all field must be a list.']]];
        yield 'key holding an asterisk' => ['{"items":[],"groups":{"a.*":{"tags":{}}}}', ['groups.a.*.tags' => ['The groups.a.*.tags field must be a list.']]];
        yield 'field that already failed' => ['{"items":[],"names":{}}', ['names' => ['The names field is required.']]];
        yield 'list with an excluded entry' => ['{"items":[],"codes":{"0":"a","1":"b"}}', ['codes' => ['The codes field must be a list.']]];
        yield 'every field at once' => ['{"items":{},"groups":[{"tags":{}}]}', $items + ['groups.0.tags' => ['The groups.0.tags field must be a list.']]];
    }

    /**
     * Test that a JSON object fails a list rule at any depth.
     *
     * @param  string  $body
     * @param  array<string, list<string>>  $errors
     * @return void
     */
    #[DataProvider('objectForListProvider')]
    public function testRefusesAnObjectSentForAList(string $body, array $errors): void
    {
        try {
            ListPayload::from(self::jsonRequest($body));

            self::fail('Expected a ValidationException for the object.');
        } catch (ValidationException $exception) {
            self::assertSame($errors, $exception->errors());
        }
    }

    /**
     * Provide JSON bodies whose list fields are lists, with the input expected.
     *
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function genuineListProvider(): iterable
    {
        yield 'empty list' => ['{"items":[]}', ['items' => []]];
        yield 'list of objects' => ['{"items":[{},{"0":1}]}', ['items' => [[], [1]]]];
        yield 'object without a list rule' => ['{"items":[],"options":{}}', ['items' => [], 'options' => []]];
        yield 'nested key that a dot does not join' => ['{"items":[],"labels":{"all":{}}}', ['items' => []]];
        yield 'scalar where a field nests' => ['{"items":[],"groups":["a"]}', ['items' => []]];
        yield 'excluded field' => ['{"items":[],"groups":[{"tags":{}}],"options":{"untagged":true}}', ['items' => [], 'groups' => [[]], 'options' => ['untagged' => true]]];
    }

    /**
     * Test that a list is accepted, as is an object no list rule applies to.
     *
     * @param  string  $body
     * @param  array<string, mixed>  $expected
     * @return void
     */
    #[DataProvider('genuineListProvider')]
    public function testAcceptsAListAndAnUnruledObject(string $body, array $expected): void
    {
        self::assertEquals($expected, ListPayload::from(self::jsonRequest($body))->toArray());
    }

    /**
     * Test that a body holding a property name PHP cannot decode to an object
     * is a bad request where a list is ruled, and accepted elsewhere.
     *
     * @return void
     */
    public function testRefusesAnUndecodablePropertyNameWhereAListIsRuled(): void
    {
        self::assertSame('Paris', SampleInput::from(self::jsonRequest('{"city":"Paris","age":30,"\u0000x":1}'))->city);

        $this->expectException(BadRequestException::class);

        ListPayload::from(self::jsonRequest('{"items":{},"\u0000x":1}'));
    }

    /**
     * Test that a field removed from the input before validation is not refused
     * for what the raw body sent.
     *
     * @return void
     */
    public function testIgnoresAnObjectRemovedFromTheInput(): void
    {
        $request = self::jsonRequest('{"items":[],"codes":{}}');

        $request->json()->remove('codes');

        self::assertSame(['items' => []], ListPayload::from($request)->toArray());
    }

    /**
     * Test that a form body's list is read without a JSON body.
     *
     * @return void
     */
    public function testAcceptsAListFromAFormBody(): void
    {
        self::assertSame(['items' => ['a']], ListPayload::from(Request::create('/', 'PUT', ['items' => ['a']]))->toArray());
    }

    /**
     * Build a request sending the given JSON body.
     *
     * @param  string  $body
     * @return \Illuminate\Http\Request
     */
    private static function jsonRequest(string $body): Request
    {
        return Request::create('/', 'PUT', server: ['CONTENT_TYPE' => 'application/json'], content: $body);
    }
}
