<?php
require_once('../../config.php');
require_once('lib.php');
global $DB;

use mod_selflearn\local\lti_launch;

// ID of the activity
$id = required_param('id', PARAM_INT);
// ID -> Activity data
$cm = get_coursemodule_from_id('selflearn', $id, 0, false, MUST_EXIST);
$course = $DB->get_record('course', ['id' => $cm->course], '*', MUST_EXIST);
require_login($course, true, $cm);
$activity_data = $DB->get_record('selflearn', array('id' => $cm->instance), '*', MUST_EXIST);

// Sign the user into SelfLearn via LTI 1.3 if the SelfLearn tool is registered
$tool = lti_launch::find_tool();
if ($tool && !isguestuser()) {
    echo lti_launch::login_form($tool, $cm, $activity_data);
    die();
}

// Otherwise open the SelfLearn course, the user has to log in there
redirect($activity_data->url);
