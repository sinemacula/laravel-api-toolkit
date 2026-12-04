<?php

declare(strict_types = 1);

namespace Tests\Unit\Listeners;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Events\ResponsePrepared;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SineMacula\ApiToolkit\Listeners\ApplyVersionDowngrades;
use SineMacula\ApiToolkit\Versioning\Downgrader;
use SineMacula\ApiToolkit\Versioning\Http\VersionedResponse;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Tests\Fixtures\Versioning\ScriptedChange;

/**
 * Tests for the listener downgrading a prepared resource response.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(ApplyVersionDowngrades::class)]
final class ApplyVersionDowngradesTest extends TestCase
{
    /**
     * Test that a prepared response held by the request's downgrader is
     * downgraded.
     *
     * @return void
     */
    public function testPreparedResponseIsDowngraded(): void
    {
        $request  = Request::create('/users');
        $response = $this->held($request);

        (new ApplyVersionDowngrades)->handle(new ResponsePrepared($request, $response));

        self::assertSame(['data' => [], 'legacy' => true], $response->getData(true));
    }

    /**
     * Test that a response to a request without a downgrader, or to one that is
     * not a Laravel request, is left alone.
     *
     * @return void
     */
    public function testResponseWithoutADowngraderIsLeftAlone(): void
    {
        $listener = new ApplyVersionDowngrades;
        $request  = Request::create('/users');
        $response = $this->held($request);

        $listener->handle(new ResponsePrepared(SymfonyRequest::create('/users'), $response));
        $listener->handle(new ResponsePrepared(Request::create('/users'), $response));

        self::assertSame(['data' => []], $response->getData(true));
    }

    /**
     * Return a response the request's downgrader holds, marked as legacy once
     * downgraded.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    private function held(Request $request): JsonResponse
    {
        $change     = new ScriptedChange(['users.index'], onResponse: static fn (VersionedResponse $response) => $response->set('legacy', true));
        $downgrader = new Downgrader([$change], ['users.index', 'UserController@index']);
        $response   = new JsonResponse(['data' => []]);

        $downgrader->defer($response, ['data' => []]);
        $request->attributes->set(Downgrader::class, $downgrader);

        return $response;
    }
}
