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

/**
 * Runs the reminders task over real activities and checks who gets a message.
 *
 * @package    local_reminders
 * @copyright  2026 Flintglade
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @coversNothing
 */
#[\PHPUnit\Framework\Attributes\CoversNothing]
final class cron_test extends \advanced_testcase {
    /** @var \stdClass Course with completion switched on. */
    protected $course;

    /** @var \stdClass Student who completes nothing unless a test says so. */
    protected $student;

    /** @var \stdClass Student who has completed the activity in the tests on completion. */
    protected $finished;

    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        require_once($CFG->dirroot . '/local/reminders/lib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->preventResetByRollback();

        // Reminders go to students, for every event type, 7, 3 and 1 days ahead.
        $roles = '';
        foreach (get_all_roles() as $role) {
            $roles .= $role->shortname === 'student' ? '1' : '0';
        }
        set_config('local_reminders_enable', 1);
        foreach (['activityroles', 'courseroles', 'categoryroles'] as $name) {
            set_config('local_reminders_' . $name, $roles);
        }
        foreach (['due', 'course', 'group', 'site', 'user'] as $type) {
            set_config("local_reminders_{$type}rdays", '111');
        }
        set_config('local_reminders_duesend', REMINDERS_ACTIVITY_BOTH);
        set_config('local_reminders_noremindersforcompleted', 1);
        set_config('local_reminders_enableoverdueactivityreminders', 1);
        set_config('enablecompletion', 1);

        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course(['enablecompletion' => 1]);
        $this->student = $generator->create_and_enrol($this->course, 'student');
        $this->finished = $generator->create_and_enrol($this->course, 'student');
    }

    /**
     * Run the scheduled task.
     *
     * @return array The ids of the users who got each message, by subject, and the task's log.
     */
    protected function run_task(): array {
        $sink = $this->redirectMessages();
        ob_start();
        (new \local_reminders\task\send_reminders())->execute();
        $log = ob_get_clean();
        $sent = [];
        foreach ($sink->get_messages() as $message) {
            $sent[$message->subject][] = (int) $message->useridto;
        }
        $sink->close();
        return [$sent, $log];
    }

    /**
     * Activities with a date, and the field that holds it.
     *
     * @return array
     */
    public static function activity_provider(): array {
        return [
            'lesson' => ['lesson', 'deadline'],
            'assign' => ['assign', 'duedate'],
            'quiz' => ['quiz', 'timeclose'],
            'choice' => ['choice', 'timeclose'],
            'feedback' => ['feedback', 'timeclose'],
        ];
    }

    /**
     * Someone who has completed the activity gets no reminder, and someone who hasn't gets one.
     *
     * @dataProvider activity_provider
     * @param string $module Module name.
     * @param string $field Date field.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('activity_provider')]
    public function test_reminder_before_activity(string $module, string $field): void {
        $this->check_activity($module, $field, time() + 3 * DAYSECS - HOURSECS);
    }

    /**
     * The same after the date has passed.
     *
     * @dataProvider activity_provider
     * @param string $module Module name.
     * @param string $field Date field.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('activity_provider')]
    public function test_overdue_reminder(string $module, string $field): void {
        $this->check_activity($module, $field, time() - HOURSECS);
    }

    /**
     * Create an activity, complete it for one student, and check that only the other one is reminded.
     *
     * @param string $module Module name.
     * @param string $field Date field.
     * @param int $date Date to set.
     */
    protected function check_activity(string $module, string $field, int $date): void {
        $activity = $this->getDataGenerator()->create_module($module, [
            'course' => $this->course->id,
            'name' => 'Week one',
            $field => $date,
            'completion' => COMPLETION_TRACKING_MANUAL,
        ]);
        $cm = get_fast_modinfo($this->course)->get_cm($activity->cmid);
        (new \completion_info($this->course))->update_state($cm, COMPLETION_COMPLETE, $this->finished->id);

        [$sent, $log] = $this->run_task();
        $this->assertCount(1, $sent, $log);
        $this->assertStringContainsString('Week one', array_key_first($sent));
        $this->assertSame([(int) $this->student->id], reset($sent), $log);

        // The next run must not send it again.
        [$sent, $log] = $this->run_task();
        $this->assertSame([], $sent, $log);
    }

    /**
     * An event for an activity in a group reaches the members of the group.
     */
    public function test_group_event_for_activity(): void {
        $generator = $this->getDataGenerator();
        $group = $generator->create_group(['courseid' => $this->course->id]);
        $generator->create_group_member(['groupid' => $group->id, 'userid' => $this->student->id]);
        $lesson = $generator->create_module('lesson', ['course' => $this->course->id, 'name' => 'Group lesson']);
        \calendar_event::create((object) [
            'name' => 'Group lesson meets',
            'description' => '',
            'format' => FORMAT_HTML,
            'eventtype' => 'group',
            'courseid' => $this->course->id,
            'groupid' => $group->id,
            'userid' => 0,
            'modulename' => 'lesson',
            'instance' => $lesson->id,
            'timestart' => time() + DAYSECS - HOURSECS,
            'timeduration' => 0,
            'visible' => 1,
        ], false);

        [$sent, $log] = $this->run_task();
        $this->assertCount(1, $sent, $log);
        $this->assertSame([(int) $this->student->id], reset($sent), $log);
    }

    /**
     * An overdue event in an excluded module doesn't stop the reminders for the others.
     */
    public function test_excluded_module_is_skipped(): void {
        $generator = $this->getDataGenerator();
        set_config('local_reminders_excludedmodulenames', 'lesson');
        $generator->create_module('lesson', ['course' => $this->course->id, 'name' => 'Skip', 'deadline' => time() - 2 * HOURSECS]);
        $generator->create_module('quiz', ['course' => $this->course->id, 'name' => 'Keep', 'timeclose' => time() - HOURSECS]);

        [$sent, $log] = $this->run_task();
        $this->assertCount(1, $sent, $log);
        $this->assertStringContainsString('Keep', array_key_first($sent));
    }
}
