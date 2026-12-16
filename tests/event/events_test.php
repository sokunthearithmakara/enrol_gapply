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

namespace enrol_gapply\event;

use enrol_gapply\external;

/**
 * Tests for the enrol_gapply application events.
 *
 * @package    enrol_gapply
 * @category   test
 * @copyright  2026 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \enrol_gapply\event\application_base
 * @covers     \enrol_gapply\external::manage_applications
 * @covers     \enrol_gapply_plugin
 * @runTestsInSeparateProcesses
 */
final class events_test extends \advanced_testcase {
    /** @var \stdClass The course. */
    private \stdClass $course;

    /** @var \stdClass The gapply enrol instance. */
    private \stdClass $instance;

    /** @var \stdClass A teacher who manages applications. */
    private \stdClass $teacher;

    /** @var \enrol_gapply_generator */
    private \enrol_gapply_generator $generator;

    #[\Override]
    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        require_once($CFG->dirroot . '/enrol/gapply/lib.php');
        require_once($CFG->dirroot . '/enrol/gapply/enrol_form.php');
        $this->resetAfterTest();
        $this->preventResetByRollback();
        // Notifications are only sent when the enrolment method is enabled.
        \core\plugininfo\enrol::enable_plugin('gapply', 1);

        $this->generator = $this->getDataGenerator()->get_plugin_generator('enrol_gapply');
        $this->course = $this->getDataGenerator()->create_course();
        $this->instance = $this->generator->create_instance($this->course);
        $this->teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
    }

    /**
     * Run manage_applications as the teacher, collecting the events it triggers.
     *
     * @param string $action The action.
     * @param int[] $ids Application ids.
     * @param array $extra Extra parameters: roleid, start, end, groups, message.
     * @return \core\event\base[] Events triggered, of the gapply application kind only.
     */
    private function manage(string $action, array $ids, array $extra = []): array {
        $this->setUser($this->teacher);
        $sink = $this->redirectEvents();
        external::manage_applications(
            $action,
            $ids,
            $this->instance->id,
            $extra['roleid'] ?? 0,
            $extra['start'] ?? 0,
            $extra['end'] ?? 0,
            $extra['groups'] ?? [],
            '',
            $extra['message'] ?? ''
        );
        $events = array_values(array_filter(
            $sink->get_events(),
            fn($event) => $event instanceof application_base
        ));
        $sink->close();
        return $events;
    }

    public function test_submitted(): void {
        global $DB;

        $student = $this->getDataGenerator()->create_user();
        $this->setUser($student);
        \enrol_gapply_form::mock_submit([
            'id' => $this->course->id,
            'courseid' => $this->course->id,
            'instance' => $this->instance->id,
        ], [], 'post', (string) $this->instance->id);

        $sink = $this->redirectEvents();
        try {
            enrol_get_plugin('gapply')->enrol_page_hook($this->instance);
            $this->fail('A redirect was expected after submitting.');
        } catch (\moodle_exception $e) {
            $this->assertEquals('redirecterrordetected', $e->errorcode);
        }
        $events = array_values(array_filter($sink->get_events(), fn($event) => $event instanceof application_submitted));
        $sink->close();

        $application = $DB->get_record('enrol_gapply', ['instance' => $this->instance->id, 'userid' => $student->id]);
        $this->assertCount(1, $events);
        $event = $events[0];
        $this->assertEquals($application->id, $event->objectid);
        $this->assertEquals($student->id, $event->userid);
        $this->assertEquals($student->id, $event->relateduserid);
        $this->assertEquals('c', $event->crud);
        $this->assertEquals($this->instance->id, $event->other['instanceid']);
        $this->assertEquals('new', $event->other['status']);
        $this->assertEquals(\context_course::instance($this->course->id), $event->get_context());
        $this->assertEquals(
            new \moodle_url('/enrol/gapply/manage.php', ['id' => $this->instance->id]),
            $event->get_url()
        );
        $this->assertEventContextNotUsed($event);
    }

    public function test_approved(): void {
        global $DB;

        $student = $this->getDataGenerator()->create_user();
        $group = $this->getDataGenerator()->create_group(['courseid' => $this->course->id]);
        $application = $this->generator->create_application(['instance' => $this->instance->id, 'userid' => $student->id]);
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'student']);

        $events = $this->manage('approve', [$application->id], [
            'roleid' => $roleid,
            'groups' => [$group->id],
            'message' => 'Welcome',
        ]);

        $this->assertCount(1, $events);
        $event = $events[0];
        $this->assertInstanceOf(application_approved::class, $event);
        $this->assertEquals('u', $event->crud);
        $this->assertEquals($this->teacher->id, $event->userid);
        $this->assertEquals($student->id, $event->relateduserid);
        $this->assertEquals('approved', $event->other['status']);
        $this->assertEquals('new', $event->other['previousstatus']);
        $this->assertEquals($roleid, $event->other['roleid']);
        $this->assertEquals([$group->id], $event->other['groupids']);
        $this->assertTrue(is_enrolled(\context_course::instance($this->course->id), $student));

        $snapshot = $event->get_record_snapshot('enrol_gapply', $application->id);
        $this->assertEquals('approved', $snapshot->status);
        $this->assertEquals('Welcome', $snapshot->outcomemessage);
        $this->assertFalse(property_exists($snapshot, 'lang'));
    }

    /**
     * App approval writes the same configured enrolment and event, exactly once.
     */
    public function test_mobile_approval_event(): void {
        global $DB;

        $student = $this->getDataGenerator()->create_user();
        $group = $this->getDataGenerator()->create_group(['courseid' => $this->course->id]);
        $application = $this->generator->create_application([
            'instance' => $this->instance->id,
            'userid' => $student->id,
            'status' => 'waitlisted',
        ]);
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        $start = time() + HOURSECS;
        $end = $start + DAYSECS;
        $DB->update_record('enrol', (object) [
            'id' => $this->instance->id,
            'roleid' => $roleid,
            'enrolstartdate' => $start,
            'enrolenddate' => $end,
        ]);

        $this->setUser($this->teacher);
        $sink = $this->redirectEvents();
        try {
            $this->assertSame(['approved' => true], \enrol_gapply\external\manager::approve(
                $this->instance->id,
                $application->id,
                0,
                -1,
                -1,
                [$group->id],
                'Synthetic welcome'
            ));
            try {
                \enrol_gapply\external\manager::approve($this->instance->id, $application->id);
                $this->fail('A replay must not approve or notify again.');
            } catch (\moodle_exception $e) {
                $this->assertEquals('appmanagerprocessed', $e->errorcode);
            }
            $events = array_values(array_filter($sink->get_events(), fn($event) => $event instanceof application_approved));
        } finally {
            $sink->close();
        }

        $this->assertCount(1, $events);
        $event = $events[0];
        $this->assertEquals($this->teacher->id, $event->userid);
        $this->assertEquals($student->id, $event->relateduserid);
        $this->assertEquals('waitlisted', $event->other['previousstatus']);
        $this->assertEquals($roleid, $event->other['roleid']);
        $this->assertEquals($start, $event->other['timestart']);
        $this->assertEquals($end, $event->other['timeend']);
        $this->assertEquals([$group->id], $event->other['groupids']);
        $this->assertEquals('Synthetic welcome', $event->get_record_snapshot('enrol_gapply', $application->id)->outcomemessage);
        $this->assertTrue(groups_is_member($group->id, $student->id));
    }

    /**
     * Data provider for test_reject_and_waitlist.
     *
     * @return array
     */
    public static function reject_and_waitlist_provider(): array {
        return [
            'reject' => ['reject', 'rejected', application_rejected::class],
            'waitlist' => ['waitlist', 'waitlisted', application_waitlisted::class],
        ];
    }

    /**
     * Test the rejected and waitlisted events.
     *
     * @dataProvider reject_and_waitlist_provider
     * @param string $action
     * @param string $status
     * @param string $class
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('reject_and_waitlist_provider')]
    public function test_reject_and_waitlist(string $action, string $status, string $class): void {
        $students = [$this->getDataGenerator()->create_user(), $this->getDataGenerator()->create_user()];
        $ids = [];
        foreach ($students as $student) {
            $ids[] = $this->generator->create_application(['instance' => $this->instance->id, 'userid' => $student->id])->id;
        }

        $events = $this->manage($action, $ids);

        // One event per application in a bulk action.
        $this->assertCount(2, $events);
        foreach ($events as $event) {
            $this->assertInstanceOf($class, $event);
            $this->assertEquals($status, $event->other['status']);
            $this->assertEquals('new', $event->other['previousstatus']);
        }
    }

    public function test_outcome_message_uses_applicant_name(): void {
        $student = $this->getDataGenerator()->create_user(['firstname' => 'Zeyneb']);
        $application = $this->generator->create_application(['instance' => $this->instance->id, 'userid' => $student->id]);

        $sink = $this->redirectMessages();
        $this->manage('waitlist', [$application->id], ['message' => 'Hello {{firstname}}']);
        $messages = $sink->get_messages();
        $sink->close();

        $this->assertCount(1, $messages);
        $this->assertStringContainsString('Hello Zeyneb', $messages[0]->fullmessage);
    }

    public function test_no_event_when_status_unchanged(): void {
        $student = $this->getDataGenerator()->create_user();
        $application = $this->generator->create_application([
            'instance' => $this->instance->id,
            'userid' => $student->id,
            'status' => 'rejected',
        ]);

        $this->assertCount(0, $this->manage('reject', [$application->id]));
        $this->assertCount(1, $this->manage('waitlist', [$application->id]));
    }

    public function test_deleted_manual(): void {
        global $DB;

        $student = $this->getDataGenerator()->create_user();
        $application = $this->generator->create_application([
            'instance' => $this->instance->id,
            'userid' => $student->id,
            'status' => 'waitlisted',
        ]);

        $events = $this->manage('delete', [$application->id]);

        $this->assertCount(1, $events);
        $event = $events[0];
        $this->assertInstanceOf(application_deleted::class, $event);
        $this->assertEquals('d', $event->crud);
        $this->assertEquals('waitlisted', $event->other['status']);
        $this->assertEquals(application_deleted::REASON_MANUAL, $event->other['reason']);
        $this->assertEquals($application, $event->get_record_snapshot('enrol_gapply', $application->id));
        $this->assertFalse($DB->record_exists('enrol_gapply', ['id' => $application->id]));
    }

    public function test_withdrawn(): void {
        global $DB;

        $DB->set_field('enrol', 'customchar3', '1', ['id' => $this->instance->id]);
        $student = $this->getDataGenerator()->create_user();
        $application = $this->generator->create_application(['instance' => $this->instance->id, 'userid' => $student->id]);

        $this->setUser($student);
        $sink = $this->redirectEvents();
        external::manage_applications('withdraw', [], $this->instance->id, 0, 0, 0, [], 'Changed my mind');
        $events = array_values(array_filter($sink->get_events(), fn($event) => $event instanceof application_base));
        $sink->close();

        $this->assertCount(1, $events);
        $event = $events[0];
        $this->assertInstanceOf(application_withdrawn::class, $event);
        $this->assertEquals('d', $event->crud);
        $this->assertEquals($student->id, $event->userid);
        $this->assertEquals($student->id, $event->relateduserid);
        $this->assertEquals('new', $event->other['status']);
        $this->assertFalse($DB->record_exists('enrol_gapply', ['id' => $application->id]));
    }

    public function test_deleted_on_unenrol_only_touches_this_instance(): void {
        global $DB;

        // A second instance in the same course, which the UI does not offer but restore or code can create.
        $other = $this->generator->create_instance($this->course);
        $student = $this->getDataGenerator()->create_user();
        $plugin = enrol_get_plugin('gapply');
        $plugin->enrol_user($this->instance, $student->id);
        $mine = $this->generator->create_application([
            'instance' => $this->instance->id,
            'userid' => $student->id,
            'status' => 'approved',
        ]);
        $kept = $this->generator->create_application(['instance' => $other->id, 'userid' => $student->id]);

        $this->setUser($this->teacher);
        $sink = $this->redirectEvents();
        $plugin->unenrol_user($this->instance, $student->id);
        $events = array_values(array_filter($sink->get_events(), fn($event) => $event instanceof application_deleted));
        $sink->close();

        $this->assertCount(1, $events);
        $this->assertEquals($mine->id, $events[0]->objectid);
        $this->assertEquals(application_deleted::REASON_UNENROLLED, $events[0]->other['reason']);
        $this->assertFalse($DB->record_exists('enrol_gapply', ['id' => $mine->id]));
        $this->assertTrue($DB->record_exists('enrol_gapply', ['id' => $kept->id]));
    }

    public function test_deleted_on_instance_delete(): void {
        global $DB;

        $context = \context_course::instance($this->course->id);
        $students = [$this->getDataGenerator()->create_user(), $this->getDataGenerator()->create_user()];
        $plugin = enrol_get_plugin('gapply');
        $plugin->enrol_user($this->instance, $students[0]->id);
        $this->generator->create_application([
            'instance' => $this->instance->id,
            'userid' => $students[0]->id,
            'status' => 'approved',
        ]);
        $pending = $this->generator->create_application(['instance' => $this->instance->id, 'userid' => $students[1]->id]);
        get_file_storage()->create_file_from_string([
            'contextid' => $context->id,
            'component' => 'enrol_gapply',
            'filearea' => 'applyfile',
            'itemid' => $pending->id,
            'filepath' => '/',
            'filename' => 'cv.txt',
        ], 'CV');

        $this->setAdminUser();
        $sink = $this->redirectEvents();
        $plugin->delete_instance($this->instance);
        $events = array_values(array_filter($sink->get_events(), fn($event) => $event instanceof application_deleted));
        $sink->close();

        $this->assertCount(2, $events);
        foreach ($events as $event) {
            $this->assertEquals(application_deleted::REASON_INSTANCEDELETED, $event->other['reason']);
        }
        $this->assertFalse($DB->record_exists('enrol_gapply', ['instance' => $this->instance->id]));
        $this->assertTrue(get_file_storage()->is_area_empty($context->id, 'enrol_gapply', 'applyfile', $pending->id));
    }

    public function test_deleted_requires_valid_reason(): void {
        $student = $this->getDataGenerator()->create_user();
        $application = $this->generator->create_application(['instance' => $this->instance->id, 'userid' => $student->id]);

        $this->expectException(\coding_exception::class);
        application_deleted::create_from_application(
            $application,
            \context_course::instance($this->course->id),
            ['reason' => 'whatever']
        );
    }
}
