<?php

namespace App\Service\Billing;

use App\Service\Blog\BlogService;
use App\Service\Cache\BlogCacheService;
use Hyvor\Internal\Billing\License\BlogsLicense;
use Hyvor\Internal\Billing\License\License;
use Hyvor\Internal\Bundle\Comms\Event\FromCore\License\LicenseChanged;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener]
class LicenseChangedListener
{

    public function __construct(
        private LicenseService $licenseService,
        private BlogCacheService $blogCacheService,
        private BlogService $blogService
    ) {}

    /**
     * The cached license (LicenseService::getCachedLicenseForBlog) is used in delivery for:
     *  - trial: noindex + trial banner (TrialDecorator, applied on every response, not cached)
     *  - expired: redirecting the blog to the homepage (BlogHomepageRedirector)
     *  - branding: the `_branding` template variable (baked into cached template responses)
     *
     * So, the license cache is always cleared on any change, while the template caches of the
     * organization's blogs are only cleared when the branding changes (clearing them is expensive).
     */
    public function __invoke(LicenseChanged $event): void
    {
        $organizationId = $event->getOrganizationId();

        $this->licenseService->clearLicenseCache($organizationId);

        if ($this->getNoBranding($event->getPreviousLicense()->license) === $this->getNoBranding($event->getNewLicense()->license)) {
            return;
        }

        foreach ($this->blogService->getBlogsByOrganizationId($organizationId) as $blog) {
            $this->blogCacheService->clearTemplateCache($blog);
        }
    }

    private function getNoBranding(?License $license): bool
    {
        return $license instanceof BlogsLicense ? $license->noBranding : true;
    }
}
