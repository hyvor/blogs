<?php

namespace App\Tests\Service\Billing;

use App\Service\Billing\LicenseChangedListener;
use App\Service\Billing\LicenseService;
use App\Service\Cache\Event\CacheClearTemplatesEvent;
use App\Tests\Factory\BlogFactory;
use Hyvor\Internal\Billing\BillingFake;
use Hyvor\Internal\Billing\License\BlogsLicense;
use Hyvor\Internal\Billing\License\Resolved\ResolvedLicense;
use Hyvor\Internal\Billing\License\Resolved\ResolvedLicenseType;
use Hyvor\Internal\Bundle\Comms\Event\FromCore\License\LicenseChanged;
use Hyvor\Internal\Bundle\Testing\KernelTestCase;
use Hyvor\Internal\Component\Component;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Cache\CacheItemPoolInterface;

#[CoversClass(LicenseChangedListener::class)]
class LicenseChangedListenerTest extends KernelTestCase
{

    protected function setUp(): void
    {
        parent::setUp();
        $this->getService(CacheItemPoolInterface::class)->clear();
    }

    private function licenseService(): LicenseService
    {
        return $this->getService(LicenseService::class);
    }

    private function billing(): BillingFake
    {
        return $this->getService(BillingFake::class);
    }

    /**
     * @throws \App\Service\Billing\FailedToGetLicenseException
     */
    public function test_clears_caches_when_branding_changes(): void
    {
        $blog1 = BlogFactory::createOne(['organization_id' => 1]);
        $blog2 = BlogFactory::createOne(['organization_id' => 1]);

        $oldBlogsLicense = BlogsLicense::trial();
        $oldBlogsLicense->noBranding = false;
        $oldLicense = new ResolvedLicense(ResolvedLicenseType::TRIAL, $oldBlogsLicense);
        $this->billing()->setLicenses([1 => $oldLicense]);

        // seed the license cache
        $this->licenseService()->getCachedLicenseForBlog($blog1);

        $newBlogsLicense = BlogsLicense::trial();
        $newBlogsLicense->noBranding = true;
        $newLicense = new ResolvedLicense(ResolvedLicenseType::SUBSCRIPTION, $newBlogsLicense);
        $this->billing()->setLicenses([1 => $newLicense]);

        $this->getEd()->dispatch(new LicenseChanged(
            1,
            Component::BLOGS,
            $oldLicense,
            $newLicense
        ));

        // license cache was cleared, so the fresh (new) license is returned now
        $this->assertSame($newLicense, $this->licenseService()->getCachedLicenseForBlog($blog1));

        // template cache was cleared for every blog in the organization
        $this->getEd()->assertDispatchedCount(CacheClearTemplatesEvent::class, 2);
        $clearedBlogIds = array_values(array_map(
            fn(CacheClearTemplatesEvent $event) => $event->blog->getId(),
            array_filter(
                $this->getEd()->getDispatchedEvents(),
                fn($event) => $event instanceof CacheClearTemplatesEvent
            )
        ));
        $this->assertEqualsCanonicalizing([$blog1->getId(), $blog2->getId()], $clearedBlogIds);
    }

    /**
     * @throws \App\Service\Billing\FailedToGetLicenseException
     */
    public function test_clears_only_license_cache_when_branding_unchanged(): void
    {
        $blog = BlogFactory::createOne(['organization_id' => 1]);

        $oldBlogsLicense = BlogsLicense::trial();
        $oldBlogsLicense->noBranding = false;
        $oldLicense = new ResolvedLicense(ResolvedLicenseType::TRIAL, $oldBlogsLicense);
        $this->billing()->setLicenses([1 => $oldLicense]);

        // seed the license cache
        $this->licenseService()->getCachedLicenseForBlog($blog);
        $this->assertTrue($this->licenseService()->isBlogOnTrial($blog));

        // trial -> subscription, same branding
        $newBlogsLicense = BlogsLicense::trial();
        $newBlogsLicense->noBranding = false;
        $newLicense = new ResolvedLicense(ResolvedLicenseType::SUBSCRIPTION, $newBlogsLicense);
        $this->billing()->setLicenses([1 => $newLicense]);

        $this->getEd()->dispatch(new LicenseChanged(
            1,
            Component::BLOGS,
            $oldLicense,
            $newLicense
        ));

        // license cache was cleared: the blog is no longer on trial (noindex + banner removed)
        $this->assertSame($newLicense, $this->licenseService()->getCachedLicenseForBlog($blog));
        $this->assertFalse($this->licenseService()->isBlogOnTrial($blog));

        // template caches are kept, since branding did not change
        $this->getEd()->assertNotDispatched(CacheClearTemplatesEvent::class);
    }

    public function test_clears_template_cache_when_license_expires_or_restores(): void
    {
        BlogFactory::createOne(['organization_id' => 1]);

        $trial = new ResolvedLicense(ResolvedLicenseType::TRIAL, BlogsLicense::trial());
        $expired = new ResolvedLicense(ResolvedLicenseType::EXPIRED, null);

        // trial (branding shown) -> expired (no license, branding not shown)
        $this->getEd()->dispatch(new LicenseChanged(1, Component::BLOGS, $trial, $expired));
        $this->getEd()->assertDispatchedCount(CacheClearTemplatesEvent::class, 1);

        // expired -> trial
        $this->getEd()->dispatch(new LicenseChanged(1, Component::BLOGS, $expired, $trial));
        $this->getEd()->assertDispatchedCount(CacheClearTemplatesEvent::class, 2);
    }

}
