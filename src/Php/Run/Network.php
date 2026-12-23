<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/**
 * All that a program on the command line can reach by the network: itself. A server is known here only, a connection to
 * it is a pair of streams in memory, and an address where nobody answers is refused. The names of other machines are
 * nothing that this can know, and nobody is asked.
 *
 * Each public method has the name and the parameters of a function of PHP, which the host is never called for.
 */
final class Network
{
    private const string FUNCTIONS = 'stream_socket_server stream_socket_client stream_socket_accept stream_socket_get_name stream_socket_recvfrom stream_socket_sendto fsockopen gethostbyname gethostbynamel gethostbyaddr dns_check_record checkdnsrr dns_get_record dns_get_mx getmxrr mail mb_send_mail pfsockopen';
    private const array TYPES = ['tcp' => 'tcp_socket', 'udp' => 'udp_socket', 'unix' => 'unix_socket', 'udg' => 'udg_socket'];
    private const array RECORDS = ['A', 'NS', 'MX', 'PTR', 'ANY', 'SOA', 'CAA', 'TXT', 'CNAME', 'AAAA', 'SRV', 'NAPTR', 'A6', 'HINFO'];

    /** @var array<int, array{0: resource, 1: resource, 2: string, 3: string, 4: list<array{resource, string}>}> by its stream: that, what makes it readable, protocol, address, and who waits */
    private array $servers = [];
    /** @var array<int, array{string|false, string|false}> the name of each end of a stream */
    private array $names = [];
    /** @var array<int, true> streams to where nobody listens */
    private array $lonely = [];
    /** @var list<resource> the other ends of these */
    private array $unheard = [];
    private int $port = 40000;
    /** The function that the program called. */
    private string $function = '';

    public function __construct(private readonly Interpreter $interpreter, private readonly Disk $disk)
    {
    }

    /** @var array<int, true> streams that PHP would keep for the next program */
    private static array $kept = [];
    /** @var array<string, resource> the same by where they lead */
    private array $persistent = [];

    /** What PHP calls the type of a resource. @param resource $resource */
    public static function nameType(mixed $resource): string
    {
        $type = get_resource_type($resource);
        return $type === 'stream' && isset(self::$kept[get_resource_id($resource)]) ? 'persistent stream' : $type;
    }

    public static function has(string $name): bool
    {
        return str_contains(' ' . self::FUNCTIONS . ' ', " {$name} ");
    }

    /** @return list<string> */
    public static function getFunctions(): array
    {
        return explode(' ', self::FUNCTIONS);
    }

    /** @param list<mixed> $args */
    public function call(string $name, array $args): mixed
    {
        if (!self::has($name)) {
            throw new \LogicException($name);
        }
        $this->function = $name;
        return $this->$name(...$args);
    }

    private function warn(string $message, int $level = E_WARNING): void
    {
        $this->interpreter->warn("{$this->function}(): {$message}", $level);
    }

    private function refuse(int $position, string $parameter, string $why, string $class = 'ValueError'): \Throwable
    {
        return $this->interpreter->error($class, "{$this->function}(): Argument #{$position} (\${$parameter}) {$why}");
    }

    // Sockets

    /**
     * What an address names: the protocol, the host or the path, and the port. A string says what is wrong with it.
     *
     * @return array{string, string, int}|array{string, int}
     */
    private function read(string $address): array
    {
        [$protocol, $rest] = preg_match('~^([a-z0-9+.-]+)://(.*)$~is', $address, $match) === 1 ? [$match[1], $match[2]] : ['tcp', $address];
        if (in_array($protocol, ['ssl', 'tls', 'sslv3', 'tlsv1.0', 'tlsv1.1', 'tlsv1.2', 'tlsv1.3'], true)) {
            throw $this->interpreter->unsupported("{$protocol}:// is not modelled");
        }
        if (!isset(self::TYPES[$protocol])) {
            return ["Unable to find the socket transport \"{$protocol}\" - did you forget to enable it when you configured PHP?", 0];
        }
        if ($protocol === 'unix' || $protocol === 'udg') {
            $most = str_starts_with($rest, "\0") ? 108 : 107;
            if (strlen($rest) > $most) {
                $this->warn("socket path exceeded the maximum allowed length of {$most} bytes and was truncated", E_NOTICE);
                $rest = substr($rest, 0, $most);
            }
            return [$protocol, $rest, 0];
        }
        $rest = explode('/', $rest)[0];
        if (str_contains($rest, "\0")) {
            return ['The hostname must not contain null bytes', 0];
        }
        $isParsed = preg_match('~^(\[[^\]]*\]|[^:]*):(-?\d+)?(.*)$~s', $rest, $match) === 1;
        if (!$isParsed) {
            return [str_starts_with($rest, '[') && strpos($rest, ']') === false && strlen($rest) > 1 ? "Failed to parse IPv6 address \"{$rest}\"" : "Failed to parse address \"{$rest}\"", 0];
        }
        $port = $match[2] ?? '';
        if ((float) $port < 0 || (float) $port > 65535) {
            return ["Failed to parse port of address \"{$rest}\"", 0];
        }
        return [$protocol, $match[1], (int) $port];
    }

    /** The number of a host, or null when there cannot be one of that name. */
    private function find(string $host): ?string
    {
        $host = trim($host, '[]');
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return $host;
        }
        if ($host === 'localhost') {
            return '127.0.0.1';
        }
        if (preg_match('/^[\d.]*$/', $host) === 1 || $host[0] === '.' || preg_match('/[^.]{64}/', $host) === 1 || strlen($host) > 253) {
            return null;
        }
        throw $this->interpreter->unsupported("The address of {$host} is not modelled: nothing here reaches the network");
    }

    private static function join(string $host, int $port): string
    {
        return (str_contains($host, ':') ? "[{$host}]" : $host) . ":{$port}";
    }

    /** @return resource|false */
    private function fail(string $shown, string $message, int $code, mixed &$error_code, mixed &$error_message): false
    {
        [$error_code, $error_message] = [$code, $message];
        $this->warn("Unable to connect to {$shown} (" . ($message === '' ? 'Unknown error' : $message) . ')');
        return false;
    }

    /** @return array{resource, resource} */
    private function pair(string $protocol): array
    {
        $isStream = $protocol === 'tcp' || $protocol === 'unix';
        return stream_socket_pair(STREAM_PF_UNIX, $isStream ? STREAM_SOCK_STREAM : STREAM_SOCK_DGRAM, 0) ?: throw $this->interpreter->unsupported('No pair of streams can be made in memory');
    }

    /** @param resource $stream @return resource */
    private function know($stream, string $protocol, ?string $uri, string|false $here, string|false $there)
    {
        $this->names[get_resource_id($stream)] = [$here, $there];
        $this->disk->know($stream, ['stream_type' => self::TYPES[$protocol]] + ($uri === null ? [] : ['uri' => $uri]));
        return $stream;
    }

    /** @return int|null the server that listens at an address */
    private function findServer(string $protocol, string $name): ?int
    {
        foreach ($this->servers as $id => [$stream, , $kind, $address]) {
            if (!is_resource($stream)) {
                unset($this->servers[$id]);
            } elseif ($kind === $protocol && ($address === $name || (str_contains($address, '0.0.0.0:') && substr($address, 8) === strrchr($name, ':') && !str_starts_with($name, '[')))) {
                return $id;
            }
        }
        return null;
    }

    public function stream_socket_server(string $address, &$error_code = null, &$error_message = null, int $flags = STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context = null): mixed
    {
        [$error_code, $error_message] = [0, ''];
        $target = $this->read($address);
        if (count($target) === 2) {
            return $this->fail($address, $target[0], $target[1], $error_code, $error_message);
        }
        [$protocol, $host, $port] = $target;
        if ($protocol === 'unix' || $protocol === 'udg') {
            $name = $host;
            if ($this->findServer($protocol, $name) !== null || (!str_starts_with($name, "\0") && !$this->disk->place($name))) {
                return $this->fail($address, '', 0, $error_code, $error_message);
            }
        } else {
            $ip = $this->find($host);
            if ($ip === null) {
                $this->warn("php_network_getaddresses: getaddrinfo for {$host} failed: Name or service not known");
                return $this->fail($address, "php_network_getaddresses: getaddrinfo for {$host} failed: Name or service not known", 0, $error_code, $error_message);
            }
            if (!in_array($ip, ['0.0.0.0', '::', '::1'], true) && !str_starts_with($ip, '127.')) {
                return $this->fail($address, 'Cannot assign requested address', 99, $error_code, $error_message);
            }
            $name = self::join($ip, $port === 0 ? ++$this->port : $port);
            if ($this->findServer($protocol, $name) !== null) {
                return $this->fail($address, 'Address already in use', 98, $error_code, $error_message);
            }
        }
        [$stream, $other] = $this->pair($protocol);
        $this->servers[get_resource_id($stream)] = [$stream, $other, $protocol, $name, []];
        return $this->know($stream, $protocol, $address, $name, false);
    }

    public function stream_socket_client(string $address, &$error_code = null, &$error_message = null, ?float $timeout = null, int $flags = STREAM_CLIENT_CONNECT, $context = null): mixed
    {
        if ($timeout !== null && !is_finite($timeout)) {
            throw $this->refuse(4, 'timeout', 'must be a finite value');
        }
        if (($flags & (STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT)) === 0) {
            [$error_code, $error_message] = [0, ''];
            return $this->know($this->pair('tcp')[0], 'tcp', $address, false, false);
        }
        $do = function () use ($address, &$error_code, &$error_message): mixed {
            return $this->connect($address, addslashes($address), $error_code, $error_message);
        };
        return ($flags & STREAM_CLIENT_PERSISTENT) !== 0 ? $this->keep("client {$address}", $do) : $do();
    }

    public function fsockopen(string $hostname, int $port = -1, &$error_code = null, &$error_message = null, ?float $timeout = null): mixed
    {
        $this->checkTimeout($timeout);
        $address = $port > 0 && !preg_match('~^(unix|udg)://~', $hostname) ? "{$hostname}:{$port}" : $hostname;
        return $this->connect($address, explode("\0", $hostname)[0] . ":{$port}", $error_code, $error_message);
    }

    private function checkTimeout(?float $timeout): void
    {
        $most = 18446744073709;
        if ($timeout !== null && $timeout !== -1.0 && !($timeout >= 0.0 && $timeout <= $most)) {
            throw $this->refuse(5, 'timeout', "must be -1 or between 0 and {$most}");
        }
    }

    public function pfsockopen(string $hostname, int $port = -1, &$error_code = null, &$error_message = null, ?float $timeout = null): mixed
    {
        $this->checkTimeout($timeout);
        return $this->keep("socket {$hostname}:{$port}", function () use ($hostname, $port, &$error_code, &$error_message, $timeout): mixed {
            return $this->fsockopen($hostname, $port, $error_code, $error_message, $timeout);
        });
    }

    /** Gives the stream that is open already, or opens one. Nothing of it is left when the program ends. */
    private function keep(string $name, \Closure $open): mixed
    {
        if (is_resource($this->persistent[$name] ?? null)) {
            return $this->persistent[$name];
        }
        $stream = $open();
        if ($stream !== false) {
            $this->persistent[$name] = $stream;
            self::$kept[get_resource_id($stream)] = true;
        }
        return $stream;
    }

    private function connect(string $address, string $shown, mixed &$error_code, mixed &$error_message): mixed
    {
        [$error_code, $error_message] = [0, ''];
        $target = $this->read($address);
        if (count($target) === 2) {
            return $this->fail($shown, $target[0], $target[1], $error_code, $error_message);
        }
        [$protocol, $name, $port] = $target;
        $isLocal = $protocol === 'unix' || $protocol === 'udg';
        if (!$isLocal) {
            $ip = $this->find($name);
            if ($ip === null) {
                $message = "php_network_getaddresses: getaddrinfo for {$name} failed: Name or service not known";
                $this->warn($message);
                return $this->fail($shown, $message, 0, $error_code, $error_message);
            }
            if (!str_starts_with($ip, '127.') && !in_array($ip, ['::1', '0.0.0.0'], true)) {
                throw $this->interpreter->unsupported("A connection to {$ip} is not modelled: nothing here reaches the network");
            }
            $name = self::join($ip === '0.0.0.0' ? '127.0.0.1' : $ip, $port);
        }
        $id = $this->findServer($protocol, $name);
        $here = $isLocal ? false : self::join($protocol === 'tcp' && str_starts_with($name, '[') ? '::1' : '127.0.0.1', ++$this->port);
        if ($id === null && $protocol === 'udp') {
            [$stream, $this->unheard[]] = $this->pair($protocol); // nobody hears it, which is no mistake
            $this->lonely[get_resource_id($stream)] = true;
            return $this->know($stream, $protocol, $address, $here, $name);
        }
        if ($id === null || ($isLocal && !str_starts_with($name, "\0") && !$this->disk->isThere($name))) {
            [$code, $message] = $isLocal && !$this->disk->isThere($name) ? [2, 'No such file or directory'] : [111, 'Connection refused'];
            return $this->fail($shown, $message, $code, $error_code, $error_message);
        }
        if ($protocol === 'udp' || $protocol === 'udg') {
            if ($this->servers[$id][4] !== []) {
                throw $this->interpreter->unsupported('Two streams that send to one server without connecting are not modelled');
            }
            $stream = $this->servers[$id][1];
            $this->servers[$id][4][] = [$stream, (string) $here];
            return $this->know($stream, $protocol, $address, $here, $name);
        }
        [$stream, $other] = $this->pair($protocol);
        $this->servers[$id][4][] = [$other, (string) $here];
        fwrite($this->servers[$id][1], '.');
        return $this->know($stream, $protocol, $address, $here, $name);
    }

    public function stream_socket_accept($socket, ?float $timeout = null, &$peer_name = null): mixed
    {
        if ($timeout !== null && !is_finite($timeout)) {
            throw $this->refuse(2, 'timeout', 'must be a finite value');
        }
        $this->need($socket);
        $id = get_resource_id($socket);
        if (!isset($this->servers[$id]) || str_starts_with($this->servers[$id][2], 'ud')) {
            $this->warn('Accept failed: Unknown error');
            return false;
        }
        if ($this->servers[$id][4] === []) {
            // Only this program could connect, and it is waiting.
            $this->warn('Accept failed: Connection timed out');
            return false;
        }
        fread($socket, 1);
        [$stream, $peer] = array_shift($this->servers[$id][4]);
        $peer_name = $peer === '' ? '' : $peer;
        return $this->know($stream, $this->servers[$id][2], null, $this->servers[$id][3], $peer === '' ? false : $peer);
    }

    private function need(mixed $socket): void
    {
        if (!is_resource($socket) || get_resource_type($socket) !== 'stream') {
            throw is_resource($socket) || gettype($socket) === 'resource (closed)'
                ? $this->refuse(1, 'socket', 'must be an open stream resource', 'TypeError')
                : $this->refuse(1, 'socket', 'must be of type resource, ' . Types::nameOf($socket) . ' given', 'TypeError');
        }
    }

    public function stream_socket_get_name($socket, bool $remote): string|false
    {
        $this->need($socket);
        $name = $this->names[get_resource_id($socket)][$remote ? 1 : 0] ?? false;
        return is_string($name) && str_starts_with($name, "\0") ? false : $name; // PHP does not say these
    }

    public function stream_socket_recvfrom($socket, int $length, int $flags = 0, &$address = null): string|false
    {
        $address = null;
        if ($length <= 0) {
            throw $this->refuse(2, 'length', 'must be greater than 0');
        }
        $this->need($socket);
        $id = get_resource_id($socket);
        if (!isset($this->names[$id]) || ($flags & STREAM_OOB) !== 0 || (isset($this->servers[$id]) && !str_starts_with($this->servers[$id][2], 'ud'))) {
            return false;
        }
        $read = [$socket];
        $none = null;
        if (isset($this->servers[$id]) && stream_select($read, $none, $none, 0) === 0 && stream_get_meta_data($socket)['blocked']) {
            throw $this->interpreter->unsupported('Waiting for what nobody will send is not modelled');
        }
        $text = stream_socket_recvfrom($socket, $length, $flags);
        if ($text !== false) {
            $address = $this->servers[$id][4][0][1] ?? '';
        }
        return $text;
    }

    public function stream_socket_sendto($socket, string $data, int $flags = 0, string $address = ''): int|false
    {
        $this->need($socket);
        $id = get_resource_id($socket);
        if ($address !== '') {
            $target = $this->read(str_contains($address, '://') ? $address : "udp://{$address}");
            if (count($target) === 2 || $target[2] === 0) {
                $this->warn("Failed to parse `{$address}' into a valid network address");
                return false;
            }
            $known = $this->servers[$id][4][0][1] ?? $this->names[$id][1] ?? null;
            if ($known !== $address) {
                throw $this->interpreter->unsupported('Sending to an address without connecting is not modelled');
            }
        }
        return isset($this->names[$id]) ? fwrite($socket, $data) : false;
    }

    /** Whether a stream leads to where nobody listens, and what is read from it fails. */
    public function isLonely(mixed $stream): bool
    {
        return $this->lonely !== [] && is_resource($stream) && isset($this->lonely[get_resource_id($stream)]);
    }

    // Names

    private function checkName(string $hostname, bool $mayBeEmpty = false): void
    {
        if (str_contains($hostname, "\0")) {
            throw $this->refuse(1, 'hostname', 'must not contain any null bytes');
        }
        if ($hostname === '' && !$mayBeEmpty) {
            throw $this->refuse(1, 'hostname', PHP_VERSION_ID < 80400 ? 'cannot be empty' : 'must not be empty');
        }
    }

    public function gethostbyname(string $hostname): string
    {
        return ($this->listNumbers($hostname) ?: [$hostname])[0];
    }

    public function gethostbynamel(string $hostname): array|false
    {
        return $this->listNumbers($hostname);
    }

    /** @return list<string>|false */
    private function listNumbers(string $hostname): array|false
    {
        $this->checkName($hostname, true);
        if (strlen($hostname) > 255) {
            $this->warn('Host name cannot be longer than 255 characters');
            return false;
        }
        if (preg_match('/^\d+$/', $hostname) === 1 && (float) $hostname < 4294967296) {
            return [(string) long2ip((int) $hostname)];
        }
        $ip = $hostname === '' ? null : $this->find($hostname);
        return $ip === null ? false : [$ip];
    }

    public function gethostbyaddr(string $ip): string|false
    {
        if (str_contains($ip, "\0")) {
            throw $this->refuse(1, 'ip', 'must not contain any null bytes');
        }
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            $this->warn('Address is not a valid IPv4 or IPv6 address');
            return false;
        }
        return $ip === '127.0.0.1' || $ip === '::1' ? 'localhost' : throw $this->interpreter->unsupported("The name of {$ip} is not modelled: nothing here reaches the network");
    }

    public function dns_check_record(string $hostname, string $type = 'MX'): bool
    {
        $this->checkName($hostname);
        if (!in_array(strtoupper($type), self::RECORDS, true)) {
            throw $this->refuse(2, 'type', 'must be a valid DNS record type');
        }
        throw $this->interpreter->unsupported("The records of {$hostname} are not modelled: nothing here reaches the network");
    }

    public function checkdnsrr(string $hostname, string $type = 'MX'): bool
    {
        return $this->dns_check_record($hostname, $type);
    }

    public function dns_get_record(string $hostname, int $type = DNS_ANY, &$authoritative_name_servers = null, &$additional_records = null, bool $raw = false): array|false
    {
        $this->checkName($hostname, true);
        if (!$raw && ($type & ~(DNS_ALL | DNS_ANY)) !== 0) {
            throw $this->refuse(2, 'type', 'must be a DNS_* constant');
        }
        if ($raw && ($type < 1 || $type > 65535)) {
            throw $this->refuse(2, 'type', 'must be between 1 and 65535 when argument #5 ($raw) is true');
        }
        throw $this->interpreter->unsupported("The records of {$hostname} are not modelled: nothing here reaches the network");
    }

    public function dns_get_mx(string $hostname, &$hosts, &$weights = null): bool
    {
        $this->checkName($hostname, true);
        throw $this->interpreter->unsupported("The records of {$hostname} are not modelled: nothing here reaches the network");
    }

    public function getmxrr(string $hostname, &$hosts, &$weights = null): bool
    {
        return $this->dns_get_mx($hostname, $hosts, $weights);
    }

    // Mail

    public function mail(string $to, string $subject, string $message, array|string $additional_headers = [], string $additional_params = ''): bool
    {
        foreach ([$to, $subject, $message, $additional_headers, $additional_params] as $index => $value) {
            if (is_string($value) && str_contains($value, "\0")) {
                throw $this->refuse($index + 1, ['to', 'subject', 'message', 'additional_headers', 'additional_params'][$index], 'must not contain any null bytes');
            }
        }
        $headers = is_string($additional_headers) ? rtrim($additional_headers, " \n\r\t\v\0") : $this->buildHeaders($additional_headers);
        [$to, $subject] = [self::toLine($to), self::toLine($subject)];
        [$file, $line] = $this->interpreter->where();
        $log = $this->getSetting('mail.log', '');
        if ($log !== '') {
            $text = "mail() on [{$file}:{$line}]: To: {$to} -- Headers: {$headers} -- Subject: {$subject}";
            $text = $headers === '' ? $text : strtr($text, "\r\n", '  ');
            if ($log === 'syslog') {
                throw $this->interpreter->unsupported('mail.log=syslog is not modelled');
            }
            $this->disk->call('file_put_contents', [$log, '[' . date('d-M-Y H:i:s e') . "] {$text}\n", FILE_APPEND], true, 'mail');
        }
        $mode = $this->getSetting('mail.cr_lf_mode', 'crlf');
        $end = $mode === 'crlf' && !$this->isOn('mail.mixed_lf_and_crlf') ? "\r\n" : "\n";
        if ($this->isOn('mail.add_x_header')) {
            $headers = 'X-PHP-Originating-Script: ' . getmyuid() . ':' . basename($file) . ($headers === '' ? '' : $end . $headers);
        }
        if (self::isMalformed($headers)) {
            $this->warn('Multiple or malformed newlines found in additional_header');
            return false;
        }
        $text = "To: {$to}{$end}Subject: {$subject}{$end}" . ($headers === '' ? '' : $headers . $end) . $end . ($mode === 'lf' ? str_replace("\r\n", "\n", $message) : $message) . $end;
        $extra = $this->getSetting('mail.force_extra_parameters', $additional_params);
        $code = $this->deliver($this->getSetting('sendmail_path', '/usr/sbin/sendmail -t -i') . ($extra === '' ? '' : ' ' . escapeshellcmd($extra)), $text);
        if ($code < 0) {
            $this->warn('Sendmail killed by signal ' . -$code . ' (Terminated)');
            return false;
        }
        if ($code !== 0 && $code !== 75) {
            $this->warn("Sendmail exited with non-zero exit code {$code}");
            return false;
        }
        return true;
    }

    /** Builds a mail in the character set of the language, and gives it to mail(). */
    public function mb_send_mail(string $to, string $subject, string $message, array|string $additional_headers = [], ?string $additional_params = null): bool
    {
        foreach ([$to, $subject, $message, $additional_headers, $additional_params] as $index => $value) {
            if (is_string($value) && str_contains($value, "\0")) {
                throw $this->refuse($index + 1, ['to', 'subject', 'message', 'additional_headers', 'additional_params'][$index], 'must not contain any null bytes');
            }
        }
        $headers = is_string($additional_headers) ? trim($additional_headers) : $this->buildHeaders($additional_headers);
        $given = [];
        foreach (preg_split('/\r?\n(?![ \t])/', $headers) ?: [] as $line) {
            [$name, $value] = explode(':', $line, 2) + [1 => ''];
            $given[strtolower(trim($name))] = trim($value);
        }
        [$charset, $transfer] = [(string) mb_get_info('mail_charset'), (string) mb_get_info('mail_body_encoding')];
        // PHP only looks at the first parameter.
        if (preg_match('/^[^;]*;[ \t]*charset[= ]+"*([^="]+)/i', $given['content-type'] ?? '', $match) === 1) {
            try {
                @mb_strlen('', $match[1]);
                $charset = $match[1];
            } catch (\ValueError) {
                $this->warn("Unsupported charset \"{$match[1]}\" - will be regarded as ascii");
                $charset = 'ASCII';
            }
        }
        if (isset($given['content-transfer-encoding'])) {
            $transfer = $given['content-transfer-encoding'];
            if (!in_array(strtolower($transfer), ['base64', '7bit', '8bit'], true)) {
                $this->warn("Unsupported transfer encoding \"{$transfer}\" - will be regarded as 8bit");
                $transfer = '8bit';
            }
        }
        $end = $this->isOn('mail.mixed_lf_and_crlf') ? "\n" : "\r\n";
        $isBase64 = strcasecmp((string) mb_get_info('mail_header_encoding'), 'BASE64') === 0;
        $subject = mb_encode_mimeheader($subject, $charset, $isBase64 ? 'B' : 'Q', $end, strlen('Subject: [PHP-jp nnnnnnnn]') + strlen($end));
        // The host says that these names are old, and PHP does not here.
        $message = @mb_convert_encoding(@mb_convert_encoding($message, $charset, mb_internal_encoding()), $transfer, '8bit');
        $added = array_filter([
            isset($given['mime-version']) ? '' : 'MIME-Version: 1.0',
            isset($given['content-type']) ? '' : 'Content-Type: text/plain; charset=' . @mb_preferred_mime_name($charset),
            isset($given['content-transfer-encoding']) ? '' : 'Content-Transfer-Encoding: ' . (@mb_preferred_mime_name($transfer) ?: '7bit'),
        ]);
        return $this->mail($to, $subject, $message, implode($end, $headers === '' ? $added : [$headers, ...$added]), (string) $additional_params);
    }

    /** What a command does with a mail: its exit code, or less than zero for a signal. No command is run: these are those that are known. */
    private function deliver(string $command, string $text): int
    {
        if (preg_match('~^(tee|cat\s*>)\s+([\w./-]+)(\s+-n)?(?:\s*>\s*/dev/null)?$~', trim($command), $match) === 1) {
            if (isset($match[3])) {
                $number = 0;
                $text = $match[1] === 'tee' ? throw $this->interpreter->unsupported('tee -n is not modelled') : preg_replace_callback('/^(?=.|\n)/m', static function () use (&$number): string {
                    return sprintf("%6d\t", ++$number);
                }, $text);
            }
            $this->disk->call('file_put_contents', [$match[2], $text], true, 'mail');
            return 0;
        }
        if (preg_match('~^exit (\d{1,3})$~', trim($command), $match) === 1) {
            return (int) $match[1] % 256;
        }
        if (preg_match('~^kill (\\\\?\$){2}$~', trim($command)) === 1) {
            return -15;
        }
        throw $this->interpreter->unsupported("A mail that is given to `{$command}` is not modelled: no program is started");
    }

    private function getSetting(string $name, string $default): string
    {
        return (string) $this->interpreter->settings()->get($name) ?: $default;
    }

    private function isOn(string $name): bool
    {
        return in_array(strtolower($this->getSetting($name, '')), ['1', 'on', 'yes', 'true'], true);
    }

    /** Without control characters, unless they fold a long line. */
    private static function toLine(string $text): string
    {
        return (string) preg_replace_callback('/\r\n[ \t]+|[\x00-\x1f\x7f]/', static fn (array $match) => strlen($match[0]) > 1 ? $match[0] : ' ', rtrim($text, " \t\n\v\f\r"));
    }

    /** Whether there is an empty line in it, or half of an end of line. */
    private static function isMalformed(string $headers): bool
    {
        if ($headers === '') {
            return false;
        }
        return preg_match('/^[^!-9;-~]/', $headers) === 1 || preg_match('/^(?:[^\r\n]|\r(?!$|\r|\n$|\n\n|\n\r).|\n(?!$|\r|\n).)*$/Ds', $headers) !== 1;
    }

    /** @param array<int|string, mixed> $headers */
    private function buildHeaders(array $headers): string
    {
        $lines = [];
        foreach ($headers as $name => $value) {
            if (is_int($name)) {
                throw $this->interpreter->error('TypeError', "Header name cannot be numeric, {$name} given");
            }
            $lower = strtolower($name);
            if ($lower === 'to' || $lower === 'subject') {
                throw $this->interpreter->error('ValueError', 'The additional headers cannot contain the "' . ucfirst($lower) . '" header');
            }
            if (is_array($value) && in_array($lower, ['orig-date', 'from', 'sender', 'reply-to', 'cc', 'bcc', 'message-id', 'references', 'in-reply-to'], true)) {
                throw $this->interpreter->error('TypeError', "Header \"{$lower}\" must be of type string, array given");
            }
            if (!is_array($value) && !is_string($value)) {
                throw $this->interpreter->error('TypeError', "Header \"{$name}\" must be of type array|string, " . Types::nameOf($value) . ' given');
            }
            $name = explode("\0", $name)[0] === $name ? $name : throw $this->interpreter->error('ValueError', 'Header name "' . explode("\0", $name)[0] . '" contains invalid characters');
            foreach (is_array($value) ? $value : [$value] as $key => $one) {
                if (is_string($key)) {
                    throw $this->interpreter->error('TypeError', "Header \"{$name}\" must only contain numeric keys, \"{$key}\" found");
                }
                if (!is_string($one)) {
                    throw $this->interpreter->error('TypeError', "Header \"{$name}\" must only contain values of type string, " . Types::nameOf($one) . ' found');
                }
                if (preg_match('/[^!-9;-~]/', $name) === 1) {
                    throw $this->interpreter->error('ValueError', "Header name \"{$name}\" contains invalid characters");
                }
                if (preg_match('/^(?:[^\r\n\0]|\r?\n[ \t])*+(\r\n|\r|\n|\0)/', $one, $match) === 1) {
                    $what = ["\n" => 'LF character that is', "\r" => 'CR character that is', "\0" => 'NULL character that is', "\r\n" => 'CRLF characters that are used as a line separator and are'][$match[1]];
                    throw $this->interpreter->error('ValueError', "Header \"{$name}\" contains {$what} not allowed in the header");
                }
                $lines[] = "{$name}: {$one}";
            }
        }
        return implode("\r\n", $lines);
    }
}
