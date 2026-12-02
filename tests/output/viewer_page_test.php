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

namespace tool_mdocs\output;

/**
 * Tests for the "On this page" list of the document viewer.
 *
 * @package    tool_mdocs
 * @copyright  2026 bdecent GmbH <info@bdecent.de>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \tool_mdocs\output\viewer_page
 */
final class viewer_page_test extends \advanced_testcase {
    /**
     * A long article lists its sections before the first one, by name only: no edition.
     *
     * @return void
     */
    public function test_long_article_gets_page_contents(): void {
        $words = '<p>' . str_repeat('Lorem ipsum dolor sit amet. ', 125) . '</p>';
        $html = '<h1 id="t">Title</h1><p>Intro.</p><h2 id="a">A</h2><h3 id="a1">A1</h3>' . $words . '<h2 id="b">B</h2>'
            . '<h2 id="template-access">Template access <span class="tool-mdocs-pill">Pro</span></h2>';
        $toc = [
            ['level' => 1, 'text' => 'Title', 'id' => 't'],
            ['level' => 2, 'text' => 'A', 'id' => 'a'],
            ['level' => 3, 'text' => 'A1', 'id' => 'a1'],
            ['level' => 2, 'text' => 'B', 'id' => 'b'],
            ['level' => 2, 'text' => 'Template access (Pro)', 'id' => 'template-access'],
        ];

        $result = viewer_page::add_page_contents($html, $toc);

        $this->assertStringContainsString('<p>Intro.</p><nav class="tool-mdocs-pagecontents"', $result);
        $this->assertStringContainsString('<a href="#a">A</a>', $result);
        $this->assertStringContainsString('<a href="#template-access">Template access</a>', $result);
        $this->assertStringNotContainsString('href="#a1"', $result);
        $this->assertSame(1, substr_count($result, '<nav'));
        $nav = substr($result, strpos($result, '<nav'), strpos($result, '</nav>') - strpos($result, '<nav'));
        $this->assertStringNotContainsString('Pro', $nav);
    }

    /**
     * Articles with fewer than three sections stay as they are.
     *
     * @return void
     */
    public function test_article_with_two_sections_has_no_page_contents(): void {
        $html = '<h1 id="t">Title</h1><h2 id="a">A</h2><p>' . str_repeat('word ', 800) . '</p><h2 id="b">B</h2>';
        $toc = [
            ['level' => 1, 'text' => 'Title', 'id' => 't'],
            ['level' => 2, 'text' => 'A', 'id' => 'a'],
            ['level' => 2, 'text' => 'B', 'id' => 'b'],
        ];

        $this->assertSame($html, viewer_page::add_page_contents($html, $toc));
    }

    /**
     * Short articles stay as they are, however many sections they have.
     *
     * @return void
     */
    public function test_short_article_has_no_page_contents(): void {
        $html = '<h1 id="t">Title</h1><h2 id="a">A</h2><p>' . str_repeat('word ', 400) . '</p>'
            . '<h2 id="b">B</h2><h2 id="c">C</h2>';
        $toc = [
            ['level' => 1, 'text' => 'Title', 'id' => 't'],
            ['level' => 2, 'text' => 'A', 'id' => 'a'],
            ['level' => 2, 'text' => 'B', 'id' => 'b'],
            ['level' => 2, 'text' => 'C', 'id' => 'c'],
        ];

        $this->assertSame($html, viewer_page::add_page_contents($html, $toc));
    }

    /**
     * Words are counted in the text, not in the markup.
     *
     * @return void
     */
    public function test_count_words(): void {
        $this->assertSame(0, viewer_page::count_words(''));
        $this->assertSame(5, viewer_page::count_words('<ul><li>One</li><li>two</li></ul><p class="x">It&#39;s e.g. fine</p>'));
    }
}
