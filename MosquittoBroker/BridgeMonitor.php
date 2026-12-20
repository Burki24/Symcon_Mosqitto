<?php

declare(strict_types=1);

namespace Burki24\MosquittoBroker;

use RuntimeException;
use SensitiveParameter;

final class BridgeMonitor
{
    private const UNAVAILABLE = 'The local bridge monitor is unavailable.';
    private const RESPONSE_LIMIT = 1024 * 1024;

    public static function command(string $kernelDirectory): ?array
    {
        if (!filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN) || !in_array('http', stream_get_wrappers(), true)) {
            return null;
        }
        $architecture = strtolower(php_uname('m'));
        $name = match (PHP_OS_FAMILY) {
            'Windows' => in_array($architecture, ['amd64', 'x86_64'], true) ? 'windows-amd64.exe' : null,
            'Linux'   => match ($architecture) {
                'x86_64'            => 'linux-amd64',
                'aarch64', 'arm64'  => PHP_INT_SIZE === 8 ? 'linux-arm64' : 'linux-arm',
                'armv7l', 'armv8l'  => 'linux-arm',
                default             => null
            },
            default => null
        };
        $binary = __DIR__ . '/monitor-bin/' . $name;
        if ($name === null || !is_readable($binary) || !is_file($binary)) {
            return null;
        }
        if (PHP_OS_FAMILY === 'Windows') {
            return [self::windowsCopy($binary, $kernelDirectory)];
        }
        $shell = is_executable('/bin/bash') ? ['/bin/bash', '-p'] : ['/bin/sh'];
        if (!is_executable($shell[0]) || !is_readable('/proc/self/fd') || (!is_executable($binary) && !@chmod($binary, 0755))) {
            return null;
        }
        // The detached broker must not retain Symcon listeners after a kernel restart.
        return [...$shell, '-c', <<<'SH'
for entry in /proc/self/fd/*; do
    fd=${entry##*/}
    case "$fd" in
        0|1|2) ;;
        ''|*[!0-9]*) exit 1 ;;
        *) eval "exec $fd>&-" || exit 1 ;;
    esac
done
exec "$@"
SH,
            'mosquitto-monitor', $binary
        ];
    }

    public static function states(#[SensitiveParameter] array $worker): array
    {
        [$status, $body] = self::request($worker, '/status');
        $states = $status === 200 ? json_decode($body, true) : null;
        return is_array($states) ? $states : [];
    }

    public static function stop(#[SensitiveParameter] array $worker): void
    {
        self::request($worker, '/stop');
    }

    private static function request(#[SensitiveParameter] array $worker, string $path): array
    {
        $context = stream_context_create(['http' => [
            'method'          => 'POST',
            'header'          => ['Authorization: Bearer ' . $worker['Token'], 'Connection: close'],
            'protocol_version'=> 1.0,
            'ignore_errors'   => true,
            'follow_location' => 0,
            'timeout'         => 0.35
        ]]);
        $stream = @fopen('http://127.0.0.1:' . $worker['Port'] . $path, 'rb', false, $context);
        if ($stream === false) {
            throw new RuntimeException(self::UNAVAILABLE);
        }
        try {
            $metadata = stream_get_meta_data($stream);
            $body = stream_get_contents($stream, self::RESPONSE_LIMIT + 1);
            if ($body === false || strlen($body) > self::RESPONSE_LIMIT || stream_get_meta_data($stream)['timed_out']
                || !preg_match('~^HTTP/1\.[01] ([0-9]{3}) ~', $metadata['wrapper_data'][0] ?? '', $match)) {
                throw new RuntimeException(self::UNAVAILABLE);
            }
            return [(int) $match[1], $body];
        } finally {
            fclose($stream);
        }
    }

    private static function windowsCopy(string $binary, string $kernelDirectory): string
    {
        // A running monitor must not lock files in the installed library.
        $directory = rtrim($kernelDirectory, '/\\') . '/cache/MosquittoBroker';
        $hash = hash_file('sha256', $binary);
        if ($hash === false || (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory))) {
            throw new RuntimeException(self::UNAVAILABLE);
        }
        $cached = $directory . '/monitor-' . $hash . '.exe';
        if (@hash_file('sha256', $cached) !== $hash) {
            $temporary = $directory . '/.new-' . bin2hex(random_bytes(16));
            try {
                if (!@copy($binary, $temporary) || hash_file('sha256', $temporary) !== $hash
                    || (!@rename($temporary, $cached) && @hash_file('sha256', $cached) !== $hash)) {
                    throw new RuntimeException(self::UNAVAILABLE);
                }
            } finally {
                if (is_file($temporary)) {
                    @unlink($temporary);
                }
            }
        }
        foreach (glob($directory . '/monitor-*.exe') ?: [] as $older) {
            if ($older !== $cached && preg_match('~^monitor-[0-9a-f]{64}\.exe$~', basename($older))) {
                @unlink($older);
            }
        }
        return $cached;
    }
}
