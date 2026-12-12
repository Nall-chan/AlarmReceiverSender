<?php

declare(strict_types=1);

/**
 * Test-Kind des DC09 Receivers: merkt sich die verteilten Meldungen und stellt Anfragen an den Receiver.
 */
class TestChild extends IPSModuleStrict
{
    /** @var array[] Empfangene Meldungen */
    public array $Received = [];

    public function ReceiveData(string $JSONString): string
    {
        $this->Received[] = json_decode($JSONString, true);
        return '';
    }

    public function Ask(string $Function): string
    {
        return $this->SendDataToParent(json_encode(['DataID' => '{834D903F-8E61-405B-A560-63442588F3B4}', 'Function' => $Function]));
    }
}
