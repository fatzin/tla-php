<?php

// What PHP itself does for a request: headers, cookies and sessions.

namespace TlaPhp\Php\App {

/** The answer that is being made, and the session of the request. */
abstract class Page
{
    public static int $status = 200;
    /** @var list<array{string, string}> */
    public static array $headers = [];
    public static string $name = 'PHPSESSID';
    public static string $id = '';
    public static bool $isStarted = false;
    public static array $cookie = ['lifetime' => 0, 'path' => '/', 'domain' => '', 'secure' => false, 'partitioned' => false, 'httponly' => false, 'samesite' => ''];
    public static bool $isStrict = false;
    /** Whether PHP itself reads and sends the cookie of the session. */
    public static bool $hasCookie = true;
    /** What the session has, for a browser that is logged in and did not send anything yet. */
    public static ?array $known = null;
    public static ?Cookies $browser = null;
    private static ?object $handler = null;
    private static ?string $token = null;
    private static string $read = '';
    private static ?\Closure $before = null;

    public static function clear(): void
    {
        [self::$status, self::$headers, self::$name, self::$id, self::$isStarted, self::$isStrict, self::$hasCookie, self::$handler, self::$token, self::$before, self::$limiter, self::$minutes, self::$sent] = [200, [], 'PHPSESSID', '', false, false, true, null, null, null, 'nocache', 180, []];
        self::$cookie = ['lifetime' => 0, 'path' => '/', 'domain' => '', 'secure' => false, 'partitioned' => false, 'httponly' => false, 'samesite' => ''];
    }
    public static function header(string $header, bool $isReplaced, int $status): void
    {
        if (preg_match('~^HTTP/\d(?:\.\d)?\s+(\d{3})~i', $header, $match) === 1) {
            self::$status = (int) $match[1];
            return;
        }
        [$name, $value] = explode(':', $header, 2) + [1 => ''];
        $isReplaced ? self::remove($name) : null;
        // PHP completes the type of a text.
        $value = strcasecmp(trim($name), 'Content-Type') === 0 && preg_match('~^\s*text/[^;]*$~i', $value) === 1 ? trim($value) . ';charset=UTF-8' : $value;
        self::$headers[] = [trim($name), trim($value)];
        if ($status !== 0) {
            self::$status = $status;
        } elseif (strcasecmp(trim($name), 'Location') === 0 && self::$status !== 201 && intdiv(self::$status, 100) !== 3) {
            self::$status = 302;
        }
    }
    public static function remove(?string $name): void { self::$headers = $name === null ? [] : array_values(array_filter(self::$headers, fn (array $header) => strcasecmp($header[0], trim($name)) !== 0)); }
    public static function cookie(string $name, string $value, array $options): void
    {
        $text = "{$name}=";
        if ($value === '') {
            $text .= 'deleted; expires=Thu, 01 Jan 1970 00:00:01 GMT; Max-Age=0';
        } else {
            $expires = (int) ($options['expires'] ?? 0);
            $text .= $value . ($expires === 0 ? '' : '; expires=' . gmdate('D, d M Y H:i:s', $expires) . ' GMT; Max-Age=' . max(0, $expires - time()));
        }
        foreach (['path' => 'path', 'domain' => 'domain'] as $key => $shown) {
            $text .= ($options[$key] ?? '') === '' ? '' : "; {$shown}={$options[$key]}";
        }
        $text .= ($options['secure'] ?? false ? '; secure' : '') . ($options['partitioned'] ?? false ? '; Partitioned' : '') . ($options['httponly'] ?? false ? '; HttpOnly' : '') . (($options['samesite'] ?? '') === '' ? '' : "; SameSite={$options['samesite']}");
        self::$headers[] = ['Set-Cookie', $text];
    }
    /** @var array<int, array<int|string, mixed>> what the request came with, whatever the program does to $_GET and the others, for filter_input() */
    public static array $sent = [];
    public static function sent(string $function, int $type): array
    {
        if (!in_array($type, [INPUT_GET, INPUT_POST, INPUT_COOKIE, INPUT_ENV, INPUT_SERVER], true)) {
            throw new \ValueError("{$function}(): Argument #1 (\$" . ($function === 'filter_has_var' ? 'input_type' : 'type') . ') must be an INPUT_* constant');
        }
        return self::$sent[$type] ?? \TlaPhp\unsupported("What {$function}() finds for this type is not modelled here");
    }
    public static function atHeaders(?\Closure $callback): void { self::$before = $callback; }
    public static function send(): void
    {
        [$callback, self::$before] = [self::$before, null];
        $callback === null ? null : $callback();
    }

    // The session. PHP keeps it in a file, which it locks until the session is closed.

    public static function setHandler(?object $handler): void { self::$handler = $handler; }
    private static function isFile(): bool { return self::$handler === null || self::$handler::class === 'SessionHandler'; }
    private static function newId(): string { return self::$handler !== null && method_exists(self::$handler, 'create_sid') && !self::isFile() ? self::$handler->create_sid() : session_create_id(); }
    public static function start(array $options): bool
    {
        if (!\TlaPhp\is_whole()) {
            \TlaPhp\unsupported('session_start() is modelled for the requests of a whole application only');
        }
        if (self::$isStarted) {
            trigger_error('session_start(): Ignoring session_start() because a session is already active', E_USER_NOTICE);
            return true;
        }
        foreach ($options as $name => $value) {
            self::set($name, $value);
        }
        if (self::$known !== null && !isset($_COOKIE[self::$name])) {
            self::logIn();
        }
        // An identifier that did not come from the cookie is told to the browser, and never one that did, however long the cookie lives.
        $isFromCookie = self::$id === '' && self::$hasCookie;
        self::$id = $isFromCookie ? (string) ($_COOKIE[self::$name] ?? '') : self::$id;
        $isNew = preg_match('/^[-,a-zA-Z0-9]{1,256}$/', self::$id) !== 1;
        self::$id = $isNew ? self::newId() : self::$id;
        self::open();
        if (!$isNew && self::$isStrict && self::$read === '' && self::isFile()) {
            self::close();
            self::$id = self::newId();
            $isNew = true;
            self::open();
        }
        if ($isNew || !$isFromCookie) {
            self::sendCookie();
        }
        self::limitCache();
        self::$isStarted = true;
        self::reload();
        if ($options['read_and_close'] ?? false) {
            self::$isStarted = false;
            self::close();
        }
        return true;
    }
    public static string $limiter = 'nocache';
    public static int $minutes = 180;
    /** What the browser and proxies may keep of a page with a session. */
    private static function limitCache(): void
    {
        $past = 'Expires: Thu, 19 Nov 1981 08:52:00 GMT';
        $seconds = self::$minutes * 60;
        $changed = is_file($_SERVER['SCRIPT_FILENAME'] ?? '') ? ['Last-Modified: ' . gmdate('D, d M Y H:i:s', filemtime($_SERVER['SCRIPT_FILENAME'])) . ' GMT'] : [];
        $headers = match (self::$limiter) {
            'nocache' => [$past, 'Cache-Control: no-store, no-cache, must-revalidate', 'Pragma: no-cache'],
            'private' => [$past, "Cache-Control: private, max-age={$seconds}", ...$changed],
            'private_no_expire' => ["Cache-Control: private, max-age={$seconds}", ...$changed],
            'public' => ['Expires: ' . gmdate('D, d M Y H:i:s', time() + $seconds) . ' GMT', "Cache-Control: public, max-age={$seconds}", ...$changed],
            default => [],
        };
        foreach ($headers as $header) {
            self::header($header, true, 0);
        }
    }
    /** Leaves the session as a login before this request did. */
    private static function logIn(): void
    {
        $id = self::newId();
        if (self::isFile()) {
            \TlaPhp\op('cache_put', "session:{$id}", ['value' => \TlaPhp\freeze(self::$known)], null);
        } else {
            $_SESSION = self::$known;
            self::$handler->open(session_save_path(), self::$name);
            self::$handler->write($id, self::encode());
            self::$handler->close();
        }
        $_COOKIE[self::$name] = self::$browser->all[self::$name] = $id;
    }
    private static mixed $kept = null;
    private static function open(): void
    {
        if (self::isFile()) {
            self::$token = \TlaPhp\token();
            \TlaPhp\op('lock_wait', 'session:' . self::$id, self::$token, null, true);
            $kept = \TlaPhp\op('cache_get', 'session:' . self::$id);
            self::$read = $kept === null ? '' : 'kept';
            self::$kept = $kept['value'] ?? [];
            return;
        }
        self::$handler->open(session_save_path(), self::$name);
        self::$read = (string) self::$handler->read(self::$id);
    }
    private static function close(): void
    {
        if (self::isFile()) {
            self::$token === null ? null : \TlaPhp\op('lock_release', 'session:' . self::$id, self::$token, '');
            self::$token = null;
            return;
        }
        self::$handler->close();
    }
    private static function sendCookie(): void
    {
        if (!self::$hasCookie) {
            return;
        }
        self::$headers = array_values(array_filter(self::$headers, fn (array $header) => !($header[0] === 'Set-Cookie' && str_starts_with($header[1], self::$name . '='))));
        self::cookie(self::$name, self::$id, ['expires' => self::$cookie['lifetime'] > 0 ? time() + (int) self::$cookie['lifetime'] : 0] + self::$cookie);
    }
    public static function encode(): string
    {
        $text = '';
        foreach ($_SESSION as $name => $value) {
            $text .= "{$name}|" . serialize($value);
        }
        return $text;
    }
    public static function decode(string $text): array
    {
        $data = [];
        while (preg_match('/^([^|]+)\|/', $text, $match) === 1) {
            $rest = substr($text, strlen($match[0]));
            $value = unserialize($rest);
            $data[$match[1]] = $value;
            $text = substr($rest, strlen(serialize($value)));
        }
        return $data;
    }
    public static function save(): bool
    {
        if (!self::$isStarted) {
            return false;
        }
        self::$isStarted = false;
        self::isFile() ? \TlaPhp\op('cache_put', 'session:' . self::$id, ['value' => \TlaPhp\freeze($_SESSION)], null) : self::$handler->write(self::$id, self::encode());
        self::close();
        return true;
    }
    public static function abort(): bool
    {
        if (!self::$isStarted) {
            return false;
        }
        self::$isStarted = false;
        self::close();
        return true;
    }
    public static function destroy(): bool
    {
        if (!self::$isStarted) {
            trigger_error('session_destroy(): Trying to destroy uninitialized session', E_USER_WARNING);
            return false;
        }
        self::$isStarted = false;
        self::isFile() ? \TlaPhp\op('cache_forget', 'session:' . self::$id) : self::$handler->destroy(self::$id);
        self::close();
        self::$id = '';
        return true;
    }
    public static function renew(bool $isOldDeleted): bool
    {
        if (!self::$isStarted) {
            trigger_error('session_regenerate_id(): Session ID cannot be regenerated when there is no active session', E_USER_WARNING);
            return false;
        }
        if (self::isFile()) {
            $isOldDeleted ? \TlaPhp\op('cache_forget', 'session:' . self::$id) : \TlaPhp\op('cache_put', 'session:' . self::$id, ['value' => \TlaPhp\freeze($_SESSION)], null);
        } else {
            $isOldDeleted ? self::$handler->destroy(self::$id) : self::$handler->write(self::$id, self::encode());
        }
        self::close();
        self::$id = self::newId();
        self::open();
        self::sendCookie();
        return true;
    }
    public static function reload(): bool
    {
        if (!self::$isStarted) {
            return false;
        }
        $_SESSION = self::isFile() ? \TlaPhp\thaw(self::$kept) : self::decode(self::$read);
        return true;
    }
    /** ini_set() of a setting of sessions. */
    public static function set(string $name, mixed $value): void
    {
        match ($name) {
            'name' => self::$name = (string) $value,
            'use_cookies' => self::$hasCookie = (bool) $value,
            'use_strict_mode' => self::$isStrict = (bool) $value,
            'cache_limiter' => self::$limiter = (string) $value,
            'cache_expire' => self::$minutes = (int) $value,
            'cookie_lifetime', 'cookie_path', 'cookie_domain', 'cookie_secure', 'cookie_httponly', 'cookie_samesite' => self::$cookie[substr($name, 7)] = $value,
            default => null,
        };
    }
}
}

namespace {
use TlaPhp\Php\App\Page;

function header(string $header, bool $replace = true, int $response_code = 0): void { Page::header($header, $replace, $response_code); }
function header_remove(?string $name = null): void { Page::remove($name); }
function headers_sent(&$filename = null, &$line = null): bool { return false; }
function headers_list(): array { return array_map(fn (array $header) => "{$header[0]}: {$header[1]}", Page::$headers); }
function header_register_callback(callable $callback): bool { Page::atHeaders(Closure::fromCallable($callback)); return true; }
function http_response_code(int $response_code = 0): int|bool
{
    if (!\TlaPhp\is_whole()) {
        return false;
    }
    $before = Page::$status;
    if ($response_code !== 0) {
        Page::$status = $response_code;
    }
    return $before;
}
function setcookie(string $name, $value = '', $expires_or_options = 0, $path = '', $domain = '', $secure = false, $httponly = false): bool
{
    Page::cookie($name, rawurlencode($value), is_array($expires_or_options) ? array_change_key_case($expires_or_options) : ['expires' => $expires_or_options, 'path' => $path, 'domain' => $domain, 'secure' => $secure, 'httponly' => $httponly]);
    return true;
}
function setrawcookie(string $name, $value = '', $expires_or_options = 0, $path = '', $domain = '', $secure = false, $httponly = false): bool
{
    Page::cookie($name, $value, is_array($expires_or_options) ? array_change_key_case($expires_or_options) : ['expires' => $expires_or_options, 'path' => $path, 'domain' => $domain, 'secure' => $secure, 'httponly' => $httponly]);
    return true;
}
function fastcgi_finish_request(): bool { \TlaPhp\note('fastcgi_finish_request() sends the answer before the rest is done; here the answer counts as sent at the end'); return true; }

function filter_has_var(int $input_type, string $var_name): bool { return isset(Page::sent('filter_has_var', $input_type)[$var_name]); }
function filter_input(int $type, string $var_name, int $filter = FILTER_DEFAULT, array|int $options = 0): mixed
{
    $sent = Page::sent('filter_input', $type);
    if (!array_key_exists($var_name, $sent)) {
        if (is_array($options) && is_array($options['options'] ?? null) && array_key_exists('default', $options['options'])) {
            return $options['options']['default'];
        }
        return ((is_array($options) ? $options['flags'] ?? 0 : $options) & FILTER_NULL_ON_FAILURE) !== 0 ? false : null;
    }
    return filter_var($sent[$var_name], $filter, $options);
}
function filter_input_array(int $type, array|int $options = FILTER_DEFAULT, bool $add_empty = true): array|false|null
{
    $sent = Page::sent('filter_input_array', $type);
    return $sent === [] ? null : filter_var_array($sent, $options, $add_empty);
}

function session_start(array $options = []): bool { return Page::start($options); }
function session_status(): int { return Page::$isStarted ? PHP_SESSION_ACTIVE : PHP_SESSION_NONE; }
function session_id(?string $id = null): string|false { $before = Page::$id; $id === null ? null : Page::$id = $id; return $before; }
function session_name(?string $name = null): string|false { $before = Page::$name; $name === null ? null : Page::$name = $name; return $before; }
function session_write_close(): bool { return Page::save(); }
function session_commit(): bool { return Page::save(); }
function session_abort(): bool { return Page::abort(); }
function session_reset(): bool { return Page::reload(); }
function session_destroy(): bool { return Page::destroy(); }
function session_unset(): bool { $_SESSION = []; return Page::$isStarted; }
function session_regenerate_id(bool $delete_old_session = false): bool { return Page::renew($delete_old_session); }
function session_encode(): string|false { return Page::$isStarted ? Page::encode() : false; }
function session_decode(string $data): bool { $_SESSION = Page::decode($data) + $_SESSION; return true; }
function session_gc(): int|false { return 0; }
function session_register_shutdown(): void {}
function session_cache_limiter(?string $value = null): string|false { $before = Page::$limiter; $value === null ? null : Page::$limiter = $value; return $before; }
function session_cache_expire(?int $value = null): int|false { $before = Page::$minutes; $value === null ? null : Page::$minutes = $value; return $before; }
function session_save_path(?string $path = null): string|false
{
    $before = (string) ini_get('session.save_path');
    $path === null || ini_set('session.save_path', $path);
    return $before;
}
function session_module_name(?string $module = null): string|false { return 'files'; }
function session_get_cookie_params(): array { return Page::$cookie; }
function session_set_cookie_params(array|int $lifetime_or_options, ?string $path = null, ?string $domain = null, ?bool $secure = null, ?bool $httponly = null): bool
{
    $new = is_array($lifetime_or_options) ? array_change_key_case($lifetime_or_options) : array_filter(['lifetime' => $lifetime_or_options, 'path' => $path, 'domain' => $domain, 'secure' => $secure, 'httponly' => $httponly], fn ($value) => $value !== null);
    Page::$cookie = array_replace(Page::$cookie, $new);
    return true;
}
function session_set_save_handler(...$arguments): bool
{
    if (!is_object($arguments[0]) || $arguments[0] instanceof Closure) {
        \TlaPhp\unsupported('session_set_save_handler() with functions is not modelled: give it a SessionHandlerInterface');
    }
    Page::setHandler($arguments[0]);
    return true;
}

/** Sends nothing: the scenario has it in Model::recorded('mail'). */
function mail(string $to, string $subject, string $message, array|string $additional_headers = [], string $additional_params = ''): bool
{
    if (\TlaPhp\op('call', "send mail to {$to}: {$subject}") === 1) {
        return false;
    }
    \TlaPhp\op('record', 'mail', $to);
    return true;
}

function opendir(string $directory, $context = null)
{
    $names = scandir($directory);
    if ($names === false) {
        return false;
    }
    $stream = fopen('php://memory', 'w+');
    fwrite($stream, implode("\n", $names));
    rewind($stream);
    return $stream;
}
function readdir($dir_handle = null): string|false { $name = fgets($dir_handle); return $name === false ? false : rtrim($name, "\n"); }
function rewinddir($dir_handle = null): void { rewind($dir_handle); }
function closedir($dir_handle = null): void { fclose($dir_handle); }

/** Every name of another server is there, and has one address that is nobody's in the network of the application. */
function gethostbyname(string $hostname): string
{
    if (filter_var($hostname, FILTER_VALIDATE_IP) !== false) {
        return $hostname;
    }
    if (preg_match('/(^|\.)localhost$/i', $hostname) === 1) {
        return '127.0.0.1';
    }
    if (preg_match('/\.(invalid|test|local|internal)$/i', $hostname) === 1) {
        return $hostname;
    }
    \TlaPhp\note('A name in the DNS is taken to be there, with the address of a public server');
    return '93.184.215.14';
}
function gethostbynamel(string $hostname): array|false
{
    $address = gethostbyname($hostname);
    return filter_var($address, FILTER_VALIDATE_IP) === false ? false : [$address];
}
function dns_get_record(string $hostname, int $type = DNS_ANY, &$authoritative_name_servers = null, &$additional_records = null, bool $raw = false): array|false
{
    $authoritative_name_servers = $additional_records = [];
    $address = gethostbyname($hostname);
    $records = [];
    if (filter_var($hostname, FILTER_VALIDATE_IP) === false && $address !== $hostname) {
        $any = ($type & (DNS_ANY | DNS_ALL)) === $type && $type >= DNS_ANY;
        if (($type & DNS_A) !== 0 || $any) {
            $records[] = ['host' => $hostname, 'class' => 'IN', 'ttl' => 300, 'type' => 'A', 'ip' => $address];
        }
        if (($type & DNS_MX) !== 0 || $any) {
            $records[] = ['host' => $hostname, 'class' => 'IN', 'ttl' => 300, 'type' => 'MX', 'pri' => 10, 'target' => "mail.{$hostname}"];
        }
    }
    return $records;
}
function checkdnsrr(string $hostname, string $type = 'MX'): bool
{
    return in_array(strtoupper($type), ['A', 'MX', 'ANY'], true) && gethostbyname($hostname) !== $hostname;
}
function dns_check_record(string $hostname, string $type = 'MX'): bool { return checkdnsrr($hostname, $type); }

/** A picture: the bytes of a PNG, and what was set for drawing. See Pictures. */
final class GdImage
{
    public string $bytes_ = '';
    public array $set_ = [];
}
final class OpenSSLAsymmetricKey
{
    public string $text_ = '';
    public ?string $phrase_ = null;
    public bool $isPrivate_ = false;
}
/** What other servers answer is what the scenario says: see App::http(). */
final class CurlHandle
{
    public array $options_ = [];
    public array $info_ = [];
    public int $errno_ = 0;
    public string $error_ = '';
}
function curl_init(?string $url = null): CurlHandle|false
{
    $handle = new CurlHandle();
    if ($url !== null) {
        $handle->options_[CURLOPT_URL] = $url;
    }
    return $handle;
}
function curl_setopt(CurlHandle $handle, int $option, mixed $value): bool { $handle->options_[$option] = $value; return true; }
function curl_setopt_array(CurlHandle $handle, array $options): bool { $handle->options_ = array_replace($handle->options_, $options); return true; }
function curl_reset(CurlHandle $handle): void { $handle->options_ = $handle->info_ = []; }
function curl_exec(CurlHandle $handle): string|bool
{
    if (!\TlaPhp\is_whole()) {
        \TlaPhp\unsupported('curl_exec() is modelled for a whole application only');
    }
    $options = $handle->options_;
    $body = $options[CURLOPT_POSTFIELDS] ?? null;
    $method = strtoupper($options[CURLOPT_CUSTOMREQUEST] ?? (($options[CURLOPT_NOBODY] ?? false) ? 'HEAD' : (($options[CURLOPT_POST] ?? false) || $body !== null ? 'POST' : (($options[CURLOPT_PUT] ?? false) ? 'PUT' : 'GET'))));
    $headers = [];
    foreach ($options[CURLOPT_HTTPHEADER] ?? [] as $header) {
        [$name, $value] = explode(':', $header, 2) + [1 => ''];
        $headers[strtolower(trim($name))] = trim($value);
    }
    if (isset($options[CURLOPT_USERPWD])) {
        $headers['authorization'] = 'Basic ' . base64_encode($options[CURLOPT_USERPWD]);
    }
    $url = (string) ($options[CURLOPT_URL] ?? '');
    $handle->errno_ = 0;
    try {
        [$status, $text, $answered] = \TlaPhp\Php\App::web_($method, $url, ['headers' => $headers, 'body' => is_array($body) ? $body : (string) $body]);
    } catch (\TlaPhp\Php\App\NoAnswer $error) {
        [$handle->errno_, $handle->error_, $handle->info_] = [$error->getCode(), $error->getMessage(), ['url' => $url, 'http_code' => 0, 'total_time' => 0.1]];
        return false;
    }
    $handle->info_ = ['url' => $url, 'content_type' => $answered['content-type'] ?? null, 'http_code' => $status, 'total_time' => 0.1, 'size_download' => (float) strlen($text), 'redirect_count' => 0, 'primary_ip' => '127.0.0.1'];
    $head = "HTTP/1.1 {$status} \r\n";
    foreach ($answered as $name => $value) {
        $head .= "{$name}: {$value}\r\n";
    }
    foreach (isset($options[CURLOPT_HEADERFUNCTION]) ? explode("\r\n", $head) : [] as $line) {
        $options[CURLOPT_HEADERFUNCTION]($handle, "{$line}\r\n");
    }
    $text = ($options[CURLOPT_HEADER] ?? false) ? "{$head}\r\n{$text}" : $text;
    $handle->info_['header_size'] = strlen($head) + 2;
    if (($options[CURLOPT_FAILONERROR] ?? false) && $status >= 400) {
        $handle->errno_ = CURLE_HTTP_RETURNED_ERROR;
        return false;
    }
    if (isset($options[CURLOPT_WRITEFUNCTION])) {
        $options[CURLOPT_WRITEFUNCTION]($handle, $text);
        return true;
    }
    if ($options[CURLOPT_RETURNTRANSFER] ?? false) {
        return $text;
    }
    echo $text;
    return true;
}
function curl_getinfo(CurlHandle $handle, ?int $option = null): mixed
{
    return match ($option) {
        null => $handle->info_,
        CURLINFO_RESPONSE_CODE => $handle->info_['http_code'] ?? 0,
        CURLINFO_CONTENT_TYPE => $handle->info_['content_type'] ?? null,
        CURLINFO_EFFECTIVE_URL => $handle->info_['url'] ?? '',
        CURLINFO_HEADER_SIZE => $handle->info_['header_size'] ?? 0,
        CURLINFO_TOTAL_TIME => $handle->info_['total_time'] ?? 0.0,
        default => \TlaPhp\unsupported('This information of curl_getinfo() is not modelled'),
    };
}
function curl_errno(CurlHandle $handle): int { return $handle->errno_; }
function curl_error(CurlHandle $handle): string { return $handle->errno_ !== CURLE_HTTP_RETURNED_ERROR ? ($handle->errno_ === 0 ? '' : $handle->error_) : 'The requested URL returned error: ' . ($handle->info_['http_code'] ?? 0); }
function curl_strerror(int $error_code): ?string { return $error_code === 0 ? 'No error' : "Error {$error_code}"; }
function curl_escape(CurlHandle $handle, string $string): string|false { return rawurlencode($string); }
function curl_unescape(CurlHandle $handle, string $string): string|false { return rawurldecode($string); }
function curl_close(CurlHandle $handle): void {}
}
