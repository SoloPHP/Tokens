<?php

declare(strict_types=1);

namespace Solo\Tokens\Internal;

/** @internal */
final class Time
{
    public static function after(\DateTimeImmutable $moment, int $milliseconds): \DateTimeImmutable
    {
        $interval = new \DateInterval('PT' . intdiv($milliseconds, 1000) . 'S');
        $interval->f = ($milliseconds % 1000) / 1000;

        // Elapsed time, not wall time: a lifetime crossing a DST change must not gain or lose an hour.
        return $moment->setTimezone(new \DateTimeZone('UTC'))->add($interval)->setTimezone($moment->getTimezone());
    }

    /** A Unix time in milliseconds, in the default time zone. */
    public static function fromMilliseconds(int $milliseconds): \DateTimeImmutable
    {
        return self::after(new \DateTimeImmutable('@' . intdiv($milliseconds, 1000)), $milliseconds % 1000)
            ->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }
}
