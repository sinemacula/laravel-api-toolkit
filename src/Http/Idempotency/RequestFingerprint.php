<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Http\Idempotency;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use SineMacula\ApiToolkit\Http\Concurrency\IfMatch;
use SineMacula\ApiToolkit\Versioning\ApiVersion;
use SineMacula\Http\Enums\HttpHeader;

/**
 * Fingerprints a request, so a key reused for a different request is told apart
 * from a retry of the same one.
 *
 * The fingerprint covers the method, host, path, query, media type, If-Match
 * field, negotiated API version and body. A multipart body leaves no raw body,
 * so its fields and files are hashed in its place: each file by its field,
 * name, type and content, or its upload error, and a file field left empty not
 * at all.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final readonly class RequestFingerprint
{
    /**
     * Derive the fingerprint of the request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return string
     */
    public static function of(Request $request): string
    {
        $contentType = (string) $request->headers->get(HttpHeader::CONTENT_TYPE->getName());

        return hash('sha256', serialize([
            $request->getMethod(),
            $request->getHost(),
            $request->getPathInfo(),
            $request->getQueryString(),
            strtolower(trim(substr($contentType, 0, strcspn($contentType, ';')))),
            IfMatch::headerValue($request),
            self::version($request),
            self::body($request),
        ]));
    }

    /**
     * Return the date of the API version the request negotiated, if any.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return string|null
     */
    private static function version(Request $request): ?string
    {
        $version = $request->attributes->get(ApiVersion::class);

        return $version instanceof ApiVersion ? $version->date : null;
    }

    /**
     * Hash the request's raw body, else its parsed fields and uploaded files.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return string
     */
    private static function body(Request $request): string
    {
        $content = $request->getContent();

        if ($content !== '') {
            return hash('sha256', $content);
        }

        $files = array_map(static fn (UploadedFile $file): array => [
            $file->getClientOriginalName(),
            $file->getClientMimeType(),
            $file->isValid() ? hash_file('sha256', $file->getPathname()) : $file->getError(),
        ], array_filter(Arr::dot($request->allFiles()), static fn (mixed $file): bool => $file instanceof UploadedFile));

        return hash('sha256', serialize([$request->request->all(), $files]));
    }
}
