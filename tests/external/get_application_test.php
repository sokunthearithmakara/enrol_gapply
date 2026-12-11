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

use external_api;

/**
 * Tests for enrol_gapply_get_application.
 *
 * @package    enrol_gapply
 * @category   test
 * @copyright  2026 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \enrol_gapply\external\get_application
 * @covers     \enrol_gapply\local\application_exporter
 * @runTestsInSeparateProcesses
 */
final class get_application_test extends \advanced_testcase {
    /** @var \stdClass[] Two courses. */
    private array $courses = [];

    /** @var \stdClass[] Their gapply instances. */
    private array $instances = [];

    /** @var \stdClass Editing teacher in the first course only. */
    private \stdClass $teacher;

    /** @var \enrol_gapply_generator */
    private \enrol_gapply_generator $generator;

    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();

        $this->generator = $this->getDataGenerator()->get_plugin_generator('enrol_gapply');
        foreach ([0, 1] as $i) {
            $this->courses[$i] = $this->getDataGenerator()->create_course();
            $this->instances[$i] = $this->generator->create_instance($this->courses[$i]);
        }
        $this->teacher = $this->getDataGenerator()->create_and_enrol($this->courses[0], 'editingteacher');
    }

    /**
     * Call the function and clean the result against its return structure.
     *
     * @param int $applicationid
     * @return array
     */
    private function call(int $applicationid): array {
        $result = get_application::execute($applicationid);

        return external_api::clean_returnvalue(
            get_application::execute_returns(),
            $result
        );
    }

    public function test_get_application(): void {
        $student = $this->getDataGenerator()->create_user(['firstname' => 'Zeyneb']);
        $application = $this->generator->create_application([
            'instance' => $this->instances[0]->id,
            'userid' => $student->id,
            'applytext' => '<p>Please let me in</p>',
            'status' => 'waitlisted',
            'outcomemessage' => "{{firstname}}, you are on the list for {{coursename}} <b>\nSee you",
        ]);
        $context = \context_course::instance($this->courses[0]->id);
        get_file_storage()->create_file_from_string([
            'contextid' => $context->id,
            'component' => 'enrol_gapply',
            'filearea' => 'applyfile',
            'itemid' => $application->id,
            'filepath' => '/',
            'filename' => 'cv.pdf',
        ], 'CV');

        $this->setUser($this->teacher);
        $result = $this->call($application->id);

        $this->assertEquals($application->id, $result['id']);
        $this->assertEquals('waitlisted', $result['status']);
        $this->assertEquals($student->id, $result['user']['id']);
        $this->assertEquals(fullname($student), $result['user']['fullname']);
        $this->assertStringContainsString('Please let me in', $result['applytext']);
        // Tags are filled in and the message is plain text, as on the applicant's page.
        $this->assertStringContainsString(
            'Zeyneb, you are on the list for ' . format_string($this->courses[0]->fullname) . ' &lt;b&gt;',
            $result['outcomemessage']
        );
        $this->assertStringContainsString('<br', $result['outcomemessage']);
        $this->assertStringNotContainsString('{{', $result['outcomemessage']);
        $this->assertEquals(1, $result['attachmentcount']);
        $this->assertCount(1, $result['files']);
        $this->assertEquals('cv.pdf', $result['files'][0]['filename']);
        $this->assertStringContainsString('/webservice/pluginfile.php/' . $context->id . '/enrol_gapply/applyfile/'
            . $application->id . '/cv.pdf', $result['files'][0]['fileurl']);
    }

    public function test_other_course_and_missing_give_the_same_error(): void {
        $student = $this->getDataGenerator()->create_user();
        $elsewhere = $this->generator->create_application(['instance' => $this->instances[1]->id, 'userid' => $student->id]);
        $this->setUser($this->teacher);

        $errors = [];
        foreach ([$elsewhere->id, $elsewhere->id + 1000] as $id) {
            try {
                $this->call($id);
                $this->fail('Expected an exception for application ' . $id);
            } catch (\moodle_exception $e) {
                $errors[] = [get_class($e), $e->errorcode];
            }
        }
        $this->assertEquals('invalidrecord', $errors[0][1]);
        $this->assertEquals($errors[0], $errors[1]);
    }
}
