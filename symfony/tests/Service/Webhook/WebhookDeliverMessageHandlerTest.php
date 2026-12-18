<?php

namespace App\Tests\Service\Webhook;

use App\Entity\Enum\WebhookDeliveryStatus;
use App\Entity\Enum\WebhookEvent;
use App\Service\Webhook\Message\WebhookDeliverMessage;
use App\Service\Webhook\MessageHandler\WebhookDeliverMessageHandler;
use App\Service\Webhook\WebhookDeliveryService;
use App\Tests\Factory\BlogFactory;
use App\Tests\Factory\WebhookDeliveryFactory;
use App\Tests\Factory\WebhookFactory;
use Hyvor\Internal\Bundle\Testing\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[CoversClass(WebhookDeliverMessageHandler::class)]
#[CoversClass(WebhookDeliveryService::class)]
#[CoversClass(WebhookDeliverMessage::class)]
class WebhookDeliverMessageHandlerTest extends KernelTestCase
{
    /**
     * Uses the container-wired handler, so requests go through the
     * NoPrivateNetworkHttpClient decorator, with the given client as the transport.
     */
    private function handler(HttpClientInterface $httpClient): WebhookDeliverMessageHandler
    {
        $this->getContainer()->set(HttpClientInterface::class, $httpClient);
        return $this->getService(WebhookDeliverMessageHandler::class);
    }

    // public IP literal: NoPrivateNetworkHttpClient skips DNS resolution for IPs, so tests stay offline
    private function makeDelivery(string $url = 'https://93.184.215.14/hook'): \App\Entity\WebhookDelivery
    {
        $blog = BlogFactory::createOne();
        $webhook = WebhookFactory::createOne([
            'blog' => $blog,
            'url' => $url,
            'events' => [WebhookEvent::CACHE_ALL],
            'secret' => 'test-secret',
        ]);
        return WebhookDeliveryFactory::createOne([
            'webhook' => $webhook,
            'url' => $url,
            'event' => WebhookEvent::CACHE_ALL,
            'data' => [],
            'status' => WebhookDeliveryStatus::PENDING,
            'created_at' => new \DateTimeImmutable(),
        ]);
    }

    public function test_throws_unrecoverable_when_delivery_not_found(): void
    {
        $handler = $this->handler(new MockHttpClient());

        $this->expectException(UnrecoverableMessageHandlingException::class);
        $handler(new WebhookDeliverMessage(99999));
    }

    public function test_successful_delivery_sets_status_to_success(): void
    {
        $delivery = $this->makeDelivery();

        $response = new MockResponse('OK', ['http_code' => 200]);
        $http = new MockHttpClient($response);
        $handler = $this->handler($http);

        $handler(new WebhookDeliverMessage($delivery->getId()));

        $this->getService(\Doctrine\ORM\EntityManagerInterface::class)->refresh($delivery);
        $this->assertSame(WebhookDeliveryStatus::SUCCESS, $delivery->getStatus());
        $this->assertSame(200, $delivery->getHttpStatus());
        $this->assertSame(0, $delivery->getTryCount());

        $this->assertSame('POST', $response->getRequestMethod());
        $this->assertSame($delivery->getUrl(), $response->getRequestUrl());

        $options = $response->getRequestOptions();

        $body = $options['body'];
        $this->assertIsString($body);

        /** @var array<string, array<int, string>> $headers */
        $headers = $options['normalized_headers'];
        $this->assertArrayHasKey('x-signature', $headers);
        $signature = $headers['x-signature'][0];

        $expectedSignature = hash_hmac('sha256', $body, 'test-secret');
        $this->assertSame('X-Signature: ' . $expectedSignature, $signature);
    }

    public function test_failed_delivery_increments_try_count_and_sets_retrying(): void
    {
        $delivery = $this->makeDelivery();
        $http = new MockHttpClient(new MockResponse('Bad Gateway', ['http_code' => 502]));
        $handler = $this->handler($http);

        try {
            $handler(new WebhookDeliverMessage($delivery->getId()));
            $this->fail('Expected RecoverableMessageHandlingException');
        } catch (RecoverableMessageHandlingException) {
            $this->getService(\Doctrine\ORM\EntityManagerInterface::class)->refresh($delivery);
            $this->assertSame(WebhookDeliveryStatus::RETRYING, $delivery->getStatus());
            $this->assertSame(1, $delivery->getTryCount());
            $this->assertNotNull($delivery->getLastTryAt());
        }
    }

    public function test_delivery_sets_failed_after_max_retries(): void
    {
        $delivery = $this->makeDelivery();
        // Simulate already at MAX_RETRIES - 1 so next failure exhausts retries
        $delivery->setTryCount(2);
        $this->getService(\Doctrine\ORM\EntityManagerInterface::class)->flush();

        $http = new MockHttpClient(new MockResponse('Error', ['http_code' => 500]));
        $handler = $this->handler($http);

        try {
            $handler(new WebhookDeliverMessage($delivery->getId()));
            $this->fail('Expected UnrecoverableMessageHandlingException');
        } catch (UnrecoverableMessageHandlingException) {
            $this->getService(\Doctrine\ORM\EntityManagerInterface::class)->refresh($delivery);
            $this->assertSame(WebhookDeliveryStatus::FAILED, $delivery->getStatus());
            $this->assertSame(3, $delivery->getTryCount());
        }
    }

    public function test_retry_delay_uses_try_count_from_retries_array(): void
    {
        $delivery = $this->makeDelivery();
        $http = new MockHttpClient(new MockResponse('error', ['http_code' => 500]));
        $handler = $this->handler($http);

        try {
            $handler(new WebhookDeliverMessage($delivery->getId()));
        } catch (RecoverableMessageHandlingException $e) {
            // try_count is 1 after first failure -> index = try_count-1 = 0 → RETRIES[0] = 60s
            $this->assertSame(WebhookDeliverMessageHandler::RETRIES[0] * 1000, $e->getRetryDelay());
            return;
        }

        $this->fail('Expected RecoverableMessageHandlingException');
    }

    #[TestWith(['http://127.0.0.1/hook'])]
    #[TestWith(['http://10.0.0.5:8080/hook'])]
    #[TestWith(['http://192.168.1.1/hook'])]
    #[TestWith(['http://169.254.169.254/latest/meta-data'])]
    #[TestWith(['http://[::1]/hook'])]
    #[TestWith(['http://localhost/hook'])]
    public function test_delivery_to_private_network_is_blocked(string $url): void
    {
        $delivery = $this->makeDelivery($url);

        $http = new MockHttpClient(new MockResponse('OK', ['http_code' => 200]));
        $handler = $this->handler($http);

        try {
            $handler(new WebhookDeliverMessage($delivery->getId()));
            $this->fail('Expected RecoverableMessageHandlingException');
        } catch (RecoverableMessageHandlingException) {
            $this->getService(\Doctrine\ORM\EntityManagerInterface::class)->refresh($delivery);
            $this->assertSame(WebhookDeliveryStatus::RETRYING, $delivery->getStatus());
            $this->assertSame(1, $delivery->getTryCount());
            $this->assertNull($delivery->getHttpStatus());
            $this->assertStringContainsString('is blocked', (string)$delivery->getResponse());
        }

        // request never reached the transport
        $this->assertSame(0, $http->getRequestsCount());
    }

    public function test_redirect_to_private_network_is_blocked(): void
    {
        $delivery = $this->makeDelivery();

        $redirect = new MockResponse('', [
            'http_code' => 302,
            'response_headers' => ['Location' => 'http://127.0.0.1/internal'],
        ]);
        $http = new MockHttpClient([$redirect, new MockResponse('secret', ['http_code' => 200])]);
        $handler = $this->handler($http);

        try {
            $handler(new WebhookDeliverMessage($delivery->getId()));
            $this->fail('Expected RecoverableMessageHandlingException');
        } catch (RecoverableMessageHandlingException) {
            // the redirect is not followed: the 3xx is recorded as a failed delivery
            $this->getService(\Doctrine\ORM\EntityManagerInterface::class)->refresh($delivery);
            $this->assertSame(WebhookDeliveryStatus::RETRYING, $delivery->getStatus());
            $this->assertSame(302, $delivery->getHttpStatus());
        }

        // only the initial request was sent; the private redirect target was never requested
        $this->assertSame(1, $http->getRequestsCount());
    }
}
