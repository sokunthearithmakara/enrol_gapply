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

namespace enrol_gapply\external;

use enrol_gapply\local\applicant;

/**
 * Tests for applying and withdrawing through web services.
 *
 * @package    enrol_gapply
 * @category   test
 * @copyright  2026 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \enrol_gapply\external\apply
 * @covers     \enrol_gapply\external\withdraw
 * @covers     \enrol_gapply\local\applicant
 */
final class apply_test extends \advanced_testcase {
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
        \core\plugininfo\enrol::enable_plugin('gapply', 1);

        $this->generator = $this->getDataGenerator()->get_plugin_generator('enrol_gapply');
        $this->course = $this->getDataGenerator()->create_course();
        $this->student = $this->getDataGenerator()->create_user();
        $this->setUser($this->student);
    }

    /**
     * Create an instance that shows both fields and requires neither.
     *
     * @param array $fields Instance settings.
     * @return \stdClass
     */
    private function create_instance(array $fields = []): \stdClass {
        return $this->generator->create_instance($this->course, $fields + [
            'customint1' => 0,
            'customint2' => 0,
            'customint3' => 1,
            'customint4' => 1,
            'customint5' => 2,
            'customint6' => 100,
            'customtext2' => '.pdf,web_image',
            'customchar3' => 1,
        ]);
    }

    /**
     * Assert that applying fails and leaves no application.
     *
     * @param string $errorcode Expected error.
     * @param \stdClass $instance Enrol instance.
     * @param string $text Application text.
     * @param int $draftitemid Draft area.
     */
    private function assert_refused(string $errorcode, \stdClass $instance, string $text = '', int $draftitemid = 0): void {
        global $DB;

        try {
            apply::execute($instance->id, $text, $draftitemid);
            $this->fail("Expected the error $errorcode.");
        } catch (\moodle_exception $e) {
            $this->assertEquals($errorcode, $e->errorcode);
        }
        $this->assertFalse($DB->record_exists('enrol_gapply', ['instance' => $instance->id]));
    }

    /**
     * The service functions are registered for the app and can be called by name.
     */
    public function test_apply_and_withdraw(): void {
        $instance = $this->create_instance();
        $draftitemid = $this->generator->create_draft_file($this->student, 'cv.pdf');
        $this->generator->create_draft_file($this->student, 'photo.png', 'content', $draftitemid);

        $result = apply::clean_returnvalue(
            apply::execute_returns(),
            apply::execute($instance->id, '<p>Hello</p><script>alert(1)</script>', $draftitemid)
        );
        $this->assertTrue($result['status']);

        $application = applicant::get_application($instance);
        $this->assertEquals('<p>Hello</p>', $application->applytext);
        $this->assertEquals('new', $application->status);
        $context = \context_course::instance($this->course->id);
        $files = get_file_storage()->get_area_files(
            $context->id,
            'enrol_gapply',
            'applyfile',
            $application->id,
            'filename',
            false
        );
        $this->assertEquals(['cv.pdf', 'photo.png'], array_values(array_map(fn($file) => $file->get_filename(), $files)));

        // The app sends the request again when the response got lost; its draft area may be gone by then.
        $this->assertTrue(apply::execute($instance->id, 'Again', 1)['status']);
        $this->assertEquals($application, applicant::get_application($instance));

        $result = withdraw::clean_returnvalue(withdraw::execute_returns(), withdraw::execute($instance->id, 'Moved'));
        $this->assertTrue($result['status']);
        $this->assertNull(applicant::get_application($instance));
    }

    /**
     * Both functions are part of the service the app uses, and only that one.
     */
    public function test_service(): void {
        global $DB;

        foreach (['enrol_gapply_apply', 'enrol_gapply_withdraw'] as $name) {
            $function = $DB->get_record('external_functions', ['name' => $name], '*', MUST_EXIST);
            $this->assertEquals(MOODLE_OFFICIAL_MOBILE_SERVICE, $function->services);
            $this->assertTrue(is_callable([$function->classname, $function->methodname]));
        }
    }

    /**
     * Required text and files.
     */
    public function test_required(): void {
        $instance = $this->create_instance(['customint1' => 1]);
        $this->assert_refused('missingapplicationtext', $instance, '<p>&nbsp;</p>');

        $instance = $this->create_instance(['customint2' => 1]);
        $this->assert_refused('missingapplicationfile', $instance, 'Hello');
        // A draft area that doesn't exist, or belongs to someone else.
        $other = $this->generator->create_draft_file($this->getDataGenerator()->create_user(), 'cv.pdf');
        $this->assert_refused('missingapplicationfile', $instance, 'Hello', $other);
    }

    /**
     * Files that don't meet the settings are refused, not silently dropped.
     */
    public function test_file_limits(): void {
        $instance = $this->create_instance();

        $draftitemid = $this->generator->create_draft_file($this->student, '1.pdf');
        $this->generator->create_draft_file($this->student, '2.pdf', 'content', $draftitemid);
        $this->generator->create_draft_file($this->student, '3.pdf', 'content', $draftitemid);
        $this->assert_refused('err_maxfiles', $instance, '', $draftitemid);

        $draftitemid = $this->generator->create_draft_file($this->student, 'big.pdf', str_repeat('x', 101));
        $this->assert_refused('maxbytesfile', $instance, '', $draftitemid);

        $draftitemid = $this->generator->create_draft_file($this->student, 'tool.exe');
        $this->assert_refused('err_wrongfileextension', $instance, '', $draftitemid);
    }

    /**
     * Fields the instance doesn't show are ignored.
     */
    public function test_hidden_fields(): void {
        $instance = $this->create_instance(['customint3' => 0, 'customint4' => 0]);
        apply::execute($instance->id, 'Hello', $this->generator->create_draft_file($this->student, 'tool.exe'));

        $application = applicant::get_application($instance);
        $this->assertSame('', $application->applytext);
        $this->assertTrue(get_file_storage()->is_area_empty(
            \context_course::instance($this->course->id)->id,
            'enrol_gapply',
            'applyfile',
            $application->id
        ));
    }

    /**
     * Who can't apply, and where.
     */
    public function test_access(): void {
        global $DB;

        $instance = $this->create_instance(['customint8' => time() - HOURSECS]);
        $this->assert_refused('applicationrefused', $instance);

        $instance = $this->create_instance(['status' => ENROL_INSTANCE_DISABLED]);
        $this->assert_refused('cannotenrol', $instance);

        $instance = $this->create_instance();
        $self = $DB->get_record('enrol', ['courseid' => $this->course->id, 'enrol' => 'self'], '*', MUST_EXIST);
        $this->assert_refused('cannotenrol', $self);

        $DB->set_field('course', 'visible', 0, ['id' => $this->course->id]);
        $this->assert_refused('coursehidden', $instance);
        $DB->set_field('course', 'visible', 1, ['id' => $this->course->id]);

        $this->getDataGenerator()->enrol_user($this->student->id, $this->course->id, 'student');
        $this->assert_refused('alreadyenrolled', $instance);

        \core\plugininfo\enrol::enable_plugin('gapply', 0);
        $this->assert_refused('cannotenrol', $instance);
        \core\plugininfo\enrol::enable_plugin('gapply', 1);

        $this->setGuestUser();
        $this->assert_refused('noguestaccess', $instance);
    }

    /**
     * A user can't withdraw what the course doesn't allow, or someone else's application.
     */
    public function test_withdraw_refused(): void {
        $instance = $this->create_instance();
        $this->generator->create_application(
            ['instance' => $instance->id, 'userid' => $this->getDataGenerator()->create_user()->id]
        );
        withdraw::execute($instance->id);
        $this->assertEquals(1, $this->count_applications($instance));

        $this->generator->create_application(
            ['instance' => $instance->id, 'userid' => $this->student->id, 'status' => 'approved']
        );
        try {
            withdraw::execute($instance->id);
            $this->fail('The withdrawal should have been refused.');
        } catch (\moodle_exception $e) {
            $this->assertEquals('cannotwithdraw', $e->errorcode);
        }
        $this->assertEquals(2, $this->count_applications($instance));
    }

    /**
     * Count the applications of an instance.
     *
     * @param \stdClass $instance Enrol instance.
     * @return int
     */
    private function count_applications(\stdClass $instance): int {
        global $DB;
        return $DB->count_records('enrol_gapply', ['instance' => $instance->id]);
    }
}
