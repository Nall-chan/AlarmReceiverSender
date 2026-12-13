[![SDK](https://img.shields.io/badge/Symcon-PHPModul-red.svg)](https://www.symcon.de/service/dokumentation/entwicklerbereich/sdk-tools/sdk-php/)
[![Module Version](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2FNall-chan%2FAlarmReceiverSender%2Frefs%2Fheads%2Fmaster%2Flibrary.json&query=%24.version&label=Modul%20Version&color=blue)](https://community.symcon.de/t/modul-sia-dc-09/145211)
[![Symcon Version](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2FNall-chan%2FAlarmReceiverSender%2Frefs%2Fheads%2Fmaster%2Flibrary.json&query=%24.compatibility.version&suffix=%3E&label=Symcon%20Version&color=green)](https://www.symcon.de/de/service/dokumentation/installation/migrationen/)  
[![License](https://img.shields.io/badge/License-Custom--NC--SA-green.svg)](#10-lizenz)
[![PayPal.Me](https://img.shields.io/badge/PayPal-Me-lightblue.svg)](#2-spenden)
[![Wunschliste](https://img.shields.io/badge/Wunschliste-Amazon-ff69fb.svg)](#2-spenden)  

# VdS 2465 Sender <!-- omit in toc -->

Sendet Meldungen nach VdS 2465 über TCP/IP aus Symcon an eine Empfangsstelle, auf Befehl oder wenn sich eine Variable ändert.

## Inhaltsverzeichnis <!-- omit in toc -->

- [1. Funktionsumfang](#1-funktionsumfang)
- [2. Voraussetzungen](#2-voraussetzungen)
- [3. Software-Installation](#3-software-installation)
- [4. Einrichten der Instanzen in IP-Symcon](#4-einrichten-der-instanzen-in-ip-symcon)
  - [Lebenszeichen und zyklische Testmeldung](#lebenszeichen-und-zyklische-testmeldung)
  - [Auslöser](#auslöser)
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

- Sendet Meldungen nach VdS 2465 über TCP/IP an eine Empfangsstelle, unverschlüsselt oder AES-verschlüsselt (128 Bit, mit Schlüsselnummer).
- Arbeitet mit einer bedarfsgesteuerten Verbindung: Für jede Meldung wird eine eigene Verbindung aufgebaut und nach der Quittung wieder geschlossen. Es bleibt keine Verbindung zur Empfangsstelle stehen.
- Wartet auf die Quittung der Empfangsstelle und wiederholt die Meldung, wenn sie ausbleibt. Meldungen werden nacheinander gesendet, die nächste erst nach der Quittung der vorherigen.
- Sendet auf Wunsch regelmäßig ein Lebenszeichen und eine zyklische Testmeldung.
- Sendet Meldungen per Aktion, per PHP-Befehl oder selbsttätig, wenn eine Variable aus der Liste der Auslöser einen bestimmten Wert annimmt oder verlässt.

> [!WARNING]
> **Dieses Modul ist keine zertifizierte Alarmübertragung nach EN 50136 und kein anerkanntes Übertragungsgerät. Es ersetzt keine Aufschaltung auf eine Notruf- und Serviceleitstelle. Nicht einsetzen, wo eine zertifizierte Übertragung verlangt wird (z. B. von der Versicherung).**

> [!NOTE]
> Das Verfahren VdS-SecurIP und stehende Verbindungen werden nicht unterstützt, ebenso keine Ersatzwege.

> [!NOTE]
> Wartende Meldungen liegen nur im Arbeitsspeicher. Ein Neustart von Symcon oder das Übernehmen geänderter Einstellungen verwirft sie. Es warten höchstens 100 Meldungen; kommt eine weitere dazu, wird die älteste verworfen.

## 2. Voraussetzungen

- Symcon ab Version 9.0
- Eine Empfangsstelle für VdS 2465 über TCP/IP, die bedarfsgesteuerte Verbindungen annimmt, z. B. der [VdS 2465 Empfänger](../VdS2465Receiver/README.md) einer anderen Symcon-Installation.

## 3. Software-Installation

Dieses Modul ist Bestandteil der [Library Alarm Receiver & Sender (SIA DC-09 / VdS 2465)](../README.md#3-software-installation).

## 4. Einrichten der Instanzen in IP-Symcon

Unter „Instanz hinzufügen“ ist das Modul „VdS 2465 Sender“ unter dem Hersteller „VdS“ oder über den Schnellfilter zu finden. Weitere Informationen zum Hinzufügen von Instanzen in der [Dokumentation der Instanzen](https://www.symcon.de/service/dokumentation/konzepte/instanzen/#Instanz_hinzufügen).

![Instanz hinzufügen](../imgs/create_vds.png)

Die Instanz braucht keine übergeordnete Instanz. Adresse und Port der Empfangsstelle werden direkt in der Instanz eingetragen.

![Konfiguration](imgs/config.png)

__Konfigurationsseite__:

| Eigenschaft | Name | Typ | Standardwert | Beschreibung |
| :--- | :--- | :--- | :--- | :--- |
| Adresse des Empfängers | `Host` | string | | IP-Adresse oder Hostname der Empfangsstelle |
| Port | `Port` | integer | `0` | Port der Empfangsstelle (1 bis 65535) |
| Identnummer | `Account` | string | | Identnummer, unter der die Empfangsstelle die Meldungen erwartet (1 bis 12 Ziffern) |
| Schlüsselnummer | `KeyNumber` | integer | `0` | `0` = unverschlüsselt, sonst die Nummer, unter der die Empfangsstelle den Schlüssel führt |
| AES-Schlüssel (hexadezimal) | `Key` | string | | 32 Hex-Zeichen (AES-128); nur zusammen mit einer Schlüsselnummer größer 0 |
| Auf Quittung warten | `Timeout` | integer | `20` | Zeit in Sekunden für Verbindungsaufbau und Quittung, danach wird die Meldung wiederholt |
| Wiederholungen | `Retries` | integer | `3` | Anzahl der Wiederholungen ohne Quittung, bevor die Übertragung als gestört gilt |
| Lebenszeichen alle | `SupervisionInterval` | integer | `0` | Abstand der Lebenszeichen in Sekunden, `0` = keine |
| Auslöser | `Triggers` | string | `[]` | Liste der Variablen und Werte, die eine Meldung senden (JSON), siehe [Auslöser](#auslöser) |
| Zyklische Testmeldung alle | `TestInterval` | integer | `0` | Experteneinstellung: Abstand der zyklischen Testmeldung in Minuten (0 bis 1440, also höchstens 24 Stunden), `0` = keine |
| Startzeit | `TestStart` | string | `{"hour":0,"minute":0,"second":0}` | Experteneinstellung: Uhrzeit, ab der der Abstand der zyklischen Testmeldung zählt (JSON mit `hour`, `minute`, `second`) |

Beispiel:

```php
IPS_SetProperty(12345, 'Host', '192.168.1.20');
IPS_SetProperty(12345, 'Port', 3948);
IPS_SetProperty(12345, 'Account', '123456');
IPS_ApplyChanges(12345);
```

Identnummer, Schlüsselnummer und Schlüssel müssen mit den Angaben in der Empfangsstelle übereinstimmen.

Nach dem Verbinden beginnt die Empfangsstelle den Dialog und fragt den Sender ab; erst auf diese Abfrage geht die Meldung raus. Wie schnell eine Meldung ankommt, hängt deshalb auch von der Empfangsstelle ab. Mit jeder Meldung teilt der Sender mit, dass er die Verbindung danach nicht mehr braucht, und schließt sie nach der Quittung.

Bleibt die Quittung aus, wird die Meldung über eine neue Verbindung wiederholt. Nach der letzten Wiederholung steht die Variable „Übertragung“ auf „Gestört“, im Meldungsfenster erscheint ein Fehler, und die Meldung wird nach einer Pause von 60 Sekunden erneut gesendet. Das wiederholt sich, bis die Empfangsstelle quittiert. Beantwortet die Empfangsstelle eine Meldung mit einem Fehler statt mit der Quittung, wird die Meldung verworfen und im Meldungsfenster als Fehler gemeldet.

Zu jeder Meldung sendet der Sender Datum und Uhrzeit, die Identnummer und, wenn angegeben, den Text.

### Lebenszeichen und zyklische Testmeldung

Weil keine Verbindung stehen bleibt, erkennt die Empfangsstelle einen Ausfall des Senders nur daran, dass er sich nicht mehr meldet. Dafür gibt es zwei Wege:

- Das **Lebenszeichen** ist eine Verbindung ohne Meldung: Der Sender nennt nur Uhrzeit und Identnummer und baut die Verbindung wieder ab. Der [VdS 2465 Empfänger](../VdS2465Receiver/README.md) dieser Library wertet das als Lebenszeichen, die [Alarmzentrale](../AlarmPanel/README.md) zeigt dazu keine Meldung an und überwacht damit die Verbindung (Einstellung „Verbindung als gestört melden nach“). Es wird übersprungen, solange eine Meldung wartet. Ob eine andere Empfangsstelle ein Telegramm ohne Meldung annimmt, ist nicht geprüft; dort die zyklische Testmeldung verwenden.
- Die **zyklische Testmeldung** ist die Testmeldung nach VdS 2465 und erscheint bei der Empfangsstelle als Meldung.

Die zyklische Testmeldung wird zur Startzeit und von da an im eingestellten Abstand gesendet, z. B. mit Startzeit 03:00 Uhr und 360 Minuten um 03:00, 09:00, 15:00 und 21:00 Uhr, mit 1440 Minuten täglich um 03:00 Uhr. Das Raster beginnt jeden Tag zur Startzeit neu. Nach dem Ändern der Einstellungen der Instanz und nach dem Start von Symcon wird zusätzlich sofort eine Testmeldung gesendet.

### Auslöser

Jede Zeile der Liste verbindet einen Wert einer Variable mit einer Meldung. Nimmt die Variable den Wert an, wird die Meldungsart als ausgelöst gesendet. Verlässt sie den Wert, wird dieselbe Meldungsart als Rückstellung gesendet, wenn das in der Zeile gewählt ist.

![Auslöser bearbeiten](imgs/trigger.png)

| Spalte | Name | Typ | Beschreibung |
| :--- | :--- | :--- | :--- |
| Variable | `VariableID` | integer | Variable, die beobachtet wird |
| Wert | `Value` | string | Vergleichswert als JSON-Text, z. B. `true`, `2` oder `"Alarm"`; die Auswahl im Formular richtet sich nach der Darstellung der Variable |
| Meldungsart | `Code` | string | Meldungsart als zwei Hex-Zeichen, z. B. `22` (Einbruch) |
| Rückstellung senden | `Restore` | boolean | Sendet die Rückstellung, wenn die Variable den Wert verlässt |
| Bereich | `Area` | integer | Bereich der Meldung (0 bis 15) |
| Adresse | `Address` | integer | Adresse der Meldung, z. B. die Meldelinie (0 bis 255) |
| Text | `Text` | string | freier Text zur Meldung (höchstens 64 Zeichen), leer = ohne |
| Zusätzliche Bedingung | `Condition` | string | Bedingung (JSON), die beim Annehmen des Werts erfüllt sein muss; `[]` = keine |

- Gesendet wird nur, wenn sich der Wert der Variable ändert.
- Eine Variable kann in mehreren Zeilen stehen, z. B. eine Zustandsvariable mit je einer Zeile für zwei verschiedene Werte.
- Die Meldungsart wird im Dialog der Zeile aus einer Liste gewählt, die alphabetisch nach der Bedeutung sortiert ist.
- Die zusätzliche Bedingung wird nur in dem Moment geprüft, in dem die Variable den Wert annimmt. Ist sie nicht erfüllt, wird die Meldung nicht gesendet. Die Variablen der Bedingung selbst lösen keine Meldung aus. Die Rückstellung wird immer gesendet, auch wenn die Bedingung nicht erfüllt ist.

Fehlt in einer Zeile der Wert oder ist eine Angabe ungültig, zeigt die Instanz den Fehler „Ein Auslöser hat keinen Wert oder eine ungültige Meldungsart …“ und überspringt diese Zeile.

## 5. Statusvariablen

| Name | Ident | Typ | Beschreibung |
| :--- | :--- | :--- | :--- |
| Übertragung | `TRANSMISSION` | boolean | „OK“ nach einer Quittung der Empfangsstelle, „Gestört“ nach der letzten erfolglosen Wiederholung |
| Wartende Meldungen | `QUEUE` | integer | Anzahl der Meldungen, die noch nicht quittiert sind |
| Letzte Quittung | `LAST_ACK` | integer | Zeitpunkt der letzten Quittung der Empfangsstelle |

## 6. Visualisierung

### Kachel Visualisierung

Die Instanz zeigt ihre drei Statusvariablen als Liste.

![Kachel](imgs/tile_list.png)

### WebFront Visualisierung

Die Symbole der Variablen sind Font-Awesome-Symbole. Das WebFront zeigt sie nicht an.

![WebFront](imgs/webfront.png)

## 7. PHP-Befehlsreferenz

```php
bool VDS_SendEvent(int $InstanzID, string $Code, int $Area, int $Address, string $Text);
```

Stellt eine Meldung in die Warteschlange. Gesendet wird im Hintergrund, eine Meldung nach der anderen; die Funktion wartet nicht auf die Empfangsstelle.  

- `$Code`: Meldungsart als zwei Hex-Zeichen, z. B. `22` (Einbruch). Für die Rückstellung gibt es `VDS_SendResetEvent`.  
- `$Area`: Bereich (0 bis 15).  
- `$Address`: Adresse, z. B. die Meldelinie (0 bis 255).  
- `$Text`: freier Text, leer = ohne. Höchstens 64 Zeichen, keine Steuerzeichen.  

Die Rückgabe `true` bedeutet, dass die Meldung in der Warteschlange steht, nicht dass die Empfangsstelle sie quittiert hat. Die Quittung zeigen die Statusvariablen. Bei ungültigen Angaben oder ungültiger Konfiguration gibt die Funktion eine Fehlermeldung aus und liefert `false`.  

Beispiele:

```php
// Einbruch in Bereich 1, Adresse 7
VDS_SendEvent(12345, '22', 1, 7, 'Fenster Bad');
```

```php
bool VDS_SendResetEvent(int $InstanzID, string $Code, int $Area, int $Address, string $Text);
```

Sendet die Rückstellung einer Meldung. `$Code` ist dieselbe Meldungsart wie beim Auslösen, die übrigen Angaben und die Rückgabe entsprechen `VDS_SendEvent`.  

Beispiel:

```php
// Rückstellung des Einbruchs in Bereich 1, Adresse 7
VDS_SendResetEvent(12345, '22', 1, 7, 'Fenster Bad');
```

Im Protokoll ist die Rückstellung dieselbe Meldungsart mit gesetztem höchsten Bit (`A2` zu `22`). `VDS_SendEvent` nimmt auch diese Schreibweise an.

```php
bool VDS_SendTestMessage(int $InstanzID);
```

Sendet eine Testmeldung. Die Rückgabe entspricht `VDS_SendEvent`.

```php
array VDS_GetEventCodes(int $InstanzID);
```

Liefert die bekannten Meldungsarten als Liste, alphabetisch nach der Bedeutung sortiert. Jeder Eintrag hat die Felder `Code` (zwei Hex-Zeichen, ohne das Bit der Rückstellung) und `Text` (Bedeutung in der Sprache des Systems). Die Formulare der Auslöser und der Aktionen bauen daraus ihre Auswahl. `VDS_SendEvent` sendet auch Meldungsarten, die nicht in dieser Liste stehen.

## 8. Aktionen

**Grundsätzlich können alle bedienbaren Statusvariablen als Ziel einer [`Aktion`](https://www.symcon.de/service/dokumentation/konzepte/automationen/ablaufplaene/aktionen/) mit `Auf Wert schalten` angesteuert werden, so dass hier keine speziellen Aktionen benutzt werden müssen.**

Die Statusvariablen dieses Moduls sind nicht bedienbar. Für das Senden gibt es drei eigene Aktionen mit der Instanz als Ziel. Sie stehen in Ereignissen, Ablaufplänen, Wochenplänen und unter „Instanzfunktionen ausführen“ zur Verfügung.

| Aktion | Einstellungen | Beschreibung |
| :--- | :--- | :--- |
| Meldung senden | Meldungsart, Bereich, Adresse, Text | Sendet eine Meldung mit der gewählten Meldungsart. Entspricht `VDS_SendEvent` |
| Rückstellung senden | Meldungsart, Bereich, Adresse, Text | Sendet die Rückstellung der gewählten Meldungsart. Entspricht `VDS_SendResetEvent` |
| Testmeldung senden | keine | Sendet eine Testmeldung. Entspricht `VDS_SendTestMessage` |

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
