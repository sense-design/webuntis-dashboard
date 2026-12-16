# WebUntis Dashboard

Standalone Symfony 7 app that renders one day of WebUntis timetable data for
several students. Runs on nginx + PHP-FPM only; no database, no build step
for the app itself (bare metal, per `docs/nginx.conf.example`, or the one-image
`Dockerfile` - same nginx + PHP-FPM, just both in one container).

## Rules

- All code, comments, documentation and commit messages in English.
  User-facing strings live in `translations/<locale>.yaml`, keyed and reached
  through `App\I18n\Translator` (the `t()` Twig function). `templates/` and
  `DashboardController` hold no literal UI text in either language.
- Keep the dependency list short. Anything solvable with the standard library
  or a Symfony component already pulled in should not add a package.
- `config/untis.yaml` holds credentials and is never committed.
- CSS is plain CSS in `public/assets/style.css`. No build pipeline, no
  framework, no utility classes.
- Every colour is one of the custom properties on `:root` (`--paper`,
  `--card`, `--ink`, `--muted`, `--rule`, `--alert`, `--shift`, `--accent`) —
  a literal hex colour anywhere outside the three theme blocks in
  `style.css` either can't be reached from a token or will not adapt to
  dark mode. `color: #fff` is the one intentional exception, always paired
  with `background: var(--accent)`, since that combination is designed to
  work in both themes. Theme defaults to following the system setting; the
  `theme` setting (`system`/`light`/`dark`, `/admin` or `theme` in
  `untis.yaml`) can pin it instead via `html[data-theme]`
  (`ConfigLoader::theme()`, set on `<html>` in all three templates — omitted
  entirely for `system`, so the `@media (prefers-color-scheme: dark)` block
  is what applies then). The dark tokens are declared twice in `style.css`
  on purpose: once gated by that media query for the system-follows case,
  once under `:root[data-theme="dark"]` for the pinned case — keep both in
  sync when a token's dark value changes.
- Optional features (homework, exams, absences, parent-teacher day,
  free-period markers, change notifications) are on
  by default and switched off individually via `features.<name>` in
  `untis.yaml`, or from `/admin`, read through `ConfigLoader::<name>Enabled()`.
  A disabled view route 404s (see
  `DashboardController::homework()`/`exams()`/`absences()`/`parentsDay()`) rather than
  rendering empty; a disabled display-only feature (free periods) just
  renders without it. A new optional feature should follow the same shape.
  The week view (`/week`) is deliberately not one of these: it is a display
  mode of the same timetable data `/` already shows (no separate WebUntis
  module, no permission-wall risk of its own), not a distinct optional
  feature, so it has no `features.week` toggle. It also does not get its own
  top-level nav tab - `/` and `/week` share the "Stundenplan" tab in `.views`
  (active for `view in ['timetable', 'week']`) and are switched between via
  their own `.subviews` pair ("Tag"/"Woche"), the same component homework's
  Offen/Erledigt split and `/admin`'s Settings/Fächer split already use -
  keeps the main nav from growing a tab per timetable display mode.
- Below `40rem` the main nav (`.views`) turns into a fixed bottom tab bar
  (icon above a short label, equal-width cells) instead of a burger menu.
  Every tab goes through the `views_link` macro at the end of
  `dashboard.html.twig`, so a new tab needs three things: an entry in that
  macro's `icons` map (inline SVG paths, stroked with `currentColor` - no
  literal colours), its `nav.<key>` label, and a `nav_short.<key>` label in
  both `en.yaml` and `de.yaml` (the one shown in the bar; keep it short
  enough for one-sixth of a phone's width - with every feature on plus
  `admin_token` set, the bar holds six tabs; the settings tab (`admin`)
  only appears when `admin_token` is set and is never the active one,
  since `/admin` renders its own template). The bar relies on
  `viewport-fit=cover` in the dashboard's viewport meta for its
  `env(safe-area-inset-*)` padding - without it the insets are always zero
  and the bar sits under the iPhone home indicator.
- `config/untis.yaml` is never written to by the app, only read. Anything a
  user should be able to change at runtime (`/admin`) is layered on top of it
  from `var/settings.yaml` instead, via `ConfigLoader::saveSettings()` /
  the private `settings()` overlay. Do not add a form field for anything
  that lives only in `untis.yaml` (accounts, students, server/school,
  timezone, either token) — those stay a manual edit on purpose. The one
  per-student exception is `hide_subjects`: not a credential, and exposed
  through its own page, `/admin/subjects` (same `admin_token` gate, reached
  from `/admin` via the same `.subviews` tab-pair component the
  homework/done split uses, kept apart from the general settings form
  because it needs a live WebUntis fetch to build its checklist rather than
  just reading `untis.yaml`), keyed by student *name* (`ConfigLoader::hiddenSubjects()` /
  `allHiddenSubjects()`) rather than by array index, so it survives
  untis.yaml being reordered or gaining a new student. Both `/admin` and
  `/admin/subjects` save through the same `ConfigLoader::saveSettings()`,
  which replaces the whole settings file — so each route's save must carry
  forward the *other* route's slice unchanged (`readSubmittedSettings()`
  reuses `allHiddenSubjects()` as-is; `subjects()` starts from
  `currentSettings()`), or one page's save would silently erase the other's
  values. A subjects save always resubmits every currently-known student, so
  a student whose live subject fetch fails on the way in must be left out of
  that resubmission (via the `hide_subjects_shown` marker in
  `admin_subjects.html.twig`) rather than saved as empty — otherwise a
  WebUntis hiccup during an unrelated field change would silently clear
  their hidden subjects. `AdminController::subjects()` also clears the whole
  cache pool after every save (`admin()` does not need to): unlike the other
  settings, `hide_subjects` is baked into `TimetableProvider::fetchDay()`'s
  cached result at fetch time rather than read fresh at render time, so
  without the clear a change would sit invisible for up to `cache_ttl`
  seconds on every day already cached.
- Marking homework done (`/homework/{id}/done` and `/homework/{id}/open`) is
  purely local, the same "layer state in `var/`, never touch WebUntis or
  `untis.yaml`" pattern as `/admin` settings — see `HomeworkTracker`. It is
  intentionally not token-gated like `/admin`: anyone who can load the
  dashboard (already restricted at the network level, per the README) can
  tick a box, since this is meant for everyday use by the whole family, not
  a maintenance action.
- Hand-entered exams (`/exams/new`, `/exams/{id}/edit`, `/exams/{id}/delete`
  - new and edit share `DashboardController::examForm()`) follow the same
  local-state pattern: `ManualExamStore`, `var/manual-exams.yaml`, keyed by
  student *name* like `hide_subjects`, not token-gated, never sent to
  WebUntis. `DashboardController::examsList()` (behind `/exams` and
  `/exams/past`) merges them into the WebUntis
  list at render time (never into the cached fetch, so no cache clear is
  needed after a change) and tags each `Exam` via `manual`. In the exams
  view a student's fetch error is moved to `exams_error` and rendered as a
  quiet note above the list instead of replacing the column - the school
  may deny `/api/exams` for good (403), and that must not hide the manual
  entries. The subject picklist is a live `fetchSubjects()` call like
  `/admin/subjects`, minus each student's `hide_subjects`, with a free-text
  fallback when it comes back empty; when editing, the entry's own subject
  is always added to the picklist so a save cannot silently change it.
  The source shows as an `A`/`M` badge after the subject (full text in its
  `title`), not as a word in the meta line. Past entries are kept for good
  (no pruning) - they are what the "Vergangen" tab (`/exams/past`) shows,
  alongside `TimetableProvider::fetchPastExams()` (school-year start, via
  `getCurrentSchoolyear()` like absences, up to yesterday; own cache key).
  Past dates are accepted in the form for the same reason. After a save or
  delete the user lands on whichever tab the entry's date belongs to
  (`examListRoute()`). `UntisClient::getExams()` calls `api/exams` before
  the subject-name timetable lookup and skips the latter when there are no
  exams - over a school-year window that lookup is big, and a school that
  403s the module would otherwise pay for it on every fetch.
  `exam_source` (`both`/`webuntis`/`manual`, `/admin` or `untis.yaml`,
  `ConfigLoader::webuntisExamsEnabled()`/`manualExamsEnabled()`) drops
  either source everywhere exams are read - list, past tab, timetable
  markers. `manual` means no `fetchExams()`/`fetchPastExams()` call at all,
  so no 403 and no error note; `webuntis` 404s the add/edit/delete routes,
  hides the "Eintragen" tab, and lets a fetch error replace the column like
  any other view (there are no manual entries to keep visible). The `A`/`M`
  badge only shows for `both`.
  The day and week views mark the lesson an exam is written in (a
  "Prüfung" badge, plus name/topic in the day view) from the same two
  sources (`DashboardController::examsByDay()`/`withExams()`), matched on
  subject name alone since manual entries carry no time; both headers also
  count them (`countExams()`: one per student, date and subject, so an exam
  in both sources counts once) - the day view under the "N lessons differ"
  line, the week view below its pager, only when there is at least one. A failed WebUntis
  exams lookup is dropped silently there - the manual entries still mark
  their lessons - and nothing is fetched while `features.exams` is off.
- "Refresh now" in the footer (`POST /refresh`,
  `DashboardController::refresh()`) clears the whole cache pool, not just
  the current view's key, so no other view keeps showing the stale state the
  user just asked to get rid of - same as `AdminController::subjects()`
  after a save. It is not token-gated either, same reasoning as marking
  homework done: it exists so a short-notice change (cancellation, room
  swap) shows up without waiting out `cache_ttl`, which is everyday use, not
  maintenance. It is a POST form rather than a link because it changes
  state; it returns to the page it was pressed on via a hidden `back` field
  (`app.request.requestUri`), and `refresh()` only accepts a local path
  there (leading `/`, no `//`, no backslash) so the form cannot become an
  open redirect. The button sits on its own footer line under "Fetched at
  ...", not behind a middot on the same line - on a phone that line wraps
  and leaves the dot dangling, pulling the centred text off-centre.
- Change notifications are self-hosted Web Push, on purpose: no
  notification service, account or library (`App\Push\WebPush` does VAPID
  and RFC 8291 aes128gcm with the openssl extension alone). The browser
  vendor's push relay (Apple/Google/Mozilla) is the one unavoidable hop and
  only ever sees ciphertext - do not swap this for ntfy/Pushover/Telegram or
  any other third-party service. The VAPID key is generated into
  `var/push-vapid.pem` on first use; replacing it orphans every existing
  subscription (`assets/push.js` detects a key mismatch and offers to
  subscribe again). `bin/check-changes` is a plain script booting the kernel
  rather than a console command, so there is no `symfony/console` (and its
  `symfony/string`) dependency - which is why `ChangeNotifier` is the one
  `public: true` service. `bin/warmup` (called by `bin/deploy`) is a
  plain script for the same reason, standing in for `cache:warmup`. It runs from cron as the PHP-FPM user on bare
  metal and from a loop in `docker/entrypoint.sh` in the container, and
  does nothing (no WebUntis request) while nobody is subscribed.
  `ChangeNotifier` diffs against its own last snapshot
  (`var/push-state.json`), not against WebUntis' "changed" flags, so each
  change is pushed exactly once; anything never seen before (first run, new
  student, day entering the window, changed `hide_subjects`) is baseline
  only, and a student whose whole window comes back empty at once keeps the
  old snapshot rather than pushing a wall of cancellations. It clears the
  cache pool after sending, for the same reason `refresh()` does.
  `/push/subscribe` is not token-gated (same reasoning as marking homework
  done) but only accepts a JSON body (CSRF: needs a CORS preflight the app
  never answers) and only endpoints at the known push services
  (`SubscriptionStore::ALLOWED_HOST_SUFFIXES`, SSRF) - keep both.
  `public/sw.js` must stay at the site root to control `/`, and is not
  routed through `asset()`/`?v=` on purpose (browsers re-check a service
  worker byte for byte themselves).
- `config/untis.yaml` and `var/` are never baked into the Docker image
  (`.dockerignore` + a belt-and-suspenders `rm` in the build stage for the
  former) - both are mounted at container start instead, same "credentials
  and runtime state stay outside the app" rule as bare metal, just via
  volumes rather than gitignored host paths. `docker/entrypoint.sh` checks
  for the mounted `config/untis.yaml` and exits with a clear message if it
  is missing, rather than letting every request 500. Don't add anything
  that writes inside the image itself at runtime - it won't be there after
  a restart unless it is under `var/`, the one path that is a volume.

## Gotchas

- `UntisClient` takes scalar constructor arguments and must stay excluded from
  autowiring in `config/services.yaml`. It is built by `TimetableProvider`.
- WebUntis element types: 1 class, 2 teacher, 3 subject, 4 room, 5 student.
- `elemType` comes back as an int at some schools and as a string at others;
  `normaliseElementType()` handles both. Do not simplify it away.
- The parent-account child list is `children` at some schools and `students`
  at others. Both are read.
- The OTP login returns the session in a `Set-Cookie` header, not in the JSON
  body. The password login returns it in the body.
- Times arrive as integers (`800` means 08:00), dates as `Ymd` integers.
- A substituted teacher/room does not reliably come with `code: "irregular"`
  on the period - some schools only set `orgname` on the substituted `te`/`ro`
  entry (the original teacher/room short name) and leave `code` unset
  entirely. `Lesson::isSubstituted()` treats a non-empty
  `$replacedTeachers`/`$replacedRooms` as a change in its own right rather
  than trusting `code` alone; `isChanged()` (used for the header's "N lessons
  differ from the plan") is `isCancelled() || isSubstituted()`. Confirmed
  live: this school never sends `code` for a substitution, only for
  `cancelled`. Room and teacher changes can also happen independently or
  together on the same period - the template renders one `lesson__flag` line
  per kind that actually changed, not one combined guess. `orgname` (the
  substituted-out teacher/room) is only ever a short code, never a longname
  of its own - `getTimetable()` calls `hasSubstitution()` on the day's own
  rows first, and only when that is true does it pay for a supplementary
  `getTeacherNames()`/`getRoomNames()` lookup (a window centred on the
  requested day, not "today", so a past/future day still resolves
  correctly) to turn it into the same friendly name the timetable otherwise
  shows, via `replacedNames()`'s `$nameMap` param. An ordinary day with no
  substitution costs no extra request. `getTimetable()` is `getTimetableRange($day, $day, ...)[$day's key] ?? []` -
  the week view (`/week`) is what `getTimetableRange()` was actually added
  for, grouping a Monday-Friday fetch by date in one pass (one substitution
  lookup for the whole week, not one per day). A row's raw `date` (a `Ymd`
  int, same shape as everywhere else) is only ever used to group rows before
  building `Lesson`s - `Lesson` itself still has no date field, since it is
  always handed back already grouped by the day it belongs to. The week
  pager's previous/next labels are the ISO-8601 calendar week number
  (`DateTimeInterface::format('W')`, via `formatCalendarWeek()`) rather than
  a date - a week is normally referred to by its own number ("KW 39"), not
  the date of the Monday it starts on. `day.is_today` (per weekday, set in
  `DashboardController::week()`) is still needed for the "current lesson"
  flag inside that day, but is deliberately not used for any visual marker
  on the day heading itself - colouring the date text there tried that and
  turned out to be low-contrast and hard to read, so today's column in the
  week view looks like any other.
- On a special-schedule day WebUntis sends the replacement blocks (subject
  `Unterricht`, say 08:45-10:30) *next to* every original period they
  replace, each of those flagged cancelled. `DashboardController::mergeReplacements()`
  (used by both `withFreePeriods()` and `withCurrentFlag()`, so day and week
  view alike) folds a cancelled lesson into the lesson that takes place and
  fully covers its time, rendered as a "statt ..." line; only a cancelled
  lesson with nothing (or only part of its time) in its place stays a card
  of its own, a compact crossed-out line. Cancelled lessons never close a
  free-period gap and are never the "current" lesson. `schoolHours()` gives
  the line under each name (day) / next to each day label (week): first and
  last lesson that takes place vs. first and last of any kind, highlighted
  when lessons were dropped at either end. The header's "N lessons differ"
  count is deliberately still per raw `Lesson`, merged or not.
- A holiday day comes back from `getTimetable` as simply no rows, the same
  as any other empty day. The holiday itself is a separate jsonrpc.do
  method, `getHolidays` (school-wide, whole list, no date params), which
  `TimetableProvider` only calls once some student actually has a
  lesson-free day (once per account per fetch), so an ordinary school day
  costs no extra request. A failing holiday lookup is logged and dropped,
  not turned into a student error. Single days off are often entered with
  only a date as their name (`"9.11."` / longName `"9.11.2026"`);
  `UntisClient::getHolidays()` blanks those to `''` and the template falls
  back to the generic `holiday` label ("Ferien") for them.
- The "current lesson" marker (`entry.current`, set in
  `DashboardController::withFreePeriods()`) is computed once at render time
  from `$now` (only non-null when `$isToday`, since "now" means nothing on
  another day) and never ticks forward client-side - nothing in the page
  script (`assets/push.js`, the notification toggle only) touches it, so it
  only ever moves when the page reloads, the same way
  `updated_at`/`from_cache` in the footer only move on a fetch. A gap
  entry only exists at all when it is at least `FREE_PERIOD_MINUTES` long, so
  ordinary passing time between two periods shows no marker either way - not
  a bug, there is no entry to mark it on.
- i18n is the hand-rolled `App\I18n\Translator`, not `symfony/translation`.
  Two YAML catalogues only (`en`, `de`); keep their keys in sync. Keys are dot
  paths into the tree. The language is app-wide from `locale` in `untis.yaml`
  (`en` if unset or unknown); there is no per-request switch.
- Static files are always reached through `{{ asset(...) }}`, never a literal
  `/assets/...` path, so `App\Asset\MtimeVersionStrategy` (wired in
  `config/packages/framework.yaml`) can append each file's own mtime as a
  `?v=` cache-buster. That is what lets `docs/nginx.conf.example` cache
  `/assets/` hard without a deploy leaving the browser stuck on a stale
  `style.css`.
- The `<link rel="manifest">` tag carries `crossorigin="use-credentials"`. Web
  app manifest fetches omit credentials by default even for same-origin
  requests (unlike a normal `<link>`/`<img>`), so behind the HTTP basic auth
  the README recommends, the browser would otherwise get a 401 for
  `/manifest.webmanifest` and never load the home-screen icons. Do not drop
  this attribute as dead weight.
- `/WebUntis/api/exams` filters by `klasseId`, not by student, so
  `getExams()` fetches with `klasseId=-1` and matches each exam's own
  `assignedStudents` list, mirroring how `getHomework()` matches `records`.
  Some schools return `403 Unerlaubter Zugriff` here for every account
  regardless of parameters — the exams module is a separate right the school
  has to grant, and a parent/student account may simply not have it. That
  surfaces as the normal per-student error, same as any other WebUntis
  failure; it does not mean the request is malformed.
- `server`/`school` can be set once at the top of `untis.yaml` (one school
  for everyone) or per `accounts` entry (children at different schools,
  each with their own login anyway) - `ConfigLoader::serverAndSchool()`
  resolves one account's pair, its own values falling back to the top-level
  ones, and is the only place that reads either key. Do not read
  `$config['server']`/`['school']` directly anywhere else, `connect()`
  included; that would silently ignore a per-account override.
- `TimetableProvider::fetchDay()`/`fetchHomework()`/`fetchExams()` each
  return `[data, CacheInfo]`, not just `data` - `CacheInfo` (fetchedAt,
  expiresAt, fromCache) is what the footer's "Fetched at" / "cached, N min
  left" comes from. `expiresAt` is derived from the cache item's own expiry
  metadata (`$metadata[ItemInterface::METADATA_EXPIRY]` from
  `CacheInterface::get()`'s by-ref `$metadata` param) rather than stored in
  the cached payload, so it stays correct even if `cache_ttl` changes
  between one write and the next read. `fromCache` is set from inside the
  compute callback (`$hit = false` there), which Symfony only calls on a
  miss - do not try to derive hit/miss from the metadata itself, it is
  populated the same way either way. `fetchedAt` is the one field that
  *is* stored in the payload (an `{data, fetchedAt}` envelope
  `cachedGet()` wraps around the real value and unwraps again before
  returning) rather than derived from expiry metadata - unlike `cache_ttl`,
  which is one config value read fresh on every call, a cached result can
  have been written with either of two different TTLs (see next point), so
  a later hit has no way to know which one produced the entry it is reading
  and can't back-calculate `fetchedAt` from `expiresAt` correctly; storing
  the real timestamp sidesteps that rather than guessing.
- A result with at least one student's `error` set is cached for
  `ERROR_CACHE_TTL` (30s) instead of the configured `cache_ttl`, decided
  inside `cachedGet()`'s compute callback via `hasError()` scanning the
  freshly computed list for a non-null `error` - long enough that a real
  WebUntis outage does not get hammered on every page load, short enough
  that a passing hiccup does not keep showing an error for the rest of
  `cache_ttl` once WebUntis has recovered. Applies uniformly to every
  `cachedGet()` caller (day/homework/exams/absences/week) since they all
  return the same `list<array{..., error: ?string}>` shape.
- `/WebUntis/api/classreg/absences/students` requires the student's own
  `studentId` as a query parameter, unlike `/api/homeworks/lessons` and
  `/api/exams` which fetch broadly and filter the response client-side - so
  `getAbsences()` calls `resolveElement()` up front rather than matching
  each row against `$elementId` afterwards. Its fetch window is bounded by
  `UntisClient::getCurrentSchoolyear()` (the jsonrpc.do method of that name),
  not a fixed rolling window - the school's own configured start/end dates,
  since not every school starts its year on 1 August, and `TimetableProvider`
  caches one lookup per account per fetch rather than per student, since it
  is a school-wide fact, not a per-student one. Tested live against our own
  school's account, this endpoint did not hit the `403 Unerlaubter Zugriff`
  wall that exams does; if another school's account does get denied here,
  it is the same kind of per-module WebUntis permission, not a bug.
  `Absence::$createdBy`/`$excusedBy` (who logged/excused it) start out as the
  row's `createdUser`/`excuse.username` - raw WebUntis login names (teacher
  initials, typically), not display names - and are resolved to a surname via
  `getTeacherNames()`, the same short-name-to-longname harvest from the
  timetable that `getSubjectNames()` does for subjects (`getTeachers()`
  itself is not used: our own account has no right to call it, going by
  `-8509: no right for getTeachers()` from live testing). A username that is
  not a teacher (a school admin login, say) has no timetable entry to
  resolve from and is left exactly as WebUntis returned it.
- The parent-teacher day ("Elternsprechtag"/"LET", `/parents-day`) has no
  documented API. `UntisClient::getParentsDays()` reads what the web UI's
  own parent-day page reads: JSON-RPC `jsonrpc_web/jsonParentsDayService`,
  `getParentsDayMetaData`/`getParentTimeSlots` with params
  `[parentsDayId, -1]`. That service, unlike `jsonrpc.do`, 403s ("Access
  denied" HTML) without the session's `X-CSRF-TOKEN`, which is scraped from
  `"csrfToken":"..."` in `index.do` (`csrfToken()`, once per session). The
  event ids themselves are only on the legacy start page `main.do`, as
  `loadContent('parentsday/parentview?selId=<id>')` links - no JSON source
  for them is known - so no such link just means no events, not an error.
  The same service also books and cancels appointments
  (`saveAppointment`, `cancelAppointment`, ...); never call anything but the
  read methods from here. The view is deliberately one merged timeline
  across all students (grouped by event, then day, sorted by time, each
  appointment tagged with its child's name and accent) rather than the
  per-student columns every other view uses - parents need the order to
  walk from one teacher to the next, not one list per child.
- `public/403.html` is wired up via `error_page 403 /403.html;` in both
  nginx configs, for the IP allowlist and dotfile-block `deny all` rules.
  It is served by nginx directly, before PHP-FPM is ever reached, so it
  cannot be a Twig template: no `t()`, no `locale`, no admin-saved `theme`
  override (only the system light/dark setting, via the same stylesheet).
  Styles for it live in `style.css` under "nginx error pages" like
  everything else, not inline in the HTML file. A server-wide `deny all;`
  (the IP allowlist in `docs/nginx.conf.example`) denies nginx's own internal
  fetch of `/403.html` too unless something overrides it - without the
  `location = /403.html { allow all; internal; }` block right next to
  `error_page`, nginx silently falls back to its plain-text default instead
  of the custom page, no error logged. The same `allow all;` is on the
  `/assets/` and icon `location` blocks for the same reason: `403.html`
  would otherwise render unstyled, since its own stylesheet and icon would
  be denied too. Do not remove any of these three `allow all;`s.
