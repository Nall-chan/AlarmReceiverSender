<?php

declare(strict_types=1);

namespace SIADC09;

/**
 * Baut DC-09-Rahmen: Meldungen einer Zentrale und die Antworten des Empfängers.
 * Alle Rahmen werden mit LF am Anfang und CR am Ende geliefert.
 */
class FrameBuilder
{
    /**
     * Baut eine Meldung (SIA-DCS, ADM-CID oder Lebenszeichen).
     *
     * @param string   $Type         Typ, siehe MessageType
     * @param int      $Sequence     Sequenznummer 0 bis 9999
     * @param string   $Account      Kontonummer (3 bis 16 Hex-Zeichen)
     * @param string   $Data         Nutzlast ohne Kontonummer, z. B. `Nri1/CL501` oder `1110 00 129`
     * @param string   $KeyBytes     Bytes des AES-Schlüssels, leer für unverschlüsselt
     * @param string   $Receiver     Nummer des Empfängers ohne `R`, leer zum Weglassen
     * @param string   $Line         Nummer der Linie ohne `L`
     * @param null|int $Time         Zeitstempel (Unix-Zeit). null: ohne Zeitstempel, bei Verschlüsselung aktuelle Zeit
     * @param array    $ExtendedData Zusatzdaten als Liste aus `['Id' => 'M', 'Value' => '…']`
     *
     * @throws ProtocolException bei ungültigen Angaben
     */
    public static function event(string $Type, int $Sequence, string $Account, string $Data, string $KeyBytes = '', string $Receiver = '', string $Line = '0', ?int $Time = null, array $ExtendedData = []): string
    {
        if (!in_array($Type, MessageType::Events, true)) {
            throw new ProtocolException('Invalid message type');
        }
        if (($Sequence < 0) || ($Sequence > 9999)) {
            throw new ProtocolException('Sequence must be between 0 and 9999');
        }
        if (preg_match('/[\[\]\r\n]/', $Data)) {
            throw new ProtocolException('Data contains invalid characters');
        }
        $Account = Account::normalizeId($Account);
        $Content = (($Type === MessageType::Supervision) && ($Data === '')) ? '' : '#' . $Account . '|' . $Data;
        $Content .= ']';
        foreach ($ExtendedData as $Item) {
            $Content .= '[' . $Item['Id'] . $Item['Value'] . ']';
        }
        if (($Time === null) && ($KeyBytes !== '')) {
            $Time = time();
        }
        if ($Time !== null) {
            $Content .= Timestamp::format($Time);
        }
        return self::frame($Type, sprintf('%04d', $Sequence), $Receiver, $Line, '#' . $Account, $Content, $KeyBytes);
    }

    /**
     * Baut die positive Quittung zu einer Meldung. Bei verschlüsselten Meldungen wird die Quittung verschlüsselt.
     *
     * @param Frame  $Frame    die quittierte Meldung
     * @param string $KeyBytes Bytes des AES-Schlüssels des Kontos
     * @param int    $Now      aktuelle Zeit (Unix-Zeit)
     */
    public static function ack(Frame $Frame, string $KeyBytes, int $Now): string
    {
        return self::response(MessageType::Ack, $Frame, $KeyBytes, $Now);
    }

    /**
     * Baut die Antwort „Meldung nicht verstanden“ (z. B. unbekanntes Konto oder unbekannter Code).
     * Ohne Schlüssel wird die Antwort unverschlüsselt gesendet.
     *
     * @param Frame  $Frame    die abgewiesene Meldung
     * @param string $KeyBytes Bytes des AES-Schlüssels des Kontos, leer für unverschlüsselt
     * @param int    $Now      aktuelle Zeit (Unix-Zeit)
     */
    public static function duh(Frame $Frame, string $KeyBytes, int $Now): string
    {
        return self::response(MessageType::Duh, $Frame, $KeyBytes, $Now);
    }

    /**
     * Baut die Ablehnung wegen falscher Uhrzeit. Sie enthält die aktuelle Zeit des Empfängers
     * und wird nie verschlüsselt.
     *
     * @param int $Now aktuelle Zeit (Unix-Zeit)
     */
    public static function nak(int $Now): string
    {
        return self::wrap('"' . MessageType::Nak . '"0000R0L0A0[]' . Timestamp::format($Now));
    }

    /**
     * Setzt Prüfsumme und Länge vor den Rahmen und rahmt ihn mit LF und CR ein.
     */
    public static function wrap(string $Body): string
    {
        return "\n" . Crc16::hex($Body) . sprintf('%04X', strlen($Body)) . $Body . "\r";
    }

    private static function response(string $Type, Frame $Frame, string $KeyBytes, int $Now): string
    {
        $Encrypt = $Frame->Encrypted && ($KeyBytes !== '');
        $Content = ']' . ($Encrypt ? Timestamp::format($Now) : '');
        $Account = ($Frame->Account === '') ? '' : '#' . $Frame->Account;
        return self::frame($Type, $Frame->Sequence, $Frame->Receiver, $Frame->Line, $Account, $Content, $Encrypt ? $KeyBytes : '');
    }

    private static function frame(string $Type, string $Sequence, string $Receiver, string $Line, string $Account, string $Content, string $KeyBytes): string
    {
        $Body = '"' . (($KeyBytes !== '') ? '*' : '') . $Type . '"' . $Sequence;
        if ($Receiver !== '') {
            $Body .= 'R' . $Receiver;
        }
        $Body .= 'L' . $Line . $Account . '[';
        $Body .= ($KeyBytes !== '') ? Crypto::encrypt(Crypto::pad($Content), $KeyBytes) : $Content;
        return self::wrap($Body);
    }
}
