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

/**
 * Disposable manager, notification, and independent approval race assertions.
 *
 * @package    enrol_gapply
 * @category   test
 * @copyright  2026 Digitech
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use enrol_gapply\external;
use enrol_gapply\external\applicant;
use enrol_gapply\external\manager;
use enrol_gapply\local\application;

if (
    !CLI_SCRIPT || getenv('GAPPLY_DISPOSABLE') !== '1' || $CFG->wwwroot !== 'http://127.0.0.1:8999'
    || $CFG->dataroot !== '/sandbox/moodledata' || $CFG->dbname !== 'gapply_fixture'
    || $CFG->dbhost !== '127.0.0.1' || $CFG->prefix !== 'gaf_' || empty($CFG->noemailever)
) {
    throw new coding_exception('This fixture can only run inside the disposable sandbox.');
}

if (($argv[1] ?? '') === 'manager-race-worker') {
    // Independent PHP/DB connection. Stdout carries only the handshake and a result code.
    [, , $userid, $instanceid, $applicationid] = $argv;
    \core\session\manager::set_user(core_user::get_user((int) $userid, '*', MUST_EXIST));
    echo "ready\n";
    try {
        $result = external_api::call_external_function('enrol_gapply_manager_approve', [
            'instanceid' => (int) $instanceid,
            'applicationid' => (int) $applicationid,
        ]);
        $outcome = $result['error'] ? ($result['exception']->errorcode ?? 'unexpected') :
            ($result['data']['approved'] ? 'approved' : 'false');
        echo $outcome . "\n";
    } catch (Throwable $e) {
        echo ($e->errorcode ?? 'unexpected') . "\n";
    }
    return;
}

require_once($CFG->libdir . '/testing/generator/data_generator.php');
require_once($CFG->libdir . '/filelib.php');
require_once($CFG->dirroot . '/group/lib.php');

$check = static function (bool $ok, string $test): void {
    if (!$ok) {
        throw new RuntimeException('Failed: ' . $test);
    }
    echo "PASS $test\n";
};
$reject = static function (callable $call, string $code) use ($check): void {
    try {
        $call();
    } catch (moodle_exception $exception) {
        $check($exception->errorcode === $code, 'expected denial ' . $code . '; received ' . $exception->errorcode);
        return;
    }
    throw new RuntimeException('Expected denial ' . $code);
};
$setuser = static function (stdClass $user): void {
    \core\session\manager::set_user(clone $user);
};
$notifications = static function (array $conditions = []) use ($DB): array {
    return $DB->get_records('notifications', $conditions + ['component' => 'enrol_gapply', 'eventtype' => 'gapply']);
};
$generator = new testing_data_generator();
$setuser(get_admin());
set_config('enrol_plugins_enabled', 'manual,guest,self,gapply');

// A local language pack proves recipient localization without downloading a language or sending mail.
$langdir = make_writable_directory($CFG->dataroot . '/lang/zz_gapply');
file_put_contents($langdir . '/langconfig.php', '<?php $string["thislanguage"] = "Synthetic"; $string["parentlanguage"] = "en";');
file_put_contents($langdir . '/enrol_gapply.php', <<<'LANG'
<?php
$string['newapplicationfor'] = 'Localized submission {$a}';
$string['applicationapproved'] = 'Localized approval {$a}';
$string['viewcourse'] = 'Localized course link';
$string['manageapplications'] = 'Localized manager link';
LANG
);
get_string_manager()->reset_caches();
set_config('sendnotificationinrecipientlang', 1, 'enrol_gapply');

$course = $generator->create_course(['shortname' => 'gapply-manager-fixture', 'visible' => 1]);
$othercourse = $generator->create_course(['shortname' => 'gapply-manager-other-fixture', 'visible' => 1]);
$context = context_course::instance($course->id);
$teacher = $generator->create_user(['lang' => 'zz_gapply']);
$sitemanager = $generator->create_user();
$viewingmanager = $generator->create_user();
$nonediting = $generator->create_user();
$applicant = $generator->create_user(['lang' => 'zz_gapply']);
$studentrole = $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
$managerrole = $DB->get_field('role', 'id', ['shortname' => 'manager'], MUST_EXIST);
$editingrole = $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
$noneditingrole = $DB->get_field('role', 'id', ['shortname' => 'teacher'], MUST_EXIST);
$generator->enrol_user($teacher->id, $course->id, 'editingteacher');
$generator->enrol_user($sitemanager->id, $course->id, 'student');
$generator->enrol_user($nonediting->id, $course->id, 'teacher');
role_assign($managerrole, $sitemanager->id, context_system::instance()->id);
role_assign($managerrole, $viewingmanager->id, context_system::instance()->id);
$group = $generator->create_group(['courseid' => $course->id]);
$foreigngroup = $generator->create_group(['courseid' => $othercourse->id]);
$end = time() + DAYSECS;
$plugin = enrol_get_plugin('gapply');
$instanceid = $plugin->add_instance($course, array_replace($plugin->get_instance_defaults(), [
    'name' => 'Synthetic review', 'status' => ENROL_INSTANCE_ENABLED, 'roleid' => $studentrole,
    'enrolenddate' => $end, 'customint1' => 1, 'customint2' => 1, 'customint5' => 1,
    'customint6' => 1000, 'customtext2' => '.txt',
    'customtext4' => [$teacher->id, $sitemanager->id, $viewingmanager->id, $nonediting->id],
]));
$otherinstanceid = $plugin->add_instance($othercourse, array_replace($plugin->get_instance_defaults(), [
    'name' => 'Foreign instance', 'status' => ENROL_INSTANCE_ENABLED,
]));
$instance = $DB->get_record('enrol', ['id' => $instanceid], '*', MUST_EXIST);

$recipients = array_keys($plugin->get_application_notification_recipients($instance, $context));
sort($recipients);
$check(
    $recipients === [(int) $teacher->id, (int) $sitemanager->id],
    'configured recipients require enrolment and manage capability'
);
$manual = $DB->get_field('enrol', 'id', ['courseid' => $course->id, 'enrol' => 'manual'], MUST_EXIST);
$ue = $DB->get_record('user_enrolments', ['enrolid' => $manual, 'userid' => $sitemanager->id], '*', MUST_EXIST);
$DB->set_field('user_enrolments', 'status', ENROL_USER_SUSPENDED, ['id' => $ue->id]);
$check(
    !is_enrolled($context, $sitemanager, '', true)
        && isset($plugin->get_application_notification_recipients($instance, $context)[$sitemanager->id]),
    'existing notification policy uses is_enrolled onlyactive=false'
);
$DB->set_field('user_enrolments', 'status', ENROL_USER_ACTIVE, ['id' => $ue->id]);

$setuser($applicant);
$draftid = file_get_unused_draft_itemid();
get_file_storage()->create_file_from_string([
    'contextid' => context_user::instance($applicant->id)->id, 'component' => 'user', 'filearea' => 'draft',
    'itemid' => $draftid, 'filepath' => '/', 'filename' => 'manager-fixture.txt', 'userid' => $applicant->id,
], 'synthetic review data');
applicant::submit($instanceid, '<p>Review <strong>this</strong></p>', $draftid);
$first = $DB->get_record('enrol_gapply', ['instance' => $instanceid, 'userid' => $applicant->id], '*', MUST_EXIST);
$notices = $notifications(['useridfrom' => $applicant->id]);
$byrecipient = array_column($notices, null, 'useridto');
$check(
    count($byrecipient) === 2 && isset($byrecipient[$teacher->id], $byrecipient[$sitemanager->id]),
    'both enrolled managers get notifications'
);
foreach ($notices as $notice) {
    // The logical link is unchanged, and the stored notification now carries an unescaped canonical URL string.
    $expectedurl = new moodle_url('/enrol/gapply/manage.php', ['id' => $instanceid, 'aid' => $first->id]);
    parse_str(parse_url($notice->contexturl, PHP_URL_QUERY), $route);
    $check(
        $notice->contexturl === $expectedurl->out(false)
        && parse_url($notice->contexturl, PHP_URL_PATH) === '/enrol/gapply/manage.php'
        && $route === ['id' => (string) $instanceid, 'aid' => (string) $first->id] && empty($notice->customdata)
        && strpos($notice->fullmessagehtml, 'href="' . s($expectedurl->out(false)) . '"') !== false,
        'stored submission has a canonical URL, routing IDs, escaped href and unchanged provider metadata'
    );
}
$message = (new ReflectionMethod($plugin, 'build_notification'))->invoke($plugin, $teacher, $applicant, (object) [
    'subject' => 'Synthetic notification',
    'text' => 'Synthetic notification',
    'contexturl' => $expectedurl,
    'contexturlname' => 'Synthetic manager link',
]);
$payload = clone $message->get_eventobject_for_processor('airnotifier');
unset($payload->userfrom, $payload->userto, $payload->fullmessage, $payload->fullmessagehtml, $payload->fullmessageformat);
$payload->encrypted = false;
require_once($CFG->dirroot . '/message/output/airnotifier/message_output_airnotifier.php');
$unencrypted = (new ReflectionMethod(message_output_airnotifier::class, 'encrypt_payload'))
    ->invoke(new message_output_airnotifier(), $payload, new stdClass());
$extra = json_decode(json_encode(['extra' => $unencrypted], JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR)['extra'];
$check(
    is_string($extra['contexturl']) && $extra['contexturl'] === $expectedurl->out(false)
    && $extra['component'] === 'enrol_gapply' && $extra['name'] === 'gapply' && !$extra['encrypted'],
    'actual gapply processor event survives the stock unencrypted push JSON path without sending a push'
);
$check(str_starts_with($byrecipient[$teacher->id]->subject, 'Localized submission '), 'submission recipient language preserved');
$reject(static fn() => manager::list_pending($course->id), 'nopermissions');
$reject(static fn() => manager::get_application($instanceid, $first->id), 'nopermissions');
$reject(static fn() => manager::approve($instanceid, $first->id), 'nopermissions');

$seed = static function (int $instance, int $courseid, int $userid, string $status, int $time) use ($DB): int {
    return $DB->insert_record('enrol_gapply', (object) [
        'instance' => $instance, 'courseid' => $courseid, 'userid' => $userid, 'applytext' => '', 'format' => FORMAT_HTML,
        'status' => $status, 'usermodified' => $userid, 'timecreated' => $time, 'timemodified' => $time,
    ]);
};
$time = (int) $first->timecreated;
$second = $generator->create_user();
$other = $generator->create_user();
$third = $generator->create_user();
$secondid = $seed($instanceid, $course->id, $second->id, 'waitlisted', $time);
$thirdid = $seed($instanceid, $course->id, $third->id, 'rejected', $time);
$foreignid = $seed($otherinstanceid, $othercourse->id, $other->id, 'new', $time);
$selfid = $seed($instanceid, $course->id, $teacher->id, 'new', $time);
$suspended = $generator->create_user(['suspended' => 1]);
$inactiveid = $seed($instanceid, $course->id, $suspended->id, 'new', $time);

$setuser($teacher);
$list = manager::list_pending($course->id, 0, 0, 2);
$queue = external_api::clean_returnvalue(manager::list_pending_returns(), $list);
$check($queue['total'] === 4 && $queue['hasmore'], 'pending queue is bounded and excludes historic or foreign applications');
$check(
    array_column($queue['items'], 'applicationid') === [$inactiveid, $selfid],
    'pending queue ties sort by descending application ID'
);
$page = manager::list_pending(0, $instanceid, 2, 2);
$check(
    array_column($page['items'], 'applicationid') === [$secondid, (int) $first->id] && !$page['hasmore'],
    'instance-derived next page'
);
$reject(static fn() => manager::list_pending(0), 'invalidparameter');
$reject(static fn() => manager::list_pending($course->id, $otherinstanceid), 'invalidparameter');
$reject(static fn() => manager::list_pending($course->id, 0, 0, 101), 'invalidparameter');
$reject(static fn() => manager::get_application($instanceid, $foreignid), 'invalidparameter');
$reject(static fn() => manager::approve($instanceid, $foreignid), 'invalidparameter');
$reject(static fn() => manager::approve($instanceid, $selfid), 'invalidparameter');
$reject(static fn() => manager::approve($instanceid, $inactiveid), 'invalidparameter');
$reject(static fn() => manager::approve($instanceid, $first->id, $managerrole), 'invalidparameter');
$reject(static fn() => manager::approve($instanceid, $first->id, 0, 0, $time - 60), 'invalidparameter');
$reject(static fn() => manager::approve($instanceid, $first->id, 0, -2, 0), 'invalidparameter');
$reject(static fn() => manager::approve($instanceid, $first->id, 0, 0, 0, [$foreigngroup->id]), 'invalidparameter');
$reject(
    static fn() => external::manage_applications('approve', [$first->id, $foreignid], $instanceid, $studentrole),
    'invalidparameter'
);
$check(
    !$DB->record_exists('user_enrolments', ['enrolid' => $instanceid, 'userid' => $applicant->id]),
    'a mixed Web batch with a foreign application commits nothing'
);
$applicationdetail = manager::get_application($instanceid, $first->id);
$detail = external_api::clean_returnvalue(manager::get_application_returns(), $applicationdetail);
$check(
    $detail['canapprove'] && $detail['roleid'] == $studentrole && $detail['timeend'] == $end
        && preg_match('/Review\s+this/i', $detail['applytext']) && strpos($detail['applytext'], '<') === false
        && !isset($detail['email'], $detail['userid']),
    'manager detail provides scoped defaults, safe application text and minimal identity'
);
$attachment = $detail['attachments'][0];
$check(
    $attachment['filename'] === 'manager-fixture.txt' && $attachment['previewkind'] === 'text'
        && strpos($attachment['fileurl'], '/webservice/pluginfile.php') !== false
        && strpos($attachment['fileurl'], 'token=') === false
        && application::can_read_files($course, $context, $first->id),
    'manager detail uses the existing 1602 attachment contract and file ACL'
);

$setuser($nonediting);
$reject(static fn() => manager::list_pending($course->id), 'nopermissions');
assign_capability('enrol/gapply:manage', CAP_ALLOW, $noneditingrole, $context->id);
$setuser($nonediting);
$check(
    !manager::get_application($instanceid, $first->id)['canapprove'],
    'granted non-editing teacher may review but lacks role assignment'
);
$reject(static fn() => manager::approve($instanceid, $first->id), 'invalidparameter');
$setuser(get_admin());
assign_capability('moodle/course:viewhiddencourses', CAP_PROHIBIT, $noneditingrole, $context->id);
$DB->set_field('course', 'visible', 0, ['id' => $course->id]);
$setuser($nonediting);
$reject(static fn() => manager::get_application($instanceid, $first->id), 'requireloginerror');
$setuser(get_admin());
$DB->set_field('course', 'visible', 1, ['id' => $course->id]);
unassign_capability('moodle/course:viewhiddencourses', $noneditingrole, $context->id);

$setuser(get_admin());
assign_capability('moodle/course:managegroups', CAP_PROHIBIT, $editingrole, $context->id);
$setuser($teacher);
$check(manager::get_application($instanceid, $first->id)['groups'] === [], 'unauthorized group choices are omitted');
$reject(static fn() => manager::approve($instanceid, $first->id, 0, 0, 0, [$group->id]), 'nopermissions');
$setuser(get_admin());
unassign_capability('moodle/course:managegroups', $editingrole, $context->id);

$setuser($teacher);
$mobileapproval = manager::approve($instanceid, $first->id, 0, -1, -1, [$group->id], 'Hello {{firstname}}');
$check($mobileapproval['approved'], 'teacher approval');
$setuser($sitemanager);
$start = time() + 60;
$siteapproval = manager::approve($instanceid, $secondid, $studentrole, $start, 0, [$group->id]);
$check($siteapproval['approved'], 'enrolled site-scope notification recipient can approve in the App');

$fourth = $generator->create_user();
$fourthid = $seed($instanceid, $course->id, $fourth->id, 'new', $time);
$setuser($viewingmanager);
$check(!is_enrolled($context, $viewingmanager), 'site-scope viewing manager has no enrolment');
$check(manager::get_application($instanceid, $fourthid)['canapprove'], 'site-scope manager can review through valid course access');
$viewingapproval = manager::approve($instanceid, $fourthid, $studentrole, $start, 0, [$group->id]);
$check($viewingapproval['approved'], 'unenrolled site manager approval');
$check(!manager::get_application($instanceid, $thirdid)['canapprove'], 'rejected detail remains read-only in the App');
$reject(static fn() => manager::approve($instanceid, $thirdid), 'appmanagerprocessed');
$reject(static fn() => manager::approve($instanceid, $first->id), 'appmanagerprocessed');

$setuser($teacher);
$check(
    external::manage_applications('approve', [$thirdid], $instanceid, $studentrole, $start, 0, [$group->id]),
    'legitimate rejected-to-approved Web transition'
);
$reject(
    static fn() => external::manage_applications('approve', [$thirdid], $instanceid, $studentrole),
    'appmanagerprocessed'
);

$approved = [
    [$first->id, $applicant, 0, $end],
    [$secondid, $second, $start, 0],
    [$thirdid, $third, $start, 0],
    [$fourthid, $fourth, $start, 0],
];
foreach ($approved as [$id, $recipient, $expectedstart, $expectedend]) {
    $enrolment = $DB->get_record('user_enrolments', ['enrolid' => $instanceid, 'userid' => $recipient->id], '*', MUST_EXIST);
    $check(
        (int) $enrolment->timestart === $expectedstart && (int) $enrolment->timeend === $expectedend
            && groups_is_member($group->id, $recipient->id)
            && $DB->get_field('enrol_gapply', 'status', ['id' => $id]) === 'approved',
        'approval persisted exact dates, grouping and final status'
    );
    $check(
        $DB->record_exists('role_assignments', [
            'contextid' => $context->id, 'userid' => $recipient->id, 'roleid' => $studentrole,
        ]),
        'approval assigned the selected course role'
    );
    $notices = $notifications(['useridto' => $recipient->id]);
    $check(count($notices) === 1, 'exactly one approval notification');
    $notice = reset($notices);
    $check(
        $notice->contexturl === (new moodle_url('/course/view.php', ['id' => $course->id]))->out(false)
            && empty($notice->customdata) && (int) $notice->fullmessageformat === (int) FORMAT_MARKDOWN,
        'approved notification retains the core course route and message metadata'
    );
    if ($recipient->id === $applicant->id) {
        $check(str_starts_with($notice->subject, 'Localized approval '), 'approval recipient language preserved');
    }
}

$service = $DB->get_record('external_services', ['shortname' => MOODLE_OFFICIAL_MOBILE_SERVICE], '*', MUST_EXIST);
foreach (['list', 'get_application', 'approve'] as $name) {
    $check(
        $DB->record_exists('external_services_functions', [
            'externalserviceid' => $service->id, 'functionname' => 'enrol_gapply_manager_' . $name,
        ]),
        'manager service member: ' . $name
    );
}
$check(
    !$DB->record_exists('external_services_functions', [
        'externalserviceid' => $service->id, 'functionname' => 'enrol_gapply_manage_applications',
    ]),
    'legacy all-actions service was not exposed to Mobile'
);

// Hold the real shared lock while two independent service calls begin against the same DB/dataroot.
$racer = $generator->create_user();
$raceid = $seed($instanceid, $course->id, $racer->id, 'new', $time);
$workers = [];
$bootstrap = 'define("CLI_SCRIPT", true); define("WS_SERVER", true); require "config.php"; '
    . 'require "enrol/gapply/tests/fixtures/disposable_manager.php";';
try {
    $startworkers = static function () use (
        $instanceid,
        $raceid,
        $teacher,
        $viewingmanager,
        $bootstrap,
        $DB,
        $check,
        &$workers
    ): void {
        foreach ([$teacher, $viewingmanager] as $operator) {
            $command = [PHP_BINARY, '-r', $bootstrap, '--', 'manager-race-worker', $operator->id, $instanceid, $raceid];
            $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            if (!is_resource($process)) {
                throw new RuntimeException('Could not launch independent approval request.');
            }
            stream_set_timeout($pipes[1], 6);
            $workers[] = [$process, $pipes];
        }
        foreach ($workers as [$process, $pipes]) {
            $check(trim((string) fgets($pipes[1])) === 'ready', 'independent approval worker reached the dispatch gate');
        }
        $read = array_map(static fn($worker) => $worker[1][1], $workers);
        $write = $except = null;
        $check(
            stream_select($read, $write, $except, 0, 300000) === 0,
            'neither independent request returned while the lock was held'
        );
        $check(
            $DB->get_field('enrol_gapply', 'status', ['id' => $raceid]) === 'new',
            'coordinator-held instance lock has not let either overlapping request commit'
        );
    };
    application::locked($instanceid, $startworkers);
    $results = [];
    foreach ($workers as [$process, $pipes]) {
        $results[] = trim((string) fgets($pipes[1]));
    }
    sort($results);
    $check($results === ['appmanagerprocessed', 'approved'], 'independent requests give one approval and one conflict');
} finally {
    foreach ($workers as [$process, $pipes]) {
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
    }
}
$check(
    $DB->count_records('user_enrolments', ['enrolid' => $instanceid, 'userid' => $racer->id]) === 1
        && count($notifications(['useridto' => $racer->id])) === 1,
    'overlapping requests wrote one enrolment and one approval notification'
);
