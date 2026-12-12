<?php

declare(strict_types=1);

include_once __DIR__ . '/../libs/DC09Protocol.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SIADC09\Account;
use SIADC09\AccountException;
use SIADC09\Crc16;
use SIADC09\Crypto;
use SIADC09\DecryptException;
use SIADC09\Event;
use SIADC09\Frame;
use SIADC09\FrameBuilder;
use SIADC09\FrameFormatException;
use SIADC09\FrameSplitter;
use SIADC09\KeyFormat;
use SIADC09\MessageType;
use SIADC09\ProtocolException;
use SIADC09\Timestamp;

/**
 * Tests der Protokoll-Bibliothek. Die Referenzrahmen stammen aus den Tests von pysiaalarm 3.2.2
 * (https://github.com/eavanvalkenburg/pysiaalarm, MIT). Prüfsumme und Länge sind dort nicht bei
 * allen Rahmen korrekt, das ist je Rahmen vermerkt.
 */
class ProtocolTest extends TestCase
{
    private const Key16 = 'AAAAAAAAAAAAAAAA';
    private const Key24 = 'BBBBBBBBBBBBBBBBBBBBBBBB';
    private const Key32 = 'CCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCC';

    /** Verschlüsseltes Lebenszeichen aus pysiaalarm, Schlüssel Key16, Zeitstempel 18:24:52,07-05-2020. */
    private const EncryptedNull = '76D80055"*NULL"0000R0L0#AAAB[B4BC8B40D0E6D959D6BEA78E88CC0B2155741A3C44FBB96D476A3E557CAD64D9';

    public function testCrcCheckValue(): void
    {
        // Prüfwert von CRC-16/ARC
        $this->assertSame(0xBB3D, Crc16::calculate('123456789'));
        $this->assertSame('0000', Crc16::hex(''));
    }

    /**
     * Felder: Rahmen, Prüfsumme gültig, Typ, Sequenz, Empfänger, Linie, Konto, Nutzlast, Zeitstempel, Ereignis [Code, Kennzeichen, Bereich, Zone, Text, Extra]
     */
    public static function referenceFrames(): array
    {
        return [
            'SIA-DCS ohne Trennzeichen vor dem Code' => [
                '9618004D"SIA-DCS"7960L0#123456[#123456|Nri1CL0^VX FRONTE ^]_22:40:48,04-11-2021',
                false, MessageType::SiaDcs, '7960', '', '0', '123456', 'Nri1CL0^VX FRONTE ^', gmmktime(22, 40, 48, 4, 11, 2021),
                ['CL', 'N', '1', '0', 'VX FRONTE', '']
            ],
            'SIA-DCS mit Freitext' => [
                '5670004D"SIA-DCS"8070L0#123456[#123456|Nri0KR1^TAST. 001 ^]_13:49:12,04-13-2021',
                false, MessageType::SiaDcs, '8070', '', '0', '123456', 'Nri0KR1^TAST. 001 ^', gmmktime(13, 49, 12, 4, 13, 2021),
                ['KR', 'N', '0', '1', 'TAST. 001', '']
            ],
            'ADM-CID mit Empfänger und Linie' => [
                '87CD0037"ADM-CID"9876R579BDFL789ABC#12345A[#12345A|1110 00 129]_14:12:04,09-25-2011',
                false, MessageType::AdmCid, '9876', '579BDF', '789ABC', '12345A', '1110 00 129', gmmktime(14, 12, 4, 9, 25, 2011),
                ['110', '1', '00', '129', '', '']
            ],
            'ADM-CID ohne Zeitstempel' => [
                '57150047"ADM-CID"0247R4F39L4F39#4F39[#4F39|3401 01 057]',
                true, MessageType::AdmCid, '0247', '4F39', '4F39', '4F39', '3401 01 057', null,
                ['401', '3', '01', '057', '', '']
            ],
            'SIA-DCS ohne Konto in der Nutzlast' => [
                '97F90078"SIA-DCS"6002L0#AAA[|Nri2/JC12]_12:58:23,09-15-2021',
                true, MessageType::SiaDcs, '6002', '', '0', 'AAA', 'Nri2/JC12', gmmktime(12, 58, 23, 9, 15, 2021),
                ['JC', 'N', '2', '12', '', '']
            ],
            'SIA-DCS Scharf' => [
                'E5D50078"SIA-DCS"6002L0#AAA[|Nri1/CL501]_14:12:04,09-25-2019',
                true, MessageType::SiaDcs, '6002', '', '0', 'AAA', 'Nri1/CL501', gmmktime(14, 12, 4, 9, 25, 2019),
                ['CL', 'N', '1', '501', '', '']
            ],
            'SIA-DCS Konto nur in der Nutzlast' => [
                '90820051"SIA-DCS"4738R0001L0001[#006969|Nri04/OP001NM]',
                false, MessageType::SiaDcs, '4738', '0001', '0001', '006969', 'Nri04/OP001NM', null,
                ['OP', 'N', '04', '001', '', 'NM']
            ],
            'SIA-DCS ohne Trennzeichen vor der Nutzlast' => [
                'C4160279"SIA-DCS"5268L0#AAA[Nri1/WA000]_08:40:47,07-08-2020',
                false, MessageType::SiaDcs, '5268', '', '0', 'AAA', 'Nri1/WA000', gmmktime(8, 40, 47, 7, 8, 2020),
                ['WA', 'N', '1', '000', '', '']
            ],
        ];
    }

    #[DataProvider('referenceFrames')]
    public function testReferenceFrame(string $Line, bool $CrcValid, string $Type, string $Sequence, string $Receiver, string $LineNumber, string $Account, string $Data, ?int $Time, array $Expected): void
    {
        $Frame = Frame::parse($Line);
        $this->assertSame($CrcValid, $Frame->isCrcValid());
        $this->assertFalse($Frame->Encrypted);
        $this->assertFalse($Frame->Decoded);
        $Frame->decode();
        $this->assertTrue($Frame->Decoded);
        $this->assertSame($Type, $Frame->Type);
        $this->assertSame($Sequence, $Frame->Sequence);
        $this->assertSame($Receiver, $Frame->Receiver);
        $this->assertSame($LineNumber, $Frame->Line);
        $this->assertSame($Account, $Frame->Account);
        $this->assertSame($Data, $Frame->Data);
        $this->assertSame($Time, $Frame->Timestamp);
        $this->assertCount(1, $Frame->Events);
        $Event = $Frame->Events[0];
        $this->assertSame($Type, $Event->Format);
        $this->assertSame($Expected, [$Event->Code, $Event->Qualifier, $Event->Area, $Event->Zone, $Event->Text, $Event->Extra]);
    }

    public function testExtendedData(): void
    {
        $Frame = Frame::parse('87570078"SIA-DCS"6002L0#AAA[|Nri1/CL501][M0026B9E4268B]_14:12:04,09-25-2019');
        $this->assertTrue($Frame->isCrcValid());
        $Frame->decode();
        $this->assertSame([['Id' => 'M', 'Value' => '0026B9E4268B']], $Frame->ExtendedData);
        $this->assertSame('0026B9E4268B', $Frame->getExtendedData('M'));
        $this->assertNull($Frame->getExtendedData('K'));
        $this->assertSame('CL', $Frame->Events[0]->Code);

        $Frame = Frame::parse('5B090059"SIA-DCS"0004L0#1111[#1111|Nri1/PA501][X006E07.7777777][Y49N06.6666666]_20:45:46,04-22-2021');
        $this->assertTrue($Frame->isCrcValid());
        $Frame->decode();
        $this->assertSame('006E07.7777777', $Frame->getExtendedData('X'));
        $this->assertSame('49N06.6666666', $Frame->getExtendedData('Y'));
        $this->assertSame(gmmktime(20, 45, 46, 4, 22, 2021), $Frame->Timestamp);
    }

    public function testEncryptedReferenceFrame(): void
    {
        $Frame = Frame::parse(self::EncryptedNull);
        $this->assertTrue($Frame->isCrcValid());
        $this->assertTrue($Frame->isLengthValid());
        $this->assertTrue($Frame->Encrypted);
        $this->assertSame(MessageType::Supervision, $Frame->Type);
        $this->assertSame('AAAB', $Frame->Account);
        $this->assertSame('0', $Frame->Receiver);
        $Frame->decode(self::Key16);
        $this->assertSame('', $Frame->Data);
        $this->assertSame([], $Frame->Events);
        $this->assertSame(gmmktime(18, 24, 52, 7, 5, 2020), $Frame->Timestamp);
    }

    public function testWrongOrMissingKey(): void
    {
        foreach (['', 'AAAAAAAAAAAAAAAB', self::Key24, 'short'] as $Key) {
            $Frame = Frame::parse(self::EncryptedNull);
            try {
                $Frame->decode($Key);
                $this->fail('Schlüssel wurde akzeptiert: ' . $Key);
            } catch (DecryptException $Exception) {
                $this->assertFalse($Frame->Decoded);
            }
        }
    }

    public function testBrokenEncryptedContent(): void
    {
        // Keine ganzen Blöcke
        $Frame = Frame::parse(FrameBuilder::wrap('"*SIA-DCS"0001L0#1111[ABCDEF'));
        $this->expectException(DecryptException::class);
        $Frame->decode(self::Key16);
    }

    public static function invalidLines(): array
    {
        return [
            ['this is not a parsable event'],
            [''],
            // DC-04 wird nicht unterstützt
            ['<x0A>CE110032"SIA-DCS"9876R579BDFL789ABC#12345A[#12345A|NFA129]_14:12:04,09-25-201'],
            // Osborne-Hoffman
            ['SR0001L0001    006969XX    [ID00000000]'],
            ['12340010"SIA-XXX"0001L0#1111[]'],
            ['12340010"SIA-DCS"001L0#1111[]'],
        ];
    }

    #[DataProvider('invalidLines')]
    public function testInvalidLine(string $Line): void
    {
        $this->expectException(FrameFormatException::class);
        Frame::parse($Line);
    }

    public function testInvalidContent(): void
    {
        foreach (['"SIA-DCS"0001L0#1111[#1111|Nri1/CL501', '"SIA-DCS"0001L0#1111[#1111|]', '"SIA-DCS"0001L0#1111[#1111|Nri1/]', '"ADM-CID"0001L0#1111[#1111|110 00 129]', '"ADM-CID"0001L0#1111[#1111|Nri1/CL501]'] as $Body) {
            $Frame = Frame::parse(FrameBuilder::wrap($Body));
            try {
                $Frame->decode();
                $this->fail('Inhalt wurde akzeptiert: ' . $Body);
            } catch (FrameFormatException $Exception) {
                $this->assertFalse($Frame->Decoded);
            }
        }
    }

    public function testSiaDcsEvents(): void
    {
        $Events = Event::parseSiaDcs('Nti10:15/id005/ri2/BA012^Flur ^/TA013/ri3/OP005');
        $this->assertCount(3, $Events);
        $this->assertSame(['BA', '2', '012', 'Flur'], [$Events[0]->Code, $Events[0]->Area, $Events[0]->Zone, $Events[0]->Text]);
        $this->assertSame(['ti' => '10:15', 'id' => '005', 'ri' => '2'], $Events[0]->Modifiers);
        $this->assertSame(['TA', '2', '013'], [$Events[1]->Code, $Events[1]->Area, $Events[1]->Zone]);
        $this->assertSame(['OP', '3', '005'], [$Events[2]->Code, $Events[2]->Area, $Events[2]->Zone]);

        $Events = Event::parseSiaDcs('Ori1/BR004');
        $this->assertSame([Event::QualifierOld, 'BR'], [$Events[0]->Qualifier, $Events[0]->Code]);

        // Ohne Kennzeichen darf der Code OP nicht als Kennzeichen „alt“ gelesen werden.
        $Events = Event::parseSiaDcs('OP001');
        $this->assertSame([Event::QualifierNew, 'OP', '001', ''], [$Events[0]->Qualifier, $Events[0]->Code, $Events[0]->Zone, $Events[0]->Area]);

        $Events = Event::parseSiaDcs('NBA01');
        $this->assertSame(['BA', '01'], [$Events[0]->Code, $Events[0]->Zone]);
    }

    public function testAdmCidEvent(): void
    {
        $Event = Event::parseAdmCid('3401 01 057');
        $this->assertSame([Event::CidRestore, '401', '01', '057'], [$Event->Qualifier, $Event->Code, $Event->Area, $Event->Zone]);
        $Event = Event::parseAdmCid('1130 0B 00c');
        $this->assertSame([Event::CidNew, '130', '0B', '00C'], [$Event->Qualifier, $Event->Code, $Event->Area, $Event->Zone]);
    }

    public static function builderCases(): array
    {
        $Cases = [];
        foreach (['ohne' => '', 'AES-128' => self::Key16, 'AES-192' => self::Key24, 'AES-256' => self::Key32] as $Name => $Key) {
            $Cases['SIA-DCS ' . $Name] = [MessageType::SiaDcs, 'Nri1/BA007', $Key, 'BA'];
            $Cases['ADM-CID ' . $Name] = [MessageType::AdmCid, '1130 01 005', $Key, '130'];
            $Cases['NULL ' . $Name] = [MessageType::Supervision, '', $Key, ''];
        }
        return $Cases;
    }

    #[DataProvider('builderCases')]
    public function testBuildAndParse(string $Type, string $Data, string $Key, string $Code): void
    {
        $Time = gmmktime(12, 0, 0, 12, 11, 2026);
        $Raw = FrameBuilder::event($Type, 42, 'ab12', $Data, $Key, '1', '2', $Time, [['Id' => 'M', 'Value' => '0026B9E4268B']]);
        $this->assertSame("\n", $Raw[0]);
        $this->assertSame("\r", substr($Raw, -1));
        $Frame = Frame::parse($Raw);
        $this->assertTrue($Frame->isCrcValid());
        $this->assertTrue($Frame->isLengthValid());
        $this->assertSame($Key !== '', $Frame->Encrypted);
        $this->assertSame([$Type, '0042', '1', '2', 'AB12'], [$Frame->Type, $Frame->Sequence, $Frame->Receiver, $Frame->Line, $Frame->Account]);
        if ($Key !== '') {
            $this->assertMatchesRegularExpression('/^([0-9A-F]{32})+$/', $Frame->Content);
            $this->assertStringNotContainsString('0026B9E4268B', $Raw);
        }
        $Frame->decode($Key);
        $this->assertSame($Data, $Frame->Data);
        $this->assertSame($Time, $Frame->Timestamp);
        $this->assertSame('0026B9E4268B', $Frame->getExtendedData('M'));
        $this->assertSame($Code, $Frame->Events[0]->Code ?? '');
    }

    public function testBuildWithoutTimestamp(): void
    {
        $Raw = FrameBuilder::event(MessageType::SiaDcs, 6002, 'AAA', 'Nri1/CL501');
        $this->assertSame("\n" . '22390024"SIA-DCS"6002L0#AAA[#AAA|Nri1/CL501]' . "\r", $Raw);
        // Bei Verschlüsselung ist der Zeitstempel Pflicht und wird ergänzt.
        $Frame = Frame::parse(FrameBuilder::event(MessageType::SiaDcs, 1, 'AAA', 'Nri1/CL501', self::Key16));
        $Frame->decode(self::Key16);
        $this->assertEqualsWithDelta(time(), $Frame->Timestamp, 5);
    }

    public function testBuilderRejectsInvalidInput(): void
    {
        $Calls = [
            fn () => FrameBuilder::event(MessageType::Ack, 1, '1111', ''),
            fn () => FrameBuilder::event(MessageType::SiaDcs, 10000, '1111', 'NBA01'),
            fn () => FrameBuilder::event(MessageType::SiaDcs, 1, '11', 'NBA01'),
            fn () => FrameBuilder::event(MessageType::SiaDcs, 1, '1111', 'NBA01]'),
            fn () => FrameBuilder::event(MessageType::SiaDcs, 1, '1111', 'NBA01', 'short'),
        ];
        foreach ($Calls as $Index => $Call) {
            try {
                $Call();
                $this->fail('Aufruf ' . $Index . ' wurde akzeptiert');
            } catch (ProtocolException $Exception) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testPadding(): void
    {
        $Lengths = [];
        for ($Length = 0; $Length < 40; $Length++) {
            $Content = str_repeat('x', $Length);
            $Padded = Crypto::pad($Content);
            $this->assertSame(0, strlen($Padded) % Crypto::BlockSize);
            $this->assertStringEndsWith('|' . $Content, $Padded);
            $Pad = substr($Padded, 0, -$Length - 1);
            $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{1,16}$/', $Pad);
            $Lengths[strlen($Pad)] = true;
        }
        $this->assertCount(16, $Lengths);
    }

    public function testAckUnencrypted(): void
    {
        $Frame = Frame::parse('E5D50078"SIA-DCS"6002L0#AAA[|Nri1/CL501]_14:12:04,09-25-2019');
        $Frame->decode();
        $this->assertSame("\n" . '9F330011"ACK"6002L0#AAA[]' . "\r", FrameBuilder::ack($Frame, '', 0));
        $this->assertSame("\n" . 'C1650011"DUH"6002L0#AAA[]' . "\r", FrameBuilder::duh($Frame, '', 0));

        // Empfänger und Linie werden übernommen, das Konto auch dann, wenn es nur in der Nutzlast stand.
        $Frame = Frame::parse('90820051"SIA-DCS"4738R0001L0001[#006969|Nri04/OP001NM]');
        $Frame->decode();
        $Response = Frame::parse(FrameBuilder::ack($Frame, '', 0));
        $this->assertTrue($Response->isCrcValid());
        $this->assertTrue($Response->isLengthValid());
        $this->assertTrue($Response->isResponse());
        $this->assertSame([MessageType::Ack, '4738', '0001', '0001', '006969'], [$Response->Type, $Response->Sequence, $Response->Receiver, $Response->Line, $Response->Account]);
    }

    public function testAckEncrypted(): void
    {
        $Now = gmmktime(18, 24, 55, 7, 5, 2020);
        $Frame = Frame::parse(self::EncryptedNull);
        $Frame->decode(self::Key16);
        foreach ([MessageType::Ack => FrameBuilder::ack($Frame, self::Key16, $Now), MessageType::Duh => FrameBuilder::duh($Frame, self::Key16, $Now)] as $Type => $Raw) {
            $Response = Frame::parse($Raw);
            $this->assertTrue($Response->isCrcValid());
            $this->assertTrue($Response->isLengthValid());
            $this->assertTrue($Response->Encrypted);
            $this->assertSame([$Type, '0000', '0', '0', 'AAAB'], [$Response->Type, $Response->Sequence, $Response->Receiver, $Response->Line, $Response->Account]);
            $this->assertSame(64, strlen($Response->Content));
            $Response->decode(self::Key16);
            $this->assertSame('', $Response->Data);
            $this->assertSame($Now, $Response->Timestamp);
        }
        // Ohne Schlüssel (unbekanntes Konto) geht die Antwort unverschlüsselt raus.
        $Response = Frame::parse(FrameBuilder::duh($Frame, '', $Now));
        $this->assertFalse($Response->Encrypted);
        $this->assertSame(']', $Response->Content);
    }

    /**
     * Manche Geräte füllen verschlüsselte Meldungen mit beliebigen Bytes auf und senden Texte in ISO-8859-1.
     * Aufbau nach einem Mitschnitt, Schlüssel und Füllbytes sind eigene Testwerte.
     */
    public function testBinaryPadding(): void
    {
        $Key = str_repeat('K', 16);
        $Content = "#0518|1350 00 000][ZTyp 1234 V1.00;;;;Ethernet-St\xF6rung]_09:33:16,12-12-2026";
        // Füllbytes mit Steuerzeichen, Bytes über 0x7F, einem `|` und einem `]`
        foreach (["\x01\xB7|\x52]\x00\xFF", "\x00", '|||', ''] as $Fill) {
            // Länge der Füllung: bis zur Blockgrenze, ein voller Block, wenn der Inhalt schon passt (höchstens 16 Bytes)
            $Length = Crypto::BlockSize - ((1 + strlen($Content)) % Crypto::BlockSize);
            $Pad = substr($Fill . str_repeat("\x9C", Crypto::BlockSize), 0, $Length);
            $Raw = FrameBuilder::wrap('"*ADM-CID"0001L0#0518[' . Crypto::encrypt($Pad . '|' . $Content, $Key));
            $Frame = Frame::parse($Raw);
            $this->assertTrue($Frame->isCrcValid());
            $Frame->decode($Key);
            $this->assertSame('1350 00 000', $Frame->Data, bin2hex($Fill));
            $this->assertSame('0518', $Frame->Account);
            $this->assertSame("Typ 1234 V1.00;;;;Ethernet-St\xF6rung", $Frame->getExtendedData('Z'));
            $this->assertSame(gmmktime(9, 33, 16, 12, 12, 2026), $Frame->Timestamp);
        }
        // Falscher Schlüssel bleibt ein Entschlüsselungsfehler
        $this->expectException(DecryptException::class);
        Frame::parse($Raw)->decode(str_repeat('X', 16));
    }

    public function testAckInPysiaalarmFormat(): void
    {
        // pysiaalarm füllt Antworten mit Nullen und ohne Trennzeichen auf: 000…]_HH:MM:SS,MM-DD-YYYY
        $Plain = str_pad(']_18:24:55,07-05-2020', 32, '0', STR_PAD_LEFT);
        $Response = Frame::parse(FrameBuilder::wrap('"*ACK"0000R0L0#AAAB[' . Crypto::encrypt($Plain, self::Key16)));
        $Response->decode(self::Key16);
        $this->assertSame('', $Response->Data);
        $this->assertSame(gmmktime(18, 24, 55, 7, 5, 2020), $Response->Timestamp);
    }

    public function testNak(): void
    {
        $Now = gmmktime(14, 12, 4, 9, 25, 2019);
        $Raw = FrameBuilder::nak($Now);
        $this->assertSame("\n" . Crc16::hex('"NAK"0000R0L0A0[]_14:12:04,09-25-2019') . '0025"NAK"0000R0L0A0[]_14:12:04,09-25-2019' . "\r", $Raw);
        $Frame = Frame::parse($Raw);
        $this->assertTrue($Frame->isCrcValid());
        $this->assertTrue($Frame->isLengthValid());
        $this->assertSame([MessageType::Nak, '0000', '0', '0', ''], [$Frame->Type, $Frame->Sequence, $Frame->Receiver, $Frame->Line, $Frame->Account]);
        $Frame->decode();
        $this->assertSame($Now, $Frame->Timestamp);
    }

    public function testTimestamp(): void
    {
        $Time = gmmktime(23, 59, 58, 2, 29, 2024);
        $this->assertSame('_23:59:58,02-29-2024', Timestamp::format($Time));
        $this->assertSame($Time, Timestamp::parse('_23:59:58,02-29-2024'));
        $this->assertSame($Time, Timestamp::parse('23:59:58,02-29-2024'));
        foreach (['', '_24:00:00,01-01-2024', '_12:60:00,01-01-2024', '_12:00:00,02-30-2024', '_12:00:00,13-01-2024', '14:12:04,09-25-201', '12:00:00 01-01-2024'] as $Invalid) {
            $this->assertNull(Timestamp::parse($Invalid), $Invalid);
        }
        // Die Zeitzone von PHP darf keine Rolle spielen.
        $Zone = date_default_timezone_get();
        date_default_timezone_set('Europe/Berlin');
        $this->assertSame($Time, Timestamp::parse(Timestamp::format($Time)));
        date_default_timezone_set($Zone);
    }

    public function testTimeWindow(): void
    {
        $Now = 1000000;
        $this->assertTrue(Timestamp::inWindow($Now, $Now));
        $this->assertTrue(Timestamp::inWindow($Now - 40, $Now));
        $this->assertFalse(Timestamp::inWindow($Now - 41, $Now));
        $this->assertTrue(Timestamp::inWindow($Now + 20, $Now));
        $this->assertFalse(Timestamp::inWindow($Now + 21, $Now));

        $Account = new Account('1111', '', KeyFormat::Ascii, 300, 5);
        $this->assertTrue($Account->isTimestampValid($Now - 300, $Now));
        $this->assertFalse($Account->isTimestampValid($Now - 301, $Now));
        $this->assertFalse($Account->isTimestampValid($Now + 6, $Now));
    }

    public function testAccount(): void
    {
        $Account = new Account(' abc ');
        $this->assertSame('ABC', $Account->Id);
        $this->assertFalse($Account->isEncrypted());
        $this->assertSame([40, 20], [$Account->WindowPast, $Account->WindowFuture]);

        $Account = new Account('1234567890ABCDEF', self::Key16, KeyFormat::Ascii);
        $this->assertTrue($Account->isEncrypted());
        $this->assertSame(self::Key16, $Account->Key);

        // Hex-Eingabe: 32 Zeichen ergeben 16 Bytes
        $Account = new Account('1111', '000102030405060708090a0B0C0D0E0F');
        $this->assertSame(hex2bin('000102030405060708090a0b0c0d0e0f'), $Account->Key);
        $this->assertSame(24, strlen((new Account('1111', str_repeat('AB', 24), KeyFormat::Hex))->Key));
        $this->assertSame(32, strlen((new Account('1111', str_repeat('AB', 32), KeyFormat::Hex))->Key));
    }

    public static function invalidAccounts(): array
    {
        return [
            'Konto zu kurz'        => ['22', '', KeyFormat::Ascii],
            'Konto zu lang'        => ['12345678901234567', '', KeyFormat::Ascii],
            'Konto nicht hex'      => ['ZZZ', '', KeyFormat::Ascii],
            'Konto leer'           => ['', '', KeyFormat::Ascii],
            'Schlüssel 15 Zeichen' => ['1111', '158888888888888', KeyFormat::Ascii],
            'Schlüssel 23 Zeichen' => ['1111', '23888888888888888888888', KeyFormat::Ascii],
            'Schlüssel 31 Zeichen' => ['1111', '3188888888888888888888888888888', KeyFormat::Ascii],
            'Hex mit 16 Zeichen'   => ['1111', '1688888888888888', KeyFormat::Hex],
            'Hex ungerade'         => ['1111', '168888888888888816888888888888881', KeyFormat::Hex],
            'Hex ungültig'         => ['1111', 'ZZ888888888888881688888888888888', KeyFormat::Hex],
            'Format unbekannt'     => ['1111', self::Key16, 'base64'],
        ];
    }

    #[DataProvider('invalidAccounts')]
    public function testInvalidAccount(string $Id, string $Key, string $Format): void
    {
        $this->expectException(AccountException::class);
        new Account($Id, $Key, $Format);
    }

    public function testSplitter(): void
    {
        $First = FrameBuilder::event(MessageType::SiaDcs, 1, '1111', 'Nri1/CL501');
        $Second = FrameBuilder::event(MessageType::Supervision, 2, '1111', '', self::Key16);

        // Zwei Rahmen in einem Paket
        $Buffer = $First . $Second;
        $this->assertSame([trim($First), trim($Second)], FrameSplitter::extract($Buffer));
        $this->assertSame('', $Buffer);

        // Ein Rahmen über zwei Pakete verteilt
        $Buffer = substr($First, 0, 20);
        $this->assertSame([], FrameSplitter::extract($Buffer));
        $Buffer .= substr($First, 20) . substr($Second, 0, 10);
        $this->assertSame([trim($First)], FrameSplitter::extract($Buffer));
        $this->assertSame(substr($Second, 0, 10), $Buffer);
        $Buffer .= substr($Second, 10);
        $this->assertSame([trim($Second)], FrameSplitter::extract($Buffer));

        // Müll und ein abgebrochener Rahmen vor dem nächsten LF werden verworfen, leere Zeilen übersprungen.
        $Buffer = "garbage\n1234" . $First . "\r\n\r";
        $this->assertSame([trim($First)], FrameSplitter::extract($Buffer));
        $this->assertSame('', $Buffer);

        // Ohne CR wächst der Puffer nicht unbegrenzt.
        $Buffer = str_repeat('x', FrameSplitter::MaxBufferSize + 1);
        $this->assertSame([], FrameSplitter::extract($Buffer));
        $this->assertSame('', $Buffer);
    }

    public function testLibraryHasNoSymconDependency(): void
    {
        foreach (glob(__DIR__ . '/../libs/*.php') as $File) {
            $Source = file_get_contents($File);
            $this->assertDoesNotMatchRegularExpression('/\bIPS_|IPSModule|SendDebug/', $Source, basename($File));
            $this->assertStringContainsString('declare(strict_types=1);', $Source, basename($File));
        }
    }
}
