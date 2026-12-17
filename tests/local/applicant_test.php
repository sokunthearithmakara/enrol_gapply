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

namespace enrol_gapply\local;

/**
 * Tests for the applicant rules shared by the enrolment page and the Moodle App.
 *
 * @package    enrol_gapply
 * @category   test
 * @copyright  2026 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \enrol_gapply\local\applicant
 */
final class applicant_test extends \advanced_testcase {
    /** @var \stdClass The course. */
    private \stdClass $course;

    /** @var \stdClass The applicant. */
    private \stdClass $student;

    /** @var \enrol_gapply_generator */
    private \enrol_gapply_generator $generator;

    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->preventResetByRollback();
        \core\plugininfo\enrol::enable_plugin('gapply', 1);

        $this->generator = $this->getDataGenerator()->get_plugin_generator('enrol_gapply');
        $this->course = $this->getDataGenerator()->create_course();
        $this->student = $this->getDataGenerator()->create_user(['department' => '']);
        $this->setUser($this->student);
    }

    /**
     * Create an instance where applications can be withdrawn and one teacher is notified.
     *
     * @param array $fields Instance settings.
     * @return \stdClass
     */
    private function create_instance(array $fields = []): \stdClass {
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        return $this->generator->create_instance($this->course, $fields + [
            'customchar3' => 1,
            'customtext4' => [$teacher->id],
        ]);
    }

    /**
     * Each reason that stops an application, and the settings just short of it.
     */
    public function test_get_block_reason(): void {
        $this->assertNull(applicant::get_block_reason($this->create_instance()));

        $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $full = $this->create_instance(['customchar1' => 1]);
        $this->assertSame(0, applicant::get_available_seats($full));
        $this->assertEquals('full', applicant::get_block_reason($full)['reason']);
        $full->customchar2 = 1;
        $this->assertNull(applicant::get_block_reason($full));
        $full->customchar1 = 2;
        $full->customchar2 = 0;
        $this->assertSame(1, applicant::get_available_seats($full));
        $this->assertNull(applicant::get_block_reason($full));

        $instance = $this->create_instance(['customint7' => time() + HOURSECS]);
        $this->assertEquals('notavailableyet', applicant::get_block_reason($instance)['reason']);
        $instance->customint7 = time() - HOURSECS;
        $this->assertNull(applicant::get_block_reason($instance));

        $instance->customint8 = time() - MINSECS;
        $this->assertEquals('notavailableanymore', applicant::get_block_reason($instance)['reason']);
    }

    /**
     * Required core and custom profile fields must be filled in, and checkboxes ticked.
     */
    public function test_missing_profile_fields(): void {
        global $USER;

        $this->getDataGenerator()->create_custom_profile_field(
            ['shortname' => 'motto', 'name' => 'Motto', 'datatype' => 'text']
        );
        $this->getDataGenerator()->create_custom_profile_field(
            ['shortname' => 'terms', 'name' => 'Terms', 'datatype' => 'checkbox']
        );
        $instance = $this->create_instance([
            'customtext3' => ['department', 'profile_field_motto', 'profile_field_terms', 'profile_field_deleted'],
        ]);

        $block = applicant::get_block_reason($instance);
        $this->assertEquals('notready', $block['reason']);
        $this->assertEquals([get_string('department'), 'Motto', 'Terms'], $block['fields']);

        $USER->department = 'History';
        profile_save_custom_fields($this->student->id, ['motto' => 'Onwards', 'terms' => 1]);
        $this->assertNull(applicant::get_block_reason($instance));
    }

    /**
     * Data provider for test_get_status.
     *
     * @return array
     */
    public static function status_provider(): array {
        return [
            'New' => ['new', null, 'new'],
            'Waitlisted' => ['waitlisted', null, 'waitlisted'],
            'Rejected' => ['rejected', null, 'rejected'],
            'Approved, enrolment removed' => ['approved', null, 'noenrolment'],
            'Approved, enrolled' => ['approved', [0, 0, ENROL_USER_ACTIVE], 'active'],
            'Approved, starts later' => ['approved', [HOURSECS, 0, ENROL_USER_ACTIVE], 'approved'],
            'Approved, ended' => ['approved', [-DAYSECS, -HOURSECS, ENROL_USER_ACTIVE], 'expired'],
            'Approved, suspended' => ['approved', [0, 0, ENROL_USER_SUSPENDED], 'suspended'],
        ];
    }

    /**
     * The status takes the actual enrolment into account.
     *
     * @dataProvider status_provider
     * @param string $status Status of the application.
     * @param array|null $enrolment Start and end, relative to now, and status of the enrolment.
     * @param string $expected Expected status.
     */
    public function test_get_status(string $status, ?array $enrolment, string $expected): void {
        $instance = $this->create_instance();
        $application = $this->generator->create_application(
            ['instance' => $instance->id, 'userid' => $this->student->id, 'status' => $status]
        );
        $expectedtime = (int) $application->timecreated;
        if ($enrolment) {
            $start = $enrolment[0] ? time() + $enrolment[0] : 0;
            $end = $enrolment[1] ? time() + $enrolment[1] : 0;
            enrol_get_plugin('gapply')->enrol_user($instance, $this->student->id, null, $start, $end, $enrolment[2]);
            $expectedtime = ['approved' => $start, 'expired' => $end][$expected] ?? $expectedtime;
        }

        $this->assertSame([$expected, $expectedtime], applicant::get_status($instance, $application));
    }

    /**
     * A repeated submission creates one application and one notification.
     */
    public function test_submit_twice(): void {
        global $DB;

        $instance = $this->create_instance();
        $sink = $this->redirectMessages();
        applicant::submit($instance, '<p>First</p>', 0);
        applicant::submit($instance, '<p>Second</p>', 0);

        $records = $DB->get_records('enrol_gapply', ['instance' => $instance->id, 'userid' => $this->student->id]);
        $this->assertCount(1, $records);
        $this->assertEquals('<p>First</p>', reset($records)->applytext);
        $messages = $sink->get_messages();
        $this->assertCount(1, $messages);
        $this->assertEquals($instance->customtext4, $messages[0]->useridto);
        $this->assertStringContainsString('aid=' . reset($records)->id, $messages[0]->contexturl);
    }

    /**
     * Withdrawing removes the application and its files, and tells the teacher why.
     */
    public function test_withdraw(): void {
        global $DB;

        $instance = $this->create_instance();
        applicant::submit($instance, '', $this->generator->create_draft_file($this->student, 'cv.pdf'));
        $application = applicant::get_application($instance);
        $context = \context_course::instance($this->course->id);
        $area = [$context->id, 'enrol_gapply', 'applyfile', $application->id];
        $this->assertFalse(get_file_storage()->is_area_empty(...$area));

        $sink = $this->redirectMessages();
        applicant::withdraw($instance, ' I <b>moved</b> ');
        // Repeating it does nothing.
        applicant::withdraw($instance, '');

        $this->assertFalse($DB->record_exists('enrol_gapply', ['instance' => $instance->id]));
        $this->assertTrue(get_file_storage()->is_area_empty(...$area));
        $messages = $sink->get_messages();
        $this->assertCount(1, $messages);
        $this->assertStringContainsString('I &lt;b&gt;moved&lt;/b&gt;', $messages[0]->fullmessagehtml);
    }

    /**
     * Data provider for test_withdraw_refused.
     *
     * @return array
     */
    public static function withdraw_refused_provider(): array {
        return [
            'Setting off' => [0, 'new'],
            'Approved' => [1, 'approved'],
            'Rejected' => [1, 'rejected'],
        ];
    }

    /**
     * The rules apply on the server, not only to the button.
     *
     * @dataProvider withdraw_refused_provider
     * @param int $allowed The "allow withdrawal" setting.
     * @param string $status Status of the application.
     */
    public function test_withdraw_refused(int $allowed, string $status): void {
        $instance = $this->create_instance(['customchar3' => $allowed]);
        $this->generator->create_application(
            ['instance' => $instance->id, 'userid' => $this->student->id, 'status' => $status]
        );

        try {
            \enrol_gapply\external::manage_applications('withdraw', [], $instance->id);
            $this->fail('The withdrawal should have been refused.');
        } catch (\moodle_exception $e) {
            $this->assertEquals('cannotwithdraw', $e->errorcode);
        }
        $this->assertNotNull(applicant::get_application($instance));
    }
}
