<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/libs/DC09Protocol.php';

eval('declare(strict_types=1);namespace AlarmPanelConfigurator {?>' . file_get_contents(dirname(__DIR__) . '/libs/helper/DebugHelper.php') . '}');

use SIADC09\Field;
use SIADC09\GUID;
use SIADC09\ReceiverFunction;

/**
 * Alarm Panel Configurator: zeigt die Konten des Empfängers (eingerichtete und gesehene)
 * und legt dafür Instanzen des Moduls Alarm Panel an.
 *
 * @author        Michael Tröger <nall4chan@gmail.com>
 * @copyright     2026 Michael Tröger
 * @license       Custom Non-Commercial Share-Alike License (see LICENSE)
 *
 * @version       0.01
 *
 * @method bool SendDebug(string $Message, mixed $Data, int $Format)
 */
class AlarmPanelConfigurator extends IPSModuleStrict
{
    use \AlarmPanelConfigurator\DebugHelper;

    /** Eigenschaft des Alarm Panels mit der Kontonummer */
    private const PanelPropertyAccount = 'Account';

    /**
     * ApplyChanges
     *
     * @return void
     */
    public function ApplyChanges(): void
    {
        $this->RegisterMessage(0, IPS_KERNELSTARTED);
        parent::ApplyChanges();
        // Der Konfigurator braucht keine Meldungen, die Liste fragt er beim Receiver ab.
        $this->SetReceiveDataFilter('.*"DataID":"\{00000000-0000-0000-0000-000000000000\}".*');
        $this->RegisterMessage($this->InstanceID, FM_CONNECT);
        $this->RegisterMessage($this->InstanceID, FM_DISCONNECT);
        $this->SetStatus(IS_ACTIVE);
        // Andere Instanzen (Socket) erst ab KR_READY lesen, beim Start fehlt ihnen noch die Schnittstelle.
        if (IPS_GetKernelRunlevel() != KR_READY) {
            return;
        }
        $this->SetSummary($this->GetReceiverSummary());
    }

    /**
     * Zusammenfassung nach dem Start und bei Wechsel des Receivers aktualisieren.
     *
     * @param  int $TimeStamp
     * @param  int $SenderID
     * @param  int $Message
     * @param  array $Data
     * @return void
     */
    public function MessageSink(int $TimeStamp, int $SenderID, int $Message, array $Data): void
    {
        if (IPS_GetKernelRunlevel() != KR_READY) {
            return;
        }
        if (($Message === IPS_KERNELSTARTED) || ($Message === FM_CONNECT) || ($Message === FM_DISCONNECT)) {
            $this->SetSummary($this->GetReceiverSummary());
        }
    }

    /**
     * Meldungen werden nicht ausgewertet.
     *
     * @param  string $JSONString
     * @return string
     */
    public function ReceiveData(string $JSONString): string
    {
        return '';
    }

    /**
     * Formular mit den Konten des Receivers.
     *
     * @return string
     */
    public function GetConfigurationForm(): string
    {
        $Form = json_decode((string) file_get_contents(__DIR__ . '/form.json'), true);
        $Form['actions'][0]['values'] = $this->GetConfiguratorValues();
        return json_encode($Form);
    }

    /**
     * Zeilen des Konfigurators: Konten des Receivers und vorhandene Alarm Panels am selben Receiver.
     *
     * @return array
     */
    private function GetConfiguratorValues(): array
    {
        if (IPS_GetKernelRunlevel() != KR_READY) {
            return [];
        }
        $Instances = $this->GetExistingInstances();
        $Accounts = $this->GetAccounts();
        $Values = [];
        foreach ($Accounts as $Account => $Entry) {
            $Account = (string) $Account;
            // Erste Instanz mit genau diesem Konto; weitere folgen unten.
            $InstanceID = array_search($Account, $Instances, true);
            if ($InstanceID !== false) {
                unset($Instances[$InstanceID]);
            }
            $Value = [
                'address'    => $Account,
                'name'       => ($InstanceID === false) ? sprintf($this->Translate('Alarm panel %s'), $Account) : IPS_GetName($InstanceID),
                'Configured' => $this->Translate($Entry['Configured'] ? 'Yes' : 'No'),
                'Type'       => $Entry[Field::Type] ?? '',
                'Encrypted'  => isset($Entry[Field::Encrypted]) ? $this->Translate($Entry[Field::Encrypted] ? 'Yes' : 'No') : '',
                'ClientIP'   => $Entry[Field::ClientIP] ?? '',
                'LastSeen'   => isset($Entry['LastSeen']) ? date('Y-m-d H:i:s', (int) $Entry['LastSeen']) : '',
                'instanceID' => ($InstanceID === false) ? 0 : $InstanceID
            ];
            // Nur Konten aus der Kontenliste des Receivers werden verteilt, nur für sie lohnt eine Instanz.
            if ($Entry['Configured']) {
                $Value['create'] = [
                    'moduleID'      => GUID::AlarmPanel,
                    'configuration' => [self::PanelPropertyAccount => $Account],
                    'name'          => sprintf($this->Translate('Alarm panel %s'), $Account)
                ];
            }
            $Values[] = $Value;
        }
        // Übrige Instanzen: Konto weder eingerichtet noch gesehen, ohne Konto oder weitere Instanz zum selben Konto.
        foreach ($Instances as $InstanceID => $Account) {
            $Values[] = [
                'address'    => ($Account !== '') ? $Account : $this->Translate('(no account)'),
                'name'       => IPS_GetName($InstanceID),
                'Configured' => isset($Accounts[$Account]) ? $this->Translate($Accounts[$Account]['Configured'] ? 'Yes' : 'No') : $this->Translate('No'),
                'Type'       => '',
                'Encrypted'  => '',
                'ClientIP'   => '',
                'LastSeen'   => '',
                'instanceID' => $InstanceID
            ];
        }
        return $Values;
    }

    /**
     * Konten vom Receiver: eingerichtete und gesehene, je Konto mit `Configured` und den Angaben der letzten Meldung.
     *
     * @return array<string, array>
     */
    private function GetAccounts(): array
    {
        if (!$this->HasActiveParent()) {
            return [];
        }
        $Result = json_decode((string) $this->SendDataToParent(json_encode(['DataID' => GUID::ToReceiver, 'Function' => ReceiverFunction::GetAccounts])), true);
        if (!is_array($Result)) {
            return [];
        }
        $Accounts = [];
        foreach ($Result['Configured'] ?? [] as $Account) {
            $Accounts[(string) $Account] = ['Configured' => true];
        }
        foreach ($Result['Seen'] ?? [] as $Entry) {
            $Account = (string) ($Entry[Field::Account] ?? '');
            if ($Account === '') {
                continue;
            }
            unset($Entry['Known']);
            $Accounts[$Account] = $Entry + ['Configured' => isset($Accounts[$Account])];
        }
        ksort($Accounts, SORT_STRING);
        return $Accounts;
    }

    /**
     * Protokoll und Port des Sockets am Receiver für die Zusammenfassung.
     */
    private function GetReceiverSummary(): string
    {
        $Receiver = IPS_GetInstance($this->InstanceID)['ConnectionID'];
        if (($Receiver <= 0) || !IPS_InstanceExists($Receiver)) {
            return '';
        }
        $Socket = IPS_GetInstance($Receiver)['ConnectionID'];
        if (($Socket <= 0) || !IPS_InstanceExists($Socket)) {
            return '';
        }
        return match (IPS_GetInstance($Socket)['ModuleInfo']['ModuleID']) {
            GUID::UDPSocket    => 'UDP ' . IPS_GetProperty($Socket, 'BindPort'),
            GUID::ServerSocket => 'TCP ' . IPS_GetProperty($Socket, 'Port'),
            default            => ''
        };
    }

    /**
     * Alle Alarm Panels am selben Receiver, auch ohne Konto oder mit doppeltem Konto.
     *
     * @return array<int, string> Instanz-ID => Konto in Großbuchstaben ('' = kein Konto)
     */
    private function GetExistingInstances(): array
    {
        $Parent = IPS_GetInstance($this->InstanceID)['ConnectionID'];
        $Instances = [];
        foreach (IPS_GetInstanceListByModuleID(GUID::AlarmPanel) as $InstanceID) {
            if (IPS_GetInstance($InstanceID)['ConnectionID'] === $Parent) {
                $Instances[$InstanceID] = strtoupper(trim((string) IPS_GetProperty($InstanceID, self::PanelPropertyAccount)));
            }
        }
        return $Instances;
    }
}
