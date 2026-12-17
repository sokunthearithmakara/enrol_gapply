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

namespace enrol_gapply\output;

/**
 * Tests for the Moodle App content.
 *
 * @package    enrol_gapply
 * @category   test
 * @copyright  2026 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \enrol_gapply\output\mobile
 * @covers     \enrol_gapply_plugin::get_enrol_info
 */
final class mobile_test extends \advanced_testcase {
    /** @var \stdClass The course. */
    private \stdClass $course;

    /** @var \stdClass The applicant. */
    private \stdClass $student;

    /** @var \enrol_gapply_generator */
    private \enrol_gapply_generator $generator;

    #[\Override]
    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        $this->resetAfterTest();
        require_once($CFG->dirroot . '/enrol/externallib.php');
        \core\plugininfo\enrol::enable_plugin('gapply', 1);

        $this->generator = $this->getDataGenerator()->get_plugin_generator('enrol_gapply');
        $this->course = $this->getDataGenerator()->create_course();
        $this->student = $this->getDataGenerator()->create_user(['firstname' => 'Dara']);
        $this->setUser($this->student);
    }

    /**
     * Get the application page the way the app does.
     *
     * @param \stdClass $instance Enrol instance.
     * @return array The template, and the decoded data.
     */
    private function get_page(\stdClass $instance): array {
        $result = \tool_mobile\external::get_content(
            'enrol_gapply',
            'application_view',
            [['name' => 'instanceid', 'value' => $instance->id]]
        );
        $result = \tool_mobile\external::clean_returnvalue(\tool_mobile\external::get_content_returns(), $result);
        $this->assertStringContainsString('enrol_gapply_apply', $result['javascript']);
        $this->assertCount(1, $result['otherdata']);
        $this->assertEquals('data', $result['otherdata'][0]['name']);
        return [$result['templates'][0]['html'], json_decode($result['otherdata'][0]['value'], true)];
    }

    /**
     * The course page in the app offers the method, whatever state the application is in.
     */
    public function test_enrolment_method(): void {
        $instance = $this->generator->create_instance(
            $this->course,
            ['name' => 'Apply here', 'customint8' => time() - HOURSECS]
        );
        $methods = \core_enrol_external::clean_returnvalue(
            \core_enrol_external::get_course_enrolment_methods_returns(),
            \core_enrol_external::get_course_enrolment_methods($this->course->id)
        );
        $method = array_column($methods, null, 'type')['gapply'];
        $this->assertEquals($instance->id, $method['id']);
        $this->assertEquals('Apply here', $method['name']);
        $this->assertEquals('1', $method['status']);

        $handler = \tool_mobile\external::get_content('enrol_gapply', 'enrol_handler');
        $this->assertStringContainsString('application_view', $handler['javascript']);
    }

    /**
     * The form, with what the instance asks for.
     */
    public function test_form(): void {
        $instance = $this->generator->create_instance($this->course, [
            'customint1' => 1,
            'customint2' => 0,
            'customint4' => 1,
            'customint5' => 3,
            'customint6' => 2048,
            'customtext1' => ['text' => '<p>{{ instructions }}</p>'],
            'customtext2' => '.pdf,web_image',
            'customchar1' => 5,
        ]);

        [$template, $data] = $this->get_page($instance);
        $this->assertStringNotContainsString('instructions }}', $template);
        $this->assertNull($data['application']);
        $this->assertFalse($data['enrolled']);
        $this->assertSame('', $data['message']);
        $form = $data['form'];
        $this->assertStringContainsString('<p>{{ instructions }}</p>', $form['instructions']);
        $this->assertTrue($form['showtext']);
        $this->assertTrue($form['requiretext']);
        $this->assertTrue($form['showfiles']);
        $this->assertFalse($form['requirefiles']);
        $this->assertSame(3, $form['maxfiles']);
        $this->assertSame(2048, $form['maxbytes']);
        $this->assertEquals('.pdf,web_image', $form['filetypes']);
        $this->assertSame(5, $form['seats']);
    }

    /**
     * The reason is shown instead of the form when the user can't apply.
     */
    public function test_blocked(): void {
        $instance = $this->generator->create_instance($this->course, ['customtext3' => ['department']]);
        [, $data] = $this->get_page($instance);
        $this->assertNull($data['form']);
        $this->assertEquals('warning', $data['color']);
        $this->assertEquals([get_string('department')], $data['missingfields']);
        $this->assertStringContainsString('/user/edit.php', $data['profileurl']);

        $instance = $this->generator->create_instance($this->course, ['customint7' => time() + DAYSECS]);
        [, $data] = $this->get_page($instance);
        $this->assertNull($data['form']);
        $this->assertNotEmpty($data['message']);
        $this->assertSame('', $data['profileurl']);
    }

    /**
     * The application, with text that the app would misread if it were in the template or on its own.
     */
    public function test_application(): void {
        $instance = $this->generator->create_instance($this->course, ['customchar3' => 1]);
        $application = $this->generator->create_application([
            'instance' => $instance->id,
            'userid' => $this->student->id,
            'applytext' => '[1, 2] {{ constructor }}',
            'status' => 'waitlisted',
            'outcomemessage' => "Hi {{firstname}} <b>\nSoon",
        ]);
        get_file_storage()->create_file_from_string([
            'contextid' => \context_course::instance($this->course->id)->id,
            'component' => 'enrol_gapply',
            'filearea' => 'applyfile',
            'itemid' => $application->id,
            'filepath' => '/',
            'filename' => 'cv.pdf',
        ], 'content');

        [$template, $data] = $this->get_page($instance);
        $this->assertStringNotContainsString('constructor', $template);
        $this->assertNull($data['form']);
        $this->assertEquals('warning', $data['color']);
        $this->assertEquals($application->id, $data['application']['id']);
        $this->assertStringContainsString('[1, 2] {{ constructor }}', $data['application']['text']);
        $this->assertEquals("<p>Hi Dara &lt;b&gt;<br />\nSoon</p>", $data['application']['outcomemessage']);
        $this->assertTrue($data['application']['canwithdraw']);
        $this->assertCount(1, $data['application']['files']);
        $this->assertEquals('cv.pdf', $data['application']['files'][0]['filename']);
        $this->assertStringContainsString('/webservice/pluginfile.php', $data['application']['files'][0]['fileurl']);
    }

    /**
     * The page leads to the course once the user is enrolled, through this method or another.
     */
    public function test_enrolled(): void {
        $instance = $this->generator->create_instance($this->course);
        $this->getDataGenerator()->enrol_user($this->student->id, $this->course->id, 'student');
        [, $data] = $this->get_page($instance);
        $this->assertTrue($data['enrolled']);
        $this->assertNull($data['form']);
        $this->assertEquals(get_string('alreadyenrolled', 'enrol_gapply'), $data['message']);
        $this->assertStringContainsString('/course/view.php?id=' . $this->course->id, $data['courseurl']);
    }

    /**
     * Every string the template and scripts use is sent to the app.
     */
    public function test_strings(): void {
        global $CFG;

        $dir = "$CFG->dirroot/enrol/gapply";
        $addons = [];
        require("$dir/db/mobile.php");
        $sent = array_column($addons['enrol_gapply']['lang'], 0);
        foreach ($sent as $string) {
            $this->assertTrue(get_string_manager()->string_exists($string, 'enrol_gapply'), $string);
        }

        $content = file_get_contents("$dir/templates/mobile_application.mustache");
        preg_match_all('/plugin\.enrol_gapply\.(\w+)/', $content, $intemplate);
        preg_match_all('/translate\(\'(\w+)\'\)/', file_get_contents("$dir/mobile/js/application.js"), $inscript);
        $used = array_merge($intemplate[1], $inscript[1], ['pluginname']);
        $this->assertEmpty(array_diff($used, $sent));
        $this->assertEmpty(array_diff($sent, $used));
    }
}
