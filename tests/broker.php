<?php

declare(strict_types=1);

use Burki24\MosquittoBroker\BridgeConfiguration;

function checkBrokerLastWill(int $port, #[SensitiveParameter] string $password): void
{
    $watch = mqttConnect($port, 5, 'mqtt-test', $password);
    stream_set_timeout($watch, 6);
    $topic = 'will-fixture/' . bin2hex(random_bytes(5));
    try {
        sendPacket($watch, 0x82, "\0\x01\0" . mqttString($topic . '/#') . "\0");
        check(readPacket($watch)[0] === 0x90, 'The Will subscriber must be ready.');
        $userProperties = "\x26" . mqttString('tag') . mqttString('first') . "\x26" . mqttString('tag') . mqttString('second');
        $willProperties = "\x18" . pack('N', 2) . "\x01\x01\x02" . pack('N', 60) . "\x03" . mqttString('text/plain')
            . "\x08" . mqttString($topic . '/response') . "\x09\x00\x02\x00\xff" . $userProperties;

        foreach ([false, true] as $graceful) {
            $connection = stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $error, 3);
            stream_set_timeout($connection, 3);
            $willTopic = $topic . ($graceful ? '/graceful' : '/abrupt');
            try {
                $connect = "\x00\x04MQTT\x05\xee\x00\x14\x05\x11\x00\x00\x00\x0a" . mqttString('will-' . bin2hex(random_bytes(4)))
                    . chr(strlen($willProperties)) . $willProperties . mqttString($willTopic) . mqttString('offline')
                    . mqttString('mqtt-test') . mqttString($password);
                sendPacket($connection, 0x10, $connect);
                [$header, $ack] = readPacket($connection);
                check($header === 0x20 && ($ack[1] ?? "\xff") === "\0", 'The Will connection was not established.');
                if ($graceful) {
                    sendPacket($connection, 0xe0, '');
                }
            } finally {
                fclose($connection);
            }
            $read = [$watch];
            $write = $error = null;
            check(stream_select($read, $write, $error, $graceful ? 3 : 0, $graceful ? 0 : 200000) === 0, 'Last Will must honor the delay and be suppressed on orderly disconnect.');
            if (!$graceful) {
                [$header, $body] = readPacket($watch);
                $prefix = mqttString($willTopic);
                check(($header & 0xfe) === 0x30 && str_starts_with($body, $prefix), 'The delayed Will must use the configured topic.');
                $offset = strlen($prefix);
                $length = ord($body[$offset]);
                $properties = substr($body, $offset + 1, $length);
                check(substr($body, $offset + 1 + $length) === 'offline', 'The delayed Will must carry the configured payload.');
                check(
                    str_contains($properties, "\x01\x01") && preg_match('/\x02\x00\x00\x00[\x01-\x3c]/s', $properties) === 1
                    && str_contains($properties, "\x03" . mqttString('text/plain'))
                    && str_contains($properties, "\x08" . mqttString($topic . '/response'))
                    && str_contains($properties, "\x09\x00\x02\x00\xff") && str_contains($properties, $userProperties),
                    'Mosquitto must forward the configured Will properties with the delayed message.'
                );
            }
        }
    } finally {
        fclose($watch);
    }
}

function checkBridgeConfiguration(): void
{
    $routes = [
        ['Name' => 'peer', 'Host' => '127.0.0.1', 'Port' => 1884, 'Direction' => 'both', 'QoS' => 1, 'Topic' => 'mesh/#', 'LocalPrefix' => 'a/'],
        ['Name' => 'peer', 'Host' => '127.0.0.1', 'Port' => 1884, 'Direction' => 'out', 'QoS' => 0, 'Topic' => 'telemetry/+']
    ];
    $config = BridgeConfiguration::render(json_encode($routes, JSON_THROW_ON_ERROR), '{}', 1883, 'test');
    check(
        substr_count($config, "connection peer\n") === 1 && str_contains($config, "bridge_protocol_version mqttv50\n")
        && str_contains($config, "topic mesh/# both 1 a/ \"\"\n") && str_contains($config, "topic telemetry/+ out 0\n"),
        'Bridge rules must share the MQTT 5 connection and preserve the prefixes and direction.'
    );
    $login = '{"peer":{"target":"127.0.0.1:1885","username":"test","password":"test-password"}}';
    $config = BridgeConfiguration::render(json_encode($routes, JSON_THROW_ON_ERROR), $login, 1883, 'test');
    check(!str_contains($config, 'remote_password'), 'Bridge credentials must not be sent to a changed destination.');
    foreach (['Port' => 1883, 'Host' => "broker\nlistener 9999", 'Topic' => 'mesh/#/unexpected'] as $field => $invalid) {
        $invalidRoute = [[$field => $invalid] + $routes[0]];
        try {
            BridgeConfiguration::render(json_encode($invalidRoute, JSON_THROW_ON_ERROR), '{}', 1883, 'test');
        } catch (RuntimeException) {
            continue;
        }
        check(false, 'An invalid bridge rule was accepted.');
    }
}

function checkBrokerBridge(array $definition, int $first, int $firstPort, #[SensitiveParameter] string $password): void
{
    [$testPortSocket, $secondPort] = availablePort(brokerListener: true);
    fclose($testPortSocket);
    $second = IPS\ObjectManager::registerObject(1);
    IPS\InstanceManager::createInstance($second, $definition);
    $directory = rtrim(IPS_GetKernelDir(), '/\\') . '/MosquittoBroker/' . $second;
    try {
        IPS_SetProperty($second, 'Port', $secondPort);
        IPS_ApplyChanges($second);
        IPS_RequestAction($second, 'InstallAndStart', 0);
        IPS_RequestAction($second, 'RunInstall', 0);
        $operationMessage = IPS\InstanceManager::getInstanceInterface($second)->formUpdates['OperationMessage']['caption'] ?? '';
        check(statusIs($second, IS_ACTIVE), "The second broker did not become active on port $secondPort: $operationMessage");

        $topic = 'bridge-test/' . bin2hex(random_bytes(5));
        $routes = [
            ['Name'     => 'peer', 'Host' => '127.0.0.1', 'Port' => $firstPort, 'Direction' => 'both', 'QoS' => 1,
                'Topic' => $topic . '/#', 'LocalPrefix' => 'second/', 'RemotePrefix' => 'first/']
        ];
        IPS_SetProperty($second, 'Bridges', json_encode($routes, JSON_THROW_ON_ERROR));
        IPS_ApplyChanges($second);
        IPS_RequestAction($second, 'SaveBridgeCredentials', json_encode(['name' => 'peer', 'username' => 'mqtt-test', 'password' => $password], JSON_THROW_ON_ERROR));
        IPS_RequestAction($second, 'Start', 0);
        check(statusIs($second, IS_ACTIVE) && statusIs($first, IS_ACTIVE), 'The bridge configuration did not apply.');
        $firstSocket = mqttConnect($firstPort, 5, 'mqtt-test', $password);
        $secondSocket = mqttConnect($secondPort, 5);
        try {
            sendPacket($firstSocket, 0x82, "\0\x01\0" . mqttString("first/$topic/from-second") . "\0");
            sendPacket($secondSocket, 0x82, "\0\x01\0" . mqttString("second/$topic/from-first") . "\0");
            check(readPacket($firstSocket)[0] === 0x90 && readPacket($secondSocket)[0] === 0x90, 'The bridge test subscribers were not ready.');
            $fromFirst = null;
            $fromSecond = null;
            $deadline = microtime(true) + 8;
            do {
                $readable = [];
                if ($fromSecond === null) {
                    sendPacket($secondSocket, 0x31, mqttString("second/$topic/from-second") . "\0second");
                    $readable[] = $firstSocket;
                }
                if ($fromFirst === null) {
                    sendPacket($firstSocket, 0x31, mqttString("first/$topic/from-first") . "\0first");
                    $readable[] = $secondSocket;
                }
                $write = $errors = null;
                stream_select($readable, $write, $errors, 0, 300000);
                foreach ($readable as $socket) {
                    if ($socket === $firstSocket) {
                        $fromSecond = readPacket($socket);
                    } else {
                        $fromFirst = readPacket($socket);
                    }
                }
            } while (($fromFirst === null || $fromSecond === null) && microtime(true) < $deadline);
            [$header, $payload] = $fromSecond ?? [0, ''];
            check(($header & 0xfe) === 0x30 && $payload === mqttString("first/$topic/from-second") . "\0second", 'The authenticated bridge did not forward the outgoing publication.');
            [$header, $payload] = $fromFirst ?? [0, ''];
            check(($header & 0xfe) === 0x30 && $payload === mqttString("second/$topic/from-first") . "\0first", 'The authenticated bridge did not forward the incoming publication.');
        } finally {
            fclose($firstSocket);
            fclose($secondSocket);
        }
        $online = awaitBridgeStatus($second, 'peer', 'Connected', '–');
        IPS_RequestAction($second, 'SaveBridgeCredentials', json_encode(['name' => 'peer', 'username' => 'mqtt-test', 'password' => 'wrong-bridge-test'], JSON_THROW_ON_ERROR));
        IPS_RequestAction($second, 'Start', 0);
        $rejected = awaitBridgeStatus($second, 'peer', 'Disconnected', 'The target broker rejected the bridge login.');
        check($online['since'] !== '–' && $rejected['since'] !== '–', 'The last actual state transition must be dated.');
        IPS_RequestAction($second, 'SaveBridgeCredentials', json_encode(['name' => 'peer', 'username' => 'mqtt-test', 'password' => $password], JSON_THROW_ON_ERROR));
        checkBrokerTls($first, $firstPort, $second, $secondPort, $directory, $password);
        checkImportedProfile($first, $firstPort, $second, $secondPort, $directory, $password);
    } finally {
        IPS_RequestAction($second, 'Stop', 0);
        IPS_DeleteInstance($second);
        resetTestDirectory($directory);
    }
}

function checkBrokerAccounts(int $instance, int $port, string $directory, #[SensitiveParameter] string $password): void
{
    $bob = bin2hex(random_bytes(12));
    $before = file_get_contents($directory . '/credentials');
    IPS_RequestAction($instance, 'SaveCredentials', json_encode(['username' => 'reader', 'password' => $bob], JSON_THROW_ON_ERROR));
    $credentials = file_get_contents($directory . '/credentials');
    check(str_contains($credentials, trim($before)) && str_contains($credentials, 'reader:$'), 'Adding an account must keep the original password hash.');
    IPS_SetProperty($instance, 'TopicRules', json_encode([
        ['User' => 'mqtt-test', 'Topic' => 'acl/allowed/#', 'Access' => 'readwrite'],
        ['User' => 'reader', 'Topic' => 'acl/allowed/#', 'Access' => 'read']
    ], JSON_THROW_ON_ERROR));
    IPS_SetProperty($instance, 'UseTopicAcl', true);
    IPS_ApplyChanges($instance);
    $sourceAcl = $directory . '/source-acl.txt';
    file_put_contents($sourceAcl, "# Source ACL\r\nuser mqtt-test\r\ntopic acl/allowed/#\r\ntopic deny acl/allowed/private\r\n"
        . "user reader\r\ntopic read acl/allowed/#\r\npattern write acl/personal/%u\r\n");
    IPS_RequestAction($instance, 'ImportTopicAcl', $sourceAcl);
    $imported = IPS_GetProperty($instance, 'TopicRules');
    check(count(json_decode($imported, true, flags: JSON_THROW_ON_ERROR)) === 4, 'The ACL import must populate editable topic and pattern rules.');
    file_put_contents($sourceAcl, "topic read example\nunknown rule\n");
    ob_start();
    try {
        IPS_RequestAction($instance, 'ImportTopicAcl', $sourceAcl);
        $problem = (string) ob_get_contents();
    } finally {
        ob_end_clean();
    }
    check(str_contains($problem, 'line 2') && IPS_GetProperty($instance, 'TopicRules') === $imported, 'A rejected ACL import must identify the line and keep all saved rules.');
    unlink($sourceAcl);
    IPS_RequestAction($instance, 'Start', 0);
    $configuration = file_get_contents($directory . '/mosquitto.conf');
    check(preg_match('/^certfile (tls-[0-9a-f]{64}\.pem)$/m', $configuration, $cert) === 1
        && preg_match('/^acl_file (acl-[0-9a-f]{64}\.conf)$/m', $configuration, $acl) === 1, 'The applied configuration must use the ACL and TLS files.');
    $ca = $directory . '/' . $cert[1];
    $file = $directory . '/' . $acl[1];
    $savedAcl = file_get_contents($file);
    $reader = mqttConnect($port, 5, 'reader', $bob, caFile: $ca);
    $publisher = mqttConnect($port, 5, 'mqtt-test', $password, caFile: $ca);
    try {
        $topic = 'acl/allowed/example';
        sendPacket($reader, 0x82, "\0\x01\0" . mqttString($topic) . "\0");
        check(readPacket($reader)[0] === 0x90, 'The read-only account must subscribe.');
        sendPacket($publisher, 0x30, mqttString($topic) . "\0permitted");
        check(readPacket($reader)[1] === mqttString($topic) . "\0permitted", 'The account must be able to read a permitted topic.');
        sendPacket($reader, 0x32, mqttString($topic) . "\0\x02\0denied");
        $ack = readPacket($reader);
        check($ack[0] === 0x40 && ($ack[1][2] ?? '') === "\x87", 'The read-only account must be denied publishing.');
        sendPacket($reader, 0x32, mqttString('acl/personal/reader') . "\0\x03\0allowed");
        $ack = readPacket($reader);
        check($ack[0] === 0x40 && in_array($ack[1][2] ?? "\0", ["\0", "\x10"], true), 'The global %u pattern must permit the matching account to publish.');
        sendPacket($publisher, 0x32, mqttString('acl/allowed/private') . "\0\x04\0denied");
        $ack = readPacket($publisher);
        check($ack[0] === 0x40 && ($ack[1][2] ?? '') === "\x87", 'The imported deny rule must take precedence over a broader grant.');
    } finally {
        fclose($reader);
        fclose($publisher);
    }
    IPS_RequestAction($instance, 'Stop', 0);
    IPS_RequestAction($instance, 'DeleteCredentials', 'reader');
    $after = file_get_contents($directory . '/credentials');
    check(!str_contains($after, 'reader:') && str_contains($after, trim($before)), 'Deleting one account must preserve the other account.');
    file_put_contents($directory . '/credentials', $credentials);
    file_put_contents($file, $savedAcl);
    IPS_RequestAction($instance, 'StartOnBoot', 0);
    check(statusIs($instance, IS_ACTIVE) && mqttConnectionTest($instance, 'reader', $bob) === 'MQTT connection successful.', 'Restored account and ACL files must remain usable at autostart.');
}

function checkImportedProfile(int $first, int $firstPort, int $second, int $secondPort, string $directory, #[SensitiveParameter] string $password): void
{
    [$reservation, $extra] = availablePort(brokerListener: true);
    fclose($reservation);
    $tls = createTlsFixture($directory, 'imported');
    $firstDirectory = rtrim(IPS_GetKernelDir(), '/\\') . '/MosquittoBroker/' . $first;
    $firstConfig = file_get_contents($firstDirectory . '/mosquitto.conf');
    preg_match('/^certfile (tls-[0-9a-f]{64}\.pem)$/m', $firstConfig, $match);
    $configuration = "listener $secondPort 127.0.0.1\nlistener $extra 127.0.0.1\ncertfile {$tls['certificate']}\nkeyfile {$tls['key']}\n"
        . "connection imported\naddress 127.0.0.1:$firstPort\nremote_clientid original-fixture-id\nbridge_protocol_version mqttv50\n"
        . "bridge_cafile $firstDirectory/{$match[1]}\nremote_username mqtt-test\nremote_password $password\ntopic import-fixture/# out 1\n";
    [, $profile] = \Burki24\MosquittoBroker\AdoptionProfile::split($configuration);
    $profile = \Burki24\MosquittoBroker\AdoptionProfile::snapshot($profile, static fn (string $path): string => $path);
    $parent = IPS\InstanceManager::getInstanceInterface($second);
    $broker = new ReflectionMethod($parent, 'broker')->invoke($parent);
    $acl = \Burki24\MosquittoBroker\TopicAcl::snapshot("user import-user\ntopic import-fixture/#\n");
    new ReflectionMethod($broker, 'saveAdoptionProfile')->invoke($broker, ['profile' => $profile, 'acl' => $acl]);
    $account = bin2hex(random_bytes(12));
    IPS_RequestAction($second, 'SaveCredentials', json_encode(['username' => 'import-user', 'password' => $account], JSON_THROW_ON_ERROR));
    IPS_SetProperty($second, 'Bridges', '[]');
    IPS_ApplyChanges($second);
    IPS_RequestAction($second, 'Start', 0);
    check(statusIs($second, IS_ACTIVE), 'The adopted TLS profile with a second listener and outgoing bridge must start.');
    check(str_contains($broker->appliedConfiguration(), "\nacl_file acl-"), 'The adopted rules must apply on the first start.');
    fclose(mqttConnect($secondPort, 5, 'import-user', $account));
    fclose(mqttConnect($extra, 5, 'import-user', $account, caFile: $tls['certificate']));
    awaitBridgeStatus($second, 'imported', 'Connected', '–');
    IPS_RequestAction($second, 'Stop', 0);
    rename($tls['key'], $tls['key'] . '.retired');
    IPS_RequestAction($second, 'Start', 0);
    check(statusIs($second, IS_ACTIVE), 'The adopted listeners must start with the managed key when the source path is gone.');
    IPS_RequestAction($second, 'EditAdoptedTopicAcl', 0);
    check(
        IPS_GetProperty($second, 'UseTopicAcl') && json_decode(IPS_GetProperty($second, 'TopicRules'), true) === $acl['rules'],
        'The adopted ACL must be editable without the original source file.'
    );
}

function awaitBridgeStatus(int $instance, string $name, string $state, string $error): array
{
    $module = IPS\InstanceManager::getInstanceInterface($instance);
    $last = [];
    $deadline = microtime(true) + 10;
    do {
        IPS_RequestAction($instance, 'CheckBroker', 0);
        $form = json_decode($module->GetConfigurationForm(), true, flags: JSON_THROW_ON_ERROR);
        foreach ($form['actions'] as $action) {
            if (($action['name'] ?? '') !== 'BridgeStatusPanel') {
                continue;
            }
            foreach ($action['items'][0]['values'] as $row) {
                if ($row['name'] === $name) {
                    $last = $row;
                }
            }
        }
        if (($last['state'] ?? '') === $state && ($last['error'] ?? '') === $error) {
            return $last;
        }
        usleep(250000);
    } while (microtime(true) < $deadline);
    throw new RuntimeException('Unexpected bridge status: ' . json_encode($last, JSON_THROW_ON_ERROR));
}

function createTlsFixture(string $directory, string $name): array
{
    $config = $directory . '/' . $name . '.cnf';
    file_put_contents($config, "[req]\ndistinguished_name=dn\n[dn]\n[extensions]\nsubjectAltName=IP:127.0.0.1\n");
    $options = ['config' => $config, 'private_key_bits' => 2048, 'digest_alg' => 'sha256', 'x509_extensions' => 'extensions'];
    $key = openssl_pkey_new($options);
    check($key !== false, 'The fixture TLS private key could not be generated.');
    $request = openssl_csr_new(['commonName' => 'localhost'], $key, $options);
    check($request !== false, 'The fixture TLS certificate request failed.');
    $certificate = openssl_csr_sign($request, null, $key, 1, $options, random_int(1, PHP_INT_MAX));
    check($certificate !== false, 'The fixture TLS certificate could not be signed.');
    $paths = ['certificate' => $directory . '/' . $name . '.crt', 'key' => $directory . '/' . $name . '.key'];
    check(openssl_pkey_export_to_file($key, $paths['key'], null, $options) && openssl_x509_export_to_file($certificate, $paths['certificate']), 'The fixture TLS files could not be written.');
    return $paths;
}

function checkBrokerTls(int $first, int $firstPort, int $second, int $secondPort, string $directory, #[SensitiveParameter] string $password): void
{
    $server = createTlsFixture($directory, 'server');
    $untrusted = createTlsFixture($directory, 'untrusted');
    $firstDirectory = rtrim(IPS_GetKernelDir(), '/\\') . '/MosquittoBroker/' . $first;
    $action = static function (int $instance, string $name, array $value): void
    {
        IPS_RequestAction($instance, $name, json_encode($value, JSON_THROW_ON_ERROR));
    };
    $action($first, 'ImportListenerTls', $server);
    IPS_SetProperty($first, 'UseTLS', true);
    IPS_ApplyChanges($first);
    IPS_RequestAction($first, 'Start', 0);
    check(statusIs($first, IS_ACTIVE), 'The TLS listener did not start.');
    check(mqttConnectionTest($first, 'mqtt-test', $password) === 'MQTT connection successful.', 'The console must test the active TLS listener.');
    check(mqttConnectionTest($first, 'mqtt-test', 'wrong-test-password') === 'The MQTT port is reachable, but the broker rejected the login.', 'TLS test must distinguish an authentication rejection.');
    $applied = file_get_contents($firstDirectory . '/mosquitto.conf');
    check(!str_contains($applied, $server['key']) && strlen($applied) > 0, 'The applied configuration must use the managed certificate and key, independent of the import source.');

    $firstSocket = mqttConnect($firstPort, 5, 'mqtt-test', $password, caFile: $server['certificate']);
    $secondSocket = null;
    try {
        $topic = 'tls-bridge/' . bin2hex(random_bytes(5));
        $route = ['Name' => 'peer', 'Host' => '127.0.0.1', 'Port' => $firstPort, 'Direction' => 'out', 'QoS' => 1, 'Topic' => $topic . '/#'];
        IPS_SetProperty($second, 'Bridges', json_encode([$route], JSON_THROW_ON_ERROR));
        IPS_ApplyChanges($second);
        $action($second, 'ImportBridgeTls', ['name' => 'peer', 'ca' => $untrusted['certificate']]);
        IPS_RequestAction($second, 'Start', 0);
        check(statusIs($second, IS_ACTIVE), 'A bridge handshake error must leave the local listener available.');
        awaitBridgeStatus($second, 'peer', 'Disconnected', 'TLS connection or certificate verification failed.');
        sendPacket($firstSocket, 0x82, "\0\x01\0" . mqttString($topic . '/#') . "\0");
        check(readPacket($firstSocket)[0] === 0x90, 'The TLS subscriber did not subscribe.');
        $secondSocket = mqttConnect($secondPort, 5);
        sendPacket($secondSocket, 0x30, mqttString($topic . '/untrusted') . "\0untrusted");
        $read = [$firstSocket];
        $write = $errors = null;
        check(stream_select($read, $write, $errors, 2) === 0, 'A bridge must reject a server whose certificate is not trusted.');
        fclose($secondSocket);
        $secondSocket = null;
        $action($second, 'ImportBridgeTls', ['name' => 'peer', 'ca' => $server['certificate'], ...$untrusted]);
        IPS_RequestAction($second, 'Start', 0);
        check(statusIs($second, IS_ACTIVE), 'A bridge with an imported CA and certificate pair failed to start.');
        $secondSocket = mqttConnect($secondPort, 5);
        $published = false;
        $deadline = microtime(true) + 10;
        do {
            sendPacket($secondSocket, 0x30, mqttString($topic . '/trusted') . "\0trusted");
            $read = [$firstSocket];
            $write = $errors = null;
            if (stream_select($read, $write, $errors, 0, 250000) === 1) {
                $published = readPacket($firstSocket)[1] === mqttString($topic . '/trusted') . "\0trusted";
            }
        } while (!$published && microtime(true) < $deadline);
        check($published, 'The TLS bridge did not deliver the authenticated publication.');
        awaitBridgeStatus($second, 'peer', 'Connected', 'TLS connection or certificate verification failed.');
        IPS_SetProperty($second, 'Bridges', json_encode([['Host' => 'localhost'] + $route], JSON_THROW_ON_ERROR));
        IPS_ApplyChanges($second);
        check(statusIs($second, 204), 'Changing a TLS bridge target must require a new import and must not downgrade the active route to TCP.');
    } finally {
        fclose($firstSocket);
        if (is_resource($secondSocket)) {
            fclose($secondSocket);
        }
    }

    ob_start();
    $action($first, 'ImportListenerTls', ['certificate' => $server['certificate'], 'key' => $untrusted['key']]);
    $message = ob_get_clean();
    check(str_contains($message, 'must match') && file_get_contents($firstDirectory . '/mosquitto.conf') === $applied, 'The mismatched key must be rejected before the active TLS settings are touched.');
    check(mqttConnectionTest($first, 'mqtt-test', $password) === 'MQTT connection successful.', 'The former TLS listener must remain available after an invalid import.');
}
