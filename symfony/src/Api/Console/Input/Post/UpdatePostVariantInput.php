<?php

namespace App\Api\Console\Input\Post;

use App\Service\Post\Content\PostContentFormat;
use Hyvor\Internal\Util\Dto\HasOptionalProperties;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

class UpdatePostVariantInput
{
    use HasOptionalProperties;

    #[Assert\NotNull]
    public int $language_id;

    #[OA\Property(description: 'Replaces the whole draft content (does not publish it), parsed according to `format`')]
    public ?string $content = null;

    public PostContentFormat $format = PostContentFormat::MARKDOWN;

    #[OA\Property(description: '`document.version` from GET /post/{id}/variant. If set and the document has changed since, the request fails with 409 and nothing is updated. If null, `content` overwrites the document.')]
    #[Assert\PositiveOrZero]
    public ?int $base_version = null;

    #[Assert\Length(max: 255)]
    public ?string $slug = null;

    #[Assert\Length(max: 255)]
    public ?string $title = null;

    #[Assert\Length(max: 350)]
    public ?string $description = null;

    #[Assert\Length(max: 255)]
    #[OA\Property(description: 'Set to null to clear')]
    public ?string $seo_primary_keyword;

    /** @var list<string>|null */
    #[Assert\All([new Assert\Length(max: 255)])]
    public ?array $seo_secondary_keywords = null;

    public bool $redirect_on_slug_change = false;

    #[OA\Property(description: 'Unix timestamp. Only for published or scheduled variants. Set to null to clear')]
    public ?int $content_updated_at;

    #[OA\Property(description: 'Unix timestamp. Only for published or scheduled variants')]
    public ?int $published_at;

    #[Assert\Range(min: 0, max: 100)]
    public ?int $seo_score = null;
}
