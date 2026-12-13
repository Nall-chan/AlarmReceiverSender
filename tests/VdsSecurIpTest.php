<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/VdsProtocol.php';

use PHPUnit\Framework\TestCase;
use SIADC09\FrameFormatException;
use SIADC09\ProtocolException;
use SIADC09\VdsAckCode;
use SIADC09\VdsAddressExtension;
use SIADC09\VdsCipher;
use SIADC09\VdsEncryption;
use SIADC09\VdsFrameSecurIp;
use SIADC09\VdsIk;
use SIADC09\VdsMessage;
use SIADC09\VdsPk;
use SIADC09\VdsRecord;
use SIADC09\VdsRecordParser;
use SIADC09\VdsRecordType;
use SIADC09\VdsSecurIpChannel;
use SIADC09\VdsSecurIpDevice;
use SIADC09\VdsSecurIpSession;
use SIADC09\VdsSessionResult;

/**
 * Tests der Protokoll-Bibliothek für VdS-SecurIP (VdS 2465-2 und -3).
 * Die Gegenstelle ist das simulierte Gerät derselben Bibliothek: Die Tests belegen, dass beide Seiten zueinander passen
 * und den Beispielen der Richtlinie folgen, nicht das Verhalten echter Geräte.
 */
class VdsSecurIpTest extends TestCase
{
    private const Identifier = '000012345678';
    private const Start = 1800000000.0;

    private string $MasterKey;

    protected function setUp(): void
    {
        $this->MasterKey = (string) hex2bin('000102030405060708090a0b0c0d0e0f101112131415161718191a1b1c1d1e1f');
    }

    public function testInitialVectorAndInitKey(): void
    {
        // Prä-IV: Jahr, Jahrhundert, Monat, Tag, Stunde, Minute, Sekunde in UTC, danach 9 zufällige Bytes
        $PreIv = VdsCipher::preIv(gmmktime(23, 59, 58, 11, 30, 2015));
        $this->assertSame(16, strlen($PreIv));
        $this->assertSame('0f140b1e173b3a', bin2hex(substr($PreIv, 0, 7)));
        $this->assertNotSame(substr($PreIv, 7), substr(VdsCipher::preIv(0), 7));

        // Der IV ist der mit AES-256 und dem MASTER_KEY verschlüsselte Prä-IV (FIPS 197, Anhang C.3)
        $this->assertSame('8ea2b7ca516745bfeafc49904b496089', bin2hex(VdsCipher::initialVector((string) hex2bin('00112233445566778899aabbccddeeff'), $this->MasterKey)));

        // INIT_KEY zum Eintippen: niederwertigstes Byte zuerst, danach die Prüfsumme über diese Bytes
        $Text = VdsCipher::formatInitKey($this->MasterKey);
        $this->assertSame(68, strlen($Text));
        $this->assertStringStartsWith('1F1E1D1C', $Text);
        $this->assertSame($this->MasterKey, VdsCipher::parseInitKey($Text));
        $this->assertSame($this->MasterKey, VdsCipher::parseInitKey(strtolower(implode(' ', str_split($Text, 4)))));
        $Wrong = $Text;
        $Wrong[0] = ($Wrong[0] === '0') ? '1' : '0';
        foreach ([$Wrong, substr($Text, 0, 66), $Text . '00', 'Z' . substr($Text, 1)] as $Invalid) {
            try {
                VdsCipher::parseInitKey($Invalid);
                $this->fail('Ungültiger INIT_KEY wurde angenommen');
            } catch (ProtocolException $Exception) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testFrames(): void
    {
        // Sync Request wie im Beispiel der Richtlinie: unverschlüsselt, Identifikator 0, 16 Bytes Prä-IV, keine Füllbytes
        $PreIv = str_repeat("\xAA", 16);
        $Raw = (new VdsFrameSecurIp(VdsIk::Connect, 0x1A9B012F, 0, $PreIv))->build();
        $this->assertSame(12 + 32, strlen($Raw));
        $this->assertSame('010000000000000000000020' . '1a9b012f', bin2hex(substr($Raw, 0, 16)));
        $this->assertSame('00000000' . '0301' . '0000' . '0010', bin2hex(substr($Raw, 18, 10)));
        $this->assertSame($PreIv, substr($Raw, 28));
        $Frame = VdsFrameSecurIp::parse($Raw);
        $this->assertTrue($Frame->ChecksumValid);
        $this->assertSame([VdsEncryption::None, VdsPk::SecurIp, VdsIk::Connect, 0x1A9B012F, 0, $PreIv], [$Frame->Encryption, $Frame->Pk, $Frame->Ik, $Frame->Tc, $Frame->Rc, $Frame->Payload]);

        // Verschlüsselt: Länge durch 16 teilbar, mindestens 8 zufällige Füllbytes, Kopf im Klartext
        $Iv = str_repeat("\x11", 16);
        $Identifier = (string) hex2bin(self::Identifier);
        foreach ([[str_repeat("\x22", 16), VdsEncryption::Aes128], [$this->MasterKey, VdsEncryption::Aes256]] as [$Key, $Encryption]) {
            foreach (['', 'ab', str_repeat('x', 8), str_repeat('y', 9), str_repeat('z', 33)] as $Payload) {
                $Out = new VdsFrameSecurIp(VdsIk::Data, 0xFFFFFFFF, 7, $Payload, $Identifier);
                $Out->Encryption = $Encryption;
                $Raw = $Out->build($Key, $Iv);
                $Length = strlen($Raw) - VdsFrameSecurIp::HeaderLength;
                $this->assertSame(0, $Length % 16);
                $this->assertGreaterThanOrEqual(16 + strlen($Payload) + 8, $Length);
                $this->assertLessThan(16 + strlen($Payload) + 8 + 16, $Length);
                $this->assertSame(sprintf('01%02x0000', $Encryption) . strtolower(self::Identifier) . sprintf('%04x', $Length), bin2hex(substr($Raw, 0, 12)));
                $In = VdsFrameSecurIp::parse($Raw, $Key, $Iv);
                $this->assertTrue($In->ChecksumValid);
                $this->assertSame([0xFFFFFFFF, 7, VdsIk::Data, $Payload, $Identifier], [$In->Tc, $In->Rc, $In->Ik, $In->Payload, $In->Identifier]);
                // Gleicher Inhalt, andere Füllbytes: anderer Chiffretext
                $this->assertNotSame($Raw, $Out->build($Key, $Iv));
                // Falscher IV oder Schlüssel: Die Prüfsumme passt nicht
                // Zwei Versuche, weil die Prüfsumme mit 16 Bit zufällig passen kann
                $this->assertFalse($this->canRead($Raw, $Key, random_bytes(16)) && $this->canRead($Raw, $Key, random_bytes(16)));
                $this->assertFalse($this->canRead($Raw, random_bytes(strlen($Key)), $Iv) && $this->canRead($Raw, random_bytes(strlen($Key)), $Iv));
            }
        }
        // Abfragen werden auf die Länge einer üblichen Meldung aufgefüllt
        $Poll = new VdsFrameSecurIp(VdsIk::Poll, 1, 2, "\x00\x32", $Identifier);
        $Poll->Encryption = VdsEncryption::Aes128;
        $this->assertSame(12 + 64, strlen($Poll->build(str_repeat("\x22", 16), $Iv, 64)));

        // Trennen aus dem Empfangspuffer
        $Buffer = $Raw . substr($Raw, 0, 20);
        $this->assertSame([$Raw], VdsFrameSecurIp::extract($Buffer));
        $this->assertSame(20, strlen($Buffer));
        $Buffer .= substr($Raw, 20);
        $this->assertSame([$Raw], VdsFrameSecurIp::extract($Buffer));
        $this->assertSame('', $Buffer);
        // Ein Rahmen des alten Stands (Schlüsselnummer und Länge) ist kein Kopf von VdS-SecurIP
        $this->assertFalse(VdsFrameSecurIp::looksLikeHeader("\x00\x00\x00\x0e"));
        $this->assertTrue(VdsFrameSecurIp::looksLikeHeader($Raw));
        $Buffer = "\x00\x00\x00\x0e" . str_repeat("\0", 14);
        try {
            VdsFrameSecurIp::extract($Buffer);
            $this->fail('Fremder Kopf wurde angenommen');
        } catch (FrameFormatException $Exception) {
            $this->assertSame('', $Buffer);
        }
        // Zu lange Nutzdaten
        $this->expectException(ProtocolException::class);
        (new VdsFrameSecurIp(VdsIk::Data, 1, 2, str_repeat('x', 0x400)))->build();
    }

    /**
     * Sätze nach VdS 2465-3, Werte aus den Beispielen der Richtlinie.
     */
    public function testRecords(): void
    {
        // Meldung: GMA-Nummer, Bereich, Adresse (2), Adresserweiterung, Meldungsart, Ereigniszähler (4), Meldepunktnummer (5)
        $Message = VdsMessage::extended(0x21, 0x0302, 0x14, 0x14, VdsAddressExtension::Input, 0x0535, '1400000000');
        $Record = VdsRecord::message($Message);
        $this->assertSame('1414030201210000053514' . '00000000', bin2hex($Record->Data));
        $Read = $Record->toMessage();
        $this->assertTrue($Read->Extended);
        $this->assertSame([0x21, 0x0302, 0x14, 0x14, 1, 0x0535, '1400000000'], [$Read->MessageType, $Read->Address, $Read->Area, $Read->Device, $Read->AddressExtension, $Read->EventCounter, $Read->PointNumber]);
        $this->assertSame([0x21, false], [$Read->kind(), $Read->isRestore()]);

        // Quittung: Rückmeldecode, danach der gespiegelte Inhalt
        $Ack = VdsRecord::acknowledge($Record, VdsAckCode::Positive);
        $this->assertSame([VdsRecordType::Acknowledge, '00' . bin2hex($Record->Data)], [$Ack->Type, bin2hex($Ack->Data)]);
        $this->assertSame(0x0302, $Ack->toMessage()->Address);
        $this->assertSame('03', bin2hex(VdsRecord::acknowledge($Record, VdsAckCode::Negative)->Data[0]));
        // Der alte Stand bleibt unverändert: 5 Bytes, Quittung ohne Rückmeldecode
        $Legacy = VdsRecord::message(new VdsMessage(0x22, 4));
        $this->assertSame('0004000122', bin2hex(VdsRecord::acknowledge($Legacy)->Data));
        $this->assertFalse($Legacy->toMessage()->Extended);

        // Datum und Uhrzeit in UTC mit Zeitversatz in Minuten (Beispiel: 14:02:52 UTC, +60 Minuten)
        $Time = gmmktime(14, 2, 52, 11, 27, 2015);
        $Record = VdsRecord::dateTimeUtc($Time, 60);
        $this->assertSame('0f140b1b0e0234003c', bin2hex($Record->Data));
        $this->assertSame($Time, $Record->toTimestamp(new DateTimeZone('Asia/Tokyo')));
        $this->assertSame('ffc4', bin2hex(substr(VdsRecord::dateTimeUtc($Time, -60)->Data, 7)));

        // Geräteidentifikation
        $Record = VdsRecord::deviceId(1, '185-22456-592', 'ABC-Hersteller', 'DE-1234', '12.4.28');
        $this->assertSame("\x01\x0d185-22456-592\x0eABC-Hersteller\x07DE-1234\x0712.4.28", $Record->Data);
        $this->assertSame(['Device' => 1, 'Serial' => '185-22456-592', 'Manufacturer' => 'ABC-Hersteller', 'Model' => 'DE-1234', 'Firmware' => '12.4.28'], $Record->toDeviceId());
        $this->assertNull((new VdsRecord(VdsRecordType::DeviceId, "\x01\x0dzu kurz"))->toDeviceId());
        $this->assertNull((new VdsRecord(VdsRecordType::DeviceId, ''))->toDeviceId());

        // Transportdienstkennung: Kennung, Verbindungsweg, Verbindungsart
        $this->assertSame('900101', bin2hex(VdsRecord::transportService(0x90, 1, 1)->Data));
        $this->assertSame('90', bin2hex(VdsRecord::transportService(0x90)->Data));
    }

    /**
     * Inbetriebnahme mit dem INIT_KEY: neuer MASTER_KEY, Bestätigung, eine Abfrage, danach trennt das Gerät.
     */
    public function testCommissioning(): void
    {
        foreach ([false, true] as $Direct) {
            $InitKey = random_bytes(32);
            // Das Gerät nutzt den eingetippten INIT_KEY entweder gedreht (wie die Empfangsstelle ihn führt) oder wie eingetippt.
            $Device = new VdsSecurIpDevice(self::Identifier, $Direct ? strrev($InitKey) : $InitKey, true, 0x500);
            $Device->KeyDirect = $Direct;
            $Session = $this->createSession(['Key' => $InitKey, 'Init' => true]);
            $Now = self::Start;
            $Log = $this->exchange($Session, $Device, $Session->connect($Now, 0x10), $Now);
            $this->assertSame(VdsSecurIpSession::PhaseKeyDelay, $Session->Phase);
            $this->assertSame(self::Identifier, $Session->Identifier);
            // Vor dem Schlüsselwechsel wartet die Empfangsstelle 2 bis 4 s
            $this->assertGreaterThanOrEqual($Now + 2.0, $Session->nextDue());
            $this->assertLessThanOrEqual($Now + 4.0, $Session->nextDue());
            $this->assertSame([], $Session->tick($Now + 1.9)->Send);
            $Now += 4.0;
            $Log = $this->exchange($Session, $Device, $Session->tick($Now), $Now);
            $this->assertSame(32, strlen($Log->NewMasterKey));
            $this->assertNotSame($InitKey, $Log->NewMasterKey);
            $this->assertSame($Device->Key, $Log->NewMasterKey, 'Beide Seiten haben denselben MASTER_KEY');
            $this->assertSame($Direct, $Log->KeyDirect);
            $this->assertFalse($Device->Init);
            $this->assertTrue($Device->Disconnected);
            $this->assertSame(1, $Device->Polls);
            $this->assertFalse($Log->Online);
            $this->assertSame([], $Log->Telegrams);
            // Trennt das Gerät nicht selbst, trennt die Empfangsstelle nach der Wartezeit
            $this->assertSame(VdsSecurIpSession::PhaseMasterDone, $Session->Phase);
            $Result = $Session->tick($Now + 10.0);
            $this->assertTrue($Result->Disconnect);
            $this->assertTrue($Session->isClosed());

            // Zweite Verbindung mit dem neuen MASTER_KEY und der gespeicherten Reihenfolge der Schlüsselbytes
            $Device->Disconnected = false;
            $Session = $this->createSession(['Key' => $Log->NewMasterKey, 'Init' => false, 'Direct' => $Log->KeyDirect]);
            $Log = $this->login($Session, $Device, $Now);
            $this->assertTrue($Log->Online);
            $this->assertSame(0, $Device->Errors, $Device->LastError);
        }
    }

    /**
     * Anmeldung mit dem MASTER_KEY: SESSION_KEY in der vom Gerät gewünschten Länge, Zeitabgleich, Überwachungszeit, Meldungserlaubnis.
     */
    public function testLoginAndPolling(): void
    {
        foreach ([VdsEncryption::Aes128, VdsEncryption::Aes256] as $Kind) {
            $Device = new VdsSecurIpDevice(self::Identifier, $this->MasterKey, false, 0x900);
            $Device->SessionKind = $Kind;
            $Session = $this->createSession(['Key' => $this->MasterKey, 'Init' => false, 'Direct' => false]);
            $Now = self::Start;
            $Log = $this->login($Session, $Device, $Now);
            $this->assertTrue($Log->Online);
            $this->assertTrue($Session->isOnline());
            $this->assertTrue($Device->Online);
            $this->assertSame($Kind, $Session->Encryption);
            $this->assertSame('', $Log->NewMasterKey);
            $this->assertSame(['Device' => 0, 'Serial' => 'SN-0001', 'Manufacturer' => 'Test', 'Model' => 'Simulator', 'Firmware' => '1.0'], $Log->DeviceInfo);
            $this->assertSame([], $Log->Telegrams);
            $this->assertSame(1, $Device->SessionKeys);
            $this->assertSame(70, $Device->SupervisionTime);
            // Zeitabgleich: Das Gerät bekam genau einen Satz 50H mit der Zeit der Empfangsstelle in UTC
            $Times = $Device->received(VdsRecordType::DateTime);
            $this->assertCount(1, $Times);
            $this->assertSame((int) $Now, $Times[0]->toTimestamp());
            // Danach ruht die Verbindung bis zur nächsten Abfrage
            $this->assertSame($Now + 30.0, $Session->nextDue());
            $this->assertSame([], $Session->tick($Now + 29.0)->Send);
            for ($Cycle = 0; $Cycle < 3; $Cycle++) {
                $Now += 30.0;
                $Result = $Session->tick($Now);
                $this->assertCount(1, $Result->Send);
                // Abfragen sind so lang wie eine übliche Meldung
                $this->assertSame(12 + 64, strlen($Result->Send[0]));
                $Log = $this->exchange($Session, $Device, $Result, $Now);
                $this->assertTrue($Log->Alive);
                $this->assertFalse($Log->Disconnect);
            }
            $this->assertSame(4, $Device->Polls);
            $this->assertSame(0, $Device->Errors, $Device->LastError);
        }
    }

    /**
     * Meldungen kommen mit der nächsten Abfrage, werden quittiert und lösen 3 bis 10 Abfragen ohne Pause aus.
     */
    public function testMessagesAndAcknowledge(): void
    {
        [$Session, $Device, $Now] = $this->createOnlinePair();
        $Device->queueMessage(VdsMessage::extended(0x22, 258, 3, 2), 'Büro', (int) $Now - 5);
        $Device->queueMessage(VdsMessage::extended(0xA2, 258, 3, 2), '', (int) $Now - 2);
        $Polls = $Device->Polls;
        $Now += 30.0;
        $Log = $this->exchange($Session, $Device, $Session->tick($Now), $Now);
        $this->assertCount(2, $Log->Telegrams);
        $this->assertSame(0, $Device->pending());
        $First = $Log->Telegrams[0];
        $this->assertSame(self::Identifier, $First->IdentNumber);
        $Message = $First->message();
        $this->assertSame([0x22, 258, 3, 2, 1, true], [$Message->MessageType, $Message->Address, $Message->Area, $Message->Device, $Message->EventCounter, $Message->Extended]);
        $this->assertSame('Büro', $First->text());
        $this->assertSame((int) $Now - 35, $First->timestamp());
        $this->assertTrue($Log->Telegrams[1]->message()->isRestore());
        // Quittungen: positiv, mit gespiegeltem Inhalt
        $Acks = $Device->received(VdsRecordType::Acknowledge);
        $this->assertCount(2, $Acks);
        $this->assertSame('00', bin2hex($Acks[0]->Data[0]));
        $this->assertSame(258, $Acks[0]->toMessage()->Address);
        // Danach 3 bis 10 Abfragen ohne Pause, erst dann wieder der normale Abstand
        $Extra = $Device->Polls - $Polls - 1;
        $this->assertGreaterThanOrEqual(3, $Extra);
        $this->assertLessThanOrEqual(10, $Extra);
        $this->assertSame($Now + 30.0, $Session->nextDue());
        $this->assertSame(0, $Device->Errors, $Device->LastError);
    }

    /**
     * Service Request: Das Gerät sendet zweimal hintereinander und wird sofort abgefragt.
     */
    public function testServiceRequest(): void
    {
        [$Session, $Device, $Now] = $this->createOnlinePair();
        $Device->queueMessage(VdsMessage::extended(0x21, 7));
        $Now += 5.0;
        $Result = $Session->receive($Device->serviceRequest(), $Now);
        $this->assertFalse($Result->Disconnect, implode(', ', $Result->Notes));
        $this->assertCount(1, $Result->Send);
        $Log = $this->exchange($Session, $Device, $Result, $Now);
        $this->assertCount(1, $Log->Telegrams);
        $this->assertSame(0x21, $Log->Telegrams[0]->message()->MessageType);
        $this->assertSame(0, $Device->pending());
        $this->assertSame($Now + 30.0, $Session->nextDue());
        // Ein leerer Service Request führt nur zu Abfragen
        $Now += 5.0;
        $Log = $this->exchange($Session, $Device, $Session->receive($Device->serviceRequest(), $Now), $Now);
        $this->assertSame([], $Log->Telegrams);
        $this->assertFalse($Log->Disconnect);
        $this->assertSame(0, $Device->Errors, $Device->LastError);
    }

    /**
     * Beide Lesarten des Empfangszählers der Sync Response werden angenommen.
     */
    public function testVariantsOfTheGuideline(): void
    {
        foreach ([false, true] as $RcPlusOne) {
            $Device = new VdsSecurIpDevice(self::Identifier, $this->MasterKey);
            $Device->SyncRcPlusOne = $RcPlusOne;
            $Session = $this->createSession(['Key' => $this->MasterKey, 'Init' => false, 'Direct' => false]);
            $Now = self::Start;
            $this->assertTrue($this->login($Session, $Device, $Now)->Online);
        }
    }

    /**
     * Jede Richtung ist eine eigene CBC-Kette (mit einem Gerät bestätigt): Der IV ist der letzte Chiffreblock
     * des vorigen verschlüsselten Telegramms derselben Richtung, am Anfang der IV aus dem Prä-IV.
     */
    public function testEachDirectionIsItsOwnChain(): void
    {
        $Key = random_bytes(32);
        $Iv0 = random_bytes(16);
        $Station = new VdsSecurIpChannel(0x10);
        $Device = new VdsSecurIpChannel(0x90);
        $Station->start($Iv0);
        $Device->start($Iv0);
        // Sync Response und die nächste Antwort des Geräts: zweites Telegramm mit dem letzten Block des ersten
        $First = $Device->build(VdsIk::ConnectResponse, "\x01", $Key, 0, false, 0x11);
        $this->assertTrue(VdsFrameSecurIp::parse($First, $Key, $Iv0)->ChecksumValid);
        $Station->accept($Station->parse($First, $Key), $First);
        // Das erste verschlüsselte Telegramm der Empfangsstelle beginnt mit dem ersten IV, nicht mit dem Block des Geräts
        $Request = $Station->build(VdsIk::Poll, "\x00\x1E", $Key);
        $this->assertTrue(VdsFrameSecurIp::parse($Request, $Key, $Iv0)->ChecksumValid);
        $Device->accept($Device->parse($Request, $Key), $Request);
        $Second = $Device->build(VdsIk::Poll, "\x00\x1E", $Key);
        $this->assertTrue(VdsFrameSecurIp::parse($Second, $Key, VdsFrameSecurIp::lastBlock($First))->ChecksumValid);
        $this->assertTrue($Station->parse($Second, $Key)->ChecksumValid);
    }

    public function testErrorsDisconnect(): void
    {
        // Unbekannter Identifikator
        $Device = new VdsSecurIpDevice('0000AABBCCDD', $this->MasterKey);
        $Session = $this->createSession(['Key' => $this->MasterKey, 'Init' => false]);
        $Log = $this->exchange($Session, $Device, $Session->connect(self::Start), self::Start);
        $this->assertSame('0000AABBCCDD', $Log->Rejected);
        $this->assertTrue($Log->Disconnect);
        $this->assertTrue($Session->isClosed());
        $this->assertNull($Session->nextDue());

        // Falscher MASTER_KEY
        $Device = new VdsSecurIpDevice(self::Identifier, random_bytes(32));
        $Session = $this->createSession(['Key' => $this->MasterKey, 'Init' => false]);
        $Log = $this->exchange($Session, $Device, $Session->connect(self::Start), self::Start);
        $this->assertTrue($Log->KeyMismatch);
        $this->assertTrue($Log->Disconnect);
        $this->assertSame('', $Log->Rejected);

        // Keine Antwort auf den Sync Request
        $Session = $this->createSession(['Key' => $this->MasterKey, 'Init' => false]);
        $Session->connect(self::Start);
        $this->assertSame(self::Start + 10.0, $Session->nextDue());
        $this->assertFalse($Session->tick(self::Start + 9.0)->Disconnect);
        $this->assertTrue($Session->tick(self::Start + 10.0)->Disconnect);

        // Wiederholtes Telegramm des Geräts (alte Daten eingespielt): Zähler und Verkettung passen nicht mehr
        [$Session, $Device, $Now] = $this->createOnlinePair();
        $Now += 30.0;
        $Answer = $Device->receive($Session->tick($Now)->Send[0]);
        $this->assertFalse($Session->receive($Answer, $Now)->Disconnect);
        $Now += 30.0;
        $Session->tick($Now);
        $Result = $Session->receive($Answer, $Now);
        $this->assertTrue($Result->Disconnect);
        $this->assertSame([], $Result->Telegrams);

        // Telegramm ohne Abfrage (kein Service Request)
        [$Session, $Device, $Now] = $this->createOnlinePair();
        $Poll = $Session->tick($Now + 30.0)->Send[0];
        $First = $Device->receive($Poll);
        $Session->receive($First, $Now + 30.0);
        [$Other, $OtherDevice] = $this->createOnlinePair();
        $this->assertTrue($Session->receive($OtherDevice->serviceRequest(), $Now + 31.0)->Disconnect);

        // Unverschlüsseltes Telegramm und fremder Kopf
        [$Session, $Device, $Now] = $this->createOnlinePair();
        $this->assertTrue($Session->receive((new VdsFrameSecurIp(VdsIk::Poll, 1, 2, '', (string) hex2bin(self::Identifier)))->build(), $Now)->Disconnect);
        [$Session, $Device, $Now] = $this->createOnlinePair();
        $this->assertTrue($Session->receive("\x00\x00\x00\x0e" . str_repeat("\0", 14), $Now)->Disconnect);
    }

    /**
     * Der SESSION_KEY wird nach 65536 Telegrammpaaren oder 7 Tagen gewechselt, der Zeitabgleich nach 25 Stunden wiederholt.
     */
    public function testSessionKeyChangeAndTimeSync(): void
    {
        [$Session, $Device, $Now] = $this->createOnlinePair();
        $Pairs = new ReflectionProperty($Session, 'Pairs');
        $Pairs->setValue($Session, VdsSecurIpSession::SessionKeyPairs);
        $Now += 30.0;
        $Log = $this->exchange($Session, $Device, $Session->tick($Now), $Now);
        $this->assertSame(2, $Device->SessionKeys);
        $this->assertContains('Session key confirmed', $Log->Notes);
        $this->assertTrue($Session->isOnline());
        $this->assertSame(0, $Pairs->getValue($Session));
        // Weiter mit dem neuen Schlüssel, auch mit einer Meldung
        $Device->queueMessage(VdsMessage::extended(0x23, 5));
        $Now += 30.0;
        $Log = $this->exchange($Session, $Device, $Session->tick($Now), $Now);
        $this->assertCount(1, $Log->Telegrams);

        // Nach 7 Tagen wieder ein Wechsel
        $Now += VdsSecurIpSession::SessionKeyLifetime;
        $this->exchange($Session, $Device, $Session->tick($Now), $Now);
        $this->assertSame(3, $Device->SessionKeys);

        // Nach 25 Stunden ohne Zeitabgleich folgt statt der Abfrage ein Satz 50H; er gilt nicht als Meldung
        $Device->AdoptTime = false;
        $Device->Clock = (int) $Now - 120;
        $Before = count($Device->received(VdsRecordType::DateTime));
        $Now += 30.0;
        $Log = $this->exchange($Session, $Device, $Session->tick($Now), $Now);
        $this->assertSame($Before + 1, count($Device->received(VdsRecordType::DateTime)));
        $this->assertSame([], $Log->Telegrams);
        $this->assertFalse($Log->Disconnect);
        $this->assertSame(0, $Device->Errors, $Device->LastError);
    }

    /**
     * Der Zustand lässt sich zwischen zwei Schritten speichern; MASTER_KEY und INIT_KEY stehen nicht darin.
     */
    public function testSerialization(): void
    {
        [$Session, $Device, $Now] = $this->createOnlinePair();
        $Stored = serialize($Session);
        $this->assertStringNotContainsString($this->MasterKey, $Stored);
        $Session = unserialize($Stored);
        $Session->setDevices([self::Identifier => ['Key' => $this->MasterKey, 'Init' => false, 'Direct' => false]]);
        $Device->queueMessage(VdsMessage::extended(0x22, 1));
        $Now += 30.0;
        $Log = $this->exchange($Session, $Device, $Session->tick($Now), $Now);
        $this->assertCount(1, $Log->Telegrams);
        $this->assertSame(0, $Device->Errors, $Device->LastError);
    }

    /**
     * Wahr, wenn sich das Telegramm mit Schlüssel und IV lesen lässt (Prüfsumme und Aufbau stimmen).
     */
    private function canRead(string $Raw, string $Key, string $Iv): bool
    {
        try {
            return VdsFrameSecurIp::parse($Raw, $Key, $Iv)->ChecksumValid;
        } catch (ProtocolException $Exception) {
            return false;
        }
    }

    private function createSession(array $Device): VdsSecurIpSession
    {
        $Session = new VdsSecurIpSession(30.0, 10.0);
        $Session->setDevices([self::Identifier => $Device]);
        return $Session;
    }

    /**
     * Verbindung mit abgeschlossener Anmeldung.
     *
     * @return array{0: VdsSecurIpSession, 1: VdsSecurIpDevice, 2: float}
     */
    private function createOnlinePair(): array
    {
        $Device = new VdsSecurIpDevice(self::Identifier, $this->MasterKey);
        $Session = $this->createSession(['Key' => $this->MasterKey, 'Init' => false, 'Direct' => false]);
        $Now = self::Start;
        $this->assertTrue($this->login($Session, $Device, $Now)->Online);
        return [$Session, $Device, $Now];
    }

    /**
     * Baut die Verbindung auf und wartet die Verzögerung vor dem Schlüsselwechsel ab.
     */
    private function login(VdsSecurIpSession $Session, VdsSecurIpDevice $Device, float &$Now): VdsSessionResult
    {
        $this->exchange($Session, $Device, $Session->connect($Now), $Now);
        $Now += 4.0;
        return $this->exchange($Session, $Device, $Session->tick($Now), $Now);
    }

    /**
     * Gibt die Telegramme der Empfangsstelle an das Gerät und dessen Antworten zurück, bis keine Seite mehr sendet.
     * Liefert die gesammelten Ergebnisse aller Schritte.
     */
    private function exchange(VdsSecurIpSession $Session, VdsSecurIpDevice $Device, VdsSessionResult $Result, float $Now): VdsSessionResult
    {
        $Log = new VdsSessionResult();
        for ($Round = 0; $Round < 100; $Round++) {
            array_push($Log->Telegrams, ...$Result->Telegrams);
            array_push($Log->Notes, ...$Result->Notes);
            $Log->Disconnect = $Log->Disconnect || $Result->Disconnect;
            $Log->Alive = $Log->Alive || $Result->Alive;
            $Log->Online = $Log->Online || $Result->Online;
            $Log->KeyMismatch = $Log->KeyMismatch || $Result->KeyMismatch;
            $Log->Rejected = ($Result->Rejected !== '') ? $Result->Rejected : $Log->Rejected;
            $Log->DeviceInfo = $Result->DeviceInfo ?? $Log->DeviceInfo;
            if ($Result->NewMasterKey !== '') {
                $Log->NewMasterKey = $Result->NewMasterKey;
                $Log->KeyDirect = $Result->KeyDirect;
            }
            if (count($Result->Send) === 0) {
                break;
            }
            $Answer = $Device->receive(implode('', $Result->Send));
            if ($Answer === '') {
                break;
            }
            $Result = $Session->receive($Answer, $Now);
        }
        return $Log;
    }
}
