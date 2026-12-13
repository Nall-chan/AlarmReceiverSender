<?php

declare(strict_types=1);

include_once __DIR__ . '/stubs/autoload.php';
require_once __DIR__ . '/../libs/DC09Protocol.php';
require_once __DIR__ . '/../libs/VdsProtocol.php';

use PHPUnit\Framework\TestCase;
use SIADC09\Field;
use SIADC09\GUID;
use SIADC09\MessageType;
use SIADC09\ReceiverFunction;
use SIADC09\VdsDevice;
use SIADC09\VdsFrameS2;
use SIADC09\VdsIk;
use SIADC09\VdsMessage;
use SIADC09\VdsRecord;
use SIADC09\VdsRecordType;

/**
 * Tests des VdS 2465 Receivers mit dem Socket-Stub, einem Test-Kind, einer Alarmzentrale und dem simulierten Gerät.
 */
class VdsReceiverTest extends TestCase
{
    private const Host = '192.0.2.20';
    private const Port = 53000;
    private const KeyHex = '30313233343536373839414243444546';
    private const KeyNumber = 7;
    /** Geräte: 123456 unverschlüsselt, 654321 mit Schlüsselnummer 7 */
    private const Devices = [
        ['Account' => '123456', 'KeyNumber' => 0, 'Key' => ''],
        ['Account' => '654321', 'KeyNumber' => self::KeyNumber, 'Key' => self::KeyHex]
    ];

    private int $Socket;
    private int $Receiver;
    private int $Child;
    private int $Panel;
    private float $Time = 1000000.0;
    /** @var array<int, array> Pakete je Verbindung, die noch kein Gerät abgeholt hat */
    private array $Waiting = [];

    public function setUp(): void
    {
        IPS\Kernel::reset();
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/../library.json');
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/stubs/IOStubs/library.json');
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/TestModules/library.json');
        parent::setUp();
        VdS2465Receiver::$Clock = fn (): float => $this->Time;
        $this->Socket = IPS_CreateInstance(GUID::ServerSocket);
        IPS_SetConfiguration($this->Socket, json_encode(['Open' => true, 'Port' => '3948']));
        IPS_ApplyChanges($this->Socket);
        $this->Receiver = IPS_CreateInstance(GUID::VdsReceiver);
        IPS_ConnectInstance($this->Receiver, $this->Socket);
        $this->Configure(['Devices' => json_encode(self::Devices)]);
        $this->Child = IPS_CreateInstance(json_decode(file_get_contents(__DIR__ . '/TestModules/TestChild/module.json'), true)['id']);
        IPS_ConnectInstance($this->Child, $this->Receiver);
        $this->Panel = IPS_CreateInstance(GUID::AlarmPanel);
        IPS_ConnectInstance($this->Panel, $this->Receiver);
        IPS_SetConfiguration($this->Panel, json_encode([
            'Account' => '123456',
            'Areas'   => json_encode([['Number' => 1, 'Name' => 'Haus']]),
            'Zones'   => json_encode([['Number' => 4, 'Name' => 'Flur', 'Type' => 1]])
        ]));
        IPS_ApplyChanges($this->Panel);
    }

    public function tearDown(): void
    {
        VdS2465Receiver::$Clock = null;
        VdS2465Receiver::$Idle = null;
        VdS2465Receiver::$CommandTimeout = 10.0;
        parent::tearDown();
    }

    public function testStatusSummaryAndDeviceList(): void
    {
        $this->assertSame(IS_ACTIVE, IPS_GetInstance($this->Receiver)['InstanceStatus']);
        $this->assertSame('TCP 3948', IPS_GetObject($this->Receiver)['ObjectSummary']);
        // Feste Einstellungen des Server Sockets, auch beim Anlegen über die Konsole
        $Fixed = ['UseSSL' => false, 'LogConnections' => false, 'SilenceErrors' => true];
        $this->assertSame($Fixed, json_decode(IPS_GetConfigurationForParent($this->Receiver), true));
        $Parents = json_decode(IPS\InstanceManager::getInstanceInterface($this->Receiver)->GetCompatibleParents(), true);
        $this->assertSame(['Open' => true] + $Fixed, $Parents['modules'][0]['initial']);
        $Invalid = [
            'keine Ziffern'               => [['Account' => '12AB', 'KeyNumber' => 0, 'Key' => '']],
            'zu lang'                     => [['Account' => '1234567890123', 'KeyNumber' => 0, 'Key' => '']],
            'doppelt'                     => [['Account' => '5', 'KeyNumber' => 0, 'Key' => ''], ['Account' => '005', 'KeyNumber' => 0, 'Key' => '']],
            'Schlüssel fehlt'             => [['Account' => '123', 'KeyNumber' => 3, 'Key' => '']],
            'Schlüssel zu kurz'           => [['Account' => '123', 'KeyNumber' => 3, 'Key' => '0011']],
            'Schlüssel ohne Nummer'       => [['Account' => '123', 'KeyNumber' => 0, 'Key' => self::KeyHex]],
            'Schlüsselnummer doppelt'     => [['Account' => '123', 'KeyNumber' => 3, 'Key' => self::KeyHex], ['Account' => '124', 'KeyNumber' => 3, 'Key' => self::KeyHex]],
            'Schlüsselnummer zu groß'     => [['Account' => '123', 'KeyNumber' => 70000, 'Key' => self::KeyHex]]
        ];
        foreach ($Invalid as $Name => $Devices) {
            $this->Configure(['Devices' => json_encode($Devices)]);
            $this->assertSame(201, IPS_GetInstance($this->Receiver)['InstanceStatus'], $Name);
        }
        $this->Configure(['Devices' => json_encode(self::Devices)]);
        $this->assertSame(IS_ACTIVE, IPS_GetInstance($this->Receiver)['InstanceStatus']);
        $Accounts = json_decode(IPS\InstanceManager::getInstanceInterface($this->Child)->Ask(ReceiverFunction::GetAccounts), true);
        $this->assertSame(['123456', '654321'], $Accounts['Configured']);
        $this->assertSame([], $Accounts['Seen']);
    }

    public function testMessagesOfUnencryptedDevice(): void
    {
        $Device = new VdsDevice('123456', 0, '', 0x100);
        $Device->queueMessage(new VdsMessage(0x22, 4, 0, 0), 'Einbruch');
        $this->Connect();
        $Types = $this->Pump($Device);
        $this->assertTrue($Device->Connected);
        $this->assertNotContains(2, $Types);
        // Die Meldung ist quittiert und verteilt
        $Acks = $Device->received(VdsRecordType::Acknowledge);
        $this->assertCount(1, $Acks);
        $this->assertSame('0004000122', bin2hex($Acks[0]->Data));
        $Messages = $this->Dispatched();
        $this->assertCount(1, $Messages);
        $Message = $Messages[0];
        $this->assertSame('123456', $Message[Field::Account]);
        $this->assertSame(MessageType::Vds, $Message[Field::Type]);
        $this->assertFalse($Message[Field::Encrypted]);
        $this->assertSame(self::Host, $Message[Field::ClientIP]);
        $this->assertSame('0004000122', $Message[Field::Data]);
        $this->assertSame(0, $Message[Field::Timestamp]);
        $this->assertSame((int) $this->Time, $Message[Field::Received]);
        $this->assertCount(1, $Message[Field::Events]);
        $Event = $Message[Field::Events][0];
        $this->assertSame([MessageType::Vds, '22', 'N', '0', '4', 'Einbruch'], [$Event['Format'], $Event['Code'], $Event['Qualifier'], $Event['Area'], $Event['Zone'], $Event['Text']]);
        $Extended = array_column($Message[Field::ExtendedData], 'Value', 'Id');
        $this->assertSame(['Device' => '0', 'AddressSuffix' => '0', 'AddressExtension' => '1', 'MessageType' => '22'], $Extended);

        // Alarmzentrale: Alarm der Zone 4, Art Einbruch, Text der Zentrale
        $this->assertTrue($this->Value('ALARM'));
        $this->assertSame(1, $this->Value('ALARM_TYPE'));
        $this->assertTrue($this->Value('ZONE_4'));
        $this->assertSame('22', $this->Value('LAST_CODE'));
        $this->assertSame($this->Translate('Burglary alarm') . ': Einbruch', $this->Value('LAST_TEXT'));
        $this->assertSame('Einbruch', $this->Value('PANEL_TEXT'));
        $this->assertSame(4, $this->Value('LAST_ZONE'));
        $this->assertTrue($this->Value('CONNECTION'));

        // Nichts mehr zu senden: Der Timer steht auf dem Abstand der Abfragen (3 s)
        $this->assertSame(3000, $this->TimerInterval());

        // Rückstellung kommt mit der nächsten Abfrage
        $Device->queueMessage(new VdsMessage(0xA2, 4, 0, 0), 'Klar');
        $this->Time += 3.0;
        $this->Poll();
        $this->Pump($Device);
        $Messages = $this->Dispatched();
        $this->assertCount(1, $Messages);
        $this->assertSame(['22', 'R'], [$Messages[0][Field::Events][0]['Code'], $Messages[0][Field::Events][0]['Qualifier']]);
        $this->assertFalse($this->Value('ALARM'));
        $this->assertFalse($this->Value('ZONE_4'));
        $this->assertSame($this->Translate('Burglary alarm restored') . ': Klar', $this->Value('LAST_TEXT'));
        $this->assertSame(0, $Device->Errors);

        // Gesehenes Konto für den Konfigurator
        $Seen = json_decode(IPS\InstanceManager::getInstanceInterface($this->Child)->Ask(ReceiverFunction::GetAccounts), true)['Seen'];
        $this->assertCount(1, $Seen);
        $this->assertSame(['123456', true, MessageType::Vds, false, self::Host], [$Seen[0][Field::Account], $Seen[0]['Known'], $Seen[0][Field::Type], $Seen[0][Field::Encrypted], $Seen[0][Field::ClientIP]]);
    }

    public function testEffectsInAlarmPanel(): void
    {
        $Device = new VdsDevice('123456', 0, '', 0x100);
        $this->Connect();
        $Send = function (int $MessageType, int $Address = 0, int $Area = 0) use ($Device): void
        {
            $Device->queueMessage(new VdsMessage($MessageType, $Address, $Area, 0));
            $this->Time += 3.0;
            $this->Poll();
            $this->Pump($Device);
        };
        $this->Pump($Device);
        // Scharf und unscharf ohne Bereich: Gesamtzustand; mit Bereich 1: Bereich
        $Send(0x61);
        $this->assertSame(2, $this->Value('STATE'));
        $Send(0xE1);
        $this->assertSame(1, $this->Value('STATE'));
        $Send(0x62, 0, 1);
        $this->assertSame(3, $this->Value('AREA_1'));
        // Sabotage, Netz, Batterie, Störung des Übertragungswegs
        $Send(0x23, 5);
        $this->assertTrue($this->Value('TAMPER'));
        $Send(0xA3, 5);
        $this->assertFalse($this->Value('TAMPER'));
        $Send(0x32);
        $this->assertTrue($this->Value('AC_LOSS'));
        $Send(0xB2);
        $this->assertFalse($this->Value('AC_LOSS'));
        $Send(0x33);
        $this->assertTrue($this->Value('LOW_BATTERY'));
        $Send(0x34);
        $this->assertTrue($this->Value('TROUBLE'));
        $this->assertSame($this->Translate('Communication trouble'), $this->Value('LAST_TEXT'));
        $Send(0xB4);
        $this->assertFalse($this->Value('TROUBLE'));
        // Brand und Überfall setzen die Art des Alarms, die allgemeine Meldung nimmt die Art der Zone
        $Send(0x10, 2);
        $this->assertSame([true, 2], [$this->Value('ALARM'), $this->Value('ALARM_TYPE')]);
        $Send(0x90, 2);
        $Send(0x21, 3);
        $this->assertSame(4, $this->Value('ALARM_TYPE'));
        $Send(0xA1, 3);
        $Send(0x00, 4);
        $this->assertSame([true, 1], [$this->Value('ALARM'), $this->Value('ALARM_TYPE')]);
        $Send(0x80, 4);
        $this->assertFalse($this->Value('ALARM'));
        // Unbekannte Kennung im Block Störung gilt als Störung, Meldungsart ohne Wirkung ändert nur den Text
        $Send(0x3F);
        $this->assertTrue($this->Value('TROUBLE'));
        $Send(0xBF);
        $this->assertFalse($this->Value('TROUBLE'));
        $Send(0x53);
        $this->assertSame(['53', $this->Translate('Device restarted')], [$this->Value('LAST_CODE'), $this->Value('LAST_TEXT')]);
        $this->assertSame(0, $Device->Errors);
    }

    /**
     * Lautet der Text des Geräts wie der eigene Text der Meldung, steht er nicht doppelt in „Letzte Meldung“.
     */
    public function testSameDeviceTextIsNotRepeated(): void
    {
        $Device = new VdsDevice('123456', 0, '', 0x100);
        $Own = $this->Translate('Disarmed');
        $Device->queueMessage(new VdsMessage(0xE1, 8, 0, 0), ' ' . mb_strtoupper($Own));
        $this->Connect();
        $this->Pump($Device);
        $this->assertSame($Own, $this->Value('LAST_TEXT'));
        $this->assertSame(mb_strtoupper($Own), $this->Value('PANEL_TEXT'));
        $Device->queueMessage(new VdsMessage(0x61, 8, 0, 0), 'Haus');
        $this->Time += 3.0;
        $this->Poll();
        $this->Pump($Device);
        $this->assertSame($this->Translate('Armed') . ': Haus', $this->Value('LAST_TEXT'));
    }

    /**
     * Scharf und Unscharf kommen bei VdS 2465 von einer Meldelinie: Die Zone folgt dem Zustand.
     */
    public function testArmSetsItsZone(): void
    {
        $Device = new VdsDevice('123456', 0, '', 0x100);
        $Device->queueMessage(new VdsMessage(0x61, 4, 0, 0), 'Haus');
        $this->Connect();
        $this->Pump($Device);
        $this->assertSame(2, $this->Value('STATE'));
        $this->assertTrue($this->Value('ZONE_4'));
        $this->assertFalse($this->Value('ALARM'));
        $Device->queueMessage(new VdsMessage(0xE1, 4, 0, 0), 'Haus');
        $this->Time += 3.0;
        $this->Poll();
        $this->Pump($Device);
        $this->assertSame(1, $this->Value('STATE'));
        $this->assertFalse($this->Value('ZONE_4'));
    }

    /**
     * Fernschalten: Befehl an das Gerät, die Variable folgt mit der Quittung; Ablehnung und fehlende Antwort gehen an den Aufrufer.
     */
    public function testSwitchOutput(): void
    {
        $this->ConfigureOutputs();
        $Device = new VdsDevice('123456', 0, '', 0x100);
        $Device->Outputs = [5 => false, 6 => true];
        $Device->LockedOutputs = [6];
        // Ohne verbundenes Gerät
        [$Done, $Output] = $this->Switch(5, true);
        $this->assertFalse($Done);
        $this->assertStringContainsString('123456', $Output);
        // Mit der ersten Meldung ist das Gerät bekannt, die Alarmzentrale fragt die Zustände ab.
        $Device->queueMessage(new VdsMessage(0x53, 0, 0, 0), 'Start');
        $this->Connect();
        $this->Pump($Device);
        $Queries = $Device->received(VdsRecordType::Query);
        $this->assertCount(2, $Queries);
        $this->assertSame('0005000220', bin2hex($Queries[0]->Data));
        // Die Statusmeldungen des Geräts werden quittiert.
        $Acks = array_values(array_filter($Device->received(VdsRecordType::Acknowledge), fn (VdsRecord $Record): bool => $Record->toMessage()->isOutput()));
        $this->assertSame(['0005000280', '0006000200'], array_map(fn (VdsRecord $Record): string => bin2hex($Record->Data), $Acks));
        $this->assertFalse($this->Value('OUTPUT_5'));
        $this->assertTrue($this->Value('OUTPUT_6'));
        $this->Dispatched();

        VdS2465Receiver::$Idle = function () use ($Device): void
        {
            $this->Pump($Device);
        };
        [$Done, $Output] = $this->Switch(5, true);
        $this->assertSame('', $Output);
        $this->assertTrue($Done);
        $this->assertTrue($Device->Outputs[5]);
        $this->assertTrue($this->Value('OUTPUT_5'));
        $Commands = array_values(array_filter($Device->received(VdsRecordType::Message), fn (VdsRecord $Record): bool => $Record->toMessage()->isOutput()));
        $this->assertSame('0005000200', bin2hex($Commands[0]->Data));
        // Die Quittung ist kein Ereignis.
        foreach ($this->Dispatched() as $Message) {
            $this->assertSame([], $Message[Field::Events]);
        }
        $this->assertSame('53', $this->Value('LAST_CODE'));

        // Bedienung der Variable
        IPS_RequestAction($this->Panel, 'OUTPUT_5', false);
        $this->assertFalse($Device->Outputs[5]);
        $this->assertFalse($this->Value('OUTPUT_5'));
        $this->assertSame('0005000280', bin2hex(array_values(array_filter($Device->received(VdsRecordType::Message), fn (VdsRecord $Record): bool => $Record->toMessage()->isOutput()))[1]->Data));

        // Das Gerät lehnt ab: Die Variable bleibt.
        [$Done, $Output] = $this->Switch(6, false);
        $this->assertFalse($Done);
        $this->assertStringContainsString('6', $Output);
        $this->assertTrue($this->Value('OUTPUT_6'));
        // Ausgang, den die Liste nicht kennt
        [$Done, $Output] = $this->Switch(9, true);
        $this->assertFalse($Done);
        $this->assertNotSame('', $Output);

        // Das Gerät meldet eine Änderung von sich aus.
        $Device->queueMessage(VdsMessage::output(5, true), 'Relais');
        $this->Time += 3.0;
        $this->Poll();
        $this->Pump($Device);
        $this->assertTrue($this->Value('OUTPUT_5'));

        // Keine Antwort des Geräts
        VdS2465Receiver::$Idle = null;
        VdS2465Receiver::$CommandTimeout = 0.1;
        [$Done, $Output] = $this->Switch(5, false);
        $this->assertFalse($Done);
        $this->assertNotSame('', $Output);
        $this->assertTrue($this->Value('OUTPUT_5'));
    }

    /**
     * Ausgang mit Impuls: Sein Zustand wird nicht abgefragt, die Variable steht nach dem Schalten wieder auf Aus.
     */
    public function testPulseOutput(): void
    {
        $Current = json_decode(IPS_GetConfiguration($this->Panel), true);
        $Current['Outputs'] = json_encode([['Number' => 7, 'Name' => 'Reset', 'Pulse' => true]]);
        IPS_SetConfiguration($this->Panel, json_encode($Current));
        IPS_ApplyChanges($this->Panel);
        $Device = new VdsDevice('123456', 0, '', 0x100);
        $Device->Outputs = [7 => false];
        $Device->queueMessage(new VdsMessage(0x53, 0, 0, 0), 'Start');
        $this->Connect();
        $this->Pump($Device);
        $this->assertCount(0, $Device->received(VdsRecordType::Query));
        VdS2465Receiver::$Idle = function () use ($Device): void
        {
            $this->Pump($Device);
        };
        [$Done, $Output] = $this->Switch(7, true);
        $this->assertSame('', $Output);
        $this->assertTrue($Done);
        $this->assertTrue($Device->Outputs[7], 'Das Gerät hat den Befehl erhalten');
        $this->assertFalse($this->Value('OUTPUT_7'));
        $this->Pump($Device);
        $this->assertFalse($this->Value('OUTPUT_7'), 'Die Quittung setzt die Variable nicht wieder auf An');
    }

    public function testBlockStatusSetsOutputs(): void
    {
        $Current = json_decode(IPS_GetConfiguration($this->Panel), true);
        $Current['Zones'] = json_encode([['Number' => 2, 'Name' => '', 'Type' => 1], ['Number' => 3, 'Name' => '', 'Type' => 1], ['Number' => 4, 'Name' => 'Flur', 'Type' => 1]]);
        IPS_SetConfiguration($this->Panel, json_encode($Current));
        IPS_ApplyChanges($this->Panel);
        $this->ConfigureOutputs();
        $Device = new VdsDevice('123456', 0, '', 0x100);
        $Device->Outputs = [5 => false, 6 => true];
        $Device->queueMessage(new VdsMessage(0x53, 0, 0, 0), 'Start');
        $this->Connect();
        $this->Pump($Device);
        $this->assertFalse($this->Value('OUTPUT_5'));
        $this->assertTrue($this->Value('OUTPUT_6'));
        $this->Dispatched();
        // Meldung mit angehängtem Blockstatus: Linien in Ruhe, Ausgang 5 ein (Bit gelöscht), alle anderen aus.
        $Block = new VdsRecord(VdsRecordType::BlockStatus, hex2bin('0000000101ff0201ef1003ffffff'));
        $this->assertSame([1, 2, 0x10], array_keys($Block->toBlockStatus()));
        $this->assertSame([5], array_keys(array_filter($Block->toBlockStatus()[2])));
        $this->assertNull((new VdsRecord(VdsRecordType::BlockStatus, hex2bin('0000000102ff')))->toBlockStatus());
        $Device->queue([VdsRecord::message(new VdsMessage(0x22, 0, 0, 3)), $Block, VdsRecord::identNumber('123456')]);
        $this->Time += 3.0;
        $this->Poll();
        $this->Pump($Device);
        $this->assertTrue($this->Value('OUTPUT_5'));
        $this->assertFalse($this->Value('OUTPUT_6'));
        // Die Meldung selbst bleibt ein Ereignis.
        $Messages = $this->Dispatched();
        $this->assertSame('22', $Messages[0][Field::Events][0]['Code']);
        $this->assertSame([], $Messages[0][Field::Lines]);

        // Zonen aus dem Blockstatus: Linien 2 und 4 ausgelöst, die Meldung selbst (Netz) betrifft keine Zone.
        $this->assertFalse($this->Value('ZONE_2'));
        $Device->queue([VdsRecord::message(new VdsMessage(0x32, 0, 0, 0)), new VdsRecord(VdsRecordType::BlockStatus, hex2bin('0000000101f50201ff')), VdsRecord::identNumber('123456')]);
        $this->Time += 3.0;
        $this->Poll();
        $this->Pump($Device);
        $this->assertSame([2, 4], $this->Dispatched()[0][Field::Lines]);
        $this->assertTrue($this->Value('ZONE_2'));
        $this->assertTrue($this->Value('ZONE_4'));
        $this->assertFalse($this->Value('ZONE_3'));
        // Rückstellung einer Linie ohne Blockstatus setzt ihre Zone zurück, die andere bleibt.
        $Device->queueMessage(new VdsMessage(0xA2, 2, 0, 0), 'Klar');
        $this->Time += 3.0;
        $this->Poll();
        $this->Pump($Device);
        $this->assertNull($this->Dispatched()[0][Field::Lines]);
        $this->assertFalse($this->Value('ZONE_2'));
        $this->assertTrue($this->Value('ZONE_4'));
        // Der nächste Blockstatus ersetzt den Zustand.
        $Device->queue([VdsRecord::message(new VdsMessage(0xB2, 0, 0, 0)), new VdsRecord(VdsRecordType::BlockStatus, hex2bin('0000000101ff0201ff')), VdsRecord::identNumber('123456')]);
        $this->Time += 3.0;
        $this->Poll();
        $this->Pump($Device);
        $this->assertFalse($this->Value('ZONE_4'));

        // Störungen aus dem Blockstatus: „Netz okay“ als Meldung, das Netz-Bit steht aber weiter an; der Akku ist in Ordnung.
        $this->assertFalse($this->Value('AC_LOSS'));
        $this->Dispatched();
        $Send = function (int $Type, string $Faults) use ($Device): array
        {
            $Device->queue([VdsRecord::message(new VdsMessage($Type, 0, 0, 0)), new VdsRecord(VdsRecordType::BlockStatus, hex2bin('0000000101ff0201ff1003' . $Faults)), VdsRecord::identNumber('123456')]);
            $this->Time += 3.0;
            $this->Poll();
            $this->Pump($Device);
            return $this->Dispatched()[0];
        };
        $this->assertSame([3], $Send(0xB2, 'fbffff')[Field::Faults]);
        $this->assertTrue($this->Value('AC_LOSS'));
        $this->assertFalse($this->Value('LOW_BATTERY'));
        // Akku-Störung im Blockstatus, Netz wieder in Ordnung (ohne eigene Meldung dazu)
        $this->assertSame([2], $Send(0x33, 'fdffff')[Field::Faults]);
        $this->assertFalse($this->Value('AC_LOSS'));
        $this->assertTrue($this->Value('LOW_BATTERY'));
        $this->assertSame([], $Send(0xB3, 'ffffff')[Field::Faults]);
        $this->assertFalse($this->Value('LOW_BATTERY'));

        // Satz 24H: nur die Meldelinien, Ausgänge und Störungen bleiben unberührt.
        $Legacy = new VdsRecord(VdsRecordType::BlockStatusLegacy, hex2bin('00000001fd'));
        $this->assertSame([1], array_keys($Legacy->toBlockStatus()));
        $Device->queue([VdsRecord::message(new VdsMessage(0x33, 0, 0, 0)), $Legacy, VdsRecord::identNumber('123456')]);
        $this->Time += 3.0;
        $this->Poll();
        $this->Pump($Device);
        $Message = $this->Dispatched()[0];
        $this->assertSame([2], $Message[Field::Lines]);
        $this->assertNull($Message[Field::Faults]);
        $this->assertTrue($this->Value('ZONE_2'));
        $this->assertTrue($this->Value('LOW_BATTERY'));
        // Störung, die nur ein Blockstatus genannt hat: Ihre Rückstellung löscht sie auch ohne Blockstatus.
        $Send(0x33, 'fdffff');
        $Send(0xB3, 'fdffff');
        $this->assertTrue($this->Value('LOW_BATTERY'), 'Der Blockstatus nennt die Störung weiter');
        $Device->queueMessage(new VdsMessage(0xB3, 0, 0, 0), 'Akku okay');
        $this->Time += 3.0;
        $this->Poll();
        $this->Pump($Device);
        $this->assertFalse($this->Value('LOW_BATTERY'));
    }

    public function testTroublesOfDifferentKindAreIndependent(): void
    {
        $Device = new VdsDevice('123456', 0, '', 0x100);
        $Device->queueMessage(new VdsMessage(0x3A, 0, 0, 0), 'Weg 1');
        $this->Connect();
        $this->Pump($Device);
        $this->assertTrue($this->Value('TROUBLE'));
        $this->assertStringStartsWith($this->Translate('Transmission path 1 trouble'), $this->Value('LAST_TEXT'));
        $Step = function (int $Type) use ($Device): void
        {
            $Device->queueMessage(new VdsMessage($Type, 0, 0, 0), 'Weg');
            $this->Time += 3.0;
            $this->Poll();
            $this->Pump($Device);
        };
        $Step(0x3B);
        $this->assertStringStartsWith($this->Translate('Transmission path 2 trouble'), $this->Value('LAST_TEXT'));
        // Weg 1 wieder in Ordnung: Die Störung von Weg 2 steht weiter an.
        $Step(0xBA);
        $this->assertTrue($this->Value('TROUBLE'));
        $Step(0xBB);
        $this->assertFalse($this->Value('TROUBLE'));
    }

    public function testQueryOutputs(): void
    {
        $Current = json_decode(IPS_GetConfiguration($this->Panel), true);
        $Current['Outputs'] = json_encode([
            ['Number' => 5, 'Name' => 'Licht', 'Pulse' => false, 'Interval' => 30],
            ['Number' => 6, 'Name' => '', 'Pulse' => false, 'Interval' => 0],
            ['Number' => 7, 'Name' => 'Reset', 'Pulse' => true, 'Interval' => 10]
        ]);
        IPS_SetConfiguration($this->Panel, json_encode($Current));
        IPS_ApplyChanges($this->Panel);
        $Interface = IPS\InstanceManager::getInstanceInterface($this->Panel);
        $Timer = fn (): int => (new ReflectionMethod($Interface, 'GetTimerInterval'))->invoke($Interface, 'OutputQuery');
        // Nur Ausgang 5 wird zyklisch abgefragt (6 hat keinen Abstand, 7 ist ein Impuls).
        $this->assertSame([5], array_keys($Interface->OutputDue));
        $this->assertGreaterThanOrEqual(29000, $Timer());
        $this->assertLessThanOrEqual(30000, $Timer());

        $Device = new VdsDevice('123456', 0, '', 0x100);
        $Device->Outputs = [5 => true, 6 => false, 7 => false];
        $Device->queueMessage(new VdsMessage(0x53, 0, 0, 0), 'Start');
        $this->Connect();
        $this->Pump($Device);
        $Count = fn (): int => count($Device->received(VdsRecordType::Query));
        $this->assertSame(2, $Count(), 'Nach dem Verbindungsaufbau alle Ausgänge ohne Impuls');
        $this->assertTrue($this->Value('OUTPUT_5'));

        // Timer ohne fälligen Ausgang fragt nichts ab.
        IPS_RequestAction($this->Panel, 'OutputQuery', true);
        $this->Pump($Device);
        $this->assertSame(2, $Count());
        // Fälliger Ausgang wird abgefragt und neu geplant.
        $Device->Outputs[5] = false;
        $Interface->OutputDue = [5 => time() - 1];
        IPS_RequestAction($this->Panel, 'OutputQuery', true);
        $this->Pump($Device);
        $this->assertSame(3, $Count());
        $this->assertFalse($this->Value('OUTPUT_5'));
        $this->assertGreaterThan(time(), $Interface->OutputDue[5]);

        // Abfrage von Hand: einzelner Ausgang und alle
        $Call = function (callable $Function): array
        {
            ob_start();
            try {
                $Done = $Function();
            } finally {
                $Output = trim((string) ob_get_clean());
            }
            return [$Done, $Output];
        };
        $Device->Outputs[6] = true;
        $this->assertSame([true, ''], $Call(fn (): bool => ALARMPANEL_RequestOutputState($this->Panel, 6)));
        $this->Pump($Device);
        $this->assertSame(4, $Count());
        $this->assertTrue($this->Value('OUTPUT_6'));
        $this->assertSame([true, ''], $Call(fn (): bool => ALARMPANEL_RequestOutputStates($this->Panel)));
        $this->Pump($Device);
        $this->assertSame(6, $Count());
        [$Done, $Output] = $Call(fn (): bool => ALARMPANEL_RequestOutputState($this->Panel, 7));
        $this->assertFalse($Done);
        $this->assertSame(sprintf($this->Translate('Output %d is a pulse output, its state cannot be queried.'), 7), $Output);
        [$Done, $Output] = $Call(fn (): bool => ALARMPANEL_RequestOutputState($this->Panel, 9));
        $this->assertFalse($Done);
        $this->assertNotSame('', $Output);

        // Aktion: Auswahl aus den Variablen der Ausgänge, Ausführung wie Symcon sie als Skript startet.
        $Action = json_decode(file_get_contents(__DIR__ . '/../actions/requestOutputState.json'), true);
        $BuildForm = function (array $_IPS) use ($Action): array
        {
            return eval(implode("\n", $Action['form']));
        };
        $Run = function (array $_IPS) use ($Action): void
        {
            eval($Action['action']);
        };
        $Form = $BuildForm(['TARGET' => $this->Panel, 'NUMBER' => 6]);
        $this->assertSame([0, 5, 6, 7], array_column($Form[0]['options'], 'value'));
        $this->assertSame(6, $Form[0]['value']);
        $Run(['TARGET' => $this->Panel, 'NUMBER' => 5]);
        $this->Pump($Device);
        $this->assertSame(7, $Count());
        $Run(['TARGET' => $this->Panel, 'NUMBER' => 0]);
        $this->Pump($Device);
        $this->assertSame(9, $Count());
    }

    public function testTestMessageAndFeatures(): void
    {
        $Device = new VdsDevice('123456', 0, '', 0x100);
        // Gerätemerkmale: Gerät 0, MAC auf Weg 1, IMEI auf Weg 2
        $Features = "\x00" . chr(19) . "\x00\x01" . '00-11-22-33-44-55' . chr(17) . "\x01\x02" . '123456789012345';
        $Device->queue([
            VdsRecord::testMessage(),
            new VdsRecord(VdsRecordType::Manufacturer, 'Testgeraet V1'),
            VdsRecord::text('Testmeldung'),
            VdsRecord::identNumber('123456'),
            new VdsRecord(VdsRecordType::Features, $Features),
            new VdsRecord(VdsRecordType::PathStatus, "\x08"),
            VdsRecord::transportService(0x90)
        ]);
        $this->Connect();
        $this->Pump($Device);
        $this->assertCount(1, $Device->received(VdsRecordType::TestAcknowledge));
        $this->assertCount(1, $Device->received(VdsRecordType::DateTime));
        $Message = $this->Dispatched()[0];
        $this->assertSame('40', $Message[Field::Data]);
        $this->assertSame(['02', 'N', 'Testmeldung'], [$Message[Field::Events][0]['Code'], $Message[Field::Events][0]['Qualifier'], $Message[Field::Events][0]['Text']]);
        $this->assertSame(
            ['Manufacturer' => 'Testgeraet V1', 'MAC1' => '00-11-22-33-44-55', 'IMEI2' => '123456789012345', 'PathStatus' => '08', 'TransportService' => '90'],
            array_column($Message[Field::ExtendedData], 'Value', 'Id')
        );
        $this->assertSame($this->Translate('Test report') . ': Testmeldung', $this->Value('LAST_TEXT'));
        $this->assertFalse($this->Value('ALARM'));
    }

    public function testEncryptedDevice(): void
    {
        $Device = new VdsDevice('654321', self::KeyNumber, hex2bin(self::KeyHex), 0x100);
        $Device->queueMessage(new VdsMessage(0x21, 1, 0, 1), 'Überfall');
        $this->Connect();
        $Types = $this->Pump($Device);
        $this->assertNotContains(2, $Types);
        $this->assertCount(1, $Device->received(VdsRecordType::Acknowledge));
        $Message = $this->Dispatched()[0];
        $this->assertSame('654321', $Message[Field::Account]);
        $this->assertTrue($Message[Field::Encrypted]);
        $this->assertSame('Überfall', $Message[Field::Events][0]['Text']);
        // Die Alarmzentrale des anderen Kontos bleibt unberührt
        $this->assertFalse($this->Value('ALARM'));
        // Der Schlüssel steht weder in den Diagnosedaten noch im gespeicherten Zustand
        $Diagnostics = base64_decode(substr(VDS_GetDiagnostics($this->Receiver), strlen('data:application/json;base64,')));
        $this->assertStringNotContainsStringIgnoringCase(self::KeyHex, $Diagnostics);
        $this->assertStringNotContainsString(hex2bin(self::KeyHex), $Diagnostics);
        $Data = json_decode($Diagnostics, true);
        $this->assertSame([['Account' => '123456', 'KeyNumber' => 0], ['Account' => '654321', 'KeyNumber' => self::KeyNumber]], $Data['Devices']);
        $this->assertSame('654321', $Data['Connections'][0]['Account']);
        $this->assertNotEmpty($Data['Steps']);
        $this->assertSame(1, $Data['Counters']['Messages']);
    }

    public function testUnknownDeviceIsDisconnectedWithoutAcknowledge(): void
    {
        $Device = new VdsDevice('999', 0, '', 0x100);
        $Device->queueMessage(new VdsMessage(0x22, 1, 0, 0));
        $this->Connect();
        $Types = $this->Pump($Device);
        $this->assertContains(2, $Types);
        $this->assertSame([], $Device->received(VdsRecordType::Acknowledge));
        $this->assertSame([], $this->Dispatched());
        $Seen = json_decode(IPS\InstanceManager::getInstanceInterface($this->Child)->Ask(ReceiverFunction::GetAccounts), true)['Seen'];
        $this->assertSame(['999', false], [$Seen[0][Field::Account], $Seen[0]['Known']]);
        $this->assertSame(0, $this->TimerInterval());
        // Weitere Daten dieser Verbindung führen nur zum erneuten Trennen
        $this->Tcp((new VdsFrameS2(VdsIk::Poll, 1, 2))->build());
        $this->assertSame([2], array_column($this->Packets(), 'Type'));
    }

    public function testWrongKeyNumberIsRejected(): void
    {
        // Das Konto 654321 verlangt die Schlüsselnummer 7, das Gerät sendet unverschlüsselt
        $Device = new VdsDevice('654321', 0, '', 0x100);
        $Device->queueMessage(new VdsMessage(0x22, 1, 0, 0));
        $this->Connect();
        $this->assertContains(2, $this->Pump($Device));
        $this->assertSame([], $Device->received(VdsRecordType::Acknowledge));
        $this->assertSame([], $this->Dispatched());

        // Unbekannte Schlüsselnummer
        $Device = new VdsDevice('654321', 9, hex2bin(self::KeyHex), 0x100);
        $this->Connect(self::Port + 1);
        $this->assertContains(2, $this->Pump($Device, self::Port + 1));
    }

    public function testRepeatAndDisconnectWithoutAnswer(): void
    {
        $this->Connect();
        $First = $this->Packets();
        $this->assertCount(1, $First);
        $this->assertSame(VdsIk::Connect, VdsFrameS2::parse($First[0]['Buffer'])->Ik);
        $this->assertSame(5000, $this->TimerInterval());
        for ($Retry = 1; $Retry <= 3; $Retry++) {
            $this->Time += 5.0;
            $this->Poll();
            $Packets = $this->Packets();
            $this->assertSame([$First[0]['Buffer']], array_column($Packets, 'Buffer'), 'Wiederholung ' . $Retry);
        }
        $this->Time += 5.0;
        $this->Poll();
        $this->assertSame([2], array_column($this->Packets(), 'Type'));
        $this->assertSame(0, $this->TimerInterval());
    }

    public function testAliveIsDispatchedForStandingConnection(): void
    {
        $Device = new VdsDevice('123456', 0, '', 0x100);
        $Device->queueMessage(new VdsMessage(0x53, 0, 0, 0));
        $this->Connect();
        $this->Pump($Device);
        $this->assertCount(1, $this->Dispatched());
        // Abfragen ohne Meldung: erst nach 30 s geht ein Lebenszeichen an die Kinder
        for ($Step = 0; $Step < 9; $Step++) {
            $this->Time += 3.0;
            $this->Poll();
            $this->Pump($Device);
        }
        $this->assertSame([], $this->Dispatched());
        $this->Time += 3.0;
        $this->Poll();
        $this->Pump($Device);
        $Messages = $this->Dispatched();
        $this->assertCount(1, $Messages);
        $this->assertSame(['123456', MessageType::Supervision, []], [$Messages[0][Field::Account], $Messages[0][Field::Type], $Messages[0][Field::Events]]);
        $this->assertGreaterThanOrEqual(10, $Device->Polls);
    }

    public function testDisconnectAndReconfiguration(): void
    {
        $Device = new VdsDevice('123456', 0, '', 0x100);
        $this->Connect();
        $this->Pump($Device);
        $this->assertSame(3000, $this->TimerInterval());
        // Das Gerät trennt: kein Timer mehr
        $this->Tcp('', 2);
        $this->Poll();
        $this->assertSame([], $this->Packets());
        $this->assertSame(0, $this->TimerInterval());

        // Neue Konfiguration trennt bestehende Verbindungen
        $this->Connect();
        $this->Pump($Device = new VdsDevice('123456', 0, '', 0x100));
        $this->Configure(['PollInterval' => 5]);
        $this->assertSame([2], array_column($this->Packets(), 'Type'));
        $this->assertSame(0, $this->TimerInterval());
        // Neue Verbindung nutzt den neuen Abstand
        $this->Connect();
        $this->Pump($Device = new VdsDevice('123456', 0, '', 0x100));
        $this->assertSame(5000, $this->TimerInterval());
    }

    public function testTwoConnectionsAtOnce(): void
    {
        $First = new VdsDevice('123456', 0, '', 0x100);
        $Second = new VdsDevice('654321', self::KeyNumber, hex2bin(self::KeyHex), 0x900);
        $First->queueMessage(new VdsMessage(0x22, 4, 0, 0));
        $Second->queueMessage(new VdsMessage(0x10, 1, 0, 0));
        $this->Connect();
        $this->Connect(self::Port + 1);
        $this->Pump($First);
        $this->Pump($Second, self::Port + 1);
        $this->assertSame(['123456', '654321'], array_column($this->Dispatched(), Field::Account));
        $this->Time += 3.0;
        $this->Poll();
        $this->Pump($First);
        $this->Pump($Second, self::Port + 1);
        $this->assertSame([0, 0], [$First->Errors, $Second->Errors]);
        $this->assertSame([2, 2], [$First->Polls, $Second->Polls]);
    }

    public function testFormAndLocale(): void
    {
        $Folder = __DIR__ . '/../VdS2465Receiver';
        $Form = json_decode(file_get_contents($Folder . '/form.json'), true);
        $Locale = json_decode(file_get_contents($Folder . '/locale.json'), true)['translations']['de'];
        $Module = json_decode(file_get_contents($Folder . '/module.json'), true);
        $this->assertArrayHasKey($Module['name'], $Locale);
        $Texts = [];
        array_walk_recursive($Form, function ($Value, $Key) use (&$Texts)
        {
            if (in_array($Key, ['caption', 'suffix'], true)) {
                $Texts[] = $Value;
            }
        });
        preg_match_all('/Translate\(\'([^\']+)\'\)/', file_get_contents($Folder . '/module.php'), $Matches);
        foreach (array_merge($Texts, $Matches[1]) as $Text) {
            $this->assertArrayHasKey($Text, $Locale, $Text);
        }
        // Spalten der Geräteliste, die das Modul liest
        $List = array_values(array_filter($Form['elements'], fn (array $Element): bool => ($Element['name'] ?? '') === 'Devices'))[0];
        $this->assertSame(['Account', 'KeyNumber', 'Key'], array_column($List['columns'], 'name'));
    }

    public function testSourceNeverPrintsKeys(): void
    {
        $Source = file_get_contents(__DIR__ . '/../VdS2465Receiver/module.php');
        preg_match_all('/SendDebug\(([^;]+);/', $Source, $Calls);
        $this->assertNotEmpty($Calls[1]);
        foreach ($Calls[1] as $Call) {
            $this->assertStringNotContainsString('ColumnKey]', $Call);
            $this->assertStringNotContainsString('$Keys', $Call);
        }
    }

    /**
     * Trägt zwei Schaltausgänge in die Alarmzentrale ein.
     */
    private function ConfigureOutputs(): void
    {
        $Current = json_decode(IPS_GetConfiguration($this->Panel), true);
        $Current['Outputs'] = json_encode([['Number' => 5, 'Name' => 'Licht'], ['Number' => 6, 'Name' => '']]);
        IPS_SetConfiguration($this->Panel, json_encode($Current));
        IPS_ApplyChanges($this->Panel);
    }

    /**
     * Schaltet einen Ausgang über die Funktion der Alarmzentrale und liefert Rückgabe und Ausgabe (Fehlermeldung).
     *
     * @return array{0: bool, 1: string}
     */
    private function Switch(int $Number, bool $State): array
    {
        ob_start();
        try {
            $Done = ALARMPANEL_SwitchOutput($this->Panel, $Number, $State);
        } finally {
            $Output = trim((string) ob_get_clean());
        }
        return [$Done, $Output];
    }

    private function Configure(array $Config): void
    {
        $Current = json_decode(IPS_GetConfiguration($this->Receiver), true);
        IPS_SetConfiguration($this->Receiver, json_encode(array_merge($Current, $Config)));
        IPS_ApplyChanges($this->Receiver);
    }

    private function Tcp(string $Data, int $Type = 0, int $Port = self::Port): void
    {
        IPS\InstanceManager::getInstanceInterface($this->Receiver)->ReceiveData(json_encode([
            'DataID' => GUID::SocketReceive, 'Type' => $Type, 'Buffer' => bin2hex($Data), 'ClientIP' => self::Host, 'ClientPort' => $Port
        ]));
    }

    private function Connect(int $Port = self::Port): void
    {
        $this->Tcp('', 1, $Port);
    }

    /**
     * Timer des Receivers läuft ab.
     */
    private function Poll(): void
    {
        IPS\InstanceManager::getInstanceInterface($this->Receiver)->RequestAction('Poll', true);
    }

    /**
     * Liefert die seit dem letzten Aufruf an den Socket gesendeten Pakete.
     */
    private function Packets(): array
    {
        $Socket = IPS\InstanceManager::getInstanceInterface($this->Socket);
        $Packets = [];
        while ($Socket->HasPacket()) {
            $Packet = $Socket->PopPacket();
            $this->assertSame(self::Host, $Packet['ClientIP']);
            $Packets[] = $Packet;
        }
        return $Packets;
    }

    /**
     * Reicht die Telegramme des Receivers an das Gerät und dessen Antworten zurück, bis nichts mehr zu senden ist.
     *
     * @return int[] Typen der Pakete, die der Receiver an den Socket gab (0 Daten, 2 Trennen)
     */
    private function Pump(VdsDevice $Device, int $Port = self::Port): array
    {
        $Types = [];
        for ($Round = 0; $Round < 50; $Round++) {
            $Answer = '';
            $Found = false;
            // Pakete anderer Verbindungen bleiben liegen, bis deren Gerät an der Reihe ist.
            foreach ($this->Packets() as $Packet) {
                $this->Waiting[$Packet['ClientPort']][] = $Packet;
            }
            $Mine = $this->Waiting[$Port] ?? [];
            unset($this->Waiting[$Port]);
            foreach ($Mine as $Packet) {
                $Found = true;
                $Types[] = $Packet['Type'];
                if ($Packet['Type'] === 0) {
                    try {
                        $Answer .= $Device->receive($Packet['Buffer']);
                    } catch (SIADC09\ProtocolException $Exception) {
                        // Das Gerät kann das Telegramm nicht lesen (z. B. fremder Schlüssel) und antwortet nicht.
                    }
                }
            }
            if (!$Found) {
                break;
            }
            if ($Answer !== '') {
                $this->Tcp($Answer, 0, $Port);
            }
        }
        return $Types;
    }

    /**
     * Liefert die seit dem letzten Aufruf an das Test-Kind verteilten Meldungen.
     */
    private function Dispatched(): array
    {
        $Child = IPS\InstanceManager::getInstanceInterface($this->Child);
        $Messages = $Child->Received;
        $Child->Received = [];
        return $Messages;
    }

    private function Value(string $Ident): mixed
    {
        return GetValue(IPS_GetObjectIDByIdent($Ident, $this->Panel));
    }

    private function Translate(string $Text): string
    {
        return IPS\InstanceManager::getInstanceInterface($this->Panel)->Translate($Text);
    }

    private function TimerInterval(): int
    {
        // Die Stubs kennen IPS_GetTimerList nicht, daher über die geschützte Methode des Moduls.
        $Method = new ReflectionMethod(IPS\InstanceManager::getInstanceInterface($this->Receiver), 'GetTimerInterval');
        return $Method->invoke(IPS\InstanceManager::getInstanceInterface($this->Receiver), 'Poll');
    }
}
