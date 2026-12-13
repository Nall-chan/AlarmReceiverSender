[![SDK](https://img.shields.io/badge/Symcon-PHPModul-red.svg)](https://www.symcon.de/service/dokumentation/entwicklerbereich/sdk-tools/sdk-php/)
[![Module Version](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2FNall-chan%2FAlarmReceiverSender%2Frefs%2Fheads%2Fmaster%2Flibrary.json&query=%24.version&label=Modul%20Version&color=blue)](https://community.symcon.de/t/modul-sia-dc-09/145211)
[![Symcon Version](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2FNall-chan%2FAlarmReceiverSender%2Frefs%2Fheads%2Fmaster%2Flibrary.json&query=%24.compatibility.version&suffix=%3E&label=Symcon%20Version&color=green)](https://www.symcon.de/de/service/dokumentation/installation/migrationen/)  
[![License](https://img.shields.io/badge/License-Custom--NC--SA-green.svg)](#10-lizenz)
[![PayPal.Me](https://img.shields.io/badge/PayPal-Me-lightblue.svg)](#2-spenden)
[![Wunschliste](https://img.shields.io/badge/Wunschliste-Amazon-ff69fb.svg)](#2-spenden)  

# DC09 Sender <!-- omit in toc -->

Sendet Meldungen nach SIA DC-09 (SIA-DCS oder Contact ID) aus Symcon an einen Empfänger, auf Befehl oder wenn sich eine Variable ändert.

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

- Sendet Meldungen im Format SIA-DCS (Codes aus zwei Buchstaben) oder ADM-CID (Contact ID) per TCP oder UDP an einen Empfänger, unverschlüsselt oder AES-verschlüsselt (128, 192 oder 256 Bit).
- Baut für jede Meldung eine eigene Verbindung auf und schließt sie nach der Quittung wieder. Es bleibt keine Verbindung zum Empfänger stehen.
- Wartet auf die Quittung des Empfängers und wiederholt die Meldung, wenn sie ausbleibt. Meldungen werden nacheinander gesendet, die nächste erst nach der Quittung der vorherigen.
- Übernimmt die Uhrzeit des Empfängers, wenn dieser eine Meldung wegen des Zeitstempels ablehnt.
- Sendet auf Wunsch regelmäßig ein Lebenszeichen und eine zyklische Testmeldung.
- Sendet Meldungen per Aktion, per PHP-Befehl oder selbsttätig, wenn eine Variable aus der Liste der Auslöser einen bestimmten Wert annimmt oder verlässt.

> [!WARNING]
> **Dieses Modul ist keine zertifizierte Alarmübertragung nach EN 50136 und ersetzt keine Aufschaltung auf eine Notruf- und Serviceleitstelle. Nicht einsetzen, wo eine zertifizierte Übertragung verlangt wird (z. B. von der Versicherung).**

> [!NOTE]
> Wartende Meldungen liegen nur im Arbeitsspeicher. Ein Neustart von Symcon oder das Übernehmen geänderter Einstellungen verwirft sie. Es warten höchstens 100 Meldungen; kommt eine weitere dazu, wird die älteste verworfen.

## 2. Voraussetzungen

- Symcon ab Version 9.0
- Ein Empfänger für SIA DC-09 über TCP oder UDP, z. B. der [DC09 Empfänger](../DC09Receiver/README.md) einer anderen Symcon-Installation.

## 3. Software-Installation

Dieses Modul ist Bestandteil der [Library Alarm Receiver & Sender (SIA DC-09 / VdS 2465)](../README.md#3-software-installation).

## 4. Einrichten der Instanzen in IP-Symcon

Unter „Instanz hinzufügen“ ist das Modul „DC09 Sender“ unter dem Hersteller „SIA“ oder über den Schnellfilter zu finden. Weitere Informationen zum Hinzufügen von Instanzen in der [Dokumentation der Instanzen](https://www.symcon.de/service/dokumentation/konzepte/instanzen/#Instanz_hinzufügen).

![Instanz hinzufügen](../imgs/create_sia.png)

Die Instanz braucht keine übergeordnete Instanz. Adresse, Port und Protokoll des Empfängers werden direkt in der Instanz eingetragen.

![Konfiguration](imgs/config.png)

__Konfigurationsseite__:

| Eigenschaft | Name | Typ | Standardwert | Beschreibung |
| :--- | :--- | :--- | :--- | :--- |
| Adresse des Empfängers | `Host` | string | | IP-Adresse oder Hostname des Empfängers |
| Port | `Port` | integer | `0` | Port des Empfängers (1 bis 65535) |
| Protokoll | `Protocol` | integer | `0` | `0` = TCP, `1` = UDP |
| Konto | `Account` | string | | Kontonummer, unter der der Empfänger die Meldungen erwartet (3 bis 16 Hex-Zeichen) |
| Format | `Format` | integer | `0` | `0` = SIA-DCS, `1` = Contact ID (ADM-CID) |
| AES-Schlüssel (hexadezimal) | `Key` | string | | 32, 48 oder 64 Hex-Zeichen (AES-128, AES-192, AES-256), leer = unverschlüsselt |
| Auf Quittung warten | `Timeout` | integer | `20` | Zeit in Sekunden (1 bis 60) für Verbindungsaufbau und Quittung, danach wird die Meldung wiederholt |
| Wiederholungen | `Retries` | integer | `3` | Anzahl der Wiederholungen ohne Quittung (0 bis 10), bevor die Übertragung als gestört gilt |
| Lebenszeichen alle | `SupervisionInterval` | integer | `0` | Abstand der Lebenszeichen in Sekunden, `0` = keine |
| Auslöser | `Triggers` | string | `[]` | Liste der Variablen und Werte, die eine Meldung senden (JSON), siehe [Auslöser](#auslöser) |
| Zyklische Testmeldung alle | `TestInterval` | integer | `0` | Experteneinstellung: Abstand der zyklischen Testmeldung in Minuten (0 bis 1440, also höchstens 24 Stunden), `0` = keine |
| Startzeit | `TestStart` | string | `{"hour":0,"minute":0,"second":0}` | Experteneinstellung: Uhrzeit, ab der der Abstand der zyklischen Testmeldung zählt (JSON mit `hour`, `minute`, `second`) |
| Nummer des Empfängers | `ReceiverNumber` | string | | Experteneinstellung: bis zu 6 Hex-Zeichen, leer = wird weggelassen |
| Nummer der Linie | `LinePrefix` | string | `0` | Experteneinstellung: 1 bis 6 Hex-Zeichen |

Beispiel:

```php
IPS_SetProperty(12345, 'Host', '192.168.1.20');
IPS_SetProperty(12345, 'Port', 12300);
IPS_SetProperty(12345, 'Account', '1234');
IPS_SetProperty(12345, 'Format', 1);
IPS_SetProperty(12345, 'SupervisionInterval', 300);
IPS_ApplyChanges(12345);
```

Der Schlüssel muss derselbe sein wie beim Empfänger. Empfänger, die den Schlüssel als Text mit 16, 24 oder 32 Zeichen abfragen, brauchen hier die Hex-Werte dieser Zeichen.

Bleibt die Quittung aus, wird die Meldung unverändert wiederholt. Nach der letzten Wiederholung steht die Variable „Übertragung“ auf „Gestört“, im Meldungsfenster erscheint ein Fehler, und die Meldung wird nach einer Pause von 60 Sekunden erneut gesendet. Das wiederholt sich, bis der Empfänger quittiert. Weist der Empfänger eine Meldung als unverständlich ab (Antwort `DUH`), wird sie verworfen und im Meldungsfenster als Fehler gemeldet.

### Lebenszeichen und zyklische Testmeldung

Beides zeigt dem Empfänger, dass der Sender noch arbeitet, auf verschiedene Weise:

- Das **Lebenszeichen** ist ein leerer Rahmen ohne Ereignis (Typ `NULL`). Ein Empfänger überwacht damit die Verbindung, zeigt aber keine Meldung an. Es wird übersprungen, solange eine Meldung wartet.
- Die **zyklische Testmeldung** ist ein Ereignis (SIA-DCS `RP`, Contact ID `602`) und erscheint beim Empfänger als Meldung.

Die zyklische Testmeldung wird zur Startzeit und von da an im eingestellten Abstand gesendet, z. B. mit Startzeit 03:00 Uhr und 360 Minuten um 03:00, 09:00, 15:00 und 21:00 Uhr, mit 1440 Minuten täglich um 03:00 Uhr. Das Raster beginnt jeden Tag zur Startzeit neu. Nach dem Ändern der Einstellungen der Instanz und nach dem Start von Symcon wird zusätzlich sofort eine Testmeldung gesendet.

Die von Hand ausgelöste Testmeldung (Button, Aktion, `DC09_SendTestMessage`) hat einen anderen Code (SIA-DCS `RX`, Contact ID `601`).

### Auslöser

Jede Zeile der Liste verbindet einen Wert einer Variable mit einer Meldung. Nimmt die Variable den Wert an, wird der Code gesendet. Verlässt sie den Wert, wird der Code der Rückstellung gesendet, wenn einer gewählt ist.

![Auslöser bearbeiten](imgs/trigger.png)

| Spalte | Name | Typ | Beschreibung |
| :--- | :--- | :--- | :--- |
| Variable | `VariableID` | integer | Variable, die beobachtet wird |
| Wert | `Value` | string | Vergleichswert als JSON-Text, z. B. `true`, `2` oder `"Alarm"`; die Auswahl im Formular richtet sich nach der Darstellung der Variable |
| Code | `Code` | string | Code, der gesendet wird, wenn die Variable den Wert annimmt |
| Code der Rückstellung | `RestoreCode` | string | Code, der gesendet wird, wenn die Variable den Wert verlässt; leer = keine Meldung |
| Bereich | `Area` | integer | Bereich der Meldung, `0` = ohne |
| Zone | `Zone` | integer | Zone der Meldung, `0` = ohne |
| Text | `Text` | string | freier Text zur Meldung, leer = ohne |
| Zusätzliche Bedingung | `Condition` | string | Bedingung (JSON), die beim Annehmen des Werts erfüllt sein muss; `[]` = keine |

- Gesendet wird nur, wenn sich der Wert der Variable ändert.
- Eine Variable kann in mehreren Zeilen stehen, z. B. eine Zustandsvariable mit dem Wert „scharf“ für den Code `CL` und dem Wert „unscharf“ für den Code `OP`.
- Die Codes werden im Dialog der Zeile aus einer Liste gewählt, die zum eingestellten Format passt und alphabetisch nach der Bedeutung sortiert ist. Nach der Wahl des Codes ist der dazugehörige Code der Rückstellung vorgewählt (z. B. `BR` zu `BA`, bei Scharf und Unscharf das Gegenstück wie `OP` zu `CL` oder `OA` zu `CP`, bei Contact ID derselbe Code); er lässt sich ändern oder auf „Keiner“ stellen.
- SIA-DCS: Code und Code der Rückstellung haben zwei Buchstaben, z. B. `BA` (Einbruchalarm) und `BR` (Einbruchalarm zurückgestellt).
- Contact ID: Beide Codes haben drei Zeichen, in der Regel derselbe Code, z. B. `130`. Die Rückstellung wird mit dem Kennzeichen 3 gesendet (`3130`), das neue Ereignis mit dem Kennzeichen 1 (`1130`).
- Contact ID, Scharf und Unscharf: Beides ist derselbe Code mit anderem Kennzeichen (3 = scharf, 1 = unscharf). In der Auswahl stehen sie deshalb einzeln und mit Kennzeichen, z. B. `3400` „Scharf“ und `1400` „Unscharf“, und werden genau so gesendet. Zu `3400` ist als Code der Rückstellung `1400` vorgewählt.
- Bereich und Zone: SIA-DCS 0 bis 9999, Contact ID Bereich 0 bis 99 und Zone 0 bis 999.
- Der Text darf die Zeichen `[ ] | ^ /` nicht enthalten. SIA-DCS überträgt ihn im Ereignis, Contact ID als Zusatzdaten. Ob ein Empfänger den Text anzeigt, hängt vom Empfänger ab.
- Die zusätzliche Bedingung wird nur in dem Moment geprüft, in dem die Variable den Wert annimmt. Ist sie nicht erfüllt, wird der Code nicht gesendet. Die Variablen der Bedingung selbst lösen keine Meldung aus. Der Code der Rückstellung wird immer gesendet, auch wenn die Bedingung nicht erfüllt ist.

Fehlt in einer Zeile der Wert oder passt ein Code nicht zum gewählten Format, zeigt die Instanz den Fehler „Ein Auslöser hat keinen Wert oder für das gewählte Format einen ungültigen Code …“ und überspringt diese Zeile. Nach einem Wechsel des Formats müssen die Codes der Auslöser neu gewählt werden; das Formular weist beim Umstellen des Formats mit einer Meldung und einem Text unter dem Format darauf hin, wenn Auslöser gespeichert sind.

## 5. Statusvariablen

| Name | Ident | Typ | Beschreibung |
| :--- | :--- | :--- | :--- |
| Übertragung | `TRANSMISSION` | boolean | „OK“ nach einer Quittung des Empfängers, „Gestört“ nach der letzten erfolglosen Wiederholung |
| Wartende Meldungen | `QUEUE` | integer | Anzahl der Meldungen, die noch nicht quittiert sind |
| Letzte Quittung | `LAST_ACK` | integer | Zeitpunkt der letzten Quittung des Empfängers |

## 6. Visualisierung

### Kachel Visualisierung

Die Instanz zeigt ihre drei Statusvariablen als Liste.

![Kachel](imgs/tile_list.png)

### WebFront Visualisierung

Die Symbole der Variablen sind Font-Awesome-Symbole. Das WebFront zeigt sie nicht an.

![WebFront](imgs/webfront.png)

## 7. PHP-Befehlsreferenz

```php
bool DC09_SendEvent(int $InstanzID, string $Code, int $Area, int $Zone, string $Text);
```

Stellt eine Meldung in die Warteschlange. Gesendet wird im Hintergrund, eine Meldung nach der anderen; die Funktion wartet nicht auf den Empfänger.  

- `$Code` bei SIA-DCS: zwei Buchstaben, z. B. `BA`.  
- `$Code` bei Contact ID: drei Zeichen für ein neues Ereignis (z. B. `130`) oder vier Zeichen mit vorangestelltem Kennzeichen: `1130` neues Ereignis, `3130` Rückstellung, `6130` Statusmeldung.  
- `$Area`: Bereich, `0` = ohne (SIA-DCS 0 bis 9999, Contact ID 0 bis 99).  
- `$Zone`: Zone oder Benutzer, `0` = ohne (SIA-DCS 0 bis 9999, Contact ID 0 bis 999).  
- `$Text`: freier Text, leer = ohne. Nicht erlaubt sind die Zeichen `[ ] | ^ /`.  

Die Rückgabe `true` bedeutet, dass die Meldung in der Warteschlange steht, nicht dass der Empfänger sie quittiert hat. Die Quittung zeigen die Statusvariablen. Bei ungültigen Angaben oder ungültiger Konfiguration gibt die Funktion eine Fehlermeldung aus und liefert `false`.  

Beispiele:

```php
// SIA-DCS: Einbruchalarm in Bereich 1, Zone 7
DC09_SendEvent(12345, 'BA', 1, 7, '');
// Contact ID: Einbruchalarm in Bereich 1, Zone 7 und später die Rückstellung
DC09_SendEvent(12345, '130', 1, 7, 'Fenster Bad');
DC09_SendEvent(12345, '3130', 1, 7, '');
```

```php
bool DC09_SendTestMessage(int $InstanzID);
```

Sendet eine Testmeldung (SIA-DCS `RX`, Contact ID `601`). Die Rückgabe entspricht `DC09_SendEvent`.

```php
array DC09_GetEventCodes(int $InstanzID, int $Format);
```

Liefert die bekannten Ereigniscodes eines Formats (`0` = SIA-DCS, `1` = Contact ID) als Liste, alphabetisch nach der Bedeutung sortiert. Jeder Eintrag hat die Felder `Code` und `Text` (Bedeutung in der Sprache des Systems). Bei Contact ID stehen Scharf und Unscharf als eigene Einträge mit vorangestelltem Kennzeichen in der Liste (z. B. `3400` und `1400`). Die Formulare der Auslöser und der Aktionen bauen daraus ihre Auswahl. `DC09_SendEvent` sendet auch Codes, die nicht in dieser Liste stehen.

## 8. Aktionen

**Grundsätzlich können alle bedienbaren Statusvariablen als Ziel einer [`Aktion`](https://www.symcon.de/service/dokumentation/konzepte/automationen/ablaufplaene/aktionen/) mit `Auf Wert schalten` angesteuert werden, so dass hier keine speziellen Aktionen benutzt werden müssen.**

Die Statusvariablen dieses Moduls sind nicht bedienbar. Für das Senden gibt es zwei eigene Aktionen mit der Instanz als Ziel. Sie stehen in Ereignissen, Ablaufplänen, Wochenplänen und unter „Instanzfunktionen ausführen“ zur Verfügung.

| Aktion | Einstellungen | Beschreibung |
| :--- | :--- | :--- |
| Meldung senden | Code, Bereich, Zone, Text; bei Contact ID zusätzlich das Kennzeichen | Sendet eine Meldung mit dem gewählten Code. Die Auswahl der Codes passt zum Format der Instanz. Entspricht `DC09_SendEvent` |
| Testmeldung senden | keine | Sendet eine Testmeldung. Entspricht `DC09_SendTestMessage` |

Kennzeichen bei Contact ID: „Neues Ereignis“ (1), „Rückstellung“ (3), „Zustandsmeldung“ (6). Die Codes für Scharf und Unscharf stehen einzeln in der Auswahl und bringen ihr Kennzeichen mit (z. B. `3400` „Scharf“, `1400` „Unscharf“); das Feld „Kennzeichen“ gilt bei ihnen nicht.

Wird das Format der Instanz geändert, müssen bereits eingerichtete Aktionen „Meldung senden“ neu eingestellt werden, weil ihr Code zum alten Format gehört.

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
