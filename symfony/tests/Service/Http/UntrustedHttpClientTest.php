<?php

namespace App\Tests\Service\Http;

use App\Service\Http\ResponseTooLargeException;
use App\Service\Http\UntrustedHttpClient;
use App\Tests\FakeDns;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

#[CoversClass(UntrustedHttpClient::class)]
#[CoversClass(ResponseTooLargeException::class)]
class UntrustedHttpClientTest extends TestCase
{
    protected function setUp(): void
    {
        FakeDns::set([
            'public.test' => FakeDns::PUBLIC_IP,
            'internal.test' => '10.0.0.5',
            'metadata.test' => '169.254.169.254',
            'localhost' => '127.0.0.1',
        ]);
    }

    protected function tearDown(): void
    {
        FakeDns::set([]);
    }

    private function assertBlocked(UntrustedHttpClient $client, string $url): void
    {
        try {
            $client->request('GET', $url)->getContent();
            $this->fail("Request to $url was not blocked");
        } catch (TransportExceptionInterface $e) {
            $this->assertStringContainsString('is blocked', $e->getMessage());
        }
    }

    // loopback
    #[TestWith(['http://127.0.0.1/'])]
    #[TestWith(['http://127.1.2.3:8080/'])]
    #[TestWith(['http://[::1]/'])]
    #[TestWith(['http://localhost/'])]
    #[TestWith(['http://0.0.0.0/'])]
    // private
    #[TestWith(['http://10.0.0.5/'])]
    #[TestWith(['http://172.16.0.1/'])]
    #[TestWith(['http://192.168.1.1/'])]
    #[TestWith(['http://[fc00::1]/'])]
    // link-local (cloud metadata)
    #[TestWith(['http://169.254.169.254/latest/meta-data/'])]
    #[TestWith(['http://[fe80::1]/'])]
    // hostnames resolving to private addresses
    #[TestWith(['http://internal.test/'])]
    #[TestWith(['https://metadata.test/latest/meta-data/'])]
    public function test_blocks_private_networks(string $url): void
    {
        $mock = new MockHttpClient(new MockResponse('secret'));
        $this->assertBlocked(new UntrustedHttpClient($mock), $url);
        $this->assertSame(0, $mock->getRequestsCount());
    }

    #[TestWith(['http://127.0.0.1/admin'])]
    #[TestWith(['http://10.0.0.5/'])]
    #[TestWith(['http://169.254.169.254/latest/meta-data/'])]
    #[TestWith(['http://internal.test/'])]
    public function test_blocks_redirects_to_private_networks(string $location): void
    {
        $mock = new MockHttpClient([
            new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location' => $location]]),
            new MockResponse('secret'),
        ]);

        $response = (new UntrustedHttpClient($mock))->request('GET', 'https://public.test/image.png');

        // the redirect is not followed: the 3xx is returned as-is (and getContent() throws)
        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('', $response->getContent(false));
        // only the initial (public) request was sent; the private target was never requested
        $this->assertSame(1, $mock->getRequestsCount());
    }

    public function test_allows_public_hosts_and_follows_public_redirects(): void
    {
        $mock = new MockHttpClient([
            new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location' => 'https://93.184.215.14/final']]),
            new MockResponse('ok'),
        ]);

        $response = (new UntrustedHttpClient($mock))->request('GET', 'https://public.test/');

        $this->assertSame('ok', $response->getContent());
        $this->assertSame(2, $mock->getRequestsCount());
    }

    public function test_aborts_responses_over_max_size(): void
    {
        $client = new UntrustedHttpClient(new MockHttpClient(new MockResponse(str_repeat('a', 2000))), maxResponseBytes: 1000);

        try {
            $client->request('GET', 'https://public.test/')->getContent();
            $this->fail('Expected the response to be aborted');
        } catch (TransportExceptionInterface $e) {
            $this->assertTrue(ResponseTooLargeException::isCauseOf($e));
        }
    }

    public function test_aborts_early_when_content_length_is_over_max_size(): void
    {
        $client = new UntrustedHttpClient(new MockHttpClient(new MockResponse('small', [
            'response_headers' => ['Content-Length' => '5000'],
        ])), maxResponseBytes: 1000);

        $this->expectException(TransportExceptionInterface::class);
        $client->request('GET', 'https://public.test/')->getContent();
    }

    public function test_max_size_can_be_set_per_request(): void
    {
        $client = new UntrustedHttpClient(new MockHttpClient([
            new MockResponse(str_repeat('a', 2000)),
            new MockResponse(str_repeat('a', 2000)),
        ]), maxResponseBytes: 1000);

        $response = $client->request('GET', 'https://public.test/', ['extra' => ['max_response_bytes' => 5000]]);
        $this->assertSame(2000, strlen($response->getContent()));

        $this->expectException(TransportExceptionInterface::class);
        $client->request('GET', 'https://public.test/')->getContent();
    }

    public function test_calls_given_on_progress(): void
    {
        $called = false;
        $client = new UntrustedHttpClient(new MockHttpClient(new MockResponse('ok')));

        $client->request('GET', 'https://public.test/', [
            'on_progress' => function () use (&$called) {
                $called = true;
            },
        ])->getContent();

        $this->assertTrue($called);
    }

    public function test_is_cause_of_is_false_for_other_errors(): void
    {
        $this->assertFalse(ResponseTooLargeException::isCauseOf(new \RuntimeException('x', 0, new \LogicException())));
    }
}
