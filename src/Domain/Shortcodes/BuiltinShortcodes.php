<?php

declare(strict_types=1);

namespace Aiya\Core\Domain\Shortcodes;

use Aiya\Core\Contracts\Module;
use Aiya\Core\Domain\Poll\PollRenderScope;
use Aiya\Core\Domain\Poll\PollService;
use Closure;

/**
 * The core template-part vocabulary: list/col_list/collapse/alert/
 * clip_board/internal parts on the part contract, plus the button link and
 * the related-post card (`[post_id id="7"]`).
 *
 * Rendering is HTML-first: the auxiliary format parts emit plain native
 * markup the front end styles directly (`ul`/`ol`+`li`, `dl`+`dt`/`dd`
 * with a `data-ratio`, native `details`/`summary` for collapse), the
 * clipboard part keeps the `span[data-clipboard-slot]` marker, the
 * one component without an HTML-native shape emits a purpose-named marker
 * tag the front end binds (`<alert>`), and the button is a plain anchor
 * carrying its variant as a class. Tailwind classes do not carry over.
 * The internal part is the one whose output is nothing at all: it consumes
 * its block so a working note can live in the post without reaching a
 * reader.
 *
 * The card is the one part that must READ something (a post, through the
 * content domain's query + the Api-layer summary projection), so its
 * renderer arrives as an injected closure from the composition root: this
 * domain declares the shortcode, the closure does the reading, and the
 * parts domain keeps no dependency on the API layer. Without an injected
 * renderer the part stays a declaration (no shortcode registered), which is
 * the part contract's own "editor-only" state.
 *
 * There is no supporters-gated body part: contentHtml is a public,
 * shared-cached payload, so a gated body cannot ride inside it, and the
 * placeholder-only card that survives that constraint carries no value on
 * its own. A viewer-gated equivalent returns with the gated-content API
 * batch or not at all.
 *
 * The poll is the one interactive part, and it stays inside the same
 * cacheability contract by rendering a bare marker (`<aiya-poll>` with
 * the instance id): the tally and the viewer's ballot travel through the
 * poll endpoints, never the body HTML.
 */
final class BuiltinShortcodes implements Module
{
    private const ALERT_LEVELS = ['default', 'warning', 'info', 'success', 'error'];
    private const RATIOS = ['1', '2', '3'];

    /** The reference shortcode's contract (one kind per tag, see render). */
    public const REF_TAG = 'ref';

    /**
     * The editor-only block's tag: content wrapped in it is consumed at
     * render time, so the markup is the storage format for anything that
     * must survive in `post_content` without being published.
     *
     * Known limit, accepted: the block is removed at render time only. The
     * cover and card-thumbnail pipelines match `<img>` against stored
     * markup (`CoverService::resolveBackground()`,
     * `CardThumbnailService::sourceUrl()`), so an image put inside a note
     * still counts as the post's first content image. Keep images out of
     * notes; nothing strips them there.
     */
    public const INTERNAL_TAG = 'internal';

    /**
     * @param Closure(array<string, string>): string|null $ref reference attributes → marker
     *                                                     markup ('' when nothing resolves); null
     *                                                     leaves the ref an editor declaration only
     * @param PollService|null $polls the poll domain store; null leaves the
     *                                poll an editor declaration only — without the
     *                                store there is nothing for the marker's id to point at
     */
    public function __construct(private readonly ?Closure $ref = null, private readonly ?PollService $polls = null)
    {
    }

    public function register(): void
    {
        add_filter('aiya_core_register_shortcodes', [$this, 'registerParts']);
    }

    /**
     * @param array<string, ShortcodeType> $parts
     * @return array<string, ShortcodeType>
     */
    public function registerParts(array $parts): array
    {
        foreach ($this->catalog() as $part) {
            if (!isset($parts[$part->tag])) {
                $parts[$part->tag] = $part;
            }
        }

        return $parts;
    }

    /** @return list<ShortcodeType> */
    private function catalog(): array
    {
        return [
            new ShortcodeType(
                'list',
                __('Quick list', 'aiya-core'),
                __('Turns lines of text into a list, one item per line.', 'aiya-core'),
                '[list{{attributes}}]{{content}}[/list]',
                [
                    ['id' => 'content', 'type' => 'textarea', 'label' => __('Content', 'aiya-core'), 'default' => ''],
                    ['id' => 'order', 'type' => 'checkbox', 'label' => __('Ordered list', 'aiya-core'), 'default' => false],
                ],
                fn (array $attrs, string $content): string => $this->renderList($attrs, $content),
            ),
            new ShortcodeType(
                'col_list',
                __('Quick list (columns)', 'aiya-core'),
                __('Alternates lines into a description list: first line the term, second the description, and so on.', 'aiya-core'),
                '[col_list{{attributes}}]{{content}}[/col_list]',
                [
                    ['id' => 'content', 'type' => 'textarea', 'label' => __('Content', 'aiya-core'), 'default' => ''],
                    [
                        'id' => 'dt_width',
                        'type' => 'select',
                        'label' => __('Term width', 'aiya-core'),
                        'options' => [
                            '1' => __('1/4 width terms', 'aiya-core'),
                            '2' => __('1/2 width terms', 'aiya-core'),
                            '3' => __('3/4 width terms', 'aiya-core'),
                        ],
                        'default' => '1',
                    ],
                ],
                fn (array $attrs, string $content): string => $this->renderColList($attrs, $content),
            ),
            new ShortcodeType(
                'collapse',
                __('Collapse panel', 'aiya-core'),
                __('A panel readers can expand or collapse.', 'aiya-core'),
                '[collapse{{attributes}}]{{content}}[/collapse]',
                [
                    ['id' => 'title', 'type' => 'text', 'label' => __('Title', 'aiya-core'), 'default' => ''],
                    ['id' => 'content', 'type' => 'textarea', 'label' => __('Content', 'aiya-core'), 'default' => ''],
                ],
                fn (array $attrs, string $content): string => $this->renderCollapse($attrs, $content),
            ),
            new ShortcodeType(
                'alert',
                __('Notice card', 'aiya-core'),
                __('A highlighted notice with a level and a title.', 'aiya-core'),
                '[alert{{attributes}}]{{content}}[/alert]',
                [
                    ['id' => 'name', 'type' => 'text', 'label' => __('Title', 'aiya-core'), 'default' => ''],
                    [
                        'id' => 'type',
                        'type' => 'select',
                        'label' => __('Level', 'aiya-core'),
                        'options' => [
                            'default' => __('Default', 'aiya-core'),
                            'warning' => __('Warning', 'aiya-core'),
                            'info' => __('Info', 'aiya-core'),
                            'success' => __('Success', 'aiya-core'),
                            'error' => __('Error', 'aiya-core'),
                        ],
                        'default' => 'default',
                    ],
                    ['id' => 'content', 'type' => 'textarea', 'label' => __('Content', 'aiya-core'), 'default' => ''],
                ],
                fn (array $attrs, string $content): string => $this->renderAlert($attrs, $content),
            ),
            new ShortcodeType(
                'button',
                __('Button link', 'aiya-core'),
                __('A styled link button.', 'aiya-core'),
                '[button{{attributes}}]{{content}}[/button]',
                [
                    ['id' => 'href', 'type' => 'text', 'label' => __('URL', 'aiya-core'), 'default' => ''],
                    [
                        'id' => 'target',
                        'type' => 'select',
                        'label' => __('Opens', 'aiya-core'),
                        'options' => [
                            '_self' => __('Same tab', 'aiya-core'),
                            '_blank' => __('New tab', 'aiya-core'),
                        ],
                        'default' => '_self',
                    ],
                    [
                        'id' => 'variant',
                        'type' => 'select',
                        'label' => __('Style', 'aiya-core'),
                        'options' => [
                            'primary' => __('Primary', 'aiya-core'),
                            'outline' => __('Outline', 'aiya-core'),
                        ],
                        'default' => 'primary',
                    ],
                    ['id' => 'content', 'type' => 'text', 'label' => __('Button label', 'aiya-core'), 'default' => ''],
                ],
                fn (array $attrs, string $content): string => $this->renderButton($attrs, $content),
            ),
            new ShortcodeType(
                'clip_board',
                __('Quick copy', 'aiya-core'),
                __('A text snippet the reader copies with one click.', 'aiya-core'),
                '[clip_board{{attributes}}]{{content}}[/clip_board]',
                [
                    ['id' => 'content', 'type' => 'textarea', 'label' => __('Content', 'aiya-core'), 'default' => ''],
                ],
                fn (array $attrs, string $content): string => $this->renderClipBoard($attrs, $content),
            ),
            new ShortcodeType(
                self::INTERNAL_TAG,
                __('Internal note', 'aiya-core'),
                __('Editor-only block: everything inside stays in the post for whoever edits it, and is stripped from every rendered output — page, feed, excerpt and API. Use it for source links, quoted originals and any working note readers must never see.', 'aiya-core'),
                '[' . self::INTERNAL_TAG . '{{attributes}}]{{content}}[/' . self::INTERNAL_TAG . ']',
                [
                    ['id' => 'content', 'type' => 'textarea', 'label' => __('Content', 'aiya-core'), 'default' => ''],
                ],
                fn (array $attrs, string $content): string => $this->renderInternal($attrs, $content),
            ),
            new ShortcodeType(
                'poll',
                __('Poll', 'aiya-core'),
                __('A poll readers can vote in. One option per line; the ballot rides the article or thread this block sits in, so the same block in two posts carries two separate polls. An open-ended poll runs forever until you set a closing time (site time).', 'aiya-core'),
                '[poll{{attributes}}]{{content}}[/poll]',
                [
                    ['id' => 'question', 'type' => 'text', 'label' => __('Question', 'aiya-core'), 'default' => ''],
                    ['id' => 'multiple', 'type' => 'checkbox', 'label' => __('Allow multiple choices', 'aiya-core'), 'default' => false],
                    ['id' => 'ends', 'type' => 'text', 'label' => __('Closes at (site time, e.g. 2026-12-31 23:59)', 'aiya-core'), 'default' => ''],
                    ['id' => 'content', 'type' => 'textarea', 'label' => __('Options (one per line)', 'aiya-core'), 'default' => ''],
                ],
                fn (array $attrs, string $content): string => $this->renderPoll($attrs, $content),
            ),
            new ShortcodeType(
                self::REF_TAG,
                __('Reference', 'aiya-core'),
                __('Emits one semantic reference marker for the front end to resolve into a link. Fill exactly one of the fields below; when several are filled the first (post, user, term, search, comment, thread) wins.', 'aiya-core'),
                '[' . self::REF_TAG . '{{attributes}}]',
                [
                    ['id' => 'post', 'type' => 'text', 'label' => __('Post ID', 'aiya-core'), 'default' => ''],
                    ['id' => 'user', 'type' => 'text', 'label' => __('User ID', 'aiya-core'), 'default' => ''],
                    ['id' => 'term', 'type' => 'text', 'label' => __('Term ID', 'aiya-core'), 'default' => ''],
                    ['id' => 'search', 'type' => 'text', 'label' => __('Search keywords', 'aiya-core'), 'default' => ''],
                    ['id' => 'comment', 'type' => 'text', 'label' => __('Comment ID', 'aiya-core'), 'default' => ''],
                    ['id' => 'thread', 'type' => 'text', 'label' => __('Thread ID', 'aiya-core'), 'default' => ''],
                ],
                $this->ref === null
                    ? null
                    // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- the render callback signature is fixed by the shortcode layer; ref parts render from attributes only
                    : fn (array $attrs, string $content): string => $this->renderRef($attrs),
            ),
        ];
    }

    /**
     * The poll part: a marker tag carrying the lazily created instance's
     * id, nothing else — the tally and the viewer's ballot travel only
     * through the poll endpoints, because the body render is a
     * viewer-independent, cacheable payload (the same constraint that
     * keeps a gated body out of it). Outside a poll scope (excerpt
     * generation, list reads, any context with no owner) the part
     * renders nothing, and without the injected store it stays a
     * declaration.
     *
     * The deadline attribute is read as site time and stored GMT; an
     * unparseable value means open-ended rather than "already closed".
     *
     * @param array<string, string> $attrs
     */
    private function renderPoll(array $attrs, string $content): string
    {
        $store = $this->polls;
        if ($store === null) {
            return '';
        }

        $scope = PollRenderScope::current();
        if ($scope === null || $scope['id'] <= 0) {
            // No scope at all, or a degenerate one (0.139.1: an id-0 scope
            // would anchor an ownerless instance no render could reach and
            // no purge would collect — the owner pair must be a real one).
            return '';
        }

        $options = array_slice($this->lines($content), 0, PollService::MAX_OPTIONS);
        if (count($options) < 2) {
            return '';
        }

        $endsAt = null;
        $rawEnds = trim(wp_specialchars_decode((string) ($attrs['ends'] ?? ''), ENT_QUOTES));
        if ($rawEnds !== '') {
            $deadline = date_create($rawEnds, wp_timezone());
            if ($deadline !== false) {
                $deadline->setTimezone(new \DateTimeZone('UTC'));
                $endsAt = $deadline->format('Y-m-d H:i:s');
            }
        }

        $pollId = $store->ensure(
            $scope['type'],
            $scope['id'],
            trim(wp_specialchars_decode((string) ($attrs['question'] ?? ''), ENT_QUOTES)),
            $options,
            filter_var($attrs['multiple'] ?? 'false', FILTER_VALIDATE_BOOLEAN),
            $endsAt,
        );

        return $pollId === null ? '' : '<aiya-poll data-poll-id="' . (int) $pollId . '"></aiya-poll>' . "\n";
    }

    /**
     * Hands the attributes to the injected ref renderer; the fixed
     * precedence (post, user, term, search, comment, thread — the first
     * non-empty attribute wins) lives there, so authoring order never
     * changes what a tag resolves to.
     *
     * @param array<string, string> $attrs
     */
    private function renderRef(array $attrs): string
    {
        $renderer = $this->ref;
        if ($renderer === null) {
            return '';
        }

        return $renderer($attrs);
    }

    /** @param array<string, string> $attrs */
    private function renderList(array $attrs, string $content): string
    {
        // The checkbox binds to the honest tag: checked "ordered" produces
        // `ol`.
        $ordered = filter_var($attrs['order'] ?? 'false', FILTER_VALIDATE_BOOLEAN);
        $tag = $ordered ? 'ol' : 'ul';
        $out = "<$tag>\n";
        foreach ($this->lines($content) as $item) {
            $out .= '<li>' . do_shortcode($item) . "</li>\n";
        }

        return $out . "</$tag>\n";
    }

    /** @param array<string, string> $attrs */
    private function renderColList(array $attrs, string $content): string
    {
        $ratio = in_array($attrs['dt_width'] ?? '1', self::RATIOS, true) ? $attrs['dt_width'] : '1';
        $out = '<dl data-ratio="' . esc_attr($ratio) . "\">\n";
        $term = true;
        foreach ($this->lines($content) as $line) {
            $out .= ($term ? '<dt>' : '<dd>') . do_shortcode($line) . ($term ? "</dt>\n" : "</dd>\n");
            $term = !$term;
        }

        return $out . "</dl>\n";
    }

    /** @param array<string, string> $attrs */
    private function renderCollapse(array $attrs, string $content): string
    {
        return "<details>\n<summary>" . $this->storedText($attrs['title'] ?? '') . '</summary>'
            . "\n" . $this->blockContent($content)
            . "\n</details>\n";
    }

    /** @param array<string, string> $attrs */
    private function renderAlert(array $attrs, string $content): string
    {
        $level = in_array($attrs['type'] ?? 'default', self::ALERT_LEVELS, true) ? $attrs['type'] : 'default';

        return '<alert level="' . $level . '" title="' . $this->storedAttr($attrs['name'] ?? '') . '">'
            . $this->blockContent($content)
            . "</alert>\n";
    }

    /** @param array<string, string> $attrs */
    private function renderButton(array $attrs, string $content): string
    {
        $href = esc_url((string) ($attrs['href'] ?? ''));
        if ($href === '') {
            return '';
        }

        $newTab = ($attrs['target'] ?? '_self') === '_blank';
        $variant = ($attrs['variant'] ?? 'primary') === 'outline' ? 'part-button-outline' : 'part-button-primary';
        $label = trim(do_shortcode($content));

        return '<a href="' . $href . '"'
            . ($newTab ? ' target="_blank" rel="noopener"' : '')
            . ' class="part-button ' . $variant . '">'
            . ($label !== '' ? $label : esc_html($href))
            . "</a>\n";
    }

    /**
     * The marker contract: plain text inside `span[data-clipboard-slot]`
     * for the front end's copy button to bind.
     *
     * @param array<string, string> $attrs
     */
    private function renderClipBoard(array $attrs, string $content): string
    {
        $text = trim(wp_strip_all_tags(do_shortcode($content)));
        if ($text === '') {
            return '';
        }

        return '<span data-clipboard-slot>' . esc_html($text) . "</span>\n";
    }

    /**
     * Emits nothing: the block is consumed whole, and that is the entire
     * part.
     *
     * A working note — a source URL, the quoted original, an editor TODO —
     * has to live in `post_content` or the next editor never sees it, but
     * it must not reach a reader. This renderer is what makes those two
     * compatible, and it has to be a real renderer rather than the part
     * contract's "declaration only" state: `do_shortcode` leaves an
     * unregistered tag and its text verbatim in the output, so the note
     * would be published as body text.
     *
     * Nothing is left behind either. The classic editor stores the block
     * inside a `<p>` and `wpautop` runs before `do_shortcode`, but core's
     * `shortcode_unautop` unwraps the paragraph of a *registered* tag
     * first — checked on a live install for the single-paragraph and
     * multi-paragraph shapes: the render comes back empty rather than as a
     * stray `<p></p>`.
     *
     * @param array<string, string> $attrs   part of the shortcode contract, unused — the block takes no attributes
     * @param string                $content part of the shortcode contract, unused — the block is dropped by design
     */
    private function renderInternal(array $attrs, string $content): string
    {
        return '';
    }

    /**
     * The content of a block part, with `wpautop`'s edge halves put back
     * together.
     *
     * `wpautop` runs before the shortcode pass, so a block part whose
     * content spans paragraphs reaches the renderer with the paragraph
     * that held the opening tag and the paragraph that held the closing
     * tag already taken apart by `shortcode_unautop`. Which half survives
     * depends on how the author wrote the block:
     *
     * - hand-written `<p>` markup leaves the two halves behind
     *   (`</p>` first, `<p>` last), and emitted verbatim they close a
     *   paragraph nobody opened and open an empty one — a blank band at the
     *   top of every card;
     * - plain-text content (the normal shape: WP stores no `<p>`, `wpautop`
     *   makes them) loses the two halves instead, so the first and last
     *   paragraphs are left without a tag at all and the browser nests the
     *   whole card inside whatever paragraph precedes it.
     *
     * Both are repaired here, and only at the edges: the paragraphs, lists
     * and images inside the block are passed through untouched.
     *
     * @param string $content part of the shortcode contract
     */
    private function blockContent(string $content): string
    {
        $body = trim($content);

        // Hand-written markup: drop the leftover halves of the outer <p>.
        $body = preg_replace('/^<\/p>\s*/i', '', $body) ?? $body;
        $body = preg_replace('/\s*<p>$/i', '', $body) ?? $body;

        // Plain text: the same unwrapping left the first and last paragraph
        // without their tags. A block that already opens (or closes) on a
        // block-level tag is not a paragraph and must not be wrapped.
        $opensBlock = static fn (string $text): bool => (bool) preg_match(
            '/^<(p|ul|ol|dl|blockquote|h[1-6]|hr|img|figure|table|div|details|pre|section|alert)\b/i',
            $text
        );
        $closesBlock = static fn (string $text): bool => (bool) preg_match(
            '/<\/(p|ul|ol|dl|blockquote|h[1-6]|figure|table|div|details|pre|section|alert)>$/i',
            $text
        );

        if ($body !== '' && preg_match('/<\/p>/i', $body) && !$opensBlock($body)) {
            $firstOpen = stripos($body, '<p');
            $firstClose = stripos($body, '</p>');
            if ($firstOpen === false || $firstOpen > $firstClose) {
                $body = '<p>' . $body;
            }
        }

        if ($body !== '' && preg_match('/<p[\s>]/i', $body) && !$closesBlock($body)) {
            $lastOpen = strripos($body, '<p');
            $lastClose = strripos($body, '</p>');
            if ($lastOpen !== false && ($lastClose === false || $lastClose < $lastOpen)) {
                $body .= '</p>';
            }
        }

        return do_shortcode($body);
    }

    /**
     * The editor wraps pasted lines in wpautop paragraphs and <br> before
     * the shortcode pass; normalize those back to plain lines and drop
     * empties.
     *
     * @return list<string>
     */
    private function lines(string $content): array
    {
        // Combined wpautop shapes go first; bare paragraph tags mop up the
        // boundaries (<p> at the very start, </p> at the very end).
        $normalized = str_replace(
            ["\r\n", "<br />\n", "</p>\n", "\n<p>", "<br>\n", '<p>', '</p>'],
            "\n",
            $content
        );

        return array_values(array_filter(array_map('trim', explode("\n", $normalized)), static fn (string $line): bool => $line !== ''));
    }

    /**
     * Stored part attributes carry storage-time entity encoding (the editor
     * dialog escapes for shortcode-attribute safety), and shortcode parsing
     * does not decode entities — each renderer decodes once before
     * re-escaping for its output context, or `A & B` renders as a literal
     * `A &amp; B`.
     */
    private function storedAttr(string $value): string
    {
        return esc_attr(wp_specialchars_decode($value, ENT_QUOTES));
    }

    private function storedText(string $value): string
    {
        return esc_html(wp_specialchars_decode($value, ENT_QUOTES));
    }
}
