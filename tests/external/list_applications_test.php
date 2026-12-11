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
 * Tests for enrol_gapply_list_applications.
 *
 * @package    enrol_gapply
 * @category   test
 * @copyright  2026 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \enrol_gapply\external\list_applications
 * @covers     \enrol_gapply\local\application_exporter
 * @runTestsInSeparateProcesses
 */
final class list_applications_test extends \advanced_testcase {
    /** @var \stdClass[] Two courses. */
    private array $courses = [];

    /** @var \stdClass[] Their gapply instances. */
    private array $instances = [];

    /** @var \stdClass Editing teacher in the first course only. */
    private \stdClass $teacher;

    /** @var \stdClass Site manager. */
    private \stdClass $manager;

    /** @var \enrol_gapply_generator */
    private \enrol_gapply_generator $generator;

    #[\Override]
    protected function setUp(): void {
        global $CFG, $DB;
        parent::setUp();
        require_once($CFG->dirroot . '/enrol/gapply/lib.php');
        $this->resetAfterTest();
        \core\plugininfo\enrol::enable_plugin('gapply', 1);

        $this->generator = $this->getDataGenerator()->get_plugin_generator('enrol_gapply');
        foreach ([0, 1] as $i) {
            $this->courses[$i] = $this->getDataGenerator()->create_course();
            $this->instances[$i] = $this->generator->create_instance($this->courses[$i]);
        }
        $this->teacher = $this->getDataGenerator()->create_and_enrol($this->courses[0], 'editingteacher');
        $this->manager = $this->getDataGenerator()->create_user();
        role_assign($DB->get_field('role', 'id', ['shortname' => 'manager']), $this->manager->id, \context_system::instance());
    }

    /**
     * Create an application.
     *
     * @param int $i Course index.
     * @param array $fields Extra fields.
     * @return \stdClass
     */
    private function apply(int $i, array $fields = []): \stdClass {
        $user = $this->getDataGenerator()->create_user(['email' => 'applicant' . random_int(1, PHP_INT_MAX) . '@example.com']);
        return $this->generator->create_application(array_merge([
            'instance' => $this->instances[$i]->id,
            'userid' => $user->id,
        ], $fields));
    }

    /**
     * Call the function and clean the result against its return structure.
     *
     * @param array $args Arguments by name.
     * @return array
     */
    private function call(array $args = []): array {
        $result = list_applications::execute(
            $args['courseid'] ?? 0,
            $args['instanceid'] ?? 0,
            $args['statuses'] ?? [],
            $args['userids'] ?? [],
            $args['modifiedsince'] ?? 0,
            $args['page'] ?? 0,
            $args['perpage'] ?? 100
        );
        return external_api::clean_returnvalue(list_applications::execute_returns(), $result);
    }

    public function test_course_listing(): void {
        $mine = $this->apply(0);
        $this->apply(1);

        $this->setUser($this->teacher);
        $result = $this->call(['courseid' => $this->courses[0]->id]);

        $this->assertEquals(1, $result['total']);
        $this->assertCount(1, $result['applications']);
        $item = $result['applications'][0];
        $this->assertEquals($mine->id, $item['id']);
        $this->assertEquals($this->instances[0]->id, $item['instanceid']);
        $this->assertEquals('new', $item['status']);
        $this->assertEquals($mine->userid, $item['user']['id']);
        $this->assertNotEmpty($item['user']['fullname']);
        $this->assertEquals(['status' => 'none', 'timestart' => 0, 'timeend' => 0], $item['enrolment']);
        $this->assertEquals(0, $item['attachmentcount']);
        $this->assertGreaterThanOrEqual(time() - 5, $result['servertime']);
    }

    public function test_site_wide_needs_system_capability(): void {
        $this->apply(0);
        $this->apply(1);

        $this->setUser($this->manager);
        $this->assertEquals(2, $this->call()['total']);

        $this->setUser($this->teacher);
        $this->expectException(\required_capability_exception::class);
        $this->call();
    }

    public function test_other_course_denied(): void {
        $this->apply(1);
        $this->setUser($this->teacher);
        $this->expectException(\moodle_exception::class);
        $this->call(['courseid' => $this->courses[1]->id]);
    }

    public function test_filters(): void {
        global $DB;

        $new = $this->apply(0);
        $approved = $this->apply(0, ['status' => 'approved']);
        $old = $this->apply(0, ['status' => 'rejected']);
        $DB->set_field('enrol_gapply', 'timemodified', 1000, ['id' => $old->id]);
        $this->setUser($this->manager);

        $ids = fn($result) => array_column($result['applications'], 'id');

        $result = $this->call(['statuses' => ['approved', 'rejected']]);
        $this->assertEqualsCanonicalizing([$approved->id, $old->id], $ids($result));

        $result = $this->call(['userids' => [$new->userid]]);
        $this->assertEquals([$new->id], $ids($result));

        $result = $this->call(['modifiedsince' => 2000]);
        $this->assertEqualsCanonicalizing([$new->id, $approved->id], $ids($result));

        $result = $this->call(['instanceid' => $this->instances[0]->id]);
        $this->assertEquals(3, $result['total']);
    }

    public function test_invalid_parameters(): void {
        $this->setUser($this->manager);

        $cases = [
            ['statuses' => ['pending']],
            ['perpage' => 0],
            ['perpage' => list_applications::MAX_PERPAGE + 1],
            ['courseid' => $this->courses[1]->id, 'instanceid' => $this->instances[0]->id],
        ];
        foreach ($cases as $args) {
            try {
                $this->call($args);
                $this->fail('Expected an invalid parameter exception for ' . json_encode($args));
            } catch (\invalid_parameter_exception $e) {
                $this->assertInstanceOf(\invalid_parameter_exception::class, $e);
            }
        }
    }

    public function test_pagination_orders_by_time_modified(): void {
        global $DB;

        $applications = [];
        foreach ([5, 3, 1, 4, 2] as $time) {
            $application = $this->apply(0);
            $DB->set_field('enrol_gapply', 'timemodified', $time * 1000, ['id' => $application->id]);
            $applications[$time] = $application->id;
        }
        ksort($applications);
        $this->setUser($this->manager);

        $first = $this->call(['perpage' => 2]);
        $last = $this->call(['perpage' => 2, 'page' => 2]);

        $this->assertEquals(5, $first['total']);
        $this->assertEquals(array_slice(array_values($applications), 0, 2), array_column($first['applications'], 'id'));
        $this->assertEquals([end($applications)], array_column($last['applications'], 'id'));
    }

    public function test_enrolment_reflects_actual_enrolment(): void {
        global $DB;

        $application = $this->apply(0);
        $studentrole = $DB->get_field('role', 'id', ['shortname' => 'student']);
        $this->setUser($this->teacher);

        \enrol_gapply\external::manage_applications('approve', [$application->id], $this->instances[0]->id, $studentrole);
        $item = $this->call(['courseid' => $this->courses[0]->id])['applications'][0];
        $this->assertEquals('approved', $item['status']);
        $this->assertEquals('active', $item['enrolment']['status']);

        // Rejecting an approved application does not unenrol the applicant.
        \enrol_gapply\external::manage_applications('reject', [$application->id], $this->instances[0]->id);
        $item = $this->call(['courseid' => $this->courses[0]->id])['applications'][0];
        $this->assertEquals('rejected', $item['status']);
        $this->assertEquals('active', $item['enrolment']['status']);
    }

    public function test_identity_fields_follow_capability(): void {
        global $DB;

        set_config('showuseridentity', 'email');
        $application = $this->apply(0);
        $email = $DB->get_field('user', 'email', ['id' => $application->userid]);
        $context = \context_course::instance($this->courses[0]->id);

        $this->setUser($this->teacher);
        $identity = $this->call(['courseid' => $this->courses[0]->id])['applications'][0]['user']['identity'];
        $this->assertEquals([['name' => 'email', 'label' => get_string('email'), 'value' => $email]], $identity);

        $teacherrole = $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        assign_capability('moodle/site:viewuseridentity', CAP_PROHIBIT, $teacherrole, $context->id, true);
        $identity = $this->call(['courseid' => $this->courses[0]->id])['applications'][0]['user']['identity'];
        $this->assertEquals([], $identity);
    }

    public function test_attachment_count(): void {
        $application = $this->apply(0);
        $context = \context_course::instance($this->courses[0]->id);
        foreach (['a.txt', 'b.txt'] as $filename) {
            get_file_storage()->create_file_from_string([
                'contextid' => $context->id,
                'component' => 'enrol_gapply',
                'filearea' => 'applyfile',
                'itemid' => $application->id,
                'filepath' => '/',
                'filename' => $filename,
            ], 'content');
        }

        $this->setUser($this->manager);
        $this->assertEquals(2, $this->call()['applications'][0]['attachmentcount']);
    }
}
