[![SDK](https://img.shields.io/badge/Symcon-PHPModul-red.svg)](https://www.symcon.de/service/dokumentation/entwicklerbereich/sdk-tools/sdk-php/)
[![Module Version](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2FNall-chan%2FAlarmReceiverSender%2Frefs%2Fheads%2Fmaster%2Flibrary.json&query=%24.version&label=Modul%20Version&color=blue)](https://community.symcon.de/t/modul-sia-dc-09/145211)
[![Symcon Version](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2FNall-chan%2FAlarmReceiverSender%2Frefs%2Fheads%2Fmaster%2Flibrary.json&query=%24.compatibility.version&suffix=%3E&label=Symcon%20Version&color=green)](https://www.symcon.de/de/service/dokumentation/installation/migrationen/)  
[![License](https://img.shields.io/badge/License-Custom--NC--SA-green.svg)](#10-lizenz)
[![PayPal.Me](https://img.shields.io/badge/PayPal-Me-lightblue.svg)](#2-spenden)
[![Wunschliste](https://img.shields.io/badge/Wunschliste-Amazon-ff69fb.svg)](#2-spenden)  

# Alarmzentralen Konfigurator <!-- omit in toc -->

Listet die Konten eines DC09 Empfängers bzw. die Geräte eines VdS 2465 Empfängers und legt die Instanzen der Alarmzentralen an.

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

- Listet alle Konten aus der Kontenliste des [DC09 Empfängers](../DC09Receiver/README.md) bzw. alle Geräte aus der Geräteliste des [VdS 2465 Empfängers](../VdS2465Receiver/README.md).
- Listet zusätzlich alle Konten, die seit der letzten Änderung des Empfängers eine Meldung gesendet haben, mit Format (SIA-DCS, ADM-CID oder VDS), Verschlüsselung, IP-Adresse und Zeitpunkt der letzten Meldung. So lässt sich die Kontonummer einer neuen Alarmzentrale ablesen.
- Legt für Konten aus der Kontenliste Instanzen [Alarmzentrale](../AlarmPanel/README.md) an.

## 2. Voraussetzungen

- Symcon ab Version 9.0
- Eine Instanz [DC09 Empfänger](../DC09Receiver/README.md) oder [VdS 2465 Empfänger](../VdS2465Receiver/README.md).

## 3. Software-Installation

Dieses Modul ist Bestandteil der [Library Alarm Receiver & Sender (SIA DC-09 / VdS 2465)](../README.md#3-software-installation).

## 4. Einrichten der Instanzen in IP-Symcon

Unter „Instanz hinzufügen“ ist das Modul „Alarm Panel Configurator“ über den Schnellfilter zu finden. Weitere Informationen zum Hinzufügen von Instanzen in der [Dokumentation der Instanzen](https://www.symcon.de/service/dokumentation/konzepte/instanzen/#Instanz_hinzufügen).

Der Konfigurator hat keine eigenen Einstellungen. Als übergeordnete Instanz wird der DC09 Empfänger oder der VdS 2465 Empfänger gewählt. Je Empfänger wird ein eigener Konfigurator angelegt.

![Konfiguration](imgs/config.png)

| Spalte                            | Beschreibung |
| :-------------------------------- | :----------- |
| Konto                             | Kontonummer der Alarmzentrale, am VdS 2465 Empfänger die Identnummer bzw. der Identifikator des Geräts. |
| Name                              | Name der vorhandenen Instanz bzw. Vorschlag für die neue Instanz. |
| In Kontenliste                    | Ob das Konto in der Kontenliste des Empfängers steht. |
| Format                            | Format der letzten Meldung: SIA-DCS, ADM-CID (Contact ID) oder VDS. |
| Verschlüsselt                     | Ob die letzte Meldung verschlüsselt war. |
| IP-Adresse                        | Absender der letzten Meldung. |
| Zuletzt gesehen                   | Zeitpunkt der letzten Meldung. |

- Instanzen lassen sich nur für Konten anlegen, die in der Kontenliste des Empfängers stehen. Ein Konto, das nur gesehen wurde, wird erst im Empfänger eingetragen.
- Eine vorhandene Instanz, deren Konto nicht mehr in der Kontenliste des Empfängers steht, erscheint rot.
- Die Liste der gesehenen Konten liegt nur im Arbeitsspeicher. Sie beginnt nach jeder Änderung des Empfängers und nach einem Neustart von Symcon neu.

## 5. Statusvariablen

Dieses Modul legt keine Statusvariablen an.

## 6. Visualisierung

### Kachel Visualisierung

Dieses Modul ist nicht für die Visualisierung gedacht.

### WebFront Visualisierung

Dieses Modul ist nicht für die Visualisierung gedacht.

## 7. PHP-Befehlsreferenz

Dieses Modul hat keine Instanz-Funktionen.

## 8. Aktionen

**Grundsätzlich können alle bedienbaren Statusvariablen als Ziel einer [`Aktion`](https://www.symcon.de/service/dokumentation/konzepte/automationen/ablaufplaene/aktionen/) mit `Auf Wert schalten` angesteuert werden, so dass hier keine speziellen Aktionen benutzt werden müssen.**

Dieses Modul hat keine eigenen Aktionen.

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
