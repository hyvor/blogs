<?php

namespace App\Api\Console\Object;

use App\Entity\Enum\WebhookEvent;
use App\Entity\Webhook;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

class WebhookObject
{
    public int $id;
    public string $url;
    /** @var list<string> */
    #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: WebhookEvent::class)))]
    public array $events;
    public string $secret;

    public function __construct(Webhook $webhook)
    {
        $this->id = $webhook->getId();
        $this->url = $webhook->getUrl();
        $this->events = array_values(array_map(fn(WebhookEvent $e) => $e->value, $webhook->getEvents()));
        $this->secret = $webhook->getSecret();
    }
}
