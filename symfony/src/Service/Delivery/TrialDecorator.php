<?php

namespace App\Service\Delivery;

use App\Entity\Blog;
use App\Service\AppConfig;
use App\Service\Billing\LicenseService;
use Symfony\Component\HttpFoundation\Response;

/**
 * Blogs of organizations on a trial (cloud) are:
 *  - not indexable by search engines (X-Robots-Tag: noindex on every response)
 *  - shown a banner explaining that, with an upgrade link
 *
 * This is applied on the final HTTP response (subdomain / custom domain delivery),
 * NOT on the cached delivery response, so a license change takes effect as soon as
 * the license cache is cleared (see LicenseChangedListener), without clearing blog caches.
 */
class TrialDecorator
{

    public const string BANNER_ID = 'hb-trial-banner';

    public function __construct(
        private LicenseService $licenseService,
        private AppConfig $appConfig,
    ) {}

    public function decorate(Blog $blog, Response $response): void
    {
        if (!$this->licenseService->isBlogOnTrial($blog)) {
            return;
        }

        $response->headers->set('X-Robots-Tag', 'noindex');

        if (!$response->isSuccessful() && !$response->isNotFound()) {
            return;
        }

        $contentType = (string) $response->headers->get('Content-Type');
        if (!str_starts_with($contentType, 'text/html')) {
            return;
        }

        $content = $response->getContent();
        if ($content === false || $content === '') {
            return;
        }

        $response->setContent($this->injectBanner($content));
    }

    private function injectBanner(string $html): string
    {
        $banner = $this->getBannerHtml();

        $pos = strripos($html, '</body>');
        if ($pos === false) {
            return $html . $banner;
        }

        return substr($html, 0, $pos) . $banner . substr($html, $pos);
    }

    public function getUpgradeUrl(): string
    {
        return $this->appConfig->getTlsMode()->getScheme() . '://' . $this->appConfig->getDomainApp() . '/console/billing';
    }

    private function getBannerHtml(): string
    {
        $id = self::BANNER_ID;
        $upgradeUrl = htmlspecialchars($this->getUpgradeUrl(), ENT_QUOTES);

        // inline styles + all:initial to prevent CSS leak
        return <<<HTML
<div id="$id" role="region" aria-label="Trial notice" style="all:initial;position:fixed;left:50%;bottom:16px;transform:translateX(-50%);z-index:2147483647;box-sizing:border-box;width:max-content;max-width:calc(100% - 24px);display:flex;align-items:center;gap:14px;padding:10px 15px 10px 20px;background:#18181b;color:#f4f4f5;border-radius:20px;box-shadow:0 8px 30px rgba(0,0,0,.25);font:14px/1.45 -apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;">
<span style="all:unset;display:block;">
<strong style="all:unset;font-weight:600;color:#fff;">This blog is on a free trial.</strong>
<span style="all:unset;color:#d4d4d8;"> It is hidden from search engines until upgraded.</span>
</span>
<a href="$upgradeUrl" target="_blank" rel="noopener" style="all:unset;cursor:pointer;flex-shrink:0;padding:6px 15px;border-radius:20px;background:#fff;color:#18181b;font-weight:600;white-space:nowrap;">Upgrade &rarr;</a>
<button type="button" aria-label="Dismiss" onclick="try{sessionStorage.setItem('$id','1')}catch(e){}this.parentNode.remove()" style="all:unset;cursor:pointer;flex-shrink:0;padding:2px 6px;color:#a1a1aa;font-size:18px;line-height:1;">&times;</button>
</div>
<script>try{if(sessionStorage.getItem('$id')){document.getElementById('$id').remove()}}catch(e){}</script>
HTML;
    }
}
