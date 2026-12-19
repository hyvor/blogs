<?php

namespace App\Service\Delivery\Twig;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Twig\Environment;
use Twig\Extra\Intl\IntlExtension;
use Twig\Extra\String\StringExtension;
use Twig\Loader\ArrayLoader;
use Twig\Sandbox\Sandbox;

/**
 * Renders THEME templates (written by theme developers and blog admins) in a Twig sandbox with the theme policy
 * (TwigSandboxPolicy::theme()). Custom code, robots.txt, blocks and the feed use MinimalTwigRenderer.
 */
class TwigRendererService
{
    public function __construct(
        private TwigExtensions $twigExtensions,
        #[Autowire('%kernel.environment%')]
        private string $env,
    ) {}

    /**
     * Renders a single theme template (theme policy). For anything that is not a theme file, use MinimalTwigRenderer.
     *
     * @param array<string, mixed> $vars
     * @throws \Twig\Error\Error
     */
    public function renderThemeString(string $template, array $vars): string
    {
        $sandbox = $this->createSandbox(new ArrayLoader(['index.twig' => $template]));
        return $sandbox->render('index.twig', self::normalizeVariables($vars));
    }

    /**
     * @param array<string, string> $files
     * @param array<string, mixed> $vars
     * @throws \Twig\Error\Error
     */
    public function renderFromFiles(array $files, array $vars, string $fileName): string
    {
        $sandbox = $this->createSandbox(new ArrayLoader($files));
        return $sandbox->render($fileName, self::normalizeVariables($vars));
    }

    /**
     * @internal Names of everything registered in the rendering environment, so tests can verify
     * that each one is deliberately allowed or denied by TwigSandboxPolicy.
     * @return array{tags: string[], filters: string[], functions: string[], tests: string[]}
     */
    public function describeEnvironment(): array
    {
        return self::describe($this->createEnvironment(new ArrayLoader([])));
    }

    /**
     * @internal
     * @return array{tags: string[], filters: string[], functions: string[], tests: string[]}
     */
    public static function describe(Environment $twig): array
    {
        return [
            'tags' => array_values(array_map(fn($p) => $p->getTag(), $twig->getTokenParsers())),
            'filters' => array_keys($twig->getFilters()),
            'functions' => array_keys($twig->getFunctions()),
            'tests' => array_keys($twig->getTests()),
        ];
    }

    /**
     * A new environment per render: Sandbox requires a dedicated, unused environment,
     * and the loader is per render anyway.
     */
    private function createSandbox(ArrayLoader $loader): Sandbox
    {
        return new Sandbox($this->createEnvironment($loader), TwigSandboxPolicy::theme());
    }

    /**
     * Never render with this environment directly: always go through createSandbox().
     */
    private function createEnvironment(ArrayLoader $loader): Environment
    {
        $twig = new Environment($loader, [
            'cache' => false,
            'debug' => $this->env === 'dev',
        ]);

        // hb-defined filters and functions
        $twig->addExtension($this->twigExtensions);

        // string filters (slug, plural, singular)
        $twig->addExtension(new StringExtension());

        // format_datetime https://twig.symfony.com/doc/3.x/filters/format_datetime.html
        $twig->addExtension(new IntlExtension());

        return $twig;
    }

    /**
     * Sandbox policies does not allow any methods or properties on objects.
     * We only send arrays and scalars to the templates.
     *
     * @param array<string, mixed> $vars
     * @return array<string, mixed>
     */
    public static function normalizeVariables(array $vars): array
    {
        /** @var array<string, mixed> $normalized */
        $normalized = json_decode(
            json_encode(
                $vars,
                JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE
            ),
            true,
            flags: JSON_THROW_ON_ERROR
        );
        return $normalized;
    }
}
