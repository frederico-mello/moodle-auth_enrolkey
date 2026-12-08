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
 * Enrolment key policy tests.
 *
 * @package    auth_enrolkey
 * @copyright  2016 Nicholas Hoobin (nicholashoobin@catalyst-au.net)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace auth_enrolkey;

use auth_enrolkey\form\enrolkey_signup_form;
use auth_enrolkey\form\unsuspend_form;
use auth_enrolkey\persistent\enrolkey_cohort_mapping;
use auth_enrolkey\persistent\enrolkey_profile_mapping;

/**
 * Acceptance tests for the key policy and its enrolment effects.
 */
final class key_policy_test extends \advanced_testcase {
    /**
     * Check the server-side policy in both forms.
     */
    public function test_form_key_policy(): void {
        $this->resetAfterTest();
        set_config('enrol_plugins_enabled', 'manual,self');
        set_config('unsuspendaccounts', 0, 'auth_enrolkey');
        set_config('registerauth', 'enrolkey');
        $this->create_instance(['password' => '0']);
        $data = [
            'username' => 'newuser',
            'password' => 'TestPassword-34',
            'firstname' => 'Test',
            'lastname' => 'User',
            'email' => 'newuser@example.com',
            'email2' => 'newuser@example.com',
        ];
        $missing = get_string('signup_missing', 'auth_enrolkey');
        $invalid = get_string('signup_token_invalid', 'auth_enrolkey');
        $reactivation = new unsuspend_form();

        foreach ([0, 1] as $required) {
            set_config('tokenrequired', $required, 'auth_enrolkey');
            $signup = new enrolkey_signup_form();
            foreach ([[], ['signup_token' => ''], ['signup_token' => " \t\n\u{00A0}"]] as $submission) {
                $errors = $signup->validation($data + $submission, []);
                $this->assertSame($required ? $missing : null, $errors['signup_token'] ?? null);
                $this->assertSame($missing, $reactivation->validation($data + $submission, [])['signup_token']);
            }
            $this->assertSame($invalid, $signup->validation($data + ['signup_token' => 'unknown'], [])['signup_token']);
            $this->assertSame($invalid, $reactivation->validation($data + ['signup_token' => 'unknown'], [])['signup_token']);
            $this->assertArrayNotHasKey('signup_token', $signup->validation($data + ['signup_token' => '0'], []));
            $this->assertArrayNotHasKey('signup_token', $reactivation->validation($data + ['signup_token' => '0'], []));
        }
    }

    /**
     * Verify optional signup and the absence of downstream effects.
     */
    public function test_optional_signup_and_keyless_reactivation(): void {
        global $DB;

        $this->resetAfterTest();
        set_config('enrol_plugins_enabled', 'manual,self');
        set_config('tokenrequired', 0, 'auth_enrolkey');
        $instance = $this->create_instance(['password' => '']);
        $cohort = $this->create_cohort_mapping($instance);
        $auth = get_auth_plugin('enrolkey');

        foreach ([null, '', " \t\n", 'unknown'] as $index => $key) {
            $user = $this->signup_record($index, $key);
            $auth->user_signup($user, false);
            $this->assertTrue($DB->record_exists('user', ['id' => $user->id]));
            $this->assertSame([[], []], utility::unsuspend_and_enrol_user($key, false));
            $this->assertFalse($DB->record_exists('user_enrolments', ['userid' => $user->id]));
            $this->assertFalse(cohort_is_member($cohort->id, $user->id));
        }
    }

    /**
     * Verify direct signup rejects absent required keys before creating users.
     */
    public function test_required_signup_rejects_absence(): void {
        global $DB;

        $this->resetAfterTest();
        set_config('tokenrequired', 1, 'auth_enrolkey');
        $auth = get_auth_plugin('enrolkey');
        foreach ([null, '', " \t\n"] as $index => $key) {
            $user = $this->signup_record($index, $key);
            try {
                $auth->user_signup($user, false);
                $this->fail('A required key was absent.');
            } catch (\moodle_exception $exception) {
                $this->assertSame('signup_missing', $exception->errorcode);
            }
            $this->assertFalse($DB->record_exists('user', ['username' => $user->username]));
        }
    }

    /**
     * Only byte-identical course and group keys qualify, even on permissive SQL collations.
     */
    public function test_exact_course_and_group_keys(): void {
        global $DB;

        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $key = 'Fixture';
        $course = $this->create_instance(['password' => $key]);
        $group = $this->create_instance(['password' => '', 'customint1' => 1]);
        $othergroup = $this->create_instance(['password' => '', 'customint1' => 1]);
        foreach (['fixture', "Fixtur\u{00E9}", 'Fixture '] as $variant) {
            $this->create_instance(['password' => $variant]);
            foreach ([$group, $othergroup] as $instance) {
                $generator->create_group(['courseid' => $instance->courseid, 'enrolmentkey' => $variant]);
            }
        }
        $target = $generator->create_group(['courseid' => $group->courseid, 'enrolmentkey' => $key]);

        $matches = array_column(utility::get_enrol_plugins($DB, $key), null, 'id');
        $this->assertEqualsCanonicalizing([$course->id, $group->id], array_keys($matches));
        $this->assertFalse(property_exists($matches[$course->id], 'groupid'));
        $this->assertSame($target->id, $matches[$group->id]->groupid);
    }

    /**
     * Verify the exact destinations and cohorts of a key used at signup or reactivation.
     *
     * @dataProvider enrolment_flows
     * @param bool $reactivation Run the reactivation service
     */
    public function test_effective_enrolment_destinations(bool $reactivation): void {
        global $DB;

        $this->resetAfterTest();
        set_config('enrol_plugins_enabled', 'manual,self');
        $generator = $this->getDataGenerator();
        $key = ' fixture key';
        $course = $this->create_instance(['password' => $key]);
        $group = $this->create_instance(['password' => '', 'customint1' => 1]);
        $disabled = $this->create_instance(['password' => $key, 'status' => ENROL_INSTANCE_DISABLED]);
        $denied = $this->create_instance(['password' => $key]);
        $full = $this->create_instance(['password' => $key, 'customint3' => 1]);
        $unrelated = $this->create_instance(['password' => 'other']);
        $already = $this->create_instance(['password' => $key]);
        $hidden = $this->create_instance(['password' => $key]);
        $DB->set_field('course', 'visible', 0, ['id' => $hidden->courseid]);

        $targetgroup = $generator->create_group(['courseid' => $group->courseid, 'enrolmentkey' => $key]);
        $othergroup = $generator->create_group(['courseid' => $group->courseid, 'enrolmentkey' => 'other']);
        $ignoredgroup = $generator->create_group(['courseid' => $unrelated->courseid, 'enrolmentkey' => $key]);
        $deniedgroup = $generator->create_group(['courseid' => $denied->courseid, 'enrolmentkey' => $key]);
        $DB->set_field('enrol', 'customint1', 1, ['id' => $denied->id]);

        $user = $generator->create_user(['suspended' => (int) $reactivation]);
        $filler = $generator->create_user();
        enrol_get_plugin('self')->enrol_user($full, $filler->id);
        enrol_get_plugin('self')->enrol_user($already, $user->id);

        $userrole = $DB->get_field('role', 'id', ['shortname' => 'user'], MUST_EXIST);
        assign_capability('enrol/self:enrolself', CAP_PROHIBIT, $userrole, \context_course::instance($denied->courseid));
        $instances = [$course, $group, $disabled, $denied, $full, $unrelated, $already, $hidden];
        $cohorts = [];
        $fields = [];
        foreach ($instances as $instance) {
            $cohorts[$instance->id] = $this->create_cohort_mapping($instance);
            $fieldname = 'fixture' . $instance->id;
            $fields[$instance->id] = $generator->create_custom_profile_field([
                'datatype' => 'text',
                'shortname' => $fieldname,
                'name' => $fieldname,
            ]);
            $mapping = new enrolkey_profile_mapping(0, (object) [
                'enrolid' => $instance->id,
                'profilefieldname' => 'profile_field_' . $fieldname,
                'profilefielddata' => 'matched',
            ]);
            $mapping->save();
        }

        $this->setUser($user);
        $auth = get_auth_plugin('enrolkey');
        if ($reactivation) {
            [$ids] = utility::unsuspend_and_enrol_user($key, false);
            utility::update_user($user, $ids);
        } else {
            [$ids] = $auth->enrol_user($key, false);
        }

        $this->assertEqualsCanonicalizing([$course->id, $group->id], $ids);
        foreach ($instances as $instance) {
            $effective = in_array($instance->id, [$course->id, $group->id]);
            $this->assertSame($effective || $instance->id === $already->id, $DB->record_exists('user_enrolments', [
                'enrolid' => $instance->id,
                'userid' => $user->id,
            ]));
            $this->assertSame($effective, cohort_is_member($cohorts[$instance->id]->id, $user->id));
            $this->assertSame($effective ? 'matched' : false, $DB->get_field('user_info_data', 'data', [
                'userid' => $user->id,
                'fieldid' => $fields[$instance->id]->id,
            ]));
        }

        $this->assertTrue(groups_is_member($targetgroup->id, $user->id));
        foreach ([$othergroup, $ignoredgroup, $deniedgroup] as $excluded) {
            $this->assertFalse(groups_is_member($excluded->id, $user->id));
        }
        $this->assertSame([], utility::unsuspend_and_enrol_user($key, false)[0]);
    }

    /**
     * Run the same authorisation checks in each enrolment path.
     *
     * @return array
     */
    public static function enrolment_flows(): array {
        return ['signup' => [false], 'reactivation' => [true]];
    }

    /**
     * Create a self-enrolment instance with explicit eligibility settings.
     *
     * @param array $settings Overrides
     * @return \stdClass
     */
    private function create_instance(array $settings): \stdClass {
        global $DB;

        $course = $this->getDataGenerator()->create_course();
        $instance = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'self'], '*', MUST_EXIST);
        $defaults = ['status' => ENROL_INSTANCE_ENABLED, 'customint1' => 0, 'customint6' => 1, 'customint4' => 0];
        foreach ($settings + $defaults as $field => $value) {
            $instance->$field = $value;
        }
        $DB->update_record('enrol', $instance);
        return $instance;
    }

    /**
     * Create a cohort mapping to observe effects for each destination.
     *
     * @param \stdClass $instance Enrolment instance
     * @return \stdClass
     */
    private function create_cohort_mapping(\stdClass $instance): \stdClass {
        $cohort = $this->getDataGenerator()->create_cohort();
        $mapping = new enrolkey_cohort_mapping(0, (object) ['enrolid' => $instance->id, 'cohortid' => $cohort->id]);
        $mapping->save();
        return $cohort;
    }

    /**
     * Create a signup record without persisting it.
     *
     * @param int $index Unique index for each account
     * @param string|null $key Submitted key or missing field
     * @return \stdClass
     */
    private function signup_record(int $index, ?string $key): \stdClass {
        global $CFG;

        $user = (object) [
            'username' => "fixture$index",
            'email' => "fixture$index@example.com",
            'password' => 'TestPassword-34',
            'firstname' => 'Fixture',
            'lastname' => 'User',
            'mnethostid' => $CFG->mnet_localhost_id,
            'auth' => 'enrolkey',
        ];
        if ($key !== null) {
            $user->signup_token = $key;
        }
        return $user;
    }
}
