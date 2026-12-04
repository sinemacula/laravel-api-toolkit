<?php

declare(strict_types = 1);

namespace Tests\Unit\Versioning\Http;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use PHPUnit\Framework\Attributes\CoversClass;
use SineMacula\ApiToolkit\Exceptions\UpgradeRejectedException;
use SineMacula\ApiToolkit\Versioning\Http\VersionedRequest;
use Tests\TestCase;

/**
 * Tests for a request being upgraded from an older API version.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(VersionedRequest::class)]
final class VersionedRequestTest extends TestCase
{
    /** @var string The raw JSON body the requests carry */
    private const string JSON = '{"profile":{"name":"Ada","phone":null},"tier":1}';

    /**
     * Test that dot paths read the JSON body, a null value held apart from a
     * missing one.
     *
     * @return void
     */
    public function testDotPathsReadTheBodyKeepingNullApartFromMissing(): void
    {
        $versioned = new VersionedRequest($this->jsonRequest());

        self::assertTrue($versioned->has('profile.name'));
        self::assertTrue($versioned->has('profile.phone'));
        self::assertFalse($versioned->has('profile.email'));
        self::assertSame('Ada', $versioned->get('profile.name'));
        self::assertNull($versioned->get('profile.phone', 'missing'));
        self::assertSame('missing', $versioned->get('profile.email', 'missing'));
    }

    /**
     * Test that writes reach the request's JSON input, leaving its raw body as
     * sent.
     *
     * @return void
     */
    public function testWritesReachTheJsonInputLeavingTheRawBody(): void
    {
        $request   = $this->jsonRequest();
        $versioned = new VersionedRequest($request);

        $versioned->set('profile.email', 'ada@example.com');
        $versioned->remove('profile.phone');

        self::assertSame(['profile' => ['name' => 'Ada', 'email' => 'ada@example.com'], 'tier' => 1], $request->json()->all());
        self::assertSame(['profile' => ['name' => 'Ada', 'email' => 'ada@example.com'], 'tier' => 1], $versioned->body());
        self::assertSame(self::JSON, $request->getContent());
    }

    /**
     * Test that a form body is rewritten without touching the uploaded files or
     * the query.
     *
     * @return void
     */
    public function testFormBodyIsRewrittenLeavingFilesAndQuery(): void
    {
        $file    = UploadedFile::fake()->create('avatar.png');
        $request = Request::create('/users?full_name=Query', 'POST', ['full_name' => 'Ada'], files: ['full_name' => $file]);

        (new VersionedRequest($request))->rename('full_name', 'name');

        self::assertSame(['name' => 'Ada'], $request->request->all());
        self::assertSame(['full_name' => $file], $request->files->all());
        self::assertSame(['full_name' => 'Query'], $request->query->all());
    }

    /**
     * Test that a rename moves the value, null included, to the new path.
     *
     * @return void
     */
    public function testRenameMovesTheValueNullIncluded(): void
    {
        $versioned = new VersionedRequest($this->jsonRequest());

        $versioned->rename('profile.phone', 'contact.phone');

        self::assertSame(['profile' => ['name' => 'Ada'], 'tier' => 1, 'contact' => ['phone' => null]], $versioned->body());
    }

    /**
     * Test that renaming a path the body does not hold leaves the body as is.
     *
     * @return void
     */
    public function testRenameOfAMissingPathLeavesTheBody(): void
    {
        $versioned = new VersionedRequest($this->jsonRequest());

        $versioned->rename('profile.email', 'profile.name');

        self::assertSame(['profile' => ['name' => 'Ada', 'phone' => null], 'tier' => 1], $versioned->body());
    }

    /**
     * Test that a rename onto a path the body already holds is refused at that
     * path rather than one value winning.
     *
     * @return void
     */
    public function testRenameOntoAHeldPathIsRefused(): void
    {
        $versioned = new VersionedRequest($this->jsonRequest());

        try {
            $versioned->rename('profile.name', 'profile.phone');

            self::fail('The rename was not refused.');
        } catch (UpgradeRejectedException $exception) {
            self::assertSame(['profile.phone' => ['The "profile.phone" key cannot be sent together with "profile.name".']], $exception->errors());
            self::assertSame(['profile' => ['name' => 'Ada', 'phone' => null], 'tier' => 1], $versioned->body());
        }
    }

    /**
     * Test that the whole body can be replaced.
     *
     * @return void
     */
    public function testWholeBodyIsReplaced(): void
    {
        $request = $this->jsonRequest();

        (new VersionedRequest($request))->replaceBody(['tier' => 2]);

        self::assertSame(['tier' => 2], $request->json()->all());
    }

    /**
     * Test that the query view writes through to the request's query.
     *
     * @return void
     */
    public function testQueryWritesThroughToTheRequest(): void
    {
        $request = $this->jsonRequest();

        (new VersionedRequest($request))->query()->setOrder(['name' => 'desc']);

        self::assertSame(['order' => 'name:desc', 'pagination' => 'cursor'], $request->query->all());
    }

    /**
     * Test that the body and query the client sent are kept as sent, whatever
     * the upgrades write.
     *
     * @return void
     */
    public function testOriginalIsTheRequestAsTheClientSentIt(): void
    {
        $versioned = new VersionedRequest($this->jsonRequest());

        $versioned->replaceBody([]);
        $versioned->query()->setOrder(['name' => 'asc']);

        self::assertSame(['profile' => ['name' => 'Ada', 'phone' => null], 'tier' => 1], $versioned->originalBody());
        self::assertSame(['order' => 'full_name', 'pagination' => 'cursor'], $versioned->originalQuery());
    }

    /**
     * Test that the client's query is the one sent before the upgrades, or the
     * live one when nothing upgraded the request.
     *
     * @return void
     */
    public function testClientQueryIsTheQueryBeforeAnyUpgrade(): void
    {
        $request   = $this->jsonRequest();
        $versioned = new VersionedRequest($request);

        $versioned->query()->setOrder(['name' => 'asc']);

        self::assertSame(['order' => 'name:asc', 'pagination' => 'cursor'], VersionedRequest::clientQuery($request));

        $request->attributes->set(VersionedRequest::class, $versioned);

        self::assertSame(['order' => 'full_name', 'pagination' => 'cursor'], VersionedRequest::clientQuery($request));
    }

    /**
     * Test that a rejection names the path and message exactly as given.
     *
     * @return void
     */
    public function testRejectionCarriesThePathAndMessageAsGiven(): void
    {
        try {
            (new VersionedRequest($this->jsonRequest()))->reject('profile.name', 'The name must be shorter than 40 characters.');
        } catch (UpgradeRejectedException $exception) {
            self::assertSame(['profile.name' => ['The name must be shorter than 40 characters.']], $exception->errors());
            self::assertSame(422, $exception->status);
        }
    }

    /**
     * Build a JSON request carrying a query and the body under test.
     *
     * @return \Illuminate\Http\Request
     */
    private function jsonRequest(): Request
    {
        return Request::create('/users?order=full_name&pagination=cursor', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: self::JSON);
    }
}
