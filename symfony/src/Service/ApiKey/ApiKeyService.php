<?php

namespace App\Service\ApiKey;

use App\Api\Console\Authorization\Scope;
use App\Entity\ApiKey;
use App\Entity\Blog;
use App\Entity\Enum\ApiKeyType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockAwareTrait;

class ApiKeyService
{
    use ClockAwareTrait;

    public function __construct(private EntityManagerInterface $em) {}

    /** @return ApiKey[] */
    public function getApiKeys(Blog $blog): array
    {
        return $this->em->getRepository(ApiKey::class)->findBy(
            ['blog' => $blog],
        );
    }

    public function getApiKeysCount(Blog $blog): int
    {
        return $this->em->getRepository(ApiKey::class)->count(['blog' => $blog]);
    }

    /**
     * @param Scope[] $scopes only stored for console API keys
     */
    public function createApiKey(Blog $blog, string $name, ApiKeyType $type, array $scopes = []): ApiKey
    {
        $apiKey = new ApiKey();
        $apiKey->setBlog($blog);
        $apiKey->setName($name);
        $apiKey->setType($type);
        $apiKey->setApiKey(bin2hex(random_bytes(16)));

        if ($type === ApiKeyType::CONSOLE) {
            $apiKey->setScopes(array_values(array_unique(array_map(fn(Scope $scope) => $scope->value, $scopes))));
        }

        $now = $this->now();
        $apiKey->setCreatedAt($now);
        $apiKey->setUpdatedAt($now);
        $this->em->persist($apiKey);
        $this->em->flush();
        return $apiKey;
    }

    public function regenerateApiKey(ApiKey $apiKey): ApiKey
    {
        $apiKey->setApiKey(bin2hex(random_bytes(16)));
        $apiKey->setUpdatedAt($this->now());
        $this->em->flush();
        return $apiKey;
    }

    public function deleteApiKey(ApiKey $apiKey): void
    {
        $this->em->remove($apiKey);
        $this->em->flush();
    }

    public function getByRawKey(
        Blog $blog, 
        string $rawKey,
        ApiKeyType $type = ApiKeyType::CONSOLE,
    ): ?ApiKey
    {
        return $this->em->getRepository(ApiKey::class)->findOneBy([
            'blog' => $blog,
            'api_key' => $rawKey,
            'type' => $type,
        ]);
    }
}
