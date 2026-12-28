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
 * Server-side CAPTCHA validation tests for auth_enrolkey signup.
 *
 * @package    auth_enrolkey
 * @copyright  2026 Catalyst IT
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace auth_enrolkey;

use auth_enrolkey\form\enrolkey_signup_form;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/auth/enrolkey/auth.php');

/**
 * Acceptance tests for SEC-03 server-side CAPTCHA validation.
 */
final class captcha_validation_test extends \advanced_testcase {
    /**
     * Builds base valid signup form data.
     *
     * @param string $username
     * @return array
     */
    private function base_signup_data(string $username = 'captchauser'): array {
        return [
            'username' => $username,
            'password' => 'TestPassword-34',
            'firstname' => 'Test',
            'lastname' => 'User',
            'email' => $username . '@example.com',
            'email2' => $username . '@example.com',
            'signup_token' => 'validkey',
        ];
    }

    /**
     * Configures enrolkey signup with a valid self-enrolment instance.
     *
     * @return void
     */
    private function configure_signup_environment(): void {
        global $DB;

        set_config('enrol_plugins_enabled', 'manual,self');
        set_config('tokenrequired', 1, 'auth_enrolkey');
        set_config('unsuspendaccounts', 0, 'auth_enrolkey');
        set_config('registerauth', 'enrolkey');

        $course = $this->getDataGenerator()->create_course();
        $instance = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'self'], '*', MUST_EXIST);
        $instance->password = 'validkey';
        $instance->status = ENROL_INSTANCE_ENABLED;
        $DB->update_record('enrol', $instance);
    }

    /**
     * Creates a signup form instance with submitted form data and optional reCAPTCHA token.
     *
     * @param array $data
     * @param string|null $recaptchatoken
     * @return enrolkey_signup_form
     */
    private function create_submitted_form(array $data, ?string $recaptchatoken = null): enrolkey_signup_form {
        $submitdata = $data;
        if ($recaptchatoken !== null) {
            $submitdata['g-recaptcha-response'] = $recaptchatoken;
        }
        enrolkey_signup_form::mock_submit($submitdata);
        return new enrolkey_signup_form();
    }

    /**
     * Returns validation errors recorded on the underlying MoodleQuickForm.
     *
     * @param enrolkey_signup_form $form
     * @return array
     */
    private function get_form_errors(enrolkey_signup_form $form): array {
        $prop = new \ReflectionProperty(\moodleform::class, '_form');
        $prop->setAccessible(true);
        $mform = $prop->getValue($form);
        return $mform->_errors;
    }

    /**
     * Confirms auth_plugin_enrolkey::is_captcha_enabled() reflects plugin config.
     *
     * @covers \auth_plugin_enrolkey::is_captcha_enabled
     */
    public function test_is_captcha_enabled_reflects_config(): void {
        $this->resetAfterTest();

        set_config('recaptcha', 0, 'auth_enrolkey');
        $auth = get_auth_plugin('enrolkey');
        $this->assertFalse($auth->is_captcha_enabled());

        set_config('recaptcha', 1, 'auth_enrolkey');
        $this->assertTrue($auth->is_captcha_enabled());
    }

    /**
     * Scenario 1: Enabled CAPTCHA with valid verification allows signup to proceed.
     *
     * @covers \auth_enrolkey\form\enrolkey_signup_form::validation
     */
    public function test_captcha_enabled_valid_response_allows_signup(): void {
        global $CFG, $DB, $USER;

        $this->resetAfterTest();
        $this->configure_signup_environment();
        $CFG->recaptchapublickey = 'test-public-key';
        $CFG->recaptchaprivatekey = 'test-private-key';
        set_config('recaptcha', 1, 'auth_enrolkey');

        \curl::mock_response(json_encode(['success' => true]));

        $data = $this->base_signup_data('validcaptchauser');
        $form = $this->create_submitted_form($data, 'valid-token');

        $this->assertTrue($form->is_submitted());
        $this->assertTrue($form->is_validated());
        $this->assertSame([], $this->get_form_errors($form));

        $validated = $form->get_data();
        $this->assertNotNull($validated);

        $auth = get_auth_plugin('enrolkey');
        $auth->user_signup($validated, false);
        $this->assertTrue($DB->record_exists('user', ['username' => 'validcaptchauser']));
        $this->assertSame('validcaptchauser', $USER->username);
    }

    /**
     * Scenario 2: Rejected, missing, expired or reused CAPTCHA blocks signup without creating user or session.
     *
     * @covers \auth_enrolkey\form\enrolkey_signup_form::validation
     */
    public function test_captcha_rejected_expired_or_reused_blocks_signup(): void {
        global $CFG, $DB, $USER;

        $this->resetAfterTest();
        $this->configure_signup_environment();
        $CFG->recaptchapublickey = 'test-public-key';
        $CFG->recaptchaprivatekey = 'test-private-key';
        set_config('recaptcha', 1, 'auth_enrolkey');

        $cases = [
            'absent' => [
                'token' => null,
                'mock' => null,
                'expected' => get_string('missingrecaptchachallengefield'),
            ],
            'missing' => [
                'token' => '',
                'mock' => null,
                'expected' => get_string('missingrecaptchachallengefield'),
            ],
            'rejected' => [
                'token' => 'invalid-token',
                'mock' => json_encode(['success' => false, 'error-codes' => ['invalid-input-response']]),
                'expected' => get_string('incorrectpleasetryagain', 'auth'),
            ],
            'expired_or_reused' => [
                'token' => 'reused-token',
                'mock' => json_encode(['success' => false, 'error-codes' => ['timeout-or-duplicate']]),
                'expected' => get_string('incorrectpleasetryagain', 'auth'),
            ],
        ];

        foreach ($cases as $label => $case) {
            $this->setUser(null);
            if ($case['mock'] !== null) {
                \curl::mock_response($case['mock']);
            }
            $username = 'blocked_' . $label;
            $data = $this->base_signup_data($username);
            $form = $this->create_submitted_form($data, $case['token']);

            $this->assertTrue($form->is_submitted());
            $this->assertFalse($form->is_validated(), "Expected validation to fail for case: {$label}");
            $this->assertNull($form->get_data());

            $errors = $this->get_form_errors($form);
            $this->assertArrayHasKey('recaptcha_element', $errors, "Expected error for case: {$label}");
            $this->assertSame($case['expected'], $errors['recaptcha_element']);
            $this->assertFalse($DB->record_exists('user', ['username' => $username]));
            $this->assertTrue(empty($USER->id));
        }
    }

    /**
     * Scenario 3: Missing reCAPTCHA keys or verification service failure blocks signup verifiably.
     *
     * @covers \auth_enrolkey\form\enrolkey_signup_form::validation
     */
    public function test_captcha_config_or_service_failure_blocks_signup(): void {
        global $CFG, $DB, $USER;

        $this->resetAfterTest();
        $this->configure_signup_environment();
        set_config('recaptcha', 1, 'auth_enrolkey');

        // Subcase A: Enabled in plugin, but global reCAPTCHA keys are missing.
        $CFG->recaptchapublickey = '';
        $CFG->recaptchaprivatekey = '';
        $this->setUser(null);
        $data = $this->base_signup_data('missingconfiguser');
        $form = $this->create_submitted_form($data, 'some-token');

        $this->assertTrue($form->is_submitted());
        $this->assertFalse($form->is_validated());
        $this->assertNull($form->get_data());

        $errors = $this->get_form_errors($form);
        $this->assertArrayHasKey('recaptcha_element', $errors);
        $this->assertSame(get_string('getrecaptchaapi', 'auth'), $errors['recaptcha_element']);
        $this->assertFalse($DB->record_exists('user', ['username' => 'missingconfiguser']));
        $this->assertTrue(empty($USER->id));

        // Subcase B: Keys present, but verification service returns malformed/HTML response.
        $CFG->recaptchapublickey = 'test-public-key';
        $CFG->recaptchaprivatekey = 'test-private-key';
        \curl::mock_response('<html>502 Bad Gateway</html>');
        $this->setUser(null);
        $data = $this->base_signup_data('servicefailuser');
        $form = $this->create_submitted_form($data, 'valid-looking-token');

        $this->assertTrue($form->is_submitted());
        $this->assertFalse($form->is_validated());
        $this->assertNull($form->get_data());

        $errors = $this->get_form_errors($form);
        $this->assertArrayHasKey('recaptcha_element', $errors);
        $this->assertSame(get_string('incorrectpleasetryagain', 'auth'), $errors['recaptcha_element']);
        $this->assertFalse($DB->record_exists('user', ['username' => 'servicefailuser']));
        $this->assertTrue(empty($USER->id));

        // Subcase C: Core registerauth differs from enrolkey, plugin still enforces CAPTCHA.
        set_config('registerauth', 'email');
        \curl::mock_response(json_encode(['success' => false, 'error-codes' => ['invalid-input-response']]));
        $this->setUser(null);
        $data = $this->base_signup_data('fallbackauthuser');
        $form = $this->create_submitted_form($data, 'invalid-token');

        $this->assertTrue($form->is_submitted());
        $this->assertFalse($form->is_validated());
        $this->assertNull($form->get_data());

        $errors = $this->get_form_errors($form);
        $this->assertArrayHasKey('recaptcha_element', $errors);
        $this->assertSame(get_string('incorrectpleasetryagain', 'auth'), $errors['recaptcha_element']);
        $this->assertFalse($DB->record_exists('user', ['username' => 'fallbackauthuser']));
        $this->assertTrue(empty($USER->id));
    }

    /**
     * Scenario 4: Disabled CAPTCHA allows authorized signup without a CAPTCHA token.
     *
     * @covers \auth_enrolkey\form\enrolkey_signup_form::validation
     */
    public function test_captcha_disabled_allows_authorized_signup(): void {
        global $CFG, $DB, $USER;

        $this->resetAfterTest();
        $this->configure_signup_environment();
        $CFG->recaptchapublickey = '';
        $CFG->recaptchaprivatekey = '';
        set_config('recaptcha', 0, 'auth_enrolkey');

        $this->setUser(null);
        $data = $this->base_signup_data('disabledcaptchauser');
        $form = $this->create_submitted_form($data, null);

        $this->assertTrue($form->is_submitted());
        $this->assertTrue($form->is_validated());
        $this->assertSame([], $this->get_form_errors($form));

        $validated = $form->get_data();
        $this->assertNotNull($validated);

        $auth = get_auth_plugin('enrolkey');
        $auth->user_signup($validated, false);
        $this->assertTrue($DB->record_exists('user', ['username' => 'disabledcaptchauser']));
        $this->assertSame('disabledcaptchauser', $USER->username);
    }
}
