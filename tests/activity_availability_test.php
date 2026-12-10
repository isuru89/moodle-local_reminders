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

namespace local_reminders;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/reminders/locallib.php');

/**
 * Activity reminders must only reach users who can see the activity.
 *
 * @package    local_reminders
 * @copyright  2026 CampusTraining
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     ::filter_users_by_activity_visibility
 * @covers     ::handle_course_activity_event
 */
final class activity_availability_test extends \advanced_testcase {

    /** @var \stdClass course. */
    private $course;
    /** @var \stdClass student with grade >= 90. */
    private $passed;
    /** @var \stdClass student with grade < 90. */
    private $failed;
    /** @var \stdClass editing teacher without grade. */
    private $teacher;
    /** @var \stdClass group containing both students. */
    private $group;
    /** @var string availability json: grade >= 90 in the manual item. */
    private $gradecondition;

    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('enableavailability', 1);

        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course(['numsections' => 2], ['createsections' => true]);
        $this->passed = $gen->create_and_enrol($this->course, 'student');
        $this->failed = $gen->create_and_enrol($this->course, 'student');
        $this->teacher = $gen->create_and_enrol($this->course, 'editingteacher');
        $this->group = $gen->create_group(['courseid' => $this->course->id]);
        $gen->create_group_member(['groupid' => $this->group->id, 'userid' => $this->passed->id]);
        $gen->create_group_member(['groupid' => $this->group->id, 'userid' => $this->failed->id]);
        // get_active_role_users() requires timestart < now; the generator may enrol within the same second.
        $DB->set_field('user_enrolments', 'timestart', time() - HOURSECS);

        $itemrecord = $gen->create_grade_item(['courseid' => $this->course->id, 'grademax' => 100]);
        $item = \grade_item::fetch(['id' => $itemrecord->id]);
        $item->update_final_grade($this->passed->id, 95, 'test');
        $item->update_final_grade($this->failed->id, 50, 'test');

        $this->gradecondition = json_encode([
            'op' => '&',
            'c' => [['type' => 'grade', 'id' => (int) $itemrecord->id, 'min' => 90]],
            'showc' => [true],
        ]);
    }

    /**
     * Creates an assignment due tomorrow and returns its cm_info as seen by the admin.
     *
     * @param array $params extra module params.
     * @return \cm_info
     */
    private function create_assign(array $params = []): \cm_info {
        $assign = $this->getDataGenerator()->create_module('assign', array_merge([
            'course' => $this->course->id,
            'section' => 1,
            'duedate' => time() + DAYSECS,
        ], $params));
        return get_fast_modinfo($this->course)->get_cm($assign->cmid);
    }

    /**
     * Ids of the users kept by the filter.
     *
     * @param \cm_info $cm
     * @return int[]
     */
    private function visible_ids(\cm_info $cm): array {
        $users = [];
        foreach ([$this->passed, $this->failed, $this->teacher] as $u) {
            $users[$u->id] = \core_user::get_user($u->id);
        }
        $ids = array_keys(filter_users_by_activity_visibility($cm, $users));
        sort($ids);
        return $ids;
    }

    /**
     * Sorted ids.
     *
     * @param \stdClass ...$users
     * @return int[]
     */
    private function ids(...$users): array {
        $ids = array_map(fn($u) => (int) $u->id, $users);
        sort($ids);
        return $ids;
    }

    public function test_grade_restriction_on_activity(): void {
        $cm = $this->create_assign(['availability' => $this->gradecondition]);

        // This is the bug: the core list filter ignores grade conditions.
        $info = new \core_availability\info_module($cm);
        $users = [$this->failed->id => \core_user::get_user($this->failed->id)];
        $this->assertArrayHasKey($this->failed->id, $info->filter_user_list($users));

        $this->assertEquals($this->ids($this->passed, $this->teacher), $this->visible_ids($cm));
    }

    public function test_grade_restriction_on_section(): void {
        global $DB;
        $DB->set_field('course_sections', 'availability', $this->gradecondition,
            ['course' => $this->course->id, 'section' => 1]);
        rebuild_course_cache($this->course->id, true);

        $cm = $this->create_assign();
        $this->assertEquals($this->ids($this->passed, $this->teacher), $this->visible_ids($cm));
    }

    public function test_grade_restriction_inherited_from_parent_section(): void {
        global $DB;
        // Activity inside a subsection (delegated section) without restrictions of its own;
        // the restriction lives in the parent section, as with neoflex.
        // mod_subsection ships disabled in Moodle 4.5.
        \core\plugininfo\mod::enable_plugin('subsection', 1);
        $sub = $this->getDataGenerator()->create_module('subsection', ['course' => $this->course->id, 'section' => 1]);
        $delegated = $DB->get_record('course_sections', ['component' => 'mod_subsection', 'itemid' => $sub->id], '*', MUST_EXIST);
        // A date condition (also ignored by filter_user_list): with mod_subsection, core 4.5 does not
        // resolve grade conditions of the parent section for delegated sections, so it is not used here.
        $notyet = json_encode([
            'op' => '&',
            'c' => [['type' => 'date', 'd' => '>=', 't' => time() + 10 * DAYSECS]],
            'showc' => [true],
        ]);
        $DB->set_field('course_sections', 'availability', $notyet, ['course' => $this->course->id, 'section' => 1]);
        rebuild_course_cache($this->course->id, true);

        $cm = $this->create_assign(['section' => $delegated->section]);
        $this->assertEmpty($delegated->availability);
        $this->assertEmpty($cm->availability);
        // Only the teacher (ignores availability restrictions) keeps it.
        $this->assertEquals($this->ids($this->teacher), $this->visible_ids($cm));
    }

    public function test_group_alternative_lets_user_in(): void {
        // Same shape as section 107 in 35mm: grade >= 90 OR member of a group.
        $failedonlygroup = $this->getDataGenerator()->create_group(['courseid' => $this->course->id]);
        $this->getDataGenerator()->create_group_member(['groupid' => $failedonlygroup->id, 'userid' => $this->failed->id]);
        $condition = json_decode($this->gradecondition, true);
        $condition['op'] = '|';
        $condition['c'][] = ['type' => 'group', 'id' => (int) $failedonlygroup->id];
        unset($condition['showc']);
        $condition['show'] = true;

        $cm = $this->create_assign(['availability' => json_encode($condition)]);
        $this->assertEquals($this->ids($this->passed, $this->failed, $this->teacher), $this->visible_ids($cm));
    }

    public function test_unrestricted_activity_keeps_everyone(): void {
        $cm = $this->create_assign();
        $this->assertEquals($this->ids($this->passed, $this->failed, $this->teacher), $this->visible_ids($cm));
    }

    /**
     * Runs the real reminder pipeline for the 'due' event of the given assignment.
     *
     * @param \cm_info $cm
     * @param array $override fields to change in the event (user/group override).
     * @return int[] recipient ids.
     */
    private function recipients(\cm_info $cm, array $override = []): array {
        global $DB;
        // The plugin always prints "Finding out users..." with mtrace().
        $this->expectOutputRegex('/Finding out users/');
        $event = $DB->get_record('event', ['modulename' => 'assign', 'instance' => $cm->instance, 'eventtype' => 'due'],
            '*', MUST_EXIST);
        foreach ($override as $field => $value) {
            $event->$field = $value;
        }
        $roleids = array_values($DB->get_fieldset_select('role', 'id', "shortname IN ('student', 'editingteacher')"));
        $ref = process_activity_event($event, 1, null, $roleids, false);
        $this->assertNotNull($ref);
        $ids = array_map(fn($u) => (int) $u->id, $ref->get_sending_users());
        sort($ids);
        return array_values($ids);
    }

    public function test_pipeline_course_event(): void {
        $cm = $this->create_assign(['availability' => $this->gradecondition]);
        // The assign handler already drops users without mod/assign:submit (the teacher) for 'due' events.
        $this->assertEquals($this->ids($this->passed), $this->recipients($cm));
    }

    public function test_pipeline_user_override(): void {
        $cm = $this->create_assign(['availability' => $this->gradecondition]);
        $this->assertEquals([], $this->recipients($cm, ['courseid' => 0, 'userid' => $this->failed->id]));
        $this->assertEquals($this->ids($this->passed),
            $this->recipients($cm, ['courseid' => 0, 'userid' => $this->passed->id]));
    }

    public function test_pipeline_group_override(): void {
        $cm = $this->create_assign(['availability' => $this->gradecondition]);
        $this->assertEquals($this->ids($this->passed), $this->recipients($cm, ['groupid' => $this->group->id]));
    }

    public function test_pipeline_gradingdue_reaches_teacher(): void {
        global $DB;
        $this->expectOutputRegex('/Finding out users/');
        // With the default 'noremindersforcompleted' on, the assign handler requires mod/assign:submit
        // and drops the teacher before and after this change. Turn it off to check that the new
        // availability filter keeps the teacher.
        set_config('local_reminders_noremindersforcompleted', 0);
        $cm = $this->create_assign(['availability' => $this->gradecondition, 'gradingduedate' => time() + DAYSECS]);
        $event = $DB->get_record('event', ['modulename' => 'assign', 'instance' => $cm->instance, 'eventtype' => 'gradingdue'],
            '*', MUST_EXIST);
        $roleids = array_values($DB->get_fieldset_select('role', 'id', "shortname IN ('student', 'editingteacher')"));
        $ref = process_activity_event($event, 1, null, $roleids, false);
        $ids = array_map(fn($u) => (int) $u->id, $ref->get_sending_users());
        $this->assertEquals([(int) $this->teacher->id], array_values($ids));
    }
}
