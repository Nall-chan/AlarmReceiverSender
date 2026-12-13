<?php

declare(strict_types=1);

namespace SIADC09;

/**
 * Ein Ereignis aus der Nutzlast eines Rahmens (SIA-DCS oder ADM-CID).
 */
class Event
{
    /** Kennzeichen SIA-DCS: neues Ereignis. */
    public const QualifierNew = 'N';
    /** Kennzeichen SIA-DCS: altes (nachgemeldetes) Ereignis. */
    public const QualifierOld = 'O';
    /** Kennzeichen Contact ID: neues Ereignis oder Unscharf. */
    public const CidNew = '1';
    /** Kennzeichen Contact ID: Rückstellung oder Scharf. */
    public const CidRestore = '3';
    /** Kennzeichen Contact ID: Zustand besteht weiterhin. */
    public const CidStatus = '6';
    /** Kennzeichen VdS 2465: ausgelöst, ein, scharf. */
    public const VdsNew = 'N';
    /** Kennzeichen VdS 2465: zurückgesetzt, aus, unscharf (Bit 7 der Meldungsart). */
    public const VdsRestore = 'R';

    private const CidPattern = '/^(\d)([0-9A-F]{3})\s([0-9A-F]{2})\s([0-9A-F]{3})$/';

    /** Format der Nutzlast, siehe MessageType (SiaDcs oder AdmCid). */
    public string $Format = '';

    /** Ereigniscode: zwei Buchstaben (SIA-DCS), drei Zeichen (Contact ID) oder die Meldungsart ohne Bit 7 als zwei Hex-Zeichen (VdS 2465). */
    public string $Code = '';

    /** Kennzeichen: N/O bei SIA-DCS, 1/3/6 bei Contact ID. */
    public string $Qualifier = '';

    /** Bereich (SIA-DCS: Wert von `ri`, Contact ID: Gruppe), leer wenn nicht gemeldet. */
    public string $Area = '';

    /** Zone, Melder oder Benutzer (Nummer hinter dem Code), leer wenn nicht gemeldet. */
    public string $Zone = '';

    /** Freitext zwischen `^…^` (nur SIA-DCS). */
    public string $Text = '';

    /** Zeichen hinter der Nummer, die nicht zum Freitext gehören (nur SIA-DCS). */
    public string $Extra = '';

    /** Zusätze vor dem Ereignis (nur SIA-DCS), z. B. `['ri' => '1', 'ti' => '12:30', 'id' => '5']`. */
    public array $Modifiers = [];

    /**
     * Zerlegt eine SIA-DCS-Nutzlast (ohne Kontonummer) in ihre Ereignisse.
     *
     * @return Event[]
     *
     * @throws FrameFormatException wenn kein Ereigniscode enthalten ist
     */
    public static function parseSiaDcs(string $Data): array
    {
        $Qualifier = self::QualifierNew;
        if (preg_match('/^([NO])(?=\/|[a-z]{2}|[A-Z]{2})/', $Data, $Parts)) {
            $Qualifier = $Parts[1];
            $Data = substr($Data, 1);
        }
        $Events = [];
        $Modifiers = [];
        $Offset = 0;
        $Length = strlen($Data);
        while ($Offset < $Length) {
            if ($Data[$Offset] === '/') {
                $Offset++;
                continue;
            }
            if (preg_match('/\G([a-z]{2})([^\/A-Z\^]*)/', $Data, $Parts, 0, $Offset)) {
                $Modifiers[$Parts[1]] = $Parts[2];
                $Offset += strlen($Parts[0]);
                continue;
            }
            if (preg_match('/\G([A-Z]{2})(\d*)([^\/\^]*)(?:\^([^\^]*)\^)?/', $Data, $Parts, 0, $Offset)) {
                $Event = new self();
                $Event->Format = MessageType::SiaDcs;
                $Event->Qualifier = $Qualifier;
                $Event->Code = $Parts[1];
                $Event->Zone = $Parts[2];
                $Event->Extra = $Parts[3];
                $Event->Text = trim($Parts[4] ?? '');
                $Event->Area = $Modifiers['ri'] ?? '';
                $Event->Modifiers = $Modifiers;
                $Events[] = $Event;
                $Offset += strlen($Parts[0]);
                continue;
            }
            throw new FrameFormatException('Unexpected content in SIA-DCS data');
        }
        if (count($Events) === 0) {
            throw new FrameFormatException('No event code in SIA-DCS data');
        }
        return $Events;
    }

    /**
     * Zerlegt eine Contact-ID-Nutzlast (ohne Kontonummer), z. B. `1110 00 129`.
     *
     * @throws FrameFormatException wenn der Aufbau nicht passt
     */
    public static function parseAdmCid(string $Data): self
    {
        if (!preg_match(self::CidPattern, strtoupper(trim($Data)), $Parts)) {
            throw new FrameFormatException('Invalid ADM-CID data');
        }
        $Event = new self();
        $Event->Format = MessageType::AdmCid;
        $Event->Qualifier = $Parts[1];
        $Event->Code = $Parts[2];
        $Event->Area = $Parts[3];
        $Event->Zone = $Parts[4];
        return $Event;
    }
}
