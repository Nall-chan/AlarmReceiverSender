<?php

declare(strict_types=1);

include_once __DIR__ . '/stubs/autoload.php';
require_once __DIR__ . '/../libs/DC09Protocol.php';
require_once __DIR__ . '/PresentationAssertions.php';

use PHPUnit\Framework\TestCase;
use SIADC09\Frame;
use SIADC09\FrameBuilder;
use SIADC09\GUID;
use SIADC09\MessageType;

/**
 * Tests des Senders. Die Netzwerkverbindung ist durch DC09Sender::$Transport ersetzt: Jeder gesendete Rahmen
 * landet in $Wire, die Antwort liefert $Responder. Drei Tests nutzen echte Verbindungen (Kindprozess als Empfänger).
 */
class SenderTest extends TestCase
{
    use PresentationAssertions;

    private const KeyHex = '41414141414141414141414141414141';

    private int $Sender;

    /** @var string[] gesendete Rahmen als Bytes */
    private array $Wire = [];

    /** @var array[] Ziel je gesendetem Rahmen (Adresse, Port, Protokoll) */
    private array $Targets = [];

    /** @var Closure Antwort des Empfängers auf einen Rahmen */
    private Closure $Responder;

    public function setUp(): void
    {
        IPS\Kernel::reset();
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/../library.json');
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/stubs/IOStubs/library.json');
        parent::setUp();
        $this->Wire = [];
        $this->Targets = [];
        $this->Responder = fn (Frame $Frame): string => FrameBuilder::ack($Frame, '', time());
        DC09Sender::$Transport = function (string $Raw, string $Host, int $Port, int $Protocol): string
        {
            $this->Wire[] = $Raw;
            $this->Targets[] = [$Host, $Port, $Protocol];
            return ($this->Responder)(Frame::parse(trim($Raw)));
        };
        $this->Sender = IPS_CreateInstance(GUID::Sender);
        $this->Configure(['Host' => '192.0.2.20', 'Port' => 12300, 'Account' => '1111']);
    }

    public function tearDown(): void
    {
        DC09Sender::$Transport = null;
        parent::tearDown();
    }

    public function testModule(): void
    {
        $Module = json_decode(file_get_contents(__DIR__ . '/../DC09Sender/module.json'), true);
        $this->assertSame(GUID::Sender, $Module['id']);
        $this->assertSame(3, $Module['type']);
        // Der Sender verbindet sich selbst und braucht keine übergeordnete Instanz.
        $this->assertSame([], $Module['parentRequirements']);
        $this->assertSame([], $Module['implemented']);
    }

    public function testStatusAndSummary(): void
    {
        $this->assertSame(IS_ACTIVE, $this->InstanceStatus());
        $this->assertSame('TCP 192.0.2.20:12300', IPS_GetObject($this->Sender)['ObjectSummary']);
        $this->Configure(['Protocol' => 1]);
        $this->assertSame('UDP 192.0.2.20:12300', IPS_GetObject($this->Sender)['ObjectSummary']);
        $this->Configure(['Account' => '']);
        $this->assertSame(IS_INACTIVE, $this->InstanceStatus());
        $this->Configure(['Account' => '1111', 'Host' => '']);
        $this->assertSame(IS_INACTIVE, $this->InstanceStatus());
        foreach ([['Host' => '192.0.2.20', 'Account' => 'xy'], ['Account' => '1111', 'Key' => 'abc'], ['Key' => self::KeyHex, 'LinePrefix' => ''], ['LinePrefix' => '0', 'ReceiverNumber' => 'XYZ'], ['ReceiverNumber' => '1', 'Port' => 0], ['Port' => 70000], ['Port' => 12300, 'Host' => 'a b']] as $Config) {
            $this->Configure($Config);
            $this->assertSame(201, $this->InstanceStatus(), json_encode($Config));
        }
        $this->Configure(['Host' => 'receiver.example.org']);
        $this->assertSame(IS_ACTIVE, $this->InstanceStatus());
    }

    public function testVariables(): void
    {
        $Checked = $this->assertPresentationParameters($this->Sender);
        sort($Checked);
        $this->assertSame(['LAST_ACK', 'QUEUE', 'TRANSMISSION'], $Checked);
    }

    public function testSiaEvent(): void
    {
        $this->assertFalse($this->Value('TRANSMISSION'));
        $this->assertTrue(DC09_SendEvent($this->Sender, 'ba', 1, 7, ''));
        $this->assertSame([['192.0.2.20', 12300, DC09Sender::ProtocolTcp]], $this->Targets);
        $Frames = $this->Sent();
        $this->assertCount(1, $Frames);
        $Frame = $Frames[0];
        $this->assertTrue($Frame->isCrcValid());
        $this->assertTrue($Frame->isLengthValid());
        $this->assertSame(MessageType::SiaDcs, $Frame->Type);
        $this->assertFalse($Frame->Encrypted);
        $this->assertSame('0001', $Frame->Sequence);
        $this->assertSame('1111', $Frame->Account);
        $this->assertSame('', $Frame->Receiver);
        $this->assertSame('0', $Frame->Line);
        $Frame->decode();
        $this->assertSame('Nri1/BA7', $Frame->Data);
        $this->assertEqualsWithDelta(time(), $Frame->Timestamp, 5);
        $this->assertSame('BA', $Frame->Events[0]->Code);
        $this->assertSame('1', $Frame->Events[0]->Area);
        $this->assertSame('7', $Frame->Events[0]->Zone);
        $this->assertSame(0, $this->Value('QUEUE'));
        $this->assertTrue($this->Value('TRANSMISSION'));
        $this->assertEqualsWithDelta(time(), $this->Value('LAST_ACK'), 5);

        // Ohne Bereich und Zone, mit Text
        $this->assertTrue(DC09_SendEvent($this->Sender, 'RX', 0, 0, 'Test'));
        $Frame = $this->Sent()[0];
        $this->assertSame('0002', $Frame->Sequence);
        $Frame->decode();
        $this->assertSame('N/RX^Test^', $Frame->Data);
        $this->assertSame('Test', $Frame->Events[0]->Text);
    }

    public function testCidEvent(): void
    {
        $this->Configure(['Format' => 1, 'ReceiverNumber' => '12', 'LinePrefix' => '3', 'Protocol' => 1]);
        $this->assertTrue(DC09_SendEvent($this->Sender, '130', 1, 7, 'Fenster'));
        $this->assertSame([['192.0.2.20', 12300, DC09Sender::ProtocolUdp]], $this->Targets);
        $Frame = $this->Sent()[0];
        $this->assertSame(MessageType::AdmCid, $Frame->Type);
        $this->assertSame('12', $Frame->Receiver);
        $this->assertSame('3', $Frame->Line);
        $Frame->decode();
        $this->assertSame('1130 01 007', $Frame->Data);
        $this->assertSame('Fenster', $Frame->getExtendedData('I'));

        $this->assertTrue(DC09_SendEvent($this->Sender, '3130', 0, 0, ''));
        $Frame = $this->Sent()[0];
        $Frame->decode();
        $this->assertSame('3130 00 000', $Frame->Data);
        $this->assertSame([], $Frame->ExtendedData);

        $this->assertTrue(DC09_SendTestMessage($this->Sender));
        $Frame = $this->Sent()[0];
        $Frame->decode();
        $this->assertSame('1601 00 000', $Frame->Data);
    }

    public function testInvalidParameters(): void
    {
        foreach ([['B', 0, 0, ''], ['130', 0, 0, ''], ['BA', -1, 0, ''], ['BA', 0, 10000, ''], ['BA', 0, 0, 'a[b'], ['BA', 0, 0, 'a^b']] as $Arguments) {
            ob_start();
            $Result = DC09_SendEvent($this->Sender, ...$Arguments);
            $this->assertNotSame('', ob_get_clean(), json_encode($Arguments));
            $this->assertFalse($Result, json_encode($Arguments));
        }
        $this->Configure(['Format' => 1]);
        foreach ([['BA', 0, 0, ''], ['2130', 0, 0, ''], ['130', 100, 0, ''], ['130', 0, 1000, '']] as $Arguments) {
            ob_start();
            $Result = DC09_SendEvent($this->Sender, ...$Arguments);
            $this->assertNotSame('', ob_get_clean(), json_encode($Arguments));
            $this->assertFalse($Result, json_encode($Arguments));
        }
        $this->Configure(['Account' => '']);
        ob_start();
        $Result = DC09_SendEvent($this->Sender, '130', 0, 0, '');
        $this->assertNotSame('', ob_get_clean());
        $this->assertFalse($Result);
        $this->assertCount(0, $this->Sent());
    }

    public function testEncrypted(): void
    {
        $this->Configure(['Key' => self::KeyHex, 'Retries' => 2]);
        $Key = hex2bin(self::KeyHex);
        // Erst eine unverschlüsselte, dann eine falsch verschlüsselte Quittung: beide zählen nicht.
        $Answers = [
            function (Frame $Frame): string
            {
                $Plain = clone $Frame;
                $Plain->Encrypted = false;
                return FrameBuilder::ack($Plain, '', time());
            },
            fn (Frame $Frame): string => FrameBuilder::ack($Frame, hex2bin('FF0102030405060708090A0B0C0D0E0F'), time()),
            fn (Frame $Frame): string => FrameBuilder::ack($Frame, $Key, time())
        ];
        $this->Responder = function (Frame $Frame) use (&$Answers): string
        {
            return array_shift($Answers)($Frame);
        };
        $this->assertTrue(DC09_SendEvent($this->Sender, 'BA', 1, 7, ''));
        $Raw = $this->Wire;
        $Frames = $this->Sent();
        $this->assertCount(3, $Frames);
        // Die Wiederholungen senden den unveränderten Rahmen.
        $this->assertSame($Raw[0], $Raw[1]);
        $this->assertSame($Raw[0], $Raw[2]);
        $this->assertTrue($Frames[0]->Encrypted);
        $this->assertStringNotContainsString('Nri1', $Frames[0]->Content);
        $Frames[0]->decode($Key);
        $this->assertSame('Nri1/BA7', $Frames[0]->Data);
        $this->assertSame(0, $this->Value('QUEUE'));
        $this->assertTrue($this->Value('TRANSMISSION'));
    }

    public function testRetriesAndFailure(): void
    {
        $this->Configure(['Retries' => 2]);
        $this->assertTrue(DC09_SendTestMessage($this->Sender));
        $this->assertTrue($this->Value('TRANSMISSION'));
        $this->Sent();

        // Der Empfänger antwortet nicht: ein Versuch und zwei Wiederholungen, danach gilt die Übertragung als gestört.
        $this->Responder = fn (Frame $Frame): string => '';
        $this->assertTrue(DC09_SendEvent($this->Sender, 'BA', 1, 1, ''));
        $Raw = $this->Wire;
        $this->assertCount(3, $this->Sent());
        $this->assertSame([$Raw[0], $Raw[0], $Raw[0]], $Raw);
        $this->assertFalse($this->Value('TRANSMISSION'));
        $this->assertSame(1, $this->Value('QUEUE'));

        // Nach der Pause geht sie zusammen mit einer inzwischen eingereihten Meldung in der richtigen Reihenfolge raus.
        $Fail = true;
        $this->Responder = function (Frame $Frame) use (&$Fail): string
        {
            return $Fail ? '' : FrameBuilder::ack($Frame, '', time());
        };
        $this->assertTrue(DC09_SendEvent($this->Sender, 'BR', 1, 1, ''));
        $this->assertSame(2, $this->Value('QUEUE'));
        $this->Sent();
        $Fail = false;
        $this->Timer('Transmit');
        $Frames = $this->Sent();
        $this->assertCount(2, $Frames);
        $Frames[0]->decode();
        $Frames[1]->decode();
        $this->assertSame('Nri1/BA1', $Frames[0]->Data);
        $this->assertSame('Nri1/BR1', $Frames[1]->Data);
        $this->assertTrue($this->Value('TRANSMISSION'));
        $this->assertSame(0, $this->Value('QUEUE'));
        // Ohne wartende Meldung sendet der Timer nichts.
        $this->Timer('Transmit');
        $this->assertCount(0, $this->Sent());
    }

    public function testQueueLimit(): void
    {
        $this->Configure(['Retries' => 0]);
        $this->Responder = fn (Frame $Frame): string => '';
        for ($i = 0; $i < DC09Sender::MaxQueue + 5; $i++) {
            $this->assertTrue(DC09_SendEvent($this->Sender, 'BA', 0, $i + 1, ''));
        }
        $this->assertSame(DC09Sender::MaxQueue, $this->Value('QUEUE'));
    }

    public function testNakAdjustsTime(): void
    {
        $Count = 0;
        $this->Responder = function (Frame $Frame) use (&$Count): string
        {
            return (++$Count === 1) ? FrameBuilder::nak(time() + 3600) : FrameBuilder::ack($Frame, '', time());
        };
        $this->assertTrue(DC09_SendEvent($this->Sender, 'BA', 1, 1, ''));
        $Frames = $this->Sent();
        $this->assertCount(2, $Frames);
        $this->assertSame('0002', $Frames[1]->Sequence);
        $Frames[1]->decode();
        $this->assertEqualsWithDelta(time() + 3600, $Frames[1]->Timestamp, 5);
        $this->assertSame(0, $this->Value('QUEUE'));
        // Der Zeitversatz gilt auch für die folgenden Meldungen.
        $this->assertTrue(DC09_SendEvent($this->Sender, 'BR', 1, 1, ''));
        $Frame = $this->Sent()[0];
        $Frame->decode();
        $this->assertEqualsWithDelta(time() + 3600, $Frame->Timestamp, 5);
    }

    public function testDuhDropsMessage(): void
    {
        $this->Responder = fn (Frame $Frame): string => FrameBuilder::duh($Frame, '', time());
        $this->assertTrue(DC09_SendEvent($this->Sender, 'BA', 1, 1, ''));
        // Die abgewiesene Meldung ist weg, gilt aber nicht als quittiert.
        $this->assertCount(1, $this->Sent());
        $this->assertSame(0, $this->Value('QUEUE'));
        $this->assertSame(0, $this->Value('LAST_ACK'));
        $this->assertFalse($this->Value('TRANSMISSION'));
    }

    public function testInvalidResponsesAreIgnored(): void
    {
        $this->Configure(['Retries' => 0]);
        $Responses = [
            fn (Frame $Frame): string => "\nABCD0000garbage\r",
            // Falsche Prüfsumme
            fn (Frame $Frame): string => "\n0000" . substr(FrameBuilder::ack($Frame, '', time()), 5),
            // Eine Meldung statt einer Antwort
            fn (Frame $Frame): string => FrameBuilder::event(MessageType::SiaDcs, 1, '1111', 'Nri1/BA1'),
            // Quittung mit anderer Sequenz
            function (Frame $Frame): string
            {
                $Other = clone $Frame;
                $Other->Sequence = '0999';
                return FrameBuilder::ack($Other, '', time());
            },
            // Quittung für ein anderes Konto
            function (Frame $Frame): string
            {
                $Other = clone $Frame;
                $Other->Account = '2222';
                return FrameBuilder::ack($Other, '', time());
            }
        ];
        foreach ($Responses as $Index => $Response) {
            $this->Responder = $Response;
            if ($Index === 0) {
                $this->assertTrue(DC09_SendEvent($this->Sender, 'BA', 1, 1, ''));
            } else {
                $this->Timer('Transmit');
            }
            $this->assertCount(1, $this->Sent(), (string) $Index);
            $this->assertSame(1, $this->Value('QUEUE'), (string) $Index);
            $this->assertFalse($this->Value('TRANSMISSION'), (string) $Index);
        }
        // Müll vor der richtigen Quittung stört nicht, auch nicht ohne abschließendes CR (UDP-Paket).
        $this->Responder = fn (Frame $Frame): string => "\nABCD0000garbage\r" . rtrim(FrameBuilder::ack($Frame, '', time()), "\r");
        $this->Timer('Transmit');
        $this->assertSame(0, $this->Value('QUEUE'));
        $this->assertTrue($this->Value('TRANSMISSION'));
    }

    public function testSupervision(): void
    {
        $this->Timer('Supervision');
        $Frames = $this->Sent();
        $this->assertCount(1, $Frames);
        $this->assertSame(MessageType::Supervision, $Frames[0]->Type);
        $this->assertSame('1111', $Frames[0]->Account);
        $this->assertSame(0, $this->Value('QUEUE'));
        // Solange eine Meldung wartet, kommt kein weiteres Lebenszeichen dazu.
        $this->Configure(['Retries' => 0]);
        $this->Responder = fn (Frame $Frame): string => '';
        $this->assertTrue(DC09_SendEvent($this->Sender, 'BA', 1, 1, ''));
        $this->Timer('Supervision');
        $this->assertSame(1, $this->Value('QUEUE'));
    }

    public function testCyclicTestMessage(): void
    {
        // Abgeschaltet (Standard): weder Timer noch Testmeldung nach dem Ändern der Einstellungen.
        $this->Configure(['Retries' => 2]);
        $this->assertCount(0, $this->Sent());
        $this->assertSame(0, $this->TimerInterval('Test'));

        // Eingeschaltet: Nach dem Ändern der Einstellungen geht eine Testmeldung raus, der Timer läuft zum nächsten Zeitpunkt.
        $this->Configure(['TestInterval' => 60, 'TestStart' => '{"hour":3,"minute":0,"second":0}']);
        $Frames = $this->Sent();
        $this->assertCount(1, $Frames);
        $Frames[0]->decode();
        $this->assertSame('N/RP', $Frames[0]->Data);
        $Interval = $this->TimerInterval('Test');
        $this->assertGreaterThan(0, $Interval);
        $this->assertLessThanOrEqual(3600 * 1000, $Interval);
        // Der Timer sendet die nächste Testmeldung und stellt sich neu.
        $this->Timer('Test');
        $Frames = $this->Sent();
        $this->assertCount(1, $Frames);
        $Frames[0]->decode();
        $this->assertSame('N/RP', $Frames[0]->Data);
        $this->assertGreaterThan(0, $this->TimerInterval('Test'));

        // Nach dem Start von Symcon meldet sich der Sender ebenfalls mit einer Testmeldung.
        $this->Intf()->MessageSink(time(), 0, IPS_KERNELSTARTED, []);
        $Frames = $this->Sent();
        $this->assertCount(1, $Frames);
        $Frames[0]->decode();
        $this->assertSame('N/RP', $Frames[0]->Data);

        // Contact ID sendet 602, mehr als 24 Stunden gibt es nicht.
        $this->Configure(['Format' => 1, 'TestInterval' => 5000]);
        $Frames = $this->Sent();
        $this->assertCount(1, $Frames);
        $Frames[0]->decode();
        $this->assertSame('1602 00 000', $Frames[0]->Data);
        $this->assertLessThanOrEqual(86400 * 1000 + 3600 * 1000, $this->TimerInterval('Test'));

        // Wieder abgeschaltet
        $this->Configure(['TestInterval' => 0]);
        $this->assertCount(0, $this->Sent());
        $this->Intf()->MessageSink(time(), 0, IPS_KERNELSTARTED, []);
        $this->assertCount(0, $this->Sent());
        $this->assertSame(0, $this->TimerInterval('Test'));
    }

    public function testNextTestDelay(): void
    {
        $Method = new ReflectionMethod(DC09Sender::class, 'NextTestDelay');
        $At = fn (int $Hour, int $Minute, int $Second = 0): int => mktime($Hour, $Minute, $Second, 1, 15, 2026);
        $Start = 3 * 3600; // 03:00 Uhr
        // Alle 24 Stunden: täglich zur Startzeit
        $this->assertSame(3600, $Method->invoke(null, 86400, $Start, $At(2, 0)));
        $this->assertSame(86400, $Method->invoke(null, 86400, $Start, $At(3, 0)));
        $this->assertSame(86400 - 3600, $Method->invoke(null, 86400, $Start, $At(4, 0)));
        // Alle 6 Stunden ab 03:00 Uhr: 03, 09, 15, 21 Uhr
        $this->assertSame(3600, $Method->invoke(null, 21600, $Start, $At(8, 0)));
        $this->assertSame(21600, $Method->invoke(null, 21600, $Start, $At(9, 0)));
        $this->assertSame(1, $Method->invoke(null, 21600, $Start, $At(20, 59, 59)));
        // Vor der Startzeit zählt das Raster vom Vortag: 21 Uhr + 6 Stunden = 03 Uhr
        $this->assertSame(7200, $Method->invoke(null, 21600, $Start, $At(1, 0)));
        // Ein Abstand, der nicht in 24 Stunden aufgeht (7 Stunden): 03, 10, 17, 24 Uhr, dann wieder 03 Uhr
        $this->assertSame(3600, $Method->invoke(null, 25200, $Start, $At(23, 0)));
        $this->assertSame(3 * 3600 - 1800, $Method->invoke(null, 25200, $Start, $At(0, 30)));
        // Kurzer Abstand in Minuten
        $this->assertSame(300, $Method->invoke(null, 600, 0, $At(12, 5)));
    }

    public function testTriggers(): void
    {
        $Variable = IPS_CreateVariable(VARIABLETYPE_BOOLEAN);
        $Number = IPS_CreateVariable(VARIABLETYPE_INTEGER);
        $this->Configure(['Triggers' => json_encode([
            ['VariableID' => $Variable, 'Value' => 'true', 'Code' => 'ba', 'RestoreCode' => 'BR', 'Area' => 1, 'Zone' => 4, 'Text' => 'Tür', 'Condition' => '[]'],
            // Zustandsvariable mit mehreren Werten: 2 = scharf, 1 = unscharf
            ['VariableID' => $Number, 'Value' => '2', 'Code' => 'CL', 'RestoreCode' => '', 'Area' => 0, 'Zone' => 0, 'Text' => '', 'Condition' => '[]'],
            ['VariableID' => $Number, 'Value' => '1', 'Code' => 'OP', 'RestoreCode' => '', 'Area' => 0, 'Zone' => 0, 'Text' => '', 'Condition' => '[]'],
            ['VariableID' => 1, 'Value' => 'true', 'Code' => 'BA', 'RestoreCode' => '', 'Area' => 0, 'Zone' => 0, 'Text' => '', 'Condition' => '[]']
        ])]);
        $this->assertSame(IS_ACTIVE, $this->InstanceStatus());
        $References = IPS_GetReferenceList($this->Sender);
        sort($References);
        $Expected = [$Variable, $Number];
        sort($Expected);
        $this->assertSame($Expected, $References);

        $this->assertSame('Nri1/BA4^T' . "\xFC" . 'r^', $this->Trigger($Variable, true, false));
        $this->assertSame('Nri1/BR4^T' . "\xFC" . 'r^', $this->Trigger($Variable, false, true));
        // Ohne Änderung des Werts wird nichts gesendet.
        $this->Intf()->MessageSink(time(), $Variable, VM_UPDATE, [false, false, false]);
        $this->assertCount(0, $this->Sent());
        // Jeder Wert hat seinen eigenen Code; ohne Code der Rückstellung kommt beim Verlassen nichts.
        $this->assertSame('N/CL', $this->Trigger($Number, 2, 0));
        $this->assertSame('N/OP', $this->Trigger($Number, 1, 2));
        $this->Intf()->MessageSink(time(), $Number, VM_UPDATE, [5, true, 1]);
        $this->assertCount(0, $this->Sent());
        // Ein Wechsel zwischen zwei anderen Werten löst nichts aus.
        $this->Intf()->MessageSink(time(), $Number, VM_UPDATE, [7, true, 5]);
        $this->assertCount(0, $this->Sent());

        // Contact ID: die Rückstellung trägt das Kennzeichen 3.
        $this->Configure(['Format' => 1, 'Triggers' => json_encode([
            ['VariableID' => $Variable, 'Value' => 'true', 'Code' => '130', 'RestoreCode' => '130', 'Area' => 1, 'Zone' => 4, 'Text' => '', 'Condition' => '[]']
        ])]);
        $this->assertSame(IS_ACTIVE, $this->InstanceStatus());
        $this->assertSame([$Variable], IPS_GetReferenceList($this->Sender));
        $this->assertSame('1130 01 004', $this->Trigger($Variable, true, false));
        $this->assertSame('3130 01 004', $this->Trigger($Variable, false, true));

        // Contact ID mit eigenem Kennzeichen (scharf/unscharf): Code und Rückstellung gehen unverändert raus.
        $this->Configure(['Triggers' => json_encode([
            ['VariableID' => $Number, 'Value' => '2', 'Code' => '3400', 'RestoreCode' => '1400', 'Area' => 1, 'Zone' => 0, 'Text' => '', 'Condition' => '[]']
        ])]);
        $this->assertSame(IS_ACTIVE, $this->InstanceStatus());
        $this->assertSame('3400 01 000', $this->Trigger($Number, 2, 1));
        $this->assertSame('1400 01 000', $this->Trigger($Number, 1, 2));
        $this->Configure(['Triggers' => json_encode([
            ['VariableID' => $Variable, 'Value' => 'true', 'Code' => '130', 'RestoreCode' => '130', 'Area' => 1, 'Zone' => 4, 'Text' => '', 'Condition' => '[]']
        ])]);

        // Ein Code, der nicht zum Format passt, macht die Zeile ungültig.
        $this->Configure(['Format' => 0]);
        $this->assertSame(202, $this->InstanceStatus());
        $this->Intf()->MessageSink(time(), $Variable, VM_UPDATE, [true, true, false]);
        $this->assertCount(0, $this->Sent());

        // Eine Zeile ohne Vergleichswert ist ungültig.
        $this->Configure(['Triggers' => json_encode([
            ['VariableID' => $Variable, 'Value' => 'null', 'Code' => 'BA', 'RestoreCode' => '', 'Area' => 0, 'Zone' => 0, 'Text' => '', 'Condition' => '[]']
        ])]);
        $this->assertSame(202, $this->InstanceStatus());
    }

    public function testTriggerValueTypes(): void
    {
        $Float = IPS_CreateVariable(VARIABLETYPE_FLOAT);
        $Text = IPS_CreateVariable(VARIABLETYPE_STRING);
        $this->Configure(['Triggers' => json_encode([
            ['VariableID' => $Float, 'Value' => '1.5', 'Code' => 'KA', 'RestoreCode' => 'KR', 'Area' => 0, 'Zone' => 0, 'Text' => '', 'Condition' => '[]'],
            ['VariableID' => $Text, 'Value' => '"Alarm"', 'Code' => 'FA', 'RestoreCode' => 'FR', 'Area' => 0, 'Zone' => 0, 'Text' => '', 'Condition' => '[]']
        ])]);
        $this->assertSame(IS_ACTIVE, $this->InstanceStatus());
        $this->assertSame('N/KA', $this->Trigger($Float, 1.5, 0.0));
        $this->assertSame('N/KR', $this->Trigger($Float, 1.6, 1.5));
        $this->assertSame('N/FA', $this->Trigger($Text, 'Alarm', ''));
        $this->assertSame('N/FR', $this->Trigger($Text, 'Ruhe', 'Alarm'));
        // Groß- und Kleinschreibung zählt bei Texten.
        $this->Intf()->MessageSink(time(), $Text, VM_UPDATE, ['alarm', true, 'Ruhe']);
        $this->assertCount(0, $this->Sent());
    }

    public function testTriggerCondition(): void
    {
        $Door = IPS_CreateVariable(VARIABLETYPE_BOOLEAN);
        $Armed = IPS_CreateVariable(VARIABLETYPE_BOOLEAN);
        $Condition = json_encode([[
            'id'        => 0,
            'parentID'  => 0,
            'operation' => 0,
            'rules'     => ['variable' => [['id' => 0, 'variableID' => $Armed, 'comparison' => 0, 'value' => true, 'type' => 0]]]
        ]]);
        $this->Configure(['Triggers' => json_encode([
            ['VariableID' => $Door, 'Value' => 'true', 'Code' => 'BA', 'RestoreCode' => 'BR', 'Area' => 0, 'Zone' => 2, 'Text' => '', 'Condition' => $Condition]
        ])]);
        $this->assertSame(IS_ACTIVE, $this->InstanceStatus());
        // Die Variable der Bedingung ist nur Referenz, beobachtet wird allein der Auslöser.
        $References = IPS_GetReferenceList($this->Sender);
        sort($References);
        $Expected = [$Door, $Armed];
        sort($Expected);
        $this->assertSame($Expected, $References);
        $this->Intf()->MessageSink(time(), $Armed, VM_UPDATE, [true, true, false]);
        $this->assertCount(0, $this->Sent());

        // Bedingung nicht erfüllt: Der Code wird nicht gesendet, die Rückstellung schon.
        SetValue($Armed, false);
        $this->Intf()->MessageSink(time(), $Door, VM_UPDATE, [true, true, false]);
        $this->assertCount(0, $this->Sent());
        $this->assertSame('N/BR2', $this->Trigger($Door, false, true));
        // Bedingung erfüllt
        SetValue($Armed, true);
        $this->assertSame('N/BA2', $this->Trigger($Door, true, false));
    }

    public function testEventCodes(): void
    {
        $Locale = json_decode(file_get_contents(__DIR__ . '/../DC09Sender/locale.json'), true)['translations']['de'];
        // Die Funktion liefert eine Liste (Code, Text), damit die Reihenfolge beim Aufruf über Symcon erhalten bleibt.
        $SiaList = DC09_GetEventCodes($this->Sender, 0);
        $CidList = DC09_GetEventCodes($this->Sender, 1);
        $this->assertTrue(array_is_list($SiaList));
        $this->assertSame(['Code', 'Text'], array_keys($SiaList[0]));
        $this->assertIsString($CidList[0]['Code']);
        $Sia = array_column($SiaList, 'Text', 'Code');
        $Cid = array_column($CidList, 'Text', 'Code');
        $this->assertCount(count($SiaList), $Sia);
        $this->assertCount(count($CidList), $Cid);
        $this->assertGreaterThan(150, count($Sia));
        $this->assertGreaterThan(150, count($Cid));
        // Alphabetisch nach der Bedeutung sortiert, Umlaute wie ihre Grundbuchstaben.
        foreach ([$Sia, $Cid] as $List) {
            $Keys = array_map(fn (string $Text): string => mb_strtolower(strtr($Text, ['Ä' => 'A', 'Ö' => 'O', 'Ü' => 'U', 'ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'ß' => 'ss'])), array_values($List));
            $Sorted = $Keys;
            sort($Sorted, SORT_STRING);
            $this->assertSame($Sorted, $Keys);
        }
        $this->assertArrayHasKey('BA', $Sia);
        $this->assertArrayHasKey('RX', $Sia);
        $this->assertArrayHasKey(130, $Cid);
        $this->assertArrayHasKey(601, $Cid);
        // Contact ID: Scharf und Unscharf sind einzeln wählbar, der Code ohne Kennzeichen entfällt dafür.
        $this->assertSame('Armed', $Cid['3400'] ?? '');
        $this->assertArrayHasKey('1400', $Cid);
        $this->assertArrayNotHasKey(400, $Cid);
        $this->assertSame('Partially armed', $Cid['3441'] ?? '');
        // Das Unscharf nach „intern scharf“ ist vom normalen Unscharf zu unterscheiden.
        $this->assertSame('Disarmed', $Cid['1400'] ?? '');
        $this->assertSame('Disarmed (after partially armed)', $Cid['1441'] ?? '');
        $this->assertSame('Disarmed by key switch (after partially armed)', $Cid['1442'] ?? '');
        $this->assertArrayHasKey('%s (after partially armed)', $Locale);
        $this->assertArrayHasKey(406, $Cid);
        $this->assertSame('CL', array_search($Cid['3400'], $Sia));
        foreach (array_keys($Sia) as $Code) {
            $this->assertMatchesRegularExpression('/^[A-Z]{2}$/', (string) $Code);
        }
        foreach (array_keys($Cid) as $Code) {
            $this->assertMatchesRegularExpression('/^[13]?[0-9A-F]{3}$/', (string) $Code);
        }
        // Jede Bedeutung ist übersetzt und nicht leer.
        foreach ([[\SIADC09\EventClassifier::SiaCodes, \SIADC09\EventCodes::Sia, $Sia], [\SIADC09\EventClassifier::CidCodes, \SIADC09\EventCodes::Cid, $Cid]] as [$Classified, $Others, $Result]) {
            foreach ($Result as $Code => $Text) {
                $Code = (string) $Code;
                if (strlen($Code) === 4) {
                    // Scharf (Kennzeichen 3) und Unscharf (Kennzeichen 1) stehen einzeln in der Liste.
                    $English = $Classified[substr($Code, 1)][($Code[0] === '3') ? 2 : 1];
                    $Text = str_replace(' (after partially armed)', '', $Text);
                } else {
                    $English = (($Classified[$Code][1] ?? '') !== '') ? $Classified[$Code][1] : $Others[$Code];
                }
                $this->assertArrayHasKey($English, $Locale, 'Code ' . $Code);
                $this->assertNotSame('', $Text);
            }
        }
    }

    public function testTriggerDialog(): void
    {
        $Form = json_decode(IPS_GetConfigurationForm($this->Sender), true);
        $List = array_values(array_filter($Form['elements'], fn ($Element) => ($Element['name'] ?? '') === 'Triggers'))[0];
        $this->assertIsString($List['form']);
        $this->assertStringContainsString('DC09_GetEventCodes($id, $Format)', $List['form']);

        // Der Code des Dialogs läuft als eigenes Skript mit $id, $Format und der Zeile.
        $Variable = IPS_CreateVariable(VARIABLETYPE_INTEGER);
        $Build = function (int $id, int $Format, array $Triggers) use ($List): array
        {
            return eval($List['form']);
        };
        $Dialog = $Build($this->Sender, 1, ['VariableID' => $Variable]);
        $Names = [];
        $Fields = [];
        $Collect = function (array $Elements) use (&$Collect, &$Names, &$Fields): void
        {
            foreach ($Elements as $Element) {
                if (isset($Element['name'])) {
                    $Names[] = $Element['name'];
                    $Fields[$Element['name']] = $Element;
                }
                $Collect($Element['items'] ?? []);
            }
        };
        $Collect($Dialog);
        // Jedes Feld des Dialogs gehört zu einer Spalte, damit neue Zeilen ihre Standardwerte bekommen.
        $Columns = array_column($List['columns'], 'name');
        sort($Columns);
        sort($Names);
        $this->assertSame($Columns, $Names);
        $this->assertSame('SelectValue', $Fields['Value']['type']);
        $this->assertSame($Variable, $Fields['Value']['variableID']);
        $this->assertSame('SelectCondition', $Fields['Condition']['type']);
        $this->assertTrue($Fields['Condition']['multi']);
        // Die Codes passen zum gewählten Format, die Rückstellung ist abwählbar.
        $this->assertSame('', $Fields['Code']['options'][0]['value']);
        $this->assertSame('', $Fields['RestoreCode']['options'][0]['value']);
        $this->assertContains('130', array_column($Fields['Code']['options'], 'value'));
        // Die Auswahl ist nach dem Klartext sortiert, der Code steht vorn.
        $Texts = array_map(fn (string $Caption): string => mb_strtolower(strtr(explode(' - ', $Caption, 2)[1], ['Ä' => 'A', 'Ö' => 'O', 'Ü' => 'U', 'ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'ß' => 'ss'])), array_slice(array_column($Fields['Code']['options'], 'caption'), 1));
        $SortedTexts = $Texts;
        sort($SortedTexts, SORT_STRING);
        $this->assertSame($SortedTexts, $Texts);
        $this->assertNotContains('BA', array_column($Fields['Code']['options'], 'value'));
        $Dialog = $Build($this->Sender, 0, []);
        $this->assertSame(1, $Dialog[1]['variableID']);
        $this->assertContains('BA', array_column($Dialog[3]['items'][1]['options'], 'value'));
        // Wechselt im Dialog die Variable, folgt die Wertauswahl.
        $this->assertStringContainsString('IPS_RequestAction($id, "TriggerVariable", $VariableID);', $Fields['VariableID']['onChange']);
        $this->Intf()->RequestAction('TriggerVariable', $Variable);
        // Wechselt im Dialog der Code, wird die passende Rückstellung vorgewählt.
        $this->assertStringContainsString('IPS_RequestAction($id, "TriggerCode", $Code);', $Fields['Code']['onChange']);
        $this->Intf()->RequestAction('TriggerCode', 'BA');
    }

    public function testDefaultRestoreCode(): void
    {
        $Method = new ReflectionMethod(DC09Sender::class, 'DefaultRestoreCode');
        $Expected = [
            // SIA-DCS
            'BA' => 'BR', 'BV' => 'BR', 'FA' => 'FR', 'PA' => 'PR', 'TA' => 'TR', 'BT' => 'BJ', 'AT' => 'AR', 'YT' => 'YR', 'YM' => 'YR',
            'XT' => 'XR', 'YC' => 'YK', 'SM' => 'XC', 'ES' => 'EJ', 'ba' => 'BR',
            // ohne Rückstellung
            // Scharf und Unscharf: das Gegenstück der gleichen Art
            'CL' => 'OP', 'CP' => 'OA', 'CA' => 'OA', 'CG' => 'OG', 'CQ' => 'OQ', 'CS' => 'OS', 'CF' => 'OP', 'NL' => 'OP',
            'OP' => 'CL', 'OA' => 'CA', 'OG' => 'CG', 'OQ' => 'CQ', 'OS' => 'CS',
            // ohne Rückstellung
            'OR' => '', 'BM' => '', 'EA' => '', 'FM' => '', 'YS' => '', 'RX' => '', 'BR' => '', 'BC' => '', 'ZZ' => '', '' => '',
            // Contact ID: derselbe Code
            '130' => '130', '120' => '120', '1a2' => '1A2',
            // Contact ID mit Kennzeichen: scharf <=> unscharf
            '3400' => '1400', '1400' => '3400', '3441' => '1441', '6130' => ''
        ];
        foreach ($Expected as $Code => $Restore) {
            $this->assertSame($Restore, $Method->invoke(null, (string) $Code), 'Code ' . $Code);
        }
        // Jede vorgeschlagene Rückstellung ist in der Tabelle als Rückstellung derselben Wirkung eingetragen.
        foreach (\SIADC09\EventClassifier::SiaCodes as $Code => $Entry) {
            $Restore = \SIADC09\EventClassifier::restoreCode((string) $Code);
            if ($Restore === '') {
                continue;
            }
            $this->assertArrayHasKey($Restore, \SIADC09\EventClassifier::SiaCodes, 'Code ' . $Code);
            $this->assertSame($Entry[0], \SIADC09\EventClassifier::SiaCodes[$Restore][0], 'Code ' . $Code);
            if ($Entry[0] === \SIADC09\Category::Arm) {
                // Scharf und Unscharf: Das Gegenstück hat den jeweils anderen Zustand.
                $this->assertNotSame($Entry[3] === \SIADC09\ArmState::Disarmed, \SIADC09\EventClassifier::SiaCodes[$Restore][3] === \SIADC09\ArmState::Disarmed, 'Code ' . $Code);
            } else {
                $this->assertTrue(\SIADC09\EventClassifier::SiaCodes[$Restore][2], 'Code ' . $Code);
            }
        }
    }

    public function testActions(): void
    {
        $Files = glob(__DIR__ . '/../actions/*.json');
        $this->assertCount(6, $Files);
        $Ids = [];
        foreach ($Files as $File) {
            $Action = json_decode(file_get_contents($File), true);
            $this->assertIsArray($Action, $File);
            $this->assertMatchesRegularExpression('/^\{[0-9A-F]{8}(-[0-9A-F]{4}){3}-[0-9A-F]{12}\}$/', $Action['id']);
            $Ids[] = $Action['id'];
            // Ohne diese Angabe fehlt die Aktion im Dialog „Instanzfunktionen ausführen“.
            $this->assertSame(['Default', 'TestCommands'], $Action['restrictions']['includeEnvironments'], $File);
            $this->assertSame([1], $Action['restrictions']['objectType']);
            $Module = match (basename($File)) {
                'requestOutputState.json'                                                => GUID::AlarmPanel,
                'sendVdsEvent.json', 'sendVdsResetEvent.json', 'sendVdsTestMessage.json' => GUID::VdsSender,
                default                                                                  => GUID::Sender
            };
            $this->assertSame([$Module], $Action['restrictions']['moduleID']);
            foreach (['caption', 'description', 'format'] as $Key) {
                $this->assertArrayHasKey($Action[$Key], $Action['locale']['de'], $File . ' ' . $Key);
            }
            // Jede Beschriftung des Formulars ist übersetzt.
            $FormCode = is_array($Action['form']) ? implode("\n", $Action['form']) : '';
            preg_match_all('/\'caption\' => \'([^\']+)\'/', $FormCode, $Captions);
            foreach ($Captions[1] as $Caption) {
                $this->assertArrayHasKey($Caption, $Action['locale']['de'], $File);
            }
        }
        $this->assertCount(6, array_unique($Ids));

        // Formular und Ausführung der Aktion „Meldung senden“, wie Symcon sie als Skript startet.
        $Action = json_decode(file_get_contents(__DIR__ . '/../actions/sendEvent.json'), true);
        $BuildForm = function (array $_IPS) use ($Action): array
        {
            return eval(implode("\n", $Action['form']));
        };
        $Run = function (array $_IPS) use ($Action): void
        {
            eval($Action['action']);
        };
        $Form = array_column($BuildForm(['TARGET' => $this->Sender]), null, 'name');
        $this->assertSame(['CODE', 'AREA', 'ZONE', 'TEXT'], array_keys($Form));
        $this->assertContains('BA', array_column($Form['CODE']['options'], 'value'));
        $Run(['TARGET' => $this->Sender, 'CODE' => 'BA', 'AREA' => 1, 'ZONE' => 7, 'TEXT' => 'Tür']);
        $Frames = $this->Sent();
        $this->assertCount(1, $Frames);
        $Frames[0]->decode();
        $this->assertSame('Nri1/BA7^T' . "\xFC" . 'r^', $Frames[0]->Data);

        $this->Configure(['Format' => 1]);
        $Form = array_column($BuildForm(['TARGET' => $this->Sender, 'QUALIFIER' => '3', 'CODE' => '130']), null, 'name');
        $this->assertSame(['QUALIFIER', 'CODE', 'AREA', 'ZONE', 'TEXT'], array_keys($Form));
        $this->assertSame('3', $Form['QUALIFIER']['value']);
        $this->assertSame('130', $Form['CODE']['value']);
        $this->assertSame(99, $Form['AREA']['maximum']);
        $Run(['TARGET' => $this->Sender, 'QUALIFIER' => '3', 'CODE' => '130', 'AREA' => 1, 'ZONE' => 4, 'TEXT' => '']);
        $Frames = $this->Sent();
        $this->assertCount(1, $Frames);
        $Frames[0]->decode();
        $this->assertSame('3130 01 004', $Frames[0]->Data);
        // Scharf und Unscharf bringen ihr Kennzeichen mit, das Feld „Kennzeichen“ gilt dann nicht.
        $this->assertContains('3400', array_column($Form['CODE']['options'], 'value'));
        $Run(['TARGET' => $this->Sender, 'QUALIFIER' => '1', 'CODE' => '3400', 'AREA' => 1, 'ZONE' => 0, 'TEXT' => '']);
        $Frames = $this->Sent();
        $this->assertCount(1, $Frames);
        $Frames[0]->decode();
        $this->assertSame('3400 01 000', $Frames[0]->Data);

        // Testmeldung
        $Action = json_decode(file_get_contents(__DIR__ . '/../actions/sendTestMessage.json'), true);
        $_IPS = ['TARGET' => $this->Sender];
        eval($Action['action']);
        $Frames = $this->Sent();
        $this->assertCount(1, $Frames);
        $Frames[0]->decode();
        $this->assertSame('1601 00 000', $Frames[0]->Data);
    }

    public function testLoopbackWithReceiver(): void
    {
        $ServerSocket = IPS_CreateInstance(GUID::ServerSocket);
        IPS_SetConfiguration($ServerSocket, json_encode(['Open' => true, 'Port' => '12300']));
        IPS_ApplyChanges($ServerSocket);
        $Receiver = IPS_CreateInstance(GUID::Receiver);
        IPS_ConnectInstance($Receiver, $ServerSocket);
        IPS_SetConfiguration($Receiver, json_encode(['Accounts' => json_encode([
            ['Account' => '1111', 'Key' => self::KeyHex, 'WindowPast' => 40, 'WindowFuture' => 20]
        ])]));
        IPS_ApplyChanges($Receiver);
        $this->Configure(['Key' => self::KeyHex, 'Format' => 1, 'Retries' => 0]);
        // Jeder Rahmen des Senders geht an den DC09 Receiver, dessen Antwort zurück an den Sender.
        $Exchanges = 0;
        DC09Sender::$Transport = function (string $Raw) use ($Receiver, $ServerSocket, &$Exchanges): string
        {
            $Exchanges++;
            IPS\InstanceManager::getInstanceInterface($Receiver)->ReceiveData(json_encode([
                'DataID' => GUID::SocketReceive, 'Type' => 0, 'Buffer' => bin2hex($Raw), 'ClientIP' => '192.0.2.10', 'ClientPort' => 52000
            ]));
            $Server = IPS\InstanceManager::getInstanceInterface($ServerSocket);
            return $Server->HasPacket() ? $Server->PopPacket()['Buffer'] : '';
        };
        $this->assertTrue(DC09_SendEvent($this->Sender, '130', 1, 7, ''));
        $this->assertSame(0, $this->Value('QUEUE'));
        $this->assertTrue($this->Value('TRANSMISSION'));
        $this->Timer('Supervision');
        $this->assertSame(0, $this->Value('QUEUE'));
        $this->assertSame(2, $Exchanges);
    }

    /**
     * Echte Verbindung: Ein Kindprozess nimmt die Meldungen per TCP bzw. UDP an und quittiert sie.
     */
    public function testRealTcpConnection(): void
    {
        $this->RealConnection('tcp', DC09Sender::ProtocolTcp);
    }

    public function testRealUdpConnection(): void
    {
        $this->RealConnection('udp', DC09Sender::ProtocolUdp);
    }

    public function testRealConnectionRefused(): void
    {
        DC09Sender::$Transport = null;
        $this->Configure(['Host' => '127.0.0.1', 'Port' => $this->FreePort('tcp'), 'Timeout' => 2, 'Retries' => 0]);
        $Start = microtime(true);
        $this->assertTrue(DC09_SendEvent($this->Sender, 'BA', 1, 1, ''));
        $this->assertLessThan(10, microtime(true) - $Start);
        $this->assertSame(1, $this->Value('QUEUE'));
        $this->assertFalse($this->Value('TRANSMISSION'));
    }

    public function testDebugHasNoKey(): void
    {
        $this->Configure(['Key' => self::KeyHex]);
        $this->Responder = fn (Frame $Frame): string => FrameBuilder::ack($Frame, hex2bin(self::KeyHex), time());
        ob_start();
        IPS_EnableDebug($this->Sender, 60);
        DC09_SendEvent($this->Sender, 'BA', 1, 7, '');
        $Debug = ob_get_clean() . json_encode(IPS\DebugServer::getDebugMessages($this->Sender));
        $this->assertSame(0, $this->Value('QUEUE'));
        $this->assertStringContainsString('Queued', $Debug);
        $this->assertStringNotContainsStringIgnoringCase(self::KeyHex, $Debug);
        $this->assertStringNotContainsString(addcslashes(hex2bin(self::KeyHex), "\0..\37"), $Debug);
    }

    public function testFormAndLocale(): void
    {
        $Folder = __DIR__ . '/../DC09Sender';
        $Form = json_decode(file_get_contents($Folder . '/form.json'), true);
        $Locale = json_decode(file_get_contents($Folder . '/locale.json'), true)['translations']['de'];
        $Module = json_decode(file_get_contents($Folder . '/module.json'), true);
        $this->assertArrayHasKey($Module['name'], $Locale);

        // Jede Beschriftung ist übersetzt.
        $Captions = [];
        array_walk_recursive($Form, function ($Value, $Key) use (&$Captions)
        {
            if (in_array($Key, ['caption', 'suffix'], true)) {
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
        $this->assertCount(5, $Errors[1]);
        foreach (array_merge($Matches[1], $Errors[1]) as $Text) {
            $this->assertArrayHasKey($Text, $Locale);
        }

        // Die Liste der Auslöser speichert alle Spalten, die Variable hat den Standardwert 1 (keine Auswahl).
        $List = array_values(array_filter($Form['elements'], fn ($Element) => ($Element['name'] ?? '') === 'Triggers'))[0];
        $Columns = array_column($List['columns'], null, 'name');
        $this->assertSame(['VariableID', 'Value', 'Code', 'RestoreCode', 'Area', 'Zone', 'Text', 'Condition'], array_keys($Columns));
        foreach ($Columns as $Column) {
            // Spalten ohne Eingabefeld werden nur mit "save" gespeichert.
            $this->assertTrue(isset($Column['edit']) || ($Column['save'] ?? false), $Column['name']);
            $this->assertArrayHasKey('add', $Column);
        }
        $this->assertSame('[]', $Columns['Condition']['add']);
        $this->assertSame(1, $Columns['VariableID']['add']);
        // Jede Eigenschaft steht im Formular.
        $Names = [];
        array_walk_recursive($Form['elements'], function ($Value, $Key) use (&$Names)
        {
            if ($Key === 'name') {
                $Names[] = $Value;
            }
        });
        foreach (array_keys(json_decode(IPS_GetConfiguration($this->Sender), true)) as $Property) {
            $this->assertContains($Property, $Names);
        }
        // Beim Wechsel des Formats erscheint ein Hinweis zu den Codes der Auslöser; er ist zunächst unsichtbar.
        $Hint = null;
        $FormatChange = '';
        foreach ($Form['elements'] as $Element) {
            if (($Element['name'] ?? '') === 'FormatHint') {
                $Hint = $Element;
            }
            foreach ($Element['items'] ?? [] as $Item) {
                if (($Item['name'] ?? '') === 'Format') {
                    $FormatChange = $Item['onChange'] ?? '';
                }
            }
        }
        $this->assertNotNull($Hint);
        $this->assertFalse($Hint['visible']);
        $this->assertArrayHasKey($Hint['caption'], $Locale);
        $this->assertSame('IPS_RequestAction($id, "FormatChanged", $Format);', $FormatChange);
        // Derselbe Hinweis geht beim Umstellen als Meldung auf.
        $Alert = array_values(array_filter($Form['elements'], fn ($Element) => ($Element['name'] ?? '') === 'FormatAlert'))[0];
        $this->assertSame('PopupAlert', $Alert['type']);
        $this->assertFalse($Alert['visible']);
        $this->assertSame($Hint['caption'], $Alert['popup']['items'][0]['caption']);
        $this->Intf()->RequestAction('FormatChanged', 1);
        // Der Hinweis auf die fehlende Zertifizierung steht im Formular.
        $this->assertStringContainsString('EN 50136', $Form['elements'][0]['caption']);
        // Der Button ruft nur eine Funktion auf.
        $this->assertSame(1, substr_count($Form['actions'][0]['onClick'], 'DC09_'));
    }

    private function RealConnection(string $Scheme, int $Protocol): void
    {
        DC09Sender::$Transport = null;
        $Port = $this->FreePort($Scheme);
        $Pipes = [];
        $Process = proc_open([PHP_BINARY, __DIR__ . '/EchoReceiver.php', $Scheme, (string) $Port, '2'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $Pipes);
        $this->assertIsResource($Process);
        try {
            $this->assertSame('ready', trim((string) fgets($Pipes[1])));
            $this->Configure(['Host' => '127.0.0.1', 'Port' => $Port, 'Protocol' => $Protocol, 'Timeout' => 5, 'Retries' => 0]);
            $this->assertTrue(DC09_SendEvent($this->Sender, 'BA', 1, 7, 'Tür'));
            $this->assertSame(0, $this->Value('QUEUE'));
            $this->assertTrue($this->Value('TRANSMISSION'));
            // Die zweite Meldung baut eine neue Verbindung auf.
            $this->assertTrue(DC09_SendTestMessage($this->Sender));
            $this->assertSame(0, $this->Value('QUEUE'));
        } finally {
            fclose($Pipes[1]);
            fclose($Pipes[2]);
            proc_terminate($Process);
            proc_close($Process);
        }
    }

    /**
     * Liefert einen gerade freien Port auf 127.0.0.1.
     */
    private function FreePort(string $Scheme): int
    {
        $Socket = stream_socket_server($Scheme . '://127.0.0.1:0', $ErrorCode, $ErrorText, ($Scheme === 'udp') ? STREAM_SERVER_BIND : STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);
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

    /**
     * Löst einen Timer des Senders aus.
     */
    private function Timer(string $Ident): void
    {
        $this->Intf()->RequestAction($Ident, true);
    }

    /**
     * Liefert das Intervall eines Timers des Senders in Millisekunden.
     */
    private function TimerInterval(string $Ident): int
    {
        $Method = new ReflectionMethod($this->Intf(), 'GetTimerInterval');
        return (int) $Method->invoke($this->Intf(), $Ident);
    }

    /**
     * Meldet die Änderung einer Variable und liefert die Nutzlast der gesendeten Meldung.
     */
    private function Trigger(int $VariableID, mixed $Value, mixed $OldValue): string
    {
        $this->Intf()->MessageSink(time(), $VariableID, VM_UPDATE, [$Value, true, $OldValue]);
        $Frames = $this->Sent();
        $this->assertCount(1, $Frames);
        $Frames[0]->decode();
        return $Frames[0]->Data;
    }

    /**
     * Liefert die seit dem letzten Aufruf gesendeten Rahmen.
     *
     * @return Frame[]
     */
    private function Sent(): array
    {
        $Frames = array_map(fn (string $Raw) => Frame::parse(trim($Raw)), $this->Wire);
        $this->Wire = [];
        $this->Targets = [];
        return $Frames;
    }
}
