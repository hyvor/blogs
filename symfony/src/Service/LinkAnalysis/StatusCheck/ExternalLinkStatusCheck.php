<?php

namespace App\Service\LinkAnalysis\StatusCheck;

use App\Entity\Enum\LinkAnalyzerCheckType;
use App\Service\AppConfig;
use App\Service\LinkAnalysis\Dto\StatusResult;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use App\Service\Http\UntrustedHttpClient;

class ExternalLinkStatusCheck implements LinkStatusCheckInterface
{
    /**
     * Number of URLs to concurrently check
     *
     * Historical values:
     * 250 - sometimes caused some URLs to block the crawler
     */
    private const int CHUNK_SIZE = 100;

    public function __construct(
        private UntrustedHttpClient $httpClient,
        private LoggerInterface $logger,
        private AppConfig $appConfig,
    ) {}

    /**
     * @param string[] $urls
     * @return array<string, StatusResult>
     */
    public function check(array $urls): array
    {
        $statuses = [];

        foreach (array_chunk($urls, self::CHUNK_SIZE) as $chunk) {
            $statuses = array_merge($statuses, $this->checkChunk($chunk));
        }

        return $statuses;
    }

    /**
     * @param string[] $urls
     * @return array<string, StatusResult>
     */
    private function checkChunk(array $urls): array
    {
        $responses = [];
        $statuses = [];

        foreach ($urls as $url) {
            try {
                $responses[$url] = $this->httpClient->request('HEAD', $url, [
                    'max_redirects' => 0,
                    'timeout' => 5,
                    'max_duration' => 10,
                    'headers' => ['User-Agent' => $this->appConfig->getHttpBotUserAgent()],
                ]);
            } catch (TransportExceptionInterface $e) {
                // thrown before any request is sent: unresolvable host,
                // host resolving to a private network (blocked), or an invalid option
                $this->logger->info('External link status check request failed', [
                    'url' => $url,
                    'exception' => $e->getMessage(),
                ]);
                $statuses[$url] = new StatusResult(
                    LinkAnalyzerCheckType::EXTERNAL,
                    0,
                    comment: 'connection error',
                );
            }
        }

        foreach ($responses as $url => $response) {
            try {
                $httpStatusCode = $response->getStatusCode();

                if ($httpStatusCode === 401 || $httpStatusCode === 403) {
                    $headers = $response->getHeaders(false);
                    $headers = array_map(fn($h) => $h[0], $headers);
                    $headers = array_change_key_case($headers, CASE_LOWER);

                    $firewall = KnownFirewall::detect($headers);
                    if ($firewall !== null) {
                        $statuses[$url] = new StatusResult(
                            LinkAnalyzerCheckType::EXTERNAL,
                            $httpStatusCode,
                            ignored: true,
                            ignoreReason: IgnoreReason::KNOWN_FIREWALL,
                            comment: 'firewall: ' . $firewall->value,
                        );
                        continue;
                    }
                }

                $statuses[$url] = new StatusResult(LinkAnalyzerCheckType::EXTERNAL, $httpStatusCode);
            } catch (TransportExceptionInterface) {
                $statuses[$url] = new StatusResult(
                    LinkAnalyzerCheckType::EXTERNAL,
                    0,
                    comment: 'connection error',
                );
            }
        }

        return $statuses;
    }
}
