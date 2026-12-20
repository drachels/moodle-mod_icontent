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
 * Grade an iContent assignment submission.
 *
 * @package    mod_icontent
 * @copyright  2026 AL Rachels
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/gradelib.php');

$id = required_param('id', PARAM_INT);
$submissionid = required_param('submissionid', PARAM_INT);

$cm = get_coursemodule_from_id('icontent', $id, 0, false, MUST_EXIST);
$course = $DB->get_record('course', ['id' => $cm->course], '*', MUST_EXIST);
$icontent = $DB->get_record('icontent', ['id' => $cm->instance], '*', MUST_EXIST);
require_login($course, false, $cm);

$context = context_module::instance($cm->id);
require_capability('mod/icontent:grade', $context);
if (empty($icontent->assignmentmode)) {
    throw new invalid_parameter_exception('This activity is not configured for submissions');
}

$submission = \mod_icontent\local\assignment::get_submission((int)$icontent->id, $submissionid);
if (!$submission) {
    throw new invalid_parameter_exception('Invalid submission');
}
if (
    !\mod_icontent\local\assignment::can_view_submission(
        $submission,
        $icontent,
        $cm,
        $context,
        (int)$USER->id
    )
) {
    throw new required_capability_exception($context, 'mod/icontent:grade', 'nopermissions', '');
}
if ($submission->status === \mod_icontent\local\assignment::STATUS_DRAFT) {
    throw new moodle_exception('submissionnotready', 'mod_icontent');
}

$scalegrade = (int)$icontent->grade < 0;
$maximumgrade = (int)$icontent->grade;
$minimumgrade = 0;
$step = '0.01';
if ($scalegrade) {
    $scale = $DB->get_field('scale', 'scale', ['id' => abs((int)$icontent->grade)], MUST_EXIST);
    $maximumgrade = count(explode(',', $scale));
    $minimumgrade = 1;
    $step = '1';
}
if ($maximumgrade <= 0) {
    throw new moodle_exception('gradeitemdisabled', 'mod_icontent');
}

$users = [];
if ($submission->groupid) {
    $members = get_enrolled_users($context, 'mod/icontent:submit', (int)$submission->groupid, 'u.*');
    foreach ($members as $member) {
        $users[(int)$member->id] = $member;
    }
} else {
    $users[(int)$submission->userid] = $DB->get_record('user', ['id' => $submission->userid], '*', MUST_EXIST);
}
if (!$users) {
    throw new moodle_exception('gradeassignmentnomembers', 'icontent');
}
$reviewparticipation = !empty($icontent->participationgrading) && !empty($submission->groupid);
$gradeitem = grade_item::fetch([
    'courseid' => $course->id,
    'itemtype' => 'mod',
    'itemmodule' => 'icontent',
    'iteminstance' => $icontent->id,
    'itemnumber' => 0,
]);
$existinggrades = $gradeitem ? grade_grade::fetch_all(['itemid' => $gradeitem->id]) : [];
$gradingcontroller = \mod_icontent\local\assignment::get_grading_controller($context);
$gradinginstance = \mod_icontent\local\assignment::prepare_grading_instance(
    $context,
    $icontent,
    $submission,
    (int)$USER->id,
    optional_param('advancedgradinginstanceid', 0, PARAM_INT)
);

if (!$gradinginstance && data_submitted()) {
    require_sesskey();
    $rawgrade = required_param('grade', PARAM_RAW_TRIMMED);
    $feedback = optional_param('feedback', '', PARAM_TEXT);
    $selected = optional_param_array('individual', [], PARAM_BOOL);
    $individualgrades = optional_param_array('individualgrade', [], PARAM_RAW_TRIMMED);
    if ((!$reviewparticipation && ($selected || $individualgrades)) || array_diff(array_keys($selected), array_keys($users))) {
        throw new invalid_parameter_exception('Individual grading is not permitted for this request');
    }
    $overrides = [];
    foreach ($selected as $userid => $enabled) {
        if ($enabled) {
            $overrides[$userid] = $individualgrades[$userid] ?? '';
        }
    }
    $grades = \mod_icontent\local\assignment::build_member_grades(
        array_keys($users),
        $rawgrade,
        $overrides,
        $maximumgrade,
        $scalegrade,
        (int)$USER->id
    );
    if ($gradeitem && $gradeitem->is_locked()) {
        throw new moodle_exception('assignmentgradelocked', 'icontent');
    }
    foreach ($existinggrades ?: [] as $existinggrade) {
        if (isset($users[$existinggrade->userid]) && ($existinggrade->is_locked() || $existinggrade->is_overridden())) {
            throw new moodle_exception('assignmentgradelocked', 'icontent');
        }
    }
    $transaction = $DB->start_delegated_transaction();
    $graderesult = grade_update(
        'mod/icontent',
        (int)$course->id,
        'mod',
        'icontent',
        (int)$icontent->id,
        0,
        $grades
    );
    if ($graderesult !== GRADE_UPDATE_OK) {
        throw new moodle_exception('gradeupdatefailed', 'icontent');
    }

    $submission->status = \mod_icontent\local\assignment::STATUS_GRADED;
    $submission->grade = (float)$rawgrade;
    $submission->feedback = $feedback;
    $submission->feedbackformat = FORMAT_PLAIN;
    $submission->grader = (int)$USER->id;
    $submission->timegraded = time();
    $submission->timemodified = time();
    $DB->update_record('icontent_submissions', $submission);
    $transaction->allow_commit();

    redirect(
        new moodle_url('/mod/icontent/submissions.php', ['id' => $cm->id]),
        get_string('submissiongraded', 'icontent')
    );
}

$PAGE->set_url('/mod/icontent/grade_submission.php', ['id' => $cm->id, 'submissionid' => $submissionid]);
$PAGE->set_title($icontent->name);
$PAGE->set_heading($course->fullname);

if ($gradinginstance) {
    $gradesbyuser = [];
    foreach ($existinggrades ?: [] as $existinggrade) {
        $gradesbyuser[$existinggrade->userid] = $existinggrade;
    }
    $gradeform = new \mod_icontent\form\submission_grade($PAGE->url, [
        'id' => $cm->id,
        'submissionid' => $submissionid,
        'submission' => $submission,
        'gradinginstance' => $gradinginstance,
        'users' => $users,
        'reviewparticipation' => $reviewparticipation,
        'contributions' => $reviewparticipation
            ? \mod_icontent\local\assignment::get_contributions($submission, $context) : null,
        'existinggrades' => $gradesbyuser,
    ]);
    if ($gradedata = $gradeform->get_data()) {
        $rawgrade = \mod_icontent\local\assignment::grade_from_rubric(
            $gradinginstance,
            (array)$gradedata->advancedgrading,
            $submissionid,
            $scalegrade
        );
        $selected = [];
        $individualgrades = [];
        if ($reviewparticipation) {
            foreach ($users as $userid => $unused) {
                $flag = 'individual_' . $userid;
                if (!empty($gradedata->$flag)) {
                    $selected[$userid] = 1;
                    $field = 'individualgrade_' . $userid;
                    $individualgrades[$userid] = $gradedata->$field ?? '';
                }
            }
        }
        $overrides = [];
        foreach ($selected as $userid => $enabled) {
            if ($enabled) {
                $overrides[$userid] = $individualgrades[$userid] ?? '';
            }
        }
        $grades = \mod_icontent\local\assignment::build_member_grades(
            array_keys($users),
            $rawgrade,
            $overrides,
            $maximumgrade,
            $scalegrade,
            (int)$USER->id
        );
        if ($gradeitem && $gradeitem->is_locked()) {
            throw new moodle_exception('assignmentgradelocked', 'icontent');
        }
        foreach ($existinggrades ?: [] as $existinggrade) {
            if (isset($users[$existinggrade->userid]) && ($existinggrade->is_locked() || $existinggrade->is_overridden())) {
                throw new moodle_exception('assignmentgradelocked', 'icontent');
            }
        }
        $transaction = $DB->start_delegated_transaction();
        $graderesult = grade_update(
            'mod/icontent',
            (int)$course->id,
            'mod',
            'icontent',
            (int)$icontent->id,
            0,
            $grades
        );
        if ($graderesult !== GRADE_UPDATE_OK) {
            throw new moodle_exception('gradeupdatefailed', 'icontent');
        }
        $submission->status = \mod_icontent\local\assignment::STATUS_GRADED;
        $submission->grade = (float)$rawgrade;
        $submission->feedback = $gradedata->feedback ?? '';
        $submission->feedbackformat = FORMAT_PLAIN;
        $submission->grader = (int)$USER->id;
        $submission->timegraded = time();
        $submission->timemodified = time();
        $DB->update_record('icontent_submissions', $submission);
        $transaction->allow_commit();
        redirect(
            new moodle_url('/mod/icontent/submissions.php', ['id' => $cm->id]),
            get_string('submissiongraded', 'icontent')
        );
    }
    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('gradeassignment', 'icontent'));
    echo html_writer::link(
        new moodle_url('/mod/icontent/manage_submission.php', ['id' => $cm->id, 'submissionid' => $submissionid]),
        get_string('managesubmission', 'icontent'),
        ['class' => 'btn btn-secondary mb-3']
    );
    echo html_writer::link(
        new moodle_url('/mod/icontent/view.php', ['id' => $cm->id, 'submissionid' => $submissionid]),
        get_string('viewassignmentpages', 'icontent'),
        ['class' => 'btn btn-secondary mb-3']
    );
    $gradeform->display();
    echo $OUTPUT->footer();
    exit;
}

$form = html_writer::start_tag('form', [
    'method' => 'post',
    'action' => (new moodle_url('/mod/icontent/grade_submission.php'))->out(false),
]);
$form .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'id', 'value' => $cm->id]);
$form .= html_writer::empty_tag('input', [
    'type' => 'hidden',
    'name' => 'submissionid',
    'value' => $submissionid,
]);
$form .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
$form .= html_writer::tag('label', get_string('gradeoutof', 'icontent', $maximumgrade), ['for' => 'id_grade']);
$form .= html_writer::empty_tag('input', [
    'type' => 'number',
    'id' => 'id_grade',
    'name' => 'grade',
    'min' => $minimumgrade,
    'max' => $maximumgrade,
    'step' => $step,
    'value' => $submission->grade === null ? '' : format_float((float)$submission->grade, 5, false),
    'required' => 'required',
    'class' => 'form-control',
]);
if ($reviewparticipation) {
    $contributions = \mod_icontent\local\assignment::get_contributions($submission, $context);
    $form .= html_writer::tag('h3', get_string('participationgrading', 'icontent'));
    $form .= html_writer::tag('p', get_string(
        $contributions === null ? 'contributionlogunavailable' : 'contributionreviewnotice',
        'icontent'
    ));
    $gradesbyuser = [];
    foreach ($existinggrades ?: [] as $existinggrade) {
        $gradesbyuser[$existinggrade->userid] = $existinggrade;
    }
    $table = new html_table();
    $table->head = [
        get_string('fullname'),
        get_string('loggedpagechanges', 'icontent'),
        get_string('useindividualgrade', 'icontent'),
        get_string('individualgrade', 'icontent'),
    ];
    foreach ($users as $userid => $member) {
        $existinggrade = $gradesbyuser[$userid]->rawgrade ?? null;
        $hasoverride = $submission->grade !== null && $existinggrade !== null &&
            grade_floats_different((float)$existinggrade, (float)$submission->grade);
        $flagged = $submission->grade === null && $contributions !== null && empty($contributions[$userid]);
        $checkboxattrs = [
            'type' => 'checkbox',
            'id' => 'id_individual_' . $userid,
            'name' => 'individual[' . $userid . ']',
            'value' => 1,
        ];
        if ($hasoverride || $flagged) {
            $checkboxattrs['checked'] = 'checked';
        }
        $checkbox = html_writer::empty_tag('input', $checkboxattrs);
        $checkbox .= html_writer::tag('label', get_string('useindividualgrade', 'icontent'), [
            'for' => 'id_individual_' . $userid,
            'class' => 'sr-only',
        ]);
        $input = html_writer::tag('label', get_string('individualgrade', 'icontent'), [
            'for' => 'id_individualgrade_' . $userid,
            'class' => 'sr-only',
        ]);
        $input .= html_writer::empty_tag('input', [
            'type' => 'number',
            'id' => 'id_individualgrade_' . $userid,
            'name' => 'individualgrade[' . $userid . ']',
            'min' => $minimumgrade,
            'max' => $maximumgrade,
            'step' => $step,
            'value' => $hasoverride ? format_float((float)$existinggrade, 5, false) : '',
            'class' => 'form-control',
        ]);
        $table->data[] = [
            s(fullname($member)),
            $contributions === null ? get_string('notavailable') : (string)($contributions[$userid] ?? 0),
            $checkbox,
            $input,
        ];
    }
    $form .= html_writer::table($table);
}
$form .= html_writer::tag('label', get_string('feedback', 'icontent'), ['for' => 'id_feedback']);
$form .= html_writer::tag(
    'textarea',
    s((string)$submission->feedback),
    ['id' => 'id_feedback', 'name' => 'feedback', 'rows' => 6, 'class' => 'form-control']
);
$form .= html_writer::tag('button', get_string('savechanges'), ['type' => 'submit', 'class' => 'btn btn-primary']);
$form .= html_writer::end_tag('form');

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('gradeassignment', 'icontent'));
if ($gradingcontroller && !$gradingcontroller->is_form_available()) {
    echo $OUTPUT->notification(get_string('rubricnotready', 'icontent'), 'warning');
    echo $OUTPUT->single_button(
        $gradingcontroller->get_editor_url($PAGE->url),
        get_string('definerubric', 'icontent')
    );
}
echo html_writer::link(
    new moodle_url('/mod/icontent/manage_submission.php', ['id' => $cm->id, 'submissionid' => $submissionid]),
    get_string('managesubmission', 'icontent'),
    ['class' => 'btn btn-secondary mb-3']
);
echo html_writer::link(
    new moodle_url('/mod/icontent/view.php', ['id' => $cm->id, 'submissionid' => $submissionid]),
    get_string('viewassignmentpages', 'icontent'),
    ['class' => 'btn btn-secondary mb-3']
);
echo $form;
echo $OUTPUT->footer();
