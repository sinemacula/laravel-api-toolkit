<?php

declare(strict_types = 1);

namespace Tests\Fixtures\Versioning;

use SineMacula\ApiToolkit\Versioning\Http\VersionedRequest;
use SineMacula\ApiToolkit\Versioning\VersionChange;

/**
 * Fixture change decoding the meta field every operation once took as a JSON
 * string; malformed JSON escapes it as a fault.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
final class DecodeMetaString extends VersionChange
{
    /**
     * Describe the change for the clients it breaks.
     *
     * @return string
     */
    #[\Override]
    public function description(): string
    {
        return 'The meta field is an object rather than a JSON string.';
    }

    /**
     * List the operations whose requests the change upgrades.
     *
     * @return list<string>
     */
    #[\Override]
    public function operations(): array
    {
        return [self::EVERY_OPERATION];
    }

    /**
     * Decode a meta string, refusing one that encodes no object.
     *
     * @param  \SineMacula\ApiToolkit\Versioning\Http\VersionedRequest  $request
     * @return void
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\UpgradeRejectedException
     * @throws \JsonException
     */
    #[\Override]
    public function upgradeRequest(VersionedRequest $request): void
    {
        $meta = $request->get('meta');

        if (!is_string($meta)) {
            return;
        }

        $decoded = json_decode($meta, true, flags: JSON_THROW_ON_ERROR);

        if (!is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            $request->reject('meta', 'The meta string must encode an object.');
        }

        $request->set('meta', $decoded);
    }
}
