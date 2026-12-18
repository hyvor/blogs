<?php

namespace App\Tests\Api\Delivery;

use App\Api\Delivery\CustomDomainController;
use App\Entity\Enum\BlogHostingAt;
use App\Service\Delivery\TrialDecorator;
use App\Service\Hosting\CustomDomain\CustomDomainService;
use App\Tests\Case\ApiTestCase;
use App\Tests\Factory\BlogFactory;
use App\Tests\Factory\CustomDomainFactory;
use App\Tests\Factory\RouteFactory;
use App\Tests\Factory\ThemeFileFactory;
use Hyvor\Internal\Billing\BillingFake;
use Hyvor\Internal\Billing\License\BlogsLicense;
use Hyvor\Internal\Billing\License\Resolved\ResolvedLicense;
use Hyvor\Internal\Billing\License\Resolved\ResolvedLicenseType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\HttpFoundation\Response;

#[CoversClass(CustomDomainController::class)]
#[CoversClass(CustomDomainService::class)]
#[CoversClass(TrialDecorator::class)]
class CustomDomainTest extends ApiTestCase
{

    protected function setUp(): void
    {
        parent::setUp();
        // by default, blogs have a valid license
        $this->billing()->setLicenses(
            /** @param int[] $ids */
            fn(array $ids) => array_fill_keys(
                $ids,
                new ResolvedLicense(ResolvedLicenseType::SUBSCRIPTION, BlogsLicense::trial())
            )
        );
    }

    private function billing(): BillingFake
    {
        return $this->getService(BillingFake::class);
    }

    private function call(
        string $host,
        string $path,
        bool $https = true
    ): Response
    {
        $this->setEnvVar('CADDY_ROUTER', 'customdomain');
        $this->client->request('GET', $path, [], [], [
            'HTTP_HOST' => $host,
            'HTTPS' => $https ? 'on' : null,
        ]);

        return $this->client->getResponse();
    }

    public function test_redirects_when_blog_not_found(): void
    {
        $response = $this->call('nonexistent.customdomain.com', '/some/path');

        $this->assertResponseRedirects(
            'https://hyvor.com/blogs?via=custom_domain&host=nonexistent.customdomain.com&status=not_found',
            302
        );
    }

    public function test_redirects_when_blog_deleted(): void
    {
        $blog = BlogFactory::createOneWithPrimaryLanguage([
            'hosting_at' => BlogHostingAt::SUBDOMAIN,
            'deleted_at' => new \DateTimeImmutable(),
        ]);
        $customDomain = CustomDomainFactory::createActiveFor($blog, 'deleted.customdomain.com');
        $blog->setCustomDomain($customDomain);
        $this->getEm()->flush();

        $response = $this->call('deleted.customdomain.com', '/some/path');

        $this->assertResponseRedirects(
            'https://hyvor.com/blogs?via=custom_domain&host=deleted.customdomain.com&status=deleted',
            302
        );
    }

    public function test_redirects_when_blog_blocked(): void
    {
        $blog = BlogFactory::createOneWithPrimaryLanguage([
            'hosting_at' => BlogHostingAt::SUBDOMAIN,
            'blocked_at' => new \DateTimeImmutable(),
        ]);
        $customDomain = CustomDomainFactory::createActiveFor($blog, 'blocked.customdomain.com');
        $blog->setCustomDomain($customDomain);
        $this->getEm()->flush();

        $this->call('blocked.customdomain.com', '/');

        $this->assertResponseRedirects(
            'https://hyvor.com/blogs?via=custom_domain&host=blocked.customdomain.com&status=blocked',
            302
        );
    }

    public function test_redirects_when_license_expired(): void
    {
        $blog = BlogFactory::createOneWithPrimaryLanguage([
            'hosting_at' => BlogHostingAt::SUBDOMAIN,
            'organization_id' => 1,
        ]);
        $customDomain = CustomDomainFactory::createActiveFor($blog, 'expired.customdomain.com');
        $blog->setCustomDomain($customDomain);
        $this->getEm()->flush();
        $this->billing()->setLicenses([
            1 => new ResolvedLicense(ResolvedLicenseType::EXPIRED),
        ]);

        $this->call('expired.customdomain.com', '/');

        $this->assertResponseRedirects(
            'https://hyvor.com/blogs?via=custom_domain&host=expired.customdomain.com&status=license_expired',
            302
        );
    }

    #[TestWith(['auto'])]
    #[TestWith(['manual'])]
    #[TestWith(['external'])]
    public function test_redirects_http_app_domain_to_https(string $tlsMode): void
    {
        $this->setEnvVar('TLS_MODE', $tlsMode);

        $this->call('blogs.hyvor.com', '/console/10?tab=posts', https: false);

        $this->assertResponseRedirects('https://blogs.hyvor.com/console/10?tab=posts', 308);
    }

    public function test_does_not_redirect_app_domain_to_https_when_tls_disabled(): void
    {
        $this->setEnvVar('TLS_MODE', 'disabled');

        $this->call('blogs.hyvor.com', '/console', https: false);

        $this->assertResponseRedirects(
            'https://hyvor.com/blogs?via=custom_domain&host=blogs.hyvor.com&status=not_found',
            302
        );
    }


    public function test_returns_response_when_blog_found(): void
    {
        $blog = BlogFactory::createOneWithPrimaryLanguage([
            'hosting_at' => BlogHostingAt::SUBDOMAIN,
        ]);
        $customDomain = CustomDomainFactory::createActiveFor($blog, 'ishini.io');
        $blog->setCustomDomain($customDomain);
        $this->getEm()->flush();
        RouteFactory::createDefaultsFor($blog);
        ThemeFileFactory::createIndexTwig($blog, '<h1>Hello World</h1>');

        $response = $this->call('ishini.io', '/');

        $this->assertEquals(200, $response->getStatusCode());
        $content = $response->getContent();
        $this->assertNotFalse($content);
        $this->assertStringContainsString('<h1>Hello World</h1>', $content);
    }

    public function test_trial_blog_is_noindex_and_shows_banner(): void
    {
        $this->billing()->setLicenses(
            /** @param int[] $ids */
            fn(array $ids) => array_fill_keys(
                $ids,
                new ResolvedLicense(ResolvedLicenseType::TRIAL, BlogsLicense::trial())
            )
        );

        $blog = BlogFactory::createOneWithPrimaryLanguage([
            'hosting_at' => BlogHostingAt::SUBDOMAIN,
        ]);
        $customDomain = CustomDomainFactory::createActiveFor($blog, 'ishini.io');
        $blog->setCustomDomain($customDomain);
        $this->getEm()->flush();
        RouteFactory::createDefaultsFor($blog);
        ThemeFileFactory::createIndexTwig($blog, '<h1>Hello World</h1>');

        $response = $this->call('ishini.io', '/');

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertSame('noindex', $response->headers->get('X-Robots-Tag'));
        $content = $response->getContent();
        $this->assertNotFalse($content);
        $this->assertStringContainsString('<h1>Hello World</h1>', $content);
        // no </body>: appended at the end
        $this->assertStringContainsString('id="' . TrialDecorator::BANNER_ID . '"', $content);
        $this->assertStringContainsString('https://blogs.hyvor.com/console/billing', $content);
    }

    public function test_for_unknown_acme_token(): void
    {
        $blog = BlogFactory::createOne();
        $customDomain = CustomDomainFactory::createActiveFor($blog, 'supun.io');
        $blog->setCustomDomain($customDomain);
        $this->getEm()->flush();

        $response = $this->call('supun.io', '/.well-known/acme-challenge/unknown-token', https: false);

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertSame('', $response->getContent());
    }

    public function test_for_known_acme_token(): void
    {
        $token = 'test-token-123';
        $keyAuth = 'test-key-auth-value';
        $cache = $this->getService(CacheItemPoolInterface::class);

        $cacheItem = $cache->getItem('acme_challenge_' . $token);
        $cacheItem->set($keyAuth);
        $cache->save($cacheItem);

        $response = $this->call('some.customdomain.com', '/.well-known/acme-challenge/' . $token, https: false);

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertStringContainsString('text/plain', (string) $response->headers->get('Content-Type'));
        $this->assertSame($keyAuth, $response->getContent());
    }


}
