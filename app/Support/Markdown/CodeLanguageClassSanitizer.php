<?php

namespace App\Support\Markdown;

use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
use Symfony\Component\HtmlSanitizer\Visitor\AttributeSanitizer\AttributeSanitizerInterface;

/**
 * Keeps the language of a fenced code block and nothing else.
 *
 * CommonMark writes a fence's info string as `class="language-…"` on its `<code>`, and
 * the stage reads that to know which blocks are diagrams (#49). Markdown may also carry
 * raw HTML, so the attribute cannot be let through whole: a `class` is a handle on every
 * utility the app's stylesheet ships, enough to lay a block over the page chrome. Only
 * the `language-*` tokens survive.
 */
class CodeLanguageClassSanitizer implements AttributeSanitizerInterface
{
    /**
     * @return list<string>
     */
    public function getSupportedElements(): array
    {
        return ['code'];
    }

    /**
     * @return list<string>
     */
    public function getSupportedAttributes(): array
    {
        return ['class'];
    }

    public function sanitizeAttribute(string $element, string $attribute, string $value, HtmlSanitizerConfig $config): ?string
    {
        $languages = array_filter(
            preg_split('/\s+/', trim($value)) ?: [],
            fn (string $token): bool => preg_match('/^language-[A-Za-z0-9_+-]+$/', $token) === 1,
        );

        return $languages === [] ? null : implode(' ', $languages);
    }
}
