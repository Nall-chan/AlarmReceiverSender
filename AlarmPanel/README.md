[![SDK](https://img.shields.io/badge/Symcon-PHPModul-red.svg)](https://www.symcon.de/service/dokumentation/entwicklerbereich/sdk-tools/sdk-php/)
[![Module Version](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2FNall-chan%2FAlarmReceiverSender%2Frefs%2Fheads%2Fmaster%2Flibrary.json&query=%24.version&label=Modul%20Version&color=blue)](https://community.symcon.de/t/modul-sia-dc-09/145211)
[![Symcon Version](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2FNall-chan%2FAlarmReceiverSender%2Frefs%2Fheads%2Fmaster%2Flibrary.json&query=%24.compatibility.version&suffix=%3E&label=Symcon%20Version&color=green)](https://www.symcon.de/de/service/dokumentation/installation/migrationen/)  
[![License](https://img.shields.io/badge/License-Custom--NC--SA-green.svg)](#10-lizenz)
[![PayPal.Me](https://img.shields.io/badge/PayPal-Me-lightblue.svg)](#2-spenden)
[![Wunschliste](https://img.shields.io/badge/Wunschliste-Amazon-ff69fb.svg)](#2-spenden)  

# Alarmzentrale <!-- omit in toc -->

Zustand einer Alarmzentrale (eines Kontos) aus den Meldungen nach SIA DC-09 oder VdS 2465: Bereiche, Alarm, Sabotage, Störung, Zonen und letzte Meldung. Über VdS 2465 lassen sich zusätzlich Schaltausgänge des Geräts schalten.

## Inhaltsverzeichnis <!-- omit in toc -->

- [1. Funktionsumfang](#1-funktionsumfang)
- [2. Voraussetzungen](#2-voraussetzungen)
- [3. Software-Installation](#3-software-installation)
- [4. Einrichten der Instanzen in IP-Symcon](#4-einrichten-der-instanzen-in-ip-symcon)
- [5. Statusvariablen](#5-statusvariablen)
- [6. Visualisierung](#6-visualisierung)
  - [Kachel Visualisierung](#kachel-visualisierung)
  - [WebFront Visualisierung](#webfront-visualisierung)
- [7. PHP-Befehlsreferenz](#7-php-befehlsreferenz)
- [8. Aktionen](#8-aktionen)
- [9. Anhang](#9-anhang)
  - [1. Changelog](#1-changelog)
  - [2. Spenden](#2-spenden)
- [10. Lizenz](#10-lizenz)

## 1. Funktionsumfang

- Wertet die Meldungen eines Kontos aus, in den Formaten SIA-DCS (Codes aus zwei Buchstaben), ADM-CID (Contact ID) und VdS 2465 (Meldungsarten).
- Zeigt je Bereich, ob er unscharf, scharf oder intern scharf ist. Ohne Bereiche gibt es einen Gesamtzustand.
- Zeigt, ob ein Alarm, eine Sabotage, eine Störung, ein Netzausfall oder ein schwacher Akku ansteht, und die Art des letzten Alarms (Einbruch, Feuer, Wasser, Überfall, Sabotage, Technik).
- Zeigt je eingetragener Zone, ob sie ausgelöst ist.
- Zeigt die letzte Meldung mit Code, Klartext, Zone, Bereich und Zeit, die Rohmeldung und den Text, den die Alarmzentrale selbst mitsendet.
- Zeigt auf Wunsch die Verifikationsdaten der letzten Meldung, z. B. den Link zu einem Kamerabild.
- Startet auf Wunsch zu jedem Ereignis ein eigenes Skript, das alle Felder der Meldung samt Zusatzdaten erhält.
- Überwacht die Verbindung: Bleiben die Meldungen und Lebenszeichen der Alarmzentrale länger als eingestellt aus, wird die Verbindung als gestört angezeigt.
- Nur an einem VdS 2465 Empfänger: schaltet Schaltausgänge des Geräts (Fernschalten), fragt ihren Zustand ab und übernimmt den Zustand von Meldelinien, Schaltausgängen, Akku und Netz aus einem angehängten Blockstatus.

> [!IMPORTANT]
> Die Protokolle melden Ereignisse, keinen Zustand. Die Instanz leitet den Zustand aus den Ereignissen ab. Was die Alarmzentrale nicht meldet, kann die Instanz nicht anzeigen. Bis zur ersten passenden Meldung steht der Zustand eines Bereichs auf „Unbekannt“.

## 2. Voraussetzungen

- Symcon ab Version 9.0
- Eine Instanz [DC09 Empfänger](../DC09Receiver/README.md), in deren Kontenliste das Konto der Alarmzentrale steht, oder eine Instanz [VdS 2465 Empfänger](../VdS2465Receiver/README.md), in deren Geräteliste das Gerät steht.

## 3. Software-Installation

Dieses Modul ist Bestandteil der [Library Alarm Receiver & Sender (SIA DC-09 / VdS 2465)](../README.md#3-software-installation).

## 4. Einrichten der Instanzen in IP-Symcon

> [!TIP]
> Die Instanz am besten über den [Alarmzentralen Konfigurator](../AlarmPanelConfigurator/README.md) anlegen.

Unter „Instanz hinzufügen“ ist das Modul „Alarm Panel“ über den Schnellfilter zu finden. Weitere Informationen zum Hinzufügen von Instanzen in der [Dokumentation der Instanzen](https://www.symcon.de/service/dokumentation/konzepte/instanzen/#Instanz_hinzufügen).

![Instanz hinzufügen](../imgs/create.png)

![Konfiguration](imgs/config.png)

__Konfigurationsseite__:

| Eigenschaft                           | Name               | Typ     | Standardwert | Beschreibung |
| :------------------------------------ | :----------------- | :------ | :----------- | :----------- |
| Konto                                 | Account            | string  |              | Kontonummer der Alarmzentrale, 3 bis 16 Hex-Zeichen. Sie muss in der Kontenliste des Empfängers stehen. Am VdS 2465 Empfänger ist es die Identnummer bzw. der Identifikator des Geräts (bei VdS-SecurIP 12 Zeichen, mit führenden Nullen aufgefüllt). |
| Verbindung als gestört melden nach    | SupervisionTimeout | integer | 0            | Zeit in Minuten ohne Meldung, nach der die Variable `Verbindung` auf „Gestört“ geht. Jede Meldung zählt, auch die Lebenszeichen. `0` schaltet die Überwachung ab. |
| Bereiche                              | Areas              | string  | []           | Liste der Bereiche als JSON mit den Feldern `Number` (Nummer des Bereichs in der Alarmzentrale) und `Name`. |
| Zonen                                 | Zones              | string  | []           | Liste der Zonen als JSON mit den Feldern `Number` (Nummer der Zone bzw. Meldelinie), `Name` und `Type` (Art). |
| Ausgänge (nur VdS 2465)               | Outputs            | string  | []           | Liste der Schaltausgänge als JSON mit den Feldern `Number` (Nummer des Ausgangs im Gerät), `Name`, `Pulse` (Impuls) und `Interval` (Abstand der Zustandsabfrage in Sekunden), siehe [Schaltausgänge](#schaltausgänge-nur-vds-2465). |

__Experteneinstellungen__:

| Eigenschaft                           | Name                 | Typ     | Standardwert | Beschreibung |
| :------------------------------------ | :------------------- | :------ | :----------- | :----------- |
| Variable für Verifikationsdaten       | VerificationVariable | boolean | false        | Legt die Variable `Verifikationsdaten` an. Sie zeigt die Zusatzdaten `V` der letzten Meldung, z. B. den Link zu einem Kamerabild. Abschalten löscht die Variable. |
| Skript für die eigene Auswertung      | Script               | integer | 1            | Skript, das zu jedem Ereignis einer Meldung gestartet wird, siehe [Skript für die eigene Auswertung](#skript-für-die-eigene-auswertung). |

Art einer Zone (`Type`): `1` = Einbruch, `2` = Feuer, `3` = Wasser, `4` = Überfall, `5` = Sabotage, `6` = Technik. Die Art wird nur gebraucht, wenn die Alarmzentrale einen Alarm ohne nähere Angabe meldet (SIA-DCS `UA`, Contact ID `140`). Sonst ergibt sich die Art des Alarms aus dem Code.

- Jeder Bereich der Liste erhält eine Variable mit seinem Zustand. Ohne Bereiche, oder wenn die Alarmzentrale Scharf und Unscharf ohne Bereich meldet, gibt es die Variable `Zustand` für die ganze Alarmzentrale.
- Jede Zone der Liste erhält eine Variable, die anzeigt, ob die Zone ausgelöst ist. Zonen, die nicht in der Liste stehen, erscheinen nur in der letzten Meldung.
- Der Name aus der Liste wird nur beim Anlegen der Variable verwendet. Danach kann die Variable im Objektbaum frei umbenannt werden.
- Die Überwachungszeit etwas länger wählen als den Abstand der Lebenszeichen, den die Alarmzentrale sendet. Sendet die Alarmzentrale keine Lebenszeichen, bleibt die Überwachung abgeschaltet.

> [!WARNING]
> Wird ein Bereich, eine Zone oder ein Ausgang aus den Listen entfernt, wird die zugehörige Variable gelöscht.

Beispiel für das Setzen der Zonen per Skript:

```php
$Zones = [
    ['Number' => 1, 'Name' => 'Haustür', 'Type' => 1],
    ['Number' => 2, 'Name' => 'Rauchmelder Flur', 'Type' => 2]
];
IPS_SetProperty(12345, 'Zones', json_encode($Zones));
IPS_ApplyChanges(12345);
```

### Schaltausgänge (nur VdS 2465) <!-- omit in toc -->

Übertragungsgeräte nach VdS 2465 können Schaltausgänge haben, die sich von der Empfangsstelle schalten lassen (Fernschalten). Jeder Ausgang der Liste erhält eine schaltbare Variable. Voraussetzung ist ein [VdS 2465 Empfänger](../VdS2465Receiver/README.md) als übergeordnete Instanz und die Freigabe des Ausgangs im Gerät.

| Spalte           | Name     | Typ     | Standardwert | Beschreibung |
| :--------------- | :------- | :------ | :----------- | :----------- |
| Nummer           | Number   | integer | 1            | Nummer (Adresse) des Schaltausgangs im Gerät. |
| Name             | Name     | string  |              | Name der Variable beim Anlegen. |
| Impuls           | Pulse    | boolean | false        | Für Ausgänge, die im Gerät nach dem Einschalten von selbst wieder abfallen: Die Variable steht nach dem Schalten sofort wieder auf „Aus“, ihr Zustand wird nicht abgefragt. |
| Abfrage alle (s) | Interval | integer | 60           | Abstand in Sekunden, in dem der Zustand des Ausgangs beim Gerät abgefragt wird. `0` = nur nach dem Verbindungsaufbau. |

- Die Variable eines Ausgangs folgt erst, wenn das Gerät den Schaltbefehl quittiert hat. Lehnt das Gerät den Befehl ab oder antwortet es nicht, erscheint eine Fehlermeldung und die Variable bleibt unverändert.
- Ein Gerät meldet nicht unbedingt, wenn ein Ausgang direkt am Gerät geschaltet wird. Dafür gibt es die zyklische Abfrage je Ausgang. Jede Abfrage kann im Ereignisprotokoll des Geräts einen Eintrag erzeugen.
- Hängt das Gerät an seine Meldungen einen Blockstatus mit den Schaltausgängen an, übernimmt die Instanz den Zustand der Ausgänge auch daraus.
- Im bisherigen Protokollstand (nicht VdS-SecurIP) lassen sich nur die Ausgänge 1 bis 255 schalten.

Der Bereich „Testcenter“ im unteren Teil des Formulars zeigt alle Variablen der Instanz, dort lassen sich die Ausgänge direkt schalten.

Beispiel für das Setzen der Ausgänge per Skript:

```php
$Outputs = [
    ['Number' => 1, 'Name' => 'Außenlicht', 'Pulse' => false, 'Interval' => 60],
    ['Number' => 10, 'Name' => 'Türöffner', 'Pulse' => true, 'Interval' => 0]
];
IPS_SetProperty(12345, 'Outputs', json_encode($Outputs));
IPS_ApplyChanges(12345);
```

### Skript für die eigene Auswertung <!-- omit in toc -->

Eine Meldung kann nach der eigentlichen Nutzlast Zusatzdaten enthalten, jeweils mit einem Kennbuchstaben, z. B. `[Vhttps://…]` für Verifikationsdaten oder `[M0026B9E4268B]` für die MAC-Adresse. Welche Zusatzdaten eine Alarmzentrale sendet, hängt vom Hersteller ab. Die Instanz selbst wertet nur den Alarmtext (`I`) und auf Wunsch die Verifikationsdaten (`V`) aus.  

Für alles Weitere lässt sich in den Experteneinstellungen ein Skript eintragen. Es wird nach dem Auswerten der Meldung für jedes Ereignis einmal gestartet, die Statusvariablen haben dann schon den neuen Stand. Lebenszeichen starten das Skript nicht. Das Skript läuft unabhängig vom Empfang, die Quittung an die Alarmzentrale wartet nicht darauf.  

Das Skript erhält diese Felder in `$_IPS`:

| Feld            | Typ     | Beschreibung |
| :-------------- | :------ | :----------- |
| SENDER          | string  | Immer `DC09`. |
| INSTANCE        | integer | ID der Instanz, die das Skript gestartet hat. |
| ACCOUNT         | string  | Kontonummer. |
| FORMAT          | string  | `SIA-DCS`, `ADM-CID` oder `VDS`. |
| CODE            | string  | Code des Ereignisses, z. B. `BA` oder `130`. VdS 2465: Meldungsart ohne das Kennzeichen der Rückstellung als zwei Hex-Zeichen, z. B. `22` für Einbruch. |
| QUALIFIER       | string  | Kennzeichen. Contact ID: `1` neues Ereignis oder Unscharf, `3` Rückstellung oder Scharf, `6` Zustand besteht weiterhin. SIA-DCS: `N` neues Ereignis, `O` nachgemeldetes Ereignis. VdS 2465: `N` neues Ereignis, `R` Rückstellung. |
| AREA            | integer | Bereich, `0` wenn die Meldung keinen nennt. |
| ZONE            | integer | Zone, `0` wenn die Meldung keine nennt. |
| TEXT            | string  | Klartext zum Code, wie in der Variable `Letzte Meldung`. |
| PANEL_TEXT      | string  | Text, den die Alarmzentrale selbst mitsendet. |
| TIMESTAMP       | integer | Zeitstempel der Meldung, ohne Zeitstempel die Zeit des Empfangs. |
| DATA            | string  | Nutzlast der Meldung, z. B. `1130 00 004`. |
| ENCRYPTED       | boolean | Die Meldung war verschlüsselt. |
| CLIENT_IP       | string  | Adresse des Absenders. |
| VERIFICATION    | string  | Zusatzdaten `V`, leer wenn nicht enthalten. |
| EXTENDED_DATA   | string  | Alle Zusatzdaten als JSON-Objekt, Kennbuchstabe => Wert, z. B. `{"V":"https://…","M":"0026B9E4268B"}`. Ohne Zusatzdaten `{}`. VdS 2465: weitere Angaben der Meldung mit ihrem Namen, z. B. `Device`, `AddressExtension` und `MessageType`. |

Beispiel: Link aus den Verifikationsdaten bei einem Einbruchalarm in eine eigene Variable schreiben.

```php
<?php
if ($_IPS['SENDER'] != 'DC09') {
    return;
}
$Extended = json_decode($_IPS['EXTENDED_DATA'], true);
if (($_IPS['CODE'] == 'BA') && isset($Extended['V'])) {
    SetValueString(12345, $Extended['V']);
}
```

> [!NOTE]
> Zusatzdaten mit einem Schlüssel (`K`) gibt der Empfänger nicht weiter, sie fehlen deshalb auch im Skript.

### Diagnosedaten <!-- omit in toc -->

Im unteren Bereich des Formulars lädt der Button „Diagnosedaten herunterladen“ eine JSON-Datei herunter. Sie hilft bei der Fehlersuche, zum Beispiel wenn Bereiche oder Zonen nicht wie erwartet zugeordnet werden.  

Die Datei enthält:  

* die Konfiguration (Konto, Bereiche, Zonen, Ausgänge, Überwachungszeit) und die Werte der Statusvariablen  
* die letzten 50 Meldungen mit Rohdaten, Code, Kennzeichen, Bereich, Zone, dem Text der Alarmzentrale, der erkannten Wirkung und den danach anstehenden Ereignissen  
* Anzahl und Zeitpunkt der Lebenszeichen  

Die Daten liegen nur im Arbeitsspeicher und beginnen nach einem Neustart von Symcon neu.  

> [!NOTE]
> Die Datei enthält die Kontonummer, die Namen der Bereiche und Zonen und die Meldetexte der Alarmzentrale. Vor dem Weitergeben prüfen, ob das gewünscht ist.

## 5. Statusvariablen

| Ident         | Name                          | Typ     | Beschreibung |
| :------------ | :---------------------------- | :------ | :----------- |
| STATE         | Zustand                       | integer | Zustand der ganzen Alarmzentrale: `0` Unbekannt, `1` Unscharf, `2` Scharf, `3` Intern scharf. Wird angelegt, solange keine Bereiche eingetragen sind, und bleibt danach bestehen. |
| AREA_*n*      | Bereich *n* bzw. Name         | integer | Zustand des Bereichs, Werte wie bei `Zustand`. |
| ALARM         | Alarm                         | boolean | Mindestens ein Alarm steht an. |
| ALARM_TYPE    | Art des letzten Alarms        | integer | `0` Keiner, `1` Einbruch, `2` Feuer, `3` Wasser, `4` Überfall, `5` Sabotage, `6` Technik. |
| TAMPER        | Sabotage                      | boolean | Mindestens eine Sabotage steht an. |
| TROUBLE       | Störung                       | boolean | Mindestens eine Störung steht an. |
| AC_LOSS       | Netzausfall                   | boolean | Die Alarmzentrale meldet den Ausfall der Netzspannung. |
| LOW_BATTERY   | Akku schwach                  | boolean | Die Alarmzentrale meldet einen schwachen Akku. |
| ZONE_*n*      | Zone *n* bzw. Name            | boolean | Ruhe oder Ausgelöst: Ein Alarm, eine Sabotage oder eine Störung dieser Zone steht an. |
| OUTPUT_*n*    | Ausgang *n* bzw. Name         | boolean | Schaltausgang des Geräts, schaltbar (nur VdS 2465). |
| LAST_CODE     | Code der letzten Meldung      | string  | SIA-DCS-Code (z. B. `BA`) oder Contact-ID-Code (z. B. `130`). |
| LAST_TEXT     | Letzte Meldung                | string  | Klartext zum Code, z. B. „Einbruchalarm“. |
| LAST_ZONE     | Zone der letzten Meldung      | integer | |
| LAST_AREA     | Bereich der letzten Meldung   | integer | `0`, wenn die Meldung keinen Bereich nennt. |
| LAST_TIME     | Zeit der letzten Meldung      | integer | Zeitstempel. |
| RAW           | Rohmeldung                    | string  | Nutzlast der letzten Meldung, z. B. `1130 00 004`. |
| PANEL_TEXT    | Text der Alarmzentrale        | string  | Text, den die Alarmzentrale selbst zur letzten Meldung mitsendet, z. B. der Meldetext einer Meldelinie. Leer, wenn die Meldung keinen Text enthält. |
| VERIFICATION  | Verifikationsdaten            | string  | Zusatzdaten `V` der letzten Meldung, z. B. der Link zu einem Kamerabild. Leer, wenn die Meldung keine enthält. Nur vorhanden, wenn in den Experteneinstellungen eingeschaltet. |
| CONNECTION    | Verbindung                    | boolean | Verbunden oder Gestört, siehe Überwachungszeit. |

So entsteht der Zustand:

- Ein Alarm steht an, bis die Alarmzentrale seine Rückstellung meldet, der Bereich unscharf geschaltet wird oder die Alarmzentrale den Abbruch des Alarms meldet. Manche Alarme kennen im Protokoll keine Rückstellung, sie enden erst mit dem Unscharfschalten.
- Sabotage, Störung, Netzausfall und schwacher Akku enden nur durch die Rückstellung, die die Alarmzentrale meldet.
- Meldungen, die keinen Zustand ändern (z. B. Testmeldung, Uhrzeit geändert, Zone gesperrt), erscheinen nur in der letzten Meldung.
- Codes, die die Library nicht kennt, erscheinen in der letzten Meldung ohne Klartext, außer die Alarmzentrale sendet selbst einen Text mit (SIA-DCS und VdS 2465).

Besonderheiten bei VdS 2465:

- Scharf und Unscharf kommen von einer Meldelinie. Neben dem Zustand wird deshalb auch die Zone dieser Meldelinie gesetzt und zurückgesetzt.
- Störungen verschiedener Art ohne eigene Adresse stehen einzeln an, z. B. die Störungen von Übertragungsweg 1 und 2. `Störung` endet erst, wenn alle zurückgestellt sind.
- Sendet das Gerät einen Blockstatus mit, setzt er die Zonen auf den Stand der Meldelinien und, in der erweiterten Form, die Ausgänge sowie `Akku schwach` und `Netzausfall`. Diese Angaben gelten in beide Richtungen, auch wenn dazu keine eigene Meldung kam.

## 6. Visualisierung

### Kachel Visualisierung

![Kachel](imgs/tile_list.png)

### WebFront Visualisierung

Die Symbole der Variablen sind Font-Awesome-Symbole. Das WebFront zeigt sie nicht an.

![WebFront](imgs/webfront.png)

## 7. PHP-Befehlsreferenz

```php
bool ALARMPANEL_SwitchOutput(int $InstanzID, int $Number, bool $State);
```

Schaltet einen Schaltausgang des Geräts (nur an einem VdS 2465 Empfänger).  
`$Number` ist die Nummer des Ausgangs aus der Liste der Ausgänge, `$State` `true` für Ein und `false` für Aus.  
Die Funktion wartet bis zu 10 Sekunden auf die Quittung des Geräts und liefert `true`, wenn das Gerät den Befehl quittiert hat. Sonst liefert sie `false` und eine Fehlermeldung, z. B. wenn das Gerät nicht verbunden ist oder den Befehl ablehnt.  

```php
ALARMPANEL_SwitchOutput(12345, 1, true);
```

```php
bool ALARMPANEL_RequestOutputState(int $InstanzID, int $Number);
```

Fragt den Zustand eines Schaltausgangs beim Gerät ab (nur an einem VdS 2465 Empfänger).  
`$Number` ist die Nummer des Ausgangs aus der Liste der Ausgänge. Ausgänge mit Impuls lassen sich nicht abfragen.  
`true` bedeutet, dass die Abfrage gesendet wurde. Die Variable des Ausgangs folgt, sobald das Gerät antwortet.  

```php
bool ALARMPANEL_RequestOutputStates(int $InstanzID);
```

Fragt den Zustand aller Schaltausgänge der Liste ab, ohne die Ausgänge mit Impuls.  
`true` bedeutet, dass die Abfragen gesendet wurden.  

```php
string ALARMPANEL_GetDiagnostics(int $InstanzID);
```

Liefert die Diagnosedaten der Instanz (siehe [Diagnosedaten](#diagnosedaten)) als Data-URL (`data:application/json;base64,…`).  
Die Funktion ist für den Button „Diagnosedaten herunterladen“ im Formular gedacht.  

## 8. Aktionen

**Grundsätzlich können alle bedienbaren Statusvariablen als Ziel einer [`Aktion`](https://www.symcon.de/service/dokumentation/konzepte/automationen/ablaufplaene/aktionen/) mit `Auf Wert schalten` angesteuert werden, so dass hier keine speziellen Aktionen benutzt werden müssen.**

Bedienbar sind nur die Variablen der Schaltausgänge.

| Aktion                          | Beschreibung |
| :------------------------------ | :----------- |
| Zustand eines Ausgangs abfragen | Fragt den Zustand eines Schaltausgangs beim Gerät ab. Zur Auswahl stehen die Ausgänge der Instanz und „Alle Ausgänge“. |

## 9. Anhang

### 1. Changelog

[Changelog der Library](../README.md#2-changelog)

### 2. Spenden

Schenkungen als Unterstützung für den Autor werden hier akzeptiert:  

PayPal:  
[![PayPal.Me](https://img.shields.io/badge/PayPal-Me-lightblue.svg)](https://paypal.me/Nall4chan)  

Wunschliste:  
[![Wunschliste](https://img.shields.io/badge/Wunschliste-Amazon-ff69fb.svg)](https://www.amazon.de/hz/wishlist/ls/YU4AI9AQT9F?ref_=wl_share)  

## 10. Lizenz

[Custom NC-SA](../LICENSE)
