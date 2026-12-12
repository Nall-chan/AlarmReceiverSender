<?php

declare(strict_types=1);

/**
 * Text, den die Alarmzentrale selbst zu einer Meldung mitsendet.
 *
 * @author        Michael Tröger <nall4chan@gmail.com>
 * @copyright     2026 Michael Tröger
 * @license       Custom Non-Commercial Share-Alike License (see LICENSE)
 *
 * @version       0.01
 */

namespace SIADC09;

/**
 * Liest den Meldetext der Alarmzentrale aus den Zusatzdaten einer Meldung.
 */
class PanelText
{
    /** Kennbuchstabe der Zusatzdaten mit dem Alarmtext (Annahme aus DC-09, nicht mit einem Gerät geprüft) */
    public const IdAlarmText = 'I';
    /** Kennbuchstabe, unter dem manche Übertragungsgeräte Gerätetyp, Firmware und Meldetext senden */
    public const IdDeviceText = 'Z';
    /** Kennbuchstabe der Zusatzdaten zur Verifikation, z. B. der Link zu einem Bild oder Video (Annahme aus DC-09, nicht mit einem Gerät geprüft) */
    public const IdVerification = 'V';

    /**
     * Liefert die Zusatzdaten zur Verifikation (V) oder einen leeren Text.
     *
     * @param array $ExtendedData Liste mit Einträgen ['Id' => Kennbuchstabe, 'Value' => Wert]
     */
    public static function verification(array $ExtendedData): string
    {
        foreach ($ExtendedData as $Item) {
            if (($Item['Id'] ?? '') === self::IdVerification) {
                return trim((string) ($Item['Value'] ?? ''));
            }
        }
        return '';
    }

    /**
     * Liefert den Meldetext aus den Zusatzdaten oder einen leeren Text.
     *
     * Beispiel aus einem Mitschnitt: [ZTyp Firmware;;;;Überfall], der Meldetext steht nach dem letzten Semikolon.
     *
     * @param array $ExtendedData Liste mit Einträgen ['Id' => Kennbuchstabe, 'Value' => Wert]
     */
    public static function fromExtendedData(array $ExtendedData): string
    {
        foreach ($ExtendedData as $Item) {
            if (($Item['Id'] ?? '') === self::IdAlarmText) {
                return trim((string) ($Item['Value'] ?? ''));
            }
        }
        foreach ($ExtendedData as $Item) {
            $Value = (string) ($Item['Value'] ?? '');
            if ((($Item['Id'] ?? '') === self::IdDeviceText) && str_contains($Value, ';')) {
                return trim(substr($Value, strrpos($Value, ';') + 1));
            }
        }
        return '';
    }
}
