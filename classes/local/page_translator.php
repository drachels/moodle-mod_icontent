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

namespace mod_icontent\local;

use context_module;
use stdClass;

/**
 * Translates content page HTML with the Moodle AI subsystem and stores it beside the original.
 *
 * @package    mod_icontent
 * @copyright  2026 AL Rachels
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class page_translator {
    /** @var string CSS class of the wrapper placed around every inserted translation. */
    const WRAPPER_CLASS = 'icontent-translation';

    /** @var string Insert the translation above the original content. */
    const POSITION_ABOVE = 'above';

    /** @var string Insert the translation below the original content. */
    const POSITION_BELOW = 'below';

    /** @var string Address the reader informally. */
    const REGISTER_INFORMAL = 'informal';

    /** @var string Address the reader formally. */
    const REGISTER_FORMAL = 'formal';

    /** @var string Leave the form of address to the AI, for languages without one. */
    const REGISTER_NONE = 'none';

    /** @var string[][] Informal and formal forms of address for common languages, keyed by base language code. */
    const REGISTER_EXAMPLES = [
        'ca' => ['tu', 'vostè'],
        'cs' => ['ty', 'vy'],
        'da' => ['du', 'De'],
        'de' => ['du', 'Sie'],
        'el' => ['εσύ', 'εσείς'],
        'es' => ['tú', 'usted'],
        'fi' => ['sinä', 'te'],
        'fr' => ['tu', 'vous'],
        'hi' => ['तुम', 'आप'],
        'hu' => ['te', 'Ön'],
        'it' => ['tu', 'Lei'],
        'ja' => ['plain form', 'desu/masu form'],
        'ko' => ['banmal', 'jondaenmal'],
        'nl' => ['jij', 'u'],
        'no' => ['du', 'De'],
        'pl' => ['ty', 'Pan/Pani'],
        'pt' => ['você/tu', 'o senhor/a senhora'],
        'ro' => ['tu', 'dumneavoastră'],
        'ru' => ['ты', 'вы'],
        'sv' => ['du', 'Ni'],
        'tr' => ['sen', 'siz'],
        'uk' => ['ти', 'ви'],
        'vi' => ['bạn', 'quý vị'],
        'zh' => ['你', '您'],
    ];

    /**
     * Whether the AI text generation action can be used for translating pages in this context.
     *
     * @param context_module $context
     * @return bool
     */
    public static function is_available(context_module $context): bool {
        if (!class_exists('\core_ai\manager') || !class_exists('\core_ai\aiactions\generate_text')) {
            return false;
        }
        if (!has_any_capability(['mod/icontent:edit', 'mod/icontent:manage'], $context)) {
            return false;
        }
        $manager = \core\di::get(\core_ai\manager::class);
        $actionclass = \core_ai\aiactions\generate_text::class;
        if (!$manager->is_action_available($actionclass)) {
            return false;
        }
        if (method_exists($manager, 'is_action_enabled_in_context')) {
            return $manager->is_action_enabled_in_context($context, $actionclass);
        }
        return true;
    }

    /**
     * Whether the user still has to accept the site AI usage policy.
     *
     * @param int $userid
     * @return bool
     */
    public static function policy_acceptance_required(int $userid): bool {
        return !\core_ai\manager::get_user_policy_status($userid);
    }

    /**
     * Informal and formal forms of address for a language, if known.
     *
     * @param string $langcode Moodle language code, e.g. "es" or "es_mx".
     * @return string[] Informal and formal examples, or an empty array.
     */
    public static function register_examples(string $langcode): array {
        $base = strtolower(preg_split('/[_-]/', $langcode)[0]);
        if ($base === 'nb' || $base === 'nn') {
            $base = 'no';
        }
        return self::REGISTER_EXAMPLES[$base] ?? [];
    }

    /**
     * Prompt rule describing how the translation should address the reader.
     *
     * @param string $register One of the REGISTER_* constants.
     * @param string $langname Target language name in English.
     * @param string $langcode Target language code.
     * @return string Empty when the AI should decide.
     */
    public static function register_instruction(string $register, string $langname, string $langcode): string {
        if ($register !== self::REGISTER_INFORMAL && $register !== self::REGISTER_FORMAL) {
            return '';
        }
        $examples = self::register_examples($langcode);
        $index = $register === self::REGISTER_INFORMAL ? 0 : 1;
        $form = $examples ? '"' . $examples[$index] . '"' : "the {$register} form of address in {$langname}";
        return "Address the reader {$register}ly, using {$form}, and use it consistently throughout.";
    }

    /**
     * Build the prompt sent to the AI provider.
     *
     * @param string $html Page HTML to translate.
     * @param string $langname Target language name in English, e.g. "Spanish".
     * @param string $langcode Target language code, e.g. "es".
     * @param string $instructions Optional extra instructions from the teacher.
     * @param string $register One of the REGISTER_* constants.
     * @return string
     */
    public static function build_prompt(
        string $html,
        string $langname,
        string $langcode,
        string $instructions = '',
        string $register = self::REGISTER_NONE
    ): string {
        $prompt = "You are a professional translator. Translate the HTML below from English into {$langname} ({$langcode}).\n"
            . "Rules:\n"
            . "- Return HTML, not plain text and not markdown, and return everything on a single line.\n"
            . "- Keep every HTML tag, attribute, URL, image and link exactly as it is, including @@PLUGINFILE@@ URLs. "
            . "Translate only the visible text and alt or title text.\n"
            . "- Keep bulleted and numbered lists as <ul> and <ol> lists with one <li> per item.\n"
            . "- Translate every sentence. Do not add, remove or summarise anything.\n"
            . "- Produce only the translated HTML, with no explanations, notes or code fences.\n";
        $registerrule = self::register_instruction($register, $langname, $langcode);
        if ($registerrule !== '') {
            $prompt .= "- " . $registerrule . "\n";
        }
        $instructions = trim($instructions);
        if ($instructions !== '') {
            $prompt .= "- " . $instructions . "\n";
        }
        return $prompt . "\nHTML to translate:\n" . $html;
    }

    /**
     * Build the prompt used to translate a page title.
     *
     * @param string $title Plain text page title.
     * @param string $langname Target language name in English.
     * @param string $langcode Target language code.
     * @param string $instructions Optional extra instructions from the teacher.
     * @return string
     */
    public static function build_title_prompt(
        string $title,
        string $langname,
        string $langcode,
        string $instructions = ''
    ): string {
        $prompt = "You are a professional translator. Translate the page title below from English into {$langname} ({$langcode}).\n"
            . "Rules:\n"
            . "- Return only the translated title as plain text on a single line, with no quotation marks, "
            . "explanations or markdown.\n"
            . "- Keep numbers, punctuation, product names and anything in brackets as they are.\n";
        $instructions = trim($instructions);
        if ($instructions !== '') {
            $prompt .= "- " . $instructions . "\n";
        }
        return $prompt . "\nTitle to translate:\n" . $title;
    }

    /**
     * Tidy a translated title returned by the AI provider.
     *
     * @param string $response
     * @return string Empty when nothing usable was returned.
     */
    public static function clean_title_response(string $response): string {
        $text = trim(html_entity_decode(strip_tags($response), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $text = trim(preg_split('/\r?\n/', $text)[0]);
        $text = trim(preg_replace('/^#+\s*/', '', str_replace('**', '', $text)));
        return trim($text, " \t\"'“”«»");
    }

    /**
     * Combine the original title and its translation in the same order as the page content.
     *
     * @param string $original
     * @param string $translation
     * @param string $position One of the POSITION_* constants.
     * @return string At most 255 characters, the size of the title column.
     */
    public static function merge_title(string $original, string $translation, string $position): string {
        $parts = $position === self::POSITION_BELOW ? [$original, $translation] : [$translation, $original];
        return \core_text::substr(implode(' / ', $parts), 0, 255);
    }

    /**
     * Send one prompt to the AI provider.
     *
     * @param context_module $context
     * @param string $prompt
     * @return array Generated text (empty on failure), model used and error message.
     */
    private static function generate(context_module $context, string $prompt): array {
        global $USER;
        $action = new \core_ai\aiactions\generate_text(
            contextid: $context->id,
            userid: (int)$USER->id,
            prompttext: $prompt,
        );
        $response = \core\di::get(\core_ai\manager::class)->process_action($action);
        if (!$response->get_success()) {
            return ['', (string)$response->get_model_used(), trim($response->get_error() . ' ' . $response->get_errormessage())];
        }
        return [(string)($response->get_response_data()['generatedcontent'] ?? ''), (string)$response->get_model_used(), ''];
    }

    /**
     * Tidy the text returned by the AI provider so it can be stored as page HTML.
     *
     * @param string $response
     * @return string Empty when nothing usable was returned.
     */
    public static function clean_response(string $response): string {
        $text = trim($response);
        // Models sometimes wrap their answer in a markdown code fence despite instructions.
        if (preg_match('/^\x60{3}[a-z]*\s*(.*?)\s*\x60{3}$/is', $text, $matches)) {
            $text = trim($matches[1]);
        }
        if ($text === '') {
            return '';
        }
        if (!preg_match('/<[a-z][^>]*>/i', $text)) {
            $paragraphs = preg_split('/(\r?\n\s*){2,}/', $text);
            $html = '';
            foreach ($paragraphs as $paragraph) {
                $paragraph = trim($paragraph);
                if ($paragraph !== '') {
                    $html .= '<p>' . preg_replace('/\r?\n/', '<br>', s($paragraph)) . '</p>';
                }
            }
            return $html;
        }
        return $text;
    }

    /**
     * Whether the page content already contains a translation into the given language.
     *
     * @param string $html
     * @param string $langcode
     * @return bool
     */
    public static function has_translation(string $html, string $langcode): bool {
        $pattern = '/<div\b(?=[^>]*\bclass="[^"]*\b' . preg_quote(self::WRAPPER_CLASS, '/') . '\b[^"]*")'
            . '(?=[^>]*\blang="' . preg_quote($langcode, '/') . '")[^>]*>/i';
        return (bool)preg_match($pattern, $html);
    }

    /**
     * Combine the original content and its translation.
     *
     * @param string $original
     * @param string $translation Cleaned translation HTML.
     * @param string $langcode
     * @param string $position One of the POSITION_* constants.
     * @param bool $separator Add a horizontal line between the two versions.
     * @return string
     */
    public static function merge(
        string $original,
        string $translation,
        string $langcode,
        string $position,
        bool $separator
    ): string {
        $wrapped = \html_writer::div($translation, self::WRAPPER_CLASS, ['lang' => $langcode]);
        $parts = $position === self::POSITION_BELOW ? [$original, $wrapped] : [$wrapped, $original];
        return implode($separator ? '<hr>' : '', $parts);
    }

    /**
     * Translate one page and save the result.
     *
     * @param stdClass $page Record from icontent_pages.
     * @param stdClass $icontent Activity record.
     * @param context_module $context
     * @param stdClass $options Object with langcode, langname, register, instructions, position, separator
     *     and translatetitle.
     * @return stdClass Object with status (translated, skipped or failed), model and error.
     */
    public static function translate_page(
        stdClass $page,
        stdClass $icontent,
        context_module $context,
        stdClass $options
    ): stdClass {
        global $DB;

        $result = (object)['status' => 'skipped', 'model' => '', 'error' => ''];
        $original = (string)$page->pageicontent;
        if (trim(strip_tags($original, '<img><video><audio><iframe>')) === '') {
            $result->error = get_string('translateskippedempty', 'mod_icontent');
            return $result;
        }
        if (self::has_translation($original, $options->langcode)) {
            $result->error = get_string('translateskippedexisting', 'mod_icontent', $options->langname);
            return $result;
        }

        [$generated, $result->model, $error] = self::generate($context, self::build_prompt(
            $original,
            $options->langname,
            $options->langcode,
            $options->instructions,
            $options->register ?? self::REGISTER_NONE
        ));
        $translation = self::clean_response($generated);
        if ($translation === '') {
            $result->status = 'failed';
            $result->error = $error !== '' ? $error : get_string('translateemptyresponse', 'mod_icontent');
            return $result;
        }

        $record = (object)[
            'id' => $page->id,
            'pageicontent' => self::merge(
                $original,
                $translation,
                $options->langcode,
                $options->position,
                (bool)$options->separator
            ),
            'pageicontentformat' => FORMAT_HTML,
            'timemodified' => time(),
        ];

        // The title is translated before anything is saved, so a failure leaves the page untouched for a clean retry.
        if (!empty($options->translatetitle) && trim((string)$page->title) !== '') {
            [$generated, , $error] = self::generate($context, self::build_title_prompt(
                (string)$page->title,
                $options->langname,
                $options->langcode,
                $options->instructions
            ));
            $title = self::clean_title_response($generated);
            if ($title === '') {
                $result->status = 'failed';
                $result->error = get_string('translatetitlefailed', 'mod_icontent', $error);
                return $result;
            }
            $record->title = self::merge_title((string)$page->title, $title, $options->position);
        }

        $DB->update_record('icontent_pages', $record);
        $updated = $DB->get_record('icontent_pages', ['id' => $page->id], '*', MUST_EXIST);
        \mod_icontent\event\page_updated::create_from_page($icontent, $context, $updated)->trigger();
        $result->status = 'translated';
        return $result;
    }
}
