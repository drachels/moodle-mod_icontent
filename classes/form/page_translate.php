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

namespace mod_icontent\form;

use mod_icontent\local\page_translator;

defined('MOODLE_INTERNAL') || die;

require_once($CFG->libdir . '/formslib.php');

/**
 * Options form for translating content pages with AI.
 *
 * @package    mod_icontent
 * @copyright  2026 AL Rachels
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class page_translate extends \moodleform {
    /**
     * Define form elements.
     */
    public function definition() {
        $mform = $this->_form;
        $pageid = (int)$this->_customdata['pageid'];

        $mform->addElement('hidden', 'id', (int)$this->_customdata['cmid']);
        $mform->setType('id', PARAM_INT);
        $mform->addElement('hidden', 'pageid', $pageid);
        $mform->setType('pageid', PARAM_INT);

        $scopes = ['all' => get_string('translatescopeall', 'mod_icontent')];
        if ($pageid) {
            $scopes = ['page' => get_string('translatescopepage', 'mod_icontent', $this->_customdata['pagetitle'])] + $scopes;
        }
        $mform->addElement('select', 'scope', get_string('translatescope', 'mod_icontent'), $scopes);
        $mform->setDefault('scope', $pageid ? 'page' : 'all');

        $languages = get_string_manager()->get_list_of_languages();
        \core_collator::asort($languages);
        $mform->addElement('select', 'langcode', get_string('translatelanguage', 'mod_icontent'), $languages);
        $mform->setDefault('langcode', 'es');

        // There is deliberately no default: the teacher must choose the form of address on every run.
        $mform->addElement(
            'select',
            'register',
            get_string('translateregister', 'mod_icontent'),
            self::register_options('es')
        );
        $mform->addHelpButton('register', 'translateregister', 'mod_icontent');
        $mform->addRule('register', get_string('required'), 'required', null, 'client');
        $this->add_register_label_updater();

        $mform->addElement('text', 'instructions', get_string('translateinstructions', 'mod_icontent'), ['size' => 60]);
        $mform->setType('instructions', PARAM_TEXT);
        $mform->addHelpButton('instructions', 'translateinstructions', 'mod_icontent');

        $mform->addElement('select', 'position', get_string('translateposition', 'mod_icontent'), [
            page_translator::POSITION_ABOVE => get_string('translatepositionabove', 'mod_icontent'),
            page_translator::POSITION_BELOW => get_string('translatepositionbelow', 'mod_icontent'),
        ]);
        $mform->setDefault('position', page_translator::POSITION_ABOVE);

        $mform->addElement('advcheckbox', 'separator', get_string('translateseparator', 'mod_icontent'));
        $mform->setDefault('separator', 1);

        $mform->addElement('advcheckbox', 'translatetitle', get_string('translatetitle', 'mod_icontent'));
        $mform->addHelpButton('translatetitle', 'translatetitle', 'mod_icontent');
        $mform->setDefault('translatetitle', 0);

        if (!empty($this->_customdata['policyrequired'])) {
            $mform->addElement('static', 'aipolicy', '', get_string('userpolicy', 'core_ai'));
            $mform->addElement('checkbox', 'acceptpolicy', get_string('translateacceptpolicy', 'mod_icontent'));
            $mform->addRule('acceptpolicy', get_string('required'), 'required', null, 'client');
        }

        $mform->addElement('static', 'translatenote', '', get_string('translatenote', 'mod_icontent'));
        $this->add_action_buttons(true, get_string('translate', 'mod_icontent'));
    }

    /**
     * Validate the submitted options.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        if (!array_key_exists($data['langcode'] ?? '', get_string_manager()->get_list_of_languages())) {
            $errors['langcode'] = get_string('invaliddata', 'error');
        }
        $registers = [page_translator::REGISTER_INFORMAL, page_translator::REGISTER_FORMAL, page_translator::REGISTER_NONE];
        if (!in_array($data['register'] ?? '', $registers, true)) {
            $errors['register'] = get_string('required');
        }
        if (!empty($this->_customdata['policyrequired']) && empty($data['acceptpolicy'])) {
            $errors['acceptpolicy'] = get_string('required');
        }
        return $errors;
    }

    /**
     * Form of address choices, labelled with the pronouns used in the given language.
     *
     * @param string $langcode
     * @return string[]
     */
    public static function register_options(string $langcode): array {
        $examples = page_translator::register_examples($langcode);
        return [
            '' => get_string('choosedots'),
            page_translator::REGISTER_INFORMAL => $examples
                ? get_string('translateregisterinformalexample', 'mod_icontent', $examples[0])
                : get_string('translateregisterinformal', 'mod_icontent'),
            page_translator::REGISTER_FORMAL => $examples
                ? get_string('translateregisterformalexample', 'mod_icontent', $examples[1])
                : get_string('translateregisterformal', 'mod_icontent'),
            page_translator::REGISTER_NONE => get_string('translateregisternone', 'mod_icontent'),
        ];
    }

    /**
     * Relabel the form of address choices and ask again whenever the target language changes.
     */
    private function add_register_label_updater(): void {
        global $PAGE;
        $labels = [];
        foreach (array_keys(get_string_manager()->get_list_of_languages()) as $code) {
            if (page_translator::register_examples($code)) {
                $labels[$code] = self::register_options($code);
            }
        }
        $labels[''] = self::register_options('');
        $js = 'const labels = ' . json_encode($labels) . ';'
            . 'const language = document.querySelector("#' . $this->_form->getAttribute('id') . ' select[name=langcode]");'
            . 'const register = language && language.form.querySelector("select[name=register]");'
            . 'if (register) {'
            . '    const relabel = () => {'
            . '        const options = labels[language.value] || labels[""];'
            . '        Array.from(register.options).forEach((option) => { option.text = options[option.value]; });'
            . '    };'
            . '    relabel();'
            . '    language.addEventListener("change", () => { relabel(); register.value = ""; });'
            . '}';
        $PAGE->requires->js_amd_inline($js);
    }
}
