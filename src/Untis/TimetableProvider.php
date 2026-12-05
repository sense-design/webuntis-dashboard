<?php

declare(strict_types=1);

namespace App\Untis;

use Psr\Log\LoggerInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Fetches one day for every configured student.
 *
 * Students that share an account share a single WebUntis session, so a parent
 * account logs in once no matter how many children are on the dashboard. A failing
 * student does not take the page down; the error is carried in the result.
 */
final class TimetableProvider
{
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly ConfigLoader $config,
        private readonly CacheInterface $cache,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * `holiday` is only ever set for a student with no lessons that day:
     * null for an ordinary empty day, otherwise the holiday's name ('' when
     * WebUntis only has a date for it, see UntisClient::getHolidays()).
     *
     * @return array{0: list<array{name: string, lessons: list<Lesson>, holiday: ?string, error: ?string}>, 1: CacheInfo}
     */
    public function fetchDay(\DateTimeInterface $day): array
    {
        return $this->cachedGet(
            'webuntis_dashboard.day.'.$day->format('Y-m-d'),
            fn () => $this->fetchUncached($day),
        );
    }

    /**
     * A full school week (Monday-Friday) for every configured student, each
     * student's lessons grouped by date. $monday must already be a Monday -
     * callers resolve which Monday to ask for (e.g. from a day picked by
     * the pager), the same way fetchDay() takes an exact day rather than
     * snapping one itself.
     *
     * `holidays` maps each lesson-free day that is a holiday to its name,
     * the same way fetchDay()'s `holiday` does for a single day.
     *
     * @return array{0: list<array{name: string, days: array<string, list<Lesson>>, holidays: array<string, string>, error: ?string}>, 1: CacheInfo}
     */
    public function fetchWeek(\DateTimeInterface $monday): array
    {
        return $this->cachedGet(
            'webuntis_dashboard.week.'.$monday->format('Y-m-d'),
            fn () => $this->fetchWeekUncached($monday, $monday->modify('+4 days')),
        );
    }

    /**
     * Every configured student's lessons from $from to $to (inclusive),
     * grouped by date the same way fetchWeek() does - but always fresh from
     * WebUntis and never cached, and without the holiday lookup. This is the
     * change notifier's view (App\Push\ChangeNotifier): it has to see what
     * WebUntis says right now rather than an up to cache_ttl old copy, and
     * has no use for holiday names.
     *
     * @return list<array{name: string, days: array<string, list<Lesson>>, holidays: array<string, string>, error: ?string}>
     */
    public function fetchRangeFresh(\DateTimeInterface $from, \DateTimeInterface $to): array
    {
        return $this->fetchWeekUncached($from, $to, false);
    }

    /**
     * Open homework for every configured student, newest due date last. Not
     * tied to a day: WebUntis is asked for a window around today and the
     * client keeps whatever is still outstanding.
     *
     * @return array{0: list<array{name: string, homework: list<Homework>, error: ?string}>, 1: CacheInfo}
     */
    public function fetchHomework(): array
    {
        return $this->cachedGet('webuntis_dashboard.homework', fn () => $this->fetchHomeworkUncached());
    }

    /**
     * Upcoming exams for every configured student, soonest first. Not tied
     * to a day: WebUntis is asked for a window starting today.
     *
     * @return array{0: list<array{name: string, exams: list<Exam>, error: ?string}>, 1: CacheInfo}
     */
    public function fetchExams(): array
    {
        return $this->cachedGet('webuntis_dashboard.exams', fn () => $this->fetchExamsUncached());
    }

    /**
     * Exams already written this school year for every configured student,
     * from the school year's own start date (UntisClient::
     * getCurrentSchoolyear(), same as fetchAbsences()) up to yesterday -
     * the /exams/past tab. Cached under its own key, separate from the
     * upcoming window of fetchExams().
     *
     * @return array{0: list<array{name: string, exams: list<Exam>, error: ?string}>, 1: CacheInfo}
     */
    public function fetchPastExams(): array
    {
        return $this->cachedGet('webuntis_dashboard.exams_past', fn () => $this->fetchPastExamsUncached());
    }

    /**
     * Absences on record for every configured student over the current
     * school year to date, most recent first. Not tied to a day: WebUntis is
     * asked for a window starting at the school year's own start date (see
     * UntisClient::getCurrentSchoolyear()) and reaching 14 days into the
     * future for any already-planned absence (e.g. a doctor's appointment
     * entered ahead of time), capped at the school year's end.
     *
     * @return array{0: list<array{name: string, absences: list<Absence>, error: ?string}>, 1: CacheInfo}
     */
    public function fetchAbsences(): array
    {
        return $this->cachedGet('webuntis_dashboard.absences', fn () => $this->fetchAbsencesUncached());
    }

    /**
     * Open parent-teacher days (see UntisClient::getParentsDays()) with
     * each student's own booked appointments. Not tied to a day: WebUntis
     * lists whatever events the school currently has open.
     *
     * @return array{0: list<array{name: string, parents_days: list<ParentsDay>, error: ?string}>, 1: CacheInfo}
     */
    public function fetchParentsDays(): array
    {
        return $this->cachedGet('webuntis_dashboard.parentsdays', fn () => $this->fetchParentsDaysUncached());
    }

    /**
     * A result with at least one student's fetch failed is cached for much
     * less than a normal one - long enough that a real WebUntis outage does
     * not get hit on every single page load, short enough that a passing
     * hiccup does not keep showing an error for the rest of cache_ttl once
     * WebUntis has recovered.
     */
    private const ERROR_CACHE_TTL = 30;

    /**
     * Wraps CacheInterface::get() so every cached fetch also reports how it
     * was served: fetched fresh just now, or from an earlier fetch still
     * within cache_ttl - shown in the footer so "why hasn't this changed
     * yet" has an answer. $hit is set from inside the compute callback,
     * which Symfony only calls on a cache miss, so its final value tells
     * the two apart. Expiry comes back through $metadata rather than being
     * stored in the payload, so it stays correct even if cache_ttl changes
     * between one write and the next read - but the same trick does not
     * work for fetchedAt, since ERROR_CACHE_TTL means two different TTLs
     * can be in play and a hit has no way to know which one produced the
     * entry it just read (an earlier version tried "expiresAt minus
     * whichever ttl this call would use", which is only right on the
     * request that actually wrote the entry - a later hit could be off by
     * cache_ttl minus ERROR_CACHE_TTL). fetchedAt is instead stored
     * directly in the cached value itself (an envelope around the real
     * payload), set once at write time and simply read back on every hit.
     *
     * @template T of list<array{error: ?string, ...}>
     *
     * @param callable(): T $compute
     *
     * @return array{0: T, 1: CacheInfo}
     */
    private function cachedGet(string $key, callable $compute): array
    {
        $timezone = $this->config->timezone();
        $ttl = $this->config->cacheTtl();
        $hit = true;
        $metadata = [];

        $envelope = $this->cache->get($key, function (ItemInterface $item) use ($compute, $ttl, $timezone, &$hit) {
            $hit = false;
            $result = $compute();
            $item->expiresAfter($this->hasError($result) ? self::ERROR_CACHE_TTL : $ttl);

            return ['data' => $result, 'fetchedAt' => (new \DateTimeImmutable('now', $timezone))->getTimestamp()];
        }, null, $metadata);

        $expiresAt = isset($metadata[ItemInterface::METADATA_EXPIRY])
            ? (new \DateTimeImmutable('@'.(int) $metadata[ItemInterface::METADATA_EXPIRY]))->setTimezone($timezone)
            : (new \DateTimeImmutable('now', $timezone))->modify(\sprintf('+%d seconds', $ttl));
        $fetchedAt = (new \DateTimeImmutable('@'.$envelope['fetchedAt']))->setTimezone($timezone);

        return [$envelope['data'], new CacheInfo($fetchedAt, $expiresAt, $hit)];
    }

    /**
     * @param list<array{error: ?string, ...}> $results
     */
    private function hasError(array $results): bool
    {
        foreach ($results as $entry) {
            if (null !== ($entry['error'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every subject name WebUntis has on record for each configured student
     * over the next two weeks - unfiltered by hide_subjects, so a subject
     * that is already hidden still shows up to be un-hidden. Used to build
     * the /admin hide_subjects picklist. Unlike fetchDay()/fetchHomework(),
     * this is not cached: /admin is opened rarely, and freshness there
     * matters more than sparing WebUntis a request.
     *
     * @return list<array{name: string, subjects: list<string>, error: ?string}>
     */
    public function fetchSubjects(): array
    {
        $from = new \DateTimeImmutable('today', $this->config->timezone());
        $to = $from->modify('+14 days');

        /** @var array<string, UntisClient> $sessions */
        $sessions = [];
        $results = [];

        try {
            foreach ($this->config->students() as $student) {
                $entry = ['name' => $student['name'], 'subjects' => [], 'error' => null];

                try {
                    $accountId = $student['account'];
                    $sessions[$accountId] ??= $this->connect($accountId);

                    $entry['subjects'] = $sessions[$accountId]->getSubjects(
                        $from,
                        $to,
                        isset($student['element_id']) ? (int) $student['element_id'] : null,
                        isset($student['element_type']) ? (int) $student['element_type'] : null,
                    );
                } catch (UntisException $exception) {
                    $this->logger->warning('WebUntis subject lookup failed for {student}: {message}', [
                        'student' => $student['name'],
                        'message' => $exception->getMessage(),
                    ]);
                    $entry['error'] = $exception->getMessage();
                }

                $results[] = $entry;
            }
        } finally {
            foreach ($sessions as $session) {
                $session->logout();
            }
        }

        return $results;
    }

    public function connect(string $accountId): UntisClient
    {
        $accounts = $this->config->accounts();
        if (!isset($accounts[$accountId])) {
            throw new UntisException(sprintf('No account "%s" in the config.', $accountId));
        }

        $account = $accounts[$accountId];
        [$server, $school] = $this->config->serverAndSchool($account);

        $client = new UntisClient(
            $this->httpClient,
            $server,
            $school,
            $this->config->load()['user_agent'] ?? 'webuntis-dashboard',
        );

        return match ($account['method'] ?? 'secret') {
            'password' => $client->loginWithPassword($account['user'], $account['password']),
            'secret' => $client->loginWithSecret($account['user'], $account['secret']),
            default => throw new UntisException(sprintf(
                'Unknown authentication method "%s".',
                $account['method'],
            )),
        };
    }

    /**
     * @return list<array{name: string, lessons: list<Lesson>, holiday: ?string, error: ?string}>
     */
    private function fetchUncached(\DateTimeInterface $day): array
    {
        /** @var array<string, UntisClient> $sessions */
        $sessions = [];
        /** @var array<string, list<array{name: string, start: string, end: string}>> $holidays */
        $holidays = [];
        $results = [];

        try {
            foreach ($this->config->students() as $student) {
                $entry = ['name' => $student['name'], 'lessons' => [], 'holiday' => null, 'error' => null];

                try {
                    $accountId = $student['account'];
                    $sessions[$accountId] ??= $this->connect($accountId);

                    $lessons = $sessions[$accountId]->getTimetable(
                        $day,
                        isset($student['element_id']) ? (int) $student['element_id'] : null,
                        isset($student['element_type']) ? (int) $student['element_type'] : null,
                    );

                    $entry['lessons'] = $this->withoutHiddenSubjects($student['name'], $lessons);

                    if ([] === $lessons) {
                        $holidays[$accountId] ??= $this->holidays($sessions[$accountId]);
                        $entry['holiday'] = $this->holidayOn($holidays[$accountId], $day->format('Y-m-d'));
                    }
                } catch (UntisException $exception) {
                    $this->logger->warning('WebUntis lookup failed for {student}: {message}', [
                        'student' => $student['name'],
                        'message' => $exception->getMessage(),
                    ]);
                    $entry['error'] = $exception->getMessage();
                }

                $results[] = $entry;
            }
        } finally {
            foreach ($sessions as $session) {
                $session->logout();
            }
        }

        return $results;
    }

    /**
     * @return list<array{name: string, days: array<string, list<Lesson>>, holidays: array<string, string>, error: ?string}>
     */
    private function fetchWeekUncached(\DateTimeInterface $monday, \DateTimeInterface $friday, bool $withHolidays = true): array
    {
        /** @var array<string, UntisClient> $sessions */
        $sessions = [];
        /** @var array<string, list<array{name: string, start: string, end: string}>> $holidays */
        $holidays = [];
        $results = [];

        try {
            foreach ($this->config->students() as $student) {
                $entry = ['name' => $student['name'], 'days' => [], 'holidays' => [], 'error' => null];

                try {
                    $accountId = $student['account'];
                    $sessions[$accountId] ??= $this->connect($accountId);

                    $days = $sessions[$accountId]->getTimetableRange(
                        $monday,
                        $friday,
                        isset($student['element_id']) ? (int) $student['element_id'] : null,
                        isset($student['element_type']) ? (int) $student['element_type'] : null,
                    );

                    for ($date = \DateTimeImmutable::createFromInterface($monday); $withHolidays && $date <= $friday; $date = $date->modify('+1 day')) {
                        $key = $date->format('Y-m-d');
                        if (isset($days[$key])) {
                            continue;
                        }

                        $holidays[$accountId] ??= $this->holidays($sessions[$accountId]);
                        $name = $this->holidayOn($holidays[$accountId], $key);
                        if (null !== $name) {
                            $entry['holidays'][$key] = $name;
                        }
                    }

                    foreach ($days as $date => $lessons) {
                        $days[$date] = $this->withoutHiddenSubjects($student['name'], $lessons);
                    }

                    $entry['days'] = $days;
                } catch (UntisException $exception) {
                    $this->logger->warning('WebUntis week lookup failed for {student}: {message}', [
                        'student' => $student['name'],
                        'message' => $exception->getMessage(),
                    ]);
                    $entry['error'] = $exception->getMessage();
                }

                $results[] = $entry;
            }
        } finally {
            foreach ($sessions as $session) {
                $session->logout();
            }
        }

        return $results;
    }

    /**
     * The school's holiday list, fetched at most once per account per fetch
     * and only once some student actually has a lesson-free day, so an
     * ordinary school day costs no extra request. A failure here (a school
     * that denies the method, say) only loses the holiday label - the day
     * then reads as a plain "no lessons" again - rather than turning an
     * otherwise successful timetable fetch into an error.
     *
     * @return list<array{name: string, start: string, end: string}>
     */
    private function holidays(UntisClient $session): array
    {
        try {
            return $session->getHolidays();
        } catch (UntisException $exception) {
            $this->logger->warning('WebUntis holiday lookup failed: {message}', [
                'message' => $exception->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * Name of the holiday covering $date (Y-m-d), '' for one WebUntis has
     * no real name for, or null when $date is not a holiday at all. Entries
     * can overlap (a named break plus a single date-only day inside it), so
     * a real name wins over a date-only one.
     *
     * @param list<array{name: string, start: string, end: string}> $holidays
     */
    private function holidayOn(array $holidays, string $date): ?string
    {
        $found = null;
        foreach ($holidays as $holiday) {
            if ($holiday['start'] <= $date && $date <= $holiday['end']) {
                if ('' !== $holiday['name']) {
                    return $holiday['name'];
                }
                $found = '';
            }
        }

        return $found;
    }

    /**
     * WebUntis returns every parallel course of a year group for a student
     * (e.g. both Religion and Praktische Philosophie), so drop the ones this
     * student does not attend. Subject names carry stray double spaces, so
     * compare loosely. Shared by fetchUncached() and fetchWeekUncached().
     *
     * @param list<Lesson> $lessons
     *
     * @return list<Lesson>
     */
    private function withoutHiddenSubjects(string $studentName, array $lessons): array
    {
        $hidden = $this->config->hiddenSubjects($studentName);
        if ([] === $hidden) {
            return $lessons;
        }

        $tidy = static fn (string $name): string => trim((string) preg_replace('/\s+/', ' ', $name));
        $hidden = array_map($tidy, $hidden);

        return array_values(array_filter(
            $lessons,
            static fn (Lesson $lesson) => !\in_array($tidy($lesson->subject), $hidden, true),
        ));
    }

    /**
     * @return list<array{name: string, parents_days: list<ParentsDay>, error: ?string}>
     */
    private function fetchParentsDaysUncached(): array
    {
        /** @var array<string, UntisClient> $sessions */
        $sessions = [];
        $results = [];

        try {
            foreach ($this->config->students() as $student) {
                $entry = ['name' => $student['name'], 'parents_days' => [], 'error' => null];

                try {
                    $accountId = $student['account'];
                    $sessions[$accountId] ??= $this->connect($accountId);

                    $entry['parents_days'] = $sessions[$accountId]->getParentsDays(
                        isset($student['element_id']) ? (int) $student['element_id'] : null,
                        isset($student['element_type']) ? (int) $student['element_type'] : null,
                    );
                } catch (UntisException $exception) {
                    $this->logger->warning('WebUntis parent-day lookup failed for {student}: {message}', [
                        'student' => $student['name'],
                        'message' => $exception->getMessage(),
                    ]);
                    $entry['error'] = $exception->getMessage();
                }

                $results[] = $entry;
            }
        } finally {
            foreach ($sessions as $session) {
                $session->logout();
            }
        }

        return $results;
    }

    /**
     * @return list<array{name: string, homework: list<Homework>, error: ?string}>
     */
    private function fetchHomeworkUncached(): array
    {
        $today = new \DateTimeImmutable('today', $this->config->timezone());
        $from = $today->modify('-30 days');
        $to = $today->modify('+30 days');

        /** @var array<string, UntisClient> $sessions */
        $sessions = [];
        $results = [];

        try {
            foreach ($this->config->students() as $student) {
                $entry = ['name' => $student['name'], 'homework' => [], 'error' => null];

                try {
                    $accountId = $student['account'];
                    $sessions[$accountId] ??= $this->connect($accountId);

                    $entry['homework'] = $sessions[$accountId]->getHomework(
                        $from,
                        $to,
                        isset($student['element_id']) ? (int) $student['element_id'] : null,
                        isset($student['element_type']) ? (int) $student['element_type'] : null,
                    );
                } catch (UntisException $exception) {
                    $this->logger->warning('WebUntis homework lookup failed for {student}: {message}', [
                        'student' => $student['name'],
                        'message' => $exception->getMessage(),
                    ]);
                    $entry['error'] = $exception->getMessage();
                }

                $results[] = $entry;
            }
        } finally {
            foreach ($sessions as $session) {
                $session->logout();
            }
        }

        return $results;
    }

    /**
     * @return list<array{name: string, exams: list<Exam>, error: ?string}>
     */
    private function fetchExamsUncached(): array
    {
        $today = new \DateTimeImmutable('today', $this->config->timezone());
        $to = $today->modify('+60 days');

        /** @var array<string, UntisClient> $sessions */
        $sessions = [];
        $results = [];

        try {
            foreach ($this->config->students() as $student) {
                $entry = ['name' => $student['name'], 'exams' => [], 'error' => null];

                try {
                    $accountId = $student['account'];
                    $sessions[$accountId] ??= $this->connect($accountId);

                    $entry['exams'] = $sessions[$accountId]->getExams(
                        $today,
                        $to,
                        isset($student['element_id']) ? (int) $student['element_id'] : null,
                        isset($student['element_type']) ? (int) $student['element_type'] : null,
                    );
                } catch (UntisException $exception) {
                    $this->logger->warning('WebUntis exams lookup failed for {student}: {message}', [
                        'student' => $student['name'],
                        'message' => $exception->getMessage(),
                    ]);
                    $entry['error'] = $exception->getMessage();
                }

                $results[] = $entry;
            }
        } finally {
            foreach ($sessions as $session) {
                $session->logout();
            }
        }

        return $results;
    }

    /**
     * @return list<array{name: string, exams: list<Exam>, error: ?string}>
     */
    private function fetchPastExamsUncached(): array
    {
        $yesterday = new \DateTimeImmutable('yesterday', $this->config->timezone());

        /** @var array<string, UntisClient> $sessions */
        $sessions = [];
        /** @var array<string, array{start: \DateTimeImmutable, end: \DateTimeImmutable}> $schoolyears */
        $schoolyears = [];
        $results = [];

        try {
            foreach ($this->config->students() as $student) {
                $entry = ['name' => $student['name'], 'exams' => [], 'error' => null];

                try {
                    $accountId = $student['account'];
                    $sessions[$accountId] ??= $this->connect($accountId);
                    $schoolyears[$accountId] ??= $sessions[$accountId]->getCurrentSchoolyear();

                    // On the school year's first day there is no past yet.
                    if ($schoolyears[$accountId]['start'] <= $yesterday) {
                        $entry['exams'] = $sessions[$accountId]->getExams(
                            $schoolyears[$accountId]['start'],
                            $yesterday,
                            isset($student['element_id']) ? (int) $student['element_id'] : null,
                            isset($student['element_type']) ? (int) $student['element_type'] : null,
                        );
                    }
                } catch (UntisException $exception) {
                    $this->logger->warning('WebUntis past exams lookup failed for {student}: {message}', [
                        'student' => $student['name'],
                        'message' => $exception->getMessage(),
                    ]);
                    $entry['error'] = $exception->getMessage();
                }

                $results[] = $entry;
            }
        } finally {
            foreach ($sessions as $session) {
                $session->logout();
            }
        }

        return $results;
    }

    /**
     * @return list<array{name: string, absences: list<Absence>, error: ?string}>
     */
    private function fetchAbsencesUncached(): array
    {
        $today = new \DateTimeImmutable('today', $this->config->timezone());
        $lookahead = $today->modify('+14 days');

        /** @var array<string, UntisClient> $sessions */
        $sessions = [];
        /** @var array<string, array{start: \DateTimeImmutable, end: \DateTimeImmutable}> $schoolyears */
        $schoolyears = [];
        $results = [];

        try {
            foreach ($this->config->students() as $student) {
                $entry = ['name' => $student['name'], 'absences' => [], 'error' => null];

                try {
                    $accountId = $student['account'];
                    $sessions[$accountId] ??= $this->connect($accountId);
                    $schoolyears[$accountId] ??= $sessions[$accountId]->getCurrentSchoolyear();

                    // Bounded to the school's own current school year, not a
                    // fixed rolling window - the end is still capped at
                    // school-year end even though a near-future planned
                    // absence (e.g. a doctor's appointment entered ahead of
                    // time) is looked for up to 14 days out.
                    $entry['absences'] = $sessions[$accountId]->getAbsences(
                        $schoolyears[$accountId]['start'],
                        min($lookahead, $schoolyears[$accountId]['end']),
                        isset($student['element_id']) ? (int) $student['element_id'] : null,
                        isset($student['element_type']) ? (int) $student['element_type'] : null,
                    );
                } catch (UntisException $exception) {
                    $this->logger->warning('WebUntis absences lookup failed for {student}: {message}', [
                        'student' => $student['name'],
                        'message' => $exception->getMessage(),
                    ]);
                    $entry['error'] = $exception->getMessage();
                }

                $results[] = $entry;
            }
        } finally {
            foreach ($sessions as $session) {
                $session->logout();
            }
        }

        return $results;
    }
}
