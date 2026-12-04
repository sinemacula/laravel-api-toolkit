<?php

declare(strict_types = 1);

namespace Tests\Unit\Http\Idempotency;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use SineMacula\ApiToolkit\Http\Idempotency\RequestFingerprint;
use SineMacula\ApiToolkit\Versioning\ApiVersion;
use SineMacula\ApiToolkit\Versioning\ApiVersionRegistry;
use Tests\TestCase;

/**
 * Tests for the RequestFingerprint class.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(RequestFingerprint::class)]
final class RequestFingerprintTest extends TestCase
{
    /** The body of the reference request */
    private const string BODY = '{"title":"Draft"}';

    /** @var list<string> The files uploaded by the test */
    private array $paths = [];

    /**
     * Remove the files the test uploaded.
     *
     * @return void
     */
    #[\Override]
    protected function tearDown(): void
    {
        array_map(unlink(...), $this->paths);

        parent::tearDown();
    }

    /**
     * Provide requests that a retry of the reference request may differ from.
     *
     * @return iterable<string, array{\Closure(): \Illuminate\Http\Request}>
     */
    public static function sameRequestProvider(): iterable
    {
        yield 'the same request' => [static fn (): Request => self::request()];
        yield 'the query in another order' => [static fn (): Request => self::request(uri: 'https://api.example.com/documents?b=2&a=1')];
        yield 'media type parameters, spacing and case' => [static fn (): Request => self::request(contentType: 'Application/JSON ; charset=utf-8')];
        yield 'another Accept' => [static fn (): Request => self::request(server: ['HTTP_ACCEPT' => 'text/plain'])];
        yield 'an attribute other than the API version' => [static function (): Request {
            $request = self::request();

            $request->attributes->set(ApiVersion::class, '2025-01-01');

            return $request;
        }];
    }

    /**
     * Test that a retry of the same request has the same fingerprint.
     *
     * @param  \Closure(): \Illuminate\Http\Request  $retry
     * @return void
     */
    #[DataProvider('sameRequestProvider')]
    public function testRetryOfTheSameRequestMatches(\Closure $retry): void
    {
        self::assertSame(RequestFingerprint::of(self::request()), RequestFingerprint::of($retry()));
    }

    /**
     * Provide requests differing from the reference request in one part.
     *
     * @return iterable<string, array{\Closure(): \Illuminate\Http\Request}>
     */
    public static function differentRequestProvider(): iterable
    {
        yield 'method' => [static fn (): Request => self::request('PUT')];
        yield 'host' => [static fn (): Request => self::request(uri: 'https://tenant.example.com/documents?a=1&b=2')];
        yield 'path' => [static fn (): Request => self::request(uri: 'https://api.example.com/drafts?a=1&b=2')];
        yield 'query' => [static fn (): Request => self::request(uri: 'https://api.example.com/documents?a=1&b=3')];
        yield 'media type' => [static fn (): Request => self::request(contentType: 'text/plain')];
        yield 'no media type' => [static function (): Request {
            $request = self::request();

            $request->headers->remove('Content-Type');

            return $request;
        }];
        yield 'If-Match' => [static fn (): Request => self::request(server: ['HTTP_IF_MATCH' => 'W/"a"'])];
        yield 'API version' => [static function (): Request {
            $request = self::request();

            $request->attributes->set(ApiVersion::class, ApiVersionRegistry::from([['date' => '2025-01-01']])->get('2025-01-01'));

            return $request;
        }];
        yield 'body' => [static fn (): Request => self::request(body: '{"title":"Final"}')];
    }

    /**
     * Test that a request differing in any fingerprinted part does not match.
     *
     * @param  \Closure(): \Illuminate\Http\Request  $other
     * @return void
     */
    #[DataProvider('differentRequestProvider')]
    public function testRequestDifferingInAnyPartDoesNotMatch(\Closure $other): void
    {
        self::assertNotSame(RequestFingerprint::of(self::request()), RequestFingerprint::of($other()));
    }

    /**
     * Test that a multipart request is fingerprinted by its fields, in order,
     * and by each file's field, name, type and content.
     *
     * @return void
     */
    public function testMultipartRequestIsFingerprintedByItsFieldsAndFiles(): void
    {
        $scan        = $this->file('scan.pdf', 'pdf');
        $fingerprint = RequestFingerprint::of(self::multipart(['title' => 'Draft', 'tag' => 'a'], ['scans' => [$scan]]));

        self::assertSame($fingerprint, RequestFingerprint::of(self::multipart(['title' => 'Draft', 'tag' => 'a'], ['scans' => [$this->file('scan.pdf', 'pdf')]])));

        $others = [
            self::multipart(['tag' => 'a', 'title' => 'Draft'], ['scans' => [$scan]]),
            self::multipart(['title' => 'Final', 'tag' => 'a'], ['scans' => [$scan]]),
            self::multipart(['title' => 'Draft', 'tag' => 'a'], ['scan' => $scan]),
            self::multipart(['title' => 'Draft', 'tag' => 'a'], ['scans' => [$this->file('copy.pdf', 'pdf')]]),
            self::multipart(['title' => 'Draft', 'tag' => 'a'], ['scans' => [$this->file('scan.pdf', 'pdf', 'application/octet-stream')]]),
            self::multipart(['title' => 'Draft', 'tag' => 'a'], ['scans' => [$this->file('scan.pdf', 'fdp')]]),
        ];

        foreach ($others as $other) {
            self::assertNotSame($fingerprint, RequestFingerprint::of($other));
        }
    }

    /**
     * Test that a failed upload, which has no content to read, is fingerprinted
     * by its error.
     *
     * @return void
     */
    public function testFailedUploadIsFingerprintedByItsError(): void
    {
        $partial = RequestFingerprint::of(self::multipart([], ['scan' => $this->failedUpload(UPLOAD_ERR_PARTIAL)]));

        self::assertSame($partial, RequestFingerprint::of(self::multipart([], ['scan' => $this->failedUpload(UPLOAD_ERR_PARTIAL)])));
        self::assertNotSame($partial, RequestFingerprint::of(self::multipart([], ['scan' => $this->failedUpload(UPLOAD_ERR_NO_FILE)])));
    }

    /**
     * Test that a file field sent empty, as a form leaves a file input with no
     * file chosen, is fingerprinted as if it were not sent.
     *
     * @return void
     */
    public function testEmptyFileFieldIsLeftOut(): void
    {
        $empty = ['name' => '', 'type' => '', 'tmp_name' => '', 'error' => UPLOAD_ERR_NO_FILE, 'size' => 0];

        self::assertSame(
            RequestFingerprint::of(self::multipart(['title' => 'Draft'], [])),
            RequestFingerprint::of(self::multipart(['title' => 'Draft'], ['scan' => $empty, 'scans' => [$empty], 'copies' => []])),
        );
    }

    /**
     * Build a request sending a JSON body, by default the reference request.
     *
     * @param  string  $method
     * @param  string  $uri
     * @param  string  $contentType
     * @param  string  $body
     * @param  array<string, string>  $server
     * @return \Illuminate\Http\Request
     */
    private static function request(
        string $method = 'POST',
        string $uri = 'https://api.example.com/documents?a=1&b=2',
        string $contentType = 'application/json',
        string $body = self::BODY,
        array $server = [],
    ): Request {
        return Request::create($uri, $method, server: ['CONTENT_TYPE' => $contentType, ...$server], content: $body);
    }

    /**
     * Build a multipart request carrying the given fields and files.
     *
     * @param  array<string, string>  $fields
     * @param  array<string, mixed>  $files
     * @return \Illuminate\Http\Request
     */
    private static function multipart(array $fields, array $files): Request
    {
        return Request::create('/documents', 'POST', $fields, files: $files, server: ['CONTENT_TYPE' => 'multipart/form-data; boundary=x']);
    }

    /**
     * Upload a file with the given name, content and type.
     *
     * @param  string  $name
     * @param  string  $content
     * @param  string  $type
     * @return \Illuminate\Http\UploadedFile
     */
    private function file(string $name, string $content, string $type = 'application/pdf'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'upload');

        assert($path !== false);

        file_put_contents($path, $content);

        $this->paths[] = $path;

        return new UploadedFile($path, $name, $type, UPLOAD_ERR_OK, true);
    }

    /**
     * Build an upload that failed with the given error, leaving no file.
     *
     * @param  int  $error
     * @return \Illuminate\Http\UploadedFile
     */
    private function failedUpload(int $error): UploadedFile
    {
        return new UploadedFile('', 'scan.pdf', 'application/pdf', $error, true);
    }
}
