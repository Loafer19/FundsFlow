<?php

namespace App\Support;

/**
 * Resolve a receipt date when the year may be missing or guessed by the model.
 */
final class ReceiptDate
{
    /**
     * When the model does not say whether the year was printed, dates this far
     * before today are treated as a guessed year and snapped to the nearest
     * non-future occurrence of that month and day.
     */
    public const FAR_PAST_DAYS = 300;

    /**
     * @param mixed $at YYYY-MM-DD from the model
     * @param string $today The user's today (YYYY-MM-DD) in their timezone
     * @param mixed $hasYear true when the year was explicitly written on the receipt or in the caption
     */
    public static function normalize(mixed $at, string $today, mixed $hasYear = null): ?string
    {
        if (!PeriodRange::isStorableDate($at)) {
            return null;
        }

        if (!PeriodRange::isDate($today)) {
            return $at;
        }

        if (self::isTrue($hasYear)) {
            return $at;
        }

        $snap = self::isFalse($hasYear)
            || $at > $today
            || self::daysBetween($at, $today) > self::FAR_PAST_DAYS;

        if (!$snap) {
            return $at;
        }

        return self::nearestNonFuture($at, $today) ?? $at;
    }

    /**
     * The closest occurrence of $at's month and day that is on or before $today.
     */
    public static function nearestNonFuture(string $at, string $today): ?string
    {
        $month = (int) substr($at, 5, 2);
        $day = (int) substr($at, 8, 2);
        $year = (int) substr($today, 0, 4);
        $candidate = self::onDay($year, $month, $day);

        if ($candidate === null) {
            return null;
        }

        if ($candidate > $today) {
            $candidate = self::onDay($year - 1, $month, $day);
        }

        return PeriodRange::isStorableDate($candidate) ? $candidate : null;
    }

    private static function onDay(int $year, int $month, int $day): ?string
    {
        if ($month === 2 && $day === 29 && !checkdate(2, 29, $year)) {
            $day = 28;
        }

        if (!checkdate($month, $day, $year)) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }

    private static function daysBetween(string $from, string $to): int
    {
        return (int) (new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days;
    }

    private static function isTrue(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 'true';
    }

    private static function isFalse(mixed $value): bool
    {
        return $value === false || $value === 0 || $value === '0' || $value === 'false';
    }
}
