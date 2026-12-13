<?php

declare(strict_types=1);

include_once __DIR__ . '/stubs/autoload.php';
require_once __DIR__ . '/../libs/DC09Protocol.php';
require_once __DIR__ . '/../libs/VdsProtocol.php';
require_once __DIR__ . '/PresentationAssertions.php';

use PHPUnit\Framework\TestCase;
use SIADC09\EventClassifier;
use SIADC09\EventCodes;
use SIADC09\GUID;
use SIADC09\VdsAckCode;
use SIADC09\VdsDevice;
use SIADC09\VdsFrameS2;
use SIADC09\VdsIk;
use SIADC09\VdsRecord;
use SIADC09\VdsRecordParser;
use SIADC09\VdsRecordType;
use SIADC09\VdsSession;
use SIADC09\VdsTelegram;

/**
 * Tests des VdS 2465 Senders. Die Netzwerkverbindung ist durch VdS2465Sender::$Transport ersetzt: Eine Empfangsstelle
 * (VdsSession) führt den Dialog mit dem Gerät des Senders. Ein Test nutzt eine echte Verbindung (Kindprozess).
 */
class VdsSenderTest extends TestCase
{
    use PresentationAssertions;

    private const KeyHex = '30313233343536373839414243444546';
    private const Key = '0123456789ABCDEF';

    private int $Sender;

    /** @var VdsTelegram[] Telegramme, die die Empfangsstelle angenommen hat */
    private array $Telegrams = [];

    /** @var array[] Ziel je Verbindung (Adresse, Port) */
    private array $Targets = [];

    /** Verhalten der Empfangsstelle: 'ack', 'silent' (antwortet nicht) oder 'error' (Fehlersatz statt Quittung) */
    private string $Mode = 'ack';

    /** @var array<int, string> Schlüssel der Empfangsstelle */
    private array $Keys = [];

    public function setUp(): void
    {
        IPS\Kernel::reset();
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/../library.json');
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/stubs/IOStubs/library.json');
        parent::setUp();
        $this->Telegrams = [];
        $this->Targets = [];
        $this->Mode = 'ack';
        $this->Keys = [];
        VdS2465Sender::$Transport = function (VdsDevice $Device, string $Host, int $Port): void
        {
            $this->Targets[] = [$Host, $Port];
            $this->Dialogue($Device);
        };
        $this->Sender = IPS_CreateInstance(GUID::VdsSender);
        $this->Configure(['Host' => '192.0.2.30', 'Port' => 3948, 'Account' => '123456']);
    }

    public function tearDown(): void
    {
        VdS2465Sender::$Transport = null;
        parent::tearDown();
    }

    public function testModule(): void
    {
        $Module = json_decode(file_get_contents(__DIR__ . '/../VdS2465Sender/module.json'), true);
        $this->assertSame(GUID::VdsSender, $Module['id']);
        $this->assertSame(3, $Module['type']);
        $this->assertSame('VDS', $Module['prefix']);
        // Der Sender verbindet sich selbst und braucht keine übergeordnete Instanz.
        $this->assertSame([], $Module['parentRequirements']);
        $this->assertSame([], $Module['implemented']);
        // Die Funktionen des Senders heißen anders als die des Empfängers mit demselben Präfix.
        preg_match_all('/public function (\w+)\(/', file_get_contents(__DIR__ . '/../VdS2465Sender/module.php'), $Sender);
        preg_match_all('/public function (\w+)\(/', file_get_contents(__DIR__ . '/../VdS2465Receiver/module.php'), $Receiver);
        $Own = ['SendEvent', 'SendResetEvent', 'SendTestMessage', 'GetEventCodes'];
        $this->assertSame([], array_values(array_diff($Own, $Sender[1])));
        $this->assertSame([], array_values(array_intersect($Own, $Receiver[1])));
    }

    public function testStatusAndSummary(): void
    {
        $this->assertSame(IS_ACTIVE, $this->InstanceStatus());
        $this->assertSame('192.0.2.30:3948', IPS_GetObject($this->Sender)['ObjectSummary']);
        $this->Configure(['Account' => '']);
        $this->assertSame(IS_INACTIVE, $this->InstanceStatus());
        $this->Configure(['Account' => '123456', 'Host' => '']);
        $this->assertSame(IS_INACTIVE, $this->InstanceStatus());
        // Identnummer nur Ziffern, höchstens 12
        foreach (['12AB', '1234567890123'] as $Account) {
            $this->Configure(['Host' => '192.0.2.30', 'Account' => $Account]);
            $this->assertSame(IS_EBASE + 1, $this->InstanceStatus(), $Account);
        }
        $this->Configure(['Account' => '123456', 'Port' => 0]);
        $this->assertSame(IS_EBASE + 1, $this->InstanceStatus());
        // Schlüsselnummer ohne gültigen Schlüssel und Schlüssel ohne Schlüsselnummer sind Fehler.
        $this->Configure(['Port' => 3948, 'KeyNumber' => 1, 'Key' => '']);
        $this->assertSame(IS_EBASE + 1, $this->InstanceStatus());
        $this->Configure(['KeyNumber' => 1, 'Key' => '0123']);
        $this->assertSame(IS_EBASE + 1, $this->InstanceStatus());
        $this->Configure(['KeyNumber' => 0, 'Key' => self::KeyHex]);
        $this->assertSame(IS_EBASE + 1, $this->InstanceStatus());
        ob_start();
        $Result = VDS_SendTestMessage($this->Sender);
        $this->assertNotSame('', trim(ob_get_clean()));
        $this->assertFalse($Result);
        $this->Configure(['KeyNumber' => 1, 'Key' => self::KeyHex]);
        $this->assertSame(IS_ACTIVE, $this->InstanceStatus());
    }

    public function testVariables(): void
    {
        $this->assertFalse($this->Value('TRANSMISSION'));
        $this->assertSame(0, $this->Value('QUEUE'));
        $this->assertSame(0, $this->Value('LAST_ACK'));
        $Checked = $this->assertPresentationParameters($this->Sender);
        sort($Checked);
        $this->assertSame(['LAST_ACK', 'QUEUE', 'TRANSMISSION'], $Checked);
    }

    public function testSendEvent(): void
    {
        $Before = time();
        $this->assertTrue(VDS_SendEvent($this->Sender, '22', 1, 4, 'Tür'));
        $this->assertSame([['192.0.2.30', 3948]], $this->Targets);
        $this->assertCount(1, $this->Telegrams);
        $Telegram = $this->Telegrams[0];
        $this->assertSame('123456', $Telegram->IdentNumber);
        $this->assertSame(0, $Telegram->KeyNumber);
        $Message = $Telegram->message();
        $this->assertSame([0x22, 4, 1, 0], [$Message->MessageType, $Message->Address, $Message->Area, $Message->Device]);
        $this->assertFalse($Message->isRestore());
        $this->assertSame('Tür', $Telegram->text());
        $this->assertGreaterThanOrEqual($Before, $Telegram->timestamp());
        // Transportdienst TCP/IP und „Verbindung wird nicht mehr benötigt“ gehören zu jeder Meldung.
        $this->assertSame('90', bin2hex($Telegram->record(VdsRecordType::TransportService)->Data));
        $this->assertNotNull($Telegram->record(VdsRecordType::Disconnect));
        $this->assertSame(0, $this->Value('QUEUE'));
        $this->assertTrue($this->Value('TRANSMISSION'));
        $this->assertGreaterThanOrEqual($Before, $this->Value('LAST_ACK'));

        // Rückstellung: Bit 7 der Meldungsart, Kleinbuchstaben sind erlaubt, ohne Text kein Satz 54H.
        $this->assertTrue(VDS_SendEvent($this->Sender, 'a2', 0, 255, ''));
        $Telegram = $this->Telegrams[1];
        $this->assertSame([0xA2, 255, 0], [$Telegram->message()->MessageType, $Telegram->message()->Address, $Telegram->message()->Area]);
        $this->assertTrue($Telegram->message()->isRestore());
        $this->assertNull($Telegram->record(VdsRecordType::Text));
        $this->assertCount(2, $this->Targets);

        // Rückstellung ohne Umrechnen: dieselbe Meldungsart wie beim Auslösen, das Bit 7 setzt die Funktion.
        $this->assertTrue(VDS_SendResetEvent($this->Sender, '22', 1, 4, 'Tür'));
        $Message = $this->Telegrams[2]->message();
        $this->assertSame([0xA2, 4, 1], [$Message->MessageType, $Message->Address, $Message->Area]);
        // Eine Meldungsart, die das Bit schon trägt, bleibt eine Rückstellung.
        $this->assertTrue(VDS_SendResetEvent($this->Sender, 'A2', 0, 0, ''));
        $this->assertSame(0xA2, $this->Telegrams[3]->message()->MessageType);
        ob_start();
        $this->assertFalse(VDS_SendResetEvent($this->Sender, 'ZZ', 0, 0, ''));
        $this->assertNotSame('', trim(ob_get_clean()));
    }

    public function testSendEventRejectsInvalidInput(): void
    {
        foreach ([['2', 0, 0, ''], ['222', 0, 0, ''], ['ZZ', 0, 0, ''], ['22', 16, 0, ''], ['22', -1, 0, ''], ['22', 0, 256, ''], ['22', 0, 0, "A\x07B"], ['22', 0, 0, str_repeat('x', 65)]] as $Arguments) {
            ob_start();
            $Result = VDS_SendEvent($this->Sender, ...$Arguments);
            $Output = ob_get_clean();
            $this->assertFalse($Result, json_encode($Arguments));
            $this->assertNotSame('', trim($Output));
        }
        $this->assertCount(0, $this->Telegrams);
        // 64 Zeichen sind erlaubt; gezählt wird auf der Leitung (ISO-8859-1), nicht in UTF-8.
        $this->assertTrue(VDS_SendEvent($this->Sender, '22', 15, 0, str_repeat('ü', 64)));
        $this->assertSame(str_repeat('ü', 64), $this->Telegrams[0]->text());
    }

    public function testTestMessage(): void
    {
        $this->assertTrue(VDS_SendTestMessage($this->Sender));
        $this->assertCount(1, $this->Telegrams);
        $this->assertTrue($this->Telegrams[0]->isTestMessage());
        $this->assertNull($this->Telegrams[0]->message());
        $this->assertSame('123456', $this->Telegrams[0]->IdentNumber);
        $this->assertSame(0, $this->Value('QUEUE'));
        $this->assertTrue($this->Value('TRANSMISSION'));
    }

    public function testEncrypted(): void
    {
        $this->Keys = [7 => self::Key];
        $this->Configure(['KeyNumber' => 7, 'Key' => self::KeyHex]);
        $this->assertTrue(VDS_SendEvent($this->Sender, '21', 0, 1, 'Überfall'));
        $this->assertCount(1, $this->Telegrams);
        $this->assertSame(7, $this->Telegrams[0]->KeyNumber);
        $this->assertSame('Überfall', $this->Telegrams[0]->text());
        $this->assertTrue($this->Value('TRANSMISSION'));

        // Die Empfangsstelle kennt den Schlüssel nicht: keine Quittung, die Meldung bleibt stehen.
        $this->Keys = [7 => 'FEDCBA9876543210'];
        $this->Configure(['Retries' => 0]);
        $this->Telegrams = [];
        $this->assertTrue(VDS_SendEvent($this->Sender, '21', 0, 1, ''));
        $this->assertCount(0, $this->Telegrams);
        $this->assertSame(1, $this->Value('QUEUE'));
        $this->assertFalse($this->Value('TRANSMISSION'));
    }

    public function testRetriesAndPause(): void
    {
        $this->Mode = 'silent';
        $this->Configure(['Retries' => 2]);
        $this->assertTrue(VDS_SendEvent($this->Sender, '22', 0, 1, ''));
        // Erster Versuch und zwei Wiederholungen, je eine eigene Verbindung
        $this->assertCount(3, $this->Targets);
        $this->assertSame(1, $this->Value('QUEUE'));
        $this->assertFalse($this->Value('TRANSMISSION'));
        $this->assertSame(VdS2465Sender::RetryPause * 1000, $this->TimerInterval('Transmit'));
        // Eine weitere Meldung reiht sich ein.
        $this->assertTrue(VDS_SendEvent($this->Sender, '23', 0, 2, ''));
        $this->assertSame(2, $this->Value('QUEUE'));

        // Nach der Pause ist die Empfangsstelle wieder da: beide Meldungen gehen in ihrer Reihenfolge raus.
        $this->Mode = 'ack';
        $this->Targets = [];
        $this->Intf()->RequestAction('Transmit', true);
        $this->assertSame([0x22, 0x23], array_map(fn (VdsTelegram $Telegram): int => $Telegram->message()->MessageType, $this->Telegrams));
        $this->assertSame(0, $this->Value('QUEUE'));
        $this->assertTrue($this->Value('TRANSMISSION'));
        $this->assertSame(0, $this->TimerInterval('Transmit'));
    }

    public function testErrorRecordDiscardsMessage(): void
    {
        $this->Mode = 'error';
        $this->assertTrue(VDS_SendEvent($this->Sender, '22', 0, 1, ''));
        // Ein Fehlersatz statt der Quittung: nicht wiederholen, Meldung verwerfen.
        $this->assertCount(1, $this->Targets);
        $this->assertSame(0, $this->Value('QUEUE'));
        $this->assertFalse($this->Value('TRANSMISSION'));
    }

    public function testQueueLimitAndApplyChanges(): void
    {
        $this->Mode = 'silent';
        $this->Configure(['Retries' => 0]);
        for ($Index = 0; $Index < VdS2465Sender::MaxQueue + 5; $Index++) {
            $this->assertTrue(VDS_SendEvent($this->Sender, '22', 0, $Index % 256, ''));
        }
        $this->assertSame(VdS2465Sender::MaxQueue, $this->Value('QUEUE'));
        // Geänderte Einstellungen verwerfen wartende Meldungen.
        $this->Configure(['Retries' => 1]);
        $this->assertSame(0, $this->Value('QUEUE'));
    }

    public function testTriggers(): void
    {
        $Variable = IPS_CreateVariable(VARIABLETYPE_BOOLEAN);
        $Number = IPS_CreateVariable(VARIABLETYPE_INTEGER);
        $this->Configure(['Triggers' => json_encode([
            ['VariableID' => $Variable, 'Value' => 'true', 'Code' => '22', 'Restore' => true, 'Area' => 1, 'Address' => 4, 'Text' => 'Tür', 'Condition' => '[]'],
            // Ohne Rückstellung: Beim Verlassen des Wertes wird nichts gesendet.
            ['VariableID' => $Number, 'Value' => '2', 'Code' => '61', 'Restore' => false, 'Area' => 0, 'Address' => 0, 'Text' => '', 'Condition' => '[]'],
            ['VariableID' => 1, 'Value' => 'true', 'Code' => '22', 'Restore' => true, 'Area' => 0, 'Address' => 0, 'Text' => '', 'Condition' => '[]']
        ])]);
        $this->assertSame(IS_ACTIVE, $this->InstanceStatus());
        $References = IPS_GetReferenceList($this->Sender);
        sort($References);
        $Expected = [$Variable, $Number];
        sort($Expected);
        $this->assertSame($Expected, $References);

        $Telegram = $this->Trigger($Variable, true, false);
        $this->assertSame([0x22, 4, 1, 'Tür'], [$Telegram->message()->MessageType, $Telegram->message()->Address, $Telegram->message()->Area, $Telegram->text()]);
        $Telegram = $this->Trigger($Variable, false, true);
        $this->assertSame([0xA2, 4, 1, 'Tür'], [$Telegram->message()->MessageType, $Telegram->message()->Address, $Telegram->message()->Area, $Telegram->text()]);
        // Ohne Änderung des Werts wird nichts gesendet.
        $this->Intf()->MessageSink(time(), $Variable, VM_UPDATE, [false, false, false]);
        $this->assertCount(0, $this->Telegrams);
        $this->assertSame(0x61, $this->Trigger($Number, 2, 0)->message()->MessageType);
        $this->Intf()->MessageSink(time(), $Number, VM_UPDATE, [1, true, 2]);
        $this->assertCount(0, $this->Telegrams);
        // Ein Wechsel zwischen zwei anderen Werten löst nichts aus.
        $this->Intf()->MessageSink(time(), $Number, VM_UPDATE, [7, true, 5]);
        $this->assertCount(0, $this->Telegrams);

        // Entfernte Zeilen lösen Beobachtung und Referenz.
        $this->Configure(['Triggers' => '[]']);
        $this->assertSame([], IPS_GetReferenceList($this->Sender));
        $this->Intf()->MessageSink(time(), $Variable, VM_UPDATE, [true, true, false]);
        $this->assertCount(0, $this->Telegrams);
    }

    public function testInvalidTriggers(): void
    {
        $Variable = IPS_CreateVariable(VARIABLETYPE_BOOLEAN);
        $Row = ['VariableID' => $Variable, 'Value' => 'true', 'Code' => '22', 'Restore' => true, 'Area' => 0, 'Address' => 0, 'Text' => '', 'Condition' => '[]'];
        // In der Zeile steht die Meldungsart ohne Bit 7; die Rückstellung setzt es selbst.
        foreach ([['Code' => ''], ['Code' => 'A2'], ['Code' => 'XY'], ['Area' => 16], ['Address' => 256], ['Value' => ''], ['Text' => str_repeat('x', 65)]] as $Change) {
            $this->Configure(['Triggers' => json_encode([array_merge($Row, $Change)])]);
            $this->assertSame(IS_EBASE + 2, $this->InstanceStatus(), json_encode($Change));
            $this->Intf()->MessageSink(time(), $Variable, VM_UPDATE, [true, true, false]);
            $this->assertCount(0, $this->Telegrams);
        }
        // Eine gültige Zeile arbeitet trotz einer ungültigen.
        $this->Configure(['Triggers' => json_encode([array_merge($Row, ['Code' => 'XY']), $Row])]);
        $this->assertSame(IS_EBASE + 2, $this->InstanceStatus());
        $this->assertSame(0x22, $this->Trigger($Variable, true, false)->message()->MessageType);
    }

    public function testCyclicTestMessage(): void
    {
        // Abgeschaltet: kein Timer, keine Meldung nach dem Ändern.
        $this->assertSame(0, $this->TimerInterval('Test'));
        $this->assertCount(0, $this->Telegrams);
        // Eingeschaltet: sofort eine Testmeldung, der Timer läuft bis zum nächsten Punkt im Raster.
        $this->Configure(['TestInterval' => 60]);
        $this->assertCount(1, $this->Telegrams);
        $this->assertTrue($this->Telegrams[0]->isTestMessage());
        $Interval = $this->TimerInterval('Test');
        $this->assertGreaterThan(0, $Interval);
        $this->assertLessThanOrEqual(3600 * 1000, $Interval);
        // Der Timer sendet die nächste Testmeldung und stellt sich neu.
        $this->Intf()->RequestAction('Test', true);
        $this->assertCount(2, $this->Telegrams);
        $this->assertGreaterThan(0, $this->TimerInterval('Test'));
        // Start von Symcon
        $this->Intf()->MessageSink(time(), 0, IPS_KERNELSTARTED, []);
        $this->assertCount(3, $this->Telegrams);
    }

    public function testSupervisionMessage(): void
    {
        $this->assertSame(0, $this->TimerInterval('Supervision'));
        $this->Configure(['SupervisionInterval' => 30]);
        $this->assertSame(30000, $this->TimerInterval('Supervision'));
        // Das Ändern der Einstellungen sendet kein Lebenszeichen.
        $this->assertCount(0, $this->Telegrams);
        $this->Intf()->RequestAction('Supervision', true);
        $this->assertCount(1, $this->Telegrams);
        // Ein Telegramm ohne Meldung: nur Uhrzeit, Identnummer, Transportdienst und „Verbindung nicht mehr benötigt“.
        $Telegram = $this->Telegrams[0];
        $this->assertNull($Telegram->message());
        $this->assertFalse($Telegram->isTestMessage());
        $this->assertSame('123456', $Telegram->IdentNumber);
        $this->assertNotNull($Telegram->timestamp());
        $this->assertNotNull($Telegram->record(VdsRecordType::Disconnect));
        $this->assertSame(0, $this->Value('QUEUE'));
        $this->assertTrue($this->Value('TRANSMISSION'));
        $this->assertGreaterThan(0, $this->Value('LAST_ACK'));

        // Die Empfangsstelle antwortet nicht: Das Lebenszeichen bleibt stehen, die Übertragung gilt als gestört.
        $this->Mode = 'silent';
        $this->Configure(['Retries' => 0]);
        $this->Intf()->RequestAction('Supervision', true);
        $this->assertSame(1, $this->Value('QUEUE'));
        $this->assertFalse($this->Value('TRANSMISSION'));
        // Solange etwas wartet, kommt kein weiteres Lebenszeichen dazu.
        $this->Intf()->RequestAction('Supervision', true);
        $this->assertSame(1, $this->Value('QUEUE'));

        $this->Configure(['SupervisionInterval' => 0]);
        $this->assertSame(0, $this->TimerInterval('Supervision'));
    }

    public function testEventCodes(): void
    {
        $Codes = VDS_GetEventCodes($this->Sender);
        $this->assertSame(count(EventCodes::Vds) + count(EventClassifier::VdsCodes), count($Codes));
        $Map = array_column($Codes, 'Text', 'Code');
        $this->assertSame(count($Codes), count($Map));
        foreach (array_keys($Map) as $Code) {
            // Meldungsart ohne Bit 7
            $this->assertMatchesRegularExpression('/^[0-7][0-9A-F]$/', (string) $Code);
        }
        // Jeder Text der Tabellen ist für das Formular übersetzt.
        $Locale = json_decode(file_get_contents(__DIR__ . '/../VdS2465Sender/locale.json'), true)['translations']['de'];
        foreach (array_merge(array_values(EventCodes::Vds), array_column(EventClassifier::VdsCodes, 1)) as $Text) {
            $this->assertArrayHasKey($Text, $Locale);
        }
        // Der Dialog der Auslöser nutzt die Liste.
        $Form = json_decode(IPS_GetConfigurationForm($this->Sender), true);
        $List = array_values(array_filter($Form['elements'], fn ($Element) => ($Element['name'] ?? '') === 'Triggers'))[0];
        $this->assertStringContainsString('VDS_GetEventCodes($id)', $List['form']);
        $id = $this->Sender;
        $Triggers = ['VariableID' => 12345];
        $Dialog = eval($List['form']);
        $this->assertSame(12345, $Dialog[1]['variableID']);
        $this->assertCount(count($Codes) + 1, $Dialog[3]['items'][0]['options']);
        $this->assertSame('', $Dialog[3]['items'][0]['options'][0]['value']);
        $this->assertSame(['VariableID', 'Value', 'Code', 'Restore', 'Area', 'Address', 'Text', 'Condition'], $this->Names($Dialog));
    }

    public function testFormAndLocale(): void
    {
        $Folder = __DIR__ . '/../VdS2465Sender';
        $Form = json_decode(file_get_contents($Folder . '/form.json'), true);
        $Locale = json_decode(file_get_contents($Folder . '/locale.json'), true)['translations']['de'];
        $Module = json_decode(file_get_contents($Folder . '/module.json'), true);
        $this->assertArrayHasKey($Module['name'], $Locale);

        // Jede Beschriftung ist übersetzt.
        $Captions = [];
        array_walk_recursive($Form, function ($Value, $Key) use (&$Captions)
        {
            if (in_array($Key, ['caption', 'suffix'], true) && ($Value !== '')) {
                $Captions[] = $Value;
            }
        });
        $this->assertNotEmpty($Captions);
        foreach ($Captions as $Caption) {
            $this->assertArrayHasKey($Caption, $Locale);
        }
        // Jeder übersetzte Text und jede Fehlermeldung des Moduls steht in der locale.json.
        $Source = file_get_contents($Folder . '/module.php');
        preg_match_all('/Translate\(\'([^\']+)\'\)/', $Source, $Matches);
        $this->assertNotEmpty($Matches[1]);
        preg_match_all('/\$Error = \'([^\']+)\';/', $Source, $Errors);
        $this->assertCount(4, $Errors[1]);
        foreach (array_merge($Matches[1], $Errors[1]) as $Text) {
            $this->assertArrayHasKey($Text, $Locale);
        }

        // Die Liste der Auslöser speichert alle Spalten, die Variable hat den Standardwert 1 (keine Auswahl).
        $List = array_values(array_filter($Form['elements'], fn ($Element) => ($Element['name'] ?? '') === 'Triggers'))[0];
        $Columns = array_column($List['columns'], null, 'name');
        $this->assertSame(['VariableID', 'Value', 'Code', 'Restore', 'Area', 'Address', 'Text', 'Condition'], array_keys($Columns));
        foreach ($Columns as $Column) {
            // Spalten ohne Eingabefeld werden nur mit "save" gespeichert.
            $this->assertTrue(isset($Column['edit']) || ($Column['save'] ?? false), $Column['name']);
            $this->assertArrayHasKey('add', $Column);
        }
        $this->assertSame('[]', $Columns['Condition']['add']);
        $this->assertSame(1, $Columns['VariableID']['add']);
        // Jede Eigenschaft steht im Formular.
        $Names = $this->Names($Form['elements']);
        foreach (array_keys(json_decode(IPS_GetConfiguration($this->Sender), true)) as $Property) {
            $this->assertContains($Property, $Names);
        }
        // Der Button ruft nur eine Funktion auf, sonst erschiene eine Fehlermeldung doppelt.
        $this->assertSame(1, substr_count($Form['actions'][0]['onClick'], 'VDS_'));
        // Der Schlüssel wird nie per Debug ausgegeben.
        $this->assertDoesNotMatchRegularExpression('/SendDebug\([^;]*PropertyKey\b/', $Source);
    }

    public function testActions(): void
    {
        foreach (['sendVdsEvent.json', 'sendVdsResetEvent.json', 'sendVdsTestMessage.json'] as $File) {
            $Action = json_decode(file_get_contents(__DIR__ . '/../actions/' . $File), true);
            $this->assertSame([GUID::VdsSender], $Action['restrictions']['moduleID'], $File);
            $this->assertSame(['Default', 'TestCommands'], $Action['restrictions']['includeEnvironments'], $File);
        }
        // Formular und Ausführung der Aktion „Meldung senden“, wie Symcon sie als Skript startet.
        $Action = json_decode(file_get_contents(__DIR__ . '/../actions/sendVdsEvent.json'), true);
        $_IPS = ['TARGET' => $this->Sender];
        $Form = eval(implode("\n", $Action['form']));
        $this->assertSame(['CODE', 'AREA', 'ADDRESS', 'TEXT'], array_column($Form, 'name'));
        $this->assertCount(count(VDS_GetEventCodes($this->Sender)), $Form[0]['options']);
        $_IPS = ['TARGET' => $this->Sender, 'CODE' => '22', 'AREA' => 2, 'ADDRESS' => 9, 'TEXT' => 'Fenster'];
        // Die Aktion „Rückstellung senden“ hat dasselbe Formular und setzt das Bit 7 selbst.
        $Reset = json_decode(file_get_contents(__DIR__ . '/../actions/sendVdsResetEvent.json'), true);
        $this->assertSame($Action['form'], $Reset['form']);
        eval($Reset['action']);
        $Message = $this->Telegrams[0]->message();
        $this->assertSame([0xA2, 9, 2, 'Fenster'], [$Message->MessageType, $Message->Address, $Message->Area, $this->Telegrams[0]->text()]);
        eval($Action['action']);
        $this->assertSame(0x22, $this->Telegrams[1]->message()->MessageType);
        // Testmeldung
        $Action = json_decode(file_get_contents(__DIR__ . '/../actions/sendVdsTestMessage.json'), true);
        eval($Action['action']);
        $this->assertTrue($this->Telegrams[2]->isTestMessage());
    }

    /**
     * Echte TCP-Verbindung zu einer Empfangsstelle im Kindprozess: zwei Meldungen, je eine eigene Verbindung.
     */
    public function testRealConnection(): void
    {
        VdS2465Sender::$Transport = null;
        $Port = $this->FreePort();
        $Pipes = [];
        $Process = proc_open([PHP_BINARY, __DIR__ . '/VdsEchoReceiver.php', (string) $Port, '2'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $Pipes);
        $this->assertIsResource($Process);
        try {
            $this->assertSame('ready', trim((string) fgets($Pipes[1])));
            $this->Configure(['Host' => '127.0.0.1', 'Port' => $Port, 'Timeout' => 5, 'Retries' => 0]);
            $this->assertTrue(VDS_SendEvent($this->Sender, '22', 1, 7, 'Tür'));
            $this->assertSame(0, $this->Value('QUEUE'));
            $this->assertTrue($this->Value('TRANSMISSION'));
            // Die zweite Meldung baut eine neue Verbindung auf.
            $this->assertTrue(VDS_SendTestMessage($this->Sender));
            $this->assertSame(0, $this->Value('QUEUE'));
        } finally {
            fclose($Pipes[1]);
            fclose($Pipes[2]);
            proc_terminate($Process);
            proc_close($Process);
        }
    }

    /**
     * Niemand hört auf dem Port: Die Meldung bleibt in der Warteschlange, die Übertragung gilt als gestört.
     */
    public function testRealConnectionRefused(): void
    {
        VdS2465Sender::$Transport = null;
        $this->Configure(['Host' => '127.0.0.1', 'Port' => $this->FreePort(), 'Timeout' => 2, 'Retries' => 0]);
        $this->assertTrue(VDS_SendEvent($this->Sender, '22', 0, 1, ''));
        $this->assertSame(1, $this->Value('QUEUE'));
        $this->assertFalse($this->Value('TRANSMISSION'));
    }

    /**
     * Die Empfangsstelle führt den Dialog mit dem Gerät des Senders, wie über eine Verbindung.
     */
    private function Dialogue(VdsDevice $Device): void
    {
        if ($this->Mode === 'silent') {
            return;
        }
        if ($this->Mode === 'error') {
            $this->RejectingDialogue($Device);
            return;
        }
        $Session = new VdsSession(3.0, 9.0, 1);
        $Session->setKeys($this->Keys);
        $Now = 0.0;
        $Result = $Session->connect($Now);
        $Received = false;
        for ($Step = 0; $Step < 12; $Step++) {
            foreach ($Result->Telegrams as $Telegram) {
                $this->Telegrams[] = $Telegram;
            }
            $Received = $Received || (count($Result->Telegrams) > 0);
            if ($Result->Disconnect) {
                return;
            }
            if (count($Result->Send) === 0) {
                $Now = max($Now, $Session->nextDue());
                if ($Now <= 0.0) {
                    return;
                }
                $Result = $Session->tick($Now);
                continue;
            }
            $Bytes = implode('', $Result->Send);
            $Answer = $Device->receive($Bytes);
            if ($Received) {
                // Die Quittung ist beim Gerät, der Sender baut die Verbindung jetzt ab.
                return;
            }
            if ($Answer === '') {
                // Das Gerät antwortet nicht (z. B. falscher Schlüssel): Die Empfangsstelle wiederholt und gibt dann auf.
                $Now = max($Now, $Session->nextDue());
                $Result = $Session->tick($Now);
                continue;
            }
            $Result = $Session->receive($Answer, $Now);
        }
    }

    /**
     * Eine Empfangsstelle, die die Meldung mit einem Fehlersatz statt mit der Quittung beantwortet.
     */
    private function RejectingDialogue(VdsDevice $Device): void
    {
        $Tc = 100;
        $Answer = $Device->receive((new VdsFrameS2(VdsIk::Connect, $Tc++, 0))->build());
        for ($Step = 0; ($Step < 4) && ($Answer !== ''); $Step++) {
            $Frames = VdsFrameS2::extract($Answer);
            $Frame = VdsFrameS2::parse(end($Frames));
            $Data = $Frame->Ik === VdsIk::Data;
            $Payload = $Data ? VdsRecordParser::build([VdsRecord::error(VdsAckCode::NotPossible)]) : '';
            $Answer = $Device->receive((new VdsFrameS2($Data ? VdsIk::Data : VdsIk::Poll, $Tc++, $Frame->Tc + 1, $Payload))->build());
            if ($Data) {
                return;
            }
        }
    }

    /**
     * Ändert eine Variable eines Auslösers und liefert das dadurch gesendete Telegramm.
     */
    private function Trigger(int $VariableID, mixed $Value, mixed $OldValue): VdsTelegram
    {
        $this->Telegrams = [];
        $this->Intf()->MessageSink(time(), $VariableID, VM_UPDATE, [$Value, true, $OldValue]);
        $this->assertCount(1, $this->Telegrams);
        $Telegram = $this->Telegrams[0];
        $this->Telegrams = [];
        return $Telegram;
    }

    /**
     * Liefert alle Namen der Formularelemente.
     *
     * @return string[]
     */
    private function Names(array $Elements): array
    {
        $Names = [];
        array_walk_recursive($Elements, function ($Value, $Key) use (&$Names)
        {
            if ($Key === 'name') {
                $Names[] = $Value;
            }
        });
        return $Names;
    }

    /**
     * Liefert einen gerade freien Port auf 127.0.0.1.
     */
    private function FreePort(): int
    {
        $Socket = stream_socket_server('tcp://127.0.0.1:0', $ErrorCode, $ErrorText);
        $Name = stream_socket_get_name($Socket, false);
        fclose($Socket);
        return (int) substr($Name, strrpos($Name, ':') + 1);
    }

    private function Intf(): object
    {
        return IPS\InstanceManager::getInstanceInterface($this->Sender);
    }

    private function Configure(array $Config): void
    {
        $Current = json_decode(IPS_GetConfiguration($this->Sender), true);
        IPS_SetConfiguration($this->Sender, json_encode(array_merge($Current, $Config)));
        IPS_ApplyChanges($this->Sender);
    }

    private function InstanceStatus(): int
    {
        return IPS_GetInstance($this->Sender)['InstanceStatus'];
    }

    private function Value(string $Ident): mixed
    {
        return GetValue(IPS_GetObjectIDByIdent($Ident, $this->Sender));
    }

    private function TimerInterval(string $Name): int
    {
        $Method = new ReflectionMethod($this->Intf(), 'GetTimerInterval');
        return (int) $Method->invoke($this->Intf(), $Name);
    }
}
