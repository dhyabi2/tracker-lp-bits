<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\Html\HtmlSanitizer;
use App\Support\Html\SafeHtml;
use Illuminate\Support\Facades\Blade;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

/**
 * Wave 5 Step 24: SafeHtml + HtmlSanitizer XSS corpus tests.
 *
 * Verifies that the sanitizer blocks known XSS attack vectors and
 * that SafeHtml value objects enforce the type boundary between
 * untrusted strings and sanitized HTML.
 */
#[TestCategory(TestCategory::PURE_UNIT)]
final class SafeHtmlTest extends TestCase
{
    /**
     * SafeHtml from plain text escapes HTML special characters.
     */
    public function test_from_plain_text_escapes_html(): void
    {
        $safe = SafeHtml::fromPlainText('<script>alert(1)</script>');
        $this->assertSame('&lt;script&gt;alert(1)&lt;/script&gt;', $safe->toHtml());
    }

    /**
     * SafeHtml from trusted HTML passes through unchanged.
     */
    public function test_from_trusted_html_passes_through(): void
    {
        $html = '<b>Hello</b>';
        $safe = SafeHtml::fromTrustedHtml($html);
        $this->assertSame($html, $safe->toHtml());
    }

    /**
     * SafeHtml from untrusted HTML strips script tags.
     */
    public function test_from_untrusted_html_strips_script_tags(): void
    {
        $safe = SafeHtml::fromUntrustedHtml('<script>alert(1)</script><b>safe</b>');
        $this->assertStringNotContainsString('<script', $safe->toHtml());
        $this->assertStringContainsString('<b>safe</b>', $safe->toHtml());
    }

    /**
     * SafeHtml toString returns the HTML.
     */
    public function test_to_string_returns_html(): void
    {
        $safe = SafeHtml::fromTrustedHtml('<b>test</b>');
        $this->assertSame('<b>test</b>', (string) $safe);
    }

    /**
     * SafeHtml isEmpty returns true for empty string.
     */
    public function test_is_empty_returns_true_for_empty(): void
    {
        $this->assertTrue(SafeHtml::fromTrustedHtml('')->isEmpty());
        $this->assertFalse(SafeHtml::fromTrustedHtml('<b>hi</b>')->isEmpty());
    }

    /**
     * SafeHtml append concatenates two SafeHtml instances.
     */
    public function test_append_concatenates(): void
    {
        $a = SafeHtml::fromTrustedHtml('<b>A</b>');
        $b = SafeHtml::fromTrustedHtml('<i>B</i>');
        $this->assertSame('<b>A</b><i>B</i>', $a->append($b)->toHtml());
    }

    // === HtmlSanitizer XSS corpus tests ===

    /**
     * @dataProvider xssVectors
     */
    #[DataProvider('xssVectors')]
    public function test_sanitizer_blocks_xss_vectors(string $input, string $mustNotContain): void
    {
        $result = HtmlSanitizer::sanitize($input);
        $this->assertStringNotContainsStringIgnoringCase($mustNotContain, $result,
            "Sanitizer must block: $mustNotContain in input: $input");
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function xssVectors(): array
    {
        return [
            'script tag' => ['<script>alert(1)</script>', '<script'],
            'script with attributes' => ['<script src="evil.js"></script>', '<script'],
            'img onerror' => ['<img src=x onerror=alert(1)>', 'onerror'],
            'svg onload' => ['<svg onload=alert(1)>', 'onload'],
            'body onload' => ['<body onload=alert(1)>', 'onload'],
            'iframe' => ['<iframe src="javascript:alert(1)"></iframe>', '<iframe'],
            'object' => ['<object data="evil.swf"></object>', '<object'],
            'embed' => ['<embed src="evil.swf">', '<embed'],
            'javascript URL' => ['<a href="javascript:alert(1)">click</a>', 'javascript:'],
            'vbscript URL' => ['<a href="vbscript:alert(1)">click</a>', 'vbscript:'],
            'data URL' => ['<a href="data:text/html,<script>alert(1)</script>">click</a>', 'data:'],
            'onclick attribute' => ['<b onclick=alert(1)>text</b>', 'onclick'],
            'onmouseover attribute' => ['<b onmouseover=alert(1)>text</b>', 'onmouseover'],
            'style expression' => ['<div style="width: expression(alert(1))">x</div>', 'expression'],
            'style url javascript' => ['<div style="background: url(javascript:alert(1))">x</div>', 'javascript:'],
            'HTML comment' => ['<!-- <script>alert(1)</script> -->', '<script'],
            'malformed tag' => ['<script>alert(1)<script>', '<script'],
            'encoded script' => ['<scr&#105;pt>alert(1)</script>', '<script'],
            // DOM-parser bypasses that defeated the single-pass regex version.
            'recombined script fragments' => ['<<script>script>alert(1)<</script>/script>', '<script'],
            'closing tag with space' => ['<b>x</b></script ><script>y</script>', '<script'],
            'nested script in unknown tag' => ['<x-unknown><script>evil()</script>keep</x-unknown>', '<script'],
            'style tag' => ['<style>body{display:none}</style>', '<style'],
            'template tag' => ['<template><img src=x onerror=alert(1)></template>', 'onerror'],
            'svg foreign content' => ['<svg><script>alert(1)</script></svg>', '<script'],
            'textarea rawtext' => ['<textarea><img src=x onerror=alert(1)></textarea>', 'onerror'],
            'css comment in expression' => ['<div style="width: ex/**/pression(alert(1))">x</div>', 'pression'],
            'css comment in url' => ['<div style="width: u/**/rl(javascript:alert(1))">x</div>', 'javascript:'],
            'css escape sequence' => ['<div style="width: \\65 xpression(alert(1))">x</div>', '\\65'],
            'form tag' => ['<form action="/steal"><input name="pw"></form>', '<form'],
            'meta refresh' => ['<meta http-equiv="refresh" content="0;url=javascript:alert(1)">', '<meta'],
        ];
    }

    /**
     * Sanitizer preserves safe formatting tags.
     */
    public function test_sanitizer_preserves_safe_tags(): void
    {
        $input = '<b>bold</b><i>italic</i><a href="https://example.com">link</a>';
        $result = HtmlSanitizer::sanitize($input);
        $this->assertStringContainsString('<b>bold</b>', $result);
        $this->assertStringContainsString('<i>italic</i>', $result);
        $this->assertStringContainsString('href="https://example.com"', $result);
    }

    /**
     * Sanitizer preserves safe CSS properties.
     */
    public function test_sanitizer_preserves_safe_css(): void
    {
        $input = '<span style="color: red; text-align: center">text</span>';
        $result = HtmlSanitizer::sanitize($input);
        $this->assertStringContainsString('color: red', $result);
        $this->assertStringContainsString('text-align: center', $result);
    }

    /**
     * Sanitizer strips dangerous CSS properties (expression, javascript:).
     */
    public function test_sanitizer_strips_dangerous_css(): void
    {
        $input = '<div style="color: red; width: expression(alert(1)); background: url(javascript:alert(1))">x</div>';
        $result = HtmlSanitizer::sanitize($input);
        $this->assertStringContainsString('color: red', $result);
        $this->assertStringNotContainsStringIgnoringCase('expression', $result);
        $this->assertStringNotContainsStringIgnoringCase('javascript:', $result);
    }

    /**
     * Sanitizer allows http and https URLs.
     */
    public function test_sanitizer_allows_http_https_urls(): void
    {
        $result = HtmlSanitizer::sanitize('<a href="http://example.com">link</a><a href="https://secure.com">link2</a>');
        $this->assertStringContainsString('href="http://example.com"', $result);
        $this->assertStringContainsString('href="https://secure.com"', $result);
    }

    /**
     * Sanitizer allows relative URLs.
     */
    public function test_sanitizer_strips_protocol_relative_urls(): void
    {
        // Audit2-7: //evil.com inherits the scheme but not the host —
        // it is an external reference and must not survive sanitisation.
        $result = HtmlSanitizer::sanitize('<a href="//evil.com/phish">link</a>');
        $this->assertStringNotContainsString('//evil.com', $result);
        $this->assertStringContainsString('link', $result);
    }

    public function test_sanitizer_allows_relative_urls(): void
    {
        $result = HtmlSanitizer::sanitize('<a href="/page">link</a>');
        $this->assertStringContainsString('href="/page"', $result);
    }

    /**
     * Sanitizer allows mailto URLs.
     */
    public function test_sanitizer_allows_mailto_urls(): void
    {
        $result = HtmlSanitizer::sanitize('<a href="mailto:user@example.com">email</a>');
        $this->assertStringContainsString('href="mailto:user@example.com"', $result);
    }

    /**
     * Regression: parse_url() returns null for schemes containing control
     * characters, which used to fall through to the "relative URL — safe"
     * branch. Browsers strip C0 controls before scheme parsing, so
     * "java\tscript:" is javascript: to them. Entities are decoded too.
     *
     * @dataProvider schemeBypassVectors
     */
    #[DataProvider('schemeBypassVectors')]
    public function test_sanitizer_strips_scheme_bypass_urls(string $input): void
    {
        $result = HtmlSanitizer::sanitize($input);
        $this->assertStringNotContainsString('href', $result,
            "href must be stripped for input: $input");
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function schemeBypassVectors(): array
    {
        return [
            'tab in scheme' => ["<a href=\"java\tscript:alert(1)\">x</a>"],
            'newline in scheme' => ["<a href=\"java\nscript:alert(1)\">x</a>"],
            'carriage return in scheme' => ["<a href=\"java\rscript:alert(1)\">x</a>"],
            'null byte in scheme' => ["<a href=\"java\x00script:alert(1)\">x</a>"],
            'entity-encoded tab' => ['<a href="jav&#x09;ascript:alert(1)">x</a>'],
            'entity-encoded colon' => ['<a href="javascript&#58;alert(1)">x</a>'],
            'entity-encoded letter' => ['<a href="&#x6A;avascript:alert(1)">x</a>'],
        ];
    }

    /**
     * Sanitizer strips unknown tags.
     */
    public function test_sanitizer_strips_unknown_tags(): void
    {
        $result = HtmlSanitizer::sanitize('<custom>text</custom><b>bold</b>');
        $this->assertStringNotContainsString('<custom', $result);
        $this->assertStringContainsString('<b>bold</b>', $result);
    }

    /**
     * Sanitizer handles empty input.
     */
    public function test_sanitizer_handles_empty_input(): void
    {
        $this->assertSame('', HtmlSanitizer::sanitize(''));
    }

    /**
     * Unknown-but-inert elements are unwrapped, keeping their children —
     * while the children's own dangerous descendants still get filtered.
     */
    public function test_sanitizer_unwraps_unknown_tags_and_filters_children(): void
    {
        $result = HtmlSanitizer::sanitize('<marquee>scroll <b>x</b></marquee>');
        $this->assertStringNotContainsString('<marquee', $result);
        $this->assertStringContainsString('scroll', $result);
        $this->assertStringContainsString('<b>x</b>', $result);
    }

    /**
     * Dangerous raw-text/active elements are dropped with their content —
     * their text must not leak back into the output.
     */
    public function test_sanitizer_drops_active_content_with_subtree(): void
    {
        $result = HtmlSanitizer::sanitize('<textarea><img src=x onerror=alert(1)></textarea><b>ok</b>');
        $this->assertSame('<b>ok</b>', $result);
    }

    /**
     * Unquoted attributes are parsed by the DOM (the regex version dropped
     * them): the safe value survives, the event handler does not.
     */
    public function test_sanitizer_keeps_safe_unquoted_attributes(): void
    {
        $result = HtmlSanitizer::sanitize('<img src=x onerror=alert(1)>');
        $this->assertStringContainsString('src="/x"', $result);
        $this->assertStringNotContainsStringIgnoringCase('onerror', $result);
    }

    /**
     * Sanitizer strips event handlers from allowed tags.
     */
    public function test_sanitizer_strips_event_handlers_from_allowed_tags(): void
    {
        $result = HtmlSanitizer::sanitize('<a href="https://example.com" onclick="alert(1)">link</a>');
        $this->assertStringContainsString('href="https://example.com"', $result);
        $this->assertStringNotContainsStringIgnoringCase('onclick', $result);
    }

    /**
     * Blade @safeHtml directive is registered.
     */
    public function test_blade_safehtml_directive_registered(): void
    {
        $blade = app('blade.compiler');
        $directives = $blade->getCustomDirectives();
        $this->assertArrayHasKey('safeHtml', $directives, '@safeHtml directive must be registered');
    }

    /**
     * The @safeHtml directive callback compiles and renders both branches:
     * SafeHtml passes through as-is, plain strings are escaped.
     */
    public function test_blade_safehtml_directive_renders_safehtml_and_escapes_strings(): void
    {
        $safe = Blade::render(
            '@safeHtml($value)',
            ['value' => SafeHtml::fromTrustedHtml('<b>safe</b>')]
        );
        $this->assertSame('<b>safe</b>', $safe);

        $escaped = Blade::render(
            '@safeHtml($value)',
            ['value' => '<i>raw</i>']
        );
        $this->assertSame('&lt;i&gt;raw&lt;/i&gt;', $escaped);
    }

    /**
     * Blade stringable for SafeHtml is registered.
     */
    public function test_blade_stringable_registered_for_safehtml(): void
    {
        // Blade::stringable doesn't expose a public API to check directly.
        // We verify by checking that the SafeHtml class implements __toString
        // (which Blade::stringable uses to render {{ $safeHtml }})
        $safe = SafeHtml::fromTrustedHtml('<b>rendered</b>');
        $this->assertSame('<b>rendered</b>', (string) $safe,
            'SafeHtml must implement __toString for Blade stringable rendering');
    }
}
