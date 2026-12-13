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
}

/**
 * Protokollkennung (PK) eines Telegramms.
 */
class VdsPk
{
    /** VdS 2465 in der Fassung bis S2 (Sätze nach Teil 1). */
    public const Legacy = 1;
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
    public const TestMessage = 0x40;
    public const TestAcknowledge = 0x41;
    public const DateTime = 0x50;
    public const Manufacturer = 0x51;
    public const Text = 0x54;
    public const IdentNumber = 0x56;
    /** Gerätemerkmale (z. B. MAC-Adresse, IMEI). */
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
}
