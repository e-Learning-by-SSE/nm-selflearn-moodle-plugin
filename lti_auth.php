<?php
/**
 * SelfLearn integration for Moodle.
 * LTI 1.3 authentication endpoint for SelfLearn activities: SelfLearn sends the browser here
 * during the login started by view.php (counterpart of mod/lti/auth.php for External tools).
 *
 * @package   selflearn
 * @copyright 2026 University of Hildesheim, Software Systems Engineering
 * @license   Apache License 2.0 (http://www.apache.org/licenses/LICENSE-2.0)
 */
require_once(__DIR__ . '/../../config.php');

use mod_selflearn\local\lti_launch;

$request = [];
foreach (['scope', 'response_type', 'client_id', 'login_hint', 'lti_message_hint', 'state',
        'response_mode', 'nonce', 'prompt'] as $name) {
    $request[$name] = optional_param($name, '', PARAM_TEXT);
}
$request['redirect_uri'] = optional_param('redirect_uri', '', PARAM_URL);

echo lti_launch::auth_response($request);
