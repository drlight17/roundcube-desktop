<?php

namespace App\Services\Mail;

use RuntimeException;

class SmtpConnectionTester
{
    /** @var resource|null */
    protected $socket = null;

    /**
     * @param  array{host: string, port: int, encryption: string, username: string, password: string, verify_tls?: bool}  $settings
     */
    public function test(array $settings): void
    {
        $host = $settings['host'];
        $port = (int) $settings['port'];
        $encryption = $settings['encryption'];
        $verify = (bool) ($settings['verify_tls'] ?? true);

        $context = stream_context_create([
            'ssl' => [
                'verify_peer' => $verify,
                'verify_peer_name' => $verify,
                'allow_self_signed' => !$verify,
            ],
        ]);

        $remote = ($encryption === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $socket = @stream_socket_client($remote, $errorCode, $errorMessage, 20, STREAM_CLIENT_CONNECT, $context);

        if (!is_resource($socket)) {
            throw new RuntimeException("Unable to connect to SMTP server {$host}:{$port}: {$errorMessage}");
        }

        $this->socket = $socket;
        stream_set_timeout($socket, 20);

        try {
            $this->expect([220], 'greeting');

            $this->command('EHLO roundcube-desktop.local', [250]);
            $capabilities = $this->lastResponse;

            if ($encryption === 'starttls') {
                if (!str_contains(strtoupper($capabilities), 'STARTTLS')) {
                    throw new RuntimeException('The SMTP server does not offer STARTTLS.');
                }

                $this->command('STARTTLS', [220]);

                if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    throw new RuntimeException('Unable to negotiate TLS with the SMTP server.');
                }

                $this->command('EHLO roundcube-desktop.local', [250]);
                $capabilities = $this->lastResponse;
            }

            if ($settings['username'] !== '') {
                $this->authenticate($settings['username'], $settings['password'], $capabilities);
            }

            $this->write("QUIT\r\n");
        } finally {
            if (is_resource($socket)) {
                fclose($socket);
            }

            $this->socket = null;
        }
    }

    /**
     * @param  array{host: string, port: int, encryption: string, username?: string, password?: string, verify_tls?: bool}  $settings
     */
    public function detectMaxMessageSize(array $settings): ?int
    {
        $host = $settings['host'];
        $port = (int) $settings['port'];
        $encryption = $settings['encryption'];
        $verify = (bool) ($settings['verify_tls'] ?? true);

        $context = stream_context_create([
            'ssl' => [
                'verify_peer' => $verify,
                'verify_peer_name' => $verify,
                'allow_self_signed' => !$verify,
            ],
        ]);

        $remote = ($encryption === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $socket = @stream_socket_client($remote, $errorCode, $errorMessage, 20, STREAM_CLIENT_CONNECT, $context);

        if (!is_resource($socket)) {
            return null;
        }

        $this->socket = $socket;
        stream_set_timeout($socket, 20);

        try {
            $this->expect([220], 'greeting');
            $this->command('EHLO roundcube-desktop.local', [250]);
            $capabilities = $this->lastResponse;

            if ($encryption === 'starttls' && str_contains(strtoupper($capabilities), 'STARTTLS')) {
                $this->command('STARTTLS', [220]);

                if (stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    $this->command('EHLO roundcube-desktop.local', [250]);
                    $capabilities = $this->lastResponse;
                }
            }

            $this->write("QUIT\r\n");

            return self::parseMaxMessageSize($capabilities);
        } catch (\Throwable) {
            return null;
        } finally {
            if (is_resource($socket)) {
                fclose($socket);
            }

            $this->socket = null;
        }
    }

    public static function parseMaxMessageSize(string $capabilities): ?int
    {
        if (preg_match('/SIZE\s+(\d+)/i', $capabilities, $matches)) {
            $size = (int) $matches[1];

            return $size > 0 ? $size : null;
        }

        return null;
    }

    protected function authenticate(string $username, string $password, string $capabilities): void
    {
        $upper = strtoupper($capabilities);

        if (str_contains($upper, 'AUTH') && str_contains($upper, 'PLAIN')) {
            $this->command('AUTH PLAIN ' . base64_encode("\0{$username}\0{$password}"), [235]);

            return;
        }

        if (str_contains($upper, 'AUTH')) {
            $this->command('AUTH LOGIN', [334]);
            $this->command(base64_encode($username), [334]);
            $this->command(base64_encode($password), [235]);

            return;
        }

        throw new RuntimeException('The SMTP server does not advertise an authentication mechanism.');
    }

    protected string $lastResponse = '';

    protected function command(string $command, array $expectedCodes): void
    {
        $this->write($command . "\r\n");
        $this->expect($expectedCodes, $command);
    }

    protected function write(string $data): void
    {
        if (!is_resource($this->socket) || fwrite($this->socket, $data) === false) {
            throw new RuntimeException('Unable to write to the SMTP server.');
        }
    }

    protected function expect(array $expectedCodes, string $stage): void
    {
        $response = $this->readResponse();
        $this->lastResponse = $response;

        $code = (int) substr($response, 0, 3);

        if (!in_array($code, $expectedCodes, true)) {
            $detail = trim(substr($response, 3));

            throw new RuntimeException("SMTP {$stage} failed ({$code}): {$detail}");
        }
    }

    protected function readResponse(): string
    {
        $lines = [];

        while (true) {
            $line = fgets($this->socket, 515);

            if ($line === false) {
                $meta = stream_get_meta_data($this->socket);

                if (!empty($meta['timed_out'])) {
                    throw new RuntimeException('The SMTP server did not answer in time.');
                }

                throw new RuntimeException('The SMTP connection closed unexpectedly.');
            }

            $lines[] = rtrim($line, "\r\n");

            if (strlen($line) < 4 || $line[3] !== '-') {
                break;
            }
        }

        return implode("\n", $lines);
    }
}
