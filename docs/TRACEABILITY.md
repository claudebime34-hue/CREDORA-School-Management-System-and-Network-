# CREDORA 2.0 — Requirements traceability

Maps the SRS v2.0 sections to where each requirement is implemented. Paths are relative to the project root.

## School Management System (SMS)

| SRS area | Implementation |
|---|---|
| Multi-tenant schools, tenant isolation | `app/core/db.php` (`tfind`, `sid()`), every query scoped by `school_id`; platform onboarding in `app/modules/platform/admin.php` |
| Authentication, roles, role switching | `app/modules/sms/auth.php`, `app/core/auth.php` (Argon2id, lockout, session epochs) |
| RBAC & per-user permission grants | `app/core/rbac.php`, `app/modules/sms/settings.php` (Users & permissions) |
| Admissions (online + desk), duplicate detection, enrolment | `sms/admissions.php`, `sms/students.php`, `sms/_student_helpers.php` |
| Students, guardians, parent-link verification, transfers, history | `sms/students.php`, `sms/parent.php` |
| Staff, contracts, leave, documents | `sms/staff.php` |
| Academic structure: years, terms, classes, subjects, curriculum, assignments | `sms/academic.php` |
| Timetable: constraint solver, locks, versions, publication, substitutions | `sms/timetable.php`, `app/core/solver.php`, `solver/solver.py` |
| Attendance (daily, offline-tolerant), justifications | `sms/attendance.php`, `assets/js/app.js` (local draft save) |
| Calendar & events | `sms/calendar.php` |
| Lesson plans, scheme of work, assignments & submissions | `sms/lessons.php`, `sms/assignments.php` |
| Exams, mark sheets, approval workflow, reopen with reason | `sms/exams.php`, `sms/marks.php` |
| Report cards, ranks, remarks, publication to parents | `sms/results.php`, `sms/_results_lib.php` |
| Fees: structure, invoices, payments, receipts, Mobile Money, reconciliation, refunds | `sms/finance.php`, `app/core/payments.php`, `api/payment_*.php` |
| Payroll (optional, plan-gated) | `sms/payroll.php`, `app/core/plans.php` |
| Parent portal | `sms/parent.php`, `sms/dashboard.php` |
| Parent school transport: route, stop, pick-up / drop-off times and driver contact | `sms/parent.php`, `sms/operations.php` |
| Parent canteen view: upcoming menus, active meal plan and dietary notes | `sms/parent.php`, `sms/operations.php` |
| Exam preparation: offline quizzes, practice papers, topic review, teacher corrections | `sms/exam_prep.php`, `assets/js/app.js`, `sw.js` |
| Teacher workspace | `sms/teacher.php`, `sms/dashboard.php` |
| Announcements, messaging, notifications | `sms/comms.php`, `sms/messages.php`, `sms/notifications.php`, `app/core/notify.php` |
| Reports & exports (CSV/print) | `sms/reports.php` |
| Audit log | `sms/audit.php`, `app/core/audit.php` |
| School settings, branding, grading scale, promotion | `sms/settings.php` |

## CREDORA Connect

| SRS area | Implementation |
|---|---|
| Registration, profile, profile strength, privacy | `connect/auth.php`, `connect/profile.php`, `connect/settings.php` |
| Feed, posts, polls, reposts, stories, hashtags | `connect/feed.php`, `connect/post.php`, `connect/stories.php` |
| Network & discovery | `connect/network.php`, `connect/search.php` |
| Messaging & message requests | `connect/messages.php`, `connect/_messaging.php` |
| Communities / groups | `connect/groups.php` |
| Continuing teacher development: downloadable modules, completion attestations, and subject / level mentoring circles | `connect/training.php`, `connect/groups.php`, `site/verify.php` |
| Resources (free / paid, copyright takedown) | `connect/resources.php` |
| Events & training, certificates | `connect/events.php` |
| Notifications, menu | `connect/notifications.php`, `connect/menu.php` |
| Plans & billing (Connect Pro, Recruiter Pack) | `connect/billing.php`, `app/core/plans.php` |

## CREDORA Careers

| SRS area | Implementation |
|---|---|
| Vacancies, search, recommendations, alerts | `careers/jobs.php` |
| Applications & candidate tracking | `careers/applications.php`, `careers/manage.php` (kanban) |
| Institution pages & verification | `careers/institution.php`, `platform/admin.php` |
| AI CV builder (facts-only, review before export) | `careers/cv.php` |

## CREDORA AI

| SRS area | Implementation |
|---|---|
| Gateway, credits, prompt registry, pseudonymisation, fallback | `app/core/ai.php` |
| Teacher AI tools | `connect/ai.php` |
| Human review requirement (AI-FR-006) | `careers/cv.php`, `connect/ai.php` |

## My School (SSO)

| SRS area | Implementation |
|---|---|
| OIDC provider per school (authorize, token, discovery) | `oidc/authorize.php`, `oidc/token.php`, `oidc/discovery.php` |
| Connect relying party (PKCE, nonce, state, callback) | `connect/myschool.php`, `oidc/callback.php`, `oidc/_lib.php` |
| Single-use launch token into the school | `oidc/launch.php` |
| School authority, suspend/revoke, immediate session end | `sms/settings.php` (My School links), `sso_grants` table |

## Non-functional

| Area | Implementation |
|---|---|
| Bilingual EN/FR | `app/core/i18n.php`, `lang/fr.php` |
| PWA / offline / low bandwidth | `manifest.webmanifest`, `sw.js`, `assets/vendor/` |
| Security headers, CSRF, signed private files | `app/bootstrap.php`, `app/core/helpers.php`, `app/core/upload.php` |
| REST API | `api/v1.php`, `docs/openapi.yaml` |

## Acceptance criteria (SRS §18) — `tests/acceptance.php`

| ID | Check |
|---|---|
| AC-001 | Class, subject, teacher assignment saved in the correct tenant; off-curriculum assignment rejected |
| AC-002 | Infeasible constraints → diagnostics, never a hard clash; publishing a clash is blocked and audited |
| AC-003 | Teacher attendance for assigned class only (403 otherwise) |
| AC-004 | Marks approval workflow, no edits after submission, audited; out-of-range marks rejected |
| AC-005 | Parent sees only linked children |
| AC-006 | Partial payment → balance update, one unique receipt, idempotent double submit |
| AC-007 | Teacher without a participating school registers, posts, browses jobs |
| AC-008 | My School PKCE flow opens the teacher dashboard only; launch token cannot be replayed |
| AC-009 | Revocation ends the session, blocks new launches |
| AC-010 | CV builder invents nothing, flags missing data, export blocked until reviewed |
| AC-011 | Application reaches recruiter, duplicates blocked, stage change notifies applicant |
| AC-012 | Cross-tenant record access denied and logged |
| AC-013 | Mobile Money callback: one payment/receipt, duplicate idempotent, forged signature rejected |
| AC-014 | AI outage → clear fallback template, workflow continues |
