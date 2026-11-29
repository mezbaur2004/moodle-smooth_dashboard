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

namespace block_smooth_dashboard\output;

use block_smooth_dashboard\local\content;
use block_smooth_dashboard\local\grades;

/**
 * Tests for the parent view: who gets it, whose dashboard it shows, and what a child's shows.
 *
 * @package    block_smooth_dashboard
 * @category   test
 * @copyright  2026 Pedago Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\block_smooth_dashboard\output\parent_view::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\block_smooth_dashboard\local\parents::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\block_smooth_dashboard\local\content::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\block_smooth_dashboard\local\grades::class)]
final class parent_view_test extends \advanced_testcase {
    /**
     * Skip without local_parentmanager.
     */
    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        if (!\core_component::get_component_directory('local_parentmanager')) {
            $this->markTestSkipped('local_parentmanager is not installed.');
        }
        require_once($CFG->dirroot . '/local/parentmanager/lib.php');
        $this->resetAfterTest();
    }

    /**
     * A parent with children.
     *
     * @param \stdClass[] $children
     * @return \stdClass
     */
    private function parent(array $children): \stdClass {
        $parent = $this->getDataGenerator()->create_user(['firstname' => 'Karim']);
        local_parentmanager_mark_as_parents([$parent->id]);
        if ($children) {
            local_parentmanager_assign_children($parent->id, array_column($children, 'id'));
        }
        return $parent;
    }

    public function test_who_gets_the_parent_view(): void {
        global $SESSION;
        $dg = $this->getDataGenerator();
        $course = $dg->create_course();
        $anika = $dg->create_and_enrol($course, 'student', ['firstname' => 'Anika']);
        $sazzad = $dg->create_and_enrol($course, 'student', ['firstname' => 'Sazzad']);
        $stranger = $dg->create_and_enrol($course, 'student');
        $parent = $this->parent([$anika, $sazzad]);

        // Students and teachers are not parents: the usual dashboard.
        $this->setUser($anika);
        $this->assertNull(parent_view::for_user(null, 0));

        // A parent sees their first child (by name), any of their children when asked, never anyone else.
        $this->setUser($parent);
        $SESSION->block_smooth_dashboard_child = null;
        $this->assertEquals($anika->id, parent_view::for_user(null, 0)->get_child()->id);
        $this->assertEquals($sazzad->id, parent_view::for_user(null, (int) $sazzad->id)->get_child()->id);
        // The choice is remembered, and someone else's child is ignored.
        $this->assertEquals($sazzad->id, parent_view::for_user(null, 0)->get_child()->id);
        $this->assertEquals($sazzad->id, parent_view::for_user(null, (int) $stranger->id)->get_child()->id);
        $this->assertCount(2, parent_view::for_user(null, 0)->views($GLOBALS['PAGE']->get_renderer('block_smooth_dashboard')));

        // Switched off: the usual dashboard.
        set_config('showparents', 0, 'block_smooth_dashboard');
        $this->assertNull(parent_view::for_user(null, 0));
        set_config('showparents', 1, 'block_smooth_dashboard');

        // A parent with courses of their own starts on their own dashboard, and can go to their child's.
        $dg->enrol_user($parent->id, $course->id, 'editingteacher');
        $SESSION->block_smooth_dashboard_child = null;
        $view = parent_view::for_user(null, 0);
        $this->assertTrue($view->is_own());
        $this->assertTrue($view->has_own());
        $this->assertEquals($anika->id, parent_view::for_user(null, (int) $anika->id)->get_child()->id);
        $this->assertTrue(parent_view::for_user(null, (int) $parent->id)->is_own());
    }

    public function test_parent_without_children(): void {
        $dg = $this->getDataGenerator();
        $parent = $this->parent([]);
        $this->setUser($parent);
        // Nobody to look at: a message, rather than an empty dashboard.
        $view = parent_view::for_user(null, 0);
        $this->assertNull($view->get_child());
        $html = $view->render($GLOBALS['PAGE']->get_renderer('block_smooth_dashboard'));
        $this->assertStringContainsString(get_string('nochildren', 'block_smooth_dashboard'), $html);
        $app = mobile::block_data();
        $this->assertSame('parent', $app['template']);
        $this->assertSame('1', $app['otherdata']['nochildren']);

        // With courses of their own and no children: the usual dashboard.
        $dg->enrol_user($parent->id, $dg->create_course()->id, 'student');
        $this->assertNull(parent_view::for_user(null, 0));
    }

    public function test_child_dashboard_is_the_childs_own_and_read_only(): void {
        global $SESSION;
        $dg = $this->getDataGenerator();
        $course = $dg->create_course(['fullname' => 'Physics', 'enablecompletion' => 1]);
        $anika = $dg->create_and_enrol($course, 'student', ['firstname' => 'Anika']);
        $teacher = $dg->create_and_enrol($course, 'editingteacher', ['firstname' => 'Nusrat', 'lastname' => 'Jahan']);
        $dg->create_module('assign', ['course' => $course->id, 'name' => 'Essay', 'duedate' => time() + DAYSECS,
            'completion' => COMPLETION_TRACKING_MANUAL]);
        // A grade Anika can see, and one hidden from her.
        $shown = \grade_item::fetch(['id' => $dg->create_grade_item(['courseid' => $course->id, 'itemname' => 'Term test',
            'grademax' => 20])->id]);
        $hidden = \grade_item::fetch(['id' => $dg->create_grade_item(['courseid' => $course->id, 'itemname' => 'Hidden mark',
            'grademax' => 10])->id]);
        $hidden->set_hidden(1);
        $shown->update_final_grade($anika->id, 15, 'test');
        $hidden->update_final_grade($anika->id, 9, 'test');
        grade_regrade_final_grades($course->id);
        $parent = $this->parent([$anika]);

        // What Anika sees of her grades.
        $this->setUser($anika);
        $own = content::build();
        $owngrades = grades::for_course($course, (int) $anika->id);
        $this->assertSame(['Essay', 'Term test'], array_column($owngrades['items'], 'name'));
        $this->assertSame([null, '15.00 / 20.00'], array_column($owngrades['items'], 'grade'));
        $this->assertNull($owngrades['total'], 'The total contains a hidden grade.');

        // Her parent sees the same.
        $this->setUser($parent);
        $SESSION->block_smooth_dashboard_child = null;
        $data = content::build_for_child($anika);
        $this->assertSame($own['deadlines'], $data['deadlines']);
        $this->assertSame($owngrades, $data['courses'][0]['grades']);
        $this->assertSame([['name' => 'Nusrat Jahan', 'messageurl' => null]], $data['courses'][0]['teachers']);

        // Read-only: nothing links into the course or its activities.
        $html = parent_view::for_user(null, 0)->render($GLOBALS['PAGE']->get_renderer('block_smooth_dashboard'));
        $this->assertStringContainsString('Physics', $html);
        $this->assertStringContainsString('Essay', $html);
        $this->assertStringContainsString('15.00 / 20.00', $html);
        $this->assertStringNotContainsString('Hidden mark', $html);
        $this->assertStringNotContainsString('/course/view.php', $html);
        $this->assertStringNotContainsString('/mod/', $html);

        // The app gets the same child, as plain text.
        $app = mobile::block_data();
        $this->assertSame('parent', $app['template']);
        $children = json_decode($app['otherdata']['children'], true);
        $this->assertSame(fullname($anika), $children[0]['name']);
        $this->assertSame('Physics', $children[0]['courses'][0]['name']);
        $this->assertSame([['name' => 'Term test', 'grade' => '15.00 / 20.00']], $children[0]['courses'][0]['grades']);
    }
}
