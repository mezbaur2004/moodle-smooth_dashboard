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
 * Parents and their children, from local_parentmanager.
 *
 * @package    block_smooth_dashboard
 * @copyright  2026 Pedago Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_smooth_dashboard\local;

/**
 * Who is a parent and whose parent, as local_parentmanager records it. Only its own functions are
 * used. Without local_parentmanager, or with the Parents section switched off, nobody is a parent
 * here and the block behaves as it always has.
 */
class parents {
    /** @var string Page parameter with the user whose dashboard to show. */
    public const PARAM = 'sdchild';

    /**
     * Whether the parent view is available: the section is on and local_parentmanager is installed.
     *
     * @return bool
     */
    public static function available(): bool {
        global $CFG;
        if (!config::show('parents') || !\core_component::get_component_directory('local_parentmanager')) {
            return false;
        }
        require_once($CFG->dirroot . '/local/parentmanager/lib.php');
        return function_exists('local_parentmanager_is_parent') && function_exists('local_parentmanager_get_children');
    }

    /**
     * Whether a user is marked as a parent.
     *
     * @param int $userid
     * @return bool
     */
    public static function is_parent(int $userid): bool {
        return self::available() && local_parentmanager_is_parent($userid);
    }

    /**
     * A parent's children, in the order local_parentmanager lists them (by name).
     *
     * @param int $userid The parent.
     * @return \stdClass[] Full user records, keyed by id. Deleted users are left out.
     */
    public static function children(int $userid): array {
        if (!self::is_parent($userid)) {
            return [];
        }
        $children = [];
        foreach (local_parentmanager_get_children($userid) as $record) {
            $user = \core_user::get_user((int) $record->id);
            if ($user && empty($user->deleted)) {
                $children[(int) $user->id] = $user;
            }
        }
        return $children;
    }

    /**
     * Whose dashboard to show: the one asked for when the user may see it, else the one shown
     * last in this session, else the user's own (when they have courses) or their first child's.
     * The choice is kept in the session.
     *
     * @param int $userid The parent.
     * @param \stdClass[] $children From children().
     * @param bool $own Whether the parent has a dashboard of their own (courses of their own).
     * @param int $requested The user asked for, 0 for none.
     * @return int A child's id, the parent's own id, or 0 when there is nothing to show.
     */
    public static function choose(int $userid, array $children, bool $own, int $requested): int {
        global $SESSION;
        $allowed = array_map('intval', array_keys($children));
        if ($own) {
            array_unshift($allowed, $userid);
        }
        $remembered = isset($SESSION->block_smooth_dashboard_child) ? (int) $SESSION->block_smooth_dashboard_child : 0;
        foreach ([$requested, $remembered] as $candidate) {
            if ($candidate && in_array($candidate, $allowed, true)) {
                if (isset($SESSION)) {
                    $SESSION->block_smooth_dashboard_child = $candidate;
                }
                return $candidate;
            }
        }
        return $allowed[0] ?? 0;
    }
}
