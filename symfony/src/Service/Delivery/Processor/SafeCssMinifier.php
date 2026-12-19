<?php

namespace App\Service\Delivery\Processor;

use MatthiasMullie\Minify;

/**
 * CSS minifier that never touches the filesystem.
 *
 * The upstream minifier resolves local files in several places:
 *  - add() treats the input as a path if it points to a readable file
 *  - combineImports() inlines `@import url(...)` / `@import "..."` targets
 *  - importFiles() base64-embeds `url(...)` targets
 * Theme CSS is user-controlled, so any of these is an arbitrary file read.
 * All of them go through canImportFile(), so we disable it here.
 */
class SafeCssMinifier extends Minify\CSS
{
    protected function canImportFile($path)
    {
        return false;
    }

    protected function canImportBySize($path)
    {
        return false;
    }
}
