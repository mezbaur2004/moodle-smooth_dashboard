<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * A student's teachers in a course, for their parent.
 *
 * @package    block_smooth_dashboard
 * @copyright  2026 Pedago Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_smooth_dashboard\local;

/**
 * The teachers of a course: users with a teacher or non-editing teacher role in the course who
 * are actively enrolled and not suspended. When the student is in groups of the course, teachers
 * who are only in other groups (other batches) are left out.
 */
class teachers {
    /**
     * The student's teachers in a course, by name.
     *
     * @param \stdClass $course
     * @param int $studentid
     * @param int $viewerid Who would message them.
     * @return array[] Each with name and messageurl (null when the viewer cannot message them).
     */
    public static function for_course(\stdClass $course, int $studentid, int $viewerid): array {
        global $CFG, $DB;
        $roleids = array_keys($DB->get_records_select('role', "archetype IN ('editingteacher', 'teacher')", null, '', 'id'));
        if (!$roleids) {
            return [];
        }
        $context = \context_course::instance($course->id);
        [$rolesql, $params] = $DB->get_in_or_equal($roleids, SQL_PARAMS_NAMED, 'sdrole');
        $enrolled = get_enrolled_join($context, 'u.id', true);
        $names = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
        $sql = "SELECT DISTINCT u.id, $names
                  FROM {user} u
                       {$enrolled->joins}
                  JOIN {role_assignments} ra ON ra.userid = u.id AND ra.contextid = :sdcontext
                 WHERE {$enrolled->wheres}
                       AND ra.roleid $rolesql
                       AND u.deleted = 0
                       AND u.suspended = 0";
        $params += $enrolled->params + ['sdcontext' => $context->id];
        $users = $DB->get_records_sql($sql, $params);
        unset($users[$studentid]);
        if (!$users) {
            return [];
        }

        $users = self::of_groups($users, (int) $course->id, $studentid);
        $canmessage = !empty($CFG->messaging);
        $rows = [];
        foreach ($users as $user) {
            $url = null;
            if ($canmessage && \core_message\api::can_send_message((int) $user->id, $viewerid)) {
                $url = (new \moodle_url('/message/index.php', ['id' => $user->id]))->out(false);
            }
            $rows[] = ['name' => fullname($user), 'messageurl' => $url];
        }
        \core_collator::asort_array_of_arrays_by_key($rows, 'name', \core_collator::SORT_NATURAL);
        return array_values($rows);
    }

    /**
     * Teachers who share a group with the student, and those in no group of the course. All of
     * them when the student is in no group.
     *
     * @param \stdClass[] $users Teachers keyed by id.
     * @param int $courseid
     * @param int $studentid
     * @return \stdClass[]
     */
    private static function of_groups(array $users, int $courseid, int $studentid): array {
        global $DB;
        $mine = array_map('intval', array_keys(groups_get_all_groups($courseid, $studentid, 0, 'g.id')));
        if (!$mine) {
            return $users;
        }
        [$usersql, $params] = $DB->get_in_or_equal(array_keys($users), SQL_PARAMS_NAMED, 'sduser');
        $params['sdcourse'] = $courseid;
        $memberships = $DB->get_recordset_sql(
            "SELECT gm.id, gm.userid, gm.groupid
               FROM {groups_members} gm
               JOIN {groups} g ON g.id = gm.groupid
              WHERE g.courseid = :sdcourse AND gm.userid $usersql",
            $params
        );
        $theirs = [];
        foreach ($memberships as $membership) {
            $theirs[(int) $membership->userid][] = (int) $membership->groupid;
        }
        $memberships->close();
        foreach ($theirs as $userid => $groupids) {
            if (!array_intersect($groupids, $mine)) {
                unset($users[$userid]);
            }
        }
        return $users;
    }
}
