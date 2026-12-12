<?php

declare(strict_types=1);

namespace SIADC09;

/**
 * Zeitstempel eines DC-09-Rahmens: `_HH:MM:SS,MM-DD-YYYY`, immer UTC.
 */
class Timestamp
{
    /** Zulässige Abweichung in die Vergangenheit in Sekunden (wie pysiaalarm). */
    public const DefaultWindowPast = 40;
    /** Zulässige Abweichung in die Zukunft in Sekunden (wie pysiaalarm). */
    public const DefaultWindowFuture = 20;

    private const Pattern = '/^(\d{2}):(\d{2}):(\d{2}),(\d{2})-(\d{2})-(\d{4})$/';

    /**
     * Liest einen Zeitstempel (mit oder ohne führenden Unterstrich) und liefert die Unix-Zeit.
     * Liefert null, wenn der Text kein gültiger Zeitstempel ist.
     */
    public static function parse(string $Text): ?int
    {
        if (!preg_match(self::Pattern, ltrim($Text, '_'), $Parts)) {
            return null;
        }
        [$Hour, $Minute, $Second, $Month, $Day, $Year] = array_map('intval', array_slice($Parts, 1));
        if (($Hour > 23) || ($Minute > 59) || ($Second > 59) || !checkdate($Month, $Day, $Year)) {
            return null;
        }
        return gmmktime($Hour, $Minute, $Second, $Month, $Day, $Year);
    }

    /**
     * Liefert den Zeitstempel mit führendem Unterstrich.
     */
    public static function format(int $Time): string
    {
        return gmdate('_H:i:s,m-d-Y', $Time);
    }

    /**
     * Prüft, ob der Zeitstempel im erlaubten Fenster um die aktuelle Zeit liegt.
     *
     * @param int $Time       Zeitstempel der Meldung (Unix-Zeit)
     * @param int $Now        aktuelle Zeit (Unix-Zeit)
     * @param int $WindowPast erlaubte Sekunden in die Vergangenheit
     * @param int $WindowFuture erlaubte Sekunden in die Zukunft
     */
    public static function inWindow(int $Time, int $Now, int $WindowPast = self::DefaultWindowPast, int $WindowFuture = self::DefaultWindowFuture): bool
    {
        return ($Time >= $Now - $WindowPast) && ($Time <= $Now + $WindowFuture);
    }
}
