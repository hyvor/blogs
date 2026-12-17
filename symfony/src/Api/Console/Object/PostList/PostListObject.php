<?php

namespace App\Api\Console\Object\PostList;

use App\Api\Console\Object\PostVariantSummaryObject;
use App\Entity\Language;
use App\Entity\Post;
use App\Entity\Tag;
use App\Entity\TagVariant;
use App\Entity\User;
use App\Entity\UserVariant;
use App\Service\Route\PermalinkService;
use OpenApi\Attributes as OA;

class PostListObject
{
    public int $id;
    public int $created_at;
    public int $updated_at;
    public ?int $published_at;
    public bool $is_featured;
    public bool $is_page;

    public ?string $slug;
    public ?string $url;
    public ?string $title;
    /** @var array<string, mixed> */
    #[OA\Property(description: 'Cached link check results of the variant content: URL => HTTP status code', type: 'object', additionalProperties: new OA\AdditionalProperties(type: 'integer'))]
    public array $link_analysis;

    /** @var list<PostVariantSummaryObject> */
    public array $variants;

    /**
     * @var list<array{name: string, is_private: bool}>
     */
    #[OA\Property(description: 'Tags of the post, with names in the primary language', type: 'array', items: new OA\Items(required: ['name', 'is_private'], properties: [new OA\Property(property: 'name', type: 'string'), new OA\Property(property: 'is_private', type: 'boolean')]))]
    public array $tags;

    /**
     * @var list<array{name: string, picture_url: ?string}>
     */
    #[OA\Property(description: 'Authors of the post, with names in the primary language', type: 'array', items: new OA\Items(required: ['name', 'picture_url'], properties: [new OA\Property(property: 'name', type: 'string'), new OA\Property(property: 'picture_url', type: 'string', nullable: true)]))]
    public array $authors;

    public function __construct(
        Post $post,
        Language $language,
        PermalinkService $permalinkService,
    ) {
        $this->id = $post->getId();
        $this->created_at = $post->getCreatedAt()->getTimestamp();
        $this->updated_at = $post->getUpdatedAt()->getTimestamp();
        $this->is_featured = $post->isFeatured();
        $this->is_page = $post->isPage();

        $variants = $post->getVariants()->toArray();

        $primaryVariant = null;
        foreach ($variants as $variant) {
            if ($variant->getLanguage()->getId() === $language->getId()) {
                $primaryVariant = $variant;
                break;
            }
        }
        $primaryVariant ??= $variants[0] ?? null;

        $this->published_at = $primaryVariant?->getPublishedAt()?->getTimestamp();
        $this->slug = $primaryVariant?->getSlug();
        $this->url = $primaryVariant !== null ? $permalinkService->getPostVariantPermalink($primaryVariant) : null;
        $this->title = $primaryVariant?->getTitle();
        $this->link_analysis = $primaryVariant?->getLinkAnalysis() ?? [];

        usort($variants, fn($a, $b) => $a->getLanguage()->getId() <=> $b->getLanguage()->getId());
        $this->variants = array_map(fn($v) => new PostVariantSummaryObject($v), $variants);

        $this->tags = array_values(array_map(
            fn(Tag $tag) => [
                'name' => self::primaryVariantName($tag->getVariants()->toArray()),
                'is_private' => $tag->isPrivate(),
            ],
            $post->getTags()->toArray(),
        ));
        $this->authors = array_values(array_map(
            fn(User $user) => [
                'name' => self::primaryVariantName($user->getVariants()->toArray()),
                'picture_url' => $user->getPictureUrl(),
            ],
            $post->getAuthors()->toArray(),
        ));
    }

    /**
     * @param array<UserVariant|TagVariant> $variants
     */
    private static function primaryVariantName(array $variants): string
    {
        foreach ($variants as $variant) {
            if ($variant->getLanguage()->isPrimary()) {
                return $variant->getName() ?? '';
            }
        }

        $first = array_values($variants)[0] ?? null;
        return $first?->getName() ?? '';
    }
}
