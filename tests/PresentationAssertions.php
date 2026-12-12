<?php

declare(strict_types=1);

/**
 * Prüft die Darstellungen der Statusvariablen einer Instanz gegen die Parameterlisten in presentations.json.
 * Die Listen stammen aus IPS_GetPresentation (Symcon 9.1).
 */
trait PresentationAssertions
{
    /**
     * Jede Variable nutzt nur Parameter, die ihre Darstellung für den Variablentyp kennt, mit dem richtigen Typ.
     *
     * @return string[] Idents der geprüften Variablen
     */
    private function assertPresentationParameters(int $InstanceID): array
    {
        $Known = json_decode(file_get_contents(__DIR__ . '/presentations.json'), true);
        $Checked = [];
        foreach (IPS_GetChildrenIDs($InstanceID) as $VariableID) {
            $Ident = IPS_GetObject($VariableID)['ObjectIdent'];
            $Type = IPS_GetVariable($VariableID)['VariableType'];
            $Presentation = IPS_GetVariablePresentation($VariableID);
            $this->assertArrayHasKey('PRESENTATION', $Presentation, $Ident);
            $this->assertArrayHasKey($Presentation['PRESENTATION'], $Known, $Ident);
            $Definition = $Known[$Presentation['PRESENTATION']];
            $this->assertContains($Type, $Definition['variableType'], $Ident);
            $Parameters = $Definition['presentationParameters'];
            foreach ($Definition['groups'] as $Group) {
                if (in_array($Type, $Group['variableType'], true)) {
                    $Parameters += $Group['presentationParameters'];
                    break;
                }
            }
            unset($Presentation['PRESENTATION']);
            foreach ($Presentation as $Name => $Value) {
                $this->assertArrayHasKey($Name, $Parameters, $Ident . ': ' . $Name);
                $Expected = $Parameters[$Name]['type'];
                if ($Expected === 'variableType') {
                    $Expected = $Type;
                }
                $Actual = match (true) {
                    is_bool($Value)   => VARIABLETYPE_BOOLEAN,
                    is_int($Value)    => VARIABLETYPE_INTEGER,
                    is_float($Value)  => VARIABLETYPE_FLOAT,
                    is_string($Value) => VARIABLETYPE_STRING,
                    default           => -1
                };
                $this->assertSame($Expected, $Actual, $Ident . ': ' . $Name);
                if (isset($Parameters[$Name]['values'])) {
                    $this->assertContains($Value, $Parameters[$Name]['values'], $Ident . ': ' . $Name);
                }
                if (in_array($Name, ['OPTIONS', 'INTERVALS'], true)) {
                    $this->assertIsArray(json_decode($Value, true), $Ident . ': ' . $Name);
                }
            }
            $Checked[] = $Ident;
        }
        return $Checked;
    }
}
