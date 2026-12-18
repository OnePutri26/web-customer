<?php
declare(strict_types=1);

/**
 * Klien RouterOS API (MikroTik) minimal, tanpa library tambahan.
 * Mendukung login RouterOS >= 6.43 (plain) dan login lama (challenge MD5).
 * Port default: 8728 (api) atau 8729 (api-ssl).
 */
final class RouterOsApi
{
    /** @var resource|null */
    private $socket = null;

    public function connect(
        string $host,
        int $port,
        string $user,
        string $password,
        float $timeout = 3.0,
        bool $ssl = false,
        bool $sslVerify = true
    ): void {
        $context = stream_context_create([
            'ssl' => [
                'verify_peer'      => $sslVerify,
                'verify_peer_name' => $sslVerify,
            ],
        ]);

        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client(
            ($ssl ? 'ssl://' : 'tcp://') . $host . ':' . $port,
            $errno,
            $errstr,
            $timeout,
            STREAM_CLIENT_CONNECT,
            $context
        );

        if (!is_resource($socket)) {
            throw new RuntimeException("Koneksi RouterOS gagal: {$errstr} ({$errno})");
        }

        $this->socket = $socket;
        stream_set_timeout($this->socket, (int) ceil($timeout));

        $reply = $this->command('/login', ['name' => $user, 'password' => $password]);

        /* RouterOS lama (< 6.43) membalas dengan challenge "ret". */
        $challenge = $reply[0]['ret'] ?? null;
        if (is_string($challenge) && $challenge !== '') {
            $hash = md5(chr(0) . $password . pack('H*', $challenge));
            $this->command('/login', ['name' => $user, 'response' => '00' . $hash]);
        }
    }

    public function close(): void
    {
        if (is_resource($this->socket)) {
            @fclose($this->socket);
        }
        $this->socket = null;
    }

    public function __destruct()
    {
        $this->close();
    }

    /**
     * Kirim perintah dan kembalikan daftar baris (!re / !done yang berisi data).
     *
     * @param array<string, string> $attributes  =nama=nilai
     * @param array<string, string> $queries     ?nama=nilai
     * @return array<int, array<string, string>>
     */
    public function command(string $command, array $attributes = [], array $queries = []): array
    {
        if (!is_resource($this->socket)) {
            throw new RuntimeException('RouterOS belum terhubung.');
        }

        $this->writeWord($command);
        foreach ($attributes as $key => $value) {
            $this->writeWord('=' . $key . '=' . $value);
        }
        foreach ($queries as $key => $value) {
            $this->writeWord('?' . $key . '=' . $value);
        }
        $this->writeWord('');

        $rows = [];
        $trap = null;

        while (true) {
            $sentence = $this->readSentence();
            $type = array_shift($sentence) ?? '';
            $data = $this->parseAttributes($sentence);

            if ($type === '!re') {
                $rows[] = $data;
            } elseif ($type === '!trap') {
                $trap = $data['message'] ?? 'Perintah RouterOS ditolak.';
            } elseif ($type === '!fatal') {
                $this->close();
                throw new RuntimeException('RouterOS fatal: ' . implode(' ', $sentence));
            } elseif ($type === '!done') {
                if ($data !== []) {
                    $rows[] = $data;
                }
                break;
            }
        }

        if ($trap !== null) {
            throw new RuntimeException('RouterOS: ' . $trap);
        }

        return $rows;
    }

    /** @param string[] $words */
    private function parseAttributes(array $words): array
    {
        $data = [];
        foreach ($words as $word) {
            if ($word === '' || $word[0] !== '=') {
                continue;
            }
            $pos = strpos($word, '=', 1);
            if ($pos === false) {
                $data[substr($word, 1)] = '';
            } else {
                $data[substr($word, 1, $pos - 1)] = substr($word, $pos + 1);
            }
        }
        return $data;
    }

    /** @return string[] */
    private function readSentence(): array
    {
        $words = [];
        while (true) {
            $word = $this->readWord();
            if ($word === '') {
                return $words;
            }
            $words[] = $word;
        }
    }

    private function writeWord(string $word): void
    {
        $length = strlen($word);

        if ($length < 0x80) {
            $prefix = chr($length);
        } elseif ($length < 0x4000) {
            $length |= 0x8000;
            $prefix = chr(($length >> 8) & 0xFF) . chr($length & 0xFF);
        } elseif ($length < 0x200000) {
            $length |= 0xC00000;
            $prefix = chr(($length >> 16) & 0xFF) . chr(($length >> 8) & 0xFF) . chr($length & 0xFF);
        } elseif ($length < 0x10000000) {
            $length |= 0xE0000000;
            $prefix = pack('N', $length);
        } else {
            $prefix = chr(0xF0) . pack('N', $length);
        }

        $payload = $prefix . $word;
        $written = 0;
        $total = strlen($payload);
        while ($written < $total) {
            $result = @fwrite($this->socket, substr($payload, $written));
            if ($result === false || $result === 0) {
                throw new RuntimeException('Gagal mengirim data ke RouterOS.');
            }
            $written += $result;
        }
    }

    private function readWord(): string
    {
        $first = ord($this->readExact(1));

        if (($first & 0x80) === 0x00) {
            $length = $first;
        } elseif (($first & 0xC0) === 0x80) {
            $length = (($first & 0x3F) << 8) + ord($this->readExact(1));
        } elseif (($first & 0xE0) === 0xC0) {
            $bytes = $this->readExact(2);
            $length = (($first & 0x1F) << 16) + (ord($bytes[0]) << 8) + ord($bytes[1]);
        } elseif (($first & 0xF0) === 0xE0) {
            $bytes = $this->readExact(3);
            $length = (($first & 0x0F) << 24) + (ord($bytes[0]) << 16) + (ord($bytes[1]) << 8) + ord($bytes[2]);
        } elseif ($first === 0xF0) {
            $length = unpack('N', $this->readExact(4))[1];
        } else {
            throw new RuntimeException('Format balasan RouterOS tidak dikenal.');
        }

        return $length > 0 ? $this->readExact($length) : '';
    }

    private function readExact(int $length): string
    {
        $buffer = '';
        while (strlen($buffer) < $length) {
            $chunk = @fread($this->socket, $length - strlen($buffer));
            if ($chunk === false || $chunk === '') {
                $meta = stream_get_meta_data($this->socket);
                throw new RuntimeException(
                    !empty($meta['timed_out']) ? 'RouterOS tidak merespons (timeout).' : 'Koneksi RouterOS terputus.'
                );
            }
            $buffer .= $chunk;
        }
        return $buffer;
    }
}