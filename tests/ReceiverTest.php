<?php

declare(strict_types=1);

include_once __DIR__ . '/stubs/autoload.php';
require_once __DIR__ . '/../libs/DC09Protocol.php';

use PHPUnit\Framework\TestCase;
use SIADC09\Field;
use SIADC09\Frame;
use SIADC09\FrameBuilder;
use SIADC09\GUID;
use SIADC09\MessageType;
use SIADC09\ReceiverFunction;
use SIADC09\UnknownAccount;

/**
 * Tests des DC09 Receivers mit den Socket-Stubs und einem Test-Kind.
 */
class ReceiverTest extends TestCase
{
    private const Host = '192.0.2.10';
    private const Port = 52000;
    private const KeyHex = '000102030405060708090A0B0C0D0E0F';
    private const Key256Hex = '00112233445566778899AABBCCDDEEFF00112233445566778899AABBCCDDEEFF';
    /** Konten: 1111 ohne Schlüssel, 2222 mit AES-128, 3333 mit AES-256 und großem Zeitfenster */
    private const Accounts = [
        ['Account' => '1111', 'Key' => '', 'WindowPast' => 40, 'WindowFuture' => 20],
        ['Account' => '2222', 'Key' => self::KeyHex, 'WindowPast' => 40, 'WindowFuture' => 20],
        ['Account' => 'abc3333', 'Key' => self::Key256Hex, 'WindowPast' => 3600, 'WindowFuture' => 3600]
    ];

    private int $Socket;
    private int $Receiver;
    private int $Child;

    public function setUp(): void
    {
        IPS\Kernel::reset();
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/../library.json');
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/stubs/IOStubs/library.json');
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/TestModules/library.json');
        parent::setUp();
        $this->Socket = IPS_CreateInstance(GUID::ServerSocket);
        IPS_SetConfiguration($this->Socket, json_encode(['Open' => true, 'Port' => '12300']));
        IPS_ApplyChanges($this->Socket);
        $this->Receiver = IPS_CreateInstance(GUID::Receiver);
        IPS_ConnectInstance($this->Receiver, $this->Socket);
        $this->Configure(['Accounts' => json_encode(self::Accounts)]);
        $this->Child = IPS_CreateInstance(json_decode(file_get_contents(__DIR__ . '/TestModules/TestChild/module.json'), true)['id']);
        IPS_ConnectInstance($this->Child, $this->Receiver);
    }

    public function testStatusAndSummary(): void
    {
        $this->assertSame(IS_ACTIVE, IPS_GetInstance($this->Receiver)['InstanceStatus']);
        $this->assertSame('TCP 12300', IPS_GetObject($this->Receiver)['ObjectSummary']);
        // Feste Einstellungen des Server Sockets, auch beim Anlegen über die Konsole
        $Fixed = ['UseSSL' => false, 'LogConnections' => false, 'SilenceErrors' => true];
        $this->assertSame($Fixed, json_decode(IPS_GetConfigurationForParent($this->Receiver), true));
        $Parents = json_decode(IPS\InstanceManager::getInstanceInterface($this->Receiver)->GetCompatibleParents(), true);
        $this->assertSame(['Open' => true] + $Fixed, $Parents['modules'][0]['initial']);
        $this->assertSame(['Open' => true, 'BindIP' => '0.0.0.0'], $Parents['modules'][1]['initial']);
    }

    public function testUdpParent(): void
    {
        $Socket = IPS_CreateInstance(GUID::UDPSocket);
        IPS_SetConfiguration($Socket, json_encode(['Open' => true, 'BindPort' => 12301]));
        IPS_ApplyChanges($Socket);
        IPS_DisconnectInstance($this->Receiver);
        IPS_ConnectInstance($this->Receiver, $Socket);
        IPS_ApplyChanges($this->Receiver);
        $this->Socket = $Socket;
        $this->assertSame('UDP 12301', IPS_GetObject($this->Receiver)['ObjectSummary']);
        // Der UDP Socket bekommt keine festen Einstellungen
        $this->assertSame('{}', IPS_GetConfigurationForParent($this->Receiver));

        // Ein Rahmen je Paket, mit und ohne CR am Ende
        $Raw = FrameBuilder::event(MessageType::SiaDcs, 7, '1111', 'Nri1/BA007');
        $this->Receive(['DataID' => GUID::UDPReceive, 'Buffer' => bin2hex($Raw), 'ClientIP' => self::Host, 'ClientPort' => self::Port, 'Broadcast' => 0]);
        $this->Receive(['DataID' => GUID::UDPReceive, 'Buffer' => bin2hex(rtrim($Raw)), 'ClientIP' => self::Host, 'ClientPort' => self::Port, 'Broadcast' => 0]);
        $Sent = $this->Sent();
        $this->assertCount(2, $Sent);
        $this->assertSame([MessageType::Ack, '0007'], [$Sent[0]->Type, $Sent[0]->Sequence]);
        $this->assertCount(2, $this->Dispatched());
    }

    public function testUnencryptedMessage(): void
    {
        $Time = time();
        $this->Tcp(FrameBuilder::event(MessageType::SiaDcs, 12, '1111', 'Nri2/BA007^Flur^', '', '1', '2', $Time, [['Id' => 'M', 'Value' => '0026B9E4268B']]));
        $Sent = $this->Sent();
        $this->assertCount(1, $Sent);
        $this->assertFalse($Sent[0]->Encrypted);
        $this->assertTrue($Sent[0]->isCrcValid());
        $this->assertTrue($Sent[0]->isLengthValid());
        $this->assertSame([MessageType::Ack, '0012', '1', '2', '1111'], [$Sent[0]->Type, $Sent[0]->Sequence, $Sent[0]->Receiver, $Sent[0]->Line, $Sent[0]->Account]);

        $Messages = $this->Dispatched();
        $this->assertCount(1, $Messages);
        $Message = $Messages[0];
        $this->assertSame(GUID::ToChildren, $Message['DataID']);
        $this->assertSame('1111', $Message[Field::Account]);
        $this->assertSame(MessageType::SiaDcs, $Message[Field::Type]);
        $this->assertSame('0012', $Message[Field::Sequence]);
        $this->assertSame('1', $Message[Field::Receiver]);
        $this->assertSame('2', $Message[Field::Line]);
        $this->assertFalse($Message[Field::Encrypted]);
        $this->assertSame($Time, $Message[Field::Timestamp]);
        $this->assertEqualsWithDelta(time(), $Message[Field::Received], 2);
        $this->assertSame('Nri2/BA007^Flur^', $Message[Field::Data]);
        $this->assertSame([['Id' => 'M', 'Value' => '0026B9E4268B']], $Message[Field::ExtendedData]);
        $this->assertSame(self::Host, $Message[Field::ClientIP]);
        $this->assertCount(1, $Message[Field::Events]);
        $Event = $Message[Field::Events][0];
        $this->assertSame(['BA', 'N', '2', '007', 'Flur'], [$Event['Code'], $Event['Qualifier'], $Event['Area'], $Event['Zone'], $Event['Text']]);
    }

    public function testEncryptedMessage(): void
    {
        $Key = hex2bin(self::KeyHex);
        $this->Tcp(FrameBuilder::event(MessageType::AdmCid, 9999, '2222', '1130 01 005', $Key));
        $Sent = $this->Sent();
        $this->assertCount(1, $Sent);
        $this->assertTrue($Sent[0]->Encrypted);
        $this->assertSame([MessageType::Ack, '9999', '2222'], [$Sent[0]->Type, $Sent[0]->Sequence, $Sent[0]->Account]);
        $Sent[0]->decode($Key);
        $this->assertEqualsWithDelta(time(), $Sent[0]->Timestamp, 2);

        $Messages = $this->Dispatched();
        $this->assertCount(1, $Messages);
        $this->assertTrue($Messages[0][Field::Encrypted]);
        $this->assertSame('1130 01 005', $Messages[0][Field::Data]);
        $this->assertSame(['130', '1', '01', '005'], [$Messages[0][Field::Events][0]['Code'], $Messages[0][Field::Events][0]['Qualifier'], $Messages[0][Field::Events][0]['Area'], $Messages[0][Field::Events][0]['Zone']]);

        // AES-256, Konto in der Liste klein geschrieben
        $Key = hex2bin(self::Key256Hex);
        $this->Tcp(FrameBuilder::event(MessageType::Supervision, 0, 'ABC3333', '', $Key));
        $Sent = $this->Sent();
        $this->assertSame([MessageType::Ack, 'ABC3333'], [$Sent[0]->Type, $Sent[0]->Account]);
        $Sent[0]->decode($Key);
        $Messages = $this->Dispatched();
        $this->assertSame([MessageType::Supervision, []], [$Messages[0][Field::Type], $Messages[0][Field::Events]]);
    }

    public function testTcpStream(): void
    {
        $First = FrameBuilder::event(MessageType::SiaDcs, 1, '1111', 'Nri1/CL501');
        $Second = FrameBuilder::event(MessageType::SiaDcs, 2, '1111', 'Nri1/OP501');
        $Third = FrameBuilder::event(MessageType::SiaDcs, 3, '1111', 'Nri1/BA001');
        $this->Tcp('', 1);
        $this->Tcp(substr($First, 0, 15));
        $this->assertCount(0, $this->Sent());
        // Derselbe Client auf anderem Port ist eine eigene Verbindung.
        $this->Tcp($Third, 0, self::Port + 1);
        $this->assertSame(['0003'], array_map(fn ($Frame) => $Frame->Sequence, $this->Sent()));
        $this->Tcp(substr($First, 15) . $Second);
        $this->assertSame(['0001', '0002'], array_map(fn ($Frame) => $Frame->Sequence, $this->Sent()));
        $this->assertSame(['BA', 'CL', 'OP'], array_map(fn ($Message) => $Message[Field::Events][0]['Code'], $this->Dispatched()));
        // Ein halber Rahmen wird beim Trennen verworfen.
        $this->Tcp(substr($First, 0, 15));
        $this->Tcp('', 2);
        $this->Tcp(substr($First, 15));
        $this->assertCount(0, $this->Sent());
    }

    public function testUnknownAccount(): void
    {
        $this->Tcp(FrameBuilder::event(MessageType::SiaDcs, 5, '9999', 'Nri1/BA001'));
        $Sent = $this->Sent();
        $this->assertCount(1, $Sent);
        $this->assertSame([MessageType::Duh, '0005', '9999', false], [$Sent[0]->Type, $Sent[0]->Sequence, $Sent[0]->Account, $Sent[0]->Encrypted]);
        // Verschlüsselt und unbekannt: DUH geht unverschlüsselt raus.
        $this->Tcp(FrameBuilder::event(MessageType::SiaDcs, 6, '8888', 'Nri1/BA001', hex2bin(self::KeyHex)));
        $Sent = $this->Sent();
        $this->assertSame([MessageType::Duh, '0006', '8888', false], [$Sent[0]->Type, $Sent[0]->Sequence, $Sent[0]->Account, $Sent[0]->Encrypted]);
        $this->assertCount(0, $this->Dispatched());

        $this->Configure(['UnknownAccount' => UnknownAccount::Ignore]);
        $this->Tcp(FrameBuilder::event(MessageType::SiaDcs, 5, '9999', 'Nri1/BA001'));
        $this->Tcp(FrameBuilder::event(MessageType::SiaDcs, 6, '8888', 'Nri1/BA001', hex2bin(self::KeyHex)));
        $this->assertCount(0, $this->Sent());
        $this->assertCount(0, $this->Dispatched());
    }

    public function testAccountOnlyInPayload(): void
    {
        $this->Tcp(FrameBuilder::wrap('"SIA-DCS"0044R1L1[#1111|Nri1/CL501]'));
        $Sent = $this->Sent();
        $this->assertSame([MessageType::Ack, '0044', '1111'], [$Sent[0]->Type, $Sent[0]->Sequence, $Sent[0]->Account]);
        $this->assertSame('1111', $this->Dispatched()[0][Field::Account]);
    }

    public function testWrongKey(): void
    {
        $this->Tcp(FrameBuilder::event(MessageType::SiaDcs, 5, '2222', 'Nri1/BA001', hex2bin('FF0102030405060708090A0B0C0D0E0F')));
        $this->assertCount(0, $this->Sent());
        $this->assertCount(0, $this->Dispatched());
        $Log = IPS\LogServer::getLogMessages((string) $this->Receiver);
        $this->assertCount(1, $Log);
        $this->assertSame(KL_WARNING, $Log[0]['Type']);
        $this->assertStringContainsString('2222', $Log[0]['Message']);
    }

    public function testEncryptionMismatch(): void
    {
        // Unverschlüsselt an ein Konto mit Schlüssel
        $this->Tcp(FrameBuilder::event(MessageType::SiaDcs, 5, '2222', 'Nri1/BA001'));
        $Sent = $this->Sent();
        $this->assertSame([MessageType::Duh, false], [$Sent[0]->Type, $Sent[0]->Encrypted]);
        // Verschlüsselt an ein Konto ohne Schlüssel
        $this->Tcp(FrameBuilder::event(MessageType::SiaDcs, 6, '1111', 'Nri1/BA001', hex2bin(self::KeyHex)));
        $Sent = $this->Sent();
        $this->assertSame([MessageType::Duh, false], [$Sent[0]->Type, $Sent[0]->Encrypted]);
        $this->assertCount(0, $this->Dispatched());
    }

    public function testTimeWindow(): void
    {
        $Key = hex2bin(self::KeyHex);
        foreach ([-41, 21] as $Offset) {
            $this->Tcp(FrameBuilder::event(MessageType::SiaDcs, 5, '2222', 'Nri1/BA001', $Key, '', '0', time() + $Offset));
            $Sent = $this->Sent();
            $this->assertCount(1, $Sent);
            $this->assertSame([MessageType::Nak, '0000', false, ''], [$Sent[0]->Type, $Sent[0]->Sequence, $Sent[0]->Encrypted, $Sent[0]->Account]);
            $Sent[0]->decode();
            $this->assertEqualsWithDelta(time(), $Sent[0]->Timestamp, 2);
        }
        $this->assertCount(0, $this->Dispatched());
        // Auch unverschlüsselte Meldungen mit Zeitstempel werden geprüft, ohne Zeitstempel nicht.
        $this->Tcp(FrameBuilder::event(MessageType::SiaDcs, 5, '1111', 'Nri1/BA001', '', '', '0', time() - 100));
        $this->assertSame(MessageType::Nak, $this->Sent()[0]->Type);
        $this->Tcp(FrameBuilder::event(MessageType::SiaDcs, 5, '1111', 'Nri1/BA001'));
        $this->assertSame(MessageType::Ack, $this->Sent()[0]->Type);
        // Das Zeitfenster gilt je Konto.
        $this->Tcp(FrameBuilder::event(MessageType::SiaDcs, 5, 'ABC3333', 'Nri1/BA001', hex2bin(self::Key256Hex), '', '0', time() - 3000));
        $this->assertSame(MessageType::Ack, $this->Sent()[0]->Type);
    }

    public function testInvalidFrames(): void
    {
        $Raw = FrameBuilder::event(MessageType::SiaDcs, 5, '1111', 'Nri1/BA001');
        // Falsche Prüfsumme
        $this->Tcp("\n0000" . substr($Raw, 5));
        // Kein DC-09
        $this->Tcp("\nGET / HTTP/1.1\r");
        // Antworten gehören nicht an einen Empfänger.
        $this->Tcp(FrameBuilder::nak(time()));
        $this->assertCount(0, $this->Sent());
        $this->assertCount(0, $this->Dispatched());
        // Falsche Länge wird angenommen.
        $Body = substr(trim($Raw), 8);
        $this->Tcp("\n" . substr($Raw, 1, 4) . 'FFFF' . $Body . "\r");
        $this->assertSame(MessageType::Ack, $this->Sent()[0]->Type);
        $this->assertCount(1, $this->Dispatched());
        // Nutzlast eines bekannten Kontos nicht lesbar
        $this->Tcp(FrameBuilder::wrap('"ADM-CID"0001L0#1111[#1111|Nri1/BA001]'));
        $this->assertSame(MessageType::Duh, $this->Sent()[0]->Type);
        $Key = hex2bin(self::KeyHex);
        $this->Tcp(FrameBuilder::event(MessageType::AdmCid, 2, '2222', 'Nri1/BA001', $Key));
        $Sent = $this->Sent();
        $this->assertSame([MessageType::Duh, true], [$Sent[0]->Type, $Sent[0]->Encrypted]);
        $Sent[0]->decode($Key);
        $this->assertCount(0, $this->Dispatched());
    }

    public function testDuplicate(): void
    {
        $Raw = FrameBuilder::event(MessageType::SiaDcs, 5, '2222', 'Nri1/BA001', hex2bin(self::KeyHex));
        $this->Tcp($Raw);
        $this->Tcp($Raw);
        $this->assertSame([MessageType::Ack, MessageType::Ack], array_map(fn ($Frame) => $Frame->Type, $this->Sent()));
        $this->assertCount(1, $this->Dispatched());
        // Die nächste Sequenz ist eine neue Meldung.
        $this->Tcp(FrameBuilder::event(MessageType::SiaDcs, 6, '2222', 'Nri1/BA001', hex2bin(self::KeyHex)));
        $this->assertCount(1, $this->Dispatched());
        // Lebenszeichen ohne Zeitstempel gleichen sich und werden jedes Mal verteilt.
        $Raw = FrameBuilder::event(MessageType::Supervision, 0, '1111', '');
        $this->Tcp($Raw);
        $this->Tcp($Raw);
        $this->assertCount(2, $this->Dispatched());
    }

    public function testKeyExchangeDataIsNotDistributed(): void
    {
        $this->Tcp(FrameBuilder::event(MessageType::SiaDcs, 5, '1111', 'Nri1/RP000', '', '', '0', null, [['Id' => 'K', 'Value' => 'AAAAAAAAAAAAAAAA'], ['Id' => 'M', 'Value' => '0026B9E4268B']]));
        $this->assertSame([['Id' => 'M', 'Value' => '0026B9E4268B']], $this->Dispatched()[0][Field::ExtendedData]);
    }

    /**
     * Texte in ISO-8859-1 (nach einem Mitschnitt, Zusatzdaten Z) kommen als UTF-8 bei den Kindern an.
     */
    public function testLatin1TextIsDistributedAsUtf8(): void
    {
        $Text = "Typ 1234 V1.00;;;;\xDCberfall";
        $this->Tcp(FrameBuilder::event(MessageType::AdmCid, 1, '1111', '1120 00 003', '', '', '0', time(), [['Id' => 'Z', 'Value' => $Text]]));
        $this->assertSame(MessageType::Ack, $this->Sent()[0]->Type);
        $Messages = $this->Dispatched();
        $this->assertCount(1, $Messages);
        $this->assertSame([['Id' => 'Z', 'Value' => 'Typ 1234 V1.00;;;;Überfall']], $Messages[0][Field::ExtendedData]);
        $this->assertSame('120', $Messages[0][Field::Events][0]['Code']);
    }

    public function testInvalidAccountList(): void
    {
        $Lists = [
            [['Account' => '11', 'Key' => '', 'WindowPast' => 40, 'WindowFuture' => 20]],
            [['Account' => '1111', 'Key' => 'AAAAAAAAAAAAAAAA', 'WindowPast' => 40, 'WindowFuture' => 20]],
            [['Account' => '1111', 'Key' => '', 'WindowPast' => 40, 'WindowFuture' => 20], ['Account' => '1111', 'Key' => '', 'WindowPast' => 40, 'WindowFuture' => 20]]
        ];
        foreach ($Lists as $Index => $List) {
            $this->Configure(['Accounts' => json_encode($List)]);
            $this->assertSame(201, IPS_GetInstance($this->Receiver)['InstanceStatus'], 'Liste ' . $Index);
        }
        $this->Configure(['Accounts' => json_encode(self::Accounts)]);
        $this->assertSame(IS_ACTIVE, IPS_GetInstance($this->Receiver)['InstanceStatus']);
        $this->Configure(['Accounts' => '[]']);
        $this->assertSame(IS_ACTIVE, IPS_GetInstance($this->Receiver)['InstanceStatus']);
    }

    public function testGetAccounts(): void
    {
        $this->Tcp(FrameBuilder::event(MessageType::SiaDcs, 5, '2222', 'Nri1/BA001', hex2bin(self::KeyHex)));
        $this->Tcp(FrameBuilder::event(MessageType::AdmCid, 5, '9999', '1130 01 005'));
        $Json = IPS\InstanceManager::getInstanceInterface($this->Child)->Ask(ReceiverFunction::GetAccounts);
        $this->assertStringNotContainsStringIgnoringCase(self::KeyHex, $Json);
        $Result = json_decode($Json, true);
        $this->assertSame(['1111', '2222', 'ABC3333'], $Result['Configured']);
        $this->assertSame(['2222', '9999'], array_column($Result['Seen'], Field::Account));
        $this->assertSame([true, MessageType::SiaDcs, true, self::Host], [$Result['Seen'][0]['Known'], $Result['Seen'][0][Field::Type], $Result['Seen'][0][Field::Encrypted], $Result['Seen'][0][Field::ClientIP]]);
        $this->assertSame([false, MessageType::AdmCid, false], [$Result['Seen'][1]['Known'], $Result['Seen'][1][Field::Type], $Result['Seen'][1][Field::Encrypted]]);
        $this->assertArrayNotHasKey('Hash', $Result['Seen'][0]);
    }

    public function testDebugHasNoKey(): void
    {
        ob_start();
        IPS_EnableDebug($this->Receiver, 60);
        $this->Tcp(FrameBuilder::event(MessageType::SiaDcs, 5, '2222', 'Nri1/BA001', hex2bin(self::KeyHex)));
        $this->Tcp(FrameBuilder::event(MessageType::SiaDcs, 5, '2222', 'Nri1/BA001', hex2bin('FF0102030405060708090A0B0C0D0E0F')));
        // Die Stubs geben Debug-Meldungen zusätzlich aus; die Ausgabe wird mitgeprüft.
        $Debug = ob_get_clean() . json_encode(IPS\DebugServer::getDebugMessages($this->Receiver));
        $this->assertStringContainsString('Counters', $Debug);
        $this->assertStringNotContainsStringIgnoringCase(self::KeyHex, $Debug);
        $this->assertStringNotContainsString(addcslashes(hex2bin(self::KeyHex), "\0..\37"), $Debug);
    }

    public function testFormAndLocale(): void
    {
        $Folder = __DIR__ . '/../DC09Receiver';
        $Form = json_decode(file_get_contents($Folder . '/form.json'), true);
        $Locale = json_decode(file_get_contents($Folder . '/locale.json'), true)['translations']['de'];
        $Module = json_decode(file_get_contents($Folder . '/module.json'), true);
        $this->assertArrayHasKey($Module['name'], $Locale);

        // Jede Beschriftung ist übersetzt.
        $Captions = [];
        array_walk_recursive($Form, function ($Value, $Key) use (&$Captions)
        {
            if ($Key === 'caption') {
                $Captions[] = $Value;
            }
        });
        $this->assertNotEmpty($Captions);
        foreach ($Captions as $Caption) {
            $this->assertArrayHasKey($Caption, $Locale);
        }
        // Jeder übersetzte Text des Moduls steht in der locale.json.
        preg_match_all('/Translate\(\'([^\']+)\'\)/', file_get_contents($Folder . '/module.php'), $Matches);
        $this->assertNotEmpty($Matches[1]);
        foreach ($Matches[1] as $Text) {
            $this->assertArrayHasKey($Text, $Locale);
        }

        // Die Kontenliste speichert alle Spalten, und die Eingabe wird per Regex geprüft.
        $List = array_values(array_filter($Form['elements'], fn ($Element) => ($Element['name'] ?? '') === 'Accounts'))[0];
        $Columns = array_column($List['columns'], null, 'name');
        $this->assertSame(['Account', 'Key', 'WindowPast', 'WindowFuture'], array_keys($Columns));
        foreach ($Columns as $Column) {
            $this->assertArrayHasKey('edit', $Column);
            $this->assertArrayHasKey('add', $Column);
        }
        $KeyPattern = '/' . $Columns['Key']['edit']['validate'] . '/';
        foreach (['' => 1, self::KeyHex => 1, self::Key256Hex => 1, str_repeat('ab', 24) => 1, 'AAAAAAAAAAAAAAAA' => 0, self::KeyHex . '0' => 0, str_repeat('Z', 32) => 0] as $Key => $Expected) {
            $this->assertSame($Expected, preg_match($KeyPattern, (string) $Key), (string) $Key);
        }
        $AccountPattern = '/' . $Columns['Account']['edit']['validate'] . '/';
        foreach (['123' => 1, 'abcDEF0123456789' => 1, '12' => 0, '12345678901234567' => 0, 'XYZ' => 0] as $Account => $Expected) {
            $this->assertSame($Expected, preg_match($AccountPattern, (string) $Account), (string) $Account);
        }
    }

    public function testKernelRunlevelIsChecked(): void
    {
        // Die Stubs liefern immer KR_READY, daher wird der Schutz im Quelltext geprüft.
        $Source = file_get_contents(__DIR__ . '/../DC09Receiver/module.php');
        $this->assertSame(2, substr_count($Source, 'IPS_GetKernelRunlevel() != KR_READY'));
        $this->assertStringContainsString('IPS_KERNELSTARTED', $Source);
    }

    public function testDiagnostics(): void
    {
        $Key = hex2bin(self::KeyHex);
        $this->Tcp(FrameBuilder::event(MessageType::AdmCid, 1, '1111', '1130 01 005'));
        $this->Tcp(FrameBuilder::event(MessageType::AdmCid, 2, '2222', '1130 01 006', $Key));
        $this->Tcp(FrameBuilder::event(MessageType::SiaDcs, 3, '2222', 'Nri1/BA001', hex2bin('FF0102030405060708090A0B0C0D0E0F')));
        $this->Tcp(FrameBuilder::event(MessageType::SiaDcs, 4, '9999', 'Nri1/BA001'));
        $this->Tcp("\nkein Rahmen\r");
        $Url = DC09_GetDiagnostics($this->Receiver);
        $this->assertStringStartsWith('data:application/json;base64,', $Url);
        $Json = base64_decode(substr($Url, strlen('data:application/json;base64,')), true);
        $Data = json_decode($Json, true);
        $this->assertIsArray($Data);
        // Schlüssel sind nie enthalten, weder als Hex noch als Bytes
        $this->assertStringNotContainsStringIgnoringCase(self::KeyHex, $Json);
        $this->assertStringNotContainsStringIgnoringCase(self::Key256Hex, $Json);
        $this->assertSame(['Account' => '2222', 'KeyBits' => 128, 'WindowPast' => 40, 'WindowFuture' => 20], $Data['Accounts'][1]);
        $this->assertSame(256, $Data['Accounts'][2]['KeyBits']);
        $this->assertSame(0, $Data['Accounts'][0]['KeyBits']);
        $this->assertSame('12300', (string) $Data['Parent']['Port']);

        $Frames = $Data['Frames'];
        $this->assertCount(5, $Frames);
        $this->assertSame('Accepted', $Frames[0]['Result']);
        $this->assertSame(self::Host . ':' . self::Port, $Frames[0]['Client']);
        $this->assertStringContainsString('"ACK"', $Frames[0]['Response']);
        $this->assertArrayNotHasKey('Plain', $Frames[0]);
        // Verschlüsselte Meldung: der entschlüsselte Inhalt steht in den Diagnosedaten
        $this->assertSame('Accepted', $Frames[1]['Result']);
        $this->assertStringContainsString('|1130 01 006]', $Frames[1]['Plain']);
        $this->assertStringContainsString(bin2hex('|1130 01 006]'), $Frames[1]['PlainHex']);
        // Falscher Schlüssel, unbekanntes Konto, kein Rahmen
        $this->assertStringStartsWith('Rejected', $Frames[2]['Result']);
        $this->assertSame('', $Frames[2]['Response']);
        $this->assertStringStartsWith('Rejected', $Frames[3]['Result']);
        $this->assertStringContainsString('"DUH"', $Frames[3]['Response']);
        $this->assertStringStartsWith('Rejected', $Frames[4]['Result']);

        // Höchstens 50 Rahmen, die Diagnosedaten überstehen eine Änderung der Konfiguration
        for ($i = 10; $i < 70; $i++) {
            $this->Tcp(FrameBuilder::event(MessageType::AdmCid, $i, '1111', '1130 01 005'));
        }
        $this->Configure(['UnknownAccount' => 1]);
        $Url = DC09_GetDiagnostics($this->Receiver);
        $Data = json_decode(base64_decode(substr($Url, strlen('data:application/json;base64,'))), true);
        $this->assertCount(50, $Data['Frames']);
        $this->assertStringContainsString('"ADM-CID"0069', $Data['Frames'][49]['Frame']);
    }

    public function testDiagnosticsButton(): void
    {
        $Form = json_decode(file_get_contents(__DIR__ . '/../DC09Receiver/form.json'), true);
        $Button = $Form['actions'][0];
        $this->assertSame('Button', $Button['type']);
        $this->assertSame('echo DC09_GetDiagnostics($id);', $Button['onClick']);
        $this->assertStringEndsWith('.json', $Button['download']);
    }

    private function Configure(array $Config): void
    {
        $Current = json_decode(IPS_GetConfiguration($this->Receiver), true);
        IPS_SetConfiguration($this->Receiver, json_encode(array_merge($Current, $Config)));
        IPS_ApplyChanges($this->Receiver);
    }

    private function Receive(array $Data): void
    {
        IPS\InstanceManager::getInstanceInterface($this->Receiver)->ReceiveData(json_encode($Data));
    }

    private function Tcp(string $Data, int $Type = 0, int $Port = self::Port): void
    {
        $this->Receive(['DataID' => GUID::SocketReceive, 'Type' => $Type, 'Buffer' => bin2hex($Data), 'ClientIP' => self::Host, 'ClientPort' => $Port]);
    }

    /**
     * Liefert die seit dem letzten Aufruf an den Socket gesendeten Antworten.
     *
     * @return Frame[]
     */
    private function Sent(): array
    {
        $Socket = IPS\InstanceManager::getInstanceInterface($this->Socket);
        $Frames = [];
        while ($Socket->HasPacket()) {
            $Packet = $Socket->PopPacket();
            $this->assertSame(self::Host, $Packet['ClientIP']);
            $this->assertSame(0, $Packet['Type']);
            // Der Stub reicht den Puffer an den (nicht strikten) Socket bereits als Bytes weiter.
            $Raw = $Packet['Buffer'];
            $this->assertSame("\n", $Raw[0]);
            $this->assertSame("\r", substr($Raw, -1));
            $Frames[] = Frame::parse($Raw);
        }
        return $Frames;
    }

    /**
     * Liefert die seit dem letzten Aufruf an das Kind verteilten Meldungen.
     */
    private function Dispatched(): array
    {
        $Child = IPS\InstanceManager::getInstanceInterface($this->Child);
        $Messages = $Child->Received;
        $Child->Received = [];
        return $Messages;
    }
}
