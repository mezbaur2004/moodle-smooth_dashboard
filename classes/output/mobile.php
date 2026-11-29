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
 * Moodle app support.
 *
 * @package    block_smooth_dashboard
 * @copyright  2026 Pedago Academy
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_smooth_dashboard\output;

use block_smooth_dashboard\local\content;
use core\output\renderer_base;

/**
 * The dashboard on the Moodle app's Dashboard, with the same sections as on the website.
 *
 * The data goes to the app as plain text in otherdata; the app's template escapes it. A small
 * script keeps the countdown ticking, and stops when the block leaves the screen. The script uses
 * the device's clock: the app keeps block content for a while, so the server's time when the
 * content was made would not be the time now.
 *
 * A parent with no courses of their own gets their children's dashboards one under the other
 * instead, read-only and without a script (the app has no page parameter to switch between
 * children). A parent with courses of their own gets their own dashboard, as everyone else.
 */
class mobile {
    /**
     * The block.
     *
     * @param array $args From the app.
     * @return array
     */
    public static function mobile_block_view(array $args): array {
        $block = self::block_data();
        $parent = $block['template'] === 'parent';
        return [
            'templates' => [['id' => 'main', 'html' => $parent ? self::parent_template() : self::template()]],
            'javascript' => $parent ? '' : self::javascript(),
            'otherdata' => $block['otherdata'],
        ];
    }

    /**
     * What the block shows the current user in the app.
     *
     * @param int|null $now The current time (for tests).
     * @return array With template (main, or parent for a parent's children) and otherdata.
     */
    public static function block_data(?int $now = null): array {
        global $PAGE;
        $otherdata = ['show' => self::flag(false)];
        if (isloggedin() && !isguestuser()) {
            $PAGE->set_context(\context_system::instance());
            $parentview = parent_view::for_user($now, 0);
            if ($parentview && !$parentview->has_own()) {
                return [
                    'template' => 'parent',
                    'otherdata' => self::parent_otherdata($parentview, $PAGE->get_renderer('block_smooth_dashboard'), $now),
                ];
            }
            $data = content::build($now);
            if (!content::is_empty($data)) {
                $dashboard = new dashboard($data);
                $otherdata = self::otherdata($dashboard->export_for_template($PAGE->get_renderer('block_smooth_dashboard')));
            }
        }
        return ['template' => 'main', 'otherdata' => $otherdata];
    }

    /**
     * A parent's children, as plain text for the parent template.
     *
     * @param parent_view $view
     * @param renderer_base $output
     * @param int|null $now
     * @return array
     */
    public static function parent_otherdata(parent_view $view, renderer_base $output, ?int $now = null): array {
        $plain = [dashboard::class, 'plain'];
        $colors = ['overdue' => 'danger', 'today' => 'warning', 'tomorrow' => 'primary', 'open' => 'success'];
        $greeting = '';
        $children = [];
        foreach ($view->get_children() ?: [null] as $child) {
            $context = (new child_dashboard(content::build_for_child($child, $now)))->export_for_template($output);
            if ($context['greeting'] && !$greeting) {
                $greeting = json_encode(['text' => $context['greeting']['text'], 'date' => $context['greeting']['date']]);
            }
            if (!$child) {
                break;
            }
            $classes = [];
            foreach ($context['classes'] as $class) {
                $classes[] = ['name' => $plain($class['name']), 'course' => $plain($class['course']), 'day' => $class['day'],
                    'range' => $class['range']];
            }
            $deadlines = [];
            foreach ($context['deadlines'] as $item) {
                $deadlines[] = [
                    'name' => $plain($item['name']),
                    'course' => $plain($item['course']),
                    'modtype' => $item['modtype'],
                    'statustext' => $item['statustext'],
                    'color' => $colors[$item['status']] ?? 'medium',
                    'when' => $item['when'],
                    'notopen' => $item['actionable'] ? '' : get_string('notopenyet', 'block_smooth_dashboard'),
                ];
            }
            $courses = [];
            foreach ($context['courses'] as $card) {
                $todo = [];
                foreach ($card['todo'] as $item) {
                    $todo[] = ['name' => $plain($item['name'])];
                }
                $grades = [];
                foreach ($card['gradeitems'] as $item) {
                    if ($item['graded']) {
                        $grades[] = ['name' => $plain($item['name']), 'grade' => $plain($item['grade'])];
                    }
                }
                $courses[] = [
                    'name' => $plain($card['name']),
                    'hasprogress' => $card['hasprogress'],
                    'progresstext' => $card['hasprogress']
                        ? get_string('percentcomplete', 'block_smooth_dashboard', $card['progress']) : '',
                    'fraction' => $card['hasprogress'] ? $card['progress'] / 100 : 0,
                    'todotext' => $card['done'] ? get_string('alldone', 'block_smooth_dashboard') : $card['todotext'],
                    'todo' => $todo,
                    'attendance' => $card['attendance'] ? [
                        'text' => $card['attendance']['text'],
                        'color' => ['good' => 'success', 'fair' => 'warning', 'low' => 'danger'][$card['attendance']['level']],
                    ] : null,
                    'grade' => $card['gradetotal'] ? $plain($card['gradetotal']) : '',
                    'grades' => $grades,
                    'teachers' => implode(', ', array_column($card['teachers'], 'name')),
                ];
            }
            $children[] = [
                'name' => fullname($child),
                'chips' => $context['greeting'] ? $context['greeting']['chips'] : [],
                'showclasses' => $context['showclasses'],
                'classes' => $classes,
                'showdeadlines' => $context['showdeadlines'],
                'deadlines' => $deadlines,
                'showcourses' => $context['showcourses'],
                'courses' => $courses,
            ];
        }

        $strings = [];
        foreach (
            [
            'classes', 'duesoon', 'childcourses', 'noclasses', 'allcaughtup', 'nodeadlines', 'nocourses', 'upnext',
            'nochildren', 'teachers',
            ] as $identifier
        ) {
            $strings[$identifier] = get_string($identifier, 'block_smooth_dashboard');
        }
        return [
            'show' => self::flag(true),
            'greeting' => $greeting,
            'nochildren' => self::flag(!$children),
            'children' => json_encode($children),
            'strings' => json_encode($strings),
        ];
    }

    /**
     * The template context as plain text, each value a string as the app expects (arrays as JSON).
     *
     * @param array $context From dashboard::export_for_template().
     * @return array
     */
    public static function otherdata(array $context): array {
        $plain = [dashboard::class, 'plain'];
        $classes = json_decode($context['classesjson'], true) ?: [];
        $rooms = [];
        foreach ($context['rooms'] as $room) {
            $rooms[] = ['name' => $plain($room['name']), 'course' => $plain($room['course']), 'url' => $room['url']];
        }
        $deadlines = [];
        foreach ($context['deadlines'] as $item) {
            $deadlines[] = [
                'name' => $plain($item['name']),
                'course' => $plain($item['course']),
                'modtype' => $item['modtype'],
                'url' => $item['url'],
                'status' => $item['status'],
                'statustext' => $item['statustext'],
                'color' => [
                    'overdue' => 'danger', 'today' => 'warning', 'tomorrow' => 'primary', 'open' => 'success',
                    'tograde' => 'warning',
                ][$item['status']] ?? 'medium',
                'when' => $item['when'],
            ];
        }
        $courses = [];
        foreach ($context['courses'] as $card) {
            $todo = [];
            foreach ($card['todo'] as $item) {
                $todo[] = ['name' => $plain($item['name']), 'url' => $item['url']];
            }
            $courses[] = [
                'name' => $plain($card['name']),
                'url' => $card['url'],
                'hasprogress' => $card['hasprogress'],
                'progress' => (int) $card['progress'],
                'fraction' => $card['hasprogress'] ? $card['progress'] / 100 : 0,
                'todotext' => $card['todotext'],
                'todo' => $todo,
                'attendance' => $card['attendance'] ? [
                    'text' => $card['attendance']['text'],
                    'color' => ['good' => 'success', 'fair' => 'warning', 'low' => 'danger'][$card['attendance']['level']],
                ] : null,
                'rank' => $card['rank'] ? $card['rank']['text'] : '',
            ];
        }
        $rankings = [];
        foreach ($context['rankings'] as $board) {
            $rows = [];
            foreach ($board['rows'] as $row) {
                $rows[] = ['rank' => $row['rank'], 'name' => $row['name'], 'points' => $row['points'], 'isme' => $row['isme']];
            }
            $rankings[] = [
                'course' => $plain($board['course']),
                'url' => $board['url'],
                'rows' => $rows,
                'me' => $board['meoutside'] ? $board['metext'] : '',
            ];
        }

        $strings = [];
        foreach (
            [
            'nextclass', 'livenow', 'startingsoon', 'endsin', 'startsin', 'joinclass', 'joinnow', 'comingup', 'duesoon',
            'mycourses', 'leaderboards', 'noclasses', 'noclasses_help', 'nomoreclasses', 'allcaughtup', 'nodeadlines',
            'upnext', 'nocourses', 'classrooms', 'classrooms_help',
            ] as $identifier
        ) {
            $strings[$identifier] = get_string($identifier, 'block_smooth_dashboard');
        }
        $strings['days'] = get_string('unitdaysshort', 'block_smooth_dashboard');
        $strings['hours'] = get_string('durationhours', 'block_smooth_dashboard', (object) ['hours' => '{h}', 'minutes' => '{m}']);
        $strings['minutes'] = get_string('durationminutes', 'block_smooth_dashboard', '{m}');

        return [
            'show' => self::flag(true),
            // An object, or empty (false in the template) when the greeting is off.
            'greeting' => $context['greeting'] ? json_encode($context['greeting']) : '',
            'shownextclass' => self::flag($context['shownextclass']),
            'showclasses' => self::flag($context['showclasses']),
            'classes' => json_encode($classes),
            'rooms' => json_encode($rooms),
            'showdeadlines' => self::flag($context['showdeadlines']),
            'deadlines' => json_encode($deadlines),
            'showcourses' => self::flag($context['showcourses']),
            'courses' => json_encode($courses),
            'rankings' => json_encode($rankings),
            'strings' => json_encode($strings),
        ];
    }

    /**
     * A flag for otherdata. The app only decodes values that start with { or [, so "false" would
     * reach the template as a non-empty, true, string: flags are "1" or "".
     *
     * @param bool $value
     * @return string
     */
    public static function flag(bool $value): string {
        return $value ? '1' : '';
    }

    /**
     * The app template (Ionic and Angular). Values are interpolated, so the app escapes them.
     *
     * @return string
     */
    protected static function template(): string {
        return <<<'HTML'
<div *ngIf="CONTENT_OTHERDATA.show">
    <ion-item lines="none" *ngIf="CONTENT_OTHERDATA.greeting">
        <ion-label>
            <h2><strong>{{ CONTENT_OTHERDATA.greeting.text }}</strong></h2>
            <p>{{ CONTENT_OTHERDATA.greeting.date }}</p>
            <p>
                <ion-badge *ngFor="let chip of CONTENT_OTHERDATA.greeting.chips" color="light" class="ion-margin-end">
                    {{ chip.text }}
                </ion-badge>
            </p>
        </ion-label>
    </ion-item>

    <ng-container *ngIf="CONTENT_OTHERDATA.shownextclass">
        <ion-card *ngIf="sdCurrent() as next; else noClass" [color]="sdIsLive(next) ? 'danger' : 'primary'">
            <ion-card-header>
                <ion-card-subtitle>
                    {{ CONTENT_OTHERDATA.strings.nextclass }}
                    <ion-badge *ngIf="sdIsLive(next)" color="light">{{ CONTENT_OTHERDATA.strings.livenow }}</ion-badge>
                    <ion-badge *ngIf="sdIsSoon(next)" color="light">{{ CONTENT_OTHERDATA.strings.startingsoon }}</ion-badge>
                </ion-card-subtitle>
                <ion-card-title>{{ next.name }}</ion-card-title>
            </ion-card-header>
            <ion-card-content>
                <p>{{ next.course }}</p>
                <p>{{ next.day }} · {{ next.range }}</p>
                <h1 *ngIf="!sdIsLive(next)" class="ion-text-center ion-margin-vertical">
                    <strong>{{ sdCountdown(next) }}</strong>
                </h1>
                <h2 *ngIf="sdIsLive(next)" class="ion-text-center ion-margin-vertical">
                    {{ CONTENT_OTHERDATA.strings.endsin }} <strong>{{ sdEndsIn(next) }}</strong>
                </h2>
                <ion-button expand="block" color="light" core-link [href]="next.url" [capture]="true">
                    {{ sdIsLive(next) ? CONTENT_OTHERDATA.strings.joinnow : CONTENT_OTHERDATA.strings.joinclass }}
                </ion-button>
            </ion-card-content>
        </ion-card>
        <ng-template #noClass>
            <ion-card *ngIf="CONTENT_OTHERDATA.rooms.length; else noRooms">
                <ion-card-header>
                    <ion-card-subtitle>{{ CONTENT_OTHERDATA.strings.nextclass }}</ion-card-subtitle>
                    <ion-card-title>{{ CONTENT_OTHERDATA.strings.classrooms }}</ion-card-title>
                </ion-card-header>
                <ion-card-content>
                    <p>{{ CONTENT_OTHERDATA.strings.classrooms_help }}</p>
                    <ion-list>
                        <ion-item *ngFor="let room of CONTENT_OTHERDATA.rooms" button core-link [href]="room.url" [capture]="true"
                                detail="true">
                            <ion-label>
                                <h3>{{ room.name }}</h3>
                                <p>{{ room.course }}</p>
                            </ion-label>
                        </ion-item>
                    </ion-list>
                </ion-card-content>
            </ion-card>
        </ng-template>
        <ng-template #noRooms>
            <ion-card>
                <ion-card-header>
                    <ion-card-subtitle>{{ CONTENT_OTHERDATA.strings.nextclass }}</ion-card-subtitle>
                    <ion-card-title>{{ CONTENT_OTHERDATA.strings.noclasses }}</ion-card-title>
                </ion-card-header>
                <ion-card-content>{{ CONTENT_OTHERDATA.strings.noclasses_help }}</ion-card-content>
            </ion-card>
        </ng-template>
    </ng-container>

    <ion-list *ngIf="CONTENT_OTHERDATA.showclasses && sdLater().length">
        <ion-item-divider><ion-label><h2>{{ CONTENT_OTHERDATA.strings.comingup }}</h2></ion-label></ion-item-divider>
        <ion-item *ngFor="let item of sdLater()" button core-link [href]="item.url" [capture]="true" detail="true">
            <ion-label>
                <h3>{{ item.name }}</h3>
                <p>{{ item.course }}</p>
                <p>{{ item.day }} · {{ item.range }}</p>
            </ion-label>
        </ion-item>
    </ion-list>

    <ion-list *ngIf="CONTENT_OTHERDATA.showdeadlines">
        <ion-item-divider><ion-label><h2>{{ CONTENT_OTHERDATA.strings.duesoon }}</h2></ion-label></ion-item-divider>
        <ion-item *ngFor="let item of CONTENT_OTHERDATA.deadlines" button core-link [href]="item.url" [capture]="true">
            <ion-label>
                <h3>{{ item.name }}</h3>
                <p>{{ item.modtype }} · {{ item.course }}</p>
                <p>{{ item.when }}</p>
            </ion-label>
            <ion-badge slot="end" [color]="item.color">{{ item.statustext }}</ion-badge>
        </ion-item>
        <ion-item *ngIf="!CONTENT_OTHERDATA.deadlines.length" lines="none">
            <ion-label>
                <h3>{{ CONTENT_OTHERDATA.strings.allcaughtup }}</h3>
                <p>{{ CONTENT_OTHERDATA.strings.nodeadlines }}</p>
            </ion-label>
        </ion-item>
    </ion-list>

    <ion-list *ngIf="CONTENT_OTHERDATA.showcourses && CONTENT_OTHERDATA.courses.length">
        <ion-item-divider><ion-label><h2>{{ CONTENT_OTHERDATA.strings.mycourses }}</h2></ion-label></ion-item-divider>
        <ng-container *ngFor="let course of CONTENT_OTHERDATA.courses">
            <ion-item button core-link [href]="course.url" [capture]="true" lines="none">
                <ion-label>
                    <h3><strong>{{ course.name }}</strong></h3>
                    <p *ngIf="course.hasprogress">{{ course.progress }}%</p>
                </ion-label>
                <ion-badge slot="end" *ngIf="course.attendance" [color]="course.attendance.color">
                    {{ course.attendance.text }}
                </ion-badge>
                <ion-badge slot="end" *ngIf="course.rank" color="warning">{{ course.rank }}</ion-badge>
            </ion-item>
            <ion-progress-bar *ngIf="course.hasprogress" [value]="course.fraction" class="ion-padding-horizontal">
            </ion-progress-bar>
            <ion-item *ngFor="let item of course.todo" button core-link [href]="item.url" [capture]="true" lines="none">
                <ion-label><p>{{ CONTENT_OTHERDATA.strings.upnext }}: {{ item.name }}</p></ion-label>
            </ion-item>
        </ng-container>
    </ion-list>

    <ion-list *ngFor="let board of CONTENT_OTHERDATA.rankings">
        <ion-item-divider>
            <ion-label><h2>{{ CONTENT_OTHERDATA.strings.leaderboards }}: {{ board.course }}</h2></ion-label>
        </ion-item-divider>
        <ion-item *ngFor="let row of board.rows" [color]="row.isme ? 'light' : ''">
            <ion-badge slot="start" [color]="row.rank === 1 ? 'warning' : 'medium'">{{ row.rank }}</ion-badge>
            <ion-label>{{ row.name }}</ion-label>
            <ion-note slot="end">{{ row.points }}</ion-note>
        </ion-item>
        <ion-item *ngIf="board.me" lines="none"><ion-label><strong>{{ board.me }}</strong></ion-label></ion-item>
    </ion-list>
</div>
HTML;
    }

    /**
     * The app template for a parent's children (Ionic and Angular). Values are interpolated, so
     * the app escapes them. Nothing links into the children's courses: the parent cannot open them.
     *
     * @return string
     */
    protected static function parent_template(): string {
        return <<<'HTML'
<div *ngIf="CONTENT_OTHERDATA.show">
    <ion-item lines="none" *ngIf="CONTENT_OTHERDATA.greeting">
        <ion-label>
            <h2><strong>{{ CONTENT_OTHERDATA.greeting.text }}</strong></h2>
            <p>{{ CONTENT_OTHERDATA.greeting.date }}</p>
        </ion-label>
    </ion-item>

    <ion-item lines="none" *ngIf="CONTENT_OTHERDATA.nochildren">
        <ion-label class="ion-text-wrap"><p>{{ CONTENT_OTHERDATA.strings.nochildren }}</p></ion-label>
    </ion-item>

    <ng-container *ngFor="let child of CONTENT_OTHERDATA.children">
        <ion-item lines="full">
            <ion-label class="ion-text-wrap">
                <h2><strong>{{ child.name }}</strong></h2>
                <p *ngIf="child.chips.length">
                    <ion-badge *ngFor="let chip of child.chips" color="light" class="ion-margin-end">{{ chip.text }}</ion-badge>
                </p>
            </ion-label>
        </ion-item>

        <ion-list *ngIf="child.showclasses">
            <ion-item-divider><ion-label><h2>{{ CONTENT_OTHERDATA.strings.classes }}</h2></ion-label></ion-item-divider>
            <ion-item *ngFor="let item of child.classes">
                <ion-label class="ion-text-wrap">
                    <h3>{{ item.name }}</h3>
                    <p>{{ item.course }}</p>
                    <p>{{ item.day }} · {{ item.range }}</p>
                </ion-label>
            </ion-item>
            <ion-item *ngIf="!child.classes.length" lines="none">
                <ion-label><p>{{ CONTENT_OTHERDATA.strings.noclasses }}</p></ion-label>
            </ion-item>
        </ion-list>

        <ion-list *ngIf="child.showdeadlines">
            <ion-item-divider><ion-label><h2>{{ CONTENT_OTHERDATA.strings.duesoon }}</h2></ion-label></ion-item-divider>
            <ion-item *ngFor="let item of child.deadlines">
                <ion-label class="ion-text-wrap">
                    <h3>{{ item.name }}</h3>
                    <p>{{ item.modtype }} · {{ item.course }}</p>
                    <p>{{ item.when }}<ng-container *ngIf="item.notopen"> · {{ item.notopen }}</ng-container></p>
                </ion-label>
                <ion-badge slot="end" [color]="item.color">{{ item.statustext }}</ion-badge>
            </ion-item>
            <ion-item *ngIf="!child.deadlines.length" lines="none">
                <ion-label class="ion-text-wrap">
                    <h3>{{ CONTENT_OTHERDATA.strings.allcaughtup }}</h3>
                    <p>{{ CONTENT_OTHERDATA.strings.nodeadlines }}</p>
                </ion-label>
            </ion-item>
        </ion-list>

        <ion-list *ngIf="child.showcourses">
            <ion-item-divider><ion-label><h2>{{ CONTENT_OTHERDATA.strings.childcourses }}</h2></ion-label></ion-item-divider>
            <ng-container *ngFor="let course of child.courses">
                <ion-item lines="none">
                    <ion-label class="ion-text-wrap">
                        <h3><strong>{{ course.name }}</strong></h3>
                        <p *ngIf="course.hasprogress">{{ course.progresstext }}</p>
                        <p *ngIf="course.todotext">{{ course.todotext }}</p>
                        <p *ngIf="course.grade">{{ course.grade }}</p>
                    </ion-label>
                    <ion-badge slot="end" *ngIf="course.attendance" [color]="course.attendance.color">
                        {{ course.attendance.text }}
                    </ion-badge>
                </ion-item>
                <ion-progress-bar *ngIf="course.hasprogress" [value]="course.fraction" class="ion-padding-horizontal">
                </ion-progress-bar>
                <ion-item *ngFor="let item of course.todo" lines="none">
                    <ion-label class="ion-text-wrap"><p>{{ CONTENT_OTHERDATA.strings.upnext }}: {{ item.name }}</p></ion-label>
                </ion-item>
                <ion-item *ngFor="let grade of course.grades" lines="none">
                    <ion-label class="ion-text-wrap"><p>{{ grade.name }}</p></ion-label>
                    <ion-note slot="end">{{ grade.grade }}</ion-note>
                </ion-item>
                <ion-item *ngIf="course.teachers" lines="full">
                    <ion-label class="ion-text-wrap">
                        <p>{{ CONTENT_OTHERDATA.strings.teachers }}: {{ course.teachers }}</p>
                    </ion-label>
                </ion-item>
            </ng-container>
            <ion-item *ngIf="!child.courses.length" lines="none">
                <ion-label><p>{{ CONTENT_OTHERDATA.strings.nocourses }}</p></ion-label>
            </ion-item>
        </ion-list>
    </ng-container>
</div>
HTML;
    }

    /**
     * The countdown: the component's time moves on every second while the block is on screen, and
     * stops when it leaves (the app calls a plugin's own ngOnDestroy).
     *
     * @return string
     */
    protected static function javascript(): string {
        return <<<'JS'
var self = this;
var soon = 15 * 60;
self.sdNow = Math.floor(Date.now() / 1000);
var pad = function(value) {
    return (value < 10 ? '0' : '') + value;
};
self.sdCurrent = function() {
    var classes = (self.CONTENT_OTHERDATA && self.CONTENT_OTHERDATA.classes) || [];
    for (var i = 0; i < classes.length; i++) {
        if (classes[i].end > self.sdNow) {
            return classes[i];
        }
    }
    return null;
};
self.sdLater = function() {
    var current = self.sdCurrent();
    var classes = (self.CONTENT_OTHERDATA && self.CONTENT_OTHERDATA.classes) || [];
    var showsnext = self.CONTENT_OTHERDATA && self.CONTENT_OTHERDATA.shownextclass;
    return classes.filter(function(item) {
        return item.end > self.sdNow && (!showsnext || !current || item.index > current.index);
    });
};
self.sdIsLive = function(item) {
    return item.start <= self.sdNow;
};
self.sdIsSoon = function(item) {
    return item.start > self.sdNow && item.start - self.sdNow <= soon;
};
self.sdCountdown = function(item) {
    var left = Math.max(0, item.start - self.sdNow);
    var days = Math.floor(left / 86400);
    var text = pad(Math.floor((left % 86400) / 3600)) + ':' + pad(Math.floor((left % 3600) / 60)) + ':' + pad(left % 60);
    return days ? days + self.CONTENT_OTHERDATA.strings.days + ' ' + text : text;
};
self.sdEndsIn = function(item) {
    var left = Math.max(0, item.end - self.sdNow);
    var hours = Math.floor(left / 3600);
    var minutes = Math.ceil((left % 3600) / 60);
    if (minutes === 60) {
        hours++;
        minutes = 0;
    }
    var strings = self.CONTENT_OTHERDATA.strings;
    return hours ? strings.hours.replace('{h}', hours).replace('{m}', pad(minutes)) : strings.minutes.replace('{m}', minutes);
};
// The app calls ngOnDestroy set here when the block leaves the screen.
var timer = setInterval(function() {
    self.sdNow = Math.floor(Date.now() / 1000);
}, 1000);
self.ngOnDestroy = function() {
    clearInterval(timer);
};
JS;
    }
}
