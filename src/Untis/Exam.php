<?php

declare(strict_types=1);

namespace App\Untis;

/**
 * One upcoming exam for a student. Only exams still ahead of today are
 * fetched, so everything that reaches the dashboard is still to come.
 *
 * Either read from WebUntis (entered by a teacher) or entered by hand on the
 * dashboard (ManualExamStore) - `manual` tells them apart, and only a manual
 * one has an `id`, which is the store's own, not a WebUntis id.
 */
final class Exam
{
    /**
     * @param list<string> $teachers
     * @param list<string> $rooms
     */
    public function __construct(
        public readonly string $subject,
        public readonly string $type,
        public readonly string $name,
        public readonly string $text,
        public readonly \DateTimeImmutable $date,
        public readonly string $start,
        public readonly string $end,
        public readonly array $teachers = [],
        public readonly array $rooms = [],
        public readonly bool $manual = false,
        public readonly ?string $id = null,
    ) {
    }
}
