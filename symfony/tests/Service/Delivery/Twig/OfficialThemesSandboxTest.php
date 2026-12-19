<?php

namespace App\Tests\Service\Delivery\Twig;

use App\Entity\Enum\BlogHostingAt;
use App\Entity\Post;
use App\Service\Delivery\PathMatcher;
use App\Service\Delivery\Twig\TwigRendererService;
use App\Service\Delivery\Twig\TwigSandboxPolicy;
use App\Service\Theme\ThemeFilesService;
use App\Tests\Factory\BlogFactory;
use App\Tests\Factory\PostFactory;
use App\Tests\Factory\TagFactory;
use App\Tests\Factory\TagVariantFactory;
use App\Tests\Factory\UserFactory;
use App\Tests\Factory\UserVariantFactory;
use Doctrine\ORM\EntityManagerInterface;
use Hyvor\Internal\Bundle\Testing\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Renders the official themes through the real delivery pipeline with the sandbox enabled,
 * to make sure the sandbox policy does not break them (runtime checks such as __toString included).
 *
 * Uses the themes in the RepoSync fixture zip. To check a full checkout of hyvor/hyvor-blogs-themes:
 *   HB_THEMES_DIR=/path/to/hyvor-blogs-themes bin/phpunit tests/Service/Delivery/Twig/OfficialThemesSandboxTest.php
 */
#[CoversClass(TwigRendererService::class)]
#[CoversClass(TwigSandboxPolicy::class)]
class OfficialThemesSandboxTest extends KernelTestCase
{
    private const string FIXTURE_ZIP = __DIR__ . '/../../Theme/RepoSync/github-themes.zip';

    /**
     * @return array<string, array{array<string, string>}> theme => [[path in theme => content]]
     */
    public static function themes(): array
    {
        $themes = [];
        $dir = getenv('HB_THEMES_DIR') ?: null;

        if ($dir !== null) {
            foreach (glob($dir . '/{original,ported}/*', GLOB_BRACE | GLOB_ONLYDIR) ?: [] as $themeDir) {
                $files = [];
                $iterator = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($themeDir, \FilesystemIterator::SKIP_DOTS)
                );
                foreach ($iterator as $file) {
                    /** @var \SplFileInfo $file */
                    $files[substr($file->getPathname(), strlen($themeDir) + 1)] = (string)file_get_contents(
                        $file->getPathname()
                    );
                }
                $themes[basename($themeDir)] = [$files];
            }
            return array_filter($themes, fn($theme) => isset($theme[0]['templates/index.twig']));
        }

        $zip = new \ZipArchive();
        $zip->open(self::FIXTURE_ZIP);
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string)$zip->getNameIndex($i);
            if (preg_match('#^[^/]+/(?:original|ported)/([^/]+)/(.+[^/])$#', $name, $m)) {
                $themes[$m[1]][0][$m[2]] = (string)$zip->getFromIndex($i);
            }
        }
        $zip->close();

        // the fixture contains some themes without templates (only license/config)
        return array_filter($themes, fn($theme) => isset($theme[0]['templates/index.twig']));
    }

    /**
     * @param array<string, string> $files
     */
    private function zip(array $files): string
    {
        $path = (string)tempnam(sys_get_temp_dir(), 'hb-theme');
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::OVERWRITE);
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
        $content = (string)file_get_contents($path);
        unlink($path);
        return $content;
    }

    /**
     * @param array<string, string> $files
     * @throws \App\Service\Theme\Exception\ThemeImportException
     */
    #[DataProvider('themes')]
    public function test_theme_renders_in_sandbox(array $files): void
    {
        $blog = BlogFactory::createOneWithLanguageAndRoutes(['hosting_at' => BlogHostingAt::SUBDOMAIN]);
        $language = $blog->getLanguages()[0];

        $post = PostFactory::createPublishedOneForWithVariants(
            $blog,
            ['code_head' => '<meta name="x-post" content="{{ _post.id }}">'],
        );

        $user = UserFactory::createOne(['blog' => $blog]);
        UserVariantFactory::createOne(['user' => $user, 'language' => $language, 'name' => 'Author Name']);
        $post->getAuthors()->add($user);

        $tag = TagFactory::createOne(['blog' => $blog]);
        TagVariantFactory::createOneFor($tag, ['language' => $language, 'name' => 'My Tag']);
        $post->getTags()->add($tag);

        $this->getService(EntityManagerInterface::class)->flush();

        $this->getService(ThemeFilesService::class)->updateFilesFromZip($blog, $this->zip($files));

        $pathMatcher = $this->getService(PathMatcher::class);
        $paths = [
            '/',
            '/' . $this->slug($post),
            '/tag/' . $tag->getSlug(),
            '/author/' . $user->getSlug(),
            '/feed',
        ];

        foreach ($paths as $path) {
            $response = $pathMatcher->match($blog, $path);
            $content = (string)$response->content;

            $this->assertStringNotContainsString('is not allowed', $content, "Sandbox blocked $path");
            $this->assertStringNotContainsString('must be a Closure', $content, "Sandbox blocked $path");
            $this->assertSame(200, $response->status, "$path failed: " . strip_tags($content));
        }
    }

    private function slug(Post $post): string
    {
        $variant = $post->getVariants()->first();
        $this->assertNotFalse($variant);
        return (string)$variant->getSlug();
    }
}
