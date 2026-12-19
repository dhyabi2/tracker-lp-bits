<?php

namespace Tests\Unit\Support;

use App\Support\BBCode;
use Tests\Attributes\TestCategory;
use Tests\TestCase;

#[TestCategory(TestCategory::PURE_UNIT)]
class BBCodeTest extends TestCase
{
    // ---------- url ----------

    public function test_url_with_empty_text_falls_back_to_url(): void
    {
        // Pinned legacy contract: when no text is supplied, the
        // anchor text equals the URL. Single source of truth for
        // the `[url]https://…[/url]` BBCode shape.
        // URLs are now HTML-escaped for attribute context.
        $this->assertSame(
            '<a href="https://example.com">https://example.com</a>',
            BBCode::url('https://example.com'),
        );
    }

    public function test_url_target_blank_only_when_new_window_true(): void
    {
        // Legacy `formatUrl()` uses `$newWindow == true` (loose) to
        // gate the `target="_blank"`. We pin the explicit-bool
        // contract; the legacy proxy is responsible for the loose
        // coercion at the call site.
        // target="_blank" now includes rel="noopener noreferrer" for tabnabbing protection.
        $this->assertStringNotContainsString('target="_blank"', BBCode::url('u', false));
        $this->assertStringContainsString('target="_blank"', BBCode::url('u', true));
        $this->assertStringContainsString('rel="noopener noreferrer"', BBCode::url('u', true));
    }

    public function test_url_class_attribute_is_emitted_when_non_empty(): void
    {
        $this->assertStringContainsString('class="faqlink"', BBCode::url('u', true, 't', 'faqlink'));
        $this->assertStringNotContainsString('class=', BBCode::url('u', true, 't', ''));
    }

    public function test_url_text_zero_string_is_treated_as_empty(): void
    {
        // Pinned legacy quirk: `if (!$text)` is loose, so the
        // string `'0'` is treated as no-text and falls back to the
        // URL. Anyone trying to render a literal "0" as link text
        // gets the URL instead — preserved verbatim because the
        // BBCode parser regex `(.+?)` rarely captures bare "0".
        $this->assertSame(
            '<a href="https://example.com">https://example.com</a>',
            BBCode::url('https://example.com', false, '0'),
        );
    }

    public function test_url_attribute_order_is_class_then_href_then_target(): void
    {
        // Pin the exact attribute order to keep diffs visible if
        // anyone ever rewrites this helper. The legacy contract is:
        //   <a CLASS href=URL TARGET>TEXT</a>
        // target="_blank" now includes rel="noopener noreferrer".
        // Scheme-less hrefs are anchored to the site root (u → /u).
        $this->assertSame(
            '<a class="cls" href="/u" target="_blank" rel="noopener noreferrer">t</a>',
            BBCode::url('u', true, 't', 'cls'),
        );
    }

    // ---------- code ----------

    public function test_code_wraps_text_in_codetop_codemain(): void
    {
        // Pinned legacy contract: leading `<br />`, then a
        // `codetop` div with the label, then `codemain` with the
        // text inside `<pre><code>…</code></pre>`, then a trailing
        // `<br />`. The label is passed in from the proxy.
        $this->assertSame(
            '<br /><div class="codetop">Code</div><div class="codemain"><pre><code>echo "hi";</code></pre></div><br />',
            BBCode::code('echo "hi";', 'Code'),
        );
    }

    public function test_code_does_not_escape_text(): void
    {
        // The BBCode parser runs htmlspecialchars on the whole post
        // BEFORE this helper is reached, so the helper must NOT
        // re-escape. Pin that `<` survives untouched.
        $this->assertStringContainsString('<not-escaped>', BBCode::code('<not-escaped>', 'L'));
    }

    // ---------- img ----------

    public function test_img_empty_src_returns_empty_string(): void
    {
        $this->assertSame('', BBCode::img('', true, 800, 600));
        $this->assertSame('', BBCode::img('0', true, 800, 600));
    }

    public function test_img_without_resizer_emits_plain_img(): void
    {
        $html = BBCode::img('pic.png', false, 800, 600, 'myid');
        $this->assertStringContainsString('src="pic.png"', $html);
        $this->assertStringContainsString('id="myid"', $html);
        $this->assertStringContainsString('data-img-fallback="pic.png"', $html);
        $this->assertStringNotContainsString('onerror=', $html);
        $this->assertStringNotContainsString('onload=', $html);
        $this->assertStringNotContainsString('data-zoomable', $html);
        $this->assertStringNotContainsString('data-scale', $html);
    }

    public function test_img_with_resizer_emits_scale_and_zoomable(): void
    {
        // Pinned legacy contract: the resizer attaches the `Scale()`
        // JS hook via `data-scale` (bound by common.js in the load
        // capture phase — CSP blocks inline `onload`) AND tags the
        // element with `data-zoomable` for the lightbox script.
        $html = BBCode::img('pic.png', true, 800, 600);
        $this->assertStringContainsString('data-scale="800x600"', $html);
        $this->assertStringContainsString('data-zoomable', $html);
        $this->assertStringContainsString('data-img-fallback="pic.png"', $html);
        $this->assertStringNotContainsString('onload=', $html);
        $this->assertStringNotContainsString('onerror=', $html);
    }

    public function test_img_id_attribute_defaults_to_empty(): void
    {
        $this->assertStringContainsString('id=""', BBCode::img('pic.png', false, 1, 1));
    }

    // ---------- youtube ----------

    public function test_youtube_default_dimensions_are_560_by_315(): void
    {
        $html = BBCode::youtube('https://www.youtube.com/watch?v=ABCdef');
        $this->assertStringContainsString('data-yt-width="560"', $html);
        $this->assertStringContainsString('data-yt-height="315"', $html);
        $this->assertStringContainsString('data-yt-id="ABCdef"', $html);
        // click-to-load facade: no iframe is emitted until the user clicks
        $this->assertStringNotContainsString('<iframe', $html);
    }

    public function test_youtube_extracts_v_parameter_from_querystring(): void
    {
        $html = BBCode::youtube('https://www.youtube.com/watch?ab_channel=Foo&v=XYZ', 100, 200);
        $this->assertStringContainsString('data-yt-id="XYZ"', $html);
        $this->assertStringContainsString('data-yt-width="100"', $html);
        $this->assertStringContainsString('data-yt-height="200"', $html);
    }

    public function test_youtube_with_no_v_parameter_emits_empty_id_facade(): void
    {
        // Pinned legacy quirk: the helper does NOT validate the
        // URL; if there's no `v=` query param the facade carries an
        // empty video id (the click handler refuses to build a frame
        // from it). Preserved verbatim because the BBCode parser
        // rarely lets this through.
        $html = BBCode::youtube('https://example.com/foo');
        $this->assertStringContainsString('data-yt-id=""', $html);
    }

    public function test_youtube_empty_src_returns_empty_string(): void
    {
        $this->assertSame('', BBCode::youtube(''));
    }

    // ---------- spoiler ----------

    public function test_spoiler_uses_supplied_title_when_non_empty(): void
    {
        $this->assertSame(
            '<details><summary>My Title</summary>body</details>',
            BBCode::spoiler('body', 'My Title', 'Default'),
        );
    }

    public function test_spoiler_falls_back_to_default_title_when_empty(): void
    {
        // Pinned legacy contract: `if (!$title)` is loose, so the
        // default kicks in for '', '0', null. The legacy proxy
        // threads `$lang_functions['spoiler_default_title']`
        // through the `$defaultTitle` parameter.
        $this->assertSame(
            '<details><summary>Default</summary>body</details>',
            BBCode::spoiler('body', '', 'Default'),
        );
        $this->assertSame(
            '<details><summary>Default</summary>body</details>',
            BBCode::spoiler('body', '0', 'Default'),
        );
    }

    public function test_spoiler_default_collapsed_omits_open_attribute(): void
    {
        $html = BBCode::spoiler('body', 'Title', 'Default', true);
        $this->assertStringNotContainsString(' open', $html);
        $this->assertStringStartsWith('<details>', $html);
    }

    public function test_spoiler_non_collapsed_adds_open_attribute(): void
    {
        $html = BBCode::spoiler('body', 'Title', 'Default', false);
        $this->assertStringStartsWith('<details open>', $html);
    }

    // ---------- hidden ----------

    public function test_hidden_wraps_content_in_hidden_text_span(): void
    {
        // Delegates to Strings::hidden(); pin the visible output.
        $this->assertSame('<span class="hidden-text">secret</span>', rtrim((string) BBCode::hidden('secret')));
    }

    // ---------- textAlign ----------

    public function test_text_align_wraps_text_in_classed_div(): void
    {
        $this->assertSame(
            '<div class="text-center">hello</div>',
            BBCode::textAlign('hello', 'center'),
        );
    }

    public function test_text_align_emits_align_value_verbatim(): void
    {
        // Pinned legacy contract: the helper does NOT validate the
        // alignment value. The BBCode parser only ever calls it
        // with `left`, `center`, `right`, `justify` — but if a
        // future caller passes garbage, it lands directly in the
        // `class` attribute (inert: class values cannot carry
        // declarations, unlike the previous inline `style` output).
        $html = BBCode::textAlign('x', 'right; color: red');
        $this->assertStringContainsString('class="text-right; color: red"', $html);
    }

    // ---------- quotes ----------

    public function test_quotes_rewrites_simple_quote_block(): void
    {
        $this->assertSame(
            '<fieldset><legend> Quote </legend><br />hello</fieldset><br />',
            BBCode::quotes('[quote]hello[/quote]', 'Quote'),
        );
    }

    public function test_quotes_rewrites_quote_with_author(): void
    {
        $this->assertSame(
            '<fieldset><legend> Quote: alice </legend><br />hi</fieldset><br />',
            BBCode::quotes('[quote=alice]hi[/quote]', 'Quote'),
        );
    }

    public function test_quotes_returns_input_verbatim_on_tag_count_mismatch(): void
    {
        // Pinned legacy contract: unbalanced [quote]/[/quote] means we
        // hand back the raw input rather than emitting half-open HTML.
        $this->assertSame('[quote]oops', BBCode::quotes('[quote]oops', 'Quote'));
        $this->assertSame('oops[/quote]', BBCode::quotes('oops[/quote]', 'Quote'));
    }

    public function test_quotes_returns_input_verbatim_when_close_precedes_open(): void
    {
        // Even with matching counts, if any [/quote] sits before its
        // paired [quote] by index, legacy bails out and returns raw
        // input rather than emitting broken HTML.
        $input = '[/quote]something[quote]other[/quote]';
        $this->assertSame($input, BBCode::quotes($input, 'Quote'));
    }

    public function test_quotes_handles_nested_blocks_in_legacy_order(): void
    {
        // Pinned: as long as each opening tag's position is <= the
        // matching closing tag's position by index, the rewrite fires.
        $input = '[quote=a][quote=b]x[/quote][/quote]';
        $output = BBCode::quotes($input, 'Quote');
        $this->assertStringContainsString('<fieldset><legend> Quote: a </legend>', $output);
        $this->assertStringContainsString('<fieldset><legend> Quote: b </legend>', $output);
        $this->assertSame(
            2,
            substr_count($output, '</fieldset><br />'),
        );
    }

    public function test_quotes_is_case_insensitive(): void
    {
        $this->assertStringContainsString(
            '<fieldset><legend> Quote </legend>',
            BBCode::quotes('[QUOTE]x[/QUOTE]', 'Quote'),
        );
    }

    public function test_quotes_author_capture_rejects_markup_chars(): void
    {
        // The \\1 capture lands inside the rendered cite markup — authors
        // containing <, >, ", ', or brackets must not rewrite, so the tag
        // can never break out of <legend> into live markup.
        $output = BBCode::quotes('[quote=<script>alert(1)</script>]hi[/quote]', 'Quote');
        $this->assertStringNotContainsString('<fieldset><legend>', $output);

        $output = BBCode::quotes('[quote="><img src=x onerror=alert(1)>]hi[/quote]', 'Quote');
        $this->assertStringNotContainsString('<fieldset><legend>', $output);

        // A plain author still rewrites normally.
        $this->assertSame(
            '<fieldset><legend> Quote: alice </legend><br />hi</fieldset><br />',
            BBCode::quotes('[quote=alice]hi[/quote]', 'Quote'),
        );
    }

    public function test_quotes_passes_through_text_with_no_quote_tags(): void
    {
        $this->assertSame('plain text', BBCode::quotes('plain text', 'Quote'));
    }

    // ---------- security: XSS prevention ----------

    public function test_url_rejects_javascript_scheme(): void
    {
        // javascript: URLs must not produce a clickable link.
        $html = BBCode::url('javascript:alert(document.cookie)');
        $this->assertStringNotContainsString('href="javascript:', $html);
        $this->assertStringNotContainsString('<a ', $html);
    }

    public function test_url_rejects_data_scheme(): void
    {
        $html = BBCode::url('data:text/html,<script>alert(1)</script>');
        $this->assertStringNotContainsString('href="data:', $html);
        $this->assertStringNotContainsString('<a ', $html);
    }

    public function test_url_rejects_vbscript_scheme(): void
    {
        $html = BBCode::url('vbscript:msgbox(1)');
        $this->assertStringNotContainsString('href="vbscript:', $html);
        $this->assertStringNotContainsString('<a ', $html);
    }

    public function test_url_rejects_entity_encoded_javascript(): void
    {
        // Comment::format() runs htmlspecialchars() before parsing
        // BBCode, so the URL arrives entity-encoded. The decoder
        // must catch &#x6a;avascript: → javascript:.
        $html = BBCode::url('&#x6a;avascript:alert(1)');
        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertStringNotContainsString('<a ', $html);
    }

    public function test_url_allows_http_scheme(): void
    {
        $html = BBCode::url('http://example.com');
        $this->assertStringContainsString('href="http://example.com"', $html);
        $this->assertStringContainsString('<a ', $html);
    }

    public function test_url_allows_https_scheme(): void
    {
        $html = BBCode::url('https://example.com');
        $this->assertStringContainsString('href="https://example.com"', $html);
    }

    public function test_url_allows_mailto_scheme(): void
    {
        $html = BBCode::url('mailto:user@example.com');
        $this->assertStringContainsString('href="mailto:user@example.com"', $html);
    }

    public function test_url_allows_relative_url(): void
    {
        $html = BBCode::url('/torrents.php');
        $this->assertStringContainsString('href="/torrents.php"', $html);
    }

    public function test_url_escapes_quotes_in_url(): void
    {
        // Attribute breakout attempt: quote in URL must be escaped.
        $html = BBCode::url('https://example.com/" onmouseover="alert(1)');
        $this->assertStringNotContainsString('" onmouseover="alert(1)"', $html);
        $this->assertStringContainsString('&quot;', $html);
    }

    public function test_url_escapes_link_text(): void
    {
        $html = BBCode::url('https://example.com', false, '<script>alert(1)</script>');
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
    }

    public function test_url_includes_rel_noopener_for_target_blank(): void
    {
        $html = BBCode::url('https://example.com', true);
        $this->assertStringContainsString('rel="noopener noreferrer"', $html);
    }

    public function test_url_no_rel_when_not_target_blank(): void
    {
        $html = BBCode::url('https://example.com', false);
        $this->assertStringNotContainsString('rel="noopener noreferrer"', $html);
    }

    public function test_sanitize_url_allows_safe_schemes(): void
    {
        $this->assertSame('http://example.com', BBCode::sanitizeUrl('http://example.com'));
        $this->assertSame('https://example.com', BBCode::sanitizeUrl('https://example.com'));
        $this->assertSame('mailto:a@b.com', BBCode::sanitizeUrl('mailto:a@b.com'));
        $this->assertSame('ftp://example.com', BBCode::sanitizeUrl('ftp://example.com'));
    }

    public function test_sanitize_url_allows_relative_urls(): void
    {
        $this->assertSame('/path', BBCode::sanitizeUrl('/path'));
        $this->assertSame('page.php', BBCode::sanitizeUrl('page.php'));
        $this->assertSame('?foo=bar', BBCode::sanitizeUrl('?foo=bar'));
    }

    public function test_sanitize_url_rejects_dangerous_schemes(): void
    {
        $this->assertNull(BBCode::sanitizeUrl('javascript:alert(1)'));
        $this->assertNull(BBCode::sanitizeUrl('data:text/html,<script>'));
        $this->assertNull(BBCode::sanitizeUrl('vbscript:msgbox(1)'));
        $this->assertNull(BBCode::sanitizeUrl('file:///etc/passwd'));
        $this->assertNull(BBCode::sanitizeUrl('blob:https://example.com/uuid'));
    }

    public function test_sanitize_url_allows_empty_string(): void
    {
        $this->assertSame('', BBCode::sanitizeUrl(''));
    }

    public function test_sanitize_url_rejects_protocol_relative_urls(): void
    {
        // Audit2-7: protocol-relative URLs inherit the page scheme but
        // point at an external host — external links in disguise.
        $this->assertNull(BBCode::sanitizeUrl('//evil.com/phish'));
        $this->assertNull(BBCode::sanitizeUrl('/\\evil.com/phish'));
        $this->assertNull(BBCode::sanitizeUrl('\\\\evil.com/phish'));
        $this->assertNull(BBCode::sanitizeUrl('  //evil.com/phish  '));
    }

    public function test_img_escapes_src_in_attribute(): void
    {
        // src with quotes should be escaped in the HTML attribute.
        $html = BBCode::img('pic"onerror="alert(1)', false, 800, 600);
        $this->assertStringNotContainsString('"onerror="alert(1)"', $html);
        $this->assertStringContainsString('&quot;', $html);
    }

    // ---------- lists ----------

    public function test_lists_renders_list_and_ul_tags_as_unordered_list(): void
    {
        $expected = '<ul><li>one</li><li>two</li></ul>';
        $this->assertSame($expected, BBCode::lists('[list][*]one[*]two[/list]'));
        $this->assertSame($expected, BBCode::lists("[ul]\n[*] one\n[*] two\n[/ul]"));
    }

    public function test_lists_renders_ol_tag_as_ordered_list(): void
    {
        $this->assertSame(
            '<ol><li>first</li><li>second</li></ol>',
            BBCode::lists('[ol][*]first[*]second[/ol]'),
        );
    }

    public function test_lists_leaves_unmatched_blocks_and_outer_stars_untouched(): void
    {
        $this->assertSame('[list][*]one', BBCode::lists('[list][*]one'));
        $this->assertSame('[*] bullet', BBCode::lists('[*] bullet'));
        $this->assertSame('[list]x[/ol]', BBCode::lists('[list]x[/ol]'));
    }

    public function test_lists_empty_block_produces_no_markup(): void
    {
        $this->assertSame('', BBCode::lists('[list][*][*][/list]'));
    }
}
