# Projektkontext

Die Bibliothek installiert und verwaltet lokale Eclipse-Mosquitto-Broker über die Symcon-Verwaltungskonsole. Native Mosquitto-Bridges verbinden die Broker per MQTT 5.

Die Bibliothek richtet sich an Symcon ab 9.0 mit PHP 8.5 auf Windows x64, Raspberry Pi OS mit `arm64` oder `armhf` sowie SymOS auf der SymBox mit `arm64`.

## Architektur

- [Modul](MosquittoBroker/module.php) bindet das Formular an `RequestAction`, serialisiert Aktionen und verwaltet Instanzstatus, Autostart und Timer.
- [Broker](MosquittoBroker/Broker.php) enthält den gemeinsamen Ablauf für Installation, Konfiguration und Zugangsdaten. Die Laufzeitdateien und Prozesse verwalten [Windows-Broker](MosquittoBroker/WindowsBroker.php) und [Linux-Broker](MosquittoBroker/LinuxBroker.php).
- `Port`, `AllowLan`, `AutoStart`, `Bridges` und die Topic-Rechte sind persistente Symcon-Einstellungen. Der lokale Broker speichert die Passwort-Hashes seiner Konten und die angewendete ACL im Instanzordner. Bei Bridge-Zielkonten benötigt Mosquitto das Passwort im Original.
- `UseTLS` wählt TLS am Listener. Die Instanz importiert Zertifikate, Schlüssel und Bridge-CAs als geschützte Dateien unter `MosquittoBroker/<Instanz-ID>`. Das Attribut `TlsMaterial` verweist auf die importierten Dateien. Die aktive Konfiguration behält ihre TLS-Dateien für einen möglichen Rückfall.
- [BridgeConfiguration](MosquittoBroker/BridgeConfiguration.php) prüft die Regeln und gruppiert sie je Zielverbindung. Mosquitto übernimmt die Weiterleitung und den Wiedereinwahlversuch nativ.
- Der eigene [Bridge-Monitor](MosquittoBroker/BridgeMonitor.php) liefert den Betriebsstatus der angewendeten Bridges aus Mosquitto über einen authentifizierten Loopback-Endpunkt. Symcon zeigt den Zustand, die letzte Änderung und den letzten bekannten Fehler an. Das reguläre Broker-Stoppverfahren beendet den Helfer mit dem Broker.
- Das Symcon-Attribut `ErrorHistory` verwaltet bis zu zehn Betriebsfehler je Instanz. Ein Vollbackup erfasst dieses Attribut und die Eigenschaften in `settings.json` sowie `credentials` und die Mosquitto-Datenbank im Instanzordner. Beim Linux-Start bereitet das Modul die Broker-Dateirechte auch nach einem ZIP-Restore erneut vor. Unter Windows setzt das Modul beim Symcon-Start und nach dem Broker-Stopp die Rechte für das Dienstkonto, `SYSTEM` und die lokale Administratorgruppe. Die beim Speichern erzeugte Passwort-Hashdatei erhält diese Rechte vor der Übernahme.
- Die Programmdaten liegen unter `MosquittoBroker/<Instanz-ID>` im Symcon-Datenverzeichnis. Der Ablagepfad grenzt auch die Prozessverwaltung auf diese Instanz ein.
- Die Architekturentscheidungen beschreiben die lokale Installation für [Windows](docs/adr/0001-managed-windows-broker.md), [Raspberry Pi](docs/adr/0002-managed-raspberry-pi-broker.md) und [SymOS](docs/adr/0003-managed-symos-broker.md), die [Wartung der Broker-Laufzeit](docs/adr/0004-managed-broker-maintenance.md) sowie [nativen Broker-Bridges](docs/adr/0005-native-broker-bridges.md).

## Entwicklungsfahrplan bis Beta 0.39

Die folgenden Schritte bauen auf der Beta 0.28 auf. Zielversion bleibt Symcon 9.0. QoS-Status und Sitzungsfortsetzung werden zuerst unter Windows geprüft.

| Reihenfolge | Funktion | Umsetzung |
| --- | --- | --- |
| 1 | Status einzelner QoS-Sendungen | Bestehende Bestätigungsabfrage beibehalten und eine Statusabfrage für ausstehende, bestätigte, abgelehnte, abgebrochene, abgelaufene und unbekannte Sendungen ergänzen. QoS 1 und 2 einschließlich Verbindungsabbruch prüfen. |
| 2 | Persistente MQTT‑5-Sitzungen | Optionale Sitzungsdauer mit Standardwert null anbieten. Bei wiederaufgenommener Sitzung offene QoS-Vorgänge fortführen. Bei einer neuen Sitzung erneut abonnieren. |
| 3 | TLS für Broker und Bridges | Zertifikat und Schlüssel am Broker-Listener konfigurieren. Für Bridges Zielzertifikat prüfen und optional ein Client-Zertifikat vorsehen. Konfigurationsprüfung, Rückfall und Backup einbeziehen. |
| 4 | Betriebsstatus je Bridge | Verbindungszustand, Zeitpunkt der letzten Änderung und verfügbare Fehler je Ziel anzeigen. Mit erfolgreicher Verbindung, abgelehnter Anmeldung und TLS-Fehler prüfen. |
| 5 | Last Will für den Klienten | Optionale Offline-Nachricht mit Topic, Inhalt, QoS, Retain und Will Delay konfigurieren. Verbindungsabbruch und geordnetes Trennen prüfen. |
| 6 | Abonnements zur Laufzeit | Skriptfunktionen zum An- und Abmelden von Topics mit Broker-Bestätigung ergänzen. Verhalten der Abonnements bei Wiederverbindung festlegen und die Konfigurationsliste erhalten. |
| 7 | Mehrere Broker-Konten und Topic-Rechte | Konten einzeln verwalten und Lese- und Schreibrechte pro Topic vergeben. Vorhandene Passwort-Hashes erhalten sowie Konten und Rechte im Vollbackup prüfen. |
| 8 | Mehr lokale Broker-Konfigurationen übernehmen | Zuerst TLS, danach weitere Listener und vorhandene Bridges übernehmen. Umfang der Übernahme vorher anzeigen und bei einem fehlgeschlagenen Start den ursprünglichen Dienst wieder starten. |

## Entwicklung und Prüfung

Die CI verwendet `Symcon_ModuleCI/php-tests@v1.0.0` und `Symcon_ModuleCI/style@v1.2.0`. Die lokale Testgruppe startet über `php tests/run.php`. Unter Windows x64 und ARM-Linux umfasst sie einen Download und einen echten Broker auf dynamisch zugewiesenen Loopback-Ports. Die offiziellen SymconStubs werden für die Modulstruktur und die Strict-Schnittstelle genutzt.

Für den Stand `9c2c763` bestanden Check Style sowie die Linux-x64- und ARM64-Tests einschließlich SymBox-Stubs. Der Versionsworkflow aktualisierte beim vorherigen Quellcommit auf 0.36. Der Windows-Job scheiterte beim Anwenden einer Bridge-Konfiguration und hinterließ einen Broker-Prozess. Lokal ließ sich derselbe Fehlertyp mit einem erreichbaren Mosquitto reproduzieren. Beim Start über einen 8.3-Kurzpfad meldete `Get-Process.Path` den Kurzpfad, während die Prozesssuche mit dem von `GetFullPath` aufgelösten Langpfad verglich. Auch der temporäre Pfad im GitHub-Job ist abgekürzt. [Windows-Job](https://github.com/Burki24/Symcon_Mosqitto/actions/runs/46862799831/job/143396200836) · [Versionsworkflow](https://github.com/Burki24/Symcon_Mosqitto/actions/runs/46862732138)

Die Windows-Prozesssuche normalisiert nun beide Pfade vor dem Vergleich. Die Gegenprobe erkannte den gezielt über seinen 8.3-Kurzpfad gestarteten Mosquitto. `php tests/run.php` bestand unter Windows x64 mit Mosquitto 2.1.4 und SymconStubs sowohl mit einem 8.3-Kurzpfad als auch mit einem Langpfad als temporärem Symcon-Datenverzeichnis.

Die Übernahme überträgt die Laufzeit und MQTT-Daten in den verwalteten Instanzordner. Sie unterstützt einen [Windows-Dienst](docs/adr/0006-adopt-windows-broker.md), einen [Raspberry-Pi-Paketdienst](docs/adr/0007-adopt-raspberry-pi-broker.md) und eine [portable SymOS-Installation](docs/adr/0008-adopt-symos-broker.md). Danach verwendet die Instanz den bestehenden Wartungsablauf.

Das [Übernahmeprofil](MosquittoBroker/AdoptionProfile.php) prüft unterstützte IPv4-Listener, PEM-Dateien und native Bridges vor dem Wechsel. Der Broker speichert das Profil samt geschützten TLS-Kopien im Instanzordner. Bei Windows und Raspberry Pi stellt das bestehende Rückfallverfahren den vorherigen Dienstzustand wieder her. Für die portable SymOS-Quelle bleibt der ursprüngliche Startweg verfügbar.

`php tests/run.php --symbox` prüft auf ARM64-Linux dieselben Abläufe über die Plattformkennung `SymBox`.

### Übernahme einer portablen SymOS-Installation

Die Übernahme wurde in einer isolierten Debian-Bookworm-ARM64-VM mit Symcon 9.0-830 geprüft. Die Testkopie verwendete die Plattformkennung `SymBox` für die Modulauswahl. Mosquitto 2.1.2 wurde am bisherigen Port übernommen. Konfiguration, Passwortdatei und Datenbank der Quelle blieben bytegleich. Bei belegtem Port lief der ursprüngliche Broker weiter. Ein absichtlich defektes Passwortdatei-Plugin führte zum Rückbau der unvollständigen verwalteten Kopie.

Vor und nach dem Update von 2.1.2 auf 2.1.4 wurde ein Symcon-Vollbackup in einen leeren Datenordner entpackt. Die Quelldateien lagen zu diesem Zeitpunkt außerhalb des Symcon-Datenordners. Die wiederhergestellten Einstellungen, Zugangsdaten, Übernahmedaten und die MQTT-Datenbank waren bytegleich. Der Broker startete in beiden Fällen automatisch und lieferte die Retain-Nachricht aus. Nach dem zweiten Restore lieferte er auch eine vor der Übernahme für eine persistente Sitzung gespeicherte QoS-1-Nachricht aus. Der Test auf einer echten SymBox einschließlich der SymOS-Backup-Oberfläche steht aus.

### Übernahme eines vorhandenen Raspberry-Pi-Brokers

In einer isolierten Debian-Bookworm-ARM64-VM lief der native Symcon-Kernel 9.0-830 mit der Plattformkennung `Raspberry Pi`. Die Formularaktionen übernahmen den regulären systemd-Dienst mit Mosquitto 2.0.11 am bisherigen Port. Die Programme und die Passwort-Hashdatei wurden bytegleich kopiert. Die Quellkonfiguration blieb bytegleich und der alte Dienst war danach maskiert. Bei einem belegten Port stellte die Übernahme dessen ursprünglichen Dienstzustand wieder her.

Vor und nach dem Update auf die geprüfte Library-Laufzeit 2.1.4 wurde ein Vollbackup in einen leeren Symcon-Datenordner entpackt. `settings.json`, Passwortdatei, persistente Datenbank und Übernahmedaten waren nach dem Entpacken jeweils bytegleich. In beiden Fällen startete der Broker automatisch und lieferte die Retain-Nachricht aus. Nach dem zweiten Restore lieferte er auch die vor der Übernahme für eine persistente Sitzung zwischengespeicherte QoS-1-Nachricht aus. Praxistests mit `armhf` und physischer Raspberry-Pi-Hardware stehen für diesen Ablauf aus.

### Trennung der Linux-Prozesse beim Start

Der Linux-Startcode schließt im Broker-Kindprozess die geerbten Dateideskriptoren ab Nummer 3 vor `exec`. Auf Debian verwendet er Bash für mehrstellige Deskriptoren. Der separate Test mit BusyBox `sh` prüfte die Deskriptoren 8, 42 und 513 sowie die PID des ausgeführten Prozesses.

In der ARM64-VM mit Symcon 9.0 hielt der frühere Broker-Prozess dieselben offenen Sockets für den API-Port `3777` und die SIP-Ports `5060` und `5061` wie Symcon. Nach der Korrektur blieben diese Ports beim Symcon-Prozess. Nach dessen abruptem Ende waren die Ports frei. Derselbe Broker-Prozess lauschte weiterhin am MQTT-Port und Symcon startete mit erreichbarer API neu. Übernahme, Update auf 2.1.4 und Vollbackup-Restore vor und nach dem Update bestanden erneut. Der Test auf physischer SymBox bleibt offen.

### Übernahme eines vorhandenen Windows-Brokers

Im isolierten Windows Server Core mit Symcon 9.0 wurde ein laufender Mosquitto-2.1.2-Dienst auf seinem bisherigen Port übernommen. Die vorhandene Passwort-Hashdatei wurde bytegleich kopiert. Die Originalkonfiguration blieb unverändert und der ursprüngliche Dienst war nach dem Wechsel deaktiviert. In einem Negativtest stellte die Übernahme bei einem belegten Port die ursprüngliche Startart und den gestoppten Betriebszustand wieder her.

Das Modul aktualisierte den übernommenen Broker anschließend auf 2.1.4. Anmeldung und Retain-Nachricht funktionierten weiter. Ein erhöhtes Administratorkonto erstellte das vollständige Symcon-ZIP. Nach dem Entpacken in einen leeren Datenordner waren `settings.json`, die Passwort-Hashdatei, die MQTT-Datenbank und die Übernahmedaten bytegleich. Der Broker startete automatisch und lieferte die Retain-Nachricht sowie eine zwischengespeicherte QoS-1-Nachricht einer persistenten Sitzung aus.

Der frühere MQTT‑5-Klient wird im Repository **MQTT5Klient** weitergeführt. Seine bisherigen Entwicklungsnachweise bleiben im [Projektkontext von Testing 0.58](https://github.com/Burki24/Symcon_Mosqitto/blob/48d9819cd83f6d84101258094ac720b67548fd2e/PROJECT_CONTEXT.md) referenzierbar.

Beim lokalen Wechsel von der kombinierten Library zu beiden getrennten Libraries unter Symcon 9.0 blieben die Bibliotheks- und Instanz-ID des Brokers, seine Einstellungen, ACL, Passwort-Hashes und MQTT-Datenbank erhalten. Der Broker startete automatisch. Der vorhandene Klient erhielt die gespeicherte Retain-Nachricht und konnte weiter publizieren. Das galt auch beim Zwischenschritt mit einem Neustart nach dem Wechsel zur Broker-Library, bevor MQTT5Klient hinzugefügt wurde. Die Store-Installation selbst ist noch zu prüfen.

### TLS für den Broker und seine Bridges

In der isolierten Windows-VM mit Symcon 9.0 startete der importierte TLS-Listener und bestand den MQTT-Verbindungstest. Ein für den Start ungeeignetes importiertes Schlüsselpaar löste den Rückfall auf das bisherige Zertifikat aus. Eine Bridge übertrug eine Nachricht an einen Mosquitto-Peer, der ein Client-Zertifikat verlangte. Der automatisierte Windows-Test mit echten Broker-Prozessen prüfte außerdem eine unbekannte CA, die abgelehnte MQTT-Anmeldung über TLS und die Bindung der TLS-Profile an das konfigurierte Ziel.

Das Symcon-Vollbackup wurde bei gestopptem Dienst als ZIP erstellt und in ein leeres Datenverzeichnis entpackt. `settings.json`, die Listener-Dateien und die Dateien für Bridge-CA und Client-Zertifikat samt privaten Schlüsseln waren bytegleich. Die ursprünglichen Importpfade standen beim Restore nicht zur Verfügung. Beide Broker starteten automatisch. Der TLS-Listener lieferte eine gespeicherte Retain-Nachricht und die Bridge übertrug eine neue Nachricht. Die wiederhergestellten TLS-Dateien hatten geschützte NTFS-ACLs. Praxistests für TLS auf Raspberry Pi und SymBox stehen aus.

### Betriebsstatus der MQTT‑5-Bridges

In der isolierten Windows-VM mit Symcon 9.0 zeigte das Instanzformular drei gleichzeitige Verbindungen zum TLS-Ziel getrennt an. Eine Bridge übertrug eine MQTT-Nachricht, eine meldete die abgelehnte MQTT-Anmeldung und die dritte den Zertifikatsfehler. Beim Stopp des Ziels wechselte die erste Bridge mit einem neuen Zeitstempel auf getrennt. Beim Stopp des Quellbrokers zeigte die Tabelle den lokalen Stopp. Der automatisierte Windows-Test mit Mosquitto 2.1.4 prüft den letzten Fehler auch nach erfolgreicher Wiederverbindung.

Unter Linux x64 wurden der Start des Diagnosehelfers, die Statusabfrage und sein Ende beim Stopp des beobachteten Prozesses mit synthetischen Broker-Meldungen geprüft. Praxistests der Bridge-Diagnose auf Raspberry Pi und SymBox stehen aus.

### Last Will, Laufzeit-Abonnements und Broker-Konten

Der automatisierte Windows-Test mit Mosquitto 2.1.4 prüfte die verzögerte Will-Nachricht beim TCP-Abbruch und den geordneten MQTT-DISCONNECT. In der Symcon-9.0-Test-VM bestätigte der Broker die Laufzeit-Abonnements und Abmeldungen. Ein Laufzeit-Abonnement empfing auch nach einem Broker-Neustart Nachrichten. Bei der anschließenden geordneten Deaktivierung des Sockets erschien keine neue Will-Nachricht.

Der automatisierte Test prüfte unveränderte Passwort-Hashes beim Anlegen und Löschen anderer Konten sowie einen abgewiesenen Schreibversuch mit einem Lesekonto. In der Windows-VM enthielt das Symcon-Vollbackup `settings.json`, Passwortdatei, ACL und MQTT-Datenbank bytegleich. Die aus dem ZIP wiederhergestellten Broker-Dateien waren nach Autostart nutzbar. Das Lesekonto empfing eine gespeicherte Retain-Nachricht.

### Erweiterte Übernahme lokaler Broker

In der Windows-VM mit Symcon 9.0 erkannte die Vorschau bei einem Mosquitto-2.1.2-Dienst einen zusätzlichen TLS-Anschluss und eine vorhandene Bridge. Ein belegter Zusatzport löste den Rückfall aus und der vorherige Dienstzustand wurde wiederhergestellt. Nach der erfolgreichen Übernahme und nach dem Update auf Mosquitto 2.1.4 war der zusätzliche TLS-Anschluss mit den ursprünglichen Zugangsdaten erreichbar. Die aktive Konfiguration behielt die Bridge und ihre lokale Client-ID.

Der Restore des Vollbackup-ZIPs in ein leeres Symcon-Datenverzeichnis prüfte das Übernahmeprofil und seine TLS-Dateien per Prüfsumme. Der Broker startete automatisch. Retain-Nachrichten und eine vor der Übernahme zwischengespeicherte QoS-1-Nachricht wurden zugestellt. Der automatisierte Windows-Test prüft auch den Bridge-Verbindungsaufbau und den Start mit dem verwalteten TLS-Schlüssel nach Wegfall der Quelldatei. Für Raspberry Pi und SymOS wurde die erweiterte Konfigurationsprüfung automatisiert. Die Übernahme auf physischer Hardware steht für diese Erweiterung aus.

### Import einer vorhandenen Mosquitto-ACL

Der Dateiimport validiert die gesamte ACL und speichert die Regeln als normal bearbeitbare `TopicRules`. Der laufende Broker übernimmt sie beim Anwenden seiner Konfiguration. Bei der Broker-Übernahme fließt der Hash der Quelldatei in die Vorschauprüfung ein. Die übernommenen Regeln liegen im geschützten Übernahmeprofil und gelten ab dem ersten Start. Eine aktivierte editierbare ACL hat Vorrang. Beide Regelquellen verwenden denselben Renderer und die geschützte ACL-Datei im Instanzordner.

In der Windows-VM mit Symcon 9.0 zeigte die Übernahmevorschau die Zahl der ACL-Regeln. Der Broker wendete die übernommenen Rechte beim ersten Start und nach dem Update von Mosquitto 2.1.2 auf 2.1.4 an. Das Kopieren in die editierbare Liste und der separate Dateiimport funktionierten. Nach dem Anwenden erlaubte das importierte `%u`-Muster dem passenden MQTT-Benutzer das Publizieren.

### Vollbackup und Wiederherstellung für Modulversion 0.11

In beiden Test-VMs wurde ein vollständiges ZIP in einen leeren Symcon-Datenordner entpackt. `settings.json`, die Passwort-Hashdatei `credentials` und die MQTT-Datenbank `mosquitto.db` waren danach bytegleich. Instanzeinstellungen und Fehlerhistorie blieben erhalten. Beim Neustart des Symcon-Dienstes startete Mosquitto mit aktiviertem Autostart am gespeicherten Port und akzeptierte die bisherigen Zugangsdaten. Der Broker lieferte eine Retain-Nachricht und eine QoS-1-Nachricht aus, die während der Verbindungsunterbrechung in einer persistenten MQTT-3.1.1-Sitzung zwischengespeichert worden war.

- **Raspberry Pi ARM64.** Der erneute Test lief mit Modulversion 0.11 (`a1a5eca`) und Symcon 9.0-830 in einer isolierten ARM64-VM. Der wiederhergestellte Broker wies anonyme Anmeldungen und Anmeldungen mit falschem Passwort ab.
- **Windows x64.** Der Test lief auf Windows Server 2025 Core mit Symcon 9.0.0.969 und dem Quellstand `ba2071f`. Der anschließende Commit `a1a5eca` hob nur die Versionsmetadaten auf 0.11 an. Ein erhöhtes Administratorkonto konnte das vollständige ZIP nach dem Beenden des Symcon-Dienstes erstellen. Nach dem Restore und Symcon-Neustart konnte ein Standardkonto die Hashdatei und die MQTT-Datenbank nicht öffnen. Der Schutz der Hashdatei wurde auch mit ausgeschaltetem Broker-Autostart bestätigt.
- **Physische SymBox mit SymOS 9.** Der Praxistest steht aus. Dazu gehört auch der Backup- und Restore-Test über die Weboberfläche.

### Automatische Versionsmetadaten

`dev` ist der Arbeitsbranch. `main` ist der stabile Branch. Bei einem GitHub-Push auf `dev` prüft der [Versionsworkflow](.github/workflows/update-library-metadata.yml) das Modul und leitet über die zentrale ModuleCI-Action `version`, `build` und `date` in `library.json` aus den Quellcommits ab. Die Versionsänderung landet als eigener Bot-Commit auf `dev`.

Nach der Einrichtung des GitHub-Repositories benötigt der Workflow die Actions-Variable `HELPER_SYNC_APP_CLIENT_ID` und das Actions-Secret `HELPER_SYNC_APP_PRIVATE_KEY`. Die GitHub App muss Zugriff auf dieses Repository und Schreibrechte für Contents haben.

Die offizielle Formular-, Modul- und Locale-Schemavalidierung ist anwendbar. Das öffentlich verfügbare Bibliotheksschema führt Kompatibilitätsversionen bis 6.2. Für die Bibliotheksstruktur mit Symcon 9.0 gilt deshalb zusätzlich der Validator aus SymconStubs.

Der Praxistest in Symcon 9 umfasst das Öffnen der Instanz, den Installations-Timer, Zugangsdaten im Popup, Speichern und Anwenden des Ports, Start und Stopp unter dem Symcon-Dienstkonto sowie Autostart und geordnetes Ende. Für Tests auf einer bestehenden Symcon-Instanz gilt die jeweils erteilte Freigabe.

Fehler beim Entpacken oder beim ersten Programmstart können auch durch fehlende Windows-Laufzeitbibliotheken oder lokale Richtlinien ausgelöst werden. Broker-Hilfsprogramme geben ihre Rohdaten bewusst nicht an das Symcon-Log weiter.
