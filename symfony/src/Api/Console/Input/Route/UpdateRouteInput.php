<?php

namespace App\Api\Console\Input\Route;

use Hyvor\Internal\Util\Dto\HasOptionalProperties;
use Symfony\Component\Validator\Constraints as Assert;

class UpdateRouteInput
{
    use HasOptionalProperties;

    #[Assert\Length(min: 1)]
    public ?string $name;

    #[Assert\Length(min: 1)]
    public ?string $match;

    #[Assert\Length(min: 1)]
    public ?string $template;

    public ?string $posts_filter;

    public ?string $content_type;
}
