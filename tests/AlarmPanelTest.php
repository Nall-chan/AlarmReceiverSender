<?php

declare(strict_types=1);

include_once __DIR__ . '/stubs/autoload.php';
require_once __DIR__ . '/../libs/DC09Protocol.php';
require_once __DIR__ . '/PresentationAssertions.php';

use PHPUnit\Framework\TestCase;
use SIADC09\AlarmType;
use SIADC09\ArmState;
use SIADC09\Category;
use SIADC09\Event;
use SIADC09\EventClassifier;
use SIADC09\EventCodes;
use SIADC09\FrameBuilder;
use SIADC09\GUID;
use SIADC09\MessageType;
use SIADC09\PanelText;

/**
 * Tests des Alarm Panels: Meldungen laufen wie im Betrieb über Server Socket und DC09 Receiver.
 */
class AlarmPanelTest extends TestCase
{
    use PresentationAssertions;

    private const Host = '192.0.2.10';
    private const Areas = [['Number' => 1, 'Name' => 'Haus'], ['Number' => 2, 'Name' => '']];
    private const Zones = [
        ['Number' => 7, 'Name' => 'Flur', 'Type' => AlarmType::Burglary],
        ['Number' => 8, 'Name' => '', 'Type' => AlarmType::Fire]
    ];

    private int $Socket;
    private int $Receiver;
    private int $Panel;
    private int $Sequence = 0;

    public function setUp(): void
    {
        IPS\Kernel::reset();
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/../library.json');
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/stubs/IOStubs/library.json');
        parent::setUp();
        $this->Socket = IPS_CreateInstance(GUID::ServerSocket);
        IPS_SetConfiguration($this->Socket, json_encode(['Open' => true, 'Port' => '12300']));
        IPS_ApplyChanges($this->Socket);
        $this->Receiver = IPS_CreateInstance(GUID::Receiver);
        IPS_ConnectInstance($this->Receiver, $this->Socket);
        IPS_SetConfiguration($this->Receiver, json_encode(['Accounts' => json_encode([
            ['Account' => '1111', 'Key' => '', 'WindowPast' => 40, 'WindowFuture' => 20],
            ['Account' => '2222', 'Key' => '', 'WindowPast' => 40, 'WindowFuture' => 20]
        ])]));
        IPS_ApplyChanges($this->Receiver);
        $this->Panel = IPS_CreateInstance(GUID::AlarmPanel);
        IPS_ConnectInstance($this->Panel, $this->Receiver);
        $this->Configure(['Account' => '1111', 'Areas' => json_encode(self::Areas), 'Zones' => json_encode(self::Zones)]);
    }

    /**
     * Jede Variable nutzt nur Parameter, die ihre Darstellung für den Variablentyp kennt, mit dem richtigen Typ.
     */
    public function testPresentationParameters(): void
    {
        // Ohne Bereiche entsteht zusätzlich der Gesamtzustand, danach kommen Bereiche und Zonen wieder dazu.
        $this->Configure(['Areas' => '[]']);
        $this->Configure(['Areas' => json_encode(self::Areas), 'Outputs' => json_encode([['Number' => 3, 'Name' => '']])]);
        $Checked = $this->assertPresentationParameters($this->Panel);
        $this->assertContains('OUTPUT_3', $Checked);
        foreach (['STATE', 'AREA_1', 'AREA_2', 'ALARM', 'ALARM_TYPE', 'TAMPER', 'TROUBLE', 'AC_LOSS', 'LOW_BATTERY', 'ZONE_7', 'ZONE_8', 'LAST_CODE', 'LAST_TEXT', 'LAST_ZONE', 'LAST_AREA', 'LAST_TIME', 'RAW', 'PANEL_TEXT', 'CONNECTION'] as $Ident) {
            $this->assertContains($Ident, $Checked);
        }
    }

    public function testStatusAndSummary(): void
    {
        $this->assertSame(IS_ACTIVE, IPS_GetInstance($this->Panel)['InstanceStatus']);
        $this->assertSame('1111', IPS_GetObject($this->Panel)['ObjectSummary']);
        $this->Configure(['Account' => 'xyz']);
        $this->assertSame(201, IPS_GetInstance($this->Panel)['InstanceStatus']);
        $this->Configure(['Account' => '']);
        $this->assertSame(IS_INACTIVE, IPS_GetInstance($this->Panel)['InstanceStatus']);
        $this->Configure(['Account' => 'abc']);
        $this->assertSame(IS_ACTIVE, IPS_GetInstance($this->Panel)['InstanceStatus']);
        $this->assertSame('ABC', IPS_GetObject($this->Panel)['ObjectSummary']);
    }

    public function testVariables(): void
    {
        $Intf = IPS\InstanceManager::getInstanceInterface($this->Panel);
        $this->assertSame('Haus', IPS_GetName($this->Id('AREA_1')));
        $this->assertSame(sprintf($Intf->Translate('Area %d'), 2), IPS_GetName($this->Id('AREA_2')));
        $this->assertSame('Flur', IPS_GetName($this->Id('ZONE_7')));
        $this->assertSame(sprintf($Intf->Translate('Zone %d'), 8), IPS_GetName($this->Id('ZONE_8')));
        // Der Gesamtzustand entsteht beim Anlegen der Instanz (noch ohne Bereiche) und bleibt erhalten.
        $this->assertTrue($this->Has('STATE'));
        foreach (['ALARM', 'ALARM_TYPE', 'TAMPER', 'TROUBLE', 'AC_LOSS', 'LOW_BATTERY', 'LAST_CODE', 'LAST_TEXT', 'LAST_ZONE', 'LAST_AREA', 'LAST_TIME', 'RAW', 'PANEL_TEXT', 'CONNECTION'] as $Ident) {
            $this->assertTrue($this->Has($Ident), $Ident);
        }
        $this->assertSame(ArmState::Unknown, $this->Value('AREA_1'));

        // Entfernte Zeilen löschen ihre Variable, vorhandene Variablen werden nicht umbenannt.
        IPS_SetName($this->Id('ZONE_7'), 'Mein Name');
        $this->Configure(['Areas' => '[]', 'Zones' => json_encode([['Number' => 7, 'Name' => 'Anders', 'Type' => AlarmType::Burglary]])]);
        $this->assertFalse($this->Has('AREA_1'));
        $this->assertFalse($this->Has('ZONE_8'));
        $this->assertSame('Mein Name', IPS_GetName($this->Id('ZONE_7')));
        $this->assertTrue($this->Has('STATE'));
        // Eine unlesbare Liste löscht nichts.
        $this->Configure(['Zones' => 'kaputt']);
        $this->assertTrue($this->Has('ZONE_7'));
    }

    public function testArmStates(): void
    {
        $this->Sia('Nri1/CL003');
        $this->assertSame(ArmState::Armed, $this->Value('AREA_1'));
        $this->assertSame(ArmState::Unknown, $this->Value('AREA_2'));
        $this->Sia('Nri2/NL003');
        $this->assertSame(ArmState::Partial, $this->Value('AREA_2'));
        $this->Sia('Nri1/OP003');
        $this->assertSame(ArmState::Disarmed, $this->Value('AREA_1'));
        $this->assertSame(ArmState::Partial, $this->Value('AREA_2'));
        // Ohne Bereich oder mit unbekanntem Bereich: Gesamtzustand
        $this->assertSame(ArmState::Unknown, $this->Value('STATE'));
        $this->Sia('NCL003');
        $this->assertSame(ArmState::Armed, $this->Value('STATE'));
        $this->Sia('Nri9/OP003');
        $this->assertSame(ArmState::Disarmed, $this->Value('STATE'));
        $this->assertSame(ArmState::Disarmed, $this->Value('AREA_1'));
    }

    public function testAlarmAndZone(): void
    {
        $Time = time() - 5;
        $this->Sia('Nri1/BA007^Flur PIR^', $Time);
        $this->assertTrue($this->Value('ALARM'));
        $this->assertSame(AlarmType::Burglary, $this->Value('ALARM_TYPE'));
        $this->assertTrue($this->Value('ZONE_7'));
        $this->assertFalse($this->Value('ZONE_8'));
        $this->assertSame('BA', $this->Value('LAST_CODE'));
        $this->assertSame($this->Translate('Burglary alarm') . ': Flur PIR', $this->Value('LAST_TEXT'));
        $this->assertSame(7, $this->Value('LAST_ZONE'));
        $this->assertSame(1, $this->Value('LAST_AREA'));
        $this->assertSame($Time, $this->Value('LAST_TIME'));
        $this->assertSame('Nri1/BA007^Flur PIR^', $this->Value('RAW'));

        // Zweiter Alarm in nicht gelisteter Zone; erst wenn beide zurückgestellt sind, endet der Alarm.
        $this->Sia('Nri1/FA020');
        $this->assertSame(AlarmType::Fire, $this->Value('ALARM_TYPE'));
        $this->Sia('Nri1/BR007');
        $this->assertFalse($this->Value('ZONE_7'));
        $this->assertTrue($this->Value('ALARM'));
        $this->Sia('Nri1/FR020');
        $this->assertFalse($this->Value('ALARM'));
        // Die Art des letzten Alarms bleibt stehen.
        $this->assertSame(AlarmType::Fire, $this->Value('ALARM_TYPE'));
        $this->assertEqualsWithDelta(time(), $this->Value('LAST_TIME'), 2);
    }

    public function testDisarmAndCancelEndAlarms(): void
    {
        $this->Sia('Nri1/BA007');
        $this->Sia('Nri2/FA008');
        $this->Sia('Nri1/OP001');
        // Unscharf beendet nur die Alarme des eigenen Bereichs.
        $this->assertFalse($this->Value('ZONE_7'));
        $this->assertTrue($this->Value('ZONE_8'));
        $this->assertTrue($this->Value('ALARM'));
        $this->Sia('Nri1/BA007');
        $this->Sia('NBC000');
        $this->assertFalse($this->Value('ZONE_7'));
        $this->assertTrue($this->Value('ALARM'));
        $this->Sia('NOC000');
        $this->assertFalse($this->Value('ALARM'));
        // Der Gesamtzustand beendet alle Alarme.
        $this->Sia('Nri1/BA007');
        $this->Sia('Nri2/FA008');
        $this->Sia('NOP001');
        $this->assertFalse($this->Value('ALARM'));
        $this->assertFalse($this->Value('ZONE_8'));
    }

    public function testUntypedAlarmUsesZoneType(): void
    {
        $this->Sia('Nri1/UA008');
        $this->assertSame(AlarmType::Fire, $this->Value('ALARM_TYPE'));
        $this->Sia('Nri1/UA099');
        $this->assertSame(AlarmType::Technical, $this->Value('ALARM_TYPE'));
    }

    public function testTamperTroublePowerBattery(): void
    {
        $Pairs = ['TAMPER' => ['TA', 'TR'], 'TROUBLE' => ['BT', 'BJ'], 'AC_LOSS' => ['AT', 'AR'], 'LOW_BATTERY' => ['YT', 'YR']];
        foreach ($Pairs as $Ident => [$Set, $Reset]) {
            $this->Sia('Nri1/' . $Set . '007');
            $this->assertTrue($this->Value($Ident), $Ident);
            $this->assertFalse($this->Value('ALARM'));
            // Sabotage und Störung lösen die Zone aus, Netz und Akku nicht.
            $this->assertSame(in_array($Ident, ['TAMPER', 'TROUBLE'], true), $this->Value('ZONE_7'), $Ident);
            $this->Sia('Nri1/' . $Reset . '007');
            $this->assertFalse($this->Value($Ident), $Ident);
            $this->assertFalse($this->Value('ZONE_7'));
        }
    }

    public function testContactId(): void
    {
        $this->Cid('1130 01 007');
        $this->assertTrue($this->Value('ALARM'));
        $this->assertSame(AlarmType::Burglary, $this->Value('ALARM_TYPE'));
        $this->assertTrue($this->Value('ZONE_7'));
        $this->assertSame(['130', 7, 1, '1130 01 007'], [$this->Value('LAST_CODE'), $this->Value('LAST_ZONE'), $this->Value('LAST_AREA'), $this->Value('RAW')]);
        $this->Cid('3130 01 007');
        $this->assertFalse($this->Value('ALARM'));
        $this->assertSame($this->Translate('Burglary alarm restored'), $this->Value('LAST_TEXT'));
        // 3 = geschlossen (scharf), 1 = geöffnet (unscharf)
        $this->Cid('3401 01 003');
        $this->assertSame(ArmState::Armed, $this->Value('AREA_1'));
        $this->Cid('1401 01 003');
        $this->assertSame(ArmState::Disarmed, $this->Value('AREA_1'));
        $this->Cid('3441 02 003');
        $this->assertSame(ArmState::Partial, $this->Value('AREA_2'));
        // Bereich 00 ist nicht in der Liste: Gesamtzustand
        $this->Cid('3401 00 003');
        $this->assertSame(ArmState::Armed, $this->Value('STATE'));
        $this->Cid('1301 00 000');
        $this->assertTrue($this->Value('AC_LOSS'));
        $this->Cid('3301 00 000');
        $this->assertFalse($this->Value('AC_LOSS'));
        $this->Cid('1154 01 099');
        $this->assertSame(AlarmType::Water, $this->Value('ALARM_TYPE'));
        $this->Cid('1406 01 003');
        $this->assertFalse($this->Value('ALARM'));
    }

    public function testUnknownCodeAndOtherAccount(): void
    {
        $this->Sia('Nri1/QQ005^Text der Zentrale^');
        $this->assertSame(['QQ', 'Text der Zentrale', 5], [$this->Value('LAST_CODE'), $this->Value('LAST_TEXT'), $this->Value('LAST_ZONE')]);
        $this->assertFalse($this->Value('ALARM'));
        // Meldungen anderer Konten ändern nichts.
        $this->Sia('Nri1/BA007', null, '2222');
        $this->assertFalse($this->Value('ALARM'));
        $this->assertSame('QQ', $this->Value('LAST_CODE'));
    }

    public function testSupervision(): void
    {
        $Intf = IPS\InstanceManager::getInstanceInterface($this->Panel);
        $this->assertFalse($this->Value('CONNECTION'));
        $this->Configure(['SupervisionTimeout' => 10]);
        $this->assertSame(600000, $this->TimerInterval());
        $this->Sia('Nri1/CL003');
        $this->assertTrue($this->Value('CONNECTION'));
        // Der Timer läuft ab: Verbindung gestört, bis die nächste Meldung kommt.
        $Intf->RequestAction('Supervision', true);
        $this->assertFalse($this->Value('CONNECTION'));
        $this->assertSame(0, $this->TimerInterval());
        // Ein Lebenszeichen genügt und ändert die letzte Meldung nicht.
        $this->Receive(FrameBuilder::event(MessageType::Supervision, 0, '1111', ''));
        $this->assertTrue($this->Value('CONNECTION'));
        $this->assertSame(600000, $this->TimerInterval());
        $this->assertSame('CL', $this->Value('LAST_CODE'));
        $this->Configure(['SupervisionTimeout' => 0]);
        $this->assertSame(0, $this->TimerInterval());
    }

    public function testStateSurvivesApplyChanges(): void
    {
        $this->Sia('Nri1/BA007');
        $this->Sia('Nri1/FA020');
        $this->Configure(['SupervisionTimeout' => 5]);
        $this->Sia('Nri1/BR007');
        $this->assertTrue($this->Value('ALARM'));
        $this->Sia('Nri1/FR020');
        $this->assertFalse($this->Value('ALARM'));
    }

    public function testClassifier(): void
    {
        $Event = new Event();
        $Event->Format = MessageType::SiaDcs;
        $Event->Code = 'BA';
        $Result = EventClassifier::classify($Event);
        $this->assertSame([Category::Alarm, false, AlarmType::Burglary], [$Result->Category, $Result->Restore, $Result->AlarmType]);
        $Event->Code = 'QQ';
        $this->assertNull(EventClassifier::classify($Event));

        $Event->Format = MessageType::AdmCid;
        $Event->Code = '401';
        $Event->Qualifier = Event::CidRestore;
        $Result = EventClassifier::classify($Event);
        $this->assertSame([Category::Arm, false, ArmState::Armed], [$Result->Category, $Result->Restore, $Result->ArmState]);
        $Event->Qualifier = Event::CidNew;
        $this->assertSame(ArmState::Disarmed, EventClassifier::classify($Event)->ArmState);
        $Event->Code = '602';
        $Event->Qualifier = Event::CidRestore;
        $this->assertSame([Category::Test, false], [EventClassifier::classify($Event)->Category, EventClassifier::classify($Event)->Restore]);
        $Event->Code = '999';
        $this->assertNull(EventClassifier::classify($Event));

        // Jede Rückstellung hat in ihrer Gruppe mindestens einen auslösenden Code.
        $Setting = [];
        foreach (EventClassifier::SiaCodes as $Entry) {
            if (!$Entry[2]) {
                $Setting[$Entry[0]] = true;
            }
        }
        foreach (EventClassifier::SiaCodes as $Code => $Entry) {
            $this->assertMatchesRegularExpression('/^[A-Z]{2}$/', $Code);
            $this->assertArrayHasKey($Entry[0], $Setting, $Code);
        }
        foreach (array_keys(EventClassifier::CidCodes) as $Code) {
            $this->assertMatchesRegularExpression('/^\d{3}$/', (string) $Code);
        }
    }

    /**
     * Der Text, den die Alarmzentrale mitsendet (nach einem Mitschnitt), erscheint in einer eigenen Variable.
     */
    public function testPanelText(): void
    {
        $DeviceText = fn (string $Text) => [['Id' => 'Z', 'Value' => 'Typ 1234 V1.00;;;;' . $Text]];
        $this->Receive(FrameBuilder::event(MessageType::AdmCid, ++$this->Sequence, '1111', '1350 00 000', '', '', '0', time(), $DeviceText("Ethernet-St\xF6rung")));
        $this->assertSame('Ethernet-Störung', $this->Value('PANEL_TEXT'));
        $this->assertSame('350', $this->Value('LAST_CODE'));
        $this->Receive(FrameBuilder::event(MessageType::AdmCid, ++$this->Sequence, '1111', '3350 00 000', '', '', '0', time(), $DeviceText('Ethernet okay')));
        $this->assertSame('Ethernet okay', $this->Value('PANEL_TEXT'));
        // Alarmtext in den Zusatzdaten I hat Vorrang
        $this->Receive(FrameBuilder::event(MessageType::AdmCid, ++$this->Sequence, '1111', '1130 00 004', '', '', '0', time(), [['Id' => 'Z', 'Value' => 'a;b'], ['Id' => 'I', 'Value' => 'Fenster Bad']]));
        $this->assertSame('Fenster Bad', $this->Value('PANEL_TEXT'));
        // Text im Ereignis (SIA-DCS)
        $this->Sia('Nri1/BA005^Text der Zentrale^');
        $this->assertSame('Text der Zentrale', $this->Value('PANEL_TEXT'));
        // Meldung ohne Text leert die Variable
        $this->Cid('3130 00 004');
        $this->assertSame('', $this->Value('PANEL_TEXT'));
        $this->assertSame('', PanelText::fromExtendedData([['Id' => 'Z', 'Value' => 'ohne Trenner'], ['Id' => 'M', 'Value' => '0026B9E4268B']]));
    }

    public function testVerificationVariable(): void
    {
        $Url = 'https://camera.example/clip?id=42&token=abc';
        $Extended = [['Id' => 'V', 'Value' => $Url], ['Id' => 'M', 'Value' => '0026B9E4268B']];
        // Ohne die Experteneinstellung gibt es die Variable nicht.
        $this->assertFalse($this->Has('VERIFICATION'));
        $this->Receive(FrameBuilder::event(MessageType::SiaDcs, ++$this->Sequence, '1111', 'Nri1/BA007', '', '', '0', time(), $Extended));
        $this->assertFalse($this->Has('VERIFICATION'));

        $this->Configure(['VerificationVariable' => true]);
        $this->assertTrue($this->Has('VERIFICATION'));
        $this->assertSame('', $this->Value('VERIFICATION'));
        $this->Receive(FrameBuilder::event(MessageType::SiaDcs, ++$this->Sequence, '1111', 'Nri1/BA007', '', '', '0', time(), $Extended));
        $this->assertSame($Url, $this->Value('VERIFICATION'));
        // Eine Meldung ohne Verifikationsdaten leert die Variable.
        $this->Sia('Nri1/BR007');
        $this->assertSame('', $this->Value('VERIFICATION'));

        $this->Configure(['VerificationVariable' => false]);
        $this->assertFalse($this->Has('VERIFICATION'));
        $this->assertSame($Url, PanelText::verification($Extended));
        $this->assertSame('', PanelText::verification([['Id' => 'I', 'Value' => 'Text']]));
    }

    public function testScript(): void
    {
        $GLOBALS['DC09ScriptRuns'] = [];
        $ScriptID = IPS_CreateScript(0);
        IPS_SetScriptContent($ScriptID, '<?php $GLOBALS["DC09ScriptRuns"][] = $_IPS;');
        // Ohne Skript passiert nichts.
        $this->Sia('Nri1/BA007');
        $this->assertCount(0, $GLOBALS['DC09ScriptRuns']);

        $this->Configure(['Script' => $ScriptID]);
        $this->assertContains($ScriptID, IPS_GetReferenceList($this->Panel));
        $Url = 'https://camera.example/clip?id=42';
        $Time = time();
        $this->Receive(FrameBuilder::event(MessageType::SiaDcs, ++$this->Sequence, '1111', 'Nri1/BA007^Flur^', '', '', '0', $Time, [
            ['Id' => 'V', 'Value' => $Url], ['Id' => 'M', 'Value' => '0026B9E4268B'], ['Id' => 'K', 'Value' => 'geheim']
        ]));
        $this->assertCount(1, $GLOBALS['DC09ScriptRuns']);
        $Run = $GLOBALS['DC09ScriptRuns'][0];
        $this->assertSame('DC09', $Run['SENDER']);
        $this->assertSame($this->Panel, $Run['INSTANCE']);
        $this->assertSame('1111', $Run['ACCOUNT']);
        $this->assertSame(MessageType::SiaDcs, $Run['FORMAT']);
        $this->assertSame('BA', $Run['CODE']);
        $this->assertSame(1, $Run['AREA']);
        $this->assertSame(7, $Run['ZONE']);
        $this->assertSame($this->Value('LAST_TEXT'), $Run['TEXT']);
        $this->assertSame('Flur', $Run['PANEL_TEXT']);
        $this->assertSame($Time, $Run['TIMESTAMP']);
        $this->assertFalse($Run['ENCRYPTED']);
        $this->assertSame(self::Host, $Run['CLIENT_IP']);
        $this->assertSame($Url, $Run['VERIFICATION']);
        $this->assertStringContainsString('BA007', $Run['DATA']);
        // Alle Zusatzdaten außer dem Schlüssel
        $this->assertSame(['V' => $Url, 'M' => '0026B9E4268B'], json_decode($Run['EXTENDED_DATA'], true));

        // Contact ID mit Kennzeichen, ohne Zusatzdaten
        $this->Cid('3130 01 007');
        $Run = $GLOBALS['DC09ScriptRuns'][1];
        $this->assertSame('130', $Run['CODE']);
        $this->assertSame('3', $Run['QUALIFIER']);
        $this->assertSame('{}', $Run['EXTENDED_DATA']);
        $this->assertSame('', $Run['VERIFICATION']);

        // Lebenszeichen starten das Skript nicht.
        $this->Receive(FrameBuilder::event(MessageType::Supervision, ++$this->Sequence, '1111', ''));
        $this->assertCount(2, $GLOBALS['DC09ScriptRuns']);

        // Ohne Skript wird die Referenz gelöst.
        $this->Configure(['Script' => 1]);
        $this->assertNotContains($ScriptID, IPS_GetReferenceList($this->Panel));
        $this->Sia('Nri1/BR007');
        $this->assertCount(2, $GLOBALS['DC09ScriptRuns']);
    }

    public function testCodesWithoutEffectShowText(): void
    {
        // SIA-DCS: Text aus der Codetabelle, kein Zustand
        $this->Sia('Nri1/JT000');
        $this->assertSame(['JT', $this->Translate('Time changed')], [$this->Value('LAST_CODE'), $this->Value('LAST_TEXT')]);
        $this->Sia('Nri1/BB007^Flur^');
        $this->assertSame($this->Translate('Burglary bypass') . ': Flur', $this->Value('LAST_TEXT'));
        $this->assertFalse($this->Value('ALARM'));
        $this->assertFalse($this->Value('TROUBLE'));

        // Contact ID: Rückstellung mit Zusatz, bei 400 bis 499 ohne
        $this->Cid('1570 01 007');
        $this->assertSame($this->Translate('Zone bypass'), $this->Value('LAST_TEXT'));
        $this->Cid('3570 01 007');
        $this->assertSame(sprintf($this->Translate('%s (restored)'), $this->Translate('Zone bypass')), $this->Value('LAST_TEXT'));
        $this->Cid('3452 01 002');
        $this->assertSame($this->Translate('Late open/close'), $this->Value('LAST_TEXT'));
    }

    public function testAdditionalStateCodes(): void
    {
        // Störungen weiterer Melderarten
        $this->Sia('Nri1/WT007');
        $this->assertTrue($this->Value('TROUBLE'));
        $this->assertSame($this->Translate('Water trouble'), $this->Value('LAST_TEXT'));
        $this->Sia('Nri1/WJ007');
        $this->assertFalse($this->Value('TROUBLE'));
        // Sabotage am Funkempfänger
        $this->Sia('Nri1/XS000');
        $this->assertTrue($this->Value('TAMPER'));
        $this->Sia('Nri1/XJ000');
        $this->assertFalse($this->Value('TAMPER'));
        // Intern scharf (erzwungen)
        $this->Sia('Nri1/NF000');
        $this->assertSame(ArmState::Partial, $this->Value('AREA_1'));

        // Contact ID: Wirkung aus dem Klassifizierer, Text aus der Codetabelle
        $this->Cid('1158 01 007');
        $this->assertTrue($this->Value('ALARM'));
        $this->assertSame(AlarmType::Technical, $this->Value('ALARM_TYPE'));
        $this->assertSame($this->Translate('High temperature'), $this->Value('LAST_TEXT'));
        $this->Cid('3158 01 007');
        $this->assertFalse($this->Value('ALARM'));
        $this->assertSame(sprintf($this->Translate('%s (restored)'), $this->Translate('High temperature')), $this->Value('LAST_TEXT'));
        $this->Cid('1338 01 000');
        $this->assertTrue($this->Value('LOW_BATTERY'));
        $this->Cid('3338 01 000');
        $this->assertFalse($this->Value('LOW_BATTERY'));
        $this->Cid('1344 01 000');
        $this->assertTrue($this->Value('TROUBLE'));
        $this->Cid('3344 01 000');
        $this->assertFalse($this->Value('TROUBLE'));
    }

    public function testCodeTables(): void
    {
        // Jeder SIA-Code steht genau einmal: mit Wirkung im Klassifizierer oder nur mit Text in der Codetabelle.
        $this->assertSame([], array_intersect(array_keys(EventClassifier::SiaCodes), array_keys(EventCodes::Sia)));
        $this->assertCount(325, EventClassifier::SiaCodes + EventCodes::Sia);
        foreach (array_keys(EventCodes::Sia) as $Code) {
            $this->assertMatchesRegularExpression('/^[A-Z]{2}$/', $Code);
        }
        // Contact ID: Ein leerer Text im Klassifizierer verlangt einen Eintrag in der Codetabelle und umgekehrt.
        foreach (EventClassifier::CidCodes as $Code => $Entry) {
            $this->assertSame($Entry[1] === '', isset(EventCodes::Cid[$Code]), (string) $Code);
            $this->assertSame($Entry[1] === '', $Entry[2] === '', (string) $Code);
        }
        foreach (array_keys(EventCodes::Cid) as $Code) {
            $this->assertMatchesRegularExpression('/^\d{3}$/', (string) $Code);
        }
        $Event = new Event();
        $Event->Format = MessageType::AdmCid;
        $Event->Code = '999';
        $this->assertNull(EventCodes::describe($Event));
        $Event->Format = MessageType::SiaDcs;
        $Event->Code = 'QQ';
        $this->assertNull(EventCodes::describe($Event));
        // VdS 2465: Der Block 7xH ist firmenspezifisch und hat nur einen allgemeinen Text, 55H ist eine Störung.
        $Event->Format = MessageType::Vds;
        $Event->Code = '72';
        $Event->Qualifier = Event::VdsRestore;
        $this->assertSame(['Manufacturer-specific message', true], EventCodes::describe($Event));
        $this->assertNull(EventClassifier::classify($Event));
        $Event->Code = '55';
        $this->assertNull(EventCodes::describe($Event));
        $this->assertSame([Category::Trouble, true, 'System trouble restored'], [EventClassifier::classify($Event)->Category, EventClassifier::classify($Event)->Restore, EventClassifier::classify($Event)->Text]);
    }

    public function testFormAndLocale(): void
    {
        $Folder = __DIR__ . '/../AlarmPanel';
        $Form = json_decode(file_get_contents($Folder . '/form.json'), true);
        $Locale = json_decode(file_get_contents($Folder . '/locale.json'), true)['translations']['de'];
        $Module = json_decode(file_get_contents($Folder . '/module.json'), true);
        $this->assertArrayHasKey($Module['name'], $Locale);

        $Texts = array_merge(EventClassifier::texts(), EventCodes::texts());
        array_walk_recursive($Form, function ($Value, $Key) use (&$Texts)
        {
            if (in_array($Key, ['caption', 'suffix'], true)) {
                $Texts[] = $Value;
            }
        });
        $Source = file_get_contents($Folder . '/module.php');
        preg_match_all('/Translate\(\'([^\']+)\'\)/', $Source, $Matches);
        $Texts = array_merge($Texts, $Matches[1]);
        // Namen und Beschriftungen, die über die Hilfsfunktionen übersetzt werden
        preg_match_all('/Maintain(?:Boolean|Text|Number)\(self::\w+(?: \. \$\w+)?, ([^;]+)\);/', $Source, $Calls);
        foreach ($Calls[1] as $Arguments) {
            $FromConfiguration = str_starts_with($Arguments, '$Name');
            if ($FromConfiguration) {
                // Name aus der Konfiguration: nur die Beschriftungen der Zustände
                $Arguments = substr($Arguments, 5);
            }
            preg_match_all('/\'([^\']+)\'/', $Arguments, $Strings);
            // Boolean: Name und zwei Beschriftungen, danach folgen die Symbole. Text und Nummer: nur der Name.
            $Count = $FromConfiguration ? 2 : ((count($Strings[1]) >= 4) ? 3 : 1);
            $Texts = array_merge($Texts, array_slice($Strings[1], 0, $Count));
        }
        $Texts = array_merge($Texts, array_values(ArmState::Names), array_values(AlarmType::Names));
        $this->assertGreaterThan(80, count($Texts));
        foreach (array_unique($Texts) as $Text) {
            $this->assertArrayHasKey($Text, $Locale, $Text);
        }

        // Alle Spalten der Listen werden gespeichert.
        foreach (['Areas' => ['Number', 'Name'], 'Zones' => ['Number', 'Name', 'Type']] as $Name => $Expected) {
            $List = array_values(array_filter($Form['elements'], fn ($Element) => ($Element['name'] ?? '') === $Name))[0];
            $this->assertSame($Expected, array_column($List['columns'], 'name'));
            foreach ($List['columns'] as $Column) {
                $this->assertArrayHasKey('edit', $Column);
            }
        }
    }

    public function testDiagnostics(): void
    {
        $this->Sia('Nri1/CL000');
        $this->Receive(FrameBuilder::event(MessageType::AdmCid, ++$this->Sequence, '1111', '1130 01 007', '', '', '0', time(), [['Id' => 'Z', 'Value' => "Typ 1234 V1.00;;;;K\xFCche"]]));
        $this->Receive(FrameBuilder::event(MessageType::Supervision, ++$this->Sequence, '1111', '', '', '', '0', time()));
        $Url = ALARMPANEL_GetDiagnostics($this->Panel);
        $this->assertStringStartsWith('data:application/json;base64,', $Url);
        $Data = json_decode(base64_decode(substr($Url, strlen('data:application/json;base64,')), true), true);
        $this->assertIsArray($Data);
        $this->assertSame('1111', $Data['Account']);
        $this->assertSame(self::Areas, $Data['Areas']);
        $this->assertSame(self::Zones, $Data['Zones']);
        $this->assertTrue($Data['Variables']['ALARM']['Value']);
        $this->assertSame('Küche', $Data['Variables']['PANEL_TEXT']['Value']);
        $this->assertSame(1, $Data['SupervisionCount']);
        $this->assertNotSame('', $Data['SupervisionLast']);
        // Lebenszeichen stehen nicht in der Liste der Meldungen
        $this->assertCount(2, $Data['Messages']);
        $Message = $Data['Messages'][1];
        $this->assertSame(MessageType::AdmCid, $Message['Type']);
        $this->assertSame('1130 01 007', $Message['Data']);
        $Event = $Message['Events'][0];
        $this->assertSame(['130', '01', '007'], [$Event['Code'], $Event['Area'], $Event['Zone']]);
        $this->assertIsArray($Event['Effect']);
        $this->assertNotSame('', $Event['ShownText']);
        $this->assertNotEmpty($Message['Pending']);
        $this->assertSame($Data['Pending'], $Message['Pending']);

        // Höchstens 50 Meldungen, die Diagnosedaten überstehen eine Änderung der Konfiguration
        for ($i = 0; $i < 60; $i++) {
            $this->Cid('1130 01 007');
        }
        $this->Configure(['SupervisionTimeout' => 5]);
        $Data = json_decode(base64_decode(substr(ALARMPANEL_GetDiagnostics($this->Panel), strlen('data:application/json;base64,'))), true);
        $this->assertCount(50, $Data['Messages']);
    }

    public function testDiagnosticsButton(): void
    {
        $Form = json_decode(file_get_contents(__DIR__ . '/../AlarmPanel/form.json'), true);
        // Erstes Element ist das Testcenter, danach folgt der Button der Diagnosedaten.
        $this->assertSame('TestCenter', $Form['actions'][0]['type']);
        $Button = $Form['actions'][1];
        $this->assertSame('Button', $Button['type']);
        $this->assertSame('echo ALARMPANEL_GetDiagnostics($id);', $Button['onClick']);
        $this->assertStringEndsWith('.json', $Button['download']);
    }

    private function Configure(array $Config): void
    {
        $Current = json_decode(IPS_GetConfiguration($this->Panel), true);
        IPS_SetConfiguration($this->Panel, json_encode(array_merge($Current, $Config)));
        IPS_ApplyChanges($this->Panel);
    }

    private function Receive(string $Raw): void
    {
        IPS\InstanceManager::getInstanceInterface($this->Receiver)->ReceiveData(json_encode([
            'DataID' => GUID::SocketReceive, 'Type' => 0, 'Buffer' => bin2hex($Raw), 'ClientIP' => self::Host, 'ClientPort' => 52000
        ]));
    }

    private function Sia(string $Data, ?int $Time = null, string $Account = '1111'): void
    {
        $this->Receive(FrameBuilder::event(MessageType::SiaDcs, ++$this->Sequence, $Account, $Data, '', '', '0', $Time));
    }

    private function Cid(string $Data): void
    {
        $this->Receive(FrameBuilder::event(MessageType::AdmCid, ++$this->Sequence, '1111', $Data));
    }

    private function Has(string $Ident): bool
    {
        return @IPS_GetObjectIDByIdent($Ident, $this->Panel) !== false;
    }

    private function Id(string $Ident): int
    {
        return IPS_GetObjectIDByIdent($Ident, $this->Panel);
    }

    private function Value(string $Ident): mixed
    {
        return GetValue($this->Id($Ident));
    }

    private function Translate(string $Text): string
    {
        return IPS\InstanceManager::getInstanceInterface($this->Panel)->Translate($Text);
    }

    private function TimerInterval(): int
    {
        // Die Stubs kennen IPS_GetTimerList nicht, daher über die geschützte Methode des Moduls.
        $Method = new ReflectionMethod(IPS\InstanceManager::getInstanceInterface($this->Panel), 'GetTimerInterval');
        return $Method->invoke(IPS\InstanceManager::getInstanceInterface($this->Panel), 'Supervision');
    }
}
