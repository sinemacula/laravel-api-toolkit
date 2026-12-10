<?php

declare(strict_types = 1);

namespace Tests\Fixtures\OpenApi;

use SineMacula\ApiToolkit\Http\Routing\Attributes\AuthorizesResource;
use SineMacula\ApiToolkit\Http\Routing\AuthorizedController;
use Tests\Fixtures\Models\Milestone;
use Tests\Fixtures\Resources\MilestoneResource;

/**
 * Fixture resource controller showing a milestone.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
#[AuthorizesResource(Milestone::class, except: ['show'])]
final class MilestoneController extends AuthorizedController
{
    /**
     * Show a bound milestone.
     *
     * @param  \Tests\Fixtures\Models\Milestone  $milestone
     * @return \Tests\Fixtures\Resources\MilestoneResource
     */
    public function show(Milestone $milestone): MilestoneResource
    {
        return new MilestoneResource($milestone, true);
    }
}
