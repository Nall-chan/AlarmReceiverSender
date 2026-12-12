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
        foreach (['DC09Receiver', 'DC09AlarmPanel', 'DC09Configurator', 'DC09Sender'] as $Module) {
            $Source = file_get_contents(__DIR__ . '/../' . $Module . '/module.php');
            preg_match_all('/public function (\w+)\(/', $Source, $Matches);
            $this->assertNotEmpty($Matches[1]);
            foreach ($Matches[1] as $Method) {
                $this->assertNotContains(strtolower('DC09_' . $Method), $Internal, $Method);
            }
        }
    }
}
