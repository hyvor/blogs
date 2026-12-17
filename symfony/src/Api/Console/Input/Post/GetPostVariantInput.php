<?php

namespace App\Api\Console\Input\Post;

use App\Service\Post\Content\PostContentFormat;
use OpenApi\Attributes as OA;

class GetPostVariantInput
{
    #[OA\Property(description: 'Defaults to the primary language')]
    public ?int $language_id = null;

    public PostContentFormat $format = PostContentFormat::MARKDOWN;
}
