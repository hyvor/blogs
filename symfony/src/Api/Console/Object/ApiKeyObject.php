<?php

namespace App\Api\Console\Object;

use App\Entity\ApiKey;
use App\Entity\Enum\ApiKeyType;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

class ApiKeyObject
{
    public int $id;
    public string $name;
    #[OA\Property(ref: new Model(type: ApiKeyType::class))]
    public string $type;
    public string $api_key;

    public function __construct(ApiKey $apiKey)
    {
        $this->id = $apiKey->getId();
        $this->name = $apiKey->getName();
        $this->type = $apiKey->getType()->value;
        $this->api_key = $apiKey->getApiKey();
    }
}
