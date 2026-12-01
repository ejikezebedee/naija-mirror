<?php

namespace App\Services\Media;

/**
 * Streams a file to clamd using the INSTREAM protocol. When ClamAV is not enabled or
 * not reachable the result is 'unavailable' / 'error' — never 'clean'.
 */
class ClamAvScanner implements MalwareScanner
{
    public function scan(string $absolutePath): array
    {
        $config = config('media.clamav');
        if (! $config['enabled']) {
            return ['status' => 'unavailable', 'detail' => 'No malware scanner configured'];
        }

        $socket = @stream_socket_client('tcp://'.$config['host'].':'.$config['port'], $errno, $error, $config['timeout']);
        if ($socket === false) {
            return ['status' => 'error', 'detail' => 'Scanner unreachable'];
        }
        // Large files (podcast audio, up to hundreds of MB) take longer to stream and scan: allow at least
        // one second per 2 MB on top of the configured timeout.
        $timeout = (int) $config['timeout'] + (int) ceil(((int) @filesize($absolutePath)) / 2_000_000);

        try {
            stream_set_timeout($socket, $timeout);
            fwrite($socket, "zINSTREAM\0");
            $handle = fopen($absolutePath, 'rb');
            while (! feof($handle)) {
                $chunk = fread($handle, 8192);
                if ($chunk === '' || $chunk === false) {
                    break;
                }
                fwrite($socket, pack('N', strlen($chunk)).$chunk);
            }
            fclose($handle);
            fwrite($socket, pack('N', 0));
            $reply = trim((string) stream_get_contents($socket), "\0\r\n ");
        } finally {
            fclose($socket);
        }

        if (str_ends_with($reply, 'OK') && ! str_contains($reply, 'FOUND')) {
            return ['status' => 'clean', 'detail' => 'ClamAV'];
        }
        if (str_contains($reply, 'FOUND')) {
            return ['status' => 'infected', 'detail' => mb_substr($reply, 0, 250)];
        }

        return ['status' => 'error', 'detail' => mb_substr($reply ?: 'Empty scanner reply', 0, 250)];
    }
}
