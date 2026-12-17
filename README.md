## Installing via uploaded ZIP file ##

1. Log in to your Moodle site as an admin and go to _Site administration >
   Plugins > Install plugins_.
2. Upload the ZIP file with the plugin code. You should only be prompted to add
   extra details if your plugin type is not automatically detected.
3. Check the plugin validation report and finish the installation.

## Installing manually ##

The plugin can be also installed by putting the contents of this directory to

    {your/moodle/dirroot}/enrol/gapply

Afterwards, log in to your Moodle site as an admin and go to _Site administration >
Notifications_ to complete the installation.

Alternatively, you can run

    $ php admin/cli/upgrade.php

to complete the installation from the command line.

## Moodle App ##

Applicants can apply, follow their application and withdraw it in the Moodle App, version 4.3
or later. Enable mobile web services in _Site administration > Mobile app > Mobile settings_.
Applicants then start from _Enrol me in this course_ on the course page in the app.

Managing applications is only available on the website.

## API ##

The plugin offers web service functions that return JSON, for systems that need to
read application statuses.

### Setting up access ###

1. Enable web services and the REST protocol (_Site administration > Server >
   Web services > Overview_).
2. Enable the pre-built **Enrollment application API** service (shortname
   `enrol_gapply_api`) under _Site administration > Server > Web services >
   External services_. It is disabled by default.
3. Authorise a service account for it. To list applications across the whole site,
   the account needs `enrol/gapply:manage` in the system context, for example the
   Manager role assigned at site level. To list one course, it needs the capability
   in that course.
4. Create a token for the account and the service.

### Functions ###

| Function | Use |
|---|---|
| `enrol_gapply_list_applications` | List applications for a course (`courseid`), an enrolment instance (`instanceid`) or the whole site (neither). Filter by `statuses`, `userids` and `modifiedsince`; page with `page` and `perpage` (at most 1000). |
| `enrol_gapply_get_application` | One application by `applicationid`, with its text, outcome message and attached files. |
| `enrol_gapply_get_status_counts` | Number of applications per status for an enrolment instance. |
| `enrol_gapply_manage_applications` | Approve, waitlist, reject or delete applications. |

Statuses are `new`, `approved`, `waitlisted` and `rejected`. Each application also
reports the applicant's actual enrolment (`active`, `suspended` or `none`), which can
differ from the status: for example, rejecting an approved application does not
unenrol the applicant.

Applicants are identified by user id and full name, plus the identity fields set in
_Show user identity_ that the account is allowed to see (`moodle/site:viewuseridentity`).

### Example ###

    curl "https://your.moodle/webservice/rest/server.php" \
      --data-urlencode "wstoken=YOUR_TOKEN" \
      --data-urlencode "wsfunction=enrol_gapply_list_applications" \
      --data-urlencode "moodlewsrestformat=json" \
      --data-urlencode "courseid=42" \
      --data-urlencode "statuses[0]=approved"

### Polling for changes ###

Every list response includes `servertime`. Store it, and pass it as `modifiedsince`
on the next call to get only the applications changed since then. Results are
ordered by time modified, and an application can appear in two polls in a row, so
process them idempotently. Deleted and withdrawn applications disappear from the
list rather than being reported.

### Events ###

Code running inside Moodle can observe the events instead of polling:
`\enrol_gapply\event\application_submitted`, `application_approved`,
`application_rejected`, `application_waitlisted`, `application_withdrawn` and
`application_deleted`.

## License ##

2022 Sokunthearith Makara <sokunthearithmakara@gmail.com>

This program is free software: you can redistribute it and/or modify it under
the terms of the GNU General Public License as published by the Free Software
Foundation, either version 3 of the License, or (at your option) any later
version.

This program is distributed in the hope that it will be useful, but WITHOUT ANY
WARRANTY; without even the implied warranty of MERCHANTABILITY or FITNESS FOR A
PARTICULAR PURPOSE.  See the GNU General Public License for more details.

You should have received a copy of the GNU General Public License along with
this program.  If not, see <https://www.gnu.org/licenses/>.
