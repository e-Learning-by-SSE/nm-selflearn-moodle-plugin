<?php
/**
 * SelfLearn integration for Moodle.
 * Opens SelfLearn activities via LTI 1.3, so users are signed into SelfLearn with their Moodle account.
 *
 * Moodle's mod/lti/auth.php only launches External tool activities, therefore this plugin answers
 * SelfLearn's authentication request itself (see lti_auth.php). The launch is signed with Moodle's
 * LTI platform key and uses the SelfLearn tool registration (client ID from the plugin settings).
 *
 * @package   selflearn
 * @copyright 2026 University of Hildesheim, Software Systems Engineering
 * @license   Apache License 2.0 (http://www.apache.org/licenses/LICENSE-2.0)
 */
namespace mod_selflearn\local;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/lti/locallib.php');

class lti_launch {
    /** Marks login requests of this plugin, SelfLearn then sends the browser to lti_auth.php. */
    public const HINT_SOURCE = 'mod_selflearn';
    private const SESSION_PREFIX = 'selflearnlaunch_';

    /**
     * The LTI 1.3 tool registered for SelfLearn, found by the client ID in the plugin settings.
     * @return \stdClass|null The lti_types record, null if not configured.
     */
    public static function find_tool(): ?\stdClass {
        global $DB;

        $clientid = trim((string) get_config('mod_selflearn', 'selflearn_lti_clientid'));
        if ($clientid === '') {
            return null;
        }
        $tool = $DB->get_record('lti_types', [
            'clientid' => $clientid,
            'ltiversion' => LTI_VERSION_1P3,
            'state' => LTI_TOOL_STATE_CONFIGURED,
        ]);
        return $tool ?: null;
    }

    /**
     * Step 1: starts the LTI 1.3 login at SelfLearn (third-party initiated login).
     * @param \stdClass $tool The SelfLearn tool (see find_tool()).
     * @param \stdClass $cm The course module of the SelfLearn activity.
     * @param \stdClass $activity The SelfLearn activity record.
     * @return string HTML that posts the login request to SelfLearn.
     */
    public static function login_form(\stdClass $tool, \stdClass $cm, \stdClass $activity): string {
        global $CFG, $SESSION, $USER;

        $config = lti_get_type_config($tool->id);
        $launchid = self::SESSION_PREFIX . bin2hex(random_bytes(8));
        $SESSION->$launchid = $cm->id;

        return self::post_form($config['initiatelogin'], [
            'iss' => $CFG->wwwroot,
            'target_link_uri' => $activity->url,
            'login_hint' => (string) $USER->id,
            'lti_message_hint' => json_encode(['launchid' => $launchid, 'source' => self::HINT_SOURCE]),
            'client_id' => $tool->clientid,
            'lti_deployment_id' => (string) $tool->id,
        ]);
    }

    /**
     * Step 2: answers SelfLearn's authentication request with a signed resource link launch (id_token),
     * validated like mod/lti/auth.php does for External tools.
     * @param array $request The request parameters (scope, response_type, client_id, redirect_uri, login_hint,
     *                       lti_message_hint, state, response_mode, nonce, prompt).
     * @return string HTML that posts the id_token (or an error) back to SelfLearn.
     */
    public static function auth_response(array $request): string {
        global $DB, $SESSION;

        $tool = self::find_tool();
        if (!$tool) {
            throw new \moodle_exception('invalidrequest', 'error');
        }
        // Only registered redirect URIs may receive the id_token (or an error).
        $config = lti_get_type_config($tool->id);
        $uris = array_map('trim', explode("\n", $config['redirectionuris'] ?? ''));
        if ($request['redirect_uri'] === '' || !in_array($request['redirect_uri'], $uris, true)) {
            throw new \moodle_exception('invalidrequest', 'error');
        }

        $params = [];
        if ($request['state'] !== '') {
            $params['state'] = $request['state'];
        }
        $error = self::request_error($request, $tool);
        if ($error) {
            [$params['error'], $params['error_description']] = $error;
            return self::post_form($request['redirect_uri'], $params);
        }

        $launchid = json_decode($request['lti_message_hint'])->launchid;
        $cmid = $SESSION->$launchid;
        unset($SESSION->$launchid);

        $cm = get_coursemodule_from_id('selflearn', $cmid, 0, false, MUST_EXIST);
        $course = $DB->get_record('course', ['id' => $cm->course], '*', MUST_EXIST);
        require_login($course, false, $cm);
        $activity = $DB->get_record('selflearn', ['id' => $cm->instance], '*', MUST_EXIST);

        $params['id_token'] = self::id_token($tool, $config, $course, $cm, $activity, $request['nonce']);
        return self::post_form($request['redirect_uri'], $params);
    }

    /**
     * Checks an authentication request (OpenID Connect implicit flow as used by LTI 1.3).
     * @return array|null [error code, description], null if the request is valid.
     */
    private static function request_error(array $request, \stdClass $tool): ?array {
        global $SESSION, $USER;

        foreach (['scope', 'response_type', 'client_id', 'login_hint', 'nonce'] as $name) {
            if ($request[$name] === '') {
                return ['invalid_request', "Missing $name"];
            }
        }
        if ($request['scope'] !== 'openid') {
            return ['invalid_scope', 'Only openid is supported'];
        }
        if ($request['response_type'] !== 'id_token') {
            return ['unsupported_response_type', 'Only id_token is supported'];
        }
        if ($request['client_id'] !== $tool->clientid) {
            return ['unauthorized_client', 'Unknown client ID'];
        }
        if ($request['response_mode'] !== 'form_post') {
            return ['invalid_request', 'Invalid response_mode'];
        }
        if ($request['prompt'] !== '' && $request['prompt'] !== 'none') {
            return ['invalid_request', 'Invalid prompt'];
        }
        $hint = json_decode($request['lti_message_hint']);
        $launchid = is_object($hint) && isset($hint->launchid) && is_string($hint->launchid) ? $hint->launchid : '';
        if (strpos($launchid, self::SESSION_PREFIX) !== 0 || empty($SESSION->$launchid)) {
            return ['invalid_request', 'Unknown or expired launch'];
        }
        if (!isloggedin() || $request['login_hint'] !== (string) $USER->id) {
            return ['access_denied', 'The launch belongs to another user'];
        }
        return null;
    }

    /**
     * Builds the LtiResourceLinkRequest with Moodle's LTI functions, i.e. the same claims an External tool
     * activity of the SelfLearn tool would send. The custom parameter course opens the activity's course.
     */
    private static function id_token(\stdClass $tool, array $config, \stdClass $course, \stdClass $cm,
            \stdClass $activity, string $nonce): string {
        // Activities of this plugin have no teacher choices, "Delegate to teacher" therefore means "Always".
        $config += [
            'sendname' => LTI_SETTING_NEVER,
            'sendemailaddr' => LTI_SETTING_NEVER,
            'acceptgrades' => LTI_SETTING_NEVER,
        ];
        $instance = (object) [
            'id' => $activity->id,
            'resource_link_id' => 'selflearn-' . $cm->id,
            'course' => $course->id,
            'name' => $cm->name,
            'typeid' => $tool->id,
            'instructorchoicesendname' => LTI_SETTING_ALWAYS,
            'instructorchoicesendemailaddr' => LTI_SETTING_ALWAYS,
        ];

        $params = lti_build_request($instance, $config, $course, $tool->id, false, 'basic-lti-launch-request');
        $params = array_merge($params,
            lti_build_standard_message($instance, lti_get_organizationid($config), LTI_VERSION_1P3));
        $params = array_merge($params,
            lti_build_custom_parameters(null, $tool, $instance, $params, $config['customparameters'] ?? '', '', false));
        $params['custom_course'] = $activity->slug;
        $params['launch_presentation_document_target'] = 'window';
        $params['launch_presentation_return_url'] = (new \moodle_url('/course/view.php', ['id' => $course->id]))->out(false);

        return lti_sign_jwt($params, $activity->url, $tool->clientid, $tool->id, $nonce)['id_token'];
    }

    /**
     * A page that immediately posts the given parameters to the given URL.
     */
    private static function post_form(string $url, array $params): string {
        $html = '<form action="' . s($url) . '" id="selflearnLtiForm" method="post" '
            . 'enctype="application/x-www-form-urlencoded">' . "\n";
        foreach ($params as $name => $value) {
            $html .= '  <input type="hidden" name="' . s($name) . '" value="' . s($value) . '"/>' . "\n";
        }
        $html .= "</form>\n";
        $html .= "<script>document.getElementById('selflearnLtiForm').submit();</script>\n";
        return $html;
    }
}
