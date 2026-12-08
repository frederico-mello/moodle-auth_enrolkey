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
 * Helper class for auth_enrolkey
 *
 * @package    auth_enrolkey
 * @copyright  2021 Nicholas Hoobin <nicholashoobin@catalyst-au.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace auth_enrolkey;

use moodle_database;

/**
 * Helper class for auth_enrolkey
 *
 * @package    auth_enrolkey
 * @copyright  2021 Nicholas Hoobin <nicholashoobin@catalyst-au.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class utility {
    /**
     * Find the username / email combination of a user that is, not deleted, but suspended.
     *
     * @param array $data
     * @return \stdClass|bool The user record, or false.
     */
    public static function search_for_suspended_user($data) {
        global $DB, $CFG;

        $params = [
            'suspended' => 1,
            'deleted' => 0,
            'mnethostid' => $CFG->mnet_localhost_id,
            'auth' => 'enrolkey',
        ];

        if (!empty($data['email'])) {
            $params['email'] = $data['email'];
        }

        if (!empty($data['username'])) {
            $params['username'] = $data['username'];
        }

        return $DB->get_record('user', $params, '*');
    }

    /**
     * Given a $user object, this will unsuspend them.
     *
     * @param stdClass $user
     * @return bool Returns true if the user is unsuspended.
     */
    public static function unsuspend_user($user) {
        global $CFG;

        if ($user->suspended == 1) {
            require_once($CFG->dirroot . '/user/lib.php');

            $user->suspended = 0;
            user_update_user($user, false, true);
            return true;
        }

        return false;
    }

    /**
     * Detect an absent key without changing the value used for matching.
     *
     * @param string|null $enrolkey Submitted key, after form cleaning
     * @return bool
     */
    public static function key_is_absent(?string $enrolkey): bool {
        return $enrolkey === null || preg_match('/^\s*$/uD', $enrolkey) === 1;
    }

    /**
     * Check whether the key matches an enabled instance, before the user is known.
     *
     * @param string $enrolkey Submitted key
     * @return bool
     */
    public static function key_matches_enabled_instance(string $enrolkey): bool {
        global $DB;

        foreach (self::get_enrol_plugins($DB, $enrolkey) as $instance) {
            if ($instance->status == ENROL_INSTANCE_ENABLED) {
                return true;
            }
        }
        return false;
    }

    /**
     * Enrol the current user before reactivating their account.
     *
     * @param string|null $enrolkey Submitted key
     * @param bool $checkuserenrolment Enable Moodle's standard user checks
     * @return array
     */
    public static function unsuspend_and_enrol_user(?string $enrolkey, bool $checkuserenrolment = true): array {
        return self::enrol_matching_instances($enrolkey, $checkuserenrolment);
    }

    /**
     * Enrol the current user into eligible instances matched by the submitted key.
     *
     * @param string|null $enrolkey Submitted key
     * @param bool $checkuserenrolment Enable Moodle's standard user checks
     * @return array IDs of effective enrolments and errors by course
     */
    public static function enrol_matching_instances(?string $enrolkey, bool $checkuserenrolment = true): array {
        global $CFG, $DB, $USER;

        $availableenrolids = [];
        $errors = [];
        if (self::key_is_absent($enrolkey) || !enrol_is_enabled('self') || empty($USER->id)) {
            return [$availableenrolids, $errors];
        }

        $enrol = enrol_get_plugin('self');
        foreach (self::get_enrol_plugins($DB, $enrolkey) as $instance) {
            $result = self::can_self_enrol($instance, $checkuserenrolment);
            $conditions = ['userid' => $USER->id, 'enrolid' => $instance->id];
            if ($result !== true) {
                $errors[$instance->courseid] = $result;
                continue;
            }

            $data = (object) ['enrolpassword' => $instance->enrolmentkey ?? $instance->password];
            $courseinstance = clone $instance;
            // The database has already selected the authorised group, if any.
            $courseinstance->customint1 = 0;
            $enrol->enrol_self($courseinstance, $data);
            if (!$DB->record_exists('user_enrolments', $conditions + ['status' => ENROL_USER_ACTIVE])) {
                continue;
            }

            if (isset($instance->groupid)) {
                require_once($CFG->dirroot . '/group/lib.php');
                groups_add_member($instance->groupid, $USER->id);
            }
            $availableenrolids[] = $instance->id;
        }
        return [$availableenrolids, $errors];
    }

    /**
     * Find instances authorised by a course key or by a group key enabled on that instance.
     *
     * @param moodle_database $db Database to query
     * @param string|null $enrolkey Submitted key
     * @return array
     */
    public static function get_enrol_plugins(moodle_database $db, ?string $enrolkey): array {
        if (self::key_is_absent($enrolkey)) {
            return [];
        }

        $instances = $db->get_records('enrol', ['enrol' => 'self', 'password' => $enrolkey]);
        // SQL equality can return collation-equivalent keys; only exact bytes authorise enrolment.
        foreach ($instances as $id => $instance) {
            if ($instance->password !== $enrolkey) {
                unset($instances[$id]);
            }
        }

        // Keep the first matching group per instance, as in Moodle's self-enrolment flow.
        $groups = $db->get_recordset_sql("
            SELECT e.*, g.enrolmentkey, g.id AS groupid
              FROM {groups} g
              JOIN {enrol} e ON e.courseid = g.courseid
                            AND e.enrol = 'self'
                            AND e.customint1 = 1
             WHERE g.enrolmentkey = ?
          ORDER BY e.id, g.id
            ", [$enrolkey]);
        try {
            foreach ($groups as $instance) {
                if ($instance->enrolmentkey === $enrolkey && !isset($instances[$instance->id]->groupid)) {
                    $instances[$instance->id] = $instance;
                }
            }
        } finally {
            $groups->close();
        }
        return array_values($instances);
    }

    /**
     * Check Moodle eligibility for the target user, including during reactivation.
     *
     * @param \stdClass $instance Enrolment instance
     * @param bool $checkuserenrolment Enable Moodle's standard user checks
     * @return bool|string|null
     */
    public static function can_self_enrol(\stdClass $instance, $checkuserenrolment = true) {
        global $DB, $USER;

        if (
            !enrol_is_enabled('self') || empty($USER->id) || isguestuser()
            || $DB->record_exists('user_enrolments', ['userid' => $USER->id, 'enrolid' => $instance->id])
        ) {
            return get_string('canntenrol', 'enrol_self');
        }

        $enrol = enrol_get_plugin('self');
        $result = $enrol->can_self_enrol($instance, $checkuserenrolment);
        if ($result !== true) {
            return $result;
        }

        $course = get_course($instance->courseid);
        $context = \context_course::instance($course->id);
        if ($course->id == SITEID || (!$course->visible && !has_capability('moodle/course:viewhiddencourses', $context))) {
            return get_string('canntenrol', 'enrol_self');
        }

        // Moodle's enrolment page also checks the category when course listing is restricted.
        if (
            method_exists('core_course_category', 'can_view_course_info')
            && !\core_course_category::can_view_course_info($course)
            && !is_enrolled($context, $USER->id, '', true)
        ) {
            return get_string('canntenrol', 'enrol_self');
        }
        return true;
    }

    /**
     * Updates user profile and cohort according to the set enrolkey mappings.
     *
     * @param \stdClass $user the user to update
     * @param array $availableenrolids the enrol ids for the enrolkey used
     */
    public static function update_user($user, $availableenrolids) {
        if (!$availableenrolids) {
            return;
        }

        // Update user profile fields based on the enrolkey used.
        \auth_enrolkey\persistent\enrolkey_profile_mapping::add_fields_during_signup($user, $availableenrolids);

        // Assign this user to corhots based on the enrolkey used.
        \auth_enrolkey\persistent\enrolkey_cohort_mapping::add_cohorts_during_signup($user, $availableenrolids);

        // If enabled, run a cohort sync to force dynamic cohorts to update.
        if (
            get_config('auth_enrolkey', 'totaracohortsync') &&
            function_exists('totara_cohort_check_and_update_dynamic_cohort_members')
        ) {
            $trace = new \null_progress_trace();
            // This may be a perfomance hog.
            totara_cohort_check_and_update_dynamic_cohort_members(null, $trace);
        }
    }
}
