<?php

namespace App\Api\Console\Object;

use App\Entity\Enum\PostVariantStatus;
use App\Entity\PostVariant;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

class PostVariantSummaryObject
{
    public int $id;
    public int $language_id;
    #[OA\Property(ref: new Model(type: PostVariantStatus::class))]
    public string $status;
    public ?int $updated_at;
    public ?int $content_updated_at;
    public ?int $words;
    public ?int $seo_score;

    public function __construct(PostVariant $variant)
    {
        $this->id = $variant->getId();
        $this->language_id = $variant->getLanguage()->getId();
        $this->status = $variant->getStatus()->value;
        $this->updated_at = $variant->getUpdatedAt()?->getTimestamp();
        $this->content_updated_at = $variant->getContentUpdatedAt()?->getTimestamp();
        $this->words = $variant->getWords();
        $this->seo_score = $variant->getSeoScore();
    }
}
