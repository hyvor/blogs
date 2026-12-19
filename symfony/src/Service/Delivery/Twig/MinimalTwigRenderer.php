<?php

namespace App\Service\Delivery\Twig;

use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Sandbox\Sandbox;

/**
 * Renders small user-provided templates with the MINIMAL sandbox policy:
 * custom code (blog/post/tag code_head & code_foot), robots.txt, block templates and the feed.
 * 
 * SECURITY: This doesn't register any extensions (only Twig core),
 * and the policy allows only a minimal set of core tags, filters, and functions.
 */
class MinimalTwigRenderer
{
    /**
     * @param array<string, mixed> $vars
     * @throws \Twig\Error\Error
     */
    public function render(string $template, array $vars = []): string
    {
        $sandbox = new Sandbox(
            $this->createEnvironment(new ArrayLoader(['index.twig' => $template])),
            TwigSandboxPolicy::minimal()
        );

        return $sandbox->render('index.twig', TwigRendererService::normalizeVariables($vars));
    }

    /**
     * @internal Names of everything registered in the environment, so tests can verify the policy covers it.
     * @return array{tags: string[], filters: string[], functions: string[], tests: string[]}
     */
    public function describeEnvironment(): array
    {
        return TwigRendererService::describe($this->createEnvironment(new ArrayLoader([])));
    }

    private function createEnvironment(ArrayLoader $loader): Environment
    {
        // Twig core only: no hyvor, string, intl, string-loader or debug extensions
        return new Environment($loader, ['cache' => false]);
    }
}
