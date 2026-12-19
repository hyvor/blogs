<?php

namespace App\Tests\Service\Delivery\Twig;

use App\Service\Delivery\Twig\MinimalTwigRenderer;
use App\Service\Delivery\Twig\TwigRendererService;
use App\Service\Delivery\Twig\TwigSandboxPolicy;
use Hyvor\Internal\Bundle\Testing\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(TwigSandboxPolicy::class)]
#[CoversClass(TwigRendererService::class)]
#[CoversClass(MinimalTwigRenderer::class)]
class TwigSandboxPolicyTest extends KernelTestCase
{
    // always-allowed tests (defined, empty, ...) are usable without being in a policy
    private const array ALWAYS_ALLOWED_TESTS = [
        'defined', 'divisible by', 'empty', 'even', 'iterable', 'mapping', 'none', 'null', 'odd', 'same as',
        'sequence', 'true',
    ];

    /**
     * Everything registered in the THEME environment that is deliberately NOT allowed.
     * If this test fails because something new was registered (new extension, new TwigFilter, Twig upgrade),
     * review it against the rules in TwigSandboxPolicy and add it to either the policy or this list.
     */
    private const array THEME_DENIED = [
        'tags' => ['autoescape', 'deprecated', 'flush', 'guard', 'types'],
        'filters' => ['convert_encoding', 'format_*_number', 'format_list', 'invoke', 'shuffle', 'spaceless', 'u'],
        'functions' => [
            'attribute', 'collate', 'constant', 'country_names', 'country_timezones', 'currency_names', 'enum',
            'enum_cases', 'include_only', 'language_names', 'locale_names', 'script_names', 'source',
            'timezone_names',
        ],
        'tests' => ['constant', ...self::ALWAYS_ALLOWED_TESTS],
    ];

    /**
     * Everything registered in the MINIMAL environment (Twig core only) that is deliberately NOT allowed.
     */
    private const array MINIMAL_DENIED = [
        'tags' => [
            'apply', 'autoescape', 'block', 'deprecated', 'do', 'embed', 'extends', 'flush', 'from', 'guard',
            'import', 'include', 'macro', 'set', 'types', 'use', 'with',
        ],
        'filters' => [
            'abs', 'batch', 'capitalize', 'column', 'convert_encoding', 'date_modify', 'filter', 'find', 'first',
            'format', 'invoke', 'join', 'keys', 'last', 'length', 'lower', 'map', 'merge', 'nl2br',
            'number_format', 'reduce', 'replace', 'reverse', 'round', 'shuffle', 'slice', 'sort', 'spaceless',
            'split', 'striptags', 'title', 'trim', 'upper',
        ],
        'functions' => [
            'attribute', 'block', 'constant', 'cycle', 'date', 'enum', 'enum_cases', 'include', 'include_only',
            'max', 'min', 'parent', 'random', 'range', 'source',
        ],
        'tests' => ['constant', ...self::ALWAYS_ALLOWED_TESTS],
    ];

    /**
     * Must never be allowed in either policy, regardless of what is registered: these reach PHP directly.
     * (Callable-taking filters like map/filter are allowed for themes: the sandbox only accepts arrow functions,
     * see TwigSandboxTest::test_higher_order_filters_reject_non_closure_callables.)
     */
    private const array NEVER_ALLOWED = [
        'tags' => ['guard', 'sandbox'],
        'filters' => [],
        'functions' => ['constant', 'enum', 'enum_cases', 'attribute', 'source', 'template_from_string', 'dump'],
        'tests' => ['constant'],
    ];

    private const array THEME_ALLOWED = [
        'tags' => TwigSandboxPolicy::THEME_TAGS,
        'filters' => TwigSandboxPolicy::THEME_FILTERS,
        'functions' => TwigSandboxPolicy::THEME_FUNCTIONS,
        'tests' => TwigSandboxPolicy::THEME_TESTS,
    ];

    private const array MINIMAL_ALLOWED = [
        'tags' => TwigSandboxPolicy::MINIMAL_TAGS,
        'filters' => TwigSandboxPolicy::MINIMAL_FILTERS,
        'functions' => TwigSandboxPolicy::MINIMAL_FUNCTIONS,
        'tests' => TwigSandboxPolicy::MINIMAL_TESTS,
    ];

    public function test_policies_are_strict(): void
    {
        $this->assertTrue(TwigSandboxPolicy::theme()->isStrict());
        $this->assertTrue(TwigSandboxPolicy::minimal()->isStrict());
    }

    public function test_dangerous_items_are_never_allowed(): void
    {
        foreach ([self::THEME_ALLOWED, self::MINIMAL_ALLOWED] as $allowed) {
            foreach (self::NEVER_ALLOWED as $type => $names) {
                foreach ($names as $name) {
                    $this->assertNotContains($name, $allowed[$type], "$type '$name' must never be allowed");
                }
            }
        }
    }

    public function test_minimal_policy_is_a_subset_of_the_theme_policy(): void
    {
        foreach (self::MINIMAL_ALLOWED as $type => $names) {
            $this->assertSame([], array_values(array_diff($names, self::THEME_ALLOWED[$type])), $type);
        }
    }

    public function test_every_registered_item_is_reviewed_in_theme_environment(): void
    {
        $registered = $this->getService(TwigRendererService::class)->describeEnvironment();
        $this->assertReviewed($registered, self::THEME_ALLOWED, self::THEME_DENIED);

        $this->assertNotContains('template_from_string', $registered['functions']);
        $this->assertNotContains('dump', $registered['functions']);
    }

    public function test_every_registered_item_is_reviewed_in_minimal_environment(): void
    {
        $registered = $this->getService(MinimalTwigRenderer::class)->describeEnvironment();
        $this->assertReviewed($registered, self::MINIMAL_ALLOWED, self::MINIMAL_DENIED);

        // Twig core only: none of our filters/functions exist in the minimal environment
        foreach (['data', 'icon', 'rich_schema', 'is_current_url', 'template_from_string', 'dump'] as $function) {
            $this->assertNotContains($function, $registered['functions']);
        }
        foreach (['lang', 'asset', 'asset_url', 'template', 'custom_code', 'slug', 'format_date', 'u'] as $filter) {
            $this->assertNotContains($filter, $registered['filters']);
        }
    }

    /**
     * @param array{tags: string[], filters: string[], functions: string[], tests: string[]} $registered
     * @param array<string, string[]> $allowed
     * @param array<string, string[]> $denied
     */
    private function assertReviewed(array $registered, array $allowed, array $denied): void
    {
        foreach ($registered as $type => $names) {
            $unreviewed = array_values(array_diff($names, array_merge($allowed[$type], $denied[$type])));
            $this->assertSame([], $unreviewed, "Unreviewed Twig $type: add them to TwigSandboxPolicy or the denied list");

            // no typos / stale entries in the allow-list
            $unknown = array_values(array_diff($allowed[$type], $names));
            $this->assertSame([], $unknown, "Allowed Twig $type that are not registered");
        }
    }

    public function test_official_themes_are_allowed_by_the_theme_policy(): void
    {
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open(__DIR__ . '/../../Theme/RepoSync/github-themes.zip'));

        /** @var array<string, array<string, string>> $themes theme => [file name => content] */
        $themes = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string)$zip->getNameIndex($i);
            if (preg_match('#/(original|ported)/([^/]+)/templates/([^/]+\.twig)$#', $name, $m)) {
                $themes[$m[2]][$m[3]] = (string)$zip->getFromIndex($i);
            }
        }
        $zip->close();

        $this->assertNotEmpty($themes);

        $renderer = $this->getService(TwigRendererService::class);
        foreach ($themes as $theme => $files) {
            foreach (array_keys($files) as $file) {
                // The sandbox checks a template's tags/filters/functions/tests when it is loaded, before
                // any of it renders. Rendering without a real context fails later for unrelated reasons
                // (missing variables), which is fine: only a SecurityError means the policy blocks the theme.
                try {
                    $renderer->renderFromFiles($files, [
                        '_blog' => ['subdomain' => 'theme-check', 'base_url' => '', 'languages' => []],
                        '_lang' => ['code' => 'en', 'name' => 'English'],
                        '_meta' => ['url' => '', 'title' => ''],
                    ], $file);
                } catch (\Twig\Sandbox\SecurityError $e) {
                    $this->fail("Official theme $theme/$file is blocked by the sandbox: " . $e->getMessage());
                } catch (\Twig\Error\Error) {
                }
            }
        }
    }
}
