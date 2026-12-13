[![SDK](https://img.shields.io/badge/Symcon-PHPModul-red.svg)](https://www.symcon.de/service/dokumentation/entwicklerbereich/sdk-tools/sdk-php/)
[![Module Version](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2FNall-chan%2FSIADC09%2Frefs%2Fheads%2Fmaster%2Flibrary.json&query=%24.version&label=Modul%20Version&color=blue)](https://community.symcon.de/t/modul-sia-dc-09/145211)
[![Symcon Version](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2FNall-chan%2FSIADC09%2Frefs%2Fheads%2Fmaster%2Flibrary.json&query=%24.compatibility.version&suffix=%3E&label=Symcon%20Version&color=green)](https://www.symcon.de/de/service/dokumentation/installation/migrationen/)  
[![License](https://img.shields.io/badge/License-Custom--NC--SA-green.svg)](#6-lizenz)
[![Check Style](https://github.com/Nall-chan/SIADC09/workflows/Check%20Style/badge.svg)](https://github.com/Nall-chan/SIADC09/actions)
[![Run Tests](https://github.com/Nall-chan/SIADC09/workflows/Run%20Tests/badge.svg)](https://github.com/Nall-chan/SIADC09/actions)  
[![PayPal.Me](https://img.shields.io/badge/PayPal-Me-lightblue.svg)](#3-spenden)
[![Wunschliste](https://img.shields.io/badge/Wunschliste-Amazon-ff69fb.svg)](#3-spenden)

# Symcon-Library: Alarm Receiver & Sender (SIA DC-09 / VdS 2465) <!-- omit in toc -->

Empfängt Meldungen von Alarmzentralen (Einbruchmeldeanlagen) und Übertragungsgeräten nach SIA DC-09 über IP, mit SIA-DCS- oder Contact-ID-Nutzlast (ADM-CID), und sendet eigene Meldungen an einen Empfänger.  

> [!WARNING]
> Diese Library ist in der Testphase. Getestet ist sie bisher mit einem Übertragungsgerät (Contact ID über TCP, unverschlüsselt und mit AES-128) und mit Software-Gegenstellen.

## Inhaltsverzeichnis <!-- omit in toc -->

- [1. Funktionsumfang](#1-funktionsumfang)
  - [Vorbemerkungen](#vorbemerkungen)
    - [Zur Library](#zur-library)
    - [Zur Integration von Geräten](#zur-integration-von-geräten)
- [2. Voraussetzungen](#2-voraussetzungen)
- [3. Software-Installation](#3-software-installation)
- [4. Enthaltene Module](#4-enthaltene-module)
- [5. Anhang](#5-anhang)
  - [1. GUID der Module](#1-guid-der-module)
  - [2. Changelog](#2-changelog)
  - [3. Spenden](#3-spenden)
- [6. Lizenz](#6-lizenz)
- [7. Rechtliche Hinweise](#7-rechtliche-hinweise)

## 1. Funktionsumfang

* Empfang von Meldungen nach SIA DC-09 über einen Server Socket (TCP) oder UDP Socket, unverschlüsselt oder AES-verschlüsselt (128, 192 oder 256 Bit).  
* Quittieren der Meldungen (ACK), Abweisen unbekannter Konten (DUH) und Zeitabgleich bei falscher Uhrzeit der Alarmzentrale (NAK).  
* Auswertung der Nutzlast SIA-DCS und Contact ID (ADM-CID) mit Klartext zu jedem Code.  
* Je Alarmzentrale (Konto) eine Instanz mit Zustand je Bereich, Alarm, Sabotage, Störung, Netzausfall, Akku, Zonen, letzter Meldung und Überwachung der Verbindung.  
* Konfigurator zum Anlegen der Instanzen für die Konten des Empfängers.  
* Senden eigener Meldungen (SIA-DCS oder Contact ID) an einen Empfänger, per Aktion, per PHP-Befehl oder wenn eine Variable einen bestimmten Wert annimmt, mit Quittung, Wiederholungen, Lebenszeichen und zyklischer Testmeldung.  

### Vorbemerkungen

#### Zur Library

* Nur Meldungen, keine Steuerung: Scharf- und Unscharfschalten ist über SIA DC-09 nicht möglich.  
* Der [DC09 Sender](DC09Sender/README.md) ist keine zertifizierte Alarmübertragung nach EN 50136.  
* SIA DC-09 meldet Ereignisse, keinen Zustand. Die Library leitet den Zustand aus den Ereignissen ab (z. B. Alarm und Rückstellung, Scharf und Unscharf). Bis die Alarmzentrale das erste passende Ereignis meldet, ist der Zustand unbekannt.  
* Zonen und Bereiche kommen als Nummern. Die Namen werden in der Instanz der Alarmzentrale gepflegt.  
* **Diese Library ersetzt keine Aufschaltung auf eine Notruf- und Serviceleitstelle.**  

#### Zur Integration von Geräten

* Die Alarmzentrale muss Meldungen nach SIA DC-09 über IP an einen frei einstellbaren Empfänger (IP-Adresse und Port von Symcon) senden können und dafür ein freies Empfängerziel haben.  
* In der Alarmzentrale werden eine Kontonummer (3 bis 16 Hex-Zeichen) und bei Bedarf ein AES-Schlüssel eingestellt. Beides wird im [DC09 Empfänger](DC09Receiver/README.md) eingetragen.  
* Ohne Verschlüsselung lassen sich Meldungen fälschen. Verschlüsselung nutzen, wenn die Alarmzentrale sie anbietet, und den Port nur im lokalen Netz öffnen.  

## 2. Voraussetzungen

* Symcon ab Version 9.0  
* Alarmzentrale oder Übertragungsgerät mit SIA DC-09 über IP  

## 3. Software-Installation

Über den Module Store in Symcon die Library „Alarm Receiver & Sender (SIA DC-09 / VdS 2465)“ hinzufügen.  

![Module Store](imgs/install.png)  

> [!NOTE]
> Solange die Library nur im Kanal Beta veröffentlicht ist, findet die Suche im Module Store sie nur mit dem vollständigen Namen „Alarm Receiver & Sender (SIA DC-09 / VdS 2465)“.

> [!TIP]
> Die Einrichtung mit dem [DC09 Empfänger](DC09Receiver/README.md) beginnen und dort die Konten der Alarmzentralen eintragen. Danach legt der [Alarmzentralen Konfigurator](AlarmPanelConfigurator/README.md) die Instanzen der Alarmzentralen an.  

## 4. Enthaltene Module

- __DC09 Empfänger__ ([Dokumentation](DC09Receiver/README.md))  
  Empfängt und quittiert die Meldungen aller Alarmzentralen an einem Port und verteilt sie an die Instanzen der Alarmzentralen.  

- __Alarmzentralen Konfigurator__ ([Dokumentation](AlarmPanelConfigurator/README.md))  
  Listet die Konten des Empfängers und legt die Instanzen der Alarmzentralen an.  

- __Alarmzentrale__ ([Dokumentation](AlarmPanel/README.md))  
  Zustand einer Alarmzentrale (eines Kontos): Bereiche, Alarm, Sabotage, Störung, Zonen und letzte Meldung.  

- __DC09 Sender__ ([Dokumentation](DC09Sender/README.md))  
  Sendet Meldungen aus Symcon an einen Empfänger, per Aktion, per PHP-Befehl oder wenn eine Variable einen bestimmten Wert annimmt, auf Wunsch mit Lebenszeichen und zyklischer Testmeldung.  

## 5. Anhang

### 1. GUID der Module

| Modul | Typ | GUID |
| :---: | :---: | :---: |
| DC09 Receiver | Splitter | {73F91B7E-600E-42F5-9660-A164A93CFB85} |
| Alarm Panel Configurator | Konfigurator | {5E0EA399-4F55-429F-811B-B85AD3A53F3F} |
| Alarm Panel | Gerät | {30C6F8B8-1772-478A-BCB6-D7345D30EA3D} |
| DC09 Sender | Gerät | {DC4672D7-CDF0-4579-AFED-A47F897A7831} |

### 2. Changelog

**Version 0.03:**  

**Neue Funktionen**  
- [Alarmzentrale](AlarmPanel/README.md): In den Experteneinstellungen lässt sich die Variable „Verifikationsdaten“ zuschalten. Sie zeigt die Zusatzdaten `V` der letzten Meldung, z. B. den Link zu einem Kamerabild  
- [Alarmzentrale](AlarmPanel/README.md): In den Experteneinstellungen lässt sich ein Skript für die eigene Auswertung eintragen. Es wird zu jedem Ereignis gestartet und erhält alle Felder der Meldung samt Zusatzdaten in `$_IPS`  

**Version 0.02:**  

**Neue Module**  
- [DC09 Sender](DC09Sender/README.md): sendet Meldungen nach SIA DC-09 (SIA-DCS oder Contact ID, TCP oder UDP, optional AES) an einen Empfänger, per Aktion, per PHP-Befehl oder wenn eine Variable einen bestimmten Wert annimmt; auf Wunsch mit Lebenszeichen und zyklischer Testmeldung  

**Geändertes Verhalten**  
- [Alarmzentrale](AlarmPanel/README.md): Die Texte der Contact-ID-Codes wurden mit einer Codeliste abgeglichen. Geänderte Texte: `121` „Bedrohungsalarm“, `159` „Temperatur zu niedrig“, `162` „Kohlenmonoxid-Alarm“  
- [Alarmzentrale](AlarmPanel/README.md): Weitere Contact-ID-Codes werden mit Klartext angezeigt (u. a. `168`, `169`, `314`, `316`, `358`, `394` und Codes ab `900`)  

**Version 0.01:**  

- Beta, erste Veröffentlichung  
- [DC09 Empfänger](DC09Receiver/README.md): empfängt Meldungen nach SIA DC-09 (SIA-DCS und Contact ID, TCP oder UDP, optional AES) und quittiert sie  
- [Alarmzentralen Konfigurator](AlarmPanelConfigurator/README.md): legt die Instanzen der Alarmzentralen an  
- [Alarmzentrale](AlarmPanel/README.md): Zustand, Alarme, Störungen und Zonen eines Kontos als Statusvariablen  

### 3. Spenden

Schenkungen als Unterstützung für den Autor werden hier akzeptiert:  

PayPal:  
[![PayPal.Me](https://img.shields.io/badge/PayPal-Me-lightblue.svg)](https://paypal.me/Nall4chan)  

Wunschliste:  
[![Wunschliste](https://img.shields.io/badge/Wunschliste-Amazon-ff69fb.svg)](https://www.amazon.de/hz/wishlist/ls/YU4AI9AQT9F?ref_=wl_share)  

## 6. Lizenz

[Custom NC-SA](LICENSE)

## 7. Rechtliche Hinweise

Diese Library steht in keiner Verbindung zur Security Industry Association (SIA) oder zu Herstellern von Alarmzentralen. Marken gehören ihren jeweiligen Inhabern und werden nur zur Bezeichnung kompatibler Geräte verwendet.  

Die Kenntnisse über das Protokoll stammen aus frei verfügbaren Quellen. Die Liste der SIA-DCS-Codes wurde mit dem Projekt [pysiaalarm](https://github.com/eavanvalkenburg/pysiaalarm) abgeglichen (MIT-Lizenz, Copyright (c) 2021 E.A. van Valkenburg), die Liste der Contact-ID-Codes mit einer frei verfügbaren Codeliste des Formats.  
