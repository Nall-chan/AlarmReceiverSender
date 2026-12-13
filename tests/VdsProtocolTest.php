<?php

declare(strict_types=1);

include_once __DIR__ . '/../libs/VdsProtocol.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SIADC09\DecryptException;
use SIADC09\FrameFormatException;
use SIADC09\ProtocolException;
use SIADC09\VdsAddressExtension;
use SIADC09\VdsChecksum;
use SIADC09\VdsCipher;
use SIADC09\VdsDevice;
use SIADC09\VdsFrameS2;
use SIADC09\VdsIk;
use SIADC09\VdsMessage;
use SIADC09\VdsRecord;
use SIADC09\VdsRecordParser;
use SIADC09\VdsRecordType;
use SIADC09\VdsSession;
use SIADC09\VdsSessionResult;

/**
 * Tests der Protokoll-Bibliothek für VdS 2465-S2. Es gibt keine Mitschnitte echter Geräte: Geprüft wird gegen
 * bekannte Prüfwerte (RFC 1071, FIPS 197), die Beispiele der Richtlinie Teil 1 und das simulierte Gerät.
 */
class VdsProtocolTest extends TestCase
{
    private const Key = '0123456789ABCDEF';
    private const KeyNumber = 7;
    private const IdentNumber = '123456';

    public function testChecksum(): void
    {
        // Beispiel aus RFC 1071: Summe DDF2, Prüfsumme 220D
        $this->assertSame(0x220D, VdsChecksum::calculate(hex2bin('0001F203F4F5F6F7')));
        $this->assertSame(0xFFFF, VdsChecksum::calculate(''));
        // Ungerade Länge: Nullbyte am Ende zählt mit
        $this->assertSame(VdsChecksum::calculate("\x12\x34\x56\x00"), VdsChecksum::calculate("\x12\x34\x56"));
        // Übertrag wird unten wieder addiert
        $this->assertSame(0xFFFD, VdsChecksum::calculate("\xFF\xFF\x00\x02"));
    }

    public function testCipher(): void
    {
        // FIPS 197, Anhang C.1: Mit IV aus Nullen ist der erste CBC-Block der ECB-Block.
        $Key = hex2bin('000102030405060708090A0B0C0D0E0F');
        $Plain = hex2bin('00112233445566778899AABBCCDDEEFF');
        $Cipher = VdsCipher::encryptLegacy($Plain, $Key);
        $this->assertSame('69c4e0d86a7b0430d8cdb78070b4c55a', bin2hex($Cipher));
        $this->assertSame($Plain, VdsCipher::decryptLegacy($Cipher, $Key));
        // Zweiter Block hängt vom ersten ab (CBC)
        $Two = VdsCipher::encryptLegacy($Plain . $Plain, $Key);
        $this->assertNotSame(substr($Two, 0, 16), substr($Two, 16));
    }

    public function testCipherRejectsBadInput(): void
    {
        $this->assertFalse(VdsCipher::isValidLegacyKey('short'));
        try {
            VdsCipher::encryptLegacy(str_repeat('A', 16), 'short');
            $this->fail('Key with wrong length accepted');
        } catch (ProtocolException $Exception) {
            $this->assertStringContainsString('16 bytes', $Exception->getMessage());
        }
        $this->expectException(DecryptException::class);
        VdsCipher::decryptLegacy(str_repeat('A', 15), self::Key);
    }

    public function testFramePlain(): void
    {
        // Verbindungsaufbau mit TC 1, von Hand gerechnet: Worte 0001 + 0101 + 0101 = 0203, Prüfsumme FDFC
        $Frame = new VdsFrameS2(VdsIk::Connect, 1, 0, "\x01");
        $Raw = $Frame->build();
        $this->assertSame('0000000e00000001fdfc0000000001010101', bin2hex($Raw));

        $Parsed = VdsFrameS2::parse($Raw);
        $this->assertTrue($Parsed->ChecksumValid);
        $this->assertSame(0, $Parsed->KeyNumber);
        $this->assertSame(1, $Parsed->Tc);
        $this->assertSame(0, $Parsed->Rc);
        $this->assertSame(VdsIk::Connect, $Parsed->Ik);
        $this->assertSame(1, $Parsed->Pk);
        $this->assertSame("\x01", $Parsed->Payload);

        // Abfrage hat 13 Bytes (ungerade Länge), Zähler am oberen Rand
        $Poll = (new VdsFrameS2(VdsIk::Poll, 0xFFFFFFFF, 0x80000000))->build();
        $this->assertSame(4 + 13, strlen($Poll));
        $Parsed = VdsFrameS2::parse($Poll);
        $this->assertTrue($Parsed->ChecksumValid);
        $this->assertSame(0xFFFFFFFF, $Parsed->Tc);
        $this->assertSame(0x80000000, $Parsed->Rc);
        $this->assertSame('', $Parsed->Payload);

        // Unverschlüsselt und aufgefüllt (so sendet eine der offenen Implementierungen) wird ebenfalls gelesen
        $Padded = (new VdsFrameS2(VdsIk::Connect, 1, 0, "\x01"))->build('', true);
        $this->assertSame(4 + 48, strlen($Padded));
        $Parsed = VdsFrameS2::parse($Padded);
        $this->assertTrue($Parsed->ChecksumValid);
        $this->assertSame("\x01", $Parsed->Payload);
    }

    public function testFramesOfRealDevice(): void
    {
        // Mitschnitt eines Übertragungsgeräts (2026-12-13), unverschlüsselt: Antwort auf den Verbindungsaufbau
        // (TC des Verbindungsaufbaus war E4E10B99) und Antwort „nichts zu senden“ auf eine Abfrage.
        $Response = VdsFrameS2::parse(hex2bin('0000000ea90ec2f1a081e4e10b9a02010101'));
        $this->assertTrue($Response->ChecksumValid);
        $this->assertSame(VdsIk::ConnectResponse, $Response->Ik);
        $this->assertSame(0xA90EC2F1, $Response->Tc);
        $this->assertSame(0xE4E10B9A, $Response->Rc);
        $this->assertSame("\x01", $Response->Payload);

        $Poll = VdsFrameS2::parse(hex2bin('0000000da90ec2f5a07ae4e10b9e030100'));
        $this->assertTrue($Poll->ChecksumValid);
        $this->assertSame(VdsIk::Poll, $Poll->Ik);
        $this->assertSame('', $Poll->Payload);
        // Gleicher Inhalt selbst gebaut ergibt dieselben Bytes
        $this->assertSame('0000000da90ec2f5a07ae4e10b9e030100', bin2hex((new VdsFrameS2(VdsIk::Poll, 0xA90EC2F5, 0xE4E10B9E))->build()));
    }

    public function testFrameEncrypted(): void
    {
        $Payload = VdsRecordParser::build([VdsRecord::message(new VdsMessage(0x22, 3, 1, 1)), VdsRecord::identNumber(self::IdentNumber)]);
        $Frame = new VdsFrameS2(VdsIk::Data, 0x11223344, 0x55667788, $Payload, self::KeyNumber);
        $Raw = $Frame->build(self::Key);
        // Kopf im Klartext, Block mindestens 48 Bytes
        $this->assertSame('00070030', bin2hex(substr($Raw, 0, 4)));
        $this->assertSame(4 + 48, strlen($Raw));
        $this->assertSame(self::KeyNumber, VdsFrameS2::keyNumber($Raw));
        // Der Klartext steht nicht im Telegramm
        $this->assertStringNotContainsString($Payload, $Raw);

        $Parsed = VdsFrameS2::parse($Raw, self::Key);
        $this->assertTrue($Parsed->ChecksumValid);
        $this->assertSame(0x11223344, $Parsed->Tc);
        $this->assertSame(0x55667788, $Parsed->Rc);
        $this->assertSame(VdsIk::Data, $Parsed->Ik);
        $this->assertSame($Payload, $Parsed->Payload);

        // Lange Nutzdaten: aufgefüllt auf das nächste Vielfache von 16
        $Long = (new VdsFrameS2(VdsIk::Data, 1, 2, str_repeat("\x00\x54", 20), self::KeyNumber))->build(self::Key);
        $this->assertSame(4 + 64, strlen($Long));
        $this->assertSame(str_repeat("\x00\x54", 20), VdsFrameS2::parse($Long, self::Key)->Payload);
    }

    public function testFrameWithWrongOrMissingKey(): void
    {
        $Raw = (new VdsFrameS2(VdsIk::Poll, 1, 2, '', self::KeyNumber))->build(self::Key);
        // Falscher Schlüssel: kein Fehler beim Entschlüsseln, aber die Prüfsumme passt nicht
        $this->assertFalse(VdsFrameS2::parse($Raw, 'FEDCBA9876543210')->ChecksumValid);
        // Verfälschtes Telegramm
        $Damaged = (new VdsFrameS2(VdsIk::Poll, 1, 2))->build();
        $Damaged[5] = chr(ord($Damaged[5]) ^ 0x01);
        $this->assertFalse(VdsFrameS2::parse($Damaged)->ChecksumValid);
        // Ohne Schlüssel
        $this->expectException(DecryptException::class);
        VdsFrameS2::parse($Raw);
    }

    public function testFrameFormatErrors(): void
    {
        $Raw = (new VdsFrameS2(VdsIk::Data, 1, 2, "\x00\x40"))->build();
        // Längenangabe der Nutzdaten größer als der Block, Prüfsumme dazu passend neu gerechnet
        $Block = substr($Raw, 4);
        $Block[12] = chr(50);
        $Block = substr_replace($Block, pack('n', VdsChecksum::calculate(substr_replace($Block, "\0\0", 4, 2))), 4, 2);
        try {
            VdsFrameS2::parse(substr($Raw, 0, 4) . $Block);
            $this->fail('Payload length beyond the frame accepted');
        } catch (FrameFormatException $Exception) {
            $this->assertStringContainsString('Payload', $Exception->getMessage());
        }
        // Kopf passt nicht zur Länge
        try {
            VdsFrameS2::parse($Raw . 'X');
            $this->fail('Wrong length accepted');
        } catch (FrameFormatException $Exception) {
            $this->assertStringContainsString('Length', $Exception->getMessage());
        }
        $this->expectException(ProtocolException::class);
        (new VdsFrameS2(VdsIk::Data, 1, 2, str_repeat('A', 256)))->build();
    }

    public function testExtract(): void
    {
        $First = (new VdsFrameS2(VdsIk::Poll, 1, 2))->build();
        $Second = (new VdsFrameS2(VdsIk::Data, 2, 3, "\x00\x40", self::KeyNumber))->build(self::Key);
        $Buffer = $First . $Second . substr($First, 0, 9);
        $this->assertSame([$First, $Second], VdsFrameS2::extract($Buffer));
        $this->assertSame(substr($First, 0, 9), $Buffer);
        $Buffer .= substr($First, 9);
        $this->assertSame([$First], VdsFrameS2::extract($Buffer));
        $this->assertSame('', $Buffer);
        // Weniger als der Kopf bleibt liegen
        $Buffer = "\x00\x00\x00";
        $this->assertSame([], VdsFrameS2::extract($Buffer));
        $this->assertSame("\x00\x00\x00", $Buffer);
        // Unmögliche Länge: Fehler und Puffer leer
        $Buffer = "\x00\x00\xFF\xFF" . str_repeat('A', 20);
        try {
            VdsFrameS2::extract($Buffer);
            $this->fail('Invalid length accepted');
        } catch (FrameFormatException $Exception) {
            $this->assertSame('', $Buffer);
        }
    }

    public function testMessageRecord(): void
    {
        // Beispiel der Richtlinie: Gerät 1, Bereich 4, Adresse 3, Adresszusatz 2, Eingang, Meldungsart 21H
        $Record = VdsRecord::message(new VdsMessage(0x21, 3, 4, 1, 2, VdsAddressExtension::Input));
        $this->assertSame(VdsRecordType::Message, $Record->Type);
        $this->assertSame('1403020121', bin2hex($Record->Data));
        $Message = $Record->toMessage();
        $this->assertSame(1, $Message->Device);
        $this->assertSame(4, $Message->Area);
        $this->assertSame(3, $Message->Address);
        $this->assertSame(2, $Message->AddressSuffix);
        $this->assertSame(VdsAddressExtension::Input, $Message->AddressExtension);
        $this->assertSame(0x21, $Message->MessageType);
        $this->assertSame(0x21, $Message->kind());
        $this->assertFalse($Message->isRestore());

        // Quittung: gleicher Inhalt, anderer Typ
        $Ack = VdsRecord::acknowledge($Record);
        $this->assertSame(VdsRecordType::Acknowledge, $Ack->Type);
        $this->assertSame($Record->Data, $Ack->Data);

        // Rückstellung (Bit 7) und Satz ohne Adresserweiterung
        $Restore = (new VdsRecord(VdsRecordType::Message, hex2bin('120500E1')))->toMessage();
        $this->assertTrue($Restore->isRestore());
        $this->assertSame(0x61, $Restore->kind());
        $this->assertSame(0xE1, $Restore->MessageType);
        $this->assertSame(5, $Restore->Address);
        $this->assertSame(2, $Restore->Area);
        $this->assertSame(VdsAddressExtension::Input, $Restore->AddressExtension);

        $this->expectException(FrameFormatException::class);
        (new VdsRecord(VdsRecordType::Message, "\x01\x02"))->toMessage();
    }

    public function testIdentNumberRecord(): void
    {
        // Beispiel der Richtlinie: 12345 => 21 43 F5
        $this->assertSame('2143f5', bin2hex(VdsRecord::identNumber('12345')->Data));
        $this->assertSame('12345', (new VdsRecord(VdsRecordType::IdentNumber, hex2bin('2143F5')))->toIdentNumber());
        foreach (['1', '12', '000518', '123456789012'] as $IdentNumber) {
            $this->assertSame($IdentNumber, VdsRecord::identNumber($IdentNumber)->toIdentNumber());
        }
        foreach (['', '1234567890123', '12A4'] as $Invalid) {
            try {
                VdsRecord::identNumber($Invalid);
                $this->fail('Invalid ident number accepted: ' . $Invalid);
            } catch (ProtocolException $Exception) {
                $this->assertStringContainsString('digits', $Exception->getMessage());
            }
        }
    }

    public function testDateTimeRecord(): void
    {
        $Zone = new DateTimeZone('Europe/Berlin');
        // Beispiel der Richtlinie: 5D 13 09 1B 0E 02 34 = 27.09.1993 14:02:52
        $Expected = (new DateTimeImmutable('1993-09-27 14:02:52', $Zone))->getTimestamp();
        $Record = new VdsRecord(VdsRecordType::DateTime, hex2bin('5D13091B0E0234'));
        $this->assertSame($Expected, $Record->toTimestamp($Zone));
        $this->assertSame('5d13091b0e0234', bin2hex(VdsRecord::dateTime($Expected, $Zone)->Data));
        // Ohne Sekunden: 26.08.1993 09:06
        $Short = new VdsRecord(VdsRecordType::DateTime, hex2bin('5D13081A0906'));
        $this->assertSame((new DateTimeImmutable('1993-08-26 09:06:00', $Zone))->getTimestamp(), $Short->toTimestamp($Zone));
        // Ungültige Angaben
        $this->assertNull((new VdsRecord(VdsRecordType::DateTime, hex2bin('5D130D1B0E0234')))->toTimestamp($Zone));
        $this->assertNull((new VdsRecord(VdsRecordType::DateTime, hex2bin('5D13')))->toTimestamp($Zone));
    }

    public function testTextRecord(): void
    {
        $Record = VdsRecord::text('Überfall Büro');
        $this->assertSame(13, strlen($Record->Data));
        $this->assertSame("\xDC", $Record->Data[0]);
        $this->assertSame('Überfall Büro', $Record->toText());
        $this->assertSame('ABCxyz', (new VdsRecord(VdsRecordType::Text, 'ABCxyz  '))->toText());
    }

    public function testRecordParser(): void
    {
        // Sätze werden aufsteigend nach Typ gebaut
        $Payload = VdsRecordParser::build([
            VdsRecord::identNumber(self::IdentNumber),
            VdsRecord::text('Tür'),
            VdsRecord::message(new VdsMessage(0x22, 15, 2, 1)),
            VdsRecord::dateTime(0, new DateTimeZone('UTC'))
        ]);
        $this->assertSame('0502120f000122' . '075046130101000000' . '035454fc72' . '0356214365', bin2hex($Payload));
        $Records = VdsRecordParser::parse($Payload);
        $this->assertSame([0x02, 0x50, 0x54, 0x56], array_map(fn (VdsRecord $Record): int => $Record->Type, $Records));
        $this->assertSame('Tür', $Records[2]->toText());
        $this->assertSame([], VdsRecordParser::parse(''));
        // Satz ohne Daten
        $Records = VdsRecordParser::parse("\x00\x40\x00\xFF");
        $this->assertCount(2, $Records);
        $this->assertSame(VdsRecordType::Disconnect, $Records[1]->Type);

        foreach (["\x05\x02\x12", "\x00"] as $Truncated) {
            try {
                VdsRecordParser::parse($Truncated);
                $this->fail('Truncated payload accepted');
            } catch (FrameFormatException $Exception) {
                $this->assertStringContainsString('Record', $Exception->getMessage());
            }
        }
        $this->expectException(ProtocolException::class);
        VdsRecordParser::build([new VdsRecord(0x54, str_repeat('A', 200)), new VdsRecord(0x55, str_repeat('A', 60))]);
    }

    /**
     * Felder: Schlüsselnummer des Geräts (0 = unverschlüsselt)
     */
    public static function keyNumbers(): array
    {
        return ['unverschlüsselt' => [0], 'AES-128' => [self::KeyNumber]];
    }

    #[DataProvider('keyNumbers')]
    public function testDialog(int $KeyNumber): void
    {
        [$Session, $Device] = $this->createPair($KeyNumber);
        $Device->queueMessage(new VdsMessage(0x22, 15, 2, 1), 'Büro');
        $Device->queueMessage(new VdsMessage(0xA2, 15, 2, 1));

        // Verbinden: Verbindungsaufbau unverschlüsselt
        $Result = $Session->connect(100.0, 0x10);
        $this->assertSame(VdsSession::PhaseConnecting, $Session->Phase);
        $this->assertCount(1, $Result->Send);
        $this->assertSame(0, VdsFrameS2::keyNumber($Result->Send[0]));
        $this->assertSame(109.0, $Session->nextDue());

        // Antwort des Geräts, danach sofort die erste Abfrage mit der Schlüsselnummer des Geräts
        $Result = $Session->receive($Device->receive($Result->Send[0]), 100.0);
        $this->assertTrue($Device->Connected);
        $this->assertSame(VdsSession::PhaseRunning, $Session->Phase);
        $this->assertSame($KeyNumber, $Session->KeyNumber);
        $this->assertCount(1, $Result->Send);
        $this->assertSame($KeyNumber, VdsFrameS2::keyNumber($Result->Send[0]));
        $this->assertSame([], $Result->Telegrams);

        // Erste Meldung: Telegramm mit Meldung, Text und Identnummer, Antwort ist die Quittung
        $Result = $Session->receive($Device->receive($Result->Send[0]), 100.0);
        $this->assertSame(1, $Device->Polls);
        $this->assertCount(1, $Result->Telegrams);
        $Telegram = $Result->Telegrams[0];
        $this->assertSame(self::IdentNumber, $Telegram->IdentNumber);
        $this->assertSame(self::IdentNumber, $Session->IdentNumber);
        $this->assertSame($KeyNumber, $Telegram->KeyNumber);
        $this->assertSame('Büro', $Telegram->text());
        $this->assertFalse($Telegram->isTestMessage());
        $this->assertNull($Telegram->timestamp());
        $Message = $Telegram->message();
        $this->assertSame(0x22, $Message->kind());
        $this->assertFalse($Message->isRestore());
        $this->assertSame(15, $Message->Address);
        $this->assertSame(2, $Message->Area);
        $this->assertSame(1, $Message->Device);
        $this->assertCount(1, $Result->Send);

        // Das Gerät erhält die Quittung und sendet gleich die zweite Meldung (Rückstellung)
        $Result = $Session->receive($Device->receive($Result->Send[0]), 100.0);
        $Acks = $Device->received(VdsRecordType::Acknowledge);
        $this->assertCount(1, $Acks);
        $this->assertSame('120f000122', bin2hex($Acks[0]->Data));
        $this->assertTrue($Result->Telegrams[0]->message()->isRestore());
        $this->assertSame('', $Result->Telegrams[0]->text());

        // Zweite Quittung, das Gerät hat nichts mehr: keine Sendung, nächste Abfrage nach der Pause
        $Result = $Session->receive($Device->receive($Result->Send[0]), 100.5);
        $this->assertCount(2, $Device->received(VdsRecordType::Acknowledge));
        $this->assertSame(0, $Device->pending());
        $this->assertSame([], $Result->Send);
        $this->assertSame([], $Result->Telegrams);
        $this->assertSame(108.5, $Session->nextDue());
        $this->assertSame([], $Session->tick(108.25)->Send);

        // Abfrage nach der Pause, Gerät antwortet „nichts“
        $Result = $Session->tick(108.5);
        $this->assertCount(1, $Result->Send);
        $Result = $Session->receive($Device->receive($Result->Send[0]), 109.0);
        $this->assertSame(2, $Device->Polls);
        $this->assertSame([], $Result->Send);
        $this->assertFalse($Result->Disconnect);
        $this->assertSame(0, $Device->Errors);
        $this->assertSame(117.0, $Session->nextDue());
    }

    public function testTestMessage(): void
    {
        [$Session, $Device] = $this->createConnectedPair(self::KeyNumber);
        $Device->queueTestMessage();
        $Before = time();
        $Result = $this->exchange($Session, $Device, $Session->tick(20.0), 20.0);
        $this->assertTrue($Result->Telegrams[0]->isTestMessage());
        $this->assertNull($Result->Telegrams[0]->message());
        // Antwort: Quittung der Testmeldung und die Zeit der Empfangsstelle
        $this->exchange($Session, $Device, $Result, 20.0);
        $this->assertCount(1, $Device->received(VdsRecordType::TestAcknowledge));
        $Time = $Device->received(VdsRecordType::DateTime);
        $this->assertCount(1, $Time);
        $this->assertEqualsWithDelta($Before, $Time[0]->toTimestamp(), 2);
        $this->assertSame([], $Device->received(VdsRecordType::Acknowledge));
    }

    public function testSplitData(): void
    {
        [$Session, $Device] = $this->createConnectedPair(self::KeyNumber);
        $Device->queueMessage(new VdsMessage(0x61, 0, 1, 1));
        $Poll = $Session->tick(20.0)->Send[0];
        $Answer = $Device->receive($Poll);
        // Antwort kommt in zwei Stücken an
        $Result = $Session->receive(substr($Answer, 0, 10), 20.0);
        $this->assertSame([], $Result->Send);
        $this->assertSame([], $Result->Telegrams);
        $Result = $Session->receive(substr($Answer, 10), 20.0);
        $this->assertCount(1, $Result->Telegrams);
        $this->assertSame(0x61, $Result->Telegrams[0]->message()->kind());
        $this->assertCount(1, $Result->Send);
    }

    public function testRepeatAndDisconnectWithoutAnswer(): void
    {
        [$Session] = $this->createPair(0);
        $First = $Session->connect(0.0, 1)->Send;
        // Vor Ablauf der Wartezeit passiert nichts
        $this->assertSame([], $Session->tick(8.5)->Send);
        for ($Retry = 1; $Retry <= 3; $Retry++) {
            $Result = $Session->tick($Retry * 9.0);
            // Wiederholt wird das unveränderte Telegramm
            $this->assertSame($First, $Result->Send);
            $this->assertFalse($Result->Disconnect);
        }
        $Result = $Session->tick(36.0);
        $this->assertTrue($Result->Disconnect);
        $this->assertSame([], $Result->Send);
        $this->assertSame(VdsSession::PhaseClosed, $Session->Phase);
        $this->assertSame(0.0, $Session->nextDue());
        // Danach nimmt die Verbindung nichts mehr an
        $this->assertSame([], $Session->receive('ABCDEF', 37.0)->Send);
        $this->assertSame([], $Session->tick(100.0)->Send);
    }

    public function testCounterMismatchAndChecksumErrorAreIgnored(): void
    {
        [$Session, $Device] = $this->createConnectedPair(0);
        $Poll = $Session->tick(20.0)->Send[0];
        // Antwort mit falschem Empfangszähler
        $Wrong = (new VdsFrameS2(VdsIk::Poll, 0x500, 0x12345))->build();
        $Result = $Session->receive($Wrong, 20.5);
        $this->assertSame([], $Result->Send);
        $this->assertStringContainsString('Counter mismatch', $Result->Notes[0]);
        // Verfälschtes Telegramm
        $Answer = $Device->receive($Poll);
        $Damaged = $Answer;
        $Damaged[6] = chr(ord($Damaged[6]) ^ 0x10);
        $Result = $Session->receive($Damaged, 20.5);
        $this->assertSame([], $Result->Send);
        $this->assertStringContainsString('Checksum error', $Result->Notes[0]);
        // Die Wartezeit läuft weiter: Wiederholung der Abfrage
        $this->assertSame(29.0, $Session->nextDue());
        $this->assertSame([$Poll], $Session->tick(29.0)->Send);
        // Die richtige Antwort wird danach angenommen
        $Result = $Session->receive($Answer, 30.0);
        $this->assertSame([], $Result->Notes);
        $this->assertSame(38.0, $Session->nextDue());
    }

    public function testUnknownAndWrongKey(): void
    {
        // Unbekannte Schlüsselnummer: trennen
        $Session = new VdsSession();
        $Session->setKeys([self::KeyNumber => self::Key]);
        $Device = new VdsDevice(self::IdentNumber, 9, 'FEDCBA9876543210', 1);
        $Result = $Session->receive($Device->receive($Session->connect(0.0, 1)->Send[0]), 0.0);
        $this->assertTrue($Result->Disconnect);
        $this->assertStringContainsString('Unknown key number 9', $Result->Notes[0]);
        $this->assertSame([], $Result->Send);

        // Bekannte Nummer, falscher Schlüssel: Prüfsumme passt nicht, keine Antwort
        $Session = new VdsSession();
        $Session->setKeys([self::KeyNumber => self::Key]);
        $Device = new VdsDevice(self::IdentNumber, self::KeyNumber, 'FEDCBA9876543210', 1);
        $Result = $Session->receive($Device->receive($Session->connect(0.0, 1)->Send[0]), 0.0);
        $this->assertFalse($Result->Disconnect);
        $this->assertSame([], $Result->Send);
        $this->assertSame(['Checksum error (wrong key?)'], $Result->Notes);
        $this->assertSame(self::KeyNumber, $Result->ChecksumErrorKeyNumber);
    }

    public function testServiceRequest(): void
    {
        [$Session, $Device] = $this->createConnectedPair(self::KeyNumber);
        // Das Gerät meldet sich in der Pause zwischen zwei Abfragen
        $Device->queueMessage(new VdsMessage(0x21, 1, 1, 1));
        $Result = $Session->receive($Device->serviceRequest(), 12.0);
        $this->assertCount(1, $Result->Send);
        $Result = $this->exchange($Session, $Device, $Result, 12.0);
        $this->assertSame(0x21, $Result->Telegrams[0]->message()->kind());
        // Quittung; danach fragt die Empfangsstelle fünfmal ohne Pause ab
        $Polls = $Device->Polls;
        for ($Step = 0; $Step < 5; $Step++) {
            $Result = $this->exchange($Session, $Device, $Result, 12.0);
            $this->assertCount(1, $Result->Send, 'Schritt ' . $Step);
        }
        $Result = $this->exchange($Session, $Device, $Result, 12.5);
        $this->assertSame([], $Result->Send);
        $this->assertSame($Polls + 5, $Device->Polls);
        $this->assertSame(0, $Device->Errors);
        $this->assertSame(20.5, $Session->nextDue());
    }

    public function testDisconnectRecord(): void
    {
        $Types = fn (array $Records): array => array_map(fn (VdsRecord $Record): int => $Record->Type, $Records);
        // Das Gerät meldet mit dem Satz FFH, dass es die Verbindung nicht mehr braucht: bestätigen
        [$Session, $Device] = $this->createConnectedPair(0);
        $Device->queue([VdsRecord::message(new VdsMessage(0x22, 1, 1, 1)), VdsRecord::identNumber(self::IdentNumber), VdsRecord::disconnect()]);
        $Result = $this->exchange($Session, $Device, $Session->tick(20.0), 20.0);
        $this->exchange($Session, $Device, $Result, 20.0);
        $this->assertSame([VdsRecordType::Acknowledge, VdsRecordType::Disconnect], $Types($Device->Received[0]));

        // Keine stehende Verbindung: Die Empfangsstelle hängt den Satz von sich aus an ihr letztes Datentelegramm
        [$Session, $Device] = $this->createConnectedPair(0);
        $Session->Persistent = false;
        $Device->queueMessage(new VdsMessage(0x22, 1, 1, 1));
        $Result = $this->exchange($Session, $Device, $Session->tick(20.0), 20.0);
        $this->exchange($Session, $Device, $Result, 20.0);
        $this->assertSame([VdsRecordType::Acknowledge, VdsRecordType::Disconnect], $Types($Device->Received[0]));
    }

    public function testQueuedRecordsAreSentToDevice(): void
    {
        [$Session, $Device] = $this->createConnectedPair(self::KeyNumber);
        // Befehl an das Gerät: Ausgang 4
        $Session->queue([VdsRecord::message(new VdsMessage(0x00, 4, 1, 1, 0, VdsAddressExtension::Output))]);
        $Result = $this->exchange($Session, $Device, $Session->tick(20.0), 20.0);
        $this->assertCount(1, $Result->Send);
        $this->exchange($Session, $Device, $Result, 20.0);
        $Commands = $Device->received(VdsRecordType::Message);
        $this->assertCount(1, $Commands);
        $this->assertSame(VdsAddressExtension::Output, $Commands[0]->toMessage()->AddressExtension);
        $this->assertSame(4, $Commands[0]->toMessage()->Address);
    }

    public function testUnknownIdentifiers(): void
    {
        $Iks = fn (array $Frames): array => array_map(fn (string $Raw): int => VdsFrameS2::parse($Raw)->Ik, $Frames);
        [$Session] = $this->createConnectedPair(0);
        $Poll = VdsFrameS2::parse($Session->tick(20.0)->Send[0]);
        // Unbekannte Informationskennung: IK 5 und eine neue Abfrage
        $Result = $Session->receive((new VdsFrameS2(9, 0x700, $Poll->Tc + 1))->build(), 20.0);
        $this->assertSame([VdsIk::UnknownIk, VdsIk::Poll], $Iks($Result->Send));
        $Last = VdsFrameS2::parse($Result->Send[1]);
        $this->assertSame(0x701, $Last->Rc);
        // Unbekannte Protokollkennung: IK 6 und eine neue Abfrage
        $Frame = new VdsFrameS2(VdsIk::Data, 0x701, $Last->Tc + 1);
        $Frame->Pk = 3;
        $Result = $Session->receive($Frame->build(), 20.0);
        $this->assertSame([VdsIk::UnknownPk, VdsIk::Poll], $Iks($Result->Send));
        $this->assertSame([], $Result->Telegrams);
    }

    public function testInvalidLengthDisconnects(): void
    {
        [$Session] = $this->createConnectedPair(0);
        $Result = $Session->receive("\x00\x00\x00\x05ABCDE", 12.0);
        $this->assertTrue($Result->Disconnect);
        $this->assertSame(VdsSession::PhaseClosed, $Session->Phase);
    }

    public function testStateSurvivesSerializationWithoutKeys(): void
    {
        [$Session, $Device] = $this->createConnectedPair(self::KeyNumber);
        $Device->queueMessage(new VdsMessage(0x22, 7, 1, 1));
        $Stored = serialize($Session);
        // Der Schlüssel gehört nicht zum gespeicherten Zustand
        $this->assertStringNotContainsString(self::Key, $Stored);
        $this->assertStringNotContainsString('Keys', $Stored);

        /** @var VdsSession $Restored */
        $Restored = unserialize($Stored);
        $this->assertSame(self::KeyNumber, $Restored->KeyNumber);
        $this->assertSame(VdsSession::PhaseRunning, $Restored->Phase);
        $this->assertSame($Session->nextDue(), $Restored->nextDue());
        $Restored->setKeys([self::KeyNumber => self::Key]);
        $Result = $this->exchange($Restored, $Device, $Restored->tick(20.0), 20.0);
        $this->assertSame(7, $Result->Telegrams[0]->message()->Address);
        $this->assertSame(0, $Device->Errors);
    }

    public function testCountersWrapAround(): void
    {
        $Session = new VdsSession();
        $Device = new VdsDevice(self::IdentNumber, 0, '', 0xFFFFFFFF);
        $Result = $Session->connect(0.0, 0xFFFFFFFE);
        for ($Step = 0; $Step < 4; $Step++) {
            $Result = $this->exchange($Session, $Device, $Result, 0.0);
            if (count($Result->Send) === 0) {
                $Result = $Session->tick($Session->nextDue());
            }
        }
        $this->assertSame(0, $Device->Errors);
        $this->assertGreaterThanOrEqual(2, $Device->Polls);
        $this->assertFalse($Result->Disconnect);
    }

    /**
     * Gerätemerkmale (Satz 59H): Gerät, dann je Merkmal Länge, Art, Index und Text.
     */
    public function testFeatures(): void
    {
        $Data = "\x00" . chr(19) . "\x00\x01" . '00-11-22-33-44-55' . chr(6) . "\x02\x02" . "M\xfcll";
        $Record = new VdsRecord(VdsRecordType::Features, $Data);
        $this->assertSame([
            ['Type' => 0, 'Index' => 1, 'Text' => '00-11-22-33-44-55'],
            ['Type' => 2, 'Index' => 2, 'Text' => 'Müll']
        ], $Record->toFeatures());
        // Abgeschnittene oder unsinnige Längen liefern nichts
        $this->assertSame([], (new VdsRecord(VdsRecordType::Features, substr($Data, 0, -2)))->toFeatures());
        $this->assertSame([], (new VdsRecord(VdsRecordType::Features, "\x00\x01\x00"))->toFeatures());
        $this->assertSame([], (new VdsRecord(VdsRecordType::Features, "\x00"))->toFeatures());
    }

    /**
     * Mit einer Geräteliste quittiert die Empfangsstelle nur bekannte Identnummern mit passender Schlüsselnummer.
     */
    public function testAccountList(): void
    {
        $this->assertSame('005', VdsSession::account('5'));
        $this->assertSame('123456', VdsSession::account('123456'));

        // Bekanntes Gerät: quittiert
        [$Session, $Device] = $this->createPair(0);
        $Session->setAccounts([VdsSession::account(self::IdentNumber) => 0]);
        $Device->queueMessage(new VdsMessage(0x22, 1, 0, 0));
        $Result = $this->exchange($Session, $Device, $Session->connect(10.0, 0x10), 10.0);
        $Result = $this->exchange($Session, $Device, $Result, 10.0);
        $this->assertCount(1, $Result->Telegrams);
        $this->assertSame('', $Result->Rejected);
        $this->assertFalse($Result->Disconnect);

        // Unbekannte Identnummer: nicht quittiert, getrennt
        [$Session, $Device] = $this->createPair(0);
        $Session->setAccounts(['999' => 0]);
        $Device->queueMessage(new VdsMessage(0x22, 1, 0, 0));
        $Result = $this->exchange($Session, $Device, $Session->connect(10.0, 0x10), 10.0);
        $Result = $this->exchange($Session, $Device, $Result, 10.0);
        $this->assertSame([], $Result->Telegrams);
        $this->assertSame([], $Result->Send);
        $this->assertNotSame('', $Result->Rejected);
        $this->assertTrue($Result->Disconnect);
        $this->assertSame([], $Device->received(VdsRecordType::Acknowledge));

        // Bekannte Identnummer mit falscher Schlüsselnummer (unverschlüsselt statt Schlüssel 7)
        [$Session, $Device] = $this->createPair(0);
        $Session->setAccounts([VdsSession::account(self::IdentNumber) => self::KeyNumber]);
        $Device->queueMessage(new VdsMessage(0x22, 1, 0, 0));
        $Result = $this->exchange($Session, $Device, $Session->connect(10.0, 0x10), 10.0);
        $Result = $this->exchange($Session, $Device, $Result, 10.0);
        $this->assertSame([], $Result->Telegrams);
        $this->assertTrue($Result->Disconnect);

        // Die Geräteliste wird nicht mit dem Zustand gespeichert
        $this->assertStringNotContainsString('Accounts', serialize($Session));
    }

    /**
     * @return array{0: VdsSession, 1: VdsDevice}
     */
    private function createPair(int $KeyNumber): array
    {
        $Session = new VdsSession();
        $Session->setKeys([self::KeyNumber => self::Key]);
        return [$Session, new VdsDevice(self::IdentNumber, $KeyNumber, ($KeyNumber > 0) ? self::Key : '', 0x2000)];
    }

    /**
     * Verbindung aufgebaut, erste Abfrage beantwortet; die nächste Abfrage ist zum Zeitpunkt 18.0 fällig.
     *
     * @return array{0: VdsSession, 1: VdsDevice}
     */
    private function createConnectedPair(int $KeyNumber): array
    {
        [$Session, $Device] = $this->createPair($KeyNumber);
        $Result = $this->exchange($Session, $Device, $Session->connect(10.0, 0x10), 10.0);
        $Result = $this->exchange($Session, $Device, $Result, 10.0);
        $this->assertSame([], $Result->Send);
        $this->assertSame(18.0, $Session->nextDue());
        return [$Session, $Device];
    }

    /**
     * Gibt die Telegramme der Empfangsstelle an das Gerät und dessen Antwort zurück an die Empfangsstelle.
     */
    private function exchange(VdsSession $Session, VdsDevice $Device, VdsSessionResult $Result, float $Now): VdsSessionResult
    {
        $this->assertNotSame([], $Result->Send, 'Die Empfangsstelle hat nichts gesendet');
        return $Session->receive($Device->receive(implode('', $Result->Send)), $Now);
    }
}
