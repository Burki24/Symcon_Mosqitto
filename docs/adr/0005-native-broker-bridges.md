# Native MQTT‑5-Bridges

## Kontext

Die Library verwaltet lokale Mosquitto-Installationen. Ein Broker kann ausgewählte Topics mit einem zweiten Broker austauschen. Client und Socket werden als eigenes Paket MQTT5Klient geführt.

## Entscheidung

- Die Broker-Instanz rendert die Regeln in die bestehende Mosquitto-Konfigurationsdatei. Pro Zielverbindung gibt es einen nativen Bridge-Block mit `bridge_protocol_version mqttv50`. Start, Rollback, Autostart und Wartung verwenden den bestehenden Broker-Lebenszyklus.
- Für eine lokale Broker-Kopplung verwendet die Bridge die Loopback-Adresse und den Port der zweiten Instanz. Je nach Topic wird in eine oder beide Richtungen weitergeleitet.
- Bridge-Zielpasswörter stehen in den Symcon-Attributen und in der geschützten Mosquitto-Konfiguration. Das Vollbackup umfasst beide Ablagen. In Diagnose- und Statusdaten erscheinen nur die Brokerzustände und MQTT-Reason-Codes.
- Listener- und Bridge-TLS verwenden importierte PEM-Dateien. Die Instanz legt sie unter geschützten, aus dem Dateiinhalt abgeleiteten Namen im Broker-Instanzordner ab. Die TLS-Profile verweisen auf diese Namen. Die aktive Konfiguration hält bei einem Wechsel weiterhin ihre bisherigen Dateien, bis der Neustart erfolgreich war. Der Vollbackup-Restore benötigt die ursprünglichen Importpfade nicht. Beim Symcon-Start werden die Rechte der importierten Dateien wiederhergestellt.
- Für den lokalen TLS-Verbindungstest vergleicht der Broker das vorgelegte Zertifikat vor dem MQTT-CONNECT mit dem aktiven importierten Zertifikat. Ausgehende Bridges prüfen die konfigurierte CA und den Zielhost mit Mosquitto. Ein TLS-Fehler am entfernten Ziel lässt den lokalen Listener verfügbar.
- Bei angewendeten Bridges startet die Instanz den Broker über den eigenen Bridge-Monitor. Er liest Mosquitto-Meldungen aus einer Pipe und liefert pro Bridge ausschließlich Verbindungszustand, Zeitpunkt und bekannte Fehlerkategorie über einen authentifizierten Loopback-Endpunkt. Der Broker behält seine eigenen Prozess- und Stoppmechanismen. Beim Broker-Stopp beendet sich auch der Helfer.

Der Monitor und die ACL-Validierung gehören zur Broker-Library. Die bisherige Library-GUID, die Modul-GUID und der Broker-Instanzordner bleiben erhalten. Die Übergabe der bestehenden Client- und Socket-Instanzen an MQTT5Klient muss vor dem Wechsel der Store-Pakete geprüft werden.
