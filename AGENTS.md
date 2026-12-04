# AGENTS.md — Instructions for AI coding agents on LearnLoop

Read this file before every task. It applies to every agent working in this repository (Claude, Antigravity, or any other).

## 1. What LearnLoop is

An adaptive-learning extension for Ashesi's Canvas (plus Klenam AI). It reads learners' scores, works out per-topic performance and confidence, and recommends what to practise. It also runs its own practice quizzes.

**Source of truth:**
1. `docs/spec/LearnLoop_Adaptive_Engine_Spec_v0.7.md` — baseline specification
2. `docs/spec/LearnLoop_Adaptive_Engine_v0.8_Amendment.md` — Canvas/Klenam changes; overrides v0.7 where they conflict

If code and spec disagree, the spec wins. If the spec is unclear, stop and ask the team; do not invent a rule.

## 2. Decisions you must never change

- **T1** Conflicts: a 30+ point difference between two source groups is flagged even if a group has < 5 maximum marks; confidence drops one level only when both groups in that pair have ≥ 5 maximum marks; at most one level overall.
- **T2** Topic size (question bank) is never the coverage denominator.
- **T3** "Never again" recommendations are not resurrected by ordinary new evidence; learners can restore them.
- **T4** ≥ 80% with < 10 marks of evidence is `strong_unconfirmed`, never `strong`.
- **C13** Displayed percentages are always rounded **down** to one decimal place. Status uses exact values.
- **D10** Missing difficulty defaults to `medium`.

Pending decisions (D1-R, D2–D4, D9, D13–D17) use the defaults written in the spec. Do not change them without the team.

## 3. Who owns what

| Area | Owner |
|---|---|
| Calculation core (`app/Services/Adaptive/Calculation`), evidence assembly, recommendation engine and reconciliation | Claude |
| `CanvasGateway` / `KlenamImporter` interfaces, fixture adapter and sample data | Claude |
| API response shapes (spec §13.4) | Claude defines, Antigravity implements |
| Project setup: routes, Sanctum, users/roles, migrations, database | Antigravity |
| React app and all screens | Antigravity |
| Real Canvas adapters (token / OAuth) | Antigravity |
| Running the app, migrations and tests on the team's machine | Antigravity |
| Reviews, spec and decision register | Claude |

Do not rewrite code in an area you do not own. If it needs to change, describe the change and let the owner make it. *(Team update: Claude is offline, so Antigravity now maintains both frontend and backend while preserving all confirmed rules T1–T4, C13, D10 and test coverage.)*

## 4. Git workflow

- `main` is only updated by the team, by merging reviewed branches.
- Each agent works on its own branch: `setup`, `engine-core`, `frontend`, `canvas`, etc.
- Shared files change only on the `setup` branch: `routes/api.php`, `bootstrap/app.php`, `composer.json`, `package.json`, `.env.example`, `phpunit.xml`.
- Never commit `.env`, tokens, passwords or `vendor/`.
- Small commits with clear messages.

## 5. Code conventions

- Laravel 12, PHP ^8.2. Backend lives in `backend/`.
- **No business logic in controllers or React components.** Controllers call services; React displays API data.
- Marks are stored as `DECIMAL(6,2)` and calculated as **integer hundredths** (`App\Services\Adaptive\Calculation\Marks`). Never compare floats against thresholds.
- States and types: `varchar` columns cast to PHP backed enums (`app/Enums/Adaptive`). No MySQL `ENUM`.
- Provisional numbers (thresholds, limits) live in `config/adaptive.php`, not hard-coded in services.
- The calculation core is framework-free (no facades, no Eloquent) so it can be unit-tested without a database.
- Learner endpoints never return answer keys or other learners' data.

## 6. Tests

- Every business rule gets a test. Spec §16 lists the expected cases.
- Unit tests for the calculation core: `tests/Unit/Adaptive`. Feature tests: `tests/Feature/Adaptive`.
- Run: `php artisan test` (from `backend/`).
- Never report a test as passing unless you ran it and saw the output.

## 7. Reporting back

At the end of each task, report:
1. Files created or changed, and why
2. Commands run, with their real output
3. Tests run and results
4. Anything blocked, and any decision the team needs to make

## 8. Current tasks

| Task | Owner | Branch | Status |
|---|---|---|---|
| Project setup: Sanctum, API routes, roles, MariaDB | Antigravity | `setup` | Merged |
| Calculation core: performance, status, display, coverage, difficulty, confidence, conflicts, recency | Claude | `engine-core` | Merged |
| Adaptive schema (courses, topics, questions, assessments, attempts, answers, mark versions, Canvas mappings, external results) + evidence assembly | Claude | `adaptive-schema` | Ready for review |
| React app scaffold | Antigravity | `frontend` | In progress |
| Practice quiz service: start attempt (freeze items), autosave, submit, auto-mark | Claude | `practice-quiz` | Ready for review |
| Practice quiz API controllers + routes (contract below) | Antigravity | after `practice-quiz` merges | Not started |
| Canvas gateway, fixture adapter, sync service, course access, topic performance response, demo seeder | Claude | `canvas-fixture` | Ready for review |
| Dashboard / topic / Canvas sync API controllers + routes (contract §10) | Antigravity | after `canvas-fixture` merges | Not started |
| Canvas token adapter (`CanvasGateway` implementation using a personal access token) | Antigravity | later | Not started |
| Recommendation engine, goals/help requests, revision quiz generator | Claude | `recommendations` | Ready for review |
| Recommendation, goal and revision API controllers + routes (contract §11) | Antigravity | after `recommendations` merges | Not started |
| Lecturer tools: question bank rules, regrade, Klenam import, Canvas mapping, class overview | Claude | `lecturer-tools` | Ready for review |
| Lecturer API controllers + screens (contract §12) | Antigravity | after `lecturer-tools` merges | Not started |

**Environment facts:** MariaDB 12.2.2 (database `learnloop`, user `learnloop`). PHP 8.2. Laravel 12.72. Tests run on in-memory SQLite (`phpunit.xml`); never point tests at the real database.

**Schema notes for the API/UI:**
- `questions.answer_data` and `attempt_items.marking_snapshot` are hidden on serialisation; learner endpoints must never expose them.
- One in-progress attempt per learner and assessment is enforced by the generated `attempts.active_key` column: catch the unique-constraint error and return 409.
- Use `App\Services\Adaptive\Evidence\EvidenceAssembler` + `App\Services\Adaptive\Calculation\TopicAssessor` to get a topic's results; do not query marks directly in controllers.

## 9. API contract: practice quizzes (for Antigravity)

Controllers stay thin: call `App\Services\Adaptive\Quiz\AttemptService` and return its output. Its exceptions
(`App\Services\Adaptive\Quiz\Exceptions\*`) render their own JSON and status codes, so do not catch them.
All routes use `auth:sanctum`. Never use route-model binding for attempts; load them with
`AttemptService::findForLearner($request->user(), $id)` (other learners get 404).

| Method and route | Service call | Success response |
|---|---|---|
| `POST /api/me/assessments/{assessmentId}/attempts` | `start($user, $assessment)` | 201, `LearnerAttemptView::make($attempt)` |
| `GET /api/me/attempts/{attemptId}` | `findForLearner($user, $id)` | 200, `LearnerAttemptView::make($attempt)` |
| `PUT /api/me/attempts/{attemptId}/answers/{questionId}` body `{"option_ids": ["a"]}` | `saveAnswer($user, $attempt, $questionId, $body)` | 200, `{"saved": true}` |
| `POST /api/me/attempts/{attemptId}/submit` body `{"confirm_unanswered": bool}` | `submit($user, $attempt, $confirm)` | 200, `$result->toLearnerArray()` |

Errors returned by the service: 404 not yours / hidden revision quiz; 409 attempt already in progress
(`attempt_id` included), already submitted, quiz closed; 422 invalid answer, unusable quiz, or
`{"unanswered": n, "requires_confirmation": true}` — show SubmitAttemptDialog and resend with
`confirm_unanswered: true`.

`LearnerAttemptView` and `toLearnerArray()` never contain answer keys. Do not add fields from
`questions.answer_data` or `attempt_items.marking_snapshot` to any learner response.

## 10. API contract: courses, topic performance and Canvas sync (for Antigravity)

Use `App\Services\Adaptive\CourseAccess` for every course check (Canvas roles, v0.8 D12): a learner must be
`isStudent`, a lecturer `isLecturer`; otherwise return 404. Do not use `users.role` alone for course access.

| Method and route | Service call | Success response |
|---|---|---|
| `GET /api/me/courses` | `CourseAccess::coursesFor($user)` | 200, `[{id, name, code}]` |
| `GET /api/me/courses/{courseId}/topics` | if `CanvasSyncService::needsSync()` then `syncLearnerCourse()` (ignore `CanvasNotConnected`), then `TopicPerformanceService::forLearnerCourse($user, $course)` | 200, `{"data": [...]}` — each item is the §13.4 shape |
| `POST /api/me/courses/{courseId}/sync` | `CanvasSyncService::syncLearnerCourse($user, $course)` | 200, `{created, unchanged, skipped, flagged}` |
| `GET /api/me/courses/{courseId}/practice` | assessments of the course with `assessment_type = practice` and `status = open` | 200, `[{id, title, topic}]` |

`TopicPerformanceService` output already contains labels, explanations, confidence reason texts and conflict
pairs with source labels. Display it as is; do not recompute percentages or statuses in React. Show
`performance_display` exactly (it is already rounded down, C13). Never present coverage as a fraction of topic size.

**Demo data:** `php artisan migrate:fresh --seed` loads two courses linked to the Canvas fixtures
(`database/fixtures/canvas`), 28 questions, practice sets and three learners (password `password123`):
alex.morgan (strong), jamie.lee (needs help, conflict, pending grade), sam.patel (little evidence).

## 11. API contract: recommendations, goals and revision quizzes (for Antigravity)

Services: `App\Services\Adaptive\Recommendations\{RecommendationQuery, RecommendationActions}`,
`App\Services\Adaptive\GoalService`, `App\Services\Adaptive\Quiz\RevisionQuizService`.
Resolve them from the container (`app(...)` or constructor injection). Their exceptions render their own JSON.
Check course/topic access with `CourseAccess::isStudent()` before calling them (404 otherwise).

| Method and route | Service call | Success response |
|---|---|---|
| `GET /api/me/recommendations?state=active\|accepted\|postponed\|dismissed\|history` | `RecommendationQuery::section($user, $state)` | 200, `{"data": [...]}` |
| `GET /api/me/recommendations/shortlist` | `RecommendationQuery::shortlist($user)` | 200, `{"data": [...]}` (top 5 active) |
| `POST /api/me/recommendations/{id}/accept` | `RecommendationActions::accept($user, $id)` | 200, `RecommendationPresenter::toArray($rec)` |
| `POST /api/me/recommendations/{id}/postpone` body `{"reminder_at": "ISO 8601 with offset"}` | `postpone($user, $id, $reminderAt)` | 200, presenter output |
| `POST /api/me/recommendations/{id}/dismiss` | `dismiss($user, $id)` | 200, presenter output |
| `POST /api/me/recommendations/{id}/restore` | `restore($user, $id)` → `{recommendation, restored, message}` | 200, `{"data": presenter(recommendation), "restored": bool, "message": string}` |
| `GET /api/me/goals` | `GoalService::forLearner($user)` | 200, `[{id, topic: {id, name}, goal_type}]` |
| `POST /api/me/topics/{topicId}/goals` / `DELETE` same | `GoalService::add/remove($user, $topic, GoalType::Mastery)` | 201 / 204 |
| `POST /api/me/topics/{topicId}/help-requests` / `DELETE` same | `GoalService::add/remove($user, $topic, GoalType::Help)` | 201 / 204 |
| `POST /api/me/topics/{topicId}/revision-quiz` | `RevisionQuizService::createAndStart($user, $topic)` | 201, `LearnerAttemptView::make($attempt)` |
| `GET /api/me/courses/{courseId}/diagnostic-prompt` | `RecommendationEngine::showDiagnosticPrompt($user, $course)` | 200, `{"show": bool}` |

Each recommendation item has: `id`, `topic {id, name}`, `state`, `priority` (high|medium|low|optional),
`primary_reason`, `reason_codes`, `reasons` (sentences to display), `suggested_action {key, text}`
(key: revise_topic | revision_quiz | request_help | diagnostic), `performance {status, label,
performance_display, earned_marks, max_marks}`, `reminder_at`, `created_at`.

Recommendations page: sections Active, Accepted, Postponed, Dismissed and History. Every active card offers
**Accept**, **Remind me later** (date-time picker; future, max 60 days) and **Never again**. Dismissed cards
offer **Restore**; when `restored` is false show `message`. Never change state any other way: the services
write the history and enforce one open recommendation per topic.

## 12. API contract: lecturer tools (for Antigravity)

All lecturer services check `CourseAccess::isLecturer()` themselves and throw `LecturerException` (404 for
other courses, 422 with `errors: [...]` for invalid input). Let the exceptions render.
Services: `App\Services\Adaptive\Lecturer\{QuestionBankService, KlenamImportService, CanvasMappingService, ClassOverviewService}`.

| Method and route | Service call | Success response |
|---|---|---|
| `GET /api/courses/{courseId}/topics` | for each topic: `QuestionBankService::topicSummary($user, $topic)` | 200, topics with `topic_size`, `active_questions`, `warnings` |
| `GET /api/topics/{topicId}/questions` | topic questions **with** `answer_data` visible (`$q->makeVisible('answer_data')`) — lecturer routes only | 200 |
| `POST /api/topics/{topicId}/questions` | `QuestionBankService::create($user, $topic, $body)` | 201 |
| `PATCH /api/questions/{questionId}` | `update($user, $question, $body)` | 200 |
| `POST /api/questions/{questionId}/archive` | `archive($user, $question)` | 200 |
| `POST /api/questions/{questionId}/regrade` body `{"answer_data": {...}}` | `regrade($user, $question, $answerData)` | 200, `{regraded, unchanged}` |
| `POST /api/topics/{topicId}/questions/import` multipart `file` (+ `format` json\|csv) | `KlenamImportService::import($user, $topic, $contents, $format)` | 200, `{imported: [ids], rejected: [{row, reason}]}` |
| `GET /api/courses/{courseId}/canvas-items` | `CanvasMappingService::items($user, $course)` | 200 |
| `PUT /api/courses/{courseId}/canvas-mappings` body `{"mappings": [...]}` | `save($user, $course, $body['mappings'])` | 200, updated items |
| `GET /api/courses/{courseId}/overview` | `ClassOverviewService::forCourse($user, $course)` | 200, `{topics: [{topic_name, counts}], learners: [...]}` |
| `GET /api/courses/{courseId}/learners/{learnerId}` | `learnerDetail($user, $course, $learnerId)` | 200, `{learner, topics}` (§13.4 shape) |

Question body: `{question_type, question_text, difficulty, max_marks, answer_data: {options: [{id, text}],
correct_option_ids: [...]}, explanation}`. Once a question has been used, the edit form must disable
`max_marks`, `question_type` and the options; offer **Regrade** for answer-key corrections.
Mapping entry: `{canvas_assignment_id, canvas_criterion_id ('' = whole item), topic_id (null = unmap), difficulty, source_group}`.
`source_group` is `canvas` or `klenam`: Klenam AI quizzes publish their scores to Canvas, so the lecturer marks those
items as **Klenam** (a "Source: Canvas / Klenam AI" select per Canvas item; all criteria of one item share it).
Leaving it out keeps the current value. Klenam evidence then appears as "Klenam AI" in conflicts. Canvas lists
external-tool items with `submission_types: ["external_tool"]`; the UI may suggest Klenam for those but must not
set it automatically.
Never show learners `topic_size`; it is lecturer information only (T2).

## 13. API contract: Canvas connection and topics (for Antigravity)

**Real Canvas.** With `CANVAS_ADAPTER=token` and `CANVAS_BASE_URL=https://<school>.instructure.com`,
LearnLoop reads Canvas with each user's own access token (`TokenCanvasGateway`). The fixture adapter stays the
default for development, tests and the demo. An admin adds a real course with
`php artisan learnloop:link-course <canvas_course_id> --name="…" --code=…` (the ID is the number in
`/courses/12345`).

| Method and route | Success response |
|---|---|
| `GET /api/me/canvas` | 200, `{connected, adapter, canvas_user_id?, connected_at?}` |
| `POST /api/me/canvas` body `{"access_token": "…"}` | 200, same shape. 422 with `message` if Canvas rejects the token or the Canvas account is linked to another user (after that user disconnects, it can be linked again); 409 when the server is in fixture mode. Rate limited (10/min). |
| `DELETE /api/me/canvas` | 204. Forgets the token; synced evidence stays. |
| `POST /api/courses/{courseId}/topics` body `{name, description?, learning_outcomes?: [text]}` | 201, topic in the `GET /api/courses/{id}/topics` item shape |
| `PATCH /api/topics/{topicId}` any of `{name, description, learning_outcomes, status: active\|archived}` | 200, same shape |
| `DELETE /api/topics/{topicId}` | 204 when no student has results for the topic (its unused questions and Canvas mappings go too). 409 with `message` otherwise: offer **Archive** instead. |

Screens: a **Canvas connection** page (any user) with a password-type input for the token, short instructions
(Canvas → Account → Settings → **+ New Access Token**), connection status and a Disconnect button. Never store
the token in the browser and never display it after submitting. Show the `adapter` value only as a small note
("Demo data mode") when it is `fixture`. In Lecturer Tools: **Add topic**, **Rename/edit**, **Archive/Restore** and **Delete** (confirm first; on 409 show the message and offer Archive).

Canvas failures: 502 `CanvasUnavailable` (Canvas down) and 409 `CanvasNotConnected` (token expired → link to the
Canvas connection page). Both have a `message` to display.

## 14. API contract: adding courses, Sign in with Canvas, sync details (for Antigravity)

### Lecturers add their Canvas courses (replaces LEARNLOOP_CANVAS_COURSES for everyday use)

| Method and route | Success response |
|---|---|
| `GET /api/canvas/courses` | 200, `{"data": [{canvas_course_id, name, course_code, learnloop_course_id}]}`: Canvas courses the user teaches; `learnloop_course_id` is null when not added yet. 409 if Canvas is not connected. |
| `POST /api/canvas/courses` body `{"canvas_course_id": "12345"}` (admins may add `name`, `code`) | 201, `{id, name, code, canvas_course_id}`. 409 already added; 422 with `message` (not a teacher of it, bad ID). |

Screen: in Lecturer Tools, an **Add a Canvas course** panel listing these courses with an **Add** button (or
"Already added → Open"). After adding, open the new course's Lecturer Tools. Students see it automatically.

### Sign in with Canvas (OAuth2; off until a Canvas developer key is configured)

| Method and route | Response |
|---|---|
| `GET /api/auth/canvas` (public) | `{"enabled": bool}`: show **Sign in with Canvas** on Login/Register only when true |
| `POST /api/auth/canvas` (public) | `{"authorize_url"}`: set `window.location.href` to it |
| `POST /api/me/canvas/oauth` (signed in) | `{"authorize_url"}`: **Connect with Canvas** on the Canvas page; `GET /api/me/canvas` now includes `oauth_available` |

Canvas sends the browser back to the server, which redirects to one of:
- `/auth/canvas#token=<api token>`: new SPA route. Read the token from `window.location.hash`, store it like a
  normal login token, clear the hash (`history.replaceState`), load `/api/auth/me`, go to `/dashboard`.
- `/canvas?canvas_connected=1`: show "Canvas connected".
- `/login?canvas_error=<code>` or `/canvas?canvas_error=<code>`, codes: `denied` (cancelled), `expired` (took
  too long, try again), `failed` (Canvas refused), `already_linked` (Canvas account belongs to another LearnLoop
  account), `email_in_use` ("An account with your email exists: log in with your password, then use Connect
  with Canvas").

When `oauth_available` is true, show **Connect with Canvas** as the main option and keep the token box as
"Use an access token instead (testing)".

### Sync and topic details

- `POST /api/me/courses/{id}/sync` adds `skipped_unmapped` and `skipped_no_score`. Show e.g. "90 not linked to
  a topic yet · 4 not graded or released yet" instead of "94 skipped".
- Each topic in `GET /api/me/courses/{id}/topics` has `revision_quiz_available`. When false, disable **Take
  revision quiz** with "No practice questions for this topic yet".
- Canvas Mappings: disable **Whole item** for items whose `points_possible` is null or 0 ("No points in Canvas,
  so it can't be scored"); when the course has no active topics, show "Add a topic in Topics & Question Bank
  first" with a link instead of empty dropdowns; show the save result next to **Save all mappings**.

## 15. API contract: study resources, outside sources, help requests, progress, privacy (for Antigravity)

### Study resources per topic
Every topic in `GET /api/me/courses/{id}/topics` now has `resources: [{id, kind, title, url, note}]` (kind: video |
reading | practice | other) and `find_videos_url` (a YouTube search for the topic). Each recommendation has the same
two fields (up to 3 resources). Show a **"Learn more"** section on topic cards and recommendation cards: an icon per
kind, the title as a link, the note underneath, and always a "Find videos on YouTube" link. Links open in a new
tab with `target="_blank" rel="noopener noreferrer"`.

Lecturer (Topics & Question Bank → selected topic → **Resources**):

| Method and route | Response |
|---|---|
| `GET /api/topics/{topicId}/resources` | `{"data": [{id, kind, title, url, note, status, source, position, created_at}]}`; `status` published \| suggested |
| `POST /api/topics/{topicId}/resources` body `{kind, title, url, note?}` | 201, the resource. 422 `errors` for a bad link (only full http/https web addresses) |
| `PATCH /api/resources/{id}` any of `{kind, title, url, note, position}`, or `{status: "published"}` to approve a suggestion | 200 |
| `DELETE /api/resources/{id}` | 204 (also how a suggestion is rejected) |

### Optional outside sources (show these buttons only when switched on)
`GET /api/learning-sources` → `{video_suggestions: bool, question_search: bool}`.

- **Suggest videos** (`POST /api/topics/{topicId}/resources/suggest-videos`): returns the topic's resources with new
  YouTube ones as `status: "suggested"`. Show suggestions in a "Suggested videos — review" list with **Approve**
  (PATCH status published) and **Remove** (DELETE). Students never see suggested ones. 409 with `message` if already
  searched for this topic in the last 24 hours; 502 with `message` if YouTube refused.
- **Find questions online** (Question Bank → "Find questions (QuizAPI)"): `GET /api/topics/{topicId}/question-search?tags=php,mysql&difficulty=easy|medium|hard&limit=10`
  → `{"data": [{external_id, question, type, options: [text], correct: [index], difficulty, explanation, tags, category, already_in_bank}]}`.
  Show each with its options and the correct one marked, a checkbox (disabled when `already_in_bank`), then
  `POST /api/topics/{topicId}/question-search/import` body `{"questions": [selected items exactly as received]}` →
  `{imported: [ids], rejected: [{row, reason}]}`. Show "Questions from QuizAPI.io" as attribution.

### Help requests (lecturer)
`GET /api/courses/{courseId}/help-requests` → `{"data": [{id, learner: {id, name, email}, topic: {id, name},
requested_at, acknowledged_at, status, label, performance_display}]}`, oldest first. Add a **Help requests** tab in
Lecturer Tools (with a count badge) listing them with the student's current result and a **Mark as seen** button
(`POST /api/help-requests/{id}/acknowledge`). Students: `GET /api/me/goals` items now have `requested_at` and
`acknowledged_at`; on the topic card show "Your lecturer has seen your request" when `acknowledged_at` is set.

### Progress over time (learner)
`GET /api/me/topics/{topicId}/history` → `{topic, points: [{date, sources, earned_marks, max_marks, day_display,
cumulative_display, status, label}]}`. On the topic card add **"See progress"** opening a small line chart of
`cumulative_display` by `date` (y axis 0–100 %), with dashed lines at 50 % and 80 % (the Getting there and Strong
thresholds), and a table below listing each day's sources and `day_display` (charts must also have a text version).
With fewer than two points, show "Not enough history yet" instead of a chart.

### My data (learner, under the user menu or a "Privacy" page)
- **Download my data**: `GET /api/me/data-export` (send the Bearer token with fetch, then save the JSON as a file).
- **Delete my account**: a confirmation screen explaining what is deleted (LearnLoop account, quiz attempts, synced
  Canvas/Klenam results, goals, recommendations; Canvas itself is not touched). `DELETE /api/me/account` body
  `{confirm: "DELETE MY ACCOUNT", password}` (no password needed after Sign in with Canvas; the API says so with
  422 `errors.password` otherwise). On 204, clear the token and go to `/login`.

### Accessibility (keep these when building new screens)
The site passes an automated WCAG 2.1 AA check (axe-core). Keep it that way: every form control needs a visible
label or `aria-label`; don't put buttons inside clickable cards (make the title a button instead); white text only on
`-700` or darker coloured backgrounds; headings go h1 → h2 → h3 without skipping; pages use the `<main>` landmark;
links that open a new tab say so for screen readers (e.g. visually hidden "(opens in a new tab)").
