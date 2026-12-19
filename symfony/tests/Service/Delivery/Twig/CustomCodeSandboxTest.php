<?php

namespace App\Tests\Service\Delivery\Twig;

use App\Entity\Enum\BlogHostingAt;
use App\Entity\Meta\BlogMeta;
use App\Service\Delivery\PathMatcher;
use App\Service\Delivery\Processor\RobotsTxtProcessor;
use App\Service\Delivery\Twig\TwigRendererService;
use App\Tests\Factory\BlogFactory;
use App\Tests\Factory\LanguageFactory;
use App\Tests\Factory\PostFactory;
use App\Tests\Factory\TagFactory;
use App\Tests\Factory\ThemeFileFactory;
use Doctrine\ORM\EntityManagerInterface;
use Hyvor\Internal\Bundle\Testing\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * SECURITY regression: the reported RCE. A contributor (POSTS_WRITE) put Twig in a post's code_head,
 * which was compiled unsandboxed when the page/preview rendered: {{ ['id']|map('system')|join }}.
 */
#[CoversClass(TwigRendererService::class)]
#[CoversClass(PathMatcher::class)]
#[CoversClass(RobotsTxtProcessor::class)]
class CustomCodeSandboxTest extends KernelTestCase
{
    private string $canary;

    protected function setUp(): void
    {
        parent::setUp();
        $this->canary = sys_get_temp_dir() . '/hb-twig-canary-' . bin2hex(random_bytes(6));
        @unlink($this->canary);
    }

    protected function tearDown(): void
    {
        $executed = file_exists($this->canary);
        @unlink($this->canary);
        $this->assertFalse($executed, 'A PHP function was executed from custom code');
        parent::tearDown();
    }

    private function payload(): string
    {
        return "{{ ['{$this->canary}']|map('touch')|join }}";
    }

    public function test_post_and_tag_custom_code_cannot_execute_php(): void
    {
        $blog = BlogFactory::createOneWithLanguageAndRoutes();
        $post = PostFactory::createPublishedOneForWithVariants($blog, ['code_head' => $this->payload()]);
        $tag = TagFactory::createOne(['blog' => $blog, 'code_foot' => $this->payload()]);
        $post->getTags()->add($tag);
        $this->getService(EntityManagerInterface::class)->flush();

        ThemeFileFactory::createTemplateTwig($blog, 'post.twig', '{{ _head | template }}{{ _foot | template }}');

        $variant = $post->getVariants()->first();
        $this->assertNotFalse($variant);
        $response = $this->getService(PathMatcher::class)->match($blog, '/' . $variant->getSlug());

        $this->assertSame(500, $response->status);
        // map is allowed in custom code, but the sandbox only accepts arrow functions (no string callables)
        $this->assertStringContainsString('must be a Closure in sandbox mode', (string)$response->content);
    }

    public function test_custom_code_twig_variables_still_work(): void
    {
        $blog = BlogFactory::createOneWithLanguageAndRoutes();
        $post = PostFactory::createPublishedOneForWithVariants($blog, [
            'code_head' => '<meta name="x" content="post-{{ _post.id }}-{{ _blog.subdomain|default(\'none\') }}">',
        ]);
        ThemeFileFactory::createTemplateTwig($blog, 'post.twig', '{{ _head | template }}');

        $variant = $post->getVariants()->first();
        $this->assertNotFalse($variant);
        $response = $this->getService(PathMatcher::class)->match($blog, '/' . $variant->getSlug());

        $this->assertSame(200, $response->status);
        $this->assertStringContainsString(
            'content="post-' . $post->getId() . '-' . $blog->getSubdomain() . '"',
            (string)$response->content
        );
    }

    public function test_custom_code_cannot_use_theme_features(): void
    {
        $blog = BlogFactory::createOneWithLanguageAndRoutes();
        $post = PostFactory::createPublishedOneForWithVariants($blog, [
            'code_head' => "{{ data(endpoint: 'posts')|length }}",
        ]);
        ThemeFileFactory::createTemplateTwig($blog, 'post.twig', '{{ _head | template }}');

        $variant = $post->getVariants()->first();
        $this->assertNotFalse($variant);
        $response = $this->getService(PathMatcher::class)->match($blog, '/' . $variant->getSlug());

        $this->assertSame(500, $response->status);
        // theme functions don't even exist in the minimal environment
        $this->assertStringContainsString('Unknown "data" function', (string)$response->content);
    }

    public function test_robots_txt_cannot_execute_php(): void
    {
        $meta = new BlogMeta();
        $meta->seo_robots_txt = "Sitemap: {{ _blog.base_url }}/sitemap.xml\n" . $this->payload();
        $blog = BlogFactory::createOne(['hosting_at' => BlogHostingAt::SUBDOMAIN, 'meta' => $meta]);
        LanguageFactory::createOnePrimaryFor($blog, ['code' => 'en']);

        $response = $this->getService(PathMatcher::class)->match($blog, '/robots.txt');

        // a sandbox violation falls back to the raw (uncompiled) robots.txt
        $this->assertSame($meta->seo_robots_txt, $response->content);
    }
}
