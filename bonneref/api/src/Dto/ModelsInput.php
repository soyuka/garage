<?php

declare(strict_types=1);

namespace App\Dto;

use ApiPlatform\Metadata\ApiProperty;
use App\Catalog\CarType;
use Symfony\Component\Validator\Constraints as Assert;

final class ModelsInput
{
    #[ApiProperty(description: 'TecDoc manufacturer id from list_makes', required: true)]
    public int $makeId;

    #[ApiProperty(schema: ['type' => 'string', 'enum' => CarType::VALUES, 'default' => 'PC', 'description' => 'TecDoc vehicle type: PC (passenger car), CV (commercial vehicle) or MC (motorbike)'])]
    public string $carType = 'PC';

    #[ApiProperty(description: 'Case-insensitive substring match on the model name WITHOUT the make, e.g. "6", "3", "CX-5", "Clio" (not "MAZDA 6"; a leading make name is ignored). Recommended: a manufacturer can list hundreds of models and results are capped, so search instead of paging.')]
    #[Assert\Length(max: 64)]
    public ?string $search = null;

    #[ApiProperty(description: 'Item offset for paging through capped results. Use the nextOffset returned by a previous call.')]
    #[Assert\PositiveOrZero]
    public int $offset = 0;
}
