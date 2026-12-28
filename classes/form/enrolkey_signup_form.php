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
 * Signup form that provides additional enrolment key field.
 *
 * @package    auth_enrolkey
 * @copyright  2016 Nicholas Hoobin (nicholashoobin@catalyst-au.net)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * A new signup form that extends login_signup_form.
 *
 * This provides an additional enrolment key field that will be validated upon signup.
 *
 * @copyright  2016 Nicholas Hoobin (nicholashoobin@catalyst-au.net)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
namespace auth_enrolkey\form;

use auth_enrolkey\utility;
use moodle_url;

defined('MOODLE_INTERNAL') || die;

require_once($CFG->dirroot . '/login/signup_form.php');

/**
 * Class for the enrolkey signup form.
 *
 * @package    auth_enrolkey
 * @copyright  2021 Nicholas Hoobin <nicholashoobin@catalyst-au.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class enrolkey_signup_form extends \login_signup_form {
    /**
     * Creates the Moodle singup form, calls parent::definition();
     */
    public function definition() {
        global $CFG;

        // Generates the default signup form.
        parent::definition();

        $mform = $this->_form;

        // Add instruction text at the top of the form.
        $instructiontext = get_string('signup_form_instructions', 'auth_enrolkey');
        $instruction = $mform->createElement('static', 'signupinstructions', '', $instructiontext);
        if ($mform->elementExists('username')) {
            $mform->insertElementBefore($instruction, 'username');
        } else if ($mform->elementExists('email')) {
            $mform->insertElementBefore($instruction, 'email');
        }

        // Add help button for the username field.
        if ($mform->elementExists('username')) {
            $mform->addHelpButton('username', 'signup_username', 'auth_enrolkey');
        }

        // Optionally hide fields based on admin setting.
        $hidefields = get_config('auth_enrolkey', 'hidefields');
        if (!empty($hidefields)) {
            foreach (explode(',', $hidefields) as $field) {
                $field = trim($field);
                if ($field !== '' && $mform->elementExists($field)) {
                    $mform->removeElement($field);
                }
            }
        }

        $element = $mform->createElement('text', 'signup_token', get_string('signup_field_title', 'auth_enrolkey'));

        // View https://docs.moodle.org/dev/lib/formslib.php_Form_Definition#setType for more types.
        $mform->setType('signup_token', PARAM_TEXT);
        $token = optional_param('signup_token', '', PARAM_TEXT);
        if (!empty($token)) {
            $mform->setDefault('signup_token', $token);
        }

        // Make the course token field visible earlier.
        $mform->insertElementBefore($element, 'email');

        // Add help button for the enrolment key field.
        $mform->addHelpButton('signup_token', 'signup_enrolkey', 'auth_enrolkey');

        if ($this->signup_token_required()) {
            $mform->addRule('signup_token', get_string('signup_missing', 'auth_enrolkey'), 'required', null, 'client');
        }

        if ($this->signup_captcha_enabled() && !$mform->elementExists('recaptcha_element')) {
            $mform->addElement('recaptcha', 'recaptcha_element', get_string('security_question', 'auth'));
            $mform->addHelpButton('recaptcha_element', 'recaptcha', 'auth');
            $mform->closeHeaderBefore('recaptcha_element');
        }
    }

    /**
     * Returns an array with fields that are invalid during signup.
     * This is used in /login/signup.php.
     *
     * @param array $data array of ("fieldname"=>value) of submitted data
     * @param array $files array of uploaded files "element_name"=>tmp_file_path
     * @return array of "element_name"=>"error_description" if there are errors,
     *         or an empty array if everything is OK (true allowed for backwards compatibility too).
     */
    public function validation($data, $files) {
        global $CFG;

        $mform = $this->_form;
        $hasrawsubmit = array_key_exists('g-recaptcha-response', $mform->_submitValues ?? []);
        $rawsubmit = $hasrawsubmit ? $mform->_submitValues['g-recaptcha-response'] : null;

        // Prevent core login_signup_form::validation() from calling MoodleQuickForm_recaptcha::verify()
        // directly (which suffers from truthiness and PHP 8 unquoted property bugs in older cores);
        // validate_captcha() below enforces all reCAPTCHA checks fail-closed.
        if (!empty(get_config('auth_enrolkey', 'recaptcha')) && $hasrawsubmit) {
            unset($mform->_submitValues['g-recaptcha-response']);
        }

        $errors = parent::validation($data, $files);

        if ($hasrawsubmit) {
            $mform->_submitValues['g-recaptcha-response'] = $rawsubmit;
        }
        if (!empty(get_config('auth_enrolkey', 'recaptcha'))) {
            unset($errors['recaptcha_element']);
        }

        $signuptoken = $data['signup_token'] ?? null;

        if (!utility::key_is_absent($signuptoken)) {
            // For any case where the token is populated, perform a lookup.
            $tokenisvalid = utility::key_matches_enabled_instance($signuptoken);

            if ($tokenisvalid === false) {
                $errors['signup_token'] = get_string('signup_token_invalid', 'auth_enrolkey');
            }
        } else if ($this->signup_token_required()) {
            $errors['signup_token'] = get_string('signup_missing', 'auth_enrolkey');
        }

        if (get_config('auth_enrolkey', 'unsuspendaccounts') && utility::search_for_suspended_user($data)) {
            $stringdata = (object) ['href' => (new moodle_url('/auth/enrolkey/unsuspend.php'))->out()];
            if (empty($CFG->createuserwithemail)) {
                $errors['username'] = $errors['username'] . get_string('suspendeduseratsignup', 'auth_enrolkey', $stringdata);
            } else {
                $errors['email'] = $errors['email'] . get_string('suspendeduseratsignup', 'auth_enrolkey', $stringdata);
            }
        }

        $this->validate_captcha($data, $errors);

        return $errors;
    }

    /**
     * Validates the reCAPTCHA submission when enabled in auth_enrolkey settings.
     *
     * @param array $data Submitted form data.
     * @param array $errors Validation errors array, updated in place.
     * @return void
     */
    protected function validate_captcha(array $data, array &$errors): void {
        if (empty(get_config('auth_enrolkey', 'recaptcha'))) {
            return;
        }

        // Fail closed if the plugin setting is enabled but sitewide reCAPTCHA keys are missing.
        if (!$this->signup_captcha_enabled()) {
            $errors['recaptcha_element'] = get_string('getrecaptchaapi', 'auth');
            return;
        }

        $mform = $this->_form;
        if (!$mform->elementExists('recaptcha_element')) {
            $errors['recaptcha_element'] = get_string('incorrectpleasetryagain', 'auth');
            return;
        }

        $submitvalues = $mform->_submitValues ?? [];
        $hasrawsubmit = !empty($submitvalues['g-recaptcha-response']);
        $response = $hasrawsubmit ? $submitvalues['g-recaptcha-response'] : ($data['g-recaptcha-response'] ?? '');

        if (empty($response)) {
            $errors['recaptcha_element'] = get_string('missingrecaptchachallengefield');
            return;
        }

        if (!$this->verify_recaptcha_response((string) $response)) {
            $errors['recaptcha_element'] = get_string('incorrectpleasetryagain', 'auth');
        }
    }

    /**
     * Verifies a reCAPTCHA response token against Google's siteverify endpoint.
     *
     * @param string $response Submitted g-recaptcha-response token.
     * @return bool True only when verification explicitly succeeds.
     */
    protected function verify_recaptcha_response(string $response): bool {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');
        require_once($CFG->libdir . '/recaptchalib_v2.php');

        $privkey = $CFG->recaptchaprivatekey ?? '';
        $remoteip = getremoteaddr();
        if ($privkey === '' || $remoteip === '' || $response === '') {
            return false;
        }

        $curl = new \curl();
        $curlresponse = $curl->post(RECAPTCHA_VERIFY_URL, [
            'secret' => $privkey,
            'remoteip' => $remoteip,
            'response' => $response,
        ]);

        if ($curl->get_errno() !== 0 || !empty($curl->error) || !is_string($curlresponse) || $curlresponse === '') {
            return false;
        }

        $curldata = json_decode($curlresponse);
        return is_object($curldata) && isset($curldata->success) && $curldata->success === true;
    }

    /**
     * Returns if the enrolment key field is required.
     * @return bool
     */
    public function signup_token_required() {
        return get_config('auth_enrolkey', 'tokenrequired');
    }

    /**
     * Returns whether or not the captcha element is enabled, and the admin settings fulfil its requirements.
     * @return bool
     */
    public function signup_captcha_enabled() {
        global $CFG;
        return !empty($CFG->recaptchapublickey) && !empty($CFG->recaptchaprivatekey) && get_config('auth_enrolkey', 'recaptcha');
    }
}
