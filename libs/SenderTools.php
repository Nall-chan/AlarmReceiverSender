<?php

declare(strict_types=1);

namespace SIADC09;

/**
 * Gemeinsame Hilfsfunktionen der Sender (DC09 Sender, VdS 2465 Sender), ohne Abhängigkeit zu einer Instanz.
 */
class SenderTools
{
    /**
     * Liefert die Sekunden bis zur nächsten zyklischen Testmeldung.
     * Das Raster beginnt jeden Tag zur Startzeit neu: Startzeit, Startzeit + Abstand, Startzeit + 2 × Abstand …
     *
     * @param int $Interval     Abstand in Sekunden (größer 0)
     * @param int $StartSeconds Startzeit als Sekunden seit Mitternacht (Ortszeit)
     * @param int $Now          aktueller Zeitpunkt (Unix-Zeit)
     */
    public static function nextTestDelay(int $Interval, int $StartSeconds, int $Now): int
    {
        $StartSeconds = max(0, min(86399, $StartSeconds));
        $Hour = intdiv($StartSeconds, 3600);
        $Minute = intdiv($StartSeconds % 3600, 60);
        $Second = $StartSeconds % 60;
        // Letzte Startzeit, die nicht in der Zukunft liegt (heute oder gestern), und die darauf folgende.
        // mktime rechnet in Ortszeit, die Umstellung der Sommerzeit ist damit berücksichtigt.
        $Anchor = mktime($Hour, $Minute, $Second, (int) date('n', $Now), (int) date('j', $Now), (int) date('Y', $Now));
        $Offset = 0;
        if ($Anchor > $Now) {
            $Offset = -1;
            $Anchor = mktime($Hour, $Minute, $Second, (int) date('n', $Now), (int) date('j', $Now) - 1, (int) date('Y', $Now));
        }
        $NextAnchor = mktime($Hour, $Minute, $Second, (int) date('n', $Now), (int) date('j', $Now) + $Offset + 1, (int) date('Y', $Now));
        $Next = $Anchor + (intdiv($Now - $Anchor, $Interval) + 1) * $Interval;
        return max(1, min($Next, $NextAnchor) - $Now);
    }

    /**
     * Liefert die Sekunden seit Mitternacht zu einer Uhrzeit im Format von SelectTime (JSON mit hour, minute, second).
     */
    public static function startSeconds(string $Time): int
    {
        $Start = json_decode($Time, true);
        return is_array($Start) ? ((int) ($Start['hour'] ?? 0) * 3600 + (int) ($Start['minute'] ?? 0) * 60 + (int) ($Start['second'] ?? 0)) : 0;
    }

    /**
     * Vergleicht den Wert einer Variable mit dem Vergleichswert eines Auslösers.
     *
     * @param int $VariableType Variablentyp (0 Boolean, 1 Integer, 2 Float, 3 String)
     */
    public static function matches(mixed $Value, mixed $Target, int $VariableType): bool
    {
        if (($Value === null) || is_array($Value) || is_array($Target)) {
            return false;
        }
        switch ($VariableType) {
            case 0:
                return (bool) $Value === (bool) $Target;
            case 1:
                return is_numeric($Value) && is_numeric($Target) && ((int) $Value === (int) $Target);
            case 2:
                return is_numeric($Value) && is_numeric($Target) && (abs((float) $Value - (float) $Target) < 0.000001);
        }
        return (string) $Value === (string) $Target;
    }

    /**
     * Liefert die Variablen, die eine Bedingung (Format von SelectCondition) verwendet.
     *
     * @return int[]
     */
    public static function conditionVariables(string $Condition): array
    {
        $Variables = [];
        $List = json_decode($Condition, true);
        foreach (is_array($List) ? $List : [] as $Entry) {
            foreach ($Entry['rules']['variable'] ?? [] as $Rule) {
                $Variables[] = (int) ($Rule['variableID'] ?? 0);
                if ((int) ($Rule['type'] ?? 0) === 1) {
                    // Vergleich mit dem Wert einer anderen Variable
                    $Variables[] = (int) ($Rule['value'] ?? 0);
                }
            }
        }
        return array_values(array_unique(array_filter($Variables, fn (int $VariableID): bool => $VariableID >= 10000)));
    }

    /**
     * Bringt den Wert der Spalte „Bedingung“ (SelectCondition) in JSON-Text; leer bedeutet „keine Bedingung“.
     */
    public static function normalizeCondition(mixed $Condition): string
    {
        if (is_array($Condition)) {
            $Condition = json_encode($Condition);
        }
        $List = json_decode((string) $Condition, true);
        return (is_array($List) && (count($List) > 0)) ? (string) $Condition : '';
    }

    /**
     * Sortiert eine Codeliste (Code => übersetzter Text) nach dem Text und liefert sie als Liste mit `Code` und `Text`.
     * Umlaute zählen wie ihre Grundbuchstaben, bei gleichem Text entscheidet der Code.
     *
     * @param array<string, string> $Codes
     */
    public static function sortCodes(array $Codes): array
    {
        $Rows = [];
        foreach ($Codes as $Code => $Text) {
            $Rows[] = [(string) $Code, $Text, mb_strtolower(strtr($Text, ['Ä' => 'A', 'Ö' => 'O', 'Ü' => 'U', 'ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'ß' => 'ss']))];
        }
        usort($Rows, fn (array $A, array $B): int => (($A[2] <=> $B[2]) !== 0) ? ($A[2] <=> $B[2]) : strcmp($A[0], $B[0]));
        return array_map(fn (array $Row): array => ['Code' => $Row[0], 'Text' => $Row[1]], $Rows);
    }
}
