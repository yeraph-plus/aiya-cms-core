<?php

declare(strict_types=1);

namespace Aiya\Core\Tests\Unit;

use Aiya\Core\Domain\Poll\PollRenderScope;
use Aiya\Core\Domain\Poll\PollService;
use Aiya\Core\Domain\Shortcodes\BuiltinShortcodes;
use Aiya\Core\Domain\Shortcodes\ShortcodeType;
use PHPUnit\Framework\TestCase;

/**
 * The core part vocabulary: dialog-side build() (stored shortcode markup)
 * and render-side markup (plain native HTML for the format parts,
 * purpose-named marker tags for alert).
 */
final class BuiltinShortcodesTest extends TestCase
{
    /** @var array<string, ShortcodeType> */
    private array $parts;

    protected function setUp(): void
    {
        $this->parts = (new BuiltinShortcodes())->registerParts([]);
    }

    public function testRegistersTheCoreVocabulary(): void
    {
        self::assertSame(
            ['list', 'col_list', 'collapse', 'alert', 'button', 'clip_board', 'internal', 'poll', 'ref'],
            array_keys($this->parts)
        );
        self::assertTrue((new BuiltinShortcodes())->registerParts(['x' => 'keep-me'])['x'] === 'keep-me', 'foreign entries pass through untouched');
    }

    /**
     * The ref part reads users/posts/terms/comments/threads, so its
     * renderer is injected from outside the parts domain. Uninjected it
     * stays a declaration — the part contract's editor-only state — rather
     * than registering a shortcode that would silently render nothing.
     */
    public function testTheRefIsDeclarationOnlyWithoutAnInjectedRenderer(): void
    {
        self::assertNull($this->parts[BuiltinShortcodes::REF_TAG]->render);

        $injected = (new BuiltinShortcodes(static fn (array $attrs): string => 'REF' . ($attrs['post'] ?? '')))->registerParts([]);
        $render = $injected[BuiltinShortcodes::REF_TAG]->render;
        self::assertNotNull($render);
        self::assertSame('REF7', $render(['post' => '7'], ''));
    }

    public function testListBuildsMarkupAndRendersPlainListHtml(): void
    {
        $list = $this->parts['list'];
        self::assertSame('[list order="true"]a
b[/list]', $list->build(['content' => "a\nb", 'order' => true]));

        $rendered = ($list->render)(['order' => 'true'], "<p>a\nb</p>\n");
        self::assertSame("<ol>\n<li>a</li>\n<li>b</li>\n</ol>\n", $rendered);
        self::assertSame("<ul>\n<li>a</li>\n</ul>\n", ($list->render)(['order' => 'false'], 'a'));
    }

    public function testColListAlternatesTermsAndDescriptions(): void
    {
        $colList = $this->parts['col_list'];

        $rendered = ($colList->render)(['dt_width' => '2'], "term one\ndescription one\nterm two");
        self::assertSame(
            "<dl data-ratio=\"2\">\n<dt>term one</dt>\n<dd>description one</dd>\n<dt>term two</dt>\n</dl>\n",
            $rendered
        );
        // Anything off the whitelist folds back to the default ratio.
        self::assertStringContainsString('<dl data-ratio="1">', ($colList->render)(['dt_width' => 'evil'], 'x'));
    }

    public function testCollapseRendersNativeDetails(): void
    {
        $collapse = $this->parts['collapse'];

        $rendered = ($collapse->render)(['title' => 'Weird "&" <title>'], 'the body');
        self::assertSame("<details>\n<summary>Weird &quot;&amp;&quot; &lt;title&gt;</summary>\nthe body\n</details>\n", $rendered);
    }

    public function testAlertValidatesTheLevel(): void
    {
        $alert = $this->parts['alert'];

        self::assertStringContainsString('<alert level="warning" title="Heads up">', ($alert->render)(['type' => 'warning', 'name' => 'Heads up'], 'body'));
        self::assertStringContainsString('<alert level="default" title="">', ($alert->render)(['type' => 'evil'], 'body'));
    }

    /**
     * wpautop runs ahead of the shortcode pass, so a block part that spans
     * paragraphs arrives as `</p><p>…</p><p>`: shortcode_unautop took apart
     * the paragraph holding the opening tag and the one holding the closing
     * tag, and left one half of each at the edges. Emitted verbatim they
     * close a paragraph nobody opened and open an empty one — a blank band
     * inside every warning card. The halves go, the real body stays.
     */
    public function testBlockPartsDropTheUnwrappedParagraphHalves(): void
    {
        $alert = $this->parts['alert'];
        $collapse = $this->parts['collapse'];

        self::assertSame(
            "<alert level=\"warning\" title=\"Care\"><p>first</p>\n<ul>\n<li>a</li>\n</ul></alert>\n",
            ($alert->render)(['type' => 'warning', 'name' => 'Care'], "</p>\n<p>first</p>\n<ul>\n<li>a</li>\n</ul>\n<p>")
        );
        self::assertSame(
            "<details>\n<summary>More</summary>\n<p>first</p>\n</details>\n",
            ($collapse->render)(['title' => 'More'], "</p>\n<p>first</p>\n<p>")
        );
    }

    /**
     * The same unwrapping eats the halves instead of leaving them, because
     * WP stores no `<p>`: `wpautop` builds the paragraphs and
     * `shortcode_unautop` takes the opening tag of the first one and the
     * closing tag of the last one away with the shortcode's own wrapper.
     * Plain-text content is the normal shape, so a renderer that only trims
     * leftovers would emit a card starting mid-paragraph — the browser then
     * nests the whole card inside the paragraph before it.
     */
    public function testBlockPartsRestoreTheParagraphHalvesPlainTextLost(): void
    {
        $alert = $this->parts['alert'];
        $collapse = $this->parts['collapse'];

        self::assertSame(
            "<alert level=\"warning\" title=\"Care\"><p>first</p>\n<p>second</p>\n<ul>\n<li>a</li>\n</ul></alert>\n",
            ($alert->render)(['type' => 'warning', 'name' => 'Care'], "first</p>\n<p>second</p>\n<ul>\n<li>a</li>\n</ul>")
        );
        self::assertSame(
            "<details>\n<summary>More</summary>\n<p>first</p>\n<p>second</p>\n</details>\n",
            ($collapse->render)(['title' => 'More'], "first</p>\n<p>second")
        );
        // A block that opens on a list is not a paragraph: no wrapper added.
        self::assertSame(
            "<details>\n<summary>More</summary>\n<ul>\n<li>a</li>\n</ul>\n</details>\n",
            ($collapse->render)(['title' => 'More'], "<ul>\n<li>a</li>\n</ul>")
        );
    }

    public function testButtonShapesTheLink(): void
    {
        $button = $this->parts['button'];

        self::assertSame('', ($button->render)(['href' => ''], 'no href'));
        self::assertSame(
            "<a href=\"https://aiya.test\" class=\"part-button part-button-primary\">Label</a>\n",
            ($button->render)(['href' => 'https://aiya.test', 'target' => '_self', 'variant' => 'primary'], 'Label')
        );
        self::assertSame(
            "<a href=\"https://aiya.test\" target=\"_blank\" rel=\"noopener\" class=\"part-button part-button-outline\">https://aiya.test</a>\n",
            ($button->render)(['href' => 'https://aiya.test', 'target' => '_blank', 'variant' => 'outline'], '')
        );
    }

    public function testClipBoardStripsToPlainText(): void
    {
        $clip = $this->parts['clip_board'];

        self::assertSame(
            "<span data-clipboard-slot>magnet:?xt=urn:btih:xyz</span>\n",
            ($clip->render)([], "  <em>magnet:?xt=urn:btih:xyz</em>\n")
        );
        self::assertSame('', ($clip->render)([], '  <p></p> '), 'a textless body renders nothing');
    }

    /**
     * The internal part is the one whose rendered output is empty by
     * design, and it must OWN a renderer rather than fall back to the
     * part contract's declaration-only state: do_shortcode leaves an
     * unregistered tag and its text verbatim, which would publish the
     * note as body copy.
     */
    public function testInternalConsumesItsBlockAndEmitsNothing(): void
    {
        $internal = $this->parts[BuiltinShortcodes::INTERNAL_TAG];

        self::assertNotNull($internal->render, 'without a renderer the note is printed as text');
        self::assertTrue($internal->hasContent(), 'the block is the payload; an attribute-only template would drop it or self-close');
        self::assertSame('', ($internal->render)([], "来源：https://example.com\n原文摘抄"), 'the whole block goes, text and links alike');
        self::assertSame('', ($internal->render)(['unexpected' => 'value'], 'note'), 'it takes no attributes and never lets one through');
        self::assertSame(
            '[internal]来源：https://example.com[/internal]',
            $internal->build(['content' => '来源：https://example.com']),
            'the stored markup carries no attributes'
        );
    }

    // ------------------------------------------------------------------ poll

    /** Builds the poll part over the real store and a fresh fake wpdb. */
    private function pollRender(): \Closure
    {
        global $wpdb;
        $wpdb = new \wpdb();

        $render = (new BuiltinShortcodes(null, new PollService(static fn (string $gmt): string => $gmt)))->registerParts([])['poll']->render;
        self::assertNotNull($render, 'an injected store means a rendered part, not a declaration');

        return $render;
    }

    public function testThePollPartAnchorsARealScopeAndEmitsTheMarker(): void
    {
        $render = $this->pollRender();

        $marker = PollRenderScope::run('post', 5, fn (): string => $render(['question' => 'Q'], "Alpha\nBeta"));

        self::assertSame("<aiya-poll data-poll-id=\"1\"></aiya-poll>\n", $marker);
        global $wpdb;
        self::assertCount(1, $wpdb->aiya_test_rows['wp_aiya_polls'], 'the lazy instance exists for the owning post');
        self::assertCount(2, $wpdb->aiya_test_rows['wp_aiya_poll_options']);
        self::assertSame('post', $wpdb->aiya_test_rows['wp_aiya_polls'][0]['owner_type']);
    }

    public function testThePollPartRendersNothingForADegenerateOwnerScope(): void
    {
        $render = $this->pollRender();

        // The reply-path shape (0.139.1): a scope whose owner id is 0 is
        // no owner — the part renders nothing and lazily creates nothing.
        $rendered = PollRenderScope::run('thread', 0, fn (): string => $render(['question' => 'Q'], "Alpha\nBeta"));

        self::assertSame('', $rendered);
        global $wpdb;
        self::assertSame([], $wpdb->aiya_test_rows['wp_aiya_polls'] ?? [], 'no ownerless instance rides out of a reply render');
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['wpdb']);
    }
}
