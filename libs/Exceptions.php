<?php

declare(strict_types=1);

namespace SIADC09;

/**
 * Basisklasse aller Fehler der Protokoll-Bibliothek.
 */
class ProtocolException extends \RuntimeException
{
}

/**
 * Die Daten entsprechen nicht dem Aufbau eines DC-09-Rahmens oder der Nutzlast.
 */
class FrameFormatException extends ProtocolException
{
}

/**
 * Der verschlüsselte Teil ließ sich nicht entschlüsseln (fehlender oder falscher Schlüssel, defekte Daten).
 */
class DecryptException extends ProtocolException
{
}

/**
 * Ungültige Angaben zu einem Konto (Kontonummer oder Schlüssel).
 */
class AccountException extends ProtocolException
{
}
