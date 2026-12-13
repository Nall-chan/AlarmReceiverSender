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
use SIADC09\VdsCipher;
use SIADC09\VdsMessage;
use SIADC09\VdsRecord;
use SIADC09\VdsRecordType;
use SIADC09\VdsSecurIpDevice;

/**
 * Tests des VdS 2465 Receivers mit dem Protokoll VdS-SecurIP: Inbetriebnahme mit INIT_KEY, Anmeldung, Meldungen, Schlüsselverwaltung.
 * Gegenstelle ist das simulierte Gerät der Bibliothek, kein echtes Gerät.
 */
class VdsSecurIpReceiverTest extends TestCase
{
    private const Host = '192.0.2.30';
    private const Port = 54000;
    private const Identifier = '000000A1B2C3';

    private int $Socket;
    private int $Receiver;
    private int $Child;
    private int $Panel;
    private float $Time = 1700000000.0;

    public function setUp(): void
    {
        IPS\Kernel::reset();
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/../library.json');
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/stubs/IOStubs/library.json');
        IPS\ModuleLoader::loadLibrary(__DIR__ . '/TestModules/library.json');
        parent::setUp();
        VdS2465Receiver::$Clock = fn (): float => $this->Time;
        $this->Socket = IPS_CreateInstance(GUID::ServerSocket);
        IPS_SetConfiguration($this->Socket, json_encode(['Open' => true, 'Port' => '3949']));
        IPS_ApplyChanges($this->Socket);
        $this->Receiver = IPS_CreateInstance(GUID::VdsReceiver);
        IPS_ConnectInstance($this->Receiver, $this->Socket);
        // Der Identifikator wird auf 12 Zeichen aufgefüllt und groß geschrieben
        $this->Configure(['Protocol' => 1, 'Devices' => json_encode([['Account' => 'a1b2c3', 'KeyNumber' => 0, 'Key' => '']])]);
        $this->Child = IPS_CreateInstance(json_decode(file_get_contents(__DIR__ . '/TestModules/TestChild/module.json'), true)['id']);
        IPS_ConnectInstance($this->Child, $this->Receiver);
        $this->Panel = IPS_CreateInstance(GUID::AlarmPanel);
        IPS_ConnectInstance($this->Panel, $this->Receiver);
        IPS_SetConfiguration($this->Panel, json_encode([
            'Account' => self::Identifier,
            'Areas'   => json_encode([['Number' => 1, 'Name' => 'Haus']]),
            'Zones'   => json_encode([['Number' => 4, 'Name' => 'Flur', 'Type' => 1]])
        ]));
        IPS_ApplyChanges($this->Panel);
    }

    public function tearDown(): void
    {
        VdS2465Receiver::$Clock = null;
        VdS2465Receiver::$KernelVersion = null;
        VdS2465Receiver::$Idle = null;
        parent::tearDown();
    }

    public function testDeviceListAndForm(): void
    {
        $this->assertSame(IS_ACTIVE, IPS_GetInstance($this->Receiver)['InstanceStatus']);
        $Accounts = json_decode(IPS\InstanceManager::getInstanceInterface($this->Child)->Ask(ReceiverFunction::GetAccounts), true);
        $this->assertSame([self::Identifier], $Accounts['Configured']);
        // Formular: Schlüsselspalten ausgeblendet, Bereich der Inbetriebnahme sichtbar, Stand je Gerät
        $Form = json_decode(IPS_GetConfigurationForm($this->Receiver), true);
        $List = array_values(array_filter($Form['elements'], fn (array $Element): bool => ($Element['name'] ?? '') === 'Devices'))[0];
        $this->assertSame(['Account', 'KeyNumber', 'Key'], array_column($List['columns'], 'name'));
        $this->assertSame('Identifier', $List['columns'][0]['caption']);
        $this->assertFalse($List['columns'][1]['visible']);
        $this->assertFalse($List['columns'][2]['visible']);
        // Der Dialog der Zeile fragt nur den Identifikator ab; die übrigen Spalten bleiben gespeichert
        $this->assertArrayHasKey('edit', $List['columns'][0]);
        foreach ([1, 2] as $Index) {
            $this->assertArrayNotHasKey('edit', $List['columns'][$Index]);
            $this->assertTrue($List['columns'][$Index]['save']);
        }
        $this->assertSame(['No key, create an INIT_KEY', 'Not connected'], $this->State());
        $Panel = $this->FormPanel();
        $this->assertTrue($Panel['visible']);
        // Die Buttons gelten für die gewählte Zeile der Liste; ohne Auswahl liefert die Liste den leeren Wert aus add
        $List = array_values(array_filter($Panel['items'], fn (array $Item): bool => ($Item['name'] ?? '') === 'SecurIpState'))[0];
        $this->assertSame(['', '', ''], array_column($List['columns'], 'add'));
        $this->assertArrayNotHasKey('onSelectionChanged', $List, 'Vor Symcon 9.1 gibt es das Ereignis nicht');
        $Buttons = array_values(array_filter($Panel['items'], fn (array $Item): bool => $Item['type'] === 'RowLayout'))[0]['items'];
        $this->assertSame(['SecurIpCreate', 'SecurIpRestart'], array_column($Buttons, 'name'));
        $this->assertSame([true, true], array_column($Buttons, 'enabled'));
        foreach ($Buttons as $Button) {
            $this->assertStringContainsString('$SecurIpState["Identifier"]', $Button['onClick']);
        }
        // Ab Symcon 9.1 meldet die Liste die Auswahl, die Buttons sind bis dahin gesperrt
        VdS2465Receiver::$KernelVersion = '9.1';
        $Panel = $this->FormPanel();
        $List = array_values(array_filter($Panel['items'], fn (array $Item): bool => ($Item['name'] ?? '') === 'SecurIpState'))[0];
        $this->assertSame('IPS_RequestAction($id, "SelectDevice", $SecurIpState["Identifier"]);', $List['onSelectionChanged']);
        $Buttons = array_values(array_filter($Panel['items'], fn (array $Item): bool => $Item['type'] === 'RowLayout'))[0]['items'];
        $this->assertSame([false, false], array_column($Buttons, 'enabled'));
        ob_start();
        IPS\InstanceManager::getInstanceInterface($this->Receiver)->RequestAction('SelectDevice', self::Identifier);
        IPS\InstanceManager::getInstanceInterface($this->Receiver)->RequestAction('SelectDevice', '');
        $this->assertSame('', ob_get_clean());
        VdS2465Receiver::$KernelVersion = null;
        $Panel = $this->FormPanel();
        // Die Buttons rufen keine Funktion mit Ausgabe auf (sonst erscheint die Meldung als Warnung eines Skripts)
        foreach ($Buttons as $Button) {
            $this->assertStringStartsWith('IPS_RequestAction($id, ', $Button['onClick']);
        }
        // Ohne Gerät in der Liste sind die Buttons gesperrt
        $this->Configure(['Devices' => '[]']);
        $Panel = $this->FormPanel();
        $Buttons = array_values(array_filter($Panel['items'], fn (array $Item): bool => $Item['type'] === 'RowLayout'))[0]['items'];
        $this->assertSame([false, false], array_column($Buttons, 'enabled'));
        // Ungültige Listen
        $Invalid = [
            'kein Hex'       => [['Account' => '12XY']],
            'zu lang'        => [['Account' => '1234567890ABC']],
            'leer'           => [['Account' => '']],
            'nur Nullen'     => [['Account' => '000']],
            'nur F'          => [['Account' => 'FFFFFFFFFFFF']],
            'doppelt'        => [['Account' => 'A1'], ['Account' => '00a1']]
        ];
        foreach ($Invalid as $Name => $Devices) {
            $this->Configure(['Devices' => json_encode($Devices)]);
            $this->assertSame(201, IPS_GetInstance($this->Receiver)['InstanceStatus'], $Name);
        }
        // Rein numerische Identifikatoren bleiben Zeichenketten
        $this->Configure(['Devices' => json_encode([['Account' => '123456789012'], ['Account' => '42']])]);
        $this->assertSame(IS_ACTIVE, IPS_GetInstance($this->Receiver)['InstanceStatus']);
        $Accounts = json_decode(IPS\InstanceManager::getInstanceInterface($this->Child)->Ask(ReceiverFunction::GetAccounts), true);
        $this->assertSame(['123456789012', '000000000042'], $Accounts['Configured']);
        // Im bisherigen Stand bleibt das Formular unverändert und die Funktionen melden einen Fehler
        $this->Configure(['Protocol' => 0, 'Devices' => '[]']);
        $Form = json_decode(IPS_GetConfigurationForm($this->Receiver), true);
        $this->assertSame(json_decode(file_get_contents(__DIR__ . '/../VdS2465Receiver/form.json'), true), $Form);
        [$Text, $Output] = $this->Call('CreateInitKey', self::Identifier);
        $this->assertSame('', $Text);
        $this->assertNotSame('', $Output);
    }

    public function testInitKeyFunctions(): void
    {
        // Unbekanntes Gerät
        [$Text, $Output] = $this->Call('CreateInitKey', 'BEEF');
        $this->assertSame('', $Text);
        $this->assertNotSame('', $Output);
        // Erster INIT_KEY: 64 Hex-Zeichen in Zweiergruppen, die Prüfsumme in einer eigenen Zeile
        [$Text, $Output] = $this->Call('CreateInitKey', 'a1b2c3');
        $this->assertSame('', $Output);
        $this->assertStringContainsString(self::Identifier, $Text);
        $First = $this->KeyFromText($Text);
        $this->assertSame(32, strlen($First));
        $this->assertSame(['INIT_KEY created, waiting for the device', 'Not connected'], $this->State());
        // Ein zweiter Aufruf ändert nichts und meldet einen Fehler
        [$Text, $Output] = $this->Call('CreateInitKey', self::Identifier);
        $this->assertSame('', $Text);
        $this->assertStringContainsString(self::Identifier, $Output);
        // Die Buttons des Formulars arbeiten über RequestAction und geben nichts aus (Anzeige im Dialog des Formulars)
        ob_start();
        IPS\InstanceManager::getInstanceInterface($this->Receiver)->RequestAction('CreateInitKey', 'BEEF');
        // Ohne gewählte Zeile passiert nichts außer dem Hinweis im Dialog
        IPS\InstanceManager::getInstanceInterface($this->Receiver)->RequestAction('RestartCommissioning', '');
        IPS\InstanceManager::getInstanceInterface($this->Receiver)->RequestAction('CreateInitKey', self::Identifier);
        IPS\InstanceManager::getInstanceInterface($this->Receiver)->RequestAction('RestartCommissioning', self::Identifier);
        $this->assertSame('', ob_get_clean());
        $Device = new VdsSecurIpDevice(self::Identifier, $First, true, 0x100);
        $this->Connect();
        $this->assertContains(2, $this->Pump($Device), 'Der Button hat den Schlüssel ersetzt');
        // Neustart der Inbetriebnahme liefert einen anderen Schlüssel
        [$Text, $Output] = $this->Call('RestartCommissioning', self::Identifier);
        $this->assertSame('', $Output);
        $Second = $this->KeyFromText($Text);
        $this->assertNotSame($First, $Second);
        // Der alte INIT_KEY gilt nicht mehr, der neue schon
        $Device = new VdsSecurIpDevice(self::Identifier, $First, true, 0x100);
        $this->Connect();
        $this->assertContains(2, $this->Pump($Device));
        $Device = $this->Commission($Second);
        $this->assertFalse($Device->Init);
        // Entfernt der Nutzer das Gerät aus der Liste, wird sein Schlüssel verworfen
        $this->Configure(['Devices' => '[]']);
        $this->Configure(['Devices' => json_encode([['Account' => self::Identifier]])]);
        $this->assertSame(['No key, create an INIT_KEY', 'Not connected'], $this->State());
        // Eine unlesbare Liste löscht nichts
        $this->Call('CreateInitKey', self::Identifier);
        $this->Configure(['Devices' => 'kaputt']);
        $this->Configure(['Devices' => json_encode([['Account' => self::Identifier]])]);
        $this->assertSame('INIT_KEY created, waiting for the device', $this->State()[0]);
    }

    public function testDeviceWithoutKeyIsRejected(): void
    {
        $Device = new VdsSecurIpDevice(self::Identifier, random_bytes(32), true, 0x100);
        $this->Connect();
        $Types = $this->Pump($Device);
        $this->assertSame([0, 2], $Types, 'Sync Request, danach trennen');
        $Accounts = json_decode(IPS\InstanceManager::getInstanceInterface($this->Child)->Ask(ReceiverFunction::GetAccounts), true);
        $this->assertCount(1, $Accounts['Seen']);
        $this->assertSame(self::Identifier, $Accounts['Seen'][0][Field::Account]);
        $this->assertFalse($Accounts['Seen'][0]['Known']);
        $this->assertSame([], $this->Dispatched());
        // Fremder Identifikator
        $this->Call('CreateInitKey', self::Identifier);
        $Device = new VdsSecurIpDevice('0000DEADBEEF', random_bytes(32), true, 0x100);
        $this->Connect(self::Port + 1);
        $this->assertSame([0, 2], $this->Pump($Device, self::Port + 1));
    }

    public function testCommissioningLoginAndMessages(): void
    {
        foreach ([false, true] as $Direct) {
            [$Text] = $this->Call('RestartCommissioning', self::Identifier);
            $InitKey = $this->KeyFromText($Text);
            $Device = $this->Commission($InitKey, $Direct);
            $this->assertFalse($Device->Init, 'Das Gerät hat den MASTER_KEY übernommen');
            $this->assertTrue($Device->Disconnected);
            $MasterKey = $Device->Key;
            $this->assertNotSame($InitKey, $MasterKey);
            $this->assertSame('Commissioned', $this->State()[0]);
            $this->assertSame([], $this->Dispatched(), 'Die Inbetriebnahme ist keine Meldung und kein Lebenszeichen');

            // Anmeldung mit dem MASTER_KEY
            $Device = new VdsSecurIpDevice(self::Identifier, $MasterKey, false, 0x300);
            $Device->KeyDirect = $Direct;
            $this->Connect();
            $this->Pump($Device);
            $this->assertFalse($Device->Online);
            $this->assertGreaterThan(0, $this->TimerInterval());
            $this->Time += 4.0;
            $this->Poll();
            $Types = $this->Pump($Device);
            $this->assertNotContains(2, $Types);
            $this->assertTrue($Device->Online);
            $this->assertSame(1, $Device->SessionKeys);
            $this->assertCount(1, $Device->received(VdsRecordType::DateTime));
            $this->assertSame(['Commissioned', 'Connected'], $this->State());
            // Die stehende Verbindung gilt als Lebenszeichen
            $Alive = $this->Dispatched();
            $this->assertCount(1, $Alive);
            $this->assertSame([MessageType::Supervision, self::Identifier, true], [$Alive[0][Field::Type], $Alive[0][Field::Account], $Alive[0][Field::Encrypted]]);

            // Meldung: quittiert, verteilt, Alarmzentrale folgt
            $Device->queueMessage(VdsMessage::extended(0x22, 4, 1, 2, 1, 0, '0200000007'), 'Einbruch Flur', (int) $this->Time - 2);
            $this->Time += 3.0;
            $this->Poll();
            $this->Pump($Device);
            $this->assertSame(0, $Device->pending());
            $Messages = array_values(array_filter($this->Dispatched(), fn (array $Message): bool => $Message[Field::Type] === MessageType::Vds));
            $this->assertCount(1, $Messages);
            $Message = $Messages[0];
            $this->assertSame(self::Identifier, $Message[Field::Account]);
            $this->assertTrue($Message[Field::Encrypted]);
            $this->assertSame(self::Host, $Message[Field::ClientIP]);
            $Event = $Message[Field::Events][0];
            $this->assertSame([MessageType::Vds, '22', 'N', '1', '4', 'Einbruch Flur'], [$Event['Format'], $Event['Code'], $Event['Qualifier'], $Event['Area'], $Event['Zone'], $Event['Text']]);
            $Extended = array_column($Message[Field::ExtendedData], 'Value', 'Id');
            $this->assertSame('2', $Extended['Device']);
            $this->assertSame('22', $Extended['MessageType']);
            $this->assertSame('1', $Extended['EventCounter']);
            $this->assertSame('0200000007', $Extended['PointNumber']);
            $this->assertTrue(GetValue(IPS_GetObjectIDByIdent('ALARM', $this->Panel)));
            $this->assertTrue(GetValue(IPS_GetObjectIDByIdent('ZONE_4', $this->Panel)));
            $this->assertSame('Einbruch Flur', GetValue(IPS_GetObjectIDByIdent('PANEL_TEXT', $this->Panel)));
            // Rückstellung
            $Device->queueMessage(VdsMessage::extended(0xA2, 4, 1, 2), '', (int) $this->Time);
            $this->Time += 3.0;
            $this->Poll();
            $this->Pump($Device);
            $this->assertFalse(GetValue(IPS_GetObjectIDByIdent('ZONE_4', $this->Panel)));
            $this->Dispatched();

            // Die Diagnosedaten nennen den Stand, aber keinen Schlüssel
            $Url = IPS\InstanceManager::getInstanceInterface($this->Receiver)->GetDiagnostics();
            $Json = base64_decode(substr($Url, strlen('data:application/json;base64,')));
            $Data = json_decode($Json, true);
            $this->assertSame('VdS-SecurIP', $Data['Protocol']);
            $this->assertSame([['Account' => self::Identifier, 'KeyNumber' => 0, 'KeyState' => 'master']], $Data['Devices']);
            $this->assertSame(self::Identifier, $Data['Connections'][0]['Account']);
            foreach ([$InitKey, $MasterKey, strrev($InitKey), strrev($MasterKey)] as $Secret) {
                $this->assertStringNotContainsStringIgnoringCase(bin2hex($Secret), $Json);
            }

            // Neustart der Inbetriebnahme trennt die stehende Verbindung
            $this->Packets();
            $this->Call('RestartCommissioning', self::Identifier);
            $Packets = $this->Packets();
            $this->assertCount(1, $Packets);
            $this->assertSame(2, $Packets[0]['Type']);
            $this->assertSame(['INIT_KEY created, waiting for the device', 'Not connected'], $this->State());
            // Der alte MASTER_KEY gilt nicht mehr
            $Device = new VdsSecurIpDevice(self::Identifier, $MasterKey, false, 0x700);
            $Device->KeyDirect = $Direct;
            $this->Connect();
            $this->assertContains(2, $this->Pump($Device));
        }
    }

    /**
     * Fernschalten über VdS-SecurIP: Abfrage der Zustände nach der Anmeldung, Befehl mit Quittung, Ablehnung mit Rückmeldecode.
     */
    public function testSwitchOutput(): void
    {
        $Current = json_decode(IPS_GetConfiguration($this->Panel), true);
        $Current['Outputs'] = json_encode([['Number' => 5, 'Name' => 'Licht'], ['Number' => 300, 'Name' => '']]);
        IPS_SetConfiguration($this->Panel, json_encode($Current));
        IPS_ApplyChanges($this->Panel);
        [$Text] = $this->Call('RestartCommissioning', self::Identifier);
        $Commissioned = $this->Commission($this->KeyFromText($Text));
        $Device = new VdsSecurIpDevice(self::Identifier, $Commissioned->Key, false, 0x300);
        $Device->Outputs = [5 => false, 300 => true];
        $Device->LockedOutputs = [300];
        $this->Connect();
        $this->Pump($Device);
        $this->Time += 4.0;
        $this->Poll();
        $this->Pump($Device);
        $this->assertTrue($Device->Online);
        $Value = fn (string $Ident): bool => GetValue(IPS_GetObjectIDByIdent($Ident, $this->Panel));
        $Queries = array_values(array_filter($Device->Received, fn (VdsRecord $Record): bool => $Record->Type === VdsRecordType::Query));
        $this->assertCount(2, $Queries);
        $this->assertSame('0000000502000000000020', bin2hex($Queries[0]->Data));
        // Die Statusmeldungen des Geräts werden quittiert (Rückmeldecode 00H, Inhalt wie eine Meldung).
        $Acks = array_values(array_filter($Device->Received, fn (VdsRecord $Record): bool => ($Record->Type === VdsRecordType::Acknowledge) && $Record->toMessage()->isOutput()));
        $this->assertCount(2, $Acks);
        $this->assertSame('00000000050280000000000000000000', bin2hex($Acks[0]->Data));
        $this->assertFalse($Value('OUTPUT_5'));
        $this->assertTrue($Value('OUTPUT_300'));

        VdS2465Receiver::$Idle = function () use ($Device): void
        {
            $this->Pump($Device);
        };
        $Switch = function (int $Number, bool $State): array
        {
            ob_start();
            try {
                $Done = ALARMPANEL_SwitchOutput($this->Panel, $Number, $State);
            } finally {
                $Output = trim((string) ob_get_clean());
            }
            return [$Done, $Output];
        };
        [$Done, $Output] = $Switch(5, true);
        $this->assertSame('', $Output);
        $this->assertTrue($Done);
        $this->assertTrue($Device->Outputs[5]);
        $this->assertTrue($Value('OUTPUT_5'));
        $Commands = array_values(array_filter($Device->Received, fn (VdsRecord $Record): bool => ($Record->Type === VdsRecordType::Message)));
        $this->assertSame('000000050200000000000000000000', bin2hex($Commands[0]->Data));
        // Abgelehnt mit Rückmeldecode 02H: Die Variable bleibt.
        [$Done, $Output] = $Switch(300, false);
        $this->assertFalse($Done);
        $this->assertStringContainsString('300', $Output);
        $this->assertTrue($Value('OUTPUT_300'));
        $this->assertTrue($Device->Outputs[300]);
        $this->assertFalse($Device->Disconnected);
    }

    public function testSourceNeverPrintsSecurIpKeys(): void
    {
        $Source = file_get_contents(__DIR__ . '/../VdS2465Receiver/module.php');
        preg_match_all('/(?:SendDebug|LogMessage|StoreTrace)\(([^;]+);/', $Source, $Calls);
        $this->assertNotEmpty($Calls[1]);
        foreach ($Calls[1] as $Call) {
            foreach (['NewMasterKey', 'KeyField', 'ReadSecurIpKeys', 'formatInitKey'] as $Forbidden) {
                $this->assertStringNotContainsString($Forbidden, $Call, $Call);
            }
        }
        // Das Attribut wird nur in den beiden Zugriffsmethoden gelesen und geschrieben
        $this->assertSame(1, substr_count($Source, 'ReadAttributeString(self::AttributeSecurIpKeys)'));
        $this->assertSame(1, substr_count($Source, 'WriteAttributeString(self::AttributeSecurIpKeys'));
        // Attribute nur in Create registrieren
        $this->assertSame(1, substr_count($Source, 'RegisterAttributeString('));
    }

    /**
     * Inbetriebnahme: Gerät mit INIT_KEY verbindet sich, erhält den MASTER_KEY und trennt.
     */
    private function Commission(string $InitKey, bool $Direct = false): VdsSecurIpDevice
    {
        // Das Gerät nutzt den eingetippten INIT_KEY gedreht (so führt ihn die Empfangsstelle) oder wie eingetippt.
        $Device = new VdsSecurIpDevice(self::Identifier, $Direct ? strrev($InitKey) : $InitKey, true, 0x100);
        $Device->KeyDirect = $Direct;
        $this->Connect();
        $this->Pump($Device);
        $this->Time += 4.0;
        $this->Poll();
        $this->Pump($Device);
        // Das Gerät trennt nach der Inbetriebnahme selbst
        $this->Tcp('', 2);
        return $Device;
    }

    /**
     * Ruft eine Funktion des Receivers auf und liefert Rückgabe und Ausgabe (Fehlermeldung).
     *
     * @return array{0: string, 1: string}
     */
    private function Call(string $Function, string $Identifier): array
    {
        ob_start();
        try {
            $Text = IPS\InstanceManager::getInstanceInterface($this->Receiver)->{$Function}($Identifier);
        } finally {
            $Output = (string) ob_get_clean();
        }
        return [$Text, $Output];
    }

    /**
     * Liest den INIT_KEY aus dem angezeigten Text, so wie ihn die Empfangsstelle führt.
     */
    private function KeyFromText(string $Text): string
    {
        // Schlüssel (32 Bytes) und Prüfsumme (2 Bytes) stehen getrennt
        $this->assertSame(1, preg_match('/^((?:[0-9A-F]{2} ){31}[0-9A-F]{2})\r?$/m', $Text, $Key), $Text);
        // Die Prüfsumme steht als Wort mit dem höherwertigen Byte zuerst; im Format der Richtlinie folgt sie dem Schlüssel umgekehrt
        $this->assertSame(1, preg_match('/: ([0-9A-F]{2})([0-9A-F]{2})\r?$/m', $Text, $Checksum), $Text);
        return VdsCipher::parseInitKey($Key[1] . $Checksum[2] . $Checksum[1]);
    }

    private function FormPanel(): array
    {
        $Form = json_decode(IPS_GetConfigurationForm($this->Receiver), true);
        return array_values(array_filter($Form['actions'], fn (array $Action): bool => ($Action['name'] ?? '') === 'SecurIpPanel'))[0];
    }

    /**
     * Stand des Geräts im Formular: Schlüssel und Verbindung (englische Texte).
     *
     * @return string[]
     */
    private function State(): array
    {
        $List = array_values(array_filter($this->FormPanel()['items'], fn (array $Item): bool => ($Item['name'] ?? '') === 'SecurIpState'))[0];
        $this->assertCount(1, $List['values']);
        $this->assertSame(self::Identifier, $List['values'][0]['Identifier']);
        $Translations = array_flip(json_decode(file_get_contents(__DIR__ . '/../VdS2465Receiver/locale.json'), true)['translations']['de']);
        $Text = fn (string $Value): string => $Translations[$Value] ?? $Value;
        return [$Text($List['values'][0]['State']), $Text($List['values'][0]['Connection'])];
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

    private function Poll(): void
    {
        IPS\InstanceManager::getInstanceInterface($this->Receiver)->RequestAction('Poll', true);
    }

    private function Packets(): array
    {
        $Socket = IPS\InstanceManager::getInstanceInterface($this->Socket);
        $Packets = [];
        while ($Socket->HasPacket()) {
            $Packets[] = $Socket->PopPacket();
        }
        return $Packets;
    }

    /**
     * Reicht die Telegramme des Receivers an das Gerät und dessen Antworten zurück, bis nichts mehr zu senden ist.
     *
     * @return int[] Typen der Pakete, die der Receiver an den Socket gab (0 Daten, 2 Trennen)
     */
    private function Pump(VdsSecurIpDevice $Device, int $Port = self::Port): array
    {
        $Types = [];
        for ($Round = 0; $Round < 100; $Round++) {
            $Packets = $this->Packets();
            if (count($Packets) === 0) {
                break;
            }
            $Answer = '';
            foreach ($Packets as $Packet) {
                $this->assertSame($Port, $Packet['ClientPort']);
                $Types[] = $Packet['Type'];
                if ($Packet['Type'] === 0) {
                    $Answer .= $Device->receive($Packet['Buffer']);
                }
            }
            if ($Answer !== '') {
                $this->Tcp($Answer, 0, $Port);
            }
        }
        return $Types;
    }

    private function Dispatched(): array
    {
        $Child = IPS\InstanceManager::getInstanceInterface($this->Child);
        $Messages = $Child->Received;
        $Child->Received = [];
        return $Messages;
    }

    private function TimerInterval(): int
    {
        $Method = new ReflectionMethod(IPS\InstanceManager::getInstanceInterface($this->Receiver), 'GetTimerInterval');
        return $Method->invoke(IPS\InstanceManager::getInstanceInterface($this->Receiver), 'Poll');
    }
}
