<?php

declare(strict_types=1);

namespace App\Controller;

use App\I18n\Translator;
use App\Untis\Absence;
use App\Untis\CacheInfo;
use App\Untis\ConfigLoader;
use App\Untis\Exam;
use App\Untis\Homework;
use App\Untis\HomeworkTracker;
use App\Untis\Lesson;
use App\Untis\ManualExamStore;
use App\Untis\ParentsDay;
use App\Untis\ParentsDayAppointment;
use App\Untis\TimetableProvider;
use App\Untis\UntisException;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Asset\Packages;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class DashboardController extends AbstractController
{
    /** Accent colours handed to the students in config order. */
    private const ACCENTS = ['#0F6E5C', '#6B3FA0', '#1D4F91', '#8A5000'];

    /**
     * Ordinary passing time between two periods runs 5-15 minutes at most;
     * only a gap at least this long is an actual free period rather than the
     * normal walk to the next room.
     */
    private const FREE_PERIOD_MINUTES = 30;

    public function __construct(
        private readonly TimetableProvider $provider,
        private readonly ConfigLoader $config,
        private readonly Translator $translator,
        private readonly HomeworkTracker $homeworkTracker,
        private readonly ManualExamStore $manualExams,
        private readonly Packages $assets,
        private readonly CacheItemPoolInterface $cache,
    ) {
    }

    #[Route('/', name: 'dashboard', methods: ['GET'])]
    public function dashboard(Request $request): Response
    {
        $timezone = $this->config->timezone();
        $day = new \DateTimeImmutable('today', $timezone);

        $requested = (string) $request->query->get('day', '');
        if ('tomorrow' === $requested) {
            $day = $day->modify('+1 day');
        } elseif ('' !== $requested) {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $requested, $timezone);
            if (false !== $parsed) {
                $day = $parsed;
            }
        }

        $isToday = $day->format('Y-m-d') === (new \DateTimeImmutable('today', $timezone))->format('Y-m-d');
        $now = $isToday ? (new \DateTimeImmutable('now', $timezone))->format('H:i') : null;

        [$students, $cacheInfo] = $this->provider->fetchDay($day);
        $exams = $this->examsByDay($day, $day);
        $dayKey = $day->format('Y-m-d');
        foreach ($students as $index => $student) {
            $students[$index]['accent'] = self::ACCENTS[$index % \count(self::ACCENTS)];
            $students[$index]['entries'] = $this->withExams(
                $this->withFreePeriods($student['lessons'], $this->config->freePeriodsEnabled(), $now),
                $exams[$student['name']][$dayKey] ?? [],
            );
            $students[$index]['hours'] = $this->schoolHours($student['lessons']);
        }

        $changes = 0;
        foreach ($students as $student) {
            foreach ($student['lessons'] as $lesson) {
                /** @var Lesson $lesson */
                if ($lesson->isChanged()) {
                    ++$changes;
                }
            }
        }

        $previous = $this->adjacentSchoolDay($day, -1);
        $next = $this->adjacentSchoolDay($day, 1);

        return $this->render('dashboard.html.twig', [
            'view' => 'timetable',
            'students' => $students,
            'day_label' => $this->formatDay($day),
            'is_today' => $isToday,
            'previous_day' => ['day' => $previous->format('Y-m-d'), 'label' => $this->formatDayShort($previous)],
            'next_day' => ['day' => $next->format('Y-m-d'), 'label' => $this->formatDayShort($next)],
            'changes' => $changes,
            'exam_count' => $this->countExams($exams),
            'refresh_seconds' => $this->config->refreshSeconds(),
            'theme' => $this->config->theme(),
            ...$this->cacheStatus($cacheInfo, $timezone),
            'homework_enabled' => $this->config->homeworkEnabled(),
            'exams_enabled' => $this->config->examsEnabled(),
            'absences_enabled' => $this->config->absencesEnabled(),
            'parents_day_enabled' => $this->config->parentsDayEnabled(),
            'admin_token' => $this->adminToken(),
        ]);
    }

    /**
     * The week view: Monday-Friday of every configured student's timetable
     * at once, one compact line per lesson - no free-period gaps and no
     * full substitution text, the day view is where those details live -
     * so the whole school week is scannable without paging day by day.
     * Not gated by a `features.*` toggle like homework/exams/absences: it
     * is a display mode of the same timetable data, not a separate
     * WebUntis module that could be denied to an account.
     */
    #[Route('/week', name: 'week', methods: ['GET'])]
    public function week(Request $request): Response
    {
        $timezone = $this->config->timezone();
        $today = new \DateTimeImmutable('today', $timezone);

        $anchor = $today;
        $requested = (string) $request->query->get('day', '');
        if ('' !== $requested) {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $requested, $timezone);
            if (false !== $parsed) {
                $anchor = $parsed;
            }
        }

        $monday = $anchor->modify('-'.((int) $anchor->format('N') - 1).' days');
        $todayMonday = $today->modify('-'.((int) $today->format('N') - 1).' days');
        $now = (new \DateTimeImmutable('now', $timezone))->format('H:i');
        $todayKey = $today->format('Y-m-d');

        $days = [];
        for ($i = 0; $i < 5; ++$i) {
            $date = $monday->modify(\sprintf('+%d days', $i));
            $days[] = [
                'date' => $date->format('Y-m-d'),
                'label' => $this->formatDayCompact($date),
                'is_today' => $date->format('Y-m-d') === $todayKey,
            ];
        }

        [$students, $cacheInfo] = $this->provider->fetchWeek($monday);
        $exams = $this->examsByDay($monday, $monday->modify('+4 days'));
        foreach ($students as $index => $student) {
            $students[$index]['accent'] = self::ACCENTS[$index % \count(self::ACCENTS)];

            $byDate = [];
            $hours = [];
            foreach ($days as $day) {
                $lessons = $student['days'][$day['date']] ?? [];
                $byDate[$day['date']] = $this->withExams(
                    $this->withCurrentFlag($lessons, $day['is_today'] ? $now : null),
                    $exams[$student['name']][$day['date']] ?? [],
                );
                $hours[$day['date']] = $this->schoolHours($lessons);
            }
            $students[$index]['by_date'] = $byDate;
            $students[$index]['hours_by_date'] = $hours;
        }

        $previousMonday = $monday->modify('-7 days');
        $nextMonday = $monday->modify('+7 days');

        return $this->render('dashboard.html.twig', [
            'view' => 'week',
            'students' => $students,
            'days' => $days,
            'is_today' => true,
            'is_current_week' => $monday->format('Y-m-d') === $todayMonday->format('Y-m-d'),
            'exam_count' => $this->countExams($exams),
            'week_number' => (int) $monday->format('W'),
            'previous_week' => $previousMonday->format('Y-m-d'),
            'next_week' => $nextMonday->format('Y-m-d'),
            'previous_week_label' => $this->formatCalendarWeek($previousMonday),
            'next_week_label' => $this->formatCalendarWeek($nextMonday),
            'refresh_seconds' => $this->config->refreshSeconds(),
            'theme' => $this->config->theme(),
            ...$this->cacheStatus($cacheInfo, $timezone),
            'homework_enabled' => $this->config->homeworkEnabled(),
            'exams_enabled' => $this->config->examsEnabled(),
            'absences_enabled' => $this->config->absencesEnabled(),
            'parents_day_enabled' => $this->config->parentsDayEnabled(),
            'admin_token' => $this->adminToken(),
        ]);
    }

    /**
     * The homework view: every student's still-open homework, sorted by due
     * date. It has no day pager because homework is not day-scoped. Done
     * items live on their own page (homeworkDone()) rather than piling up
     * here as the list grows.
     *
     * Guarded by the `features.homework` config key; disabled, the route
     * behaves as if it did not exist, same as `/setup` without its token.
     */
    #[Route('/homework', name: 'homework', methods: ['GET'])]
    public function homework(): Response
    {
        if (!$this->config->homeworkEnabled()) {
            throw $this->createNotFoundException();
        }

        $timezone = $this->config->timezone();
        $today = new \DateTimeImmutable('today', $timezone);
        $toArray = fn (Homework $homework): array => $this->homeworkToArray($homework, $today);

        [$students, $cacheInfo] = $this->fetchAndPruneHomework();
        $openCount = 0;
        $doneCount = 0;
        foreach ($students as $index => $student) {
            [$open, $done] = $this->homeworkTracker->split($student['homework']);
            $openCount += \count($open);
            $doneCount += \count($done);
            $students[$index]['homework_open'] = array_map($toArray, $open);
            unset($students[$index]['homework']);
        }

        return $this->render('dashboard.html.twig', [
            'view' => 'homework',
            'students' => $students,
            'homework_open_count' => $openCount,
            'homework_done_count' => $doneCount,
            'is_today' => true,
            'refresh_seconds' => $this->config->refreshSeconds(),
            'theme' => $this->config->theme(),
            ...$this->cacheStatus($cacheInfo, $timezone),
            'homework_enabled' => true,
            'exams_enabled' => $this->config->examsEnabled(),
            'absences_enabled' => $this->config->absencesEnabled(),
            'parents_day_enabled' => $this->config->parentsDayEnabled(),
            'admin_token' => $this->adminToken(),
        ]);
    }

    /**
     * The done-homework view: every student's ticked-off homework, split out
     * to its own page so the everyday /homework list does not keep growing
     * with things that no longer need attention.
     *
     * Guarded the same way /homework is.
     */
    #[Route('/homework/done', name: 'homework_done_list', methods: ['GET'])]
    public function homeworkDone(): Response
    {
        if (!$this->config->homeworkEnabled()) {
            throw $this->createNotFoundException();
        }

        $timezone = $this->config->timezone();
        $today = new \DateTimeImmutable('today', $timezone);
        $toArray = fn (Homework $homework): array => $this->homeworkToArray($homework, $today);

        [$students, $cacheInfo] = $this->fetchAndPruneHomework();
        $openCount = 0;
        $doneCount = 0;
        foreach ($students as $index => $student) {
            [$open, $done] = $this->homeworkTracker->split($student['homework']);
            $openCount += \count($open);
            $doneCount += \count($done);
            $students[$index]['homework_done'] = array_map($toArray, $done);
            unset($students[$index]['homework']);
        }

        return $this->render('dashboard.html.twig', [
            'view' => 'homework_done',
            'students' => $students,
            'homework_open_count' => $openCount,
            'homework_done_count' => $doneCount,
            'is_today' => true,
            'refresh_seconds' => $this->config->refreshSeconds(),
            'theme' => $this->config->theme(),
            ...$this->cacheStatus($cacheInfo, $timezone),
            'homework_enabled' => true,
            'exams_enabled' => $this->config->examsEnabled(),
            'absences_enabled' => $this->config->absencesEnabled(),
            'parents_day_enabled' => $this->config->parentsDayEnabled(),
            'admin_token' => $this->adminToken(),
        ]);
    }

    /**
     * Ticks one homework item off, purely on the dashboard - see
     * HomeworkTracker. WebUntis itself is never told, so the official app
     * still shows it as outstanding.
     */
    #[Route('/homework/{id}/done', name: 'homework_done', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function markHomeworkDone(int $id): Response
    {
        if (!$this->config->homeworkEnabled()) {
            throw $this->createNotFoundException();
        }

        $this->homeworkTracker->markDone($id);

        return $this->redirectToRoute('homework');
    }

    /**
     * "Refresh now" in the footer: drops every cached WebUntis result so the
     * page it was pressed on is fetched fresh, instead of waiting out
     * cache_ttl for a short-notice change (a cancellation, a room swap) to
     * show up. Clears the whole pool rather than just the current view's key
     * - simpler, and the other views would otherwise still show the old
     * state the user just asked to get rid of. Not token-gated, same
     * reasoning as ticking homework off: everyday use for anyone who can
     * load the dashboard.
     *
     * `back` is the page to return to; only a local path is accepted, so the
     * form cannot be abused as an open redirect.
     */
    #[Route('/refresh', name: 'refresh', methods: ['POST'])]
    public function refresh(Request $request): Response
    {
        $this->cache->clear();

        $back = (string) $request->request->get('back', '');
        if (!str_starts_with($back, '/') || str_starts_with($back, '//') || str_contains($back, '\\')) {
            $back = $this->generateUrl('dashboard');
        }

        return $this->redirect($back);
    }

    /** Undoes markHomeworkDone(): the item goes back to "still open". */
    #[Route('/homework/{id}/open', name: 'homework_open', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function markHomeworkOpen(int $id): Response
    {
        if (!$this->config->homeworkEnabled()) {
            throw $this->createNotFoundException();
        }

        $this->homeworkTracker->markOpen($id);

        return $this->redirectToRoute('homework_done_list');
    }

    /**
     * The exams view: every student's upcoming exams, sorted by date - the
     * ones WebUntis has (entered by a teacher) merged with the ones entered
     * by hand (ManualExamStore), each tagged with where it came from. It has
     * no day pager because, like homework, it is not day-scoped.
     *
     * A failed WebUntis fetch (some schools deny /api/exams with a 403 for
     * every parent/student account) does not hide a student's manual
     * entries: it moves to `exams_error` and shows as a note above them
     * instead of replacing the whole column like everywhere else.
     *
     * Guarded by the `features.exams` config key; disabled, the route
     * behaves as if it did not exist, same as `/setup` without its token.
     */
    #[Route('/exams', name: 'exams', methods: ['GET'])]
    public function exams(): Response
    {
        return $this->examsList(false);
    }

    /**
     * The same list for exams already written: this school year's from
     * WebUntis, every hand-entered one dated before today, most recent first.
     */
    #[Route('/exams/past', name: 'exams_past', methods: ['GET'])]
    public function examsPast(): Response
    {
        return $this->examsList(true);
    }

    /** Shared by exams() and examsPast(). */
    private function examsList(bool $past): Response
    {
        if (!$this->config->examsEnabled()) {
            throw $this->createNotFoundException();
        }

        $timezone = $this->config->timezone();
        $today = new \DateTimeImmutable('today', $timezone);

        if ($this->config->webuntisExamsEnabled()) {
            [$students, $cacheInfo] = $past ? $this->provider->fetchPastExams() : $this->provider->fetchExams();
        } else {
            // `exam_source: manual` - WebUntis is not asked at all, so there
            // is no fetch error to show either; the footer's "fetched at"
            // is simply now, since the store is read fresh on every request.
            $students = array_map(
                static fn (array $student): array => ['name' => (string) $student['name'], 'exams' => [], 'error' => null],
                $this->config->students(),
            );
            $now = new \DateTimeImmutable('now', $timezone);
            $cacheInfo = new CacheInfo($now, $now, false);
        }
        foreach ($students as $index => $student) {
            $manual = !$this->config->manualExamsEnabled() ? [] : array_values(array_filter(
                $this->manualExams->forStudent($student['name'], $timezone),
                static fn (Exam $exam): bool => $past ? $exam->date < $today : $exam->date >= $today,
            ));
            $exams = [...$student['exams'], ...$manual];
            usort(
                $exams,
                static fn (Exam $a, Exam $b) => [$a->date, $a->start, $a->subject] <=> [$b->date, $b->start, $b->subject],
            );
            if ($past) {
                $exams = array_reverse($exams);
            }

            $students[$index]['accent'] = self::ACCENTS[$index % \count(self::ACCENTS)];
            // With manual entries in play, a WebUntis error only gets a quiet
            // note above them; without (`exam_source: webuntis`) there is
            // nothing else to show, so it replaces the column as anywhere else.
            if ($this->config->manualExamsEnabled()) {
                $students[$index]['exams_error'] = $student['error'];
                $students[$index]['error'] = null;
            } else {
                $students[$index]['exams_error'] = null;
            }
            $students[$index]['exams'] = array_map(
                fn (Exam $exam): array => [
                    'subject' => $exam->subject,
                    'type' => $exam->type,
                    'name' => $exam->name,
                    'text' => $exam->text,
                    'date' => $this->formatDayCompact($exam->date),
                    'start' => $exam->start,
                    'end' => $exam->end,
                    'teachers' => $exam->teachers,
                    'rooms' => $exam->rooms,
                    'manual' => $exam->manual,
                    'id' => $exam->id,
                ],
                $exams,
            );
        }

        return $this->render('dashboard.html.twig', [
            'view' => $past ? 'exams_past' : 'exams',
            'students' => $students,
            'manual_exams_enabled' => $this->config->manualExamsEnabled(),
            'exam_source_badges' => 'both' === $this->config->examSource(),
            'is_today' => true,
            'refresh_seconds' => $this->config->refreshSeconds(),
            'theme' => $this->config->theme(),
            ...$this->cacheStatus($cacheInfo, $timezone),
            'homework_enabled' => $this->config->homeworkEnabled(),
            'exams_enabled' => true,
            'absences_enabled' => $this->config->absencesEnabled(),
            'parents_day_enabled' => $this->config->parentsDayEnabled(),
            'admin_token' => $this->adminToken(),
        ]);
    }

    /**
     * Form for entering an exam by hand (see ManualExamStore). Not
     * token-gated, same reasoning as ticking homework off: everyday use for
     * anyone who can load the dashboard, purely local state.
     */
    #[Route('/exams/new', name: 'exam_new', methods: ['GET', 'POST'])]
    public function examNew(Request $request): Response
    {
        return $this->examForm($request, null);
    }

    /**
     * The same form for changing a hand-entered exam. WebUntis' own exams
     * cannot be edited; an id that is not (or no longer) in the store 404s.
     */
    #[Route('/exams/{id}/edit', name: 'exam_edit', methods: ['GET', 'POST'], requirements: ['id' => '[0-9a-f]+'])]
    public function examEdit(Request $request, string $id): Response
    {
        return $this->examForm($request, $id);
    }

    /** Deletes one hand-entered exam. WebUntis' own exams cannot be deleted. */
    #[Route('/exams/{id}/delete', name: 'exam_delete', methods: ['POST'], requirements: ['id' => '[0-9a-f]+'])]
    public function examDelete(string $id): Response
    {
        if (!$this->config->examsEnabled() || !$this->config->manualExamsEnabled()) {
            throw $this->createNotFoundException();
        }

        $entry = $this->manualExams->find($id);
        $this->manualExams->remove($id);

        return $this->redirectToRoute(null !== $entry ? $this->examListRoute($entry['date']) : 'exams');
    }

    /**
     * The exams tab a hand-entered exam dated $date (Y-m-d) shows up on -
     * where to return to after saving or deleting it.
     */
    private function examListRoute(string $date): string
    {
        $today = (new \DateTimeImmutable('today', $this->config->timezone()))->format('Y-m-d');

        // Y-m-d compares correctly as a plain string.
        return $date < $today ? 'exams_past' : 'exams';
    }

    /**
     * Shared by examNew() ($id null) and examEdit().
     * Past dates are accepted: a forgotten exam can be entered afterwards,
     * and an already-written one corrected.
     *
     * The subject picklist is read live from WebUntis
     * (TimetableProvider::fetchSubjects(), each student's own hide_subjects
     * left out), the same way /admin/subjects builds its checklist. If that
     * comes back empty for everyone - WebUntis down, say - the form falls
     * back to a free-text subject field rather than being unusable. When
     * editing, the entry's current subject is always kept in the list, so an
     * exam whose subject WebUntis no longer lists does not silently change
     * subject on save.
     */
    private function examForm(Request $request, ?string $id): Response
    {
        if (!$this->config->examsEnabled() || !$this->config->manualExamsEnabled()) {
            throw $this->createNotFoundException();
        }

        $existing = null;
        if (null !== $id) {
            $existing = $this->manualExams->find($id);
            if (null === $existing) {
                throw $this->createNotFoundException();
            }
        }

        $timezone = $this->config->timezone();
        $studentNames = array_map(
            static fn (array $student): string => (string) $student['name'],
            $this->config->students(),
        );

        $subjects = [];
        foreach ($this->provider->fetchSubjects() as $entry) {
            $hidden = $this->config->hiddenSubjects($entry['name']);
            foreach ($entry['subjects'] as $subject) {
                if (!\in_array($subject, $hidden, true)) {
                    $subjects[$subject] = true;
                }
            }
        }
        if ([] !== $subjects && null !== $existing) {
            $subjects[$existing['subject']] = true;
        }
        $subjects = array_map('strval', array_keys($subjects));
        sort($subjects, \SORT_STRING | \SORT_FLAG_CASE);

        $values = null !== $existing
            ? ['student' => $existing['student'], 'subject' => $existing['subject'], 'topic' => $existing['topic'], 'date' => $existing['date']]
            : ['student' => $studentNames[0] ?? '', 'subject' => '', 'topic' => '', 'date' => ''];
        $error = null;

        if ($request->isMethod('POST')) {
            $values = [
                'student' => trim((string) $request->request->get('student', '')),
                'subject' => trim((string) $request->request->get('subject', '')),
                'topic' => trim((string) $request->request->get('topic', '')),
                'date' => trim((string) $request->request->get('date', '')),
            ];
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $values['date'], $timezone);

            if (!\in_array($values['student'], $studentNames, true)) {
                $error = 'exams.error_student';
            } elseif ('' === $values['subject'] || mb_strlen($values['subject']) > 100) {
                $error = 'exams.error_subject';
            } elseif (false === $date || $date->format('Y-m-d') !== $values['date']) {
                $error = 'exams.error_date';
            } elseif (mb_strlen($values['topic']) > 1000) {
                $error = 'exams.error_topic';
            } else {
                if (null === $id) {
                    $this->manualExams->add($values['student'], $values['subject'], $values['topic'], $date);
                } else {
                    $this->manualExams->update($id, $values['student'], $values['subject'], $values['topic'], $date);
                }

                return $this->redirectToRoute($this->examListRoute($values['date']));
            }
        }

        return $this->render('dashboard.html.twig', [
            'view' => null === $id ? 'exam_new' : 'exam_edit',
            'form_action' => null === $id ? $this->generateUrl('exam_new') : $this->generateUrl('exam_edit', ['id' => $id]),
            'students' => [],
            'student_names' => $studentNames,
            'manual_exams_enabled' => true,
            'subjects' => $subjects,
            'values' => $values,
            'form_error' => $error,
            'is_today' => true,
            'refresh_seconds' => 0,
            'theme' => $this->config->theme(),
            // The subject list above was just fetched live, never cached.
            'updated_at' => (new \DateTimeImmutable('now', $timezone))->format('H:i'),
            'from_cache' => false,
            'cache_minutes_left' => 0,
            'homework_enabled' => $this->config->homeworkEnabled(),
            'exams_enabled' => true,
            'absences_enabled' => $this->config->absencesEnabled(),
            'parents_day_enabled' => $this->config->parentsDayEnabled(),
            'admin_token' => $this->adminToken(),
        ]);
    }

    /**
     * The absences view: every student's absences on record, most recent
     * first. Like exams and homework, it is not day-scoped, so it has no day
     * pager.
     *
     * Guarded by the `features.absences` config key; disabled, the route
     * behaves as if it did not exist, same as `/setup` without its token.
     */
    #[Route('/absences', name: 'absences', methods: ['GET'])]
    public function absences(): Response
    {
        if (!$this->config->absencesEnabled()) {
            throw $this->createNotFoundException();
        }

        $timezone = $this->config->timezone();

        [$students, $cacheInfo] = $this->provider->fetchAbsences();
        foreach ($students as $index => $student) {
            $students[$index]['accent'] = self::ACCENTS[$index % \count(self::ACCENTS)];

            $excused = 0;
            foreach ($student['absences'] as $absence) {
                if ($absence->excused) {
                    ++$excused;
                }
            }
            $students[$index]['absences_excused_count'] = $excused;
            $students[$index]['absences_unexcused_count'] = \count($student['absences']) - $excused;

            $students[$index]['absences'] = array_map(
                fn (Absence $absence): array => [
                    'start_date' => $this->formatDayCompact($absence->startDate),
                    'end_date' => $this->formatDayCompact($absence->endDate),
                    'same_day' => $absence->startDate->format('Y-m-d') === $absence->endDate->format('Y-m-d'),
                    'start_time' => $absence->startTime,
                    'end_time' => $absence->endTime,
                    'reason' => $absence->reason,
                    'text' => $absence->text,
                    'excused' => $absence->excused,
                    'created_by' => $absence->createdBy,
                    'excused_by' => $absence->excusedBy,
                ],
                $student['absences'],
            );
        }

        return $this->render('dashboard.html.twig', [
            'view' => 'absences',
            'students' => $students,
            'is_today' => true,
            'refresh_seconds' => $this->config->refreshSeconds(),
            'theme' => $this->config->theme(),
            ...$this->cacheStatus($cacheInfo, $timezone),
            'homework_enabled' => $this->config->homeworkEnabled(),
            'exams_enabled' => $this->config->examsEnabled(),
            'absences_enabled' => true,
            'parents_day_enabled' => $this->config->parentsDayEnabled(),
            'admin_token' => $this->adminToken(),
        ]);
    }

    /**
     * The parent-teacher day view ("Elternsprechtag", "LET" at some
     * schools): one timeline for the parents rather than one column per
     * student like every other view - the point is to see in which order
     * to walk from one teacher to the next, so every child's appointments
     * are merged per event, grouped by day and sorted by time, each one
     * labelled with the child it is for (in that child's accent colour).
     * An event nobody has booked anything for yet is still listed, with the
     * booking deadline while booking is open, so it does not go unnoticed.
     *
     * Guarded by the `features.parents_day` config key; disabled, the route
     * behaves as if it did not exist, same as `/setup` without its token.
     */
    #[Route('/parents-day', name: 'parents_day', methods: ['GET'])]
    public function parentsDay(): Response
    {
        if (!$this->config->parentsDayEnabled()) {
            throw $this->createNotFoundException();
        }

        $timezone = $this->config->timezone();
        $now = new \DateTimeImmutable('now', $timezone);

        [$students, $cacheInfo] = $this->provider->fetchParentsDays();

        $events = [];
        $errors = [];
        foreach ($students as $index => $student) {
            $accent = self::ACCENTS[$index % \count(self::ACCENTS)];
            if (null !== $student['error']) {
                $errors[] = ['name' => $student['name'], 'accent' => $accent, 'error' => $student['error']];
                continue;
            }

            foreach ($student['parents_days'] as $parentsDay) {
                /** @var ParentsDay $parentsDay */
                $events[$parentsDay->id] ??= $this->parentsDayEvent($parentsDay, $now, $timezone);

                foreach ($parentsDay->appointments as $appointment) {
                    /** @var ParentsDayAppointment $appointment */
                    $key = $appointment->date->format('Y-m-d');
                    $events[$parentsDay->id]['days'][$key] ??= [
                        'label' => $this->formatDay($appointment->date),
                        'appointments' => [],
                    ];
                    $events[$parentsDay->id]['days'][$key]['appointments'][] = [
                        'start' => $appointment->start,
                        'end' => $appointment->end,
                        'student' => $student['name'],
                        'accent' => $accent,
                        'teacher' => $appointment->teacher,
                        'subjects' => $appointment->subjects,
                        'room' => $appointment->room,
                    ];
                }
            }
        }

        uasort($events, static fn (array $a, array $b): int => $a['sort'] <=> $b['sort']);
        foreach ($events as $id => $event) {
            ksort($event['days']);
            foreach ($event['days'] as $key => $day) {
                usort($day['appointments'], static fn (array $a, array $b): int => [$a['start'], $a['student']] <=> [$b['start'], $b['student']]);
                $event['days'][$key] = $day;
            }
            $event['days'] = array_values($event['days']);
            $events[$id] = $event;
        }

        return $this->render('dashboard.html.twig', [
            'view' => 'parents_day',
            'students' => [],
            'events' => array_values($events),
            'errors' => $errors,
            'is_today' => true,
            'refresh_seconds' => $this->config->refreshSeconds(),
            'theme' => $this->config->theme(),
            ...$this->cacheStatus($cacheInfo, $timezone),
            'homework_enabled' => $this->config->homeworkEnabled(),
            'exams_enabled' => $this->config->examsEnabled(),
            'absences_enabled' => $this->config->absencesEnabled(),
            'parents_day_enabled' => true,
            'admin_token' => $this->adminToken(),
        ]);
    }

    /**
     * The per-event header data of parentsDay(), without its appointments.
     * The booking deadline only shows while it is still ahead: WebUntis
     * hands it over as a wall-clock time with no zone, read here in the
     * school's own timezone.
     *
     * @return array{name: string, range: string, booking_until: ?string, sort: string, days: array<string, mixed>}
     */
    private function parentsDayEvent(ParentsDay $parentsDay, \DateTimeImmutable $now, \DateTimeZone $timezone): array
    {
        $bookingUntil = null;
        if (null !== $parentsDay->bookingUntil) {
            $deadline = new \DateTimeImmutable($parentsDay->bookingUntil->format('Y-m-d H:i'), $timezone);
            if ($deadline > $now) {
                $bookingUntil = $this->formatDayCompact($deadline).' '.$deadline->format('H:i');
            }
        }

        $sameDay = $parentsDay->startDate->format('Y-m-d') === $parentsDay->endDate->format('Y-m-d');

        return [
            'name' => $parentsDay->name,
            'range' => $sameDay
                ? $this->formatDayCompact($parentsDay->startDate)
                : $this->translator->trans('parents_day.range', [
                    'from' => $this->formatDayCompact($parentsDay->startDate),
                    'to' => $this->formatDayCompact($parentsDay->endDate),
                ]),
            'booking_until' => $bookingUntil,
            'sort' => $parentsDay->startDate->format('Y-m-d').'-'.$parentsDay->id,
            'days' => [],
        ];
    }

    /**
     * Web app manifest, so the dashboard can be added to a phone home screen
     * with its own icon and open without browser chrome. The name is localised,
     * hence a controller rather than a static file. The icons are built from
     * public/icon.svg (see README).
     */
    #[Route('/manifest.webmanifest', name: 'manifest', methods: ['GET'])]
    public function manifest(): JsonResponse
    {
        return new JsonResponse([
            'name' => $this->translator->trans('app.name'),
            'short_name' => $this->translator->trans('app.name'),
            'description' => $this->translator->trans('app.description'),
            'lang' => $this->translator->locale(),
            'start_url' => '/',
            'scope' => '/',
            'display' => 'standalone',
            'background_color' => '#ECEEF0',
            'theme_color' => '#ECEEF0',
            'icons' => [
                ['src' => $this->assets->getUrl('icon-192.png'), 'sizes' => '192x192', 'type' => 'image/png'],
                ['src' => $this->assets->getUrl('icon-512.png'), 'sizes' => '512x512', 'type' => 'image/png'],
                ['src' => $this->assets->getUrl('icon-512.png'), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
            ],
        ], Response::HTTP_OK, ['Content-Type' => 'application/manifest+json']);
    }

    /**
     * One-off helper for filling in the config: shows which element the account
     * itself is and which children are linked to it.
     *
     * Guarded by the `setup_token` config key. Without a matching `?token=`
     * the route behaves as if it did not exist, so it stays safe to leave in
     * place on a publicly reachable deployment.
     */
    #[Route('/setup/{accountId}', name: 'setup', methods: ['GET'])]
    public function setup(string $accountId, Request $request): JsonResponse
    {
        $expected = (string) ($this->config->load()['setup_token'] ?? '');
        $given = (string) $request->query->get('token', '');
        if ('' === $expected || !hash_equals($expected, $given)) {
            throw $this->createNotFoundException();
        }

        try {
            $client = $this->provider->connect($accountId);
        } catch (UntisException $exception) {
            return $this->json(['error' => $exception->getMessage()], Response::HTTP_BAD_GATEWAY);
        }

        $person = $client->getPerson();
        $payload = [
            'own_element' => [
                'element_id' => $person?->elementId,
                'element_type' => $person?->elementType,
                'display_name' => $person?->displayName,
            ],
            'children' => array_map(
                static fn ($child) => [
                    'element_id' => $child->elementId,
                    'display_name' => $child->displayName,
                ],
                $client->getChildren(),
            ),
            'raw_user_data' => $client->getRawUserData()['userData'] ?? null,
        ];

        $client->logout();

        return $this->json($payload);
    }

    /**
     * Folds every cancelled lesson that lies entirely inside a lesson that
     * does take place (start and end both within it) into that lesson, as a
     * `replaces` list of subject names. On a day with a special schedule
     * WebUntis sends the replacement blocks ("Unterricht" 08:45-10:30) next
     * to every original period they replace, each one flagged cancelled -
     * listed side by side that is a wall of red that hides what is actually
     * happening. A cancelled lesson only partly covered, or not covered at
     * all, stays an item of its own: then the child really is free for at
     * least part of it, and that must stay visible.
     *
     * @param list<Lesson> $lessons
     *
     * @return list<array{lesson: Lesson, replaces: list<string>}>
     */
    private function mergeReplacements(array $lessons): array
    {
        $items = [];
        $covered = [];
        foreach ($lessons as $index => $lesson) {
            if ($lesson->isCancelled()) {
                continue;
            }
            $items[$index] = ['lesson' => $lesson, 'replaces' => []];
        }

        foreach ($lessons as $index => $cancelled) {
            if (!$cancelled->isCancelled()) {
                continue;
            }
            foreach ($items as $itemIndex => $item) {
                if ($this->toMinutes($item['lesson']->start) <= $this->toMinutes($cancelled->start)
                    && $this->toMinutes($item['lesson']->end) >= $this->toMinutes($cancelled->end)) {
                    if (!\in_array($cancelled->subject, $item['replaces'], true)) {
                        $items[$itemIndex]['replaces'][] = $cancelled->subject;
                    }
                    $covered[$index] = true;
                    break;
                }
            }
        }

        $result = [];
        foreach ($lessons as $index => $lesson) {
            if (isset($items[$index])) {
                $result[] = $items[$index];
            } elseif (!isset($covered[$index])) {
                $result[] = ['lesson' => $lesson, 'replaces' => []];
            }
        }

        return $result;
    }

    /**
     * When a student's day actually starts and ends - first and last lesson
     * that is not cancelled - next to what the plan said (first and last
     * lesson of any kind), so "school until 11:20 instead of 13:10" is one
     * line rather than something to work out from a list of crossed-out
     * lessons. Null for a day without lessons; `start`/`end` are null when
     * every lesson is cancelled. A lesson added beyond the plan's last one
     * cannot be told apart from a planned one (WebUntis marks both the
     * same), so `changed` only catches lessons dropped at either end.
     *
     * @param list<Lesson> $lessons
     *
     * @return ?array{start: ?string, end: ?string, planned_start: string, planned_end: string, changed: bool}
     */
    private function schoolHours(array $lessons): ?array
    {
        if ([] === $lessons) {
            return null;
        }

        $earliest = static fn (?string $a, string $b): string => null === $a || strcmp($b, $a) < 0 ? $b : $a;
        $latest = static fn (?string $a, string $b): string => null === $a || strcmp($b, $a) > 0 ? $b : $a;

        $start = $end = $plannedStart = $plannedEnd = null;
        foreach ($lessons as $lesson) {
            $plannedStart = $earliest($plannedStart, $lesson->start);
            $plannedEnd = $latest($plannedEnd, $lesson->end);
            if (!$lesson->isCancelled()) {
                $start = $earliest($start, $lesson->start);
                $end = $latest($end, $lesson->end);
            }
        }

        return [
            'start' => $start,
            'end' => $end,
            'planned_start' => $plannedStart,
            'planned_end' => $plannedEnd,
            'changed' => $start !== $plannedStart || $end !== $plannedEnd,
        ];
    }

    /**
     * A student's lessons, replacements merged (mergeReplacements()), with a
     * free-period marker spliced in wherever two lessons that actually take
     * place are at least FREE_PERIOD_MINUTES apart, so a schedule with a
     * gap in the middle reads as "next lesson at 09:50" rather than making
     * the reader compare every end and start time themselves. Cancelled
     * lessons do not close a gap - a cancelled third period is free time -
     * so the marker goes right after the last lesson that does take place,
     * followed by the crossed-out ones that explain it. Disabled via the
     * `features.free_periods` config key, this just wraps the lessons
     * without looking for gaps.
     *
     * Each entry also carries whether it is the one happening right now
     * ($now, "H:i"), so the template can mark it - null when the day being
     * shown is not today, since "now" has no meaning on another day. A
     * cancelled lesson is never the current one. This only ever reflects
     * the moment the page was rendered: the app has no client-side script
     * to tick it forward, just the existing refresh_seconds auto-reload.
     *
     * @param list<Lesson> $lessons
     *
     * @return list<array{type: string, lesson: ?Lesson, replaces: list<string>, until: ?string, current: bool}>
     */
    private function withFreePeriods(array $lessons, bool $enabled, ?string $now): array
    {
        $nowMinutes = null !== $now ? $this->toMinutes($now) : null;

        $entries = [];
        $lastEnd = null;
        $insertAt = 0;
        foreach ($this->mergeReplacements($lessons) as $item) {
            $lesson = $item['lesson'];
            if (!$lesson->isCancelled()) {
                $start = $this->toMinutes($lesson->start);
                if ($enabled && null !== $lastEnd && $start - $lastEnd >= self::FREE_PERIOD_MINUTES) {
                    array_splice($entries, $insertAt, 0, [[
                        'type' => 'gap',
                        'lesson' => null,
                        'replaces' => [],
                        'until' => $lesson->start,
                        'current' => null !== $nowMinutes && $nowMinutes >= $lastEnd && $nowMinutes < $start,
                    ]]);
                }
            }

            $entries[] = [
                'type' => 'lesson',
                'lesson' => $lesson,
                'replaces' => $item['replaces'],
                'until' => null,
                'current' => $this->isCurrent($lesson, $nowMinutes),
            ];

            if (!$lesson->isCancelled()) {
                $lastEnd = max($lastEnd ?? 0, $this->toMinutes($lesson->end));
                $insertAt = \count($entries);
            }
        }

        return $entries;
    }

    /**
     * Same merging and "is this the one happening right now" flag as
     * withFreePeriods(), for the week view - which has no gap entries to
     * weave in, so it needs none of that method's splicing.
     *
     * @param list<Lesson> $lessons
     *
     * @return list<array{lesson: Lesson, replaces: list<string>, current: bool}>
     */
    private function withCurrentFlag(array $lessons, ?string $now): array
    {
        $nowMinutes = null !== $now ? $this->toMinutes($now) : null;

        return array_map(
            fn (array $item): array => [
                ...$item,
                'current' => $this->isCurrent($item['lesson'], $nowMinutes),
            ],
            $this->mergeReplacements($lessons),
        );
    }

    private function isCurrent(Lesson $lesson, ?int $nowMinutes): bool
    {
        return null !== $nowMinutes
            && !$lesson->isCancelled()
            && $nowMinutes >= $this->toMinutes($lesson->start)
            && $nowMinutes < $this->toMinutes($lesson->end);
    }

    /**
     * Every exam between $from and $to (inclusive), grouped by student name
     * and then by date ('Y-m-d') - what the day and week views use to mark
     * the lesson an exam is written in. Same two sources as the exams view,
     * merged the same way: WebUntis (fetchExams() for today onwards,
     * fetchPastExams() only when the range reaches back before today, both
     * cached already) plus the hand-entered ones from ManualExamStore. A
     * failed WebUntis lookup (the school may 403 /api/exams for good) is
     * dropped silently here: the timetable is what this page is about, and
     * the manual entries still mark their lessons without it. Empty while
     * `features.exams` is off, so nothing is fetched then; `exam_source`
     * drops either source the same way the exams view does.
     *
     * @return array<string, array<string, list<Exam>>>
     */
    private function examsByDay(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        if (!$this->config->examsEnabled()) {
            return [];
        }

        $timezone = $this->config->timezone();
        $today = new \DateTimeImmutable('today', $timezone);
        $fromKey = $from->format('Y-m-d');
        $toKey = $to->format('Y-m-d');

        /** @var array<string, list<Exam>> $byStudent */
        $byStudent = [];
        $sources = [];
        if ($this->config->webuntisExamsEnabled() && $to >= $today) {
            $sources[] = $this->provider->fetchExams()[0];
        }
        if ($this->config->webuntisExamsEnabled() && $from < $today) {
            $sources[] = $this->provider->fetchPastExams()[0];
        }
        foreach ($sources as $students) {
            foreach ($students as $student) {
                if (null === $student['error']) {
                    $byStudent[$student['name']] = [...$byStudent[$student['name']] ?? [], ...$student['exams']];
                }
            }
        }
        foreach ($this->config->manualExamsEnabled() ? $this->config->students() : [] as $student) {
            $byStudent[$student['name']] = [
                ...$byStudent[$student['name']] ?? [],
                ...$this->manualExams->forStudent($student['name'], $timezone),
            ];
        }

        $grouped = [];
        foreach ($byStudent as $name => $exams) {
            foreach ($exams as $exam) {
                $date = $exam->date->format('Y-m-d');
                if ($date >= $fromKey && $date <= $toKey) {
                    $grouped[$name][$date][] = $exam;
                }
            }
        }

        return $grouped;
    }

    /**
     * How many exams examsByDay() found, for the header line of the day and
     * week views. One per student, date and subject, so the same exam both
     * in WebUntis and entered by hand is counted once.
     *
     * @param array<string, array<string, list<Exam>>> $exams
     */
    private function countExams(array $exams): int
    {
        $count = 0;
        foreach ($exams as $byDate) {
            foreach ($byDate as $dayExams) {
                $count += \count(array_unique(array_map(
                    static fn (Exam $exam): string => mb_strtolower(trim($exam->subject)),
                    $dayExams,
                )));
            }
        }

        return $count;
    }

    /**
     * Adds an `exam` key to every timetable entry: the exam written in that
     * lesson, or null. Matched on the subject name alone - manual entries
     * carry no time, and both sources name the subject the same way the
     * timetable does (longname, falling back to the short code), so every
     * lesson of that subject on the exam's day is marked. When several
     * exams match, one with a name or topic wins over a bare one.
     *
     * @template T of array
     *
     * @param list<T>    $entries
     * @param list<Exam> $exams
     *
     * @return list<T&array{exam: ?Exam}>
     */
    private function withExams(array $entries, array $exams): array
    {
        $bySubject = [];
        foreach ($exams as $exam) {
            $key = mb_strtolower(trim($exam->subject));
            $current = $bySubject[$key] ?? null;
            if (null === $current || ('' === $current->name.$current->text && '' !== $exam->name.$exam->text)) {
                $bySubject[$key] = $exam;
            }
        }

        foreach ($entries as $index => $entry) {
            $lesson = $entry['lesson'] ?? null;
            $entries[$index]['exam'] = $lesson instanceof Lesson
                ? ($bySubject[mb_strtolower(trim($lesson->subject))] ?? null)
                : null;
        }

        return $entries;
    }

    private function toMinutes(string $time): int
    {
        [$hours, $minutes] = array_map('intval', explode(':', $time));

        return $hours * 60 + $minutes;
    }

    /**
     * The nearest school day before ($direction < 0) or after ($direction > 0)
     * the given day. Saturdays and Sundays are stepped over, so paging forward
     * from a Friday lands on the following Monday.
     */
    private function adjacentSchoolDay(\DateTimeImmutable $day, int $direction): \DateTimeImmutable
    {
        $step = $direction < 0 ? '-1 day' : '+1 day';
        do {
            $day = $day->modify($step);
        } while ((int) $day->format('N') >= 6);

        return $day;
    }

    private function formatDay(\DateTimeInterface $day): string
    {
        return $this->translator->trans('date.long', [
            'weekday' => $this->translator->weekday((int) $day->format('N')),
            'day' => (int) $day->format('j'),
            'month' => $this->translator->month((int) $day->format('n')),
        ]);
    }

    /**
     * Compact label for the pager: abbreviated weekday and a numeric date, so
     * both ends fit side by side on a phone (e.g. "Di, 08.09.2026").
     */
    private function formatDayShort(\DateTimeInterface $day): string
    {
        return $this->translator->trans('date.short', [
            'weekday' => $this->translator->weekdayShort((int) $day->format('N')),
            'day' => $day->format('d'),
            'month' => $day->format('m'),
            'year' => $day->format('Y'),
        ]);
    }

    /**
     * The ISO-8601 calendar week (Kalenderwoche) $day falls in, e.g. "KW 39" -
     * what the week pager shows for the previous/next week rather than a
     * date, since that is how a week is normally referred to on its own.
     * `$day` is expected to be that week's Monday, but any day in the week
     * resolves to the same number either way (PHP's "W" is ISO-8601).
     */
    private function formatCalendarWeek(\DateTimeInterface $day): string
    {
        return $this->translator->trans('week.pager', ['number' => (int) $day->format('W')]);
    }

    /**
     * The configured `/admin` token, or '' when none is set. Handed to the
     * template so the footer link can be built from it; empty, the link is
     * left out rather than pointing at a route that 404s anyway.
     */
    private function adminToken(): string
    {
        return (string) ($this->config->load()['admin_token'] ?? '');
    }

    /** Year-less date for homework due dates (e.g. "Fr, 11.09."). */
    private function formatDayCompact(\DateTimeInterface $day): string
    {
        return $this->translator->trans('date.compact', [
            'weekday' => $this->translator->weekdayShort((int) $day->format('N')),
            'day' => $day->format('d'),
            'month' => $day->format('m'),
        ]);
    }

    /** @return array{id: int, subject: string, text: string, remark: string, teacher: string, due: string, overdue: bool} */
    private function homeworkToArray(Homework $homework, \DateTimeImmutable $today): array
    {
        return [
            'id' => $homework->id,
            'subject' => $homework->subject,
            'text' => $homework->text,
            'remark' => $homework->remark,
            'teacher' => $homework->teacher,
            'due' => $this->formatDayCompact($homework->dueOn),
            'overdue' => $homework->isOverdue($today),
        ];
    }

    /**
     * Every student's homework as WebUntis returns it, plus the accent
     * colour, with the local "done" tracker pruned of ids that no longer
     * show up anywhere. Shared by homework() and homeworkDone(), which each
     * then pick their half with HomeworkTracker::split().
     *
     * @return array{0: list<array{name: string, homework: list<Homework>, error: ?string, accent: string}>, 1: CacheInfo}
     */
    private function fetchAndPruneHomework(): array
    {
        [$students, $cacheInfo] = $this->provider->fetchHomework();

        // Prune with every student's ids together - pruning against one
        // student's list alone would drop the marks belonging to the others.
        // Skip it entirely if any student's fetch failed: their list comes
        // back empty, and a passing WebUntis hiccup would otherwise wipe
        // their marks. Done ids are not tagged by student, so there is no
        // way to prune only the students that did load.
        $allIds = [];
        $complete = true;
        foreach ($students as $student) {
            if (null !== $student['error']) {
                $complete = false;
            }
            foreach ($student['homework'] as $homework) {
                $allIds[] = $homework->id;
            }
        }
        if ($complete) {
            $this->homeworkTracker->prune($allIds);
        }

        foreach ($students as $index => $student) {
            $students[$index]['accent'] = self::ACCENTS[$index % \count(self::ACCENTS)];
        }

        return [$students, $cacheInfo];
    }

    /**
     * @return array{updated_at: string, from_cache: bool, cache_minutes_left: int}
     */
    private function cacheStatus(CacheInfo $info, \DateTimeZone $timezone): array
    {
        return [
            'updated_at' => $info->fetchedAt->format('H:i'),
            'from_cache' => $info->fromCache,
            'cache_minutes_left' => $info->minutesLeft(new \DateTimeImmutable('now', $timezone)),
        ];
    }
}
