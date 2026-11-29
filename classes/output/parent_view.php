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
 * The dashboard of a parent.
 *
 * @package    block_smooth_dashboard
 * @copyright  2026 Pedago Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_smooth_dashboard\output;

use block_smooth_dashboard\local\content;
use block_smooth_dashboard\local\courses;
use block_smooth_dashboard\local\parents;
use core\output\renderer_base;

/**
 * What a parent (local_parentmanager) sees: one of their children's dashboards, read-only, with
 * a switch between their children. A parent with courses of their own can switch to their own
 * dashboard too, which is the usual dashboard. Everyone else is not a parent_view at all.
 */
class parent_view {
    /** @var int The parent. */
    protected int $userid;

    /** @var \stdClass[] Their children, keyed by id. */
    protected array $children;

    /** @var bool Whether they have courses of their own. */
    protected bool $own;

    /** @var int Whose dashboard is shown: a child's id, the parent's own, or 0 for nobody. */
    protected int $selected;

    /** @var int|null The current time (for tests). */
    protected ?int $now;

    /**
     * Constructor.
     *
     * @param int $userid
     * @param \stdClass[] $children
     * @param bool $own
     * @param int $selected
     * @param int|null $now
     */
    public function __construct(int $userid, array $children, bool $own, int $selected, ?int $now = null) {
        $this->userid = $userid;
        $this->children = $children;
        $this->own = $own;
        $this->selected = $selected;
        $this->now = $now;
    }

    /**
     * The current user's parent view, when they are a parent with someone to look at other than
     * themselves.
     *
     * @param int|null $now The current time (for tests).
     * @param int|null $requested Whose dashboard was asked for; by default the page parameter.
     * @return self|null Null for everyone else, and for a parent with no children linked but
     *     courses of their own: they get the usual dashboard.
     */
    public static function for_user(?int $now = null, ?int $requested = null): ?self {
        global $USER;
        $userid = (int) $USER->id;
        if (!isloggedin() || isguestuser() || !parents::is_parent($userid)) {
            return null;
        }
        $children = parents::children($userid);
        $own = (bool) courses::enrolled();
        if (!$children && $own) {
            return null;
        }
        $requested = $requested ?? optional_param(parents::PARAM, 0, PARAM_INT);
        return new self($userid, $children, $own, parents::choose($userid, $children, $own, $requested), $now);
    }

    /**
     * Whether the parent's own dashboard is the one shown.
     *
     * @return bool
     */
    public function is_own(): bool {
        return $this->selected === $this->userid;
    }

    /**
     * The child whose dashboard is shown.
     *
     * @return \stdClass|null Null when the parent's own is shown, or they have no children.
     */
    public function get_child(): ?\stdClass {
        return $this->is_own() ? null : ($this->children[$this->selected] ?? null);
    }

    /**
     * The parent's children.
     *
     * @return \stdClass[] Keyed by id.
     */
    public function get_children(): array {
        return $this->children;
    }

    /**
     * Whether the parent has courses of their own.
     *
     * @return bool
     */
    public function has_own(): bool {
        return $this->own;
    }

    /**
     * The dashboards to switch between: each child, then the parent's own when they have one.
     *
     * @param renderer_base $output
     * @return array[] Each with id, name, picture (HTML), url, active and own.
     */
    public function views(renderer_base $output): array {
        global $PAGE;
        if (!$this->children) {
            return [];
        }
        $base = $PAGE->has_set_url() ? $PAGE->url : new \moodle_url('/my/index.php');
        $views = [];
        foreach ($this->children as $child) {
            $views[] = [
                'id' => (int) $child->id,
                'name' => fullname($child),
                'picture' => $output->user_picture($child, ['size' => 35, 'link' => false, 'alttext' => false]),
                'url' => (new \moodle_url($base, [parents::PARAM => $child->id]))->out(false),
                'active' => (int) $child->id === $this->selected,
                'own' => false,
            ];
        }
        if ($this->own) {
            $views[] = [
                'id' => $this->userid,
                'name' => get_string('mydashboard', 'block_smooth_dashboard'),
                'picture' => '',
                'url' => (new \moodle_url($base, [parents::PARAM => $this->userid]))->out(false),
                'active' => $this->is_own(),
                'own' => true,
            ];
        }
        return $views;
    }

    /**
     * The block's HTML: the parent's own dashboard under the switch, or a child's.
     *
     * @param renderer_base $output
     * @return string
     */
    public function render(renderer_base $output): string {
        $views = $this->views($output);
        if ($this->is_own()) {
            $html = $output->render_from_template('block_smooth_dashboard/children', [
                'views' => $views,
                'hasviews' => (bool) $views,
                'standalone' => true,
            ]);
            $data = content::build($this->now);
            return $html . (content::is_empty($data) ? '' : $output->render(new dashboard($data)));
        }
        return $output->render(new child_dashboard(content::build_for_child($this->get_child(), $this->now), $views));
    }
}
