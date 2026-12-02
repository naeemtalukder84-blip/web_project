<?php
/**
 * Minimal SMTP client (no Composer / no external library needed).
 * Supports STARTTLS (587), implicit SSL (465) and AUTH LOGIN.
 * sendBatch() sends many messages over ONE connection (used for "new post" notifications).
 */
class SimpleSmtp
{
    private $fp;
    private string $host = 'localhost';

    /** Send a single email. */
    public function send(string $to, string $subject, string $html, string $text): void
    {
        $this->sendBatch([['to' => $to, 'subject' => $subject, 'html' => $html, 'text' => $text]], true);
    }

    /**
     * Send many emails over one connection.
     * Returns [sentCount, [errors]]. If $strict is true the first error is thrown instead.
     */
    public function sendBatch(array $messages, bool $strict = false): array
    {
        $sent = 0;
        $errors = [];
        $this->connect();
        try {
            foreach ($messages as $m) {
                try {
                    $this->deliver($m['to'], $m['subject'], $m['html'], $m['text']);
                    $sent++;
                } catch (Throwable $ex) {
                    if ($strict) {
                        throw $ex;
                    }
                    $errors[] = $m['to'] . ': ' . $ex->getMessage();
                    // try to recover the session for the next recipient
                    try {
                        $this->cmd('RSET', '250');
                    } catch (Throwable $e2) {
                        $this->close();
                        $this->connect();
                    }
                }
            }
            $this->quit();
        } finally {
            $this->close();
        }
        return [$sent, $errors];
    }

    private function connect(): void
    {
        $secure = SMTP_SECURE;
        $remote = ($secure === 'ssl' ? 'ssl://' : 'tcp://') . SMTP_HOST . ':' . SMTP_PORT;
        $ctx = stream_context_create(['ssl' => [
            'verify_peer' => SMTP_VERIFY_PEER,
            'verify_peer_name' => SMTP_VERIFY_PEER,
            'allow_self_signed' => !SMTP_VERIFY_PEER,
        ]]);
        $this->fp = @stream_socket_client($remote, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ctx);
        if (!$this->fp) {
            throw new RuntimeException("Cannot connect to SMTP server: $errstr ($errno)");
        }
        stream_set_timeout($this->fp, 20);
        $this->host = $_SERVER['SERVER_NAME'] ?? 'localhost';

        $this->expect('220');
        $this->cmd('EHLO ' . $this->host, '250');
        if ($secure === 'tls') {
            $this->cmd('STARTTLS', '220');
            if (!stream_socket_enable_crypto($this->fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new RuntimeException('Could not start TLS encryption.');
            }
            $this->cmd('EHLO ' . $this->host, '250');
        }
        $this->cmd('AUTH LOGIN', '334');
        $this->cmd(base64_encode(SMTP_USER), '334');
        $this->cmd(base64_encode(SMTP_PASS), '235');
    }

    private function deliver(string $to, string $subject, string $html, string $text): void
    {
        $this->cmd('MAIL FROM:<' . MAIL_FROM . '>', '250');
        $this->cmd("RCPT TO:<$to>", ['250', '251']);
        $this->cmd('DATA', '354');

        $boundary = 'b' . bin2hex(random_bytes(8));
        $headers  = 'Date: ' . date('r') . "\r\n";
        $headers .= 'From: =?UTF-8?B?' . base64_encode(MAIL_FROM_NAME) . '?= <' . MAIL_FROM . ">\r\n";
        $headers .= "To: <$to>\r\n";
        $headers .= 'Subject: =?UTF-8?B?' . base64_encode($subject) . "?=\r\n";
        $headers .= 'Message-ID: <' . bin2hex(random_bytes(8)) . '@' . $this->host . ">\r\n";
        $headers .= "MIME-Version: 1.0\r\n";
        $headers .= "Content-Type: multipart/alternative; boundary=\"$boundary\"\r\n";

        $body  = "--$boundary\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n";
        $body .= chunk_split(base64_encode($text));
        $body .= "--$boundary\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n";
        $body .= chunk_split(base64_encode($html));
        $body .= "--$boundary--\r\n";

        $message = $headers . "\r\n" . $body;
        $message = preg_replace('/^\./m', '..', $message); // dot-stuffing
        fwrite($this->fp, $message . "\r\n.\r\n");
        $this->expect('250');
    }

    private function quit(): void
    {
        try {
            $this->cmd('QUIT', '221');
        } catch (Throwable $e) {
            // ignore
        }
    }

    private function close(): void
    {
        if (is_resource($this->fp)) {
            fclose($this->fp);
        }
        $this->fp = null;
    }

    private function read(): string
    {
        $data = '';
        while (($line = fgets($this->fp, 515)) !== false) {
            $data .= $line;
            if (strlen($line) < 4 || $line[3] === ' ') {
                break;
            }
        }
        return $data;
    }

    private function expect($codes): string
    {
        $reply = $this->read();
        if (!in_array(substr($reply, 0, 3), (array)$codes, true)) {
            throw new RuntimeException('SMTP error: ' . trim($reply));
        }
        return $reply;
    }

    private function cmd(string $command, $codes): string
    {
        fwrite($this->fp, $command . "\r\n");
        return $this->expect($codes);
    }
}
