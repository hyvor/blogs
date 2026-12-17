<?php

namespace App\Api\Console\Object;

use App\Entity\Enum\BlogType;
use App\Entity\Enum\UserRole;
use App\Entity\User;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

class BlogListObject
{
    public int $id;
    #[OA\Property(ref: new Model(type: UserRole::class))]
    public string $role;
    public bool $is_blocked;
    public string $name;
    public string $subdomain;
    public BlogType $type;
    public string $url;
    public ?string $logo_url;
    public int $posts_count;
    public int $users_count;

    public function __construct(User $user, string $url)
    {
        $blog = $user->getBlog();
        $this->id = $blog->getId();
        $this->role = $user->getRole()->value;
        $this->is_blocked = $blog->getBlockedAt() !== null;

        $variants = $blog->getVariants()->toArray();
        usort($variants, fn($a, $b) => $a->getLanguage()->getId() <=> $b->getLanguage()->getId());

        $this->name = isset($variants[0]) ? ($variants[0]->getName() ?? 'Unnamed') : 'Unnamed';
        $this->subdomain = $blog->getSubdomain();
        $this->type = $blog->getType();
        $this->url = $url;

        $meta = $blog->getMeta();
        $this->logo_url = $meta->logo_url;
        $counts = $blog->getCounts() ?? [];
        $this->posts_count = (int)($counts['posts'] ?? 0);
        $this->users_count = (int)($counts['users'] ?? 0);
    }
}
