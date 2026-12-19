<?php

declare(strict_types=1);

namespace app\tests\unit\services\ldap;

/**
 * A minimal LDAP server in a child process, so that tests drive the real
 * PhpLdapClient (PHP's ldap extension, libldap) without a directory.
 *
 * It speaks just enough LDAPv3 (RFC 4511, BER encoded) for a simple bind and
 * a search: every bind request takes the next result code of `binds`
 * (default 0, success), or the code and diagnostic message of an entry
 * `['code' => int, 'message' => string]` (Active Directory's sub-codes), every search request the next answer of `searches`
 * (default: no entry), an unbind request ends the connection. Other requests
 * get no answer. It serves one connection after another until stopped.
 *
 * A search answer is `['code' => int, 'message' => string, 'entries' => list<array{dn: string, attrs: array<string, list<string>>}>]`,
 * each key optional: the entries come first, then the result with the code
 * (0 success, 4 size limit exceeded, 32 no such object, ...). As Active
 * Directory, an answer with `paged` answers a request without the paged
 * results control (1.2.840.113556.1.4.319) with `Size limit exceeded` (4)
 * and no entry; `cookie` answers that control with the cookie of the next
 * page; `expectCookie` answers a request whose control does not carry that
 * cookie with code 53; `base` answers a request that does not search under
 * that base with `No such object` (32); `requires` (a list of strings)
 * answers a request that does not carry each as an octet string (an
 * attribute it asks for, the value of an equality filter) with code 53 and
 * the missing one; `drop` closes the connection without an answer, as a
 * domain controller that restarts does, and the server waits for the next;
 * `hang` gives no answer and keeps the connection, as a domain controller
 * that took the connection and stopped answering does. A bind entry `'hang'`
 * or `'drop'` does the same to a bind. A StartTLS request gets no answer.
 */
final class FakeLdapServer
{
    private const TAG_SEQUENCE = 0x30;
    private const TAG_SET = 0x31;
    private const TAG_INTEGER = 0x02;
    private const TAG_ENUMERATED = 0x0A;
    private const TAG_OCTET_STRING = 0x04;
    private const OP_BIND_REQUEST = 0x60;
    private const OP_BIND_RESPONSE = 0x61;
    private const OP_UNBIND_REQUEST = 0x42;
    private const OP_SEARCH_REQUEST = 0x63;
    private const OP_SEARCH_ENTRY = 0x64;
    private const OP_SEARCH_DONE = 0x65;
    private const TAG_CONTROLS = 0xA0;
    public const PAGED_RESULTS_OID = '1.2.840.113556.1.4.319';

    /** @var resource */
    private $process;

    /** @var array<int, resource> */
    private array $pipes;

    public readonly int $port;

    /**
     * @param resource $process
     * @param array<int, resource> $pipes
     */
    private function __construct($process, array $pipes, int $port)
    {
        $this->process = $process;
        $this->pipes = $pipes;
        $this->port = $port;
    }

    /**
     * @param array{binds?: list<int|string|array{code: int, message: string}>, searches?: list<array<string, mixed>>, tls?: array{cert: string, key: string}} $script
     */
    public static function start(array $script): self
    {
        $code = 'require ' . var_export(dirname(__DIR__, 4) . '/vendor/autoload.php', true) . ';'
            . ' ' . self::class . '::serve(' . var_export($script, true) . ');';
        $process = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new \RuntimeException('could not start the fake LDAP server');
        }
        $address = trim((string)fgets($pipes[1]));
        if (preg_match('/^127\.0\.0\.1:(\d+)$/', $address, $m) !== 1) {
            throw new \RuntimeException("fake LDAP server did not report its address: {$address}");
        }

        return new self($process, $pipes, (int)$m[1]);
    }

    public function stop(): void
    {
        if (!is_resource($this->process)) {
            return;
        }
        proc_terminate($this->process);
        foreach ($this->pipes as $pipe) {
            fclose($pipe);
        }
        proc_close($this->process);
    }

    /**
     * The server loop, run in the child process by start().
     *
     * @param array{binds?: list<int|string|array{code: int, message: string}>, searches?: list<array<string, mixed>>, tls?: array{cert: string, key: string}} $script
     */
    public static function serve(array $script): void
    {
        $tls = $script['tls'] ?? null;
        $context = stream_context_create(is_array($tls) ? ['ssl' => ['local_cert' => $tls['cert'], 'local_pk' => $tls['key']]] : []);
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
        if ($server === false) {
            fwrite(STDOUT, "error: {$errstr}\n");
            return;
        }
        fwrite(STDOUT, stream_socket_get_name($server, false) . "\n");
        fflush(STDOUT);
        $binds = $script['binds'] ?? [];
        $searches = $script['searches'] ?? [];
        while (($conn = stream_socket_accept($server, 30)) !== false) {
            // LDAPS: the handshake first; a client that refuses the
            // certificate ends it, and the server waits for the next one.
            if (is_array($tls) && stream_socket_enable_crypto($conn, true, STREAM_CRYPTO_METHOD_TLS_SERVER) !== true) {
                fclose($conn);
                continue;
            }
            while (($request = self::readRequest($conn)) !== null) {
                [$id, $op, $body] = $request;
                if ($op === self::OP_UNBIND_REQUEST) {
                    break;
                }
                if ($op === self::OP_BIND_REQUEST) {
                    $bind = array_shift($binds) ?? 0;
                    if ($bind === 'hang') {
                        continue;
                    }
                    if ($bind === 'drop') {
                        break;
                    }
                    [$code, $message] = is_array($bind) ? [$bind['code'], $bind['message']] : [$bind, ''];
                    fwrite($conn, self::message($id, self::result(self::OP_BIND_RESPONSE, $code, $message)));
                } elseif ($op === self::OP_SEARCH_REQUEST) {
                    $answer = self::asAnswered(array_shift($searches) ?? [], $body);
                    if (!empty($answer['drop'])) {
                        break;
                    }
                    if (!empty($answer['hang'])) {
                        continue;
                    }
                    fwrite($conn, self::searchAnswer($id, $answer));
                }
            }
            fclose($conn);
        }
    }

    /**
     * The answer as the request $body gets it: a size limit for a request
     * without the paged results control where the answer is `paged`, an
     * error where the cookie or the base is not the one expected.
     *
     * @param array<string, mixed> $answer
     * @return array<string, mixed>
     */
    private static function asAnswered(array $answer, string $body): array
    {
        if (!empty($answer['paged']) && !str_contains($body, self::PAGED_RESULTS_OID)) {
            return ['code' => 4, 'message' => 'Size limit exceeded'];
        }
        if (isset($answer['expectCookie']) && !str_contains($body, self::tlv(self::TAG_OCTET_STRING, (string)$answer['expectCookie']))) {
            return ['code' => 53, 'message' => 'wrong cookie'];
        }
        if (isset($answer['base']) && !str_contains($body, self::tlv(self::TAG_OCTET_STRING, (string)$answer['base']))) {
            return ['code' => 32, 'message' => 'other base'];
        }
        foreach ((array)($answer['requires'] ?? []) as $required) {
            if (!str_contains($body, self::tlv(self::TAG_OCTET_STRING, (string)$required))) {
                return ['code' => 53, 'message' => 'missing ' . bin2hex((string)$required)];
            }
        }
        return $answer;
    }

    /**
     * @param array<string, mixed> $answer
     */
    private static function searchAnswer(int $id, array $answer): string
    {
        $out = '';
        foreach ($answer['entries'] ?? [] as $entry) {
            $out .= self::message($id, self::entry($entry['dn'], $entry['attrs']));
        }
        $controls = '';
        if (isset($answer['cookie'])) {
            $value = self::tlv(self::TAG_SEQUENCE, self::integer(self::TAG_INTEGER, 0) . self::tlv(self::TAG_OCTET_STRING, (string)$answer['cookie']));
            $control = self::tlv(self::TAG_SEQUENCE, self::tlv(self::TAG_OCTET_STRING, self::PAGED_RESULTS_OID) . self::tlv(self::TAG_OCTET_STRING, $value));
            $controls = self::tlv(self::TAG_CONTROLS, $control);
        }
        return $out . self::message($id, self::result(self::OP_SEARCH_DONE, $answer['code'] ?? 0, $answer['message'] ?? ''), $controls);
    }

    /**
     * @param array<string, list<string>> $attrs
     */
    private static function entry(string $dn, array $attrs): string
    {
        $list = '';
        foreach ($attrs as $type => $values) {
            $set = '';
            foreach ($values as $value) {
                $set .= self::tlv(self::TAG_OCTET_STRING, $value);
            }
            $list .= self::tlv(self::TAG_SEQUENCE, self::tlv(self::TAG_OCTET_STRING, $type) . self::tlv(self::TAG_SET, $set));
        }
        return self::tlv(self::OP_SEARCH_ENTRY, self::tlv(self::TAG_OCTET_STRING, $dn) . self::tlv(self::TAG_SEQUENCE, $list));
    }

    private static function result(int $op, int $code, string $message): string
    {
        return self::tlv($op, self::integer(self::TAG_ENUMERATED, $code)
            . self::tlv(self::TAG_OCTET_STRING, '') . self::tlv(self::TAG_OCTET_STRING, $message));
    }

    private static function message(int $id, string $op, string $controls = ''): string
    {
        return self::tlv(self::TAG_SEQUENCE, self::integer(self::TAG_INTEGER, $id) . $op . $controls);
    }

    private static function integer(int $tag, int $value): string
    {
        $bytes = '';
        do {
            $bytes = chr($value & 0xFF) . $bytes;
            $value >>= 8;
        } while ($value > 0);
        if ((ord($bytes[0]) & 0x80) !== 0) {
            $bytes = "\0" . $bytes;
        }
        return self::tlv($tag, $bytes);
    }

    private static function tlv(int $tag, string $content): string
    {
        $length = strlen($content);
        if ($length < 0x80) {
            return chr($tag) . chr($length) . $content;
        }
        $bytes = ltrim(pack('N', $length), "\0");
        return chr($tag) . chr(0x80 | strlen($bytes)) . $bytes . $content;
    }

    /**
     * The message ID, the operation tag and the whole message of the next
     * request, or null when the client closed the connection.
     *
     * @param resource $conn
     * @return array{0: int, 1: int, 2: string}|null
     */
    private static function readRequest($conn): ?array
    {
        $head = self::read($conn, 2);
        if ($head === null) {
            return null;
        }
        $length = ord($head[1]);
        if (($length & 0x80) !== 0) {
            $lengthBytes = self::read($conn, $length & 0x7F);
            if ($lengthBytes === null) {
                return null;
            }
            $length = (int)hexdec(bin2hex($lengthBytes));
        }
        $body = self::read($conn, $length);
        if ($body === null) {
            return null;
        }
        $idLength = ord($body[1]);
        $id = (int)hexdec(bin2hex(substr($body, 2, $idLength)));
        return [$id, ord($body[2 + $idLength]), $body];
    }

    /**
     * @param resource $conn
     */
    private static function read($conn, int $bytes): ?string
    {
        $buffer = '';
        while (strlen($buffer) < $bytes) {
            $chunk = fread($conn, $bytes - strlen($buffer));
            if ($chunk === false || $chunk === '') {
                return null;
            }
            $buffer .= $chunk;
        }
        return $buffer;
    }
}
