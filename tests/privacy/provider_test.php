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

namespace enrol_gapply\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use core_privacy\tests\provider_testcase;

/**
 * Tests for the enrol_gapply privacy provider.
 *
 * @package    enrol_gapply
 * @category   test
 * @copyright  2026 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \enrol_gapply\privacy\provider
 */
final class provider_test extends provider_testcase {
    /** @var \stdClass[] Two courses, each with a gapply instance. */
    private array $courses = [];

    /** @var \stdClass[] Gapply instances, keyed like $courses. */
    private array $instances = [];

    /** @var \stdClass First applicant. */
    private \stdClass $user1;

    /** @var \stdClass Second applicant. */
    private \stdClass $user2;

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
        $this->user1 = $this->getDataGenerator()->create_user();
        $this->user2 = $this->getDataGenerator()->create_user();
    }

    /**
     * Create an application with an attachment.
     *
     * @param int $i Course index.
     * @param \stdClass $user The applicant.
     * @param array $fields Extra application fields.
     * @return \stdClass The application.
     */
    private function apply(int $i, \stdClass $user, array $fields = []): \stdClass {
        $application = $this->generator->create_application(array_merge([
            'instance' => $this->instances[$i]->id,
            'userid' => $user->id,
            'applytext' => 'I would like to join',
        ], $fields));
        get_file_storage()->create_file_from_string([
            'contextid' => \context_course::instance($this->courses[$i]->id)->id,
            'component' => 'enrol_gapply',
            'filearea' => 'applyfile',
            'itemid' => $application->id,
            'filepath' => '/',
            'filename' => 'cv.txt',
        ], 'CV of ' . $user->id);
        return $application;
    }

    /**
     * Count attachment files of an application.
     *
     * @param int $i Course index.
     * @param \stdClass $application The application.
     * @return int
     */
    private function count_files(int $i, \stdClass $application): int {
        $context = \context_course::instance($this->courses[$i]->id);
        return count(get_file_storage()->get_area_files($context->id, 'enrol_gapply', 'applyfile', $application->id, '', false));
    }

    public function test_get_metadata(): void {
        $items = provider::get_metadata(new collection('enrol_gapply'))->get_collection();
        $names = array_map(fn($item) => $item->get_name(), $items);
        $this->assertEqualsCanonicalizing(['enrol_gapply', 'core_files', 'core_message'], $names);
    }

    public function test_get_contexts_for_userid(): void {
        $this->apply(0, $this->user1);
        $this->apply(1, $this->user1);
        $this->apply(1, $this->user2);

        $contextids = provider::get_contexts_for_userid($this->user1->id)->get_contextids();
        $this->assertEqualsCanonicalizing([
            \context_course::instance($this->courses[0]->id)->id,
            \context_course::instance($this->courses[1]->id)->id,
        ], $contextids);

        $contextids = provider::get_contexts_for_userid($this->user2->id)->get_contextids();
        $this->assertEquals([\context_course::instance($this->courses[1]->id)->id], $contextids);
    }

    public function test_get_users_in_context(): void {
        $this->apply(0, $this->user1);
        $this->apply(0, $this->user2);
        $this->apply(1, $this->user2);

        $userlist = new userlist(\context_course::instance($this->courses[0]->id), 'enrol_gapply');
        provider::get_users_in_context($userlist);
        $this->assertEqualsCanonicalizing([$this->user1->id, $this->user2->id], $userlist->get_userids());

        $userlist = new userlist(\context_system::instance(), 'enrol_gapply');
        provider::get_users_in_context($userlist);
        $this->assertEmpty($userlist->get_userids());
    }

    public function test_export_user_data(): void {
        $application = $this->apply(0, $this->user1, ['status' => 'approved', 'outcomemessage' => 'Welcome aboard']);
        $this->apply(0, $this->user2);
        $context = \context_course::instance($this->courses[0]->id);

        $this->export_context_data_for_user($this->user1->id, $context, 'enrol_gapply');

        $writer = writer::with_context($context);
        $subcontext = [get_string('enrolmentapplications', 'enrol_gapply'), $application->id];
        $data = $writer->get_data($subcontext);
        $this->assertEquals(get_string('approved', 'enrol_gapply'), $data->status);
        $this->assertStringContainsString('I would like to join', $data->applicationtext);
        $this->assertStringContainsString('Welcome aboard', $data->outcomemessage);
        $this->assertArrayHasKey('cv.txt', $writer->get_files($subcontext));
    }

    public function test_delete_data_for_all_users_in_context(): void {
        global $DB;

        $mine = $this->apply(0, $this->user1);
        $theirs = $this->apply(0, $this->user2);
        $elsewhere = $this->apply(1, $this->user1);

        provider::delete_data_for_all_users_in_context(\context_course::instance($this->courses[0]->id));

        $this->assertFalse($DB->record_exists('enrol_gapply', ['courseid' => $this->courses[0]->id]));
        $this->assertEquals(0, $this->count_files(0, $mine));
        $this->assertEquals(0, $this->count_files(0, $theirs));
        $this->assertTrue($DB->record_exists('enrol_gapply', ['id' => $elsewhere->id]));
        $this->assertEquals(1, $this->count_files(1, $elsewhere));
    }

    public function test_delete_data_for_user(): void {
        global $DB;

        $mine = $this->apply(0, $this->user1);
        $theirs = $this->apply(0, $this->user2);
        $elsewhere = $this->apply(1, $this->user1);

        $contextlist = new approved_contextlist(
            $this->user1,
            'enrol_gapply',
            [\context_course::instance($this->courses[0]->id)->id]
        );
        $sink = $this->redirectEvents();
        provider::delete_data_for_user($contextlist);
        $events = $sink->get_events();
        $sink->close();

        $this->assertFalse($DB->record_exists('enrol_gapply', ['id' => $mine->id]));
        $this->assertEquals(0, $this->count_files(0, $mine));
        $this->assertTrue($DB->record_exists('enrol_gapply', ['id' => $theirs->id]));
        $this->assertEquals(1, $this->count_files(0, $theirs));
        $this->assertTrue($DB->record_exists('enrol_gapply', ['id' => $elsewhere->id]));
        $this->assertEquals(1, $this->count_files(1, $elsewhere));
        // Privacy deletions trigger no application events.
        $this->assertEmpty(array_filter($events, fn($event) => $event instanceof \enrol_gapply\event\application_base));
    }

    public function test_delete_data_for_users(): void {
        global $DB;

        $user3 = $this->getDataGenerator()->create_user();
        $one = $this->apply(0, $this->user1);
        $two = $this->apply(0, $this->user2);
        $three = $this->apply(0, $user3);
        $elsewhere = $this->apply(1, $this->user1);

        $context = \context_course::instance($this->courses[0]->id);
        provider::delete_data_for_users(new approved_userlist($context, 'enrol_gapply', [$this->user1->id, $this->user2->id]));

        $this->assertFalse($DB->record_exists('enrol_gapply', ['id' => $one->id]));
        $this->assertFalse($DB->record_exists('enrol_gapply', ['id' => $two->id]));
        $this->assertEquals(0, $this->count_files(0, $one));
        $this->assertEquals(0, $this->count_files(0, $two));
        $this->assertTrue($DB->record_exists('enrol_gapply', ['id' => $three->id]));
        $this->assertEquals(1, $this->count_files(0, $three));
        $this->assertTrue($DB->record_exists('enrol_gapply', ['id' => $elsewhere->id]));
    }
}
