<?php

namespace App\Tests\Service\Delivery\Twig;

use App\Service\Delivery\Twig\MinimalTwigRenderer;
use App\Service\Delivery\Twig\TwigExtensions;
use App\Service\Delivery\Twig\TwigRendererService;
use App\Service\Delivery\Twig\TwigSandboxPolicy;
use Hyvor\Internal\Bundle\Testing\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Twig\Error\Error;
use Twig\Error\RuntimeError;
use Twig\Sandbox\SecurityError;

/**
 * SECURITY: templates are written by untrusted users. Themes (admins) use the theme policy;
 * custom code (authors, contributors), robots.txt, blocks and the feed use the minimal policy.
 * None of them may reach PHP. Payloads that would call a PHP function use `touch` on a canary file,
 * so a test can prove the function was never executed (not only that an exception was thrown).
 */
#[CoversClass(TwigRendererService::class)]
#[CoversClass(MinimalTwigRenderer::class)]
#[CoversClass(TwigSandboxPolicy::class)]
#[CoversClass(TwigExtensions::class)]
class TwigSandboxTest extends KernelTestCase
{
    private string $canary;

    private const array CONTEXT = [
        '_blog' => ['subdomain' => 'none', 'base_url' => 'https://example.com', 'languages' => []],
        '_lang' => ['code' => 'en', 'name' => 'English'],
        '_meta' => ['url' => 'https://example.com', 'title' => 'T'],
    ];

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
        $this->assertFalse($executed, 'A PHP function was executed from a template');
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $vars
     */
    private function theme(string $template, array $vars = []): string
    {
        return $this->getService(TwigRendererService::class)->renderThemeString($template, $vars + self::CONTEXT);
    }

    /**
     * @param array<string, mixed> $vars
     */
    private function minimal(string $template, array $vars = []): string
    {
        return $this->getService(MinimalTwigRenderer::class)->render($template, $vars + self::CONTEXT);
    }

    /**
     * Custom code as delivered: `custom_code` filter called from a theme render (like _head.twig does).
     */
    private function customCode(string $code): string
    {
        return $this->theme('{{ code | custom_code }}', ['code' => $code]);
    }

    private function payload(string $template): string
    {
        return str_replace('CANARY', $this->canary, $template);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function codeExecutionPayloads(): array
    {
        return [
            // the reported exploit: string callables in higher-order filters
            'map' => ["{{ ['CANARY']|map('touch')|join }}"],
            'map in apply' => ["{% apply map('touch') %}CANARY{% endapply %}"],
            'filter' => ["{{ ['CANARY']|filter('touch')|join }}"],
            'reduce' => ["{{ ['CANARY']|reduce('touch', 'CANARY') }}"],
            'find' => ["{{ ['CANARY']|find('touch') }}"],
            'invoke' => ["{{ 'touch'|invoke('CANARY') }}"],
            'map via variable' => ["{% set f = 'tou' ~ 'ch' %}{{ ['CANARY']|map(f)|join }}"],

            // reaching PHP runtime / internals
            'constant function' => ["{{ constant('PHP_VERSION') }}"],
            'constant test' => ["{{ 'x' is constant('PHP_VERSION') ? 'y' }}"],
            'enum' => ["{{ enum('App\\\\Entity\\\\Enum\\\\UserRole').ADMIN }}"],
            'enum_cases' => ["{{ enum_cases('App\\\\Entity\\\\Enum\\\\UserRole')|length }}"],
            'source' => ["{{ source('index.twig') }}"],
            'template_from_string' => ["{{ include(template_from_string(\"{{ ['CANARY']|map('touch')|join }}\")) }}"],
            'dump' => ['{{ dump() }}'],
            'u (object)' => ["{{ 'abc'|u.upper }}"],

            // tags
            'guard' => ['{% guard function system %}{{ system("touch CANARY") }}{% endguard %}'],
            'autoescape' => ['{% autoescape false %}x{% endautoescape %}'],
            'deprecated' => ['{% deprecated "x" %}'],
        ];
    }

    #[DataProvider('codeExecutionPayloads')]
    public function test_payload_is_rejected_in_theme_template(string $template): void
    {
        $this->expectException(Error::class);
        $this->theme($this->payload($template));
    }

    #[DataProvider('codeExecutionPayloads')]
    public function test_payload_is_rejected_in_included_theme_file(string $template): void
    {
        $this->expectException(Error::class);
        $this->getService(TwigRendererService::class)->renderFromFiles([
            'index.twig' => "{% extends 'base.twig' %}{% block body %}{% include 'partial.twig' %}{% endblock %}",
            'base.twig' => '{% block body %}{% endblock %}',
            'partial.twig' => $this->payload($template),
        ], self::CONTEXT, 'index.twig');
    }

    #[DataProvider('codeExecutionPayloads')]
    public function test_payload_is_rejected_in_theme_template_filter(string $template): void
    {
        $this->expectException(Error::class);
        $this->theme('{{ code | template }}', ['code' => $this->payload($template)]);
    }

    #[DataProvider('codeExecutionPayloads')]
    public function test_payload_is_rejected_in_minimal(string $template): void
    {
        // robots.txt, blocks, feed
        $this->expectException(Error::class);
        $this->minimal($this->payload($template));
    }

    #[DataProvider('codeExecutionPayloads')]
    public function test_payload_is_rejected_in_custom_code(string $template): void
    {
        $this->expectException(Error::class);
        $this->customCode($this->payload($template));
    }

    /**
     * Features themes may use, but custom code / robots.txt / blocks / feed may not.
     *
     * @return array<string, array{string}>
     */
    public static function themeOnlyFeatures(): array
    {
        return [
            'data()' => ["{{ data(endpoint: 'posts')|length }}"],
            'lang' => ["{{ 'x'|lang }}"],
            'asset' => ["{{ 'x.css'|asset }}"],
            'asset_url' => ["{{ 'x.css'|asset_url }}"],
            'template' => ["{{ '{{ 1 }}'|template }}"],
            'custom_code' => ["{{ '{{ 1 }}'|custom_code }}"],
            'icon()' => ["{{ icon('bootstrap', 'x') }}"],
            'rich_schema()' => ['{{ rich_schema() }}'],
            'include' => ["{% include 'index.twig' %}"],
            'include()' => ["{{ include('index.twig') }}"],
            'extends' => ["{% extends 'index.twig' %}"],
            'block' => ['{% block a %}{% endblock %}'],
            'macro' => ['{% macro m() %}{% endmacro %}'],
            'set' => ['{% set a = 1 %}'],
            'range (..)' => ['{% for i in 1..3 %}{{ i }}{% endfor %}'],
            'sort' => ["{{ ['b', 'a']|sort|join }}"],
            'filter' => ["{{ ['a']|filter(x => x) }}"],
            'reduce' => ["{{ [1]|reduce((c, x) => c + x) }}"],
            'find' => ["{{ ['a']|find(x => x) }}"],
            'column' => ["{{ [{a: 1}]|column('a') }}"],
            'upper' => ["{{ 'a'|upper }}"],
            'slug' => ["{{ 'a b'|slug }}"],
            'format_date' => ["{{ 0|format_date }}"],
        ];
    }

    #[DataProvider('themeOnlyFeatures')]
    public function test_theme_only_feature_is_rejected_in_minimal(string $template): void
    {
        $this->expectException(Error::class);
        $this->minimal($template);
    }

    #[DataProvider('themeOnlyFeatures')]
    public function test_theme_only_feature_is_rejected_in_custom_code(string $template): void
    {
        $this->expectException(Error::class);
        $this->customCode($template);
    }

    /**
     * Attempts to make a higher-order filter/operator (allowed for themes) call something other than
     * a Twig arrow function. In the sandbox, Twig only accepts a \Closure (CoreExtension::checkArrow()).
     *
     * @return array<string, array{string}>
     */
    public static function callableBypassPayloads(): array
    {
        $payloads = [];
        foreach (['map', 'filter', 'find'] as $filter) {
            $payloads["$filter string"] = ["{{ ['CANARY']|$filter('touch')|json_encode }}"];
            $payloads["$filter named arg"] = ["{{ ['CANARY']|$filter(arrow: 'touch')|json_encode }}"];
            $payloads["$filter concatenated"] = ["{{ ['CANARY']|$filter('to' ~ 'uch')|json_encode }}"];
            $payloads["$filter variable"] = ["{% set f = 'touch' %}{{ ['CANARY']|$filter(f)|json_encode }}"];
            $payloads["$filter context variable"] = ["{{ ['CANARY']|$filter(fn)|json_encode }}"];
            $payloads["$filter array callable"] = ["{{ ['CANARY']|$filter(['DateTime', 'createFromFormat'])|json_encode }}"];
            $payloads["$filter callable from arrow"] = [
                "{% set f = ['touch']|map(x => x)|first %}{{ ['CANARY']|$filter(f)|json_encode }}",
            ];
        }

        $payloads['reduce string'] = ["{{ ['CANARY']|reduce('touch', 'CANARY') }}"];
        $payloads['reduce variable'] = ["{% set f = 'touch' %}{{ ['CANARY']|reduce(f, 'CANARY') }}"];
        $payloads['sort string'] = ["{{ ['CANARY', 'CANARY']|sort('touch')|join }}"];
        $payloads['sort variable'] = ["{% set f = 'touch' %}{{ ['CANARY', 'CANARY']|sort(f)|join }}"];
        $payloads['has some string'] = ["{{ ['CANARY'] has some 'touch' ? 'y' }}"];
        $payloads['has every string'] = ["{{ ['CANARY'] has every 'touch' ? 'y' }}"];

        // arrow function bodies are compiled in the same sandbox: they can't reach forbidden things either
        $payloads['arrow body constant()'] = ["{{ ['x']|map(x => constant('PHP_VERSION'))|join }}"];
        $payloads['arrow body source()'] = ["{{ ['x']|map(x => source('index.twig'))|join }}"];
        $payloads['arrow body nested string callable'] = ["{{ [['CANARY']]|map(x => x|map('touch'))|json_encode }}"];
        $payloads['arrow body method call'] = ["{{ ['x']|map(x => _self.getTemplateName())|join }}"];

        return $payloads;
    }

    #[DataProvider('callableBypassPayloads')]
    public function test_higher_order_filters_reject_non_closure_callables(string $template): void
    {
        $this->expectException(Error::class);
        $this->theme($this->payload($template), ['fn' => 'touch']);
    }

    #[DataProvider('callableBypassPayloads')]
    public function test_higher_order_filters_reject_non_closure_callables_in_template_filter(string $template): void
    {
        $this->expectException(Error::class);
        $this->theme('{{ code | template }}', ['code' => $this->payload($template), 'fn' => 'touch']);
    }

    #[DataProvider('callableBypassPayloads')]
    public function test_higher_order_filters_reject_non_closure_callables_in_theme_files(string $template): void
    {
        $this->expectException(Error::class);
        $this->getService(TwigRendererService::class)->renderFromFiles([
            'index.twig' => "{% include 'partial.twig' %}",
            'partial.twig' => $this->payload($template),
        ], self::CONTEXT + ['fn' => 'touch'], 'index.twig');
    }

    public function test_string_callables_fail_with_the_sandbox_closure_error(): void
    {
        // the error must come from the sandbox's Closure check (the filters themselves are allowed)
        foreach (['map', 'filter', 'find', 'sort'] as $filter) {
            try {
                $this->theme($this->payload("{{ ['CANARY', 'CANARY']|$filter('touch')|json_encode }}"));
                $this->fail("$filter accepted a string callable");
            } catch (RuntimeError $e) {
                $this->assertStringContainsString('must be a Closure in sandbox mode', $e->getMessage(), $filter);
            }
        }

        try {
            $this->theme($this->payload("{{ ['CANARY']|reduce('touch', 'CANARY') }}"));
            $this->fail('reduce accepted a string callable');
        } catch (RuntimeError $e) {
            $this->assertStringContainsString('must be a Closure in sandbox mode', $e->getMessage());
        }
    }

    public function test_higher_order_filters_work_with_arrow_functions(): void
    {
        $output = $this->theme(
            "{{ posts|map(p => p.title|upper)|join(',') }}|"
                . "{{ posts|filter(p => p.views > 10)|map(p => p.title)|join(',') }}|"
                . "{{ posts|reduce((sum, p) => sum + p.views, 0) }}|"
                . "{{ (posts|find(p => p.title == 'b')).views }}|"
                . "{{ posts|sort((a, b) => b.views <=> a.views)|map(p => p.title)|join(',') }}|"
                . "{{ posts|column('title')|join(',') }}|"
                . "{{ (posts has some p => p.views > 100) ? 'y' : 'n' }}{{ (posts has every p => p.views > 0) ? 'y' : 'n' }}",
            ['posts' => [
                ['title' => 'a', 'views' => 5],
                ['title' => 'b', 'views' => 20],
                ['title' => 'c', 'views' => 15],
            ]]
        );

        $this->assertSame('A,B,C|b,c|40|20|b,c,a|a,b,c|ny', $output);
    }

    public function test_map_rejects_string_callables_in_minimal_and_custom_code(): void
    {
        // map is allowed in the minimal policy: the sandbox's Closure check must still apply there
        foreach (['minimal', 'customCode'] as $renderer) {
            try {
                $this->$renderer($this->payload("{{ ['CANARY']|map('touch')|join }}"));
                $this->fail("map accepted a string callable in $renderer");
            } catch (RuntimeError $e) {
                $this->assertStringContainsString('must be a Closure in sandbox mode', $e->getMessage(), $renderer);
            }
        }
    }

    public function test_minimal_higher_order_and_list_filters_work(): void
    {
        $template = "{{ tags|length }}|{{ tags|join(', ') }}|{{ tags|map(t => '#' ~ t)|join(' ') }}";
        $vars = ['tags' => ['a', 'b']];

        $this->assertSame('2|a, b|#a #b', $this->minimal($template, $vars));
        $this->assertSame('2|a, b|#a #b', $this->theme('{{ code | custom_code }}', ['code' => $template] + $vars));
    }

    public function test_attribute_function_behaves_like_dot_notation(): void
    {
        $output = $this->theme(
            "{{ attribute(_blog, 'subdomain') }}|{{ attribute(items, key) }}|{{ attribute(items, 'missing')|default('d') }}",
            ['items' => ['k' => 'v'], 'key' => 'k']
        );
        $this->assertSame('none|v|d', $output);
    }

    public function test_attribute_function_cannot_call_disallowed_methods(): void
    {
        // slug returns a Symfony string object: only __toString is allowed on it
        $this->expectException(SecurityError::class);
        $this->theme("{{ attribute('a b'|slug, 'upper') }}");
    }

    public function test_shuffle_works_in_theme(): void
    {
        $output = $this->theme("{{ ['a', 'b', 'c']|shuffle|sort|join(',') }}");
        $this->assertSame('a,b,c', $output);
    }

    public function test_sort_rejects_string_callables_in_theme(): void
    {
        // `sort` is allowed for themes, but the sandbox only accepts arrow functions (\Closure) as its comparator
        try {
            $this->theme("{% set f = 'str' ~ 'cmp' %}{{ ['b', 'a']|sort(f)|join }}");
            $this->fail('sort() accepted a string callable');
        } catch (RuntimeError $e) {
            $this->assertStringContainsString('Closure', $e->getMessage());
        }

        $this->assertSame('a,b', $this->theme("{{ ['b', 'a']|sort((x, y) => x <=> y)|join(',') }}"));
    }

    public function test_nested_template_filter_stays_sandboxed(): void
    {
        // `map` is allowed for themes, so the sandbox's Closure check is what stops this
        $this->expectException(RuntimeError::class);
        $this->expectExceptionMessage('must be a Closure in sandbox mode');
        $this->theme('{{ a | template }}', [
            'a' => '{{ b | template }}',
            'b' => $this->payload("{{ ['CANARY']|map('touch')|join }}"),
        ]);
    }

    public function test_objects_never_reach_templates(): void
    {
        $object = new class {
            public static int $calls = 0;
            public string $visible = 'public-prop';

            public function run(): string
            {
                self::$calls++;
                return 'method-called';
            }

            public function __toString(): string
            {
                self::$calls++;
                return 'to-string-called';
            }

            public function __get(string $name): string
            {
                self::$calls++;
                return 'magic-get-called';
            }
        };

        $template = '{{ obj.run() }}|{{ obj.missing }}|{{ obj.visible }}|{{ obj.__toString() }}';
        $outputs = [
            $this->theme($template, ['obj' => $object]),
            $this->minimal($template, ['obj' => $object]),
        ];

        $this->assertSame(0, $object::$calls);
        foreach ($outputs as $output) {
            $this->assertStringNotContainsString('called', $output);
            // public data is still readable (as an array)
            $this->assertStringContainsString('public-prop', $output);
        }
    }

    public function test_icon_rejects_path_traversal(): void
    {
        $this->expectException(Error::class);
        $this->expectExceptionMessage('Invalid icon name');
        $this->theme("{{ icon('bootstrap', '../../../../../../etc/passwd') }}");
    }

    public function test_allowed_theme_features_still_render(): void
    {
        $output = $this->theme(
            "{% set items = ['b', 'a'] %}{% for i in 1..2 %}{{ i }}{% endfor %}|"
                . "{{ items|sort|join(',')|upper }}|{{ 'Hello World'|slug }}|{{ x|default('d') }}|"
                . "{% if items is not empty %}ne{% endif %}|{{ '<b>'|e }}|{{ code|template }}|{{ cc|custom_code }}",
            ['code' => '{{ 2 * 3 }}', 'cc' => '<i>{{ _blog.subdomain }}</i>']
        );

        $this->assertSame('12|A,B|Hello-World|d|ne|&lt;b&gt;|6|<i>none</i>', $output);
    }

    public function test_allowed_minimal_features_still_render(): void
    {
        $output = $this->minimal(
            "{% for t in tags %}{{ t }},{% endfor %}|{% if _post is defined %}p{% else %}np{% endif %}|"
                . "{{ x|default('d') }}|{{ html }}|{{ html|raw }}|{{ 0|date('Y') }}|{{ 'a b'|url_encode }}|"
                . "{{ {a: 1}|json_encode|raw }}|{{ _blog.base_url }}/sitemap.xml",
            ['tags' => ['x', 'y'], 'html' => '<b>']
        );

        $this->assertSame(
            'x,y,|np|d|&lt;b&gt;|<b>|1970|a%20b|{"a":1}|https://example.com/sitemap.xml',
            $output
        );
    }
}
