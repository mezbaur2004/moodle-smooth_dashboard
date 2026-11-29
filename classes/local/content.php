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
 * Everything the dashboard shows the current user.
 *
 * @package    block_smooth_dashboard
 * @copyright  2026 Pedago Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_smooth_dashboard\local;

/**
 * Collects the current user's dashboard from each source, for the sections switched on in the
 * site settings. Raw values only (timestamps, numbers); output\dashboard formats them.
 */
class content {
    /**
     * Build the current user's dashboard.
     *
     * @param int|null $now The current time (for tests).
     * @return array With now, classes, deadlines, courses (cards), rankings and the show flags
     *     of each section. A section that is switched off is null.
     */
    public static function build(?int $now = null): array {
        global $USER;
        $now = $now ?? time();
        $userid = (int) $USER->id;
        $enrolled = courses::enrolled();
        $inprogress = courses::in_progress($enrolled, $userid);

        $data = [
            'now' => $now,
            'greeting' => config::show('greeting'),
            'classes' => null,
            'shownextclass' => config::show('nextclass'),
            'showclasses' => config::show('classes'),
            'deadlines' => null,
            'courses' => null,
            'rankings' => null,
            'attendance' => [],
            'coursestotal' => 0,
            'rooms' => [],
        ];

        // Parents and staff with no courses of their own (the operations account, for example)
        // would only see "No classes scheduled" and "No courses in progress", which a parent reads
        // as "my child has no classes". The block shows nothing for them: the Learning Hub shows a
        // parent their children.
        if (!$enrolled) {
            return ['greeting' => false, 'shownextclass' => false, 'showclasses' => false] + $data;
        }

        if ($data['shownextclass'] || $data['showclasses']) {
            // Classes of every course the user can access, not only those in progress: a course
            // can hold classes before its start date.
            $data['classes'] = schedule::upcoming(
                $enrolled,
                config::number('classescount') + 1,
                config::number('classesdays'),
                $now
            );
        }
        if ($data['shownextclass']) {
            // Shown on the Next class card when there is no class with a time.
            $data['rooms'] = schedule::rooms($enrolled, config::number('classescount'));
        }

        if (config::show('deadlines')) {
            $data['deadlines'] = deadlines::upcoming(
                config::deadline_modules(),
                config::number('deadlinesdays'),
                config::number('overduedays'),
                config::number('deadlinescount'),
                $now,
                $enrolled
            );
        }

        $shown = array_slice($inprogress, 0, config::number('coursescount'), true);
        if (config::show('courses')) {
            $data['courses'] = [];
            foreach ($shown as $course) {
                $data['courses'][] = courses::card($course, $userid, config::number('todocount'), $now);
            }
            $data['coursestotal'] = count($inprogress);
        }
        if (config::show('leaderboard') && rankings::available()) {
            // The same courses as the cards, so the section stays short.
            $data['rankings'] = rankings::for_courses($shown);
        }
        if (config::show('attendance') && config::show('courses') && attendance::available()) {
            $data['attendance'] = attendance::for_courses($shown, $userid);
        }
        return $data;
    }

    /**
     * Build a child's dashboard for their parent (the current user), read-only: what the child
     * sees of their classes, what is due and their courses, judged by the child's own access,
     * groups, overrides and extensions. Course cards add the child's grades (only those the
     * child can see), teachers and the progress report, and every course in progress gets one,
     * including courses the child removed from view. Leaderboards are left out: they are written
     * for the student looking at them.
     *
     * @param \stdClass|null $child The child, null for a parent with no children linked.
     * @param int|null $now The current time (for tests).
     * @return array Like build(), with child; showclasses covers both class sections, and each
     *     card has grades (see grades::for_course()), teachers and reporturl.
     */
    public static function build_for_child(?\stdClass $child, ?int $now = null): array {
        global $USER;
        $now = $now ?? time();
        $data = [
            'now' => $now,
            'child' => $child,
            'greeting' => config::show('greeting'),
            'classes' => null,
            'shownextclass' => false,
            'showclasses' => config::show('nextclass') || config::show('classes'),
            'deadlines' => null,
            'courses' => null,
            'rankings' => null,
            'attendance' => [],
            'coursestotal' => 0,
            'rooms' => [],
        ];
        if (!$child) {
            return ['showclasses' => false] + $data;
        }
        $childid = (int) $child->id;
        $enrolled = courses::enrolled_for($childid);
        $inprogress = courses::in_progress($enrolled, $childid, true);

        if ($data['showclasses']) {
            $data['classes'] = schedule::upcoming(
                $enrolled,
                config::number('classescount') + 1,
                config::number('classesdays'),
                $now,
                $childid
            );
            $data['rooms'] = schedule::rooms($enrolled, config::number('classescount'), $childid);
        }
        if (config::show('deadlines')) {
            $data['deadlines'] = deadlines::upcoming(
                config::deadline_modules(),
                config::number('deadlinesdays'),
                config::number('overduedays'),
                config::number('deadlinescount'),
                $now,
                null,
                $child
            );
        }
        if (config::show('courses')) {
            $data['courses'] = [];
            foreach ($inprogress as $course) {
                $card = courses::card($course, $childid, config::number('todocount'), $now);
                $card['grades'] = grades::for_course($course, $childid);
                $card['teachers'] = teachers::for_course($course, $childid, (int) $USER->id);
                $card['reporturl'] = self::report_url($childid, (int) $course->id);
                $data['courses'][] = $card;
            }
            $data['coursestotal'] = count($inprogress);
            if (config::show('attendance') && attendance::available()) {
                $data['attendance'] = attendance::for_courses($inprogress, $childid);
            }
        }
        return $data;
    }

    /**
     * The child's progress report for a course in local_academicreports, which checks that the
     * viewer is the child's parent.
     *
     * @param int $childid
     * @param int $courseid
     * @return string|null Null without local_academicreports, or when the child is not a student
     *     in the course (the report page would not offer it).
     */
    protected static function report_url(int $childid, int $courseid): ?string {
        if (
            !\core_component::get_component_directory('local_academicreports')
                || !class_exists(\local_academicreports\local\access::class)
                || !method_exists(\local_academicreports\local\access::class, 'is_student_in_course')
                || !\local_academicreports\local\access::is_student_in_course($childid, $courseid)
        ) {
            return null;
        }
        return (new \moodle_url('/local/academicreports/index.php', ['childid' => $childid, 'childcourseid' => $courseid]))
            ->out(false);
    }

    /**
     * Whether there is nothing at all to show.
     *
     * @param array $data From build().
     * @return bool
     */
    public static function is_empty(array $data): bool {
        return !$data['greeting'] && empty($data['classes']) && empty($data['deadlines']) && empty($data['courses'])
            && empty($data['rankings']);
    }
}
