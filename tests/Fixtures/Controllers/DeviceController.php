<?php

declare(strict_types = 1);

namespace Tests\Fixtures\Controllers;

use SineMacula\ApiToolkit\Http\Resources\ApiResourceCollection;
use SineMacula\ApiToolkit\Http\Routing\Attributes\AuthorizesResource;
use SineMacula\ApiToolkit\Http\Routing\AuthorizedController;
use Tests\Fixtures\Models\Device;
use Tests\Fixtures\Repositories\DeviceRepository;
use Tests\Fixtures\Resources\DeviceResource;

/**
 * Fixture authorized controller listing devices, so the route is documented
 * against the device resource.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
#[AuthorizesResource(Device::class, except: ['index'])]
final class DeviceController extends AuthorizedController
{
    /**
     * List devices through the request's query criteria. Excluded from the
     * authorization guard.
     *
     * @param  \Tests\Fixtures\Repositories\DeviceRepository  $repository
     * @return \SineMacula\ApiToolkit\Http\Resources\ApiResourceCollection
     */
    public function index(DeviceRepository $repository): ApiResourceCollection
    {
        $devices = $repository->usingResource(DeviceResource::class)->withApiCriteria()->paginate();

        return new ApiResourceCollection($devices, DeviceResource::class);
    }
}
