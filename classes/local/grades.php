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
 * A student's grades in a course, for their parent.
 *
 * @package    block_smooth_dashboard
 * @copyright  2026 Pedago Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_smooth_dashboard\local;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/gradelib.php');
require_once($CFG->dirroot . '/grade/lib.php');

/**
 * A student's grades as their own user report shows them, never more.
 *
 * The rules are the user report's for a student (gradereport_user, as the student): nothing when
 * the course does not show the gradebook to students or the student may not view their grades;
 * no hidden categories, items or grades (hidden until a date included); no activities hidden
 * from the student (restricted ones that the student sees greyed out keep their grade); and
 * totals that contain hidden grades blanked, recalculated without them or shown as they are, as
 * the course's "Hide totals if they contain hidden items" setting says, with the student's own
 * range. Grades are displayed as the gradebook displays them (real, percentage or letter).
 */
class grades {
    /** @var int The user report's report_user_showhiddenitems: hide everything hidden (GRADE_REPORT_USER_HIDE_HIDDEN). */
    private const HIDE_HIDDEN = 0;

    /** @var int The same: show what is hidden until a date (GRADE_REPORT_USER_HIDE_UNTIL, the default). */
    private const HIDE_UNTIL = 1;

    /**
     * The student's grades in a course.
     *
     * @param \stdClass $course With showgrades when known.
     * @param int $userid The student.
     * @return array|null Null when the student cannot see their grades in the course. Otherwise
     *     with total (text, or null when there is none to show) and items (each with name and
     *     grade, the grade null when there is none yet), in gradebook order. Texts are HTML-safe.
     */
    public static function for_course(\stdClass $course, int $userid): ?array {
        global $CFG;
        $courseid = (int) $course->id;
        $showgrades = property_exists($course, 'showgrades') ? $course->showgrades : get_course($courseid)->showgrades;
        if (empty($showgrades) || !has_capability('moodle/grade:view', \context_course::instance($courseid), $userid)) {
            return null;
        }
        $items = \grade_item::fetch_all(['courseid' => $courseid]) ?: [];
        $courseitem = null;
        foreach ($items as $item) {
            if ($item->is_course_item()) {
                $courseitem = $item;
            }
        }
        // A hidden category hides everything in it (as the report's hidden items setting says); the
        // course's own category (the course total's) hides the whole report.
        $showhidden = (int) grade_get_setting(
            $courseid,
            'report_user_showhiddenitems',
            $CFG->grade_report_user_showhiddenitems ?? self::HIDE_UNTIL
        );
        $categories = \grade_category::fetch_all(['courseid' => $courseid]) ?: [];
        $top = $courseitem ? ($categories[(int) $courseitem->iteminstance] ?? null) : null;
        if (!$top || self::hides($top, $showhidden)) {
            return ['total' => null, 'items' => []];
        }
        $grades = self::user_grades($items, $courseid, $userid);
        $setting = (int) grade_get_setting(
            $courseid,
            'report_user_showtotalsifcontainhidden',
            $CFG->grade_report_user_showtotalsifcontainhidden ?? GRADE_REPORT_HIDE_TOTAL_IF_CONTAINS_HIDDEN
        );
        $affected = $setting === GRADE_REPORT_SHOW_REAL_TOTAL_IF_CONTAINS_HIDDEN ? null : self::hiding_affected($items, $grades);

        $modinfo = get_fast_modinfo($course, $userid);
        uasort($items, function (\grade_item $a, \grade_item $b) {
            return $a->sortorder <=> $b->sortorder;
        });
        $rows = [];
        foreach ($items as $itemid => $item) {
            if ($item->is_course_item() || $item->is_category_item()) {
                continue;
            }
            if ($item->gradetype != GRADE_TYPE_VALUE && $item->gradetype != GRADE_TYPE_SCALE) {
                continue;
            }
            if (!in_array($item->itemtype, ['mod', 'manual'], true) || (!empty($item->outcomeid) && empty($CFG->enableoutcomes))) {
                continue;
            }
            if ($grades[$itemid]->is_hidden() || self::in_hidden_category($item, $categories, $showhidden)) {
                continue;
            }
            if ($item->itemtype === 'mod') {
                $cm = $modinfo->instances[$item->itemmodule][$item->iteminstance] ?? null;
                // As the user report: an activity hidden from the student hides its grade, one that
                // they see greyed out (with its restrictions) does not.
                if (!$cm || (!$cm->uservisible && (!$cm->visible || !$cm->availableinfo))) {
                    continue;
                }
            }
            [$value, $item] = self::as_shown($item, $grades[$itemid], $affected, $setting);
            $rows[] = [
                'name' => $item->get_name(),
                'grade' => $value === null ? null : self::text($value, $item),
            ];
        }

        $total = null;
        if (!$grades[$courseitem->id]->is_hidden()) {
            [$value, $item] = self::as_shown($courseitem, $grades[$courseitem->id], $affected, $setting);
            $total = $value === null ? null : self::text($value, $item);
        }
        return ['total' => $total, 'items' => $rows];
    }

    /**
     * A grade as the gradebook displays it; out of the maximum when shown as a number.
     *
     * @param float $value
     * @param \grade_item $item With the bounds to show it in.
     * @return string HTML-safe.
     */
    public static function text(float $value, \grade_item $item): string {
        $text = grade_format_gradevalue($value, $item, true);
        if ($item->gradetype == GRADE_TYPE_VALUE && (int) $item->get_displaytype() === GRADE_DISPLAY_TYPE_REAL) {
            return get_string('gradeoutof', 'block_smooth_dashboard', (object) [
                'grade' => $text,
                'max' => grade_format_gradevalue((float) $item->grademax, $item, true),
            ]);
        }
        return $text;
    }

    /**
     * The student's grade for every item, an empty one where they have none.
     *
     * @param \grade_item[] $items Keyed by id.
     * @param int $courseid
     * @param int $userid
     * @return \grade_grade[] Keyed by item id, each with its grade_item.
     */
    protected static function user_grades(array $items, int $courseid, int $userid): array {
        global $DB;
        $grades = [];
        $records = $DB->get_records_sql(
            "SELECT g.*
               FROM {grade_grades} g
               JOIN {grade_items} gi ON gi.id = g.itemid
              WHERE g.userid = :userid AND gi.courseid = :courseid",
            ['userid' => $userid, 'courseid' => $courseid]
        );
        foreach ($records as $record) {
            $grades[(int) $record->itemid] = new \grade_grade($record, false);
        }
        foreach ($items as $itemid => $item) {
            if (!isset($grades[$itemid])) {
                $grades[$itemid] = new \grade_grade(['userid' => $userid, 'itemid' => $itemid], false);
            }
            $grades[$itemid]->grade_item = $item;
        }
        return array_intersect_key($grades, $items);
    }

    /**
     * What hidden grades change for the student, as the user report works it out.
     *
     * @param \grade_item[] $items
     * @param \grade_grade[] $grades From user_grades().
     * @return array From grade_grade::get_hiding_affected().
     */
    protected static function hiding_affected(array $items, array $grades): array {
        // It changes the bounds of the items it recalculates: give it copies.
        $copies = [];
        $copygrades = [];
        foreach ($items as $itemid => $item) {
            $copies[$itemid] = clone $item;
        }
        foreach ($grades as $itemid => $grade) {
            $copygrades[$itemid] = clone $grade;
            $copygrades[$itemid]->grade_item = $copies[$itemid];
        }
        return \grade_grade::get_hiding_affected($copygrades, $copies);
    }

    /**
     * A grade and the item to display it with, as the student's user report shows them: their
     * own range, and hidden grades taken out of totals as the course setting says (the grade is
     * null when it is blanked).
     *
     * @param \grade_item $item
     * @param \grade_grade $grade
     * @param array|null $affected From hiding_affected(), null when totals are shown as they are.
     * @param int $setting The course's report_user_showtotalsifcontainhidden.
     * @return array The grade (float or null) and a copy of the item with the bounds.
     */
    protected static function as_shown(\grade_item $item, \grade_grade $grade, ?array $affected, int $setting): array {
        $value = $grade->finalgrade;
        $min = $item->grademin;
        $max = $item->grademax;
        if (!empty($grade->id)) {
            $min = $grade->get_grade_min();
            $max = $grade->get_grade_max();
        }
        if ($affected !== null) {
            $id = (int) $item->id;
            $altered = array_key_exists($id, $affected['altered']);
            $bounds = $altered || array_key_exists($id, $affected['alteredgrademin'])
                || array_key_exists($id, $affected['alteredgrademax'])
                || array_key_exists($id, $affected['alteredaggregationstatus'])
                || array_key_exists($id, $affected['alteredaggregationweight']);
            $unknown = !$bounds && array_key_exists($id, $affected['unknowngrades']);
            if ((!$setting && $altered) || (!$setting && $unknown)) {
                $value = null;
            } else if ($bounds || $unknown) {
                if ($altered) {
                    $value = $affected['altered'][$id];
                } else if ($unknown) {
                    $value = $affected['unknowngrades'][$id];
                }
                $min = $affected['alteredgrademin'][$id] ?? $min;
                $max = $affected['alteredgrademax'][$id] ?? $max;
            }
        }
        $shown = clone $item;
        $shown->grademin = $min;
        $shown->grademax = $max;
        return [$value === null ? null : (float) $value, $shown];
    }

    /**
     * Whether an item is in a category that hides it, at any level.
     *
     * @param \grade_item $item
     * @param \grade_category[] $categories Keyed by id.
     * @param int $showhidden The course's report_user_showhiddenitems.
     * @return bool
     */
    protected static function in_hidden_category(\grade_item $item, array $categories, int $showhidden): bool {
        $categoryid = (int) $item->categoryid;
        $seen = [];
        while ($categoryid && isset($categories[$categoryid]) && !isset($seen[$categoryid])) {
            $seen[$categoryid] = true;
            if (self::hides($categories[$categoryid], $showhidden)) {
                return true;
            }
            $categoryid = (int) $categories[$categoryid]->parent;
        }
        return false;
    }

    /**
     * Whether a hidden category hides what is in it from the student, as in the user report.
     *
     * @param \grade_category $category
     * @param int $showhidden The course's report_user_showhiddenitems.
     * @return bool
     */
    protected static function hides(\grade_category $category, int $showhidden): bool {
        return $category->is_hidden() && ($showhidden === self::HIDE_HIDDEN
            || ($showhidden === self::HIDE_UNTIL && !$category->is_hiddenuntil()));
    }
}
