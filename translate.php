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
 * Translate one or all icontent pages with the Moodle AI subsystem.
 *
 * @package    mod_icontent
 * @copyright  2026 AL Rachels
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mod_icontent\local\icontent_info;
use mod_icontent\local\page_translator;

require(dirname(__FILE__) . '/../../config.php');
require_once(dirname(__FILE__) . '/locallib.php');

$id = required_param('id', PARAM_INT); // Course Module ID.
$pageid = optional_param('pageid', 0, PARAM_INT);

$cm = get_coursemodule_from_id('icontent', $id, 0, false, MUST_EXIST);
$course = $DB->get_record('course', ['id' => $cm->course], '*', MUST_EXIST);
$icontent = $DB->get_record('icontent', ['id' => $cm->instance], '*', MUST_EXIST);

require_login($course, false, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/icontent:edit', $context);

$page = null;
if ($pageid) {
    // Only teacher-authored pages are translated; assignment submission pages belong to students.
    $page = $DB->get_record('icontent_pages', [
        'id' => $pageid,
        'icontentid' => $icontent->id,
        'cmid' => $cm->id,
        'submissionid' => 0,
    ], '*', MUST_EXIST);
}

$returnurl = new moodle_url('/mod/icontent/view.php', ['id' => $cm->id] + ($page ? ['pageid' => $page->id] : []));
$PAGE->set_url('/mod/icontent/translate.php', ['id' => $cm->id, 'pageid' => $pageid]);
$PAGE->set_title(format_string($icontent->name));
$PAGE->set_heading(format_string($course->fullname));

if (!page_translator::is_available($context)) {
    throw new moodle_exception('translateunavailable', 'mod_icontent', $returnurl);
}

$policyrequired = page_translator::policy_acceptance_required((int)$USER->id);
$form = new \mod_icontent\form\page_translate(null, [
    'cmid' => $cm->id,
    'pageid' => $pageid,
    'pagetitle' => $page ? format_string($page->title) : '',
    'policyrequired' => $policyrequired,
]);

if ($form->is_cancelled()) {
    redirect($returnurl);
}

$data = $form->get_data();
if (!$data) {
    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('translatepages', 'mod_icontent'));
    $form->display();
    echo $OUTPUT->footer();
    exit;
}

if ($policyrequired) {
    \core_ai\manager::user_policy_accepted((int)$USER->id, $context->id);
}

$options = (object)[
    'langcode' => $data->langcode,
    'langname' => get_string_manager()->get_list_of_languages('en')[$data->langcode] ?? $data->langcode,
    'register' => $data->register,
    'instructions' => (string)$data->instructions,
    'position' => $data->position === page_translator::POSITION_BELOW
        ? page_translator::POSITION_BELOW : page_translator::POSITION_ABOVE,
    'separator' => !empty($data->separator),
    'translatetitle' => !empty($data->translatetitle),
];

if ($page && $data->scope === 'page') {
    $pages = [$page];
} else {
    $pages = array_values($DB->get_records('icontent_pages', [
        'icontentid' => $icontent->id,
        'cmid' => $cm->id,
        'submissionid' => 0,
    ], 'pagenum, id'));
}

core_php_time_limit::raise();

if (count($pages) === 1) {
    $result = page_translator::translate_page($pages[0], $icontent, $context, $options);
    icontent_info::icontent_preload_pages($icontent, 0);
    $url = new moodle_url('/mod/icontent/view.php', ['id' => $cm->id, 'pageid' => $pages[0]->id]);
    if ($result->status === 'translated') {
        redirect($url, get_string('translatedone', 'mod_icontent', $result), null, \core\output\notification::NOTIFY_SUCCESS);
    }
    redirect($url, $result->error, null, $result->status === 'failed'
        ? \core\output\notification::NOTIFY_ERROR : \core\output\notification::NOTIFY_WARNING);
}

// Translating every page can take minutes, so report progress as each page finishes
// and release the session so the teacher can keep using Moodle meanwhile.
\core\session\manager::write_close();
echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('translatepages', 'mod_icontent'));
$counts = ['translated' => 0, 'skipped' => 0, 'failed' => 0];
foreach ($pages as $index => $current) {
    $result = page_translator::translate_page($current, $icontent, $context, $options);
    $counts[$result->status]++;
    $a = (object)[
        'num' => $index + 1,
        'total' => count($pages),
        'title' => format_string($current->title),
        'model' => $result->model,
        'error' => $result->error,
    ];
    if ($result->status === 'translated') {
        echo $OUTPUT->notification(get_string('translateprogressdone', 'mod_icontent', $a), 'success', false);
    } else {
        echo $OUTPUT->notification(
            get_string('translateprogress' . $result->status, 'mod_icontent', $a),
            $result->status === 'failed' ? 'error' : 'warning',
            false
        );
    }
    flush();
}
icontent_info::icontent_preload_pages($icontent, 0);
echo $OUTPUT->notification(get_string('translatesummary', 'mod_icontent', (object)$counts), 'info', false);
echo $OUTPUT->continue_button(new moodle_url('/mod/icontent/view.php', ['id' => $cm->id]));
echo $OUTPUT->footer();
