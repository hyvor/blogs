<?php

namespace App\Api\Console\Object;

use App\Entity\Enum\PostVariantStatus;
use App\Entity\Post;
use App\Entity\PostVariant;
use App\Service\Route\PermalinkService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

class PostVariantObject
{
    public int $id;
    public int $language_id;
    public ?string $slug;
    #[OA\Property(ref: new Model(type: PostVariantStatus::class))]
    public string $status;
    public string $url;
    public ?string $content;
    public ?string $title;
    public ?string $description;
    public ?int $content_updated_at;
    public ?int $published_at;
    public ?string $seo_primary_keyword;
    /** @var list<string> */
    public array $seo_secondary_keywords;
    /** @var array<string, mixed> */
    #[OA\Property(description: 'Cached link check results of the variant content: URL => HTTP status code', type: 'object', additionalProperties: new OA\AdditionalProperties(type: 'integer'))]
    public array $link_analysis;
    public ?int $seo_score;

    public function __construct(
        PostVariant $variant,
        PermalinkService $permalinkService,
    ) {
        $this->id = $variant->getId();
        $this->language_id = $variant->getLanguage()->getId();
        $this->slug = $variant->getSlug();
        $this->status = $variant->getStatus()->value;
        $this->url = $permalinkService->getPostVariantPermalink($variant);
        $this->content = $variant->getContent();
        $this->title = $variant->getTitle();
        $this->description = $variant->getDescription();
        $this->content_updated_at = $variant->getContentUpdatedAt()?->getTimestamp();
        $this->published_at = $variant->getPublishedAt()?->getTimestamp();
        $this->seo_primary_keyword = $variant->getSeoPrimaryKeyword();
        $this->seo_secondary_keywords = array_values($variant->getSeoSecondaryKeywords() ?? []);
        $this->link_analysis = $variant->getLinkAnalysis() ?? [];
        $this->seo_score = $variant->getSeoScore();
    }
}
