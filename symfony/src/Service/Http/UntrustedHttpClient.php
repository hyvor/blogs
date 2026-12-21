<?php

namespace App\Service\Http;

use Symfony\Component\HttpClient\DecoratorTrait;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * HTTP client for URLs supplied by users or found in user content
 * (media uploads from URL, sitemap import/scraping, link previews, link checks).
 *
 * - Blocks requests to private, loopback, link-local, etc. networks,
 *   including on redirects and DNS rebinding (NoPrivateNetworkHttpClient).
 * - Aborts the download once the response exceeds a maximum size.
 *   Override per request with: ['extra' => ['max_response_bytes' => <int>]]
 */
final class UntrustedHttpClient implements HttpClientInterface, ResetInterface
{
    use DecoratorTrait;

    public const int DEFAULT_MAX_RESPONSE_BYTES = 10 * 1000 * 1000; // 10MB

    public function __construct(
        HttpClientInterface $client,
        private readonly int $maxResponseBytes = self::DEFAULT_MAX_RESPONSE_BYTES,
    ) {
        $this->client = new NoPrivateNetworkHttpClient($client);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $extra = $options['extra'] ?? [];
        $maxBytes = is_array($extra) && is_int($extra['max_response_bytes'] ?? null)
            ? $extra['max_response_bytes']
            : $this->maxResponseBytes;

        $onProgress = $options['on_progress'] ?? null;
        $options['on_progress'] = static function (int $dlNow, int $dlSize, array $info) use ($onProgress, $maxBytes): void {
            if ($dlNow > $maxBytes || $dlSize > $maxBytes) {
                throw new ResponseTooLargeException(sprintf('Response body exceeds the maximum size of %d bytes.', $maxBytes));
            }

            if (is_callable($onProgress)) {
                $onProgress($dlNow, $dlSize, $info);
            }
        };

        return $this->client->request($method, $url, $options);
    }
}
