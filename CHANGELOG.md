# Changelog

All notable changes to this project will be documented in this file.

## [2.5] - 2026-12-17
- Added Moodle App support for applicants. In the app, they can apply with text and attachments, see why they can't apply yet, follow the status of their application with its outcome message and files, and withdraw it where the course allows it. Needs version 4.3 of the app or later, and mobile web services enabled on the site.
- Withdrawing an application is now refused by the server when the course doesn't allow it or the application has been approved or rejected. Only the button was hidden before.
- Fixed two applications being created when the form is submitted twice at the same time.

## [2.4] - 2026-12-11
- Added events for the application lifecycle, so other plugins and integrations can react to status changes: `application_submitted`, `application_approved`, `application_rejected`, `application_waitlisted`, `application_withdrawn` and `application_deleted`. Each event carries the enrolment instance and the application status; status changes also carry the previous status, approvals carry the role, enrolment dates and groups, and deletions carry the reason (`manual`, `unenrolled` or `instancedeleted`). No event is triggered when the status does not change.
- Added web service functions that return JSON for integrations: `enrol_gapply_list_applications` lists applications for a course, an enrolment instance or the whole site, with status, user and time filters, paging, and polling by `modifiedsince`; `enrol_gapply_get_application` returns one application with its text, outcome message (with its tags filled in, as the applicant sees it) and files. Both include the applicant's actual enrolment and the identity fields the caller may see. A disabled-by-default **Enrollment application API** service bundles them for token access. See the README.
- Added database indexes for listing applications by instance and status, by user and by time modified.
- Application actions now run in a database transaction, so notifications and events are only sent when the change is saved.
- Fixed unenrolling a user deleting their applications in every application enrolment method of the course, rather than only the one they were unenrolled from.
- Fixed deleting an application enrolment method leaving its applications and attachments behind.
- Added a privacy provider, which had been missing, so applications and their attachments can be exported and deleted through Moodle's privacy tools.
- Fixed the applicant's name being empty in approval, rejection and waitlist notifications, including the `{{firstname}}`, `{{lastname}}` and `{{fullname}}` tags in custom messages.

## [2.3] - 2026-09-30
- Added support for Moodle 5.3.
- Added support for dark mode.

## [2.2] - 2026-06-11
- Fixed Moodle 4.2 compatibility on the manage applications page by removing the missing `core/modal_types` AMD dependency and using the default modal type exposed by `core/modal_factory`.
- Fixed applicant-facing attachment display after the application file itemid migration, and added an upgrade step to move legacy attachment records to application-id itemids.

## [2.1] - 2026-06-02
- Added check to make sure the users who were set to receive application notifications are still enrolled in the course before sending them the notification.
- Applied format_text to the application text.
- Added restriction to application attachment (only application owner and enrol_gapply:manage capability can view).
- Added support for format_mtube (MooTube) to display and process applications directly from the MooTube interface.

## [2.0] - 2026-05-07

### 🔄 Architectural Shift: AJAX to Web Services

- Removed `ajax.php`: The legacy AJAX handler has been completely replaced.
- New External API: `classes/external.php` and `db/services.php` have been added, implementing a robust Web Service layer. This handles all application lifecycle actions (approve, reject, waitlist, delete, withdraw) with better security and structured JSON responses.

### 🖼️ UI/UX Overhaul (Native Moodle Modals)

- Migration to `core/modal`: The custom modal logic has been replaced with native Moodle Modals for better accessibility and theme compatibility.
- Dual-Pane Detail View: New Mustache templates (`modal_body.mustache`, `modal_header.mustache`) implement a side-by-side layout for simultaneous document preview and application data management.
- Record Navigation: Added "Next" and "Previous" buttons within the modal, allowing admins to cycle through applications without closing and reopening the view.
- Custom messages for approval/rejection/waitlist and withdrawal.
- Search and launch application by application ID (aid).
- Notification now links to the specific application.

### 👥 Participants Page Integration

- Automated Helper: Added `amd/src/participants_helper.js`, which automatically initializes on the course participants page.
- Group Management: Improved "Add to Group" and "Remove from Group" functionality directly within the participants' interface.

### 📂 Critical Fix: File Storage Logic

- Standardized `itemid`: Changed the file storage logic to use the application's unique ID (`appid`) as the `itemid`. Previously, it used a concatenated string of `$instanceid . $userid`, which caused issues with multiple applications.
- Withdrawal Reason: The withdrawal workflow now captures a mandatory reason, which is included in the admin notification.

### 📈 Versioning & Compatibility

- Moodle 5.2 Support: Updated compatibility to support Moodle 5.2 (`$plugin->supported = [401, 502]`).

### 🚀 Optimized Performance

- Batch Database Updates: Refactored bulk actions (approve/reject) to use optimized SQL `JOIN`s and `UPDATE ... WHERE IN (...)` statements, eliminating N+1 query performance bottlenecks.

## [1.0.11] - 2025-04-22

- Support for Moodle 5.0

## [1.0.9] - 2024-10-08

### Added

- Ability for admin to set the default role assignment
- Ability for user with enrol/gapply:config capability to set the default role for new approved users
- Ability for user with enrol/gapply:manage capability to select the specific role for a specific user when approving the application
- Ability for user with enrol/gapply:manage capability to set enrollment dates for a specific user when approving the application
- Ability for applicant to withdraw their application if application is not yet processed

### Changed

- Change can_add_instance method to make sure only one application instance is allowed.
- Remove before_footer callback because it is no longer supported in 4.5.
- Remove $PAGE->set_context() on enrol_form because changing context from 40 to 10 is no longer allowed in 5.0.
- Include all user profile fields in user object before calling to $OUTPUT->user_picture as required in 4.5.

### Fixed

- Relative links caused issues in Moodle instances installed on sub-folder.
