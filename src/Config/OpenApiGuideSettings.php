<?php

declare(strict_types = 1);

namespace SineMacula\ApiToolkit\Config;

use SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException;
use SineMacula\ApiToolkit\OpenApi\Docs\Enums\GeneratedGuide;

/**
 * The typed settings of the reference guides api-toolkit:docs:generate writes.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
final class OpenApiGuideSettings
{
    /** @var string The expectation a guide listed twice fails */
    private const string LISTED_GUIDE = 'a guide not already listed';

    /**
     * Return the reference guides api-toolkit:docs:generate writes, refusing a
     * guide listed twice.
     *
     * @return list<\SineMacula\ApiToolkit\OpenApi\Docs\Enums\GeneratedGuide>
     *
     * @throws \SineMacula\ApiToolkit\Exceptions\InvalidConfigurationException
     */
    public static function generatedGuides(): array
    {
        $guides = [];

        foreach (ToolkitConfig::readList('openapi.generated_guides') as $index => $value) {

            $key   = ToolkitConfig::key('openapi.generated_guides.' . $index);
            $guide = GeneratedGuide::tryFrom($value)
                ?? throw InvalidConfigurationException::mustBe($key, ToolkitConfig::cases(GeneratedGuide::class), $value);

            if (in_array($guide, $guides, true)) {
                throw InvalidConfigurationException::mustBe($key, self::LISTED_GUIDE, $value);
            }

            $guides[] = $guide;
        }

        return $guides;
    }
}
