# Classroom lessons and homework

## Staff

From the assigned teacher workspace, choose the exact section and subject, then open **الدروس والواجبات المنشورة**. Create a separate lesson or homework draft. Existing exact-pair homework records may be copied into a draft without their scores; the original record is unchanged. Save edits and review the saved title, instructions and audience before publishing. Homework has a due date; only a draft can be edited. Publish is immediate, with no approval, no notifications and no edits or withdrawals in this release. The authority is the active teaching assignment, not temporary cover or a timetable swap.

The teacher uses **عرض التسليمات** on a published homework item to read responses and record private, text-only feedback for each learner. Feedback locks that learner's submission against further changes, but the teacher can revise the feedback. Nothing here creates an exam mark, a grade or attendance. Academic supervisors see a publication log for their branch (institution administrators can filter all branches). The log shows what was published, when and by whom, without draft text, submissions, approval or editing controls.

## Student and guardian

In the family companion application, open **دروس وواجبات الفصل**. Students see only published posts for their current academic placement. Homework accepts text, a file, or both, with version checks. Until the teacher reviews it, the student can submit or edit it after the due date; a receipt after the school's local due date is marked late. The latest resubmission determines that label. For a student placed in the section after the due date, old homework is reference only. Guardians choose a linked child in the study tab and can read the published text and see submission status. They do not see student responses, private feedback, or attachments, and cannot submit. Children with no current academic section do not see guessed classroom content. Legacy coursework, grades and the separate curriculum workflow are unchanged.

## Storage and permissions

A new lesson/homework attachment or submission can be one PDF, PNG, JPEG or WebP, up to 8 MiB. The server checks the bytes and image dimensions; files are stored on Laravel's private local disk under `storage/app/private/academic-learning`, not on the public disk. Fly mounts `storage/app` persistently. Downloads require the actor's current scope and use attachment-only, `no-store` responses. The Docker image allows a multipart upload up to 8 MiB and a request body up to 16 MiB; Laravel still applies per-field validation. Builds outside the image should set matching PHP upload/body limits. App permission and module flags are checked on each request. Migration `000008` is additive; historical records are not reassigned.

## Verification

`LearningScopeTest` covers the exact-pair authorization and revocation, draft visibility, HTTP publishing and revision checks, audit and branch scoping, protected downloads, own student submissions, guardian-only status for the linked child, feedback and locking, the school timezone boundary, recent placement reference behavior, and actual Blade routes. As with other data on the private local disk, back up the mounted volume along with SQLite.
