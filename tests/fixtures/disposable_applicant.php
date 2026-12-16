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
 * Integration assertions for a disposable database without PHPUnit provisioning.
 *
 * @package    enrol_gapply
 * @category   test
 * @copyright  2026 Digitech
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use enrol_gapply\external\applicant;
use enrol_gapply\local\application;

// Fail closed before any write. The scratch config is created inside a fresh isolated container.
if (
    !CLI_SCRIPT || getenv('GAPPLY_DISPOSABLE') !== '1' || $CFG->wwwroot !== 'http://127.0.0.1:8999'
    || $CFG->dataroot !== '/sandbox/moodledata' || $CFG->dbname !== 'gapply_fixture'
    || $CFG->dbhost !== '127.0.0.1' || $CFG->prefix !== 'gaf_' || empty($CFG->noemailever)
) {
    throw new coding_exception('This fixture can only run inside the disposable sandbox.');
}
if ($DB->count_records('enrol_gapply') !== 0 || $DB->count_records('course') !== 1) {
    throw new coding_exception('The fixture requires an empty LMS.');
}

require_once($CFG->libdir . '/testing/generator/data_generator.php');
require_once($CFG->libdir . '/filelib.php');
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

$generator = new testing_data_generator();
set_config('enrol_plugins_enabled', 'manual,guest,self,gapply');
$setuser(get_admin());
$course = $generator->create_course(['visible' => 1]);
$owner = $generator->create_user();
$other = $generator->create_user();
$manager = $generator->create_user();
$context = context_course::instance($course->id);
$generator->enrol_user($manager->id, $course->id, 'editingteacher');
$plugin = enrol_get_plugin('gapply');
$id = $plugin->add_instance($course, [
    'name' => 'Synthetic application', 'status' => ENROL_INSTANCE_ENABLED, 'customint1' => 1, 'customint2' => 1,
    'customint5' => 1, 'customint6' => 1000, 'customchar3' => '1', 'customtext2' => '.txt',
]);
$context = context_course::instance($course->id);
$draft = static function (stdClass $u, string $name, string $content, int $itemid = 0): int {
    $itemid = $itemid ?: file_get_unused_draft_itemid();
    get_file_storage()->create_file_from_string([
        'contextid' => context_user::instance($u->id)->id, 'component' => 'user', 'filearea' => 'draft',
        'itemid' => $itemid, 'filepath' => '/', 'filename' => $name, 'userid' => $u->id,
    ], $content);
    return $itemid;
};

$setuser(guest_user());
$reject(static fn() => applicant::get_state($id), 'appunavailable');
$setuser($other);
$otherdraft = $draft($other, 'other.txt', 'synthetic other content');
$setuser($owner);
$state = external_api::clean_returnvalue(applicant::get_state_returns(), applicant::get_state($id));
$check(
    $state['state'] === 'available' && $state['requirefiles'] && $state['requiretext'] && $state['maxfiles'] === 1,
    'prospective owner gets required editor and attachment settings'
);
$reject(static fn() => applicant::get_state(-1), 'appunavailable');
$reject(static fn() => applicant::submit($id, ''), 'appinvalidtext');
$reject(static fn() => applicant::submit($id, '<p>&nbsp;</p>'), 'appinvalidtext');
$reject(static fn() => applicant::submit($id, '<p>text</p>'), 'appfilemissing');
$reject(static fn() => applicant::submit($id, '<p>text</p>', $otherdraft), 'appinvaliddraft');
$badtype = $draft($owner, 'disallowed.pdf', 'synthetic file');
$reject(static fn() => applicant::submit($id, '<p>text</p>', $badtype), 'appfilelimits');
$toobig = $draft($owner, 'big.txt', str_repeat('a', 1001));
$reject(static fn() => applicant::submit($id, '<p>text</p>', $toobig), 'appfilelimits');
$twodraft = $draft($owner, 'one.txt', 'one');
$draft($owner, 'two.txt', 'two', $twodraft);
$reject(static fn() => applicant::submit($id, '<p>text</p>', $twodraft), 'err_maxfiles');
$check($DB->count_records('enrol_gapply') === 0, 'denials create no applications');

$own = $draft($owner, 'synthetic.txt', 'synthetic own content');
$DB->set_field('enrol', 'customtext3', 'idnumber', ['id' => $id]);
$state = applicant::get_state($id);
$check($state['state'] === 'profile' && count($state['missingfields']) === 1, 'profile prerequisite');
$reject(static fn() => applicant::submit($id, '<p>text</p>', $own), 'appunavailable');
$DB->set_field('enrol', 'customtext3', null, ['id' => $id]);
$DB->set_field('enrol', 'customint8', time() - HOURSECS, ['id' => $id]);
$check(applicant::get_state($id)['state'] === 'closed', 'past application deadline');
$reject(static fn() => applicant::submit($id, '<p>text</p>', $own), 'appunavailable');
$DB->set_field('enrol', 'customint8', 0, ['id' => $id]);
$DB->set_field('enrol', 'status', ENROL_INSTANCE_DISABLED, ['id' => $id]);
$reject(static fn() => applicant::get_state($id), 'appunavailable');
$DB->set_field('enrol', 'status', ENROL_INSTANCE_ENABLED, ['id' => $id]);
$DB->set_field('course', 'visible', 0, ['id' => $course->id]);
$reject(static fn() => applicant::get_state($id), 'appunavailable');
$DB->set_field('course', 'visible', 1, ['id' => $course->id]);

$generator->enrol_user($other->id, $course->id, 'student');
$DB->set_field('enrol', 'customchar1', '1', ['id' => $id]);
$check(applicant::get_state($id)['state'] === 'full', 'capacity policy blocks applications when full');
$reject(static fn() => applicant::submit($id, '<p>text</p>', $own), 'appunavailable');
$DB->set_field('enrol', 'customchar2', '1', ['id' => $id]);
$check(applicant::get_state($id)['state'] === 'available', 'allow-over-capacity setting retains application eligibility');

$check(applicant::submit($id, '<p>My <strong>synthetic</strong> application</p>', $own)['status'], 'successful submit');
$check(applicant::submit($id, '<p>retry</p>', $own)['status'], 'duplicate response is idempotent');
$status = external_api::clean_returnvalue(applicant::get_state_returns(), applicant::get_state($id));
$appid = $status['applicationid'];
$check(
    $DB->count_records('enrol_gapply') === 1 && $status['state'] === 'new' && $status['canwithdraw']
        && $status['attachments'][0]['filename'] === 'synthetic.txt' && !is_enrolled($context, $owner, '', true),
    'pending application with an attachment, but no course enrolment'
);

// Test reserved output via the same external API as stock App, without credentials or network transport.
$handler = \tool_mobile\external::get_content('enrol_gapply', 'enrol_handler');
$check(
    strpos($handler['javascript'], 'navigateToSitePath') !== false && empty($handler['otherdata']),
    'reserved enrol handler returns only the native navigation script'
);
$page = \tool_mobile\external::get_content('enrol_gapply', 'application_page', [['name' => 'instanceid', 'value' => $id]]);
$check(
    strpos($page['templates'][0]['html'], '<core-rich-text-editor') !== false
        && $page['otherdata'] === [['name' => 'instanceid', 'value' => $id]],
    'reserved page is a native shell, not personal data'
);
$file = get_file_storage()->get_file($context->id, 'enrol_gapply', 'applyfile', $appid, '/', 'synthetic.txt');
$check(
    application::can_read_files($course, $context, $appid) && $file->get_content() === 'synthetic own content',
    'unenrolled owner has access and permanent file content matches'
);

$setuser($other);
$check(
    applicant::get_state($id)['applicationid'] === 0 && !application::can_read_files($course, $context, $appid),
    'unrelated applicant sees no application or attachment access'
);
$check(
    enrol_gapply_pluginfile($course, null, $context, 'applyfile', [$appid, 'synthetic.txt'], false) === false,
    'pluginfile denies cross-user access before streaming'
);
$reject(static fn() => applicant::withdraw($id, $appid), 'appwithdrawdenied');
$setuser($manager);
$check(application::can_read_files($course, $context, $appid), 'course manager retains attachment access');

// Test the actual Moodle HTTP download endpoint. Tokens and responses remain in the loopback sandbox and are not printed.
$setuser(get_admin());
set_config('enablewebservices', 1);
$service = $DB->get_record('external_services', ['shortname' => MOODLE_OFFICIAL_MOBILE_SERVICE], '*', MUST_EXIST);
$DB->update_record('external_services', (object) ['id' => $service->id, 'enabled' => 1, 'downloadfiles' => 1]);
$token = static function (stdClass $user) use ($service): string {
    return \core_external\util::generate_token(
        EXTERNAL_TOKEN_PERMANENT,
        $service,
        $user->id,
        context_system::instance(),
        time() + 300
    );
};
$ownertoken = $token($owner);
$othertoken = $token($other);
$managertoken = $token($manager);
$download = static function (string $fileurl, string $token, array $params = []): array {
    $url = new moodle_url($fileurl, $params + ['token' => $token]);
    $headers = [];
    $curl = curl_init($url->out(false));
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$headers): int {
            if (strpos($line, ':') !== false) {
                [$name, $value] = explode(':', $line, 2);
                $headers[strtolower($name)] = trim($value);
            }
            return strlen($line);
        },
    ]);
    $body = curl_exec($curl);
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    $sentfile = preg_match('/^attachment\b/i', $headers['content-disposition'] ?? '') === 1;
    return ['status' => $status, 'body' => $body, 'sentfile' => $sentfile, 'cache' => $headers['cache-control'] ?? ''];
};
$url = $status['attachments'][0]['fileurl'];
$check(
    strpos($url, '/webservice/pluginfile.php') !== false && strpos($url, 'token=') === false
        && $status['attachments'][0]['previewkind'] === 'text',
    'owner state returns a token-free webservice endpoint and a text preview capability'
);
$reply = $download($url, $ownertoken, ['gapplynative' => 'preview']);
$check(
    $reply['status'] === 200 && $reply['sentfile'] && $reply['body'] === 'synthetic own content'
        && strpos($reply['cache'], 'max-age=0') !== false,
    'owner reads exact bytes as a non-cacheable attachment via real HTTP'
);
$check(
    $download($url, $ownertoken, ['gapplynative' => 'save'])['body'] === 'synthetic own content',
    'owner can explicitly save the same file via real HTTP'
);
$check(
    $download($url, $managertoken, ['gapplynative' => 'preview'])['body'] === 'synthetic own content',
    'authorized course manager can retrieve the file'
);
foreach ([$othertoken, str_repeat('0', 32)] as $deniedtoken) {
    $reply = $download($url, $deniedtoken, ['gapplynative' => 'preview']);
    $check(!$reply['sentfile'] && $reply['body'] !== 'synthetic own content', 'cross-user or invalid token receives no attachment');
}
$reply = $download($url, $ownertoken, ['gapplynative' => 'preview', 'offline' => 1]);
$check($reply['status'] === 404 && !$reply['sentfile'], 'native marker cannot request Moodle offline file mode');
$reply = $download($url, $ownertoken, ['gapplynative' => 'preview', 'preview' => 'thumb']);
$check($reply['status'] === 404 && !$reply['sentfile'], 'native marker cannot invoke cached Moodle thumbnail mode');
$DB->set_field('external_services', 'downloadfiles', 0, ['id' => $service->id]);
$reply = $download($url, $ownertoken, ['gapplynative' => 'preview']);
$check(!$reply['sentfile'] && $reply['body'] !== 'synthetic own content', 'official service download setting is enforced');
$DB->set_field('external_services', 'downloadfiles', 1, ['id' => $service->id]);

$fileinfo = [
    'contextid' => $context->id, 'component' => 'enrol_gapply', 'filearea' => 'applyfile', 'itemid' => $appid, 'filepath' => '/',
];
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Y9SI1sAAAAASUVORK5CYII=');
$media = [
    'picture.png' => [$png, 'image/png', 'image', true, true],
    'bad.png' => ['This is not a PNG', 'image/png', 'image', true, false],
    'document.pdf' => ["%PDF-1.5\nSynthetic document", 'application/pdf', '', true, false],
    'image.svg' => ['<svg xmlns="http://www.w3.org/2000/svg"/>', 'image/svg+xml', '', false, false],
];
$setuser($owner);
foreach ($media as $filename => [$bytes, $mimetype, $previewkind, $cansave, $canpreview]) {
    get_file_storage()->create_file_from_string($fileinfo + ['filename' => $filename, 'mimetype' => $mimetype], $bytes);
    $files = external_api::clean_returnvalue(applicant::get_state_returns(), applicant::get_state($id))['attachments'];
    $metadata = array_column($files, null, 'filename')[$filename];
    $check(
        $metadata['previewkind'] === $previewkind && $metadata['cansave'] === $cansave,
        'supported action metadata: ' . $filename
    );
    $address = moodle_url::make_webservice_pluginfile_url($context->id, 'enrol_gapply', 'applyfile', $appid, '/', $filename);
    $result = $download($address->out(false), $ownertoken, ['gapplynative' => 'preview']);
    $check($result['sentfile'] === $canpreview, 'validated preview bytes only: ' . $filename);
    if ($canpreview) {
        $check($result['body'] === $bytes, 'raster bytes round-trip without conversion');
    }
    if ($filename === 'document.pdf' || !$cansave) {
        $result = $download($address->out(false), $ownertoken, ['gapplynative' => 'save']);
        $check($result['sentfile'] === $cansave, 'safe save does not open or serve active SVG: ' . $filename);
    }
}

$setuser($owner);
$DB->set_field('enrol_gapply', 'status', 'approved', ['id' => $appid]);
$check(applicant::get_state($id)['state'] === 'noenrolment', 'approved without a corresponding enrolment is surfaced');
$reject(static fn() => applicant::withdraw($id, $appid), 'appwithdrawdenied');
$DB->set_field('enrol_gapply', 'status', 'waitlisted', ['id' => $appid]);
$DB->set_field('enrol', 'customchar3', '0', ['id' => $id]);
$reject(static fn() => applicant::withdraw($id, $appid), 'appwithdrawdenied');
$DB->set_field('enrol', 'customchar3', '1', ['id' => $id]);
$check(
    applicant::withdraw($id, $appid)['status'] && $DB->count_records('enrol_gapply') === 0
        && !get_file_storage()->get_file($context->id, 'enrol_gapply', 'applyfile', $appid, '/', 'synthetic.txt'),
    'waitlisted withdrawal removes the application and its attachment'
);
$reply = $download($url, $ownertoken, ['gapplynative' => 'preview']);
$check($reply['status'] === 404 && !$reply['sentfile'], 'stale attachment URL is denied after withdrawal');
