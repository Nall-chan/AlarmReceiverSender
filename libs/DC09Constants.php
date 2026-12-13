<?php

declare(strict_types=1);

/**
 * Konstanten der Module der Library SIA DC-09.
 *
 * @author        Michael Tröger <nall4chan@gmail.com>
 * @copyright     2026 Michael Tröger
 * @license       Custom Non-Commercial Share-Alike License (see LICENSE)
 *
 * @version       0.01
 */

namespace SIADC09;

/**
 * GUIDs der Module und des Datenflusses.
 */
class GUID
{
    /** Modul DC09 Receiver */
    public const Receiver = '{73F91B7E-600E-42F5-9660-A164A93CFB85}';
    /** Modul Alarm Panel Configurator */
    public const Configurator = '{5E0EA399-4F55-429F-811B-B85AD3A53F3F}';
    /** Modul Alarm Panel */
    public const AlarmPanel = '{30C6F8B8-1772-478A-BCB6-D7345D30EA3D}';
    /** Modul DC09 Sender */
    public const Sender = '{DC4672D7-CDF0-4579-AFED-A47F897A7831}';
    /** Modul VdS 2465 Sender */
    public const VdsSender = '{529F64E9-80B5-481D-B71A-5DDB81A3A8E9}';
    /** Modul VdS 2465 Receiver */
    public const VdsReceiver = '{6C5F4FA6-7B7A-4553-AF25-50ED57D92D26}';
    /** Datenfluss Receiver → Kinder (ausgewertete Meldung) */
    public const ToChildren = '{3D06594D-EAE0-41A3-AA8E-C3E02A701743}';
    /** Datenfluss Kinder → Receiver (Anfragen) */
    public const ToReceiver = '{834D903F-8E61-405B-A560-63442588F3B4}';
    /** Server Socket */
    public const ServerSocket = '{8062CF2B-600E-41D6-AD4B-1BA66C32D6ED}';
    /** UDP Socket */
    public const UDPSocket = '{82347F20-F541-41E1-AC5B-A636FD3AE2D8}';
    /** Datenfluss UDP Socket → Kind (Erweitert UDP) */
    public const UDPReceive = '{9082C662-7864-D5CA-863F-53999200D897}';
    /** Datenfluss Server Socket → Kind (Erweitert Socket) */
    public const SocketReceive = '{7A1272A4-CBDB-46EF-BFC6-DCF4A53D2FC7}';
    /** Datenfluss Kind → Server Socket oder UDP Socket (Erweitert Socket) */
    public const SocketSend = '{C8792760-65CF-4C53-B5C7-A30FCC84FEFE}';
}

/**
 * Felder der Meldung im Datenfluss zu den Kindern.
 */
class Field
{
    /** Kontonummer (Großbuchstaben) */
    public const Account = 'Account';
    /** Typ der Meldung, siehe MessageType (SIA-DCS, ADM-CID oder NULL) */
    public const Type = 'Type';
    /** Sequenznummer (vier Ziffern) */
    public const Sequence = 'Sequence';
    /** Nummer des Empfängers aus der Meldung, leer wenn nicht enthalten */
    public const Receiver = 'Receiver';
    /** Nummer der Linie aus der Meldung */
    public const Line = 'Line';
    /** Die Meldung war verschlüsselt */
    public const Encrypted = 'Encrypted';
    /** Zeitstempel der Zentrale (Unix-Zeit), 0 wenn nicht enthalten */
    public const Timestamp = 'Timestamp';
    /** Zeit des Empfangs (Unix-Zeit) */
    public const Received = 'Received';
    /** Nutzlast ohne Kontonummer */
    public const Data = 'Data';
    /** Zusatzdaten als Liste aus ['Id' => …, 'Value' => …] */
    public const ExtendedData = 'ExtendedData';
    /** Ereignisse als Liste, Schlüssel wie die Eigenschaften von Event */
    public const Events = 'Events';
    /** Adresse des Absenders */
    public const ClientIP = 'ClientIP';
    /** Wahr in der ersten Meldung einer neuen Verbindung (nur VdS 2465) */
    public const Connected = 'Connected';
    /** Zustände von Schaltausgängen (nur VdS 2465): Liste mit Number und On */
    public const Outputs = 'Outputs';
    /** Ausgelöste Meldelinien aus einem Blockstatus (nur VdS 2465): Liste der Nummern; fehlt ohne Blockstatus */
    public const Lines = 'Lines';
    /** Anstehende Störungen aus einem Blockstatus (nur VdS 2465): Liste der Nummern (2 Akku, 3 Netz); fehlt ohne Blockstatus */
    public const Faults = 'Faults';
    public const OutputNumber = 'Number';
    public const OutputOn = 'On';
}

/**
 * Funktionen der Anfragen an den Receiver.
 */
class ReceiverFunction
{
    /** Liste der eingerichteten und der gesehenen Konten */
    public const GetAccounts = 'GetAccounts';
    /** Schaltausgang des Geräts schalten (nur VdS 2465): Account, Number, State; Antwort Success und Error (übersetzt) */
    public const SwitchOutput = 'SwitchOutput';
    /** Zustand von Schaltausgängen abfragen (nur VdS 2465): Account, Numbers; die Zustände kommen als Meldung mit dem Feld Outputs */
    public const QueryOutputs = 'QueryOutputs';
    /** Felder der Anfragen und Antworten */
    public const Number = 'Number';
    public const Numbers = 'Numbers';
    public const State = 'State';
    public const Success = 'Success';
    public const Error = 'Error';
}

/**
 * Antwort des Receivers auf Meldungen unbekannter Konten.
 */
class UnknownAccount
{
    /** Mit DUH antworten */
    public const Duh = 0;
    /** Nicht antworten */
    public const Ignore = 1;
}

/**
 * Grenzen des Receivers.
 */
class Limits
{
    /** Höchstzahl gemerkter Konten für den Konfigurator */
    public const MaxSeenAccounts = 100;
}
