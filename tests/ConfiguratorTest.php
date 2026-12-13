<?php

declare(strict_types=1);

include_once __DIR__ . '/stubs/autoload.php';
require_once __DIR__ . '/../libs/DC09Protocol.php';

use PHPUnit\Framework\TestCase;
use SIADC09\FrameBuilder;
use SIADC09\GUID;
use SIADC09\MessageType;

/**
 * Tests des Alarm Panel Configurators am DC09 Receiver mit Server-Socket-Stub.
 */
class ConfiguratorTest extends TestCase
{
    private const KeyHex = '000102030405060708090A0B0C0D0E0F';

    private int $Socket;
    private int $Receiver;
    private int $Configurator;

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
            ['Account' => 'abc', 'Key' => self::KeyHex, 'WindowPast' => 40, 'WindowFuture' => 20]
        ])]));
        IPS_ApplyChanges($this->Receiver);
        $this->Configurator = IPS_CreateInstance(GUID::Configurator);
        IPS_ConnectInstance($this->Configurator, $this->Receiver);
        IPS_ApplyChanges($this->Configurator);
    }

    public function testStatusAndSummary(): void
    {
        $this->assertSame(IS_ACTIVE, IPS_GetInstance($this->Configurator)['InstanceStatus']);
        $this->assertSame('TCP 12300', IPS_GetObject($this->Configurator)['ObjectSummary']);
        IPS\ObjectManager::setSummary($this->Configurator, '');
        IPS\InstanceManager::getInstanceInterface($this->Configurator)->MessageSink(time(), 0, IPS_KERNELSTARTED, []);
        $this->assertSame('TCP 12300', IPS_GetObject($this->Configurator)['ObjectSummary']);
    }

    public function testListsConfiguredAndSeenAccounts(): void
    {
        $Intf = IPS\InstanceManager::getInstanceInterface($this->Configurator);
        $Values = $this->Values();
        $this->assertSame(['1111', 'ABC'], array_map('strval', array_keys($Values)));
        foreach ($Values as $Account => $Value) {
            $this->assertSame(0, $Value['instanceID']);
            $this->assertSame($Intf->Translate('Yes'), $Value['Configured']);
            $this->assertSame(['moduleID' => GUID::AlarmPanel, 'configuration' => ['Account' => (string) $Account], 'name' => sprintf($Intf->Translate('Alarm panel %s'), $Account)], $Value['create']);
            $this->assertSame(['', '', '', ''], [$Value['Type'], $Value['Encrypted'], $Value['ClientIP'], $Value['LastSeen']]);
        }

        // Gesehene Konten: ein eingerichtetes (verschlüsselt) und ein unbekanntes
        $this->Receive(FrameBuilder::event(MessageType::SiaDcs, 1, 'ABC', 'Nri1/CL001', hex2bin(self::KeyHex)));
        $this->Receive(FrameBuilder::event(MessageType::AdmCid, 2, '9999', '1130 01 005'));
        $Values = $this->Values();
        $this->assertSame(['1111', '9999', 'ABC'], array_map('strval', array_keys($Values)));
        $this->assertSame([MessageType::SiaDcs, $Intf->Translate('Yes'), '192.0.2.10'], [$Values['ABC']['Type'], $Values['ABC']['Encrypted'], $Values['ABC']['ClientIP']]);
        $this->assertEqualsWithDelta(time(), strtotime($Values['ABC']['LastSeen']), 2);
        $this->assertArrayHasKey('create', $Values['ABC']);
        // Für ein Konto, das der Receiver abweist, wird keine Instanz angeboten.
        $this->assertSame([MessageType::AdmCid, $Intf->Translate('No'), $Intf->Translate('No')], [$Values['9999']['Type'], $Values['9999']['Encrypted'], $Values['9999']['Configured']]);
        $this->assertArrayNotHasKey('create', $Values['9999']);
        // Der Schlüssel taucht im Formular nicht auf.
        $this->assertStringNotContainsStringIgnoringCase(self::KeyHex, $Intf->GetConfigurationForm());
    }

    public function testListsExistingInstances(): void
    {
        $First = $this->CreatePanel('abc', $this->Receiver);
        $Second = $this->CreatePanel('ABC', $this->Receiver);
        $Orphan = $this->CreatePanel('5555', $this->Receiver);
        $Empty = $this->CreatePanel('', $this->Receiver);
        // Ein Alarm Panel an einem anderen Receiver gehört nicht in die Liste.
        $OtherReceiver = IPS_CreateInstance(GUID::Receiver);
        $Foreign = $this->CreatePanel('1111', $OtherReceiver);

        $Rows = json_decode(IPS\InstanceManager::getInstanceInterface($this->Configurator)->GetConfigurationForm(), true)['actions'][0]['values'];
        $ById = array_column($Rows, null, 'instanceID');
        $this->assertCount(5, $Rows);
        $this->assertArrayNotHasKey($Foreign, $ById);
        $this->assertSame(['ABC', IPS_GetName($First)], [$ById[$First]['address'], $ById[$First]['name']]);
        $this->assertArrayHasKey('create', $ById[$First]);
        // Zweite Instanz zum selben Konto und Instanzen ohne passendes Konto haben kein create.
        $this->assertSame('ABC', $ById[$Second]['address']);
        $this->assertArrayNotHasKey('create', $ById[$Second]);
        $this->assertSame('5555', $ById[$Orphan]['address']);
        $this->assertArrayNotHasKey('create', $ById[$Orphan]);
        $this->assertSame(IPS\InstanceManager::getInstanceInterface($this->Configurator)->Translate('(no account)'), $ById[$Empty]['address']);
        // Konto 1111 hat an diesem Receiver noch keine Instanz.
        $this->assertSame('1111', $ById[0]['address']);
    }

    public function testFormAndLocale(): void
    {
        $Folder = __DIR__ . '/../AlarmPanelConfigurator';
        $Form = json_decode(file_get_contents($Folder . '/form.json'), true);
        $Locale = json_decode(file_get_contents($Folder . '/locale.json'), true)['translations']['de'];
        $Module = json_decode(file_get_contents($Folder . '/module.json'), true);
        $this->assertArrayHasKey($Module['name'], $Locale);
        $this->assertSame('Configurator', $Form['actions'][0]['type']);
        // Der Konfigurator führt das Interface der Kinder in implemented (Regel zu Datenfluss-GUIDs).
        $this->assertSame([GUID::ToChildren], $Module['implemented']);
        $this->assertSame([GUID::ToReceiver], $Module['parentRequirements']);

        $Texts = [];
        array_walk_recursive($Form, function ($Value, $Key) use (&$Texts)
        {
            if ($Key === 'caption') {
                $Texts[] = $Value;
            }
        });
        // Alle Zeichenketten in Translate(...), auch in Bedingungen
        $Source = file_get_contents($Folder . '/module.php');
        preg_match_all('/Translate\(([^;]+?)\)[,;)]/', $Source, $Calls);
        foreach ($Calls[1] as $Arguments) {
            preg_match_all('/\'([^\']+)\'/', $Arguments, $Strings);
            $Texts = array_merge($Texts, $Strings[1]);
        }
        $Texts = array_diff($Texts, ['Configured']);
        $this->assertGreaterThan(12, count(array_unique($Texts)));
        foreach (array_unique($Texts) as $Text) {
            $this->assertArrayHasKey($Text, $Locale, $Text);
        }
    }

    public function testKernelRunlevelIsChecked(): void
    {
        $Source = file_get_contents(__DIR__ . '/../AlarmPanelConfigurator/module.php');
        $this->assertSame(3, substr_count($Source, 'IPS_GetKernelRunlevel() != KR_READY'));
    }

    private function Values(): array
    {
        $Form = json_decode(IPS\InstanceManager::getInstanceInterface($this->Configurator)->GetConfigurationForm(), true);
        return array_column($Form['actions'][0]['values'], null, 'address');
    }

    private function CreatePanel(string $Account, int $Receiver): int
    {
        $Panel = IPS_CreateInstance(GUID::AlarmPanel);
        IPS_ConnectInstance($Panel, $Receiver);
        IPS_SetConfiguration($Panel, json_encode(['Account' => $Account] + json_decode(IPS_GetConfiguration($Panel), true)));
        IPS_ApplyChanges($Panel);
        return $Panel;
    }

    private function Receive(string $Raw): void
    {
        IPS\InstanceManager::getInstanceInterface($this->Receiver)->ReceiveData(json_encode([
            'DataID' => GUID::SocketReceive, 'Type' => 0, 'Buffer' => bin2hex($Raw), 'ClientIP' => '192.0.2.10', 'ClientPort' => 52000
        ]));
    }
}
