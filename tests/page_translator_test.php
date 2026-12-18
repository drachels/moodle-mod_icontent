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

namespace mod_icontent;

use mod_icontent\local\page_translator;

/**
 * Tests for AI page translation.
 *
 * @package    mod_icontent
 * @category   test
 * @copyright  2026 AL Rachels <drachels@drachels.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(page_translator::class)]
final class page_translator_test extends \advanced_testcase {
    /** @var string Prompt sent with the most recent mocked AI action. */
    private string $lastprompt = '';

    /**
     * AI replies wrapped in code fences or returned as plain text become usable page HTML.
     */
    public function test_clean_response(): void {
        $this->assertSame('<p>Hola</p>', page_translator::clean_response("\x60\x60\x60html\n<p>Hola</p>\n\x60\x60\x60"));
        $this->assertSame('<ul><li>Uno</li></ul>', page_translator::clean_response("  <ul><li>Uno</li></ul>\n"));
        $this->assertSame(
            '<p>Uno<br>dos</p><p>Tres &amp; cuatro</p>',
            page_translator::clean_response("Uno\ndos\n\nTres & cuatro")
        );
        $this->assertSame('', page_translator::clean_response("\x60\x60\x60\n\n\x60\x60\x60"));
    }

    /**
     * Translations are placed above or below the original, wrapped with their language code.
     */
    public function test_merge_and_detect_translation(): void {
        $original = '<p>Hello</p>';

        $above = page_translator::merge($original, '<p>Hola</p>', 'es', page_translator::POSITION_ABOVE, true);
        $this->assertSame('<div class="icontent-translation" lang="es"><p>Hola</p></div><hr><p>Hello</p>', $above);

        $below = page_translator::merge($original, '<p>Hola</p>', 'es', page_translator::POSITION_BELOW, false);
        $this->assertSame('<p>Hello</p><div class="icontent-translation" lang="es"><p>Hola</p></div>', $below);

        $this->assertTrue(page_translator::has_translation($above, 'es'));
        $this->assertFalse(page_translator::has_translation($above, 'fr'));
        $this->assertFalse(page_translator::has_translation('<div lang="es">Hola</div>', 'es'));
    }

    /**
     * The chosen form of address becomes a prompt rule using that language's pronouns.
     */
    public function test_register_instruction(): void {
        $this->assertSame(
            'Address the reader formally, using "usted", and use it consistently throughout.',
            page_translator::register_instruction(page_translator::REGISTER_FORMAL, 'Spanish', 'es_mx')
        );
        $this->assertSame(
            'Address the reader informally, using "du", and use it consistently throughout.',
            page_translator::register_instruction(page_translator::REGISTER_INFORMAL, 'Norwegian Bokmål', 'nb')
        );
        $this->assertSame(
            'Address the reader formally, using the formal form of address in Icelandic, and use it consistently throughout.',
            page_translator::register_instruction(page_translator::REGISTER_FORMAL, 'Icelandic', 'is')
        );
        $this->assertSame('', page_translator::register_instruction(page_translator::REGISTER_NONE, 'English', 'en'));
        $this->assertStringNotContainsString(
            'Address the reader',
            page_translator::build_prompt('<p>Hi</p>', 'Spanish', 'es', '', page_translator::REGISTER_NONE)
        );
    }

    /**
     * Translated titles are tidied and combined with the original in content order, within the column size.
     */
    public function test_title_helpers(): void {
        $this->assertSame('Página 1: Bienvenida', page_translator::clean_title_response("\"**Página 1: Bienvenida**\"\nNota: ..."));
        $this->assertSame(
            'Página 1: Bienvenida / Page 1: Welcome',
            page_translator::merge_title('Page 1: Welcome', 'Página 1: Bienvenida', page_translator::POSITION_ABOVE)
        );
        $this->assertSame(
            'Page 1: Welcome / Página 1: Bienvenida',
            page_translator::merge_title('Page 1: Welcome', 'Página 1: Bienvenida', page_translator::POSITION_BELOW)
        );
        $this->assertSame(255, \core_text::strlen(
            page_translator::merge_title(str_repeat('é', 200), str_repeat('ñ', 200), page_translator::POSITION_ABOVE)
        ));
    }

    /**
     * The tool is only offered when the site has an enabled, configured provider with text generation enabled.
     */
    public function test_is_available(): void {
        global $DB;
        $this->resetAfterTest();
        if (!class_exists('\core_ai\manager')) {
            $this->markTestSkipped('The AI subsystem requires Moodle 4.5 or later.');
        }
        $this->setAdminUser();
        $DB->delete_records('ai_providers');
        $course = $this->getDataGenerator()->create_course();
        $icontent = $this->getDataGenerator()->create_module('icontent', ['course' => $course->id]);
        $context = \context_module::instance($icontent->cmid);
        $manager = \core\di::get(\core_ai\manager::class);

        $this->assertFalse(page_translator::is_available($context));

        $manager->create_provider_instance(
            classname: '\aiprovider_ollama\provider',
            name: 'No endpoint',
            enabled: true,
        );
        $this->assertFalse(page_translator::is_available($context));

        $configured = $manager->create_provider_instance(
            classname: '\aiprovider_ollama\provider',
            name: 'Local Ollama',
            enabled: true,
            config: ['endpoint' => 'http://localhost:11434'],
        );
        $this->assertTrue(page_translator::is_available($context));

        $manager->set_action_state('aiprovider_ollama', \core_ai\aiactions\generate_text::get_basename(), 0, $configured->id);
        $this->assertFalse(page_translator::is_available($context));

        $manager->set_action_state('aiprovider_ollama', \core_ai\aiactions\generate_text::get_basename(), 1, $configured->id);
        $manager->disable_provider_instance($configured);
        $this->assertFalse(page_translator::is_available($context));
    }

    /**
     * A successful AI reply is saved into the page; failures and existing translations leave it unchanged.
     */
    public function test_translate_page(): void {
        global $DB;
        $this->resetAfterTest();
        if (!class_exists('\core_ai\manager')) {
            $this->markTestSkipped('The AI subsystem requires Moodle 4.5 or later.');
        }
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $icontent = $this->getDataGenerator()->create_module('icontent', ['course' => $course->id]);
        $context = \context_module::instance($icontent->cmid);
        $pageid = $DB->insert_record('icontent_pages', (object)[
            'icontentid' => $icontent->id,
            'cmid' => $icontent->cmid,
            'title' => 'Method',
            'pageicontent' => '<ol><li>Read the instructions.</li></ol>',
            'pageicontentformat' => FORMAT_HTML,
            'pagenum' => 1,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
        $options = (object)[
            'langcode' => 'es',
            'langname' => 'Spanish',
            'register' => page_translator::REGISTER_INFORMAL,
            'instructions' => '',
            'position' => page_translator::POSITION_ABOVE,
            'separator' => true,
        ];

        $failed = new \core_ai\aiactions\responses\response_generate_text(false, 500, 'Server error', 'Timed out');
        $this->mock_ai_response($failed);
        $page = $DB->get_record('icontent_pages', ['id' => $pageid]);
        $result = page_translator::translate_page($page, $icontent, $context, $options);
        $this->assertSame('failed', $result->status);
        $this->assertSame(
            '<ol><li>Read the instructions.</li></ol>',
            $DB->get_field('icontent_pages', 'pageicontent', ['id' => $pageid])
        );

        $success = new \core_ai\aiactions\responses\response_generate_text(true);
        $success->set_response_data([
            'generatedcontent' => '<ol><li>Lee las instrucciones.</li></ol>',
            'model' => 'gemma4:e4b',
        ]);
        $this->mock_ai_response($success);
        $result = page_translator::translate_page($page, $icontent, $context, $options);
        $this->assertSame('translated', $result->status);
        $this->assertSame('gemma4:e4b', $result->model);
        $this->assertStringContainsString('using "tú"', $this->lastprompt);
        $this->assertSame(
            '<div class="icontent-translation" lang="es"><ol><li>Lee las instrucciones.</li></ol></div><hr>'
                . '<ol><li>Read the instructions.</li></ol>',
            $DB->get_field('icontent_pages', 'pageicontent', ['id' => $pageid])
        );

        $page = $DB->get_record('icontent_pages', ['id' => $pageid]);
        $result = page_translator::translate_page($page, $icontent, $context, $options);
        $this->assertSame('skipped', $result->status);
    }

    /**
     * With title translation on, both content and title are saved, but a failed title leaves the page untouched.
     */
    public function test_translate_page_title(): void {
        global $DB;
        $this->resetAfterTest();
        if (!class_exists('\core_ai\manager')) {
            $this->markTestSkipped('The AI subsystem requires Moodle 4.5 or later.');
        }
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $icontent = $this->getDataGenerator()->create_module('icontent', ['course' => $course->id]);
        $context = \context_module::instance($icontent->cmid);
        $pageid = $DB->insert_record('icontent_pages', (object)[
            'icontentid' => $icontent->id,
            'cmid' => $icontent->cmid,
            'title' => 'Page 1: Welcome',
            'pageicontent' => '<p>Hello</p>',
            'pageicontentformat' => FORMAT_HTML,
            'pagenum' => 1,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
        $options = (object)[
            'langcode' => 'es',
            'langname' => 'Spanish',
            'register' => page_translator::REGISTER_NONE,
            'instructions' => '',
            'position' => page_translator::POSITION_ABOVE,
            'separator' => false,
            'translatetitle' => true,
        ];

        $body = new \core_ai\aiactions\responses\response_generate_text(true);
        $body->set_response_data(['generatedcontent' => '<p>Hola</p>', 'model' => 'gemma4:e4b']);
        $title = new \core_ai\aiactions\responses\response_generate_text(true);
        $title->set_response_data(['generatedcontent' => 'Página 1: Bienvenida', 'model' => 'gemma4:e4b']);
        $failed = new \core_ai\aiactions\responses\response_generate_text(false, 500, 'Server error', 'Timed out');

        $this->mock_ai_response($body, $failed);
        $page = $DB->get_record('icontent_pages', ['id' => $pageid]);
        $result = page_translator::translate_page($page, $icontent, $context, $options);
        $this->assertSame('failed', $result->status);
        $this->assertStringContainsString('Timed out', $result->error);
        $this->assertEquals($page, $DB->get_record('icontent_pages', ['id' => $pageid]));

        $this->mock_ai_response($body, $title);
        $result = page_translator::translate_page($page, $icontent, $context, $options);
        $this->assertSame('translated', $result->status);
        $this->assertStringContainsString('Title to translate:' . "\n" . 'Page 1: Welcome', $this->lastprompt);
        $saved = $DB->get_record('icontent_pages', ['id' => $pageid]);
        $this->assertSame('Página 1: Bienvenida / Page 1: Welcome', $saved->title);
        $this->assertSame('<div class="icontent-translation" lang="es"><p>Hola</p></div><p>Hello</p>', $saved->pageicontent);
    }

    /**
     * Make the AI manager return fixed responses, one per call in order, repeating the last.
     *
     * @param \core_ai\aiactions\responses\response_base ...$responses
     */
    private function mock_ai_response(\core_ai\aiactions\responses\response_base ...$responses): void {
        $manager = $this->createMock(\core_ai\manager::class);
        $manager->method('process_action')->willReturnCallback(
            function (\core_ai\aiactions\base $action) use (&$responses) {
                $this->lastprompt = $action->get_configuration('prompttext');
                return count($responses) > 1 ? array_shift($responses) : $responses[0];
            }
        );
        \core\di::set(\core_ai\manager::class, $manager);
    }
}
