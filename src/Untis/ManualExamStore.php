<?php

declare(strict_types=1);

namespace App\Untis;

use Symfony\Component\Yaml\Yaml;

/**
 * Exams entered by hand on the dashboard (/exams/new), for schools where
 * WebUntis' own exams module is denied to parent/student accounts (403) or
 * simply not used by every teacher.
 *
 * Purely local, the same "layer state in var/, never touch WebUntis or
 * untis.yaml" pattern as HomeworkTracker: var/manual-exams.yaml, one list of
 * entries. Entries are keyed by student *name*, like hide_subjects, so they
 * survive untis.yaml being reordered. Past exams are kept, not pruned: they
 * are what the /exams/past tab shows (a handful of entries per student and
 * school year, so the file stays small); deleting one is a manual action.
 */
final class ManualExamStore
{
    /** @var list<array{id: string, student: string, subject: string, topic: string, date: string}>|null */
    private ?array $entries = null;

    public function __construct(private readonly string $file)
    {
    }

    /**
     * Every stored entry for $studentName as an Exam, flagged manual.
     *
     * @return list<Exam>
     */
    public function forStudent(string $studentName, \DateTimeZone $timezone): array
    {
        $exams = [];
        foreach ($this->entries() as $entry) {
            if ($entry['student'] !== $studentName) {
                continue;
            }

            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $entry['date'], $timezone);
            if (false === $date) {
                continue;
            }

            $exams[] = new Exam(
                subject: $entry['subject'],
                type: '',
                name: '',
                text: $entry['topic'],
                date: $date,
                start: '',
                end: '',
                manual: true,
                id: $entry['id'],
            );
        }

        return $exams;
    }

    public function add(string $student, string $subject, string $topic, \DateTimeImmutable $date): void
    {
        $entries = $this->entries();
        $entries[] = [
            'id' => bin2hex(random_bytes(6)),
            'student' => $student,
            'subject' => $subject,
            'topic' => $topic,
            'date' => $date->format('Y-m-d'),
        ];

        $this->save($entries);
    }

    /**
     * One stored entry by id, or null if there is none (deleted meanwhile).
     *
     * @return array{id: string, student: string, subject: string, topic: string, date: string}|null
     */
    public function find(string $id): ?array
    {
        foreach ($this->entries() as $entry) {
            if ($entry['id'] === $id) {
                return $entry;
            }
        }

        return null;
    }

    /** Replaces an entry's fields, keeping its id. Unknown ids are ignored. */
    public function update(string $id, string $student, string $subject, string $topic, \DateTimeImmutable $date): void
    {
        $entries = $this->entries();
        foreach ($entries as $index => $entry) {
            if ($entry['id'] === $id) {
                $entries[$index] = [
                    'id' => $id,
                    'student' => $student,
                    'subject' => $subject,
                    'topic' => $topic,
                    'date' => $date->format('Y-m-d'),
                ];
            }
        }

        $this->save($entries);
    }

    public function remove(string $id): void
    {
        $this->save(array_values(array_filter(
            $this->entries(),
            static fn (array $entry): bool => $entry['id'] !== $id,
        )));
    }

    /** @return list<array{id: string, student: string, subject: string, topic: string, date: string}> */
    private function entries(): array
    {
        if (null !== $this->entries) {
            return $this->entries;
        }

        if (!is_readable($this->file)) {
            return $this->entries = [];
        }

        $parsed = Yaml::parseFile($this->file);
        $rows = \is_array($parsed) ? ($parsed['exams'] ?? []) : [];

        $entries = [];
        foreach (\is_array($rows) ? $rows : [] as $row) {
            if (!\is_array($row) || !isset($row['id'], $row['student'], $row['subject'], $row['date'])) {
                continue;
            }
            $entries[] = [
                'id' => (string) $row['id'],
                'student' => (string) $row['student'],
                'subject' => (string) $row['subject'],
                'topic' => (string) ($row['topic'] ?? ''),
                'date' => (string) $row['date'],
            ];
        }

        return $this->entries = $entries;
    }

    /** @param list<array{id: string, student: string, subject: string, topic: string, date: string}> $entries */
    private function save(array $entries): void
    {
        $dir = \dirname($this->file);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new UntisException(sprintf('Could not create %s.', $dir));
        }

        $yaml = "# Exams entered by hand on the dashboard. Not synced to WebUntis;\n"
            ."# past exams are kept for the past-exams tab until deleted by hand.\n"
            .Yaml::dump(['exams' => $entries], 3);

        if (false === file_put_contents($this->file, $yaml, \LOCK_EX)) {
            throw new UntisException(sprintf('Could not write %s.', $this->file));
        }

        $this->entries = $entries;
    }
}
