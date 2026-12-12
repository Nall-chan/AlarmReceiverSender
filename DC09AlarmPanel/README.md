[![SDK](https://img.shields.io/badge/Symcon-PHPModul-red.svg)](https://www.symcon.de/service/dokumentation/entwicklerbereich/sdk-tools/sdk-php/)
[![Module Version](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2FNall-chan%2FSIADC09%2Frefs%2Fheads%2Fmaster%2Flibrary.json&query=%24.version&label=Modul%20Version&color=blue)](https://community.symcon.de/t/modul-sia-dc-09/145211)
[![Symcon Version](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2FNall-chan%2FSIADC09%2Frefs%2Fheads%2Fmaster%2Flibrary.json&query=%24.compatibility.version&suffix=%3E&label=Symcon%20Version&color=green)](https://www.symcon.de/de/service/dokumentation/installation/migrationen/)  
[![License](https://img.shields.io/badge/License-Custom--NC--SA-green.svg)](#10-lizenz)
[![PayPal.Me](https://img.shields.io/badge/PayPal-Me-lightblue.svg)](#2-spenden)
[![Wunschliste](https://img.shields.io/badge/Wunschliste-Amazon-ff69fb.svg)](#2-spenden)  

# DC09 Alarmzentrale <!-- omit in toc -->

Zustand einer Alarmzentrale (eines Kontos) aus den Meldungen nach SIA DC-09: Bereiche, Alarm, Sabotage, Störung, Zonen und letzte Meldung.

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

- Wertet die Meldungen eines Kontos aus, in den Formaten SIA-DCS (Codes aus zwei Buchstaben) und ADM-CID (Contact ID).
- Zeigt je Bereich, ob er unscharf, scharf oder intern scharf ist. Ohne Bereiche gibt es einen Gesamtzustand.
- Zeigt, ob ein Alarm, eine Sabotage, eine Störung, ein Netzausfall oder ein schwacher Akku ansteht, und die Art des letzten Alarms (Einbruch, Feuer, Wasser, Überfall, Sabotage, Technik).
- Zeigt je eingetragener Zone, ob sie ausgelöst ist.
- Zeigt die letzte Meldung mit Code, Klartext, Zone, Bereich und Zeit, die Rohmeldung und den Text, den die Alarmzentrale selbst mitsendet.
- Überwacht die Verbindung: Bleiben die Meldungen und Lebenszeichen der Alarmzentrale länger als eingestellt aus, wird die Verbindung als gestört angezeigt.

> [!IMPORTANT]
> SIA DC-09 meldet Ereignisse, keinen Zustand. Die Instanz leitet den Zustand aus den Ereignissen ab. Was die Alarmzentrale nicht meldet, kann die Instanz nicht anzeigen. Bis zur ersten passenden Meldung steht der Zustand eines Bereichs auf „Unbekannt“.

## 2. Voraussetzungen

- Symcon ab Version 9.0
- Eine Instanz [DC09 Empfänger](../DC09Receiver/README.md), in deren Kontenliste das Konto der Alarmzentrale steht.

## 3. Software-Installation

Dieses Modul ist Bestandteil der [SIA DC-09 Library](../README.md#3-software-installation).

## 4. Einrichten der Instanzen in IP-Symcon

> [!TIP]
> Die Instanz am besten über den [DC09 Konfigurator](../DC09Configurator/README.md) anlegen.

Unter „Instanz hinzufügen“ ist das Modul „DC09 Alarm Panel“ unter dem Hersteller „SIA“ oder über den Schnellfilter zu finden. Weitere Informationen zum Hinzufügen von Instanzen in der [Dokumentation der Instanzen](https://www.symcon.de/service/dokumentation/konzepte/instanzen/#Instanz_hinzufügen).

![Konfiguration](imgs/config.png)

__Konfigurationsseite__:

| Eigenschaft                           | Name               | Typ     | Standardwert | Beschreibung |
| :------------------------------------ | :----------------- | :------ | :----------- | :----------- |
| Konto                                 | Account            | string  |              | Kontonummer der Alarmzentrale, 3 bis 16 Hex-Zeichen. Sie muss in der Kontenliste des Empfängers stehen. |
| Verbindung als gestört melden nach    | SupervisionTimeout | integer | 0            | Zeit in Minuten ohne Meldung, nach der die Variable `Verbindung` auf „Gestört“ geht. Jede Meldung zählt, auch die Lebenszeichen. `0` schaltet die Überwachung ab. |
| Bereiche                              | Areas              | string  | []           | Liste der Bereiche als JSON mit den Feldern `Number` (Nummer des Bereichs in der Alarmzentrale) und `Name`. |
| Zonen                                 | Zones              | string  | []           | Liste der Zonen als JSON mit den Feldern `Number` (Nummer der Zone bzw. Meldelinie), `Name` und `Type` (Art). |

Art einer Zone (`Type`): `1` = Einbruch, `2` = Feuer, `3` = Wasser, `4` = Überfall, `5` = Sabotage, `6` = Technik. Die Art wird nur gebraucht, wenn die Alarmzentrale einen Alarm ohne nähere Angabe meldet (SIA-DCS `UA`, Contact ID `140`). Sonst ergibt sich die Art des Alarms aus dem Code.

- Jeder Bereich der Liste erhält eine Variable mit seinem Zustand. Ohne Bereiche, oder wenn die Alarmzentrale Scharf und Unscharf ohne Bereich meldet, gibt es die Variable `Zustand` für die ganze Alarmzentrale.
- Jede Zone der Liste erhält eine Variable, die anzeigt, ob die Zone ausgelöst ist. Zonen, die nicht in der Liste stehen, erscheinen nur in der letzten Meldung.
- Der Name aus der Liste wird nur beim Anlegen der Variable verwendet. Danach kann die Variable im Objektbaum frei umbenannt werden.
- Die Überwachungszeit etwas länger wählen als den Abstand der Lebenszeichen, den die Alarmzentrale sendet. Sendet die Alarmzentrale keine Lebenszeichen, bleibt die Überwachung abgeschaltet.

> [!WARNING]
> Wird ein Bereich oder eine Zone aus den Listen entfernt, wird die zugehörige Variable gelöscht.

Beispiel für das Setzen der Zonen per Skript:

```php
$Zones = [
    ['Number' => 1, 'Name' => 'Haustür', 'Type' => 1],
    ['Number' => 2, 'Name' => 'Rauchmelder Flur', 'Type' => 2]
];
IPS_SetProperty(12345, 'Zones', json_encode($Zones));
IPS_ApplyChanges(12345);
```

### Diagnosedaten <!-- omit in toc -->

Im unteren Bereich des Formulars lädt der Button „Diagnosedaten herunterladen“ eine JSON-Datei herunter. Sie hilft bei der Fehlersuche, zum Beispiel wenn Bereiche oder Zonen nicht wie erwartet zugeordnet werden.  

Die Datei enthält:  

* die Konfiguration (Konto, Bereiche, Zonen, Überwachungszeit) und die Werte der Statusvariablen  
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
| LAST_CODE     | Code der letzten Meldung      | string  | SIA-DCS-Code (z. B. `BA`) oder Contact-ID-Code (z. B. `130`). |
| LAST_TEXT     | Letzte Meldung                | string  | Klartext zum Code, z. B. „Einbruchalarm“. |
| LAST_ZONE     | Zone der letzten Meldung      | integer | |
| LAST_AREA     | Bereich der letzten Meldung   | integer | `0`, wenn die Meldung keinen Bereich nennt. |
| LAST_TIME     | Zeit der letzten Meldung      | integer | Zeitstempel. |
| RAW           | Rohmeldung                    | string  | Nutzlast der letzten Meldung, z. B. `1130 00 004`. |
| PANEL_TEXT    | Text der Alarmzentrale        | string  | Text, den die Alarmzentrale selbst zur letzten Meldung mitsendet, z. B. der Meldetext einer Meldelinie. Leer, wenn die Meldung keinen Text enthält. |
| CONNECTION    | Verbindung                    | boolean | Verbunden oder Gestört, siehe Überwachungszeit. |

So entsteht der Zustand:

- Ein Alarm steht an, bis die Alarmzentrale seine Rückstellung meldet, der Bereich unscharf geschaltet wird oder die Alarmzentrale den Abbruch des Alarms meldet. Manche Alarme kennen im Protokoll keine Rückstellung, sie enden erst mit dem Unscharfschalten.
- Sabotage, Störung, Netzausfall und schwacher Akku enden nur durch die Rückstellung, die die Alarmzentrale meldet.
- Meldungen, die keinen Zustand ändern (z. B. Testmeldung, Uhrzeit geändert, Zone gesperrt), erscheinen nur in der letzten Meldung.
- Codes, die die Library nicht kennt, erscheinen in der letzten Meldung ohne Klartext, außer die Alarmzentrale sendet selbst einen Text mit (nur SIA-DCS).

## 6. Visualisierung

### Kachel Visualisierung

![Kachel](imgs/tile_list.png)

### WebFront Visualisierung

Die Symbole der Variablen sind Font-Awesome-Symbole. Das WebFront zeigt sie nicht an.

![WebFront](imgs/webfront.png)

## 7. PHP-Befehlsreferenz

```php
string DC09_GetDiagnostics(int $InstanzID);
```

Liefert die Diagnosedaten der Instanz (siehe [Diagnosedaten](#diagnosedaten)) als Data-URL (`data:application/json;base64,…`).  
Die Funktion ist für den Button „Diagnosedaten herunterladen“ im Formular gedacht.  

## 8. Aktionen

**Grundsätzlich können alle bedienbaren Statusvariablen als Ziel einer [`Aktion`](https://www.symcon.de/service/dokumentation/konzepte/automationen/ablaufplaene/aktionen/) mit `Auf Wert schalten` angesteuert werden, so dass hier keine speziellen Aktionen benutzt werden müssen.**

Die Statusvariablen dieses Moduls sind nicht bedienbar, es gibt keine eigenen Aktionen.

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
