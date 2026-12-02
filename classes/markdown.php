<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Renders a Markdown document to sanitised HTML with anchors, TOC and rewritten links.
 *
 * @package    tool_mdocs
 * @copyright  2026 bdecent GmbH <info@bdecent.de>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace tool_mdocs;

/**
 * Wraps Moodle's built-in Markdown renderer and post-processes the output.
 */
class markdown {
    /**
     * Render a document, using the MUC cache when possible.
     *
     * @param \stdClass $doc a tool_mdocs_index record (docid, component, relpath, timemodified)
     * @param \context $context context used for output cleaning
     * @return array{html: string, toc: array<int, array{level: int, text: string, id: string}>}
     */
    public static function render(\stdClass $doc, \context $context): array {
        $cache = \cache::make('tool_mdocs', 'rendered');
        // The edition pill carries a translated label for screen readers, so the
        // rendering depends on the language too.
        $key = $doc->docid . '_' . $doc->timemodified . '_' . current_language();
        $cached = $cache->get($key);
        if ($cached !== false) {
            return $cached;
        }

        $raw = self::read_source($doc->component, $doc->relpath);

        // The metadata block is instructions to the indexer, not part of the
        // document; rendering it would put "--- audience: teacher ---" on the page.
        [$meta, $body] = front_matter::split($raw);

        $result = self::process($body, $doc->component, $doc->relpath, $context);
        $result['html'] = self::add_edition_pill($result['html'], front_matter::edition($meta));

        $cache->set($key, $result);
        return $result;
    }

    /**
     * Render a user-authored page, resolving embedded @@PLUGINFILE@@ image references.
     *
     * Unlike file documents, page content is not resolved against a component directory,
     * so the relative link/image rewriting is skipped; only anchors and the TOC are added.
     *
     * @param \stdClass $page a tool_mdocs_page record (id, content, contentformat, component, timemodified)
     * @param \context $context context used for output cleaning and file URLs
     * @return array{html: string, toc: array}
     */
    public static function render_page(\stdClass $page, \context $context): array {
        global $CFG;

        // Moodle's setup.php only loads filelib conditionally, so do not assume it is there.
        require_once($CFG->libdir . '/filelib.php');

        $cache = \cache::make('tool_mdocs', 'rendered');
        $key = 'page_' . $page->id . '_' . $page->timemodified;
        $cached = $cache->get($key);
        if ($cached !== false) {
            return $cached;
        }

        $content = file_rewrite_pluginfile_urls(
            $page->content,
            'pluginfile.php',
            $context->id,
            'tool_mdocs',
            page_manager::FILEAREA,
            $page->id
        );
        $format = isset($page->contentformat) ? (int) $page->contentformat : FORMAT_MARKDOWN;
        $html = format_text($content, $format, ['noclean' => false, 'context' => $context]);
        $result = self::postprocess($html, (string) ($page->component ?? ''), '', false);

        $cache->set($key, $result);
        return $result;
    }

    /**
     * Convert raw Markdown to sanitised HTML with anchors, TOC and rewritten links.
     *
     * This is the disk-independent core of {@see self::render()} and is exposed for testing.
     *
     * @param string $raw raw Markdown source
     * @param string $component frankenstyle component the document belongs to
     * @param string $relpath component-relative path of the document
     * @param \context $context context used for output cleaning
     * @return array{html: string, toc: array}
     */
    public static function process(string $raw, string $component, string $relpath, \context $context): array {
        $raw = self::resolve_mdocs_links($raw);
        $html = format_text($raw, FORMAT_MARKDOWN, ['noclean' => false, 'context' => $context]);
        return self::postprocess($html, $component, $relpath);
    }

    /**
     * Render Markdown for the editor preview.
     *
     * This runs the same pipeline a saved page does — the same Markdown parser and
     * the same output sanitiser — so the preview shows what will actually be
     * published, rather than a lookalike produced by a second renderer in the
     * browser. Relative links are not rewritten, because an unsaved page has no
     * component directory to resolve them against.
     *
     * Images are resolved against the author's draft file area, so a picture that
     * has been uploaded but not yet saved still shows up. Without this the
     * pluginfile placeholder would reach format_text() untouched, which both
     * renders a broken image and trips a debugging warning.
     *
     * @param string $content raw Markdown
     * @param \context $context context used for output cleaning
     * @param int $draftitemid the form's draft file area, 0 when there is none
     * @return array{html: string, toc: array}
     */
    public static function preview(string $content, \context $context, int $draftitemid = 0): array {
        global $CFG, $USER;

        // Moodle's setup.php only loads filelib conditionally, so do not assume it is there.
        require_once($CFG->libdir . '/filelib.php');

        $content = file_rewrite_pluginfile_urls(
            $content,
            'draftfile.php',
            \context_user::instance($USER->id)->id,
            'user',
            'draft',
            $draftitemid
        );

        $html = format_text($content, FORMAT_MARKDOWN, ['noclean' => false, 'context' => $context]);
        return self::postprocess($html, '', '', false);
    }

    /**
     * Read a Markdown source file, validating it stays inside the component dir.
     *
     * @param string $component frankenstyle component
     * @param string $relpath component-relative path
     * @return string file contents
     * @throws \moodle_exception when the file cannot be safely resolved
     */
    protected static function read_source(string $component, string $relpath): string {
        $base = \core_component::get_component_directory($component);
        if ($base === null) {
            throw new \moodle_exception('invalidcomponent', 'tool_mdocs');
        }
        $base = realpath($base);
        $full = realpath($base . '/' . $relpath);
        if ($base === false || $full === false || strpos($full, $base . DIRECTORY_SEPARATOR) !== 0) {
            throw new \moodle_exception('documentnotfound', 'tool_mdocs');
        }
        return (string) file_get_contents($full);
    }

    /**
     * Add heading anchors, extract a table of contents and rewrite relative links.
     *
     * @param string $html sanitised HTML from format_text
     * @param string $component frankenstyle component the document belongs to
     * @param string $relpath component-relative path of the document
     * @param bool $rewritelinks rewrite relative inter-doc links and images (file docs only)
     * @return array{html: string, toc: array}
     */
    protected static function postprocess(
        string $html,
        string $component,
        string $relpath,
        bool $rewritelinks = true
    ): array {
        if (trim($html) === '') {
            return ['html' => '', 'toc' => []];
        }

        $dom = new \DOMDocument('1.0', 'UTF-8');
        $preverrors = libxml_use_internal_errors(true);
        $wrapped = '<?xml encoding="utf-8" ?><div id="tool-mdocs-root">' . $html . '</div>';
        $dom->loadHTML($wrapped, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($preverrors);

        $xpath = new \DOMXPath($dom);
        $root = $xpath->query('//div[@id="tool-mdocs-root"]')->item(0);
        if (!$root instanceof \DOMElement) {
            return ['html' => $html, 'toc' => []];
        }

        $toc = self::add_anchors_and_toc($xpath, $root);
        self::mark_callouts($xpath, $root);
        self::mark_edition_labels($xpath, $root);
        self::unlink_code($xpath, $root);
        self::wrap_tables($xpath, $root);
        if ($rewritelinks) {
            self::rewrite_links($xpath, $root, $component, $relpath);
            self::rewrite_images($xpath, $root, $component, $relpath);
        }
        self::mark_external_links($xpath, $root);

        return ['html' => self::inner_html($root), 'toc' => $toc];
    }

    /**
     * Assign ids to headings and build the table of contents.
     *
     * @param \DOMXPath $xpath
     * @param \DOMElement $root
     * @return array<int, array{level: int, text: string, id: string}>
     */
    protected static function add_anchors_and_toc(\DOMXPath $xpath, \DOMElement $root): array {
        $toc = [];
        $used = [];
        $headings = $xpath->query('.//h1 | .//h2 | .//h3 | .//h4', $root);
        foreach ($headings as $heading) {
            if (!$heading instanceof \DOMElement) {
                continue;
            }
            $text = trim($heading->textContent);
            if ($text === '') {
                continue;
            }
            $id = $heading->getAttribute('id');
            if ($id === '') {
                // The edition mark after a heading, "Template access (Pro)", is not part
                // of the anchor: links keep working when a feature changes edition.
                $id = self::unique_slug(self::strip_edition($text), $used);
                $heading->setAttribute('id', $id);
            } else {
                $used[$id] = true;
            }
            $toc[] = [
                'level' => (int) substr($heading->nodeName, 1),
                'text'  => $text,
                'id'    => $id,
            ];
        }
        return $toc;
    }

    /** @var string[] Edition names that "**Label** (Edition)" turns into a pill. */
    const EDITION_LABELS = ['Plus', 'Pro', 'Premium'];

    /**
     * Remove a trailing edition mark from a heading's text: "Template access (Pro)" becomes
     * "Template access".
     *
     * @param string $text the heading's text
     * @return string
     */
    public static function strip_edition(string $text): string {
        $names = implode('|', array_map(fn($name) => preg_quote($name, '/'), self::EDITION_LABELS));
        $stripped = trim((string) preg_replace('/\s*\((' . $names . ')\)\s*$/', '', $text));
        return $stripped === '' ? $text : $stripped;
    }

    /** @var string[] Callout labels, as written at the start of a quote, and their style. */
    const CALLOUTS = ['Note:' => 'note', 'Important:' => 'important', 'Tip:' => 'tip'];

    /**
     * Show the edition a document needs as a pill next to its title.
     *
     * The pill is inside the level-one heading, so a screen reader announces it
     * with the title ("Activity skills (Pro edition)"); the visible pill itself is
     * hidden from screen readers, which read the full label instead. Without a
     * level-one heading, the pill goes above the document.
     *
     * @param string $html the rendered document
     * @param string $edition the edition from the front matter, '' for none
     * @return string the document with the pill
     */
    public static function add_edition_pill(string $html, string $edition): string {
        if ($edition === '') {
            return $html;
        }
        $pill = ' <span class="tool-mdocs-pill tool-mdocs-pill-title" aria-hidden="true">' . s($edition) . '</span>'
            . '<span class="tool-mdocs-sr"> (' . s(get_string('editionlabel', 'tool_mdocs', $edition)) . ')</span>';

        $count = 0;
        $html = preg_replace('~</h1>~', $pill . '</h1>', $html, 1, $count);
        if ($count === 0) {
            $html = '<p class="tool-mdocs-edition">' . trim($pill) . '</p>' . $html;
        }
        return $html;
    }

    /**
     * Style quotes that start with a callout label as callouts.
     *
     * "> **Note:** text" is a quote whose first paragraph opens with a bold "Note:".
     * The label stays in the text, so the meaning never depends on the colour.
     *
     * @param \DOMXPath $xpath
     * @param \DOMElement $root
     */
    protected static function mark_callouts(\DOMXPath $xpath, \DOMElement $root): void {
        foreach ($xpath->query('.//blockquote', $root) as $quote) {
            if (!$quote instanceof \DOMElement) {
                continue;
            }
            $first = $xpath->query('./*[1]', $quote)->item(0);
            if (!$first instanceof \DOMElement || $first->nodeName !== 'p') {
                continue;
            }
            $label = null;
            foreach ($first->childNodes as $child) {
                if ($child instanceof \DOMText && trim($child->textContent) === '') {
                    continue;
                }
                $label = $child;
                break;
            }
            if (!$label instanceof \DOMElement || $label->nodeName !== 'strong') {
                continue;
            }
            $type = self::CALLOUTS[trim($label->textContent)] ?? null;
            if ($type === null) {
                continue;
            }
            $class = trim($quote->getAttribute('class') . ' tool-mdocs-callout tool-mdocs-callout-' . $type);
            $quote->setAttribute('class', $class);
        }
    }

    /**
     * Show "(Pro)" right after a bold label as a small pill.
     *
     * Only this exact pattern is changed, "**Mode** (Pro)", so ordinary text in
     * parentheses is never touched. The label may also be an option value in
     * italics, "*Preview image mode* (Premium)", or a capability in code,
     * "`mod/videotime:view` (Pro)". The parentheses stay in the text for screen
     * readers and for copying, and are only hidden visually.
     *
     * @param \DOMXPath $xpath
     * @param \DOMElement $root
     */
    protected static function mark_edition_labels(\DOMXPath $xpath, \DOMElement $root): void {
        $names = implode('|', array_map(fn($name) => preg_quote($name, '/'), self::EDITION_LABELS));
        $pattern = '/^(\s+)\((' . $names . ')\)/';
        $dom = $root->ownerDocument;

        // Collect first: the loop below changes the tree it would be walking.
        $labels = [];
        foreach ($xpath->query('.//strong | .//em | .//code', $root) as $strong) {
            $labels[] = $strong;
        }
        foreach ($labels as $strong) {
            $next = $strong->nextSibling;
            if (!$next instanceof \DOMText || !preg_match($pattern, $next->data, $m)) {
                continue;
            }
            $rest = substr($next->data, strlen($m[0]));

            $pill = $dom->createElement('span');
            $pill->setAttribute('class', 'tool-mdocs-pill tool-mdocs-pill-inline');
            $open = $dom->createElement('span', '(');
            $open->setAttribute('class', 'tool-mdocs-sr');
            $close = $dom->createElement('span', ')');
            $close->setAttribute('class', 'tool-mdocs-sr');
            $pill->appendChild($open);
            $pill->appendChild($dom->createTextNode($m[2]));
            $pill->appendChild($close);

            $parent = $next->parentNode;
            $parent->insertBefore($dom->createTextNode($m[1]), $next);
            $parent->insertBefore($pill, $next);
            $next->data = $rest;

            // In a heading, the bold only marks the label for the pill: "## **Grade** (Pro)"
            // must look like any other heading of its level, so the bold goes.
            if ($strong->nodeName === 'strong' && preg_match('/^h[1-6]$/', $parent->nodeName)) {
                while ($strong->firstChild) {
                    $parent->insertBefore($strong->firstChild, $strong);
                }
                $parent->removeChild($strong);
            }
        }
    }

    /**
     * Remove links that Moodle's URL filter put inside code.
     *
     * An address in code is an example ("`https://vimeo.com/event/1234567`") and
     * must not lead anywhere; the text stays as it is.
     *
     * @param \DOMXPath $xpath
     * @param \DOMElement $root
     */
    protected static function unlink_code(\DOMXPath $xpath, \DOMElement $root): void {
        $links = [];
        foreach ($xpath->query('.//code//a | .//pre//a', $root) as $link) {
            $links[] = $link;
        }
        foreach ($links as $link) {
            self::unwrap($link);
        }
    }

    /**
     * Replace an element by its content: a link becomes its text.
     *
     * @param \DOMNode $element
     */
    protected static function unwrap(\DOMNode $element): void {
        $parent = $element->parentNode;
        if ($parent === null) {
            return;
        }
        while ($element->firstChild) {
            $parent->insertBefore($element->firstChild, $element);
        }
        $parent->removeChild($element);
    }

    /**
     * Put every table in a scroll container instead of making the table scroll.
     *
     * A table with display:block loses its table semantics in some screen
     * readers. The container scrolls instead; it can take the keyboard focus, so
     * a wide table can be scrolled without a mouse, and it is named after the
     * heading above the table.
     *
     * @param \DOMXPath $xpath
     * @param \DOMElement $root
     */
    protected static function wrap_tables(\DOMXPath $xpath, \DOMElement $root): void {
        $tables = [];
        foreach ($xpath->query('.//table', $root) as $table) {
            $tables[] = $table;
        }
        foreach ($tables as $table) {
            $parent = $table->parentNode;
            if ($parent instanceof \DOMElement && str_contains(' ' . $parent->getAttribute('class') . ' ', ' tool-mdocs-table ')) {
                continue;
            }
            $wrapper = $root->ownerDocument->createElement('div');
            $wrapper->setAttribute('class', 'tool-mdocs-table');
            $wrapper->setAttribute('tabindex', '0');

            $heading = $xpath->query('preceding::*[self::h1 or self::h2 or self::h3 or self::h4][@id][1]', $table)->item(0);
            if ($heading instanceof \DOMElement) {
                $wrapper->setAttribute('role', 'region');
                $wrapper->setAttribute('aria-labelledby', $heading->getAttribute('id'));
            }

            $parent->insertBefore($wrapper, $table);
            $wrapper->appendChild($table);
        }
    }

    /**
     * Turn links to documents of other components into viewer links, or into plain text.
     *
     * A relative link cannot leave its own component, so a document that points at
     * another plugin's documentation writes [text](mdocs:component/path.md#anchor),
     * with the path relative to that component's directory. When the document is
     * indexed here, the link points at the viewer. When it is not (the plugin is
     * not installed, or the file is not included), only the link text is kept, so
     * the reader never meets a dead link.
     *
     * This runs on the Markdown source, before format_text(): the output cleaner
     * does not know the mdocs: scheme and would strip the address from the link.
     * Code spans and fenced code blocks are left untouched, so documentation can
     * show the syntax itself.
     *
     * @param string $raw Markdown source
     * @return string Markdown source with every mdocs: link resolved
     */
    public static function resolve_mdocs_links(string $raw): string {
        if (stripos($raw, 'mdocs:') === false) {
            return $raw;
        }

        // Fenced code blocks and code spans; \x60 is the backtick.
        $code = '/(^(?:\x60{3}|~{3})[^\n]*\n.*?^(?:\x60{3}|~{3})[ \t]*$|\x60[^\x60\n]+\x60)/ms';
        $parts = preg_split($code, $raw, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return $raw;
        }

        $index = new index_manager();
        $pattern = '/(?<!!)\[((?:[^\[\]]|\[[^\]]*\])*)\]\(\s*<?mdocs:([a-z][a-z0-9_]*)\/([^\s)#>]+)(#[^\s)>]*)?>?' .
            '(?:\s+"[^"]*")?\s*\)/i';
        foreach ($parts as $i => $part) {
            // Odd parts are the code the split kept.
            if ($i % 2 === 1) {
                continue;
            }
            $parts[$i] = preg_replace_callback($pattern, function ($m) use ($index) {
                $text = $m[1];
                $component = clean_param($m[2], PARAM_COMPONENT);
                $path = self::resolve_relative('', rawurldecode($m[3]));
                if ($component === '' || $path === null || !preg_match('/\.md$/i', $path)) {
                    return $text;
                }
                $doc = $index->get_document(document::make_docid($component, $path));
                if ($doc === null) {
                    return $text;
                }
                $url = new \moodle_url('/admin/tool/mdocs/view.php', ['component' => $component, 'doc' => $doc->docid]);
                $fragment = isset($m[4]) ? preg_replace('/[^A-Za-z0-9_-]/', '', substr($m[4], 1)) : '';
                return '[' . $text . '](' . $url->out(false) . ($fragment !== '' ? '#' . $fragment : '') . ')';
            }, $part);
        }

        return implode('', $parts);
    }

    /**
     * Rewrite relative anchors to the viewer or the secure file server.
     *
     * @param \DOMXPath $xpath
     * @param \DOMElement $root
     * @param string $component
     * @param string $relpath
     */
    protected static function rewrite_links(\DOMXPath $xpath, \DOMElement $root, string $component, string $relpath): void {
        $basedir = self::dirname_rel($relpath);
        $discovery = new discovery();
        $index = new index_manager();
        $links = [];
        foreach ($xpath->query('.//a[@href]', $root) as $link) {
            $links[] = $link;
        }
        foreach ($links as $link) {
            if (!$link instanceof \DOMElement) {
                continue;
            }
            $href = $link->getAttribute('href');
            if ($href === '' || preg_match('~^(?:[a-z][a-z0-9+.-]*:|//|#)~i', $href)) {
                // Absolute URL, scheme, protocol-relative or in-page anchor: leave alone.
                continue;
            }

            [$path, $fragment] = self::split_fragment($href);
            $ref = rawurldecode($path);
            $target = self::resolve_relative($basedir, $ref);

            // A link that leaves the docs folder points into another product's folder:
            // "../../dash/widgets/course-sections.md" from docs/section/article.md.
            $other = self::resolve_outside_docs($basedir, $ref);
            if ($other !== null && preg_match('/\.md$/i', $other[1])) {
                // A document of this component at that path still wins, as before.
                $own = $target === null ? null : $index->get_document(document::make_docid($component, $target));
                $doc = $own ?? self::find_product_document($other[0], $other[1], $index);
                if ($doc === null) {
                    // The product is not installed, or the article is not here: keep the text only.
                    self::unwrap($link);
                    continue;
                }
                $params = ['component' => $doc->component, 'doc' => $doc->docid];
                $url = new \moodle_url('/admin/tool/mdocs/view.php', $params);
                $link->setAttribute('href', $url->out(false) . ($fragment !== '' ? '#' . $fragment : ''));
                continue;
            }

            if ($target === null) {
                continue;
            }

            if (preg_match('/\.md$/i', $target)) {
                if (!$discovery->is_included($target)) {
                    continue;
                }
                $params = ['component' => $component, 'doc' => document::make_docid($component, $target)];
                $url = new \moodle_url('/admin/tool/mdocs/view.php', $params);
                $link->setAttribute('href', $url->out(false) . ($fragment !== '' ? '#' . $fragment : ''));
            } else {
                $url = new \moodle_url('/admin/tool/mdocs/file.php', ['component' => $component, 'path' => $target]);
                $link->setAttribute('href', $url->out(false));
            }
        }
    }

    /** @var string The folder in a plugin that holds its documentation: a product folder, copied unchanged. */
    const DOCS_ROOT = 'docs';

    /**
     * Resolve a relative link that leaves the docs folder into another product's folder.
     *
     * The documentation of every product is one folder, and the folders sit side by
     * side where they are written. In a plugin, a product folder is the plugin's docs/
     * folder, so "../../dash/widgets/course-sections.md" from
     * docs/design-sections-and-activities/section-settings.md goes up out of docs/ and
     * into the folder of the product "dash".
     *
     * @param string $basedir component-relative directory of the current document
     * @param string $ref the relative reference
     * @return array{0: string, 1: string}|null the product folder slug and the path in
     *     that folder, or null when the link stays in the docs folder or is not of this kind
     */
    public static function resolve_outside_docs(string $basedir, string $ref): ?array {
        $base = explode('/', $basedir);
        if ($base[0] !== self::DOCS_ROOT) {
            return null;
        }
        // The docs folder itself is marked, so a link back into it is recognised.
        $segments = array_merge(["\0"], array_slice($base, 1));
        foreach (explode('/', str_replace('\\', '/', $ref)) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if (empty($segments)) {
                    return null;
                }
                array_pop($segments);
            } else {
                $segments[] = $segment;
            }
        }
        if (count($segments) < 2 || $segments[0] === "\0") {
            return null;
        }
        return [\core_text::strtolower($segments[0]), implode('/', array_slice($segments, 1))];
    }

    /**
     * The folder name of a product: "Video Time" is "video-time".
     *
     * @param string $product the product name
     * @return string
     */
    public static function product_slug(string $product): string {
        return trim((string) preg_replace('/\s+/u', '-', \core_text::strtolower(trim($product))), '-');
    }

    /**
     * Find the indexed document at a path in another product's folder.
     *
     * The product is recognised by its name, which the About article gives in its front
     * matter ("product: Video Time") and the index remembers per component. When several
     * components name the same product, the one with the About article comes first.
     *
     * @param string $slug the product folder, "video-time"
     * @param string $path the path inside that folder, "widgets/course-sections.md"
     * @param index_manager $index
     * @return \stdClass|null the document, null when the product or the article is not here
     */
    protected static function find_product_document(string $slug, string $path, index_manager $index): ?\stdClass {
        $products = json_decode((string) get_config('tool_mdocs', 'productnames'), true);
        if (!is_array($products)) {
            return null;
        }
        $about = self::DOCS_ROOT . '/introduction/README.md';
        $candidates = [];
        foreach ($products as $component => $name) {
            if (self::product_slug((string) $name) === $slug) {
                $hasabout = $index->get_document(document::make_docid((string) $component, $about)) !== null;
                $candidates[$hasabout ? 0 : 1][] = (string) $component;
            }
        }
        ksort($candidates);
        foreach (array_merge(...array_values($candidates)) as $component) {
            $doc = $index->get_document(document::make_docid($component, self::DOCS_ROOT . '/' . $path));
            if ($doc !== null) {
                return $doc;
            }
        }
        return null;
    }

    /**
     * Mark links that leave the site, so nobody is taken somewhere else unawares.
     *
     * Every link opens in the same tab. A link to another site gets an arrow after
     * its text and, for screen readers, the words "(external site)". The arrow is
     * hidden from assistive technology, so the words are announced once.
     *
     * @param \DOMXPath $xpath
     * @param \DOMElement $root
     */
    protected static function mark_external_links(\DOMXPath $xpath, \DOMElement $root): void {
        $dom = $root->ownerDocument;
        $label = ' (' . get_string('externallink', 'tool_mdocs') . ')';
        foreach ($xpath->query('.//a[@href]', $root) as $link) {
            if (!$link instanceof \DOMElement || !self::is_external_url($link->getAttribute('href'))) {
                continue;
            }
            if (str_contains(' ' . $link->getAttribute('class') . ' ', ' tool-mdocs-external ')) {
                continue;
            }
            $link->setAttribute('class', trim($link->getAttribute('class') . ' tool-mdocs-external'));

            $icon = $dom->createElement('span');
            $icon->setAttribute('class', 'tool-mdocs-external-icon');
            $icon->setAttribute('aria-hidden', 'true');
            $link->appendChild($icon);

            $text = $dom->createElement('span');
            $text->setAttribute('class', 'tool-mdocs-sr');
            $text->appendChild($dom->createTextNode($label));
            $link->appendChild($text);
        }
    }

    /**
     * Point links to other documents at the help window instead of the Documentation Center.
     *
     * Rendered documents link to view.php, which needs tool/mdocs:view at the system level.
     * A teacher reading the help on a course page does not have it: they hold the
     * contextual capability in their course. Links in what they read must therefore
     * lead to help.php, in the context they are reading in, which asks that same
     * question. The help window recognises these links by their data attributes and
     * opens the target in place; the pop-out page simply follows them.
     *
     * @param string $html rendered document
     * @param int $contextid the context of the page the reader is on
     * @return string the document with its links retargeted
     */
    public static function retarget_links_for_help(string $html, int $contextid): string {
        if (trim($html) === '' || stripos($html, 'view.php') === false) {
            return $html;
        }

        $dom = new \DOMDocument('1.0', 'UTF-8');
        $preverrors = libxml_use_internal_errors(true);
        $wrapped = '<?xml encoding="utf-8" ?><div id="tool-mdocs-root">' . $html . '</div>';
        $dom->loadHTML($wrapped, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($preverrors);
        $xpath = new \DOMXPath($dom);
        $root = $xpath->query('//div[@id="tool-mdocs-root"]')->item(0);
        if (!$root instanceof \DOMElement) {
            return $html;
        }

        $viewpath = (new \moodle_url('/admin/tool/mdocs/view.php'))->get_path();
        foreach ($xpath->query('.//a[@href]', $root) as $link) {
            if (!$link instanceof \DOMElement) {
                continue;
            }
            [$href, $fragment] = self::split_fragment($link->getAttribute('href'));
            $parts = parse_url(html_entity_decode($href));
            if (($parts['path'] ?? '') !== $viewpath) {
                continue;
            }
            parse_str($parts['query'] ?? '', $query);
            if (!empty($query['doc'])) {
                $source = index_manager::SOURCE_FILE;
                $sourceid = clean_param($query['doc'], PARAM_ALPHANUM);
            } else if (!empty($query['pageid'])) {
                $source = index_manager::SOURCE_PAGE;
                $sourceid = (string) clean_param($query['pageid'], PARAM_INT);
            } else {
                continue;
            }
            $params = ['source' => $source, 'sourceid' => $sourceid, 'contextid' => $contextid];
            $url = new \moodle_url('/admin/tool/mdocs/help.php', $params);
            $link->setAttribute('href', $url->out(false) . ($fragment !== '' ? '#' . $fragment : ''));
            $link->setAttribute('data-mdocs-source', $source);
            $link->setAttribute('data-mdocs-sourceid', $sourceid);
        }

        return self::inner_html($root);
    }

    /**
     * Whether a URL points to another site than this Moodle.
     *
     * @param string $href the link target as written
     * @return bool true for http(s) and protocol-relative links to another host
     */
    public static function is_external_url(string $href): bool {
        global $CFG;
        if (!preg_match('~^(?:https?:)?//~i', $href)) {
            return false;
        }
        $host = parse_url(str_starts_with($href, '//') ? 'https:' . $href : $href, PHP_URL_HOST);
        $ownhost = parse_url($CFG->wwwroot, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return false;
        }
        return \core_text::strtolower($host) !== \core_text::strtolower((string) $ownhost);
    }

    /**
     * Rewrite relative image sources to the secure file server.
     *
     * @param \DOMXPath $xpath
     * @param \DOMElement $root
     * @param string $component
     * @param string $relpath
     */
    protected static function rewrite_images(\DOMXPath $xpath, \DOMElement $root, string $component, string $relpath): void {
        $basedir = self::dirname_rel($relpath);
        foreach ($xpath->query('.//img[@src]', $root) as $img) {
            if (!$img instanceof \DOMElement) {
                continue;
            }
            $src = $img->getAttribute('src');
            if ($src === '' || preg_match('#^(?:[a-z][a-z0-9+.-]*:|//)#i', $src)) {
                continue;
            }
            [$path] = self::split_fragment($src);
            $target = self::resolve_relative($basedir, rawurldecode($path));
            if ($target === null) {
                continue;
            }
            $url = new \moodle_url('/admin/tool/mdocs/file.php', ['component' => $component, 'path' => $target]);
            $img->setAttribute('src', $url->out(false));
            $img->setAttribute('loading', 'lazy');
        }
    }

    /**
     * Component-relative directory of a document path ('' at the root).
     *
     * @param string $relpath
     * @return string
     */
    protected static function dirname_rel(string $relpath): string {
        $dir = str_replace('\\', '/', dirname($relpath));
        return ($dir === '.' || $dir === '/') ? '' : $dir;
    }

    /**
     * Split "path#fragment" into its two parts.
     *
     * @param string $href
     * @return array{0: string, 1: string}
     */
    protected static function split_fragment(string $href): array {
        $hash = strpos($href, '#');
        if ($hash === false) {
            return [$href, ''];
        }
        return [substr($href, 0, $hash), substr($href, $hash + 1)];
    }

    /**
     * Resolve a relative reference against a base directory, staying inside the root.
     *
     * @param string $basedir component-relative directory of the current document
     * @param string $ref the relative reference
     * @return string|null normalised component-relative path, or null if it escapes the root
     */
    protected static function resolve_relative(string $basedir, string $ref): ?string {
        $ref = str_replace('\\', '/', $ref);
        $combined = ($basedir === '' ? '' : $basedir . '/') . $ref;
        $segments = [];
        foreach (explode('/', $combined) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if (empty($segments)) {
                    return null;
                }
                array_pop($segments);
            } else {
                $segments[] = $segment;
            }
        }
        return empty($segments) ? null : implode('/', $segments);
    }

    /**
     * Produce a unique, URL-safe heading slug.
     *
     * @param string $text heading text
     * @param array $used slugs already assigned as keys (updated by reference)
     * @return string
     */
    protected static function unique_slug(string $text, array &$used): string {
        $slug = \core_text::specialtoascii($text);
        $slug = \core_text::strtolower($slug);
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug);
        $slug = trim((string) $slug, '-');
        if ($slug === '') {
            $slug = 'section';
        }
        $candidate = $slug;
        $i = 2;
        while (isset($used[$candidate])) {
            $candidate = $slug . '-' . $i++;
        }
        $used[$candidate] = true;
        return $candidate;
    }

    /**
     * Serialise the inner HTML of an element.
     *
     * @param \DOMElement $element
     * @return string
     */
    protected static function inner_html(\DOMElement $element): string {
        $html = '';
        foreach ($element->childNodes as $child) {
            $html .= $element->ownerDocument->saveHTML($child);
        }
        return $html;
    }
}
