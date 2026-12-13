<?php

declare(strict_types=1);

include_once __DIR__ . '/stubs/Validator.php';

class LibraryTest extends TestCaseSymconValidation
{
    public function testValidateLibrary(): void
    {
        $this->validateLibrary(__DIR__ . '/..');
    }

    /**
     * Instanz-Funktionen dürfen nicht wie eine PHP-Funktion heißen (Symcon legt Präfix_Methode global an).
     */
    public function testInstanceFunctionsDoNotCollideWithPhp(): void
    {
        $Internal = get_defined_functions()['internal'];
        $Modules = ['DC09Receiver' => 'DC09', 'AlarmPanel' => 'ALARMPANEL', 'AlarmPanelConfigurator' => 'ALARMPANEL', 'DC09Sender' => 'DC09', 'VdS2465Receiver' => 'VDS', 'VdS2465Sender' => 'VDS'];
        foreach ($Modules as $Module => $Prefix) {
            $this->assertSame($Prefix, json_decode(file_get_contents(__DIR__ . '/../' . $Module . '/module.json'), true)['prefix']);
            $Source = file_get_contents(__DIR__ . '/../' . $Module . '/module.php');
            preg_match_all('/public function (\w+)\(/', $Source, $Matches);
            $this->assertNotEmpty($Matches[1]);
            foreach ($Matches[1] as $Method) {
                $this->assertNotContains(strtolower($Prefix . '_' . $Method), $Internal, $Method);
            }
        }
    }
}
