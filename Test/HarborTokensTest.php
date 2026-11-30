<?php
require_once 'tests/units/Base.php';

use KanboardTests\units\Base;

class HarborTokensTest extends Base
{
    private const KIT_TOKENS = [
        'muted', 'card', 'foreground', 'muted-foreground', 'border', 'primary', 'ring',
        'primary-foreground', 'accent', 'highlight', 'input', 'success', 'warning',
        'destructive', 'radius-lg', 'shadow-md',
    ];

    public function testOwnCssHexOnlyAsTokenFallbacks(): void
    {
        $tokens = PLUGINS_DIR.'/Harbor/Assets/css/tokens.css';
        if (is_readable($tokens)) {
            $harbor = file_get_contents($tokens);
            foreach (self::KIT_TOKENS as $token) {
                $this->assertMatchesRegularExpression('~^\s*--'.$token.'\s*:~m', $harbor);
            }
        }

        $css = $this->css();
        $this->assertDoesNotMatchRegularExpression('~\bvar\(\s*--[\w-]+\s*\)~', $css);
        $kitVar = '~var\(\s*--(?:'.implode('|', self::KIT_TOKENS).')\s*,[^()]*(?:\([^()]*\)[^()]*)*\)~';
        $outsideKitVars = preg_replace($kitVar, 'var()', $css);
        $this->assertDoesNotMatchRegularExpression('~#[0-9a-f]{3,8}\b|\b(?:rgba?|hsla?|oklch)\(~i', $outsideKitVars);
    }

    public function testTemplatesHaveNoStaticStyle(): void
    {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__.'/../Template'));
        foreach ($files as $file) {
            if ($file->getExtension() === 'php') {
                $this->assertDoesNotMatchRegularExpression(
                    "~\sstyle\s*=\s*(?!\"--[\w-]+:\s*<\?=)[\"']~i",
                    file_get_contents($file->getPathname()),
                    $file->getPathname()
                );
            }
        }
    }

    public function testPrivatePaletteAliasesKitTokens(): void
    {
        $vendor = file_get_contents(__DIR__.'/../vendor-chatparts/assets/chatparts.css');
        preg_match('~:root\s*\{([^}]*)\}~', $vendor, $root);
        $defaults = $this->palette($root[1]);
        unset($defaults['--cp-code-bg'], $defaults['--cp-code-text'], $defaults['--cp-mono']);
        $this->assertCount(17, $defaults);

        $css = $this->css();
        $preset = 'html[class*="preset-"]';
        $allowedSelectors = [$preset, $preset.' .cp-dark'];
        $covered = [];
        preg_match_all('~([^{}]+)\{([^{}]*)\}~', $css, $rules, PREG_SET_ORDER);
        foreach ($rules as [, $selectors, $body]) {
            $aliases = $this->palette($body);
            if ($aliases === []) {
                continue;
            }
            foreach ($defaults as $property => $fallback) {
                $this->assertArrayHasKey($property, $aliases);
                $this->assertMatchesRegularExpression(
                    '~^var\(--(?:'.implode('|', self::KIT_TOKENS).'),\s*'.preg_quote($fallback, '~').'\)$~',
                    $aliases[$property],
                    $property
                );
            }
            $this->assertCount(count($defaults), $aliases);
            foreach (array_map('trim', explode(',', $selectors)) as $selector) {
                $this->assertContains($selector, $allowedSelectors);
                $covered[] = $selector;
            }
        }
        $this->assertEqualsCanonicalizing($allowedSelectors, $covered, 'Each selector must alias --cp-surface and the rest of the chat palette.');
    }

    private function css(): string
    {
        return preg_replace('~/\*.*?\*/~s', '', file_get_contents(__DIR__.'/../Assets/agentchat.css'));
    }

    private function palette(string $body): array
    {
        preg_match_all('~(--cp-[\w-]+)\s*:\s*([^;]+);~', $body, $declarations, PREG_SET_ORDER);
        $palette = [];
        foreach ($declarations as [, $property, $value]) {
            $palette[$property] = trim($value);
        }
        return $palette;
    }
}
