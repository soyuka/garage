<?php

declare(strict_types=1);

namespace App\Vehicle;

use App\ApiResource\Vehicle;
use App\Catalog\CarType;
use App\Catalog\PartsCatalog;
use App\Siv\SivClient;

final readonly class VehicleLookup
{
    public function __construct(
        private SivClient $sivClient,
        private VehicleIndex $index,
        private PartsCatalog $catalog,
    ) {
    }

    public function byPlate(string $plate): ?Vehicle
    {
        $data = $this->sivClient->lookup($plate);
        $vehicle = null !== $data ? Vehicle::fromSiv($data) : null;
        if (null !== $vehicle && null !== $vehicle->carId) {
            $vehicle->carType = $this->catalog->carTypeOf($vehicle->carId, $vehicle->tecdocModelId, CarType::from((string) $vehicle->carType))->value ?? $vehicle->carType;
            $this->index->record($vehicle->carId, $vehicle->carType, $vehicle->make, $vehicle->model, implode(' · ', array_filter([$vehicle->version, $vehicle->engineCode])), 'siv');
        }

        return $vehicle;
    }
}
