<?php

namespace App\Service\Delivery\Twig;

use Symfony\Component\String\AbstractString;
use Twig\Sandbox\SecurityPolicy;

/**
 * Twig sandbox security policies. Every Twig render in delivery is sandboxed with one of them.
 * See https://twig.symfony.com/doc/3.x/sandbox.html
 *
 * - theme():   theme files (and our own _head/_foot partials compiled inside the theme render).
 *              Written by blog admins (THEMES_WRITE).
 * - minimal(): custom code (blog/post/tag code_head & code_foot, written by contributors+),
 *              robots.txt, block templates and the feed. Rendered by MinimalTwigRenderer, whose environment
 *              registers NO extensions, so hyvor filters/functions (data, lang, asset, template, ...) don't exist there.
 *
 * Both are strict ALLOW-lists. Before adding anything, make sure it:
 *  - does not accept a PHP callable (string callables = arbitrary PHP functions, e.g. map('system'))
 *  - does not reach PHP runtime/classes (constant, enum, attribute, source, invoke, ...)
 *  - is safe with ANY template-chosen arguments (our own filters/functions run with full privileges)
 *
 * Methods and properties: all variables are normalized to arrays/scalars, so templates never receive objects
 * from us. The only objects are return values of allowed filters/functions, see THEME_METHODS.
 */
final class TwigSandboxPolicy
{
    public const array THEME_TAGS = [
        'apply',
        'block',
        'do',
        'embed',
        'extends',
        'for',
        'from',
        'if',
        'import',
        'include',
        'macro',
        'set',
        'use',
        'with',
    ];

    public const array THEME_FILTERS = [
        // core
        'abs',
        'batch',
        'capitalize',
        'date',
        'date_modify',
        'default',
        'e',
        'escape',
        'first',
        'format',
        'join',
        'json_encode',
        'keys',
        'last',
        'length',
        'lower',
        'merge',
        'nl2br',
        'number_format',
        'raw',
        'replace',
        'reverse',
        'round',
        'slice',
        'split',
        'striptags',
        'title',
        'trim',
        'upper',
        'url_encode',

        // Higher-order filters. They take a callable, which is the classic sandbox escape (e.g. map('system')).
        // In the sandbox, Twig only accepts a \Closure (a Twig arrow function like `x => x.title`) and throws
        // "must be a Closure in sandbox mode" for anything else (CoreExtension::checkArrow()).
        // That check lives in each filter's implementation, so TwigSandboxTest covers every one of them.
        'sort',
        'map',
        'filter',
        'reduce',
        'find',
        'shuffle',
        // property reads on objects are checked against the policy in sandbox mode (and templates only get arrays)
        'column',
        // NOT: invoke (calls its input as a callable)

        // twig/string-extra
        'slug',
        'plural',
        'singular',
        // NOT: u (returns an object)

        // twig/intl-extra
        'country_name',
        'currency_name',
        'currency_symbol',
        'language_name',
        'locale_name',
        'timezone_name',
        'format_currency',
        'format_number',
        'format_datetime',
        'format_date',
        'format_time',

        // hyvor blogs (TwigExtensions)
        'asset_url',
        'asset',
        'lang',
        'lang_by_number',
        'template', // compiles in the same (theme) sandbox; used by themes for {{ _head | template }}
        'custom_code', // renders custom code in the MINIMAL sandbox (MinimalTwigRenderer)
        'pagination_page_url',
        'language_variant_url',
        'toc',
    ];

    public const array THEME_FUNCTIONS = [
        // core
        'block',
        'parent',
        'include', // the loader only contains the blog's own theme templates
        'cycle',
        'date',
        'max',
        'min',
        'random',
        'range', // required by the `..` operator
        'attribute',
        // NOT: constant, enum, enum_cases, source, include_only, template_from_string, dump

        // hyvor blogs (TwigExtensions)
        'data',
        'icon',
        'is_current_url',
        'rich_schema',
    ];

    /**
     * `slug` returns a Symfony string object: printing it calls __toString (returns the string, nothing else).
     * Do NOT add other methods (e.g. `u`-style chaining) or magic methods (__call, __get, __set).
     */
    public const array THEME_METHODS = [
        AbstractString::class => ['__toString'],
    ];

    /**
     * Only the always-allowed tests (defined, empty, null, even, odd, iterable, ...) are usable.
     * NOT: constant (reads PHP constants)
     */
    public const array THEME_TESTS = [];

    // ---------------------------------------------------------------------------------------------
    // MINIMAL: custom code, robots.txt, blocks, feed. Keep this list very small.
    // ---------------------------------------------------------------------------------------------

    public const array MINIMAL_TAGS = ['if', 'for'];

    public const array MINIMAL_FILTERS = [
        'escape', // applied to every printed expression by auto-escaping
        'e',
        'raw',
        'date',
        'default',
        'url_encode',
        'json_encode',
        'length',
        'join',
        'map',
    ];

    public const array MINIMAL_FUNCTIONS = [];

    public const array MINIMAL_TESTS = [];

    public static function theme(): SecurityPolicy
    {
        return self::strict(
            tags: self::THEME_TAGS,
            filters: self::THEME_FILTERS,
            functions: self::THEME_FUNCTIONS,
            tests: self::THEME_TESTS,
            methods: self::THEME_METHODS,
        );
    }

    public static function minimal(): SecurityPolicy
    {
        return self::strict(
            tags: self::MINIMAL_TAGS,
            filters: self::MINIMAL_FILTERS,
            functions: self::MINIMAL_FUNCTIONS,
            tests: self::MINIMAL_TESTS,
            methods: [],
        );
    }

    /**
     * @param string[] $tags
     * @param string[] $filters
     * @param string[] $functions
     * @param string[] $tests
     * @param array<class-string, string[]> $methods
     */
    private static function strict(array $tags, array $filters, array $functions, array $tests, array $methods): SecurityPolicy
    {
        $policy = new SecurityPolicy(
            allowedTags: $tags,
            allowedFilters: $filters,
            allowedMethods: $methods,
            allowedProperties: [],
            allowedFunctions: $functions,
            allowedTests: $tests,
        );
        $policy->setStrict(true);

        return $policy;
    }
}
