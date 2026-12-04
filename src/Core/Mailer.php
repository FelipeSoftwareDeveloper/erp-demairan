<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * Sends plain-text e-mail. Uses SMTP (implicit TLS on 465 or STARTTLS on 587, AUTH LOGIN)
 * when MAIL_HOST is set, otherwise PHP's mail(). No dependencies.
 *
 * Config (config/app.php → mail): host, port, encryption (ssl|tls|none), username, password, from, from_name.
 */
final class Mailer
{
    /** @param array<string, mixed> $config */
    public function __construct(private readonly array $config)
    {
    }

    public function configured(): bool
    {
        return ($this->config['from'] ?? '') !== '';
    }

    public function send(string $to, string $subject, string $body): void
    {
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Destinatário inválido.');
        }
        $from = (string) ($this->config['from'] ?? '');
        if ($from === '' || !filter_var($from, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('MAIL_FROM não configurado.');
        }

        $headers = [
            'Date' => date('r'),
            'From' => self::address($from, (string) ($this->config['from_name'] ?? 'ERP')),
            'To' => $to,
            'Subject' => self::encode($subject),
            'Message-ID' => '<' . bin2hex(random_bytes(12)) . '@' . substr(strrchr($from, '@'), 1) . '>',
            'MIME-Version' => '1.0',
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Transfer-Encoding' => 'quoted-printable',
            'Auto-Submitted' => 'auto-generated',
        ];
        $encodedBody = quoted_printable_encode(str_replace(["\r\n", "\r"], "\n", $body));

        if (($this->config['host'] ?? '') === '') {
            $extra = $headers;
            unset($extra['To'], $extra['Subject']);
            $lines = array_map(static fn ($k, $v) => "$k: $v", array_keys($extra), $extra);
            if (!mail($to, $headers['Subject'], $encodedBody, implode("\r\n", $lines), '-f' . $from)) {
                throw new RuntimeException('mail() recusou a mensagem.');
            }
            return;
        }
        $this->smtp($from, $to, $headers, $encodedBody);
    }

    /** @param array<string, string> $headers */
    private function smtp(string $from, string $to, array $headers, string $body): void
    {
        $host = (string) $this->config['host'];
        $port = (int) ($this->config['port'] ?? 465);
        $encryption = (string) ($this->config['encryption'] ?? ($port === 465 ? 'ssl' : 'tls'));
        $remote = ($encryption === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $context = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host]]);

        $socket = @stream_socket_client($remote, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $context);
        if (!$socket) {
            throw new RuntimeException("SMTP: não conectou em $host:$port ($errstr).");
        }
        stream_set_timeout($socket, 15);

        try {
            $this->expect($socket, 220);
            $ehlo = 'EHLO ' . (gethostname() ?: 'localhost');
            $this->command($socket, $ehlo, 250);
            if ($encryption === 'tls') {
                $this->command($socket, 'STARTTLS', 220);
                if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) {
                    throw new RuntimeException('SMTP: STARTTLS falhou.');
                }
                $this->command($socket, $ehlo, 250);
            }
            if (($this->config['username'] ?? '') !== '') {
                $this->command($socket, 'AUTH LOGIN', 334);
                $this->command($socket, base64_encode((string) $this->config['username']), 334);
                $this->command($socket, base64_encode((string) $this->config['password']), 235, 'SMTP: usuário ou senha recusados.');
            }
            $this->command($socket, "MAIL FROM:<$from>", 250);
            $this->command($socket, "RCPT TO:<$to>", [250, 251]);
            $this->command($socket, 'DATA', 354);

            $message = '';
            foreach ($headers as $name => $value) {
                $message .= "$name: $value\r\n";
            }
            $message .= "\r\n" . str_replace("\n", "\r\n", $body);
            // Dot-stuffing: a line starting with "." must be doubled.
            $message = preg_replace('/^\./m', '..', $message);
            $this->command($socket, $message . "\r\n.", 250);
            $this->command($socket, 'QUIT', 221);
        } finally {
            fclose($socket);
        }
    }

    /** @param resource $socket @param int|list<int> $expected */
    private function command($socket, string $line, int|array $expected, ?string $error = null): void
    {
        fwrite($socket, $line . "\r\n");
        $this->expect($socket, $expected, $error);
    }

    /** @param resource $socket @param int|list<int> $expected */
    private function expect($socket, int|array $expected, ?string $error = null): void
    {
        $response = '';
        while (($line = fgets($socket, 1024)) !== false) {
            $response .= $line;
            if (isset($line[3]) && $line[3] === ' ') {
                break; // last line of a (possibly multi-line) reply
            }
        }
        $code = (int) substr($response, 0, 3);
        if (!in_array($code, (array) $expected, true)) {
            throw new RuntimeException($error ?? 'SMTP: resposta inesperada: ' . trim(substr($response, 0, 200)));
        }
    }

    private static function encode(string $text): string
    {
        return preg_match('/[^\x20-\x7E]/', $text) ? '=?UTF-8?B?' . base64_encode($text) . '?=' : $text;
    }

    private static function address(string $email, string $name): string
    {
        return $name === '' ? $email : self::encode($name) . " <$email>";
    }
}
