<?php

declare(strict_types=1);

namespace SIADC09;

/**
 * Informationskennung (IK) eines Telegramms nach VdS 2465.
 */
class VdsIk
{
    /** Verbindungsaufbau, sendet die Empfangsstelle als Erstes. */
    public const Connect = 1;
    /** Antwort des Geräts auf den Verbindungsaufbau. */
    public const ConnectResponse = 2;
    /** Abfrage ohne Nutzdaten (Poll) bzw. Antwort „nichts zu senden“. */
    public const Poll = 3;
    /** Telegramm mit Nutzdaten (Sätzen). */
    public const Data = 4;
    /** Die Gegenseite kennt die Informationskennung nicht. */
    public const UnknownIk = 5;
    /** Die Gegenseite kennt die Protokollkennung nicht. */
    public const UnknownPk = 6;
    /** Das Gerät möchte außerhalb des Polls abgefragt werden. */
    public const ServiceRequest = 7;
    /** Schlüsselwechsel (nur VdS-SecurIP) */
    public const KeyExchange = 8;
}

/**
 * Protokollkennung (PK) eines Telegramms.
 */
class VdsPk
{
    /** VdS 2465 in der Fassung bis S2 (Sätze nach Teil 1). */
    public const Legacy = 1;
    /** VdS-SecurIP: Rahmen nach VdS 2465-2, Sätze nach VdS 2465-3 */
    public const SecurIp = 3;
}

/**
 * Satztypen nach VdS 2465 Teil 1, soweit die Bibliothek sie kennt.
 */
class VdsRecordType
{
    public const Priority = 0x01;
    /** Meldung mit Quittungsanforderung. */
    public const Message = 0x02;
    /** Quittung auf eine Meldung. */
    public const Acknowledge = 0x03;
    /** Meldung ohne Quittungsanforderung. */
    public const MessageNoAck = 0x04;
    public const Query = 0x10;
    public const Error = 0x11;
    public const Status = 0x20;
    /** Blockstatus des alten Stands (Teil 1) */
    public const BlockStatusLegacy = 0x24;
    /** Blockstatus nach VdS 2465-3: Zustände der Ein- und Ausgänge und der Störungen als Liste */
    public const BlockStatus = 0x26;
    public const TestMessage = 0x40;
    public const TestAcknowledge = 0x41;
    public const DateTime = 0x50;
    public const Manufacturer = 0x51;
    public const Text = 0x54;
    public const IdentNumber = 0x56;
    /** Gerätemerkmale (z. B. MAC-Adresse, IMEI). */
    /** Geräteidentifikation (VdS-SecurIP): GMA-Nummer, Seriennummer, Hersteller, Gerätetyp, Firmware */
    public const DeviceId = 0x57;
    public const Uuid = 0x58;
    public const Features = 0x59;
    /** Status des Übertragungswegs: erstes Byte 00H in Ordnung, 08H Ausfall, weitere Werte je nach Gerät */
    public const PathStatus = 0x60;
    public const TransportService = 0x61;
    /** Die Verbindung wird nicht mehr benötigt. */
    public const Disconnect = 0xFF;
}

/**
 * Adresserweiterung eines Meldungssatzes.
 */
class VdsAddressExtension
{
    public const Input = 0x01;
    public const Output = 0x02;
    /** Störung/Status (VdS-SecurIP), u. a. Testmeldung mit Meldungsart 02H */
    public const Status = 0x10;
}

/**
 * Verschlüsselungsart im Rahmen von VdS-SecurIP (auch Kenner für die Länge des SESSION_KEY).
 */
class VdsEncryption
{
    public const None = 0;
    public const Aes128 = 1;
    public const Aes256 = 2;
}

/**
 * Kennungen des Schlüsselwechsels (IK 08H) von VdS-SecurIP.
 */
class VdsKeyControl
{
    public const MasterKeySend = 0x13;
    public const MasterKeyConfirm = 0x14;
    public const MasterKeyRequest = 0x15;
    public const SessionKeySend = 0x23;
    public const SessionKeyConfirm = 0x24;
    public const SessionKeyRequest = 0x25;
}

/**
 * Rückmeldecodes der Quittung (Satz 03H) von VdS-SecurIP.
 */
class VdsAckCode
{
    public const Positive = 0x00;
    public const UnknownError = 0x01;
    /** Nicht erfüllbar, z. B. ein Schaltbefehl */
    public const NotPossible = 0x02;
    public const Negative = 0x03;
    public const UnknownAddress = 0x10;
    public const FunctionNotPossible = 0x18;
    public const OutOfRange = 0x20;
}
