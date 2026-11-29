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
 * A child's dashboard for their parent, ready for its template.
 *
 * @package    block_smooth_dashboard
 * @copyright  2026 Pedago Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_smooth_dashboard\output;

use core\output\renderer_base;

/**
 * Formats content::build_for_child() for the block_smooth_dashboard/parent template and the
 * Moodle app. The parent cannot open their child's courses or activities, so nothing links to
 * them: the only links are to message a teacher and to the progress report.
 */
class child_dashboard extends dashboard {
    /** @var array[] The dashboards the parent can switch between, from parent_view::views(). */
    protected array $views;

    /**
     * Constructor.
     *
     * @param array $data From content::build_for_child().
     * @param array[] $views From parent_view::views().
     */
    public function __construct(array $data, array $views = []) {
        parent::__construct($data);
        $this->views = $views;
    }

    /**
     * Template context.
     *
     * @param renderer_base $output
     * @return array
     */
    public function export_for_template(renderer_base $output): array {
        $child = $this->data['child'];
        $classes = $this->export_classes();
        $deadlines = $this->export_deadlines();
        $courses = $this->export_courses();
        $greeting = null;
        if ($this->data['greeting']) {
            $greeting = $this->export_greeting($classes, $deadlines);
            if (!$child) {
                $greeting['chips'] = [];
            }
            $greeting['summarylabel'] = $child ? get_string('childsummary', 'block_smooth_dashboard', fullname($child)) : '';
        }
        $context = [
            'uniqid' => \html_writer::random_id('smooth-dashboard-'),
            'style' => \block_smooth_dashboard\local\config::accent_style(),
            'greeting' => $greeting,
            'views' => $this->views,
            'hasviews' => (bool) $this->views,
            'child' => $child ? ['id' => (int) $child->id, 'name' => fullname($child)] : null,
            'showclasses' => $this->data['showclasses'],
            'classes' => $classes,
            'hasclasses' => (bool) $classes,
            'rooms' => array_values($this->data['rooms'] ?? []),
            'showdeadlines' => $this->data['deadlines'] !== null,
            'deadlines' => $deadlines,
            'hasdeadlines' => (bool) $deadlines,
            'showcourses' => $this->data['courses'] !== null,
            'courses' => $courses,
            'hascourses' => (bool) $courses,
        ];
        $context['hasrooms'] = (bool) $context['rooms'];
        $context['showside'] = $context['showclasses'] || $context['showdeadlines'];
        return $context;
    }

    /**
     * Upcoming classes, the next one first, with "Live now" and "Starting soon" as of now.
     *
     * @return array[]
     */
    protected function export_classes(): array {
        $rows = [];
        foreach (parent::export_classes() as $row) {
            $row['soon'] = !$row['islive'] && $row['start'] - $this->now <= self::SOON_SECS;
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * Course cards with the child's grades, teachers and progress report.
     *
     * @return array[]
     */
    protected function export_courses(): array {
        $cards = [];
        foreach (parent::export_courses() as $card) {
            $grades = $card['grades'] ?? null;
            $items = [];
            foreach ($grades['items'] ?? [] as $item) {
                $items[] = ['name' => $item['name'], 'grade' => $item['grade'], 'graded' => $item['grade'] !== null];
            }
            $card['gradetotal'] = $grades && $grades['total'] !== null
                ? get_string('coursetotal', 'block_smooth_dashboard', $grades['total']) : null;
            $card['gradeitems'] = $items;
            $card['hasgradeitems'] = (bool) $items;
            $card['gradecount'] = count($items);
            $card['teachers'] = array_values($card['teachers'] ?? []);
            $card['hasteachers'] = (bool) $card['teachers'];
            $card['reporturl'] = $card['reporturl'] ?? null;
            $card['hasmeta'] = $card['hasmeta'] || $card['done'] || $card['gradetotal'];
            unset($card['grades']);
            $cards[] = $card;
        }
        return $cards;
    }
}
