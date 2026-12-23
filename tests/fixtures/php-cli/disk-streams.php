<?php
// Streams, filters, wrappers of the program, and sockets between a program and itself.
$f = fopen('php://memory', 'w+');
var_dump(fwrite($f, "a,b;\"c d\"\nsecond\nthird"), rewind($f), fgetcsv($f, null, ',', '"', ''), ftell($f), fgets($f), stream_get_line($f, 100, 'r'), fgetc($f), feof($f), stream_get_contents($f), feof($f), fseek($f, -5, SEEK_END), fread($f, 2), ftruncate($f, 3), fstat($f)['size']);
fclose($f);
try {
    fwrite($f, 'x');
} catch (TypeError $error) {
    echo $error->getMessage(), "\n";
}
var_dump(file_get_contents('data:text/plain;base64,aGVsbG8='), file_get_contents('php://filter/read=string.toupper|string.rot13/resource=data:,abc'), @file_get_contents('php://filter/read=nope/resource=data:,abc'));

class Shout extends php_user_filter
{
    public function onCreate(): bool
    {
        echo "create {$this->filtername} ", var_export($this->params, true), "\n";
        return true;
    }

    public function filter($in, $out, &$consumed, bool $closing): int
    {
        while ($bucket = stream_bucket_make_writeable($in)) {
            $bucket->data = strtoupper($bucket->data) . '!';
            $consumed += $bucket->datalen;
            stream_bucket_append($out, $bucket);
        }
        return PSFS_PASS_ON;
    }

    public function onClose(): void
    {
        echo "close\n";
    }
}
var_dump(stream_filter_register('my.*', Shout::class), stream_filter_register('my.*', Shout::class), in_array('my.*', stream_get_filters(), true));
$f = fopen('php://memory', 'w+');
$filter = stream_filter_append($f, 'my.shout', STREAM_FILTER_WRITE, ['p' => 1]);
fwrite($f, 'one');
fwrite($f, 'two');
stream_filter_remove($filter);
fwrite($f, 'three');
rewind($f);
var_dump(stream_get_contents($f), file_get_contents('php://filter/my.x/resource=data:,abc'));

class Variables
{
    public $context;
    private int $at = 0;
    private string $name = '';

    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
    {
        $this->name = parse_url($path, PHP_URL_HOST);
        if ($mode === 'r' && !isset($GLOBALS[$this->name])) {
            return false;
        }
        $GLOBALS[$this->name] ??= '';
        return true;
    }

    public function stream_read(int $count): string
    {
        $text = substr($GLOBALS[$this->name], $this->at, $count);
        $this->at += strlen($text);
        return $text;
    }

    public function stream_write(string $text): int
    {
        $GLOBALS[$this->name] = substr($GLOBALS[$this->name], 0, $this->at) . $text . substr($GLOBALS[$this->name], $this->at + strlen($text));
        $this->at += strlen($text);
        return strlen($text);
    }

    public function stream_eof(): bool
    {
        return $this->at >= strlen($GLOBALS[$this->name]);
    }

    public function stream_stat(): array
    {
        return [];
    }

    public function url_stat(string $path, int $flags): array|false
    {
        return isset($GLOBALS[parse_url($path, PHP_URL_HOST)]) ? ['size' => 3] : false;
    }

    public function unlink(string $path): bool
    {
        unset($GLOBALS[parse_url($path, PHP_URL_HOST)]);
        return true;
    }
}
var_dump(stream_wrapper_register('var', Variables::class), in_array('var', stream_get_wrappers(), true));
var_dump(file_put_contents('var://text', "<?php return __FILE__ . 1 + 1;\n") , $text, file('var://text'), file_exists('var://text'), file_exists('var://other'), filesize('var://text'));
var_dump(fopen('var://other', 'r'), rename('var://text', 'var://new'), unlink('var://text'), isset($text));
$f = fopen('var://text', 'w');
var_dump(stream_get_meta_data($f)['wrapper_type'], fseek($f, 2), rewind($f), @stream_wrapper_register('var', Variables::class));
fclose($f);
$code = '<?php return [basename(__FILE__), 1 + 1];';
var_dump(include 'var://code');
var_dump(stream_wrapper_unregister('var'), @file_get_contents('var://code'));

// A server and its client
$server = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
$name = stream_socket_get_name($server, false);
$client = stream_socket_client("tcp://{$name}", $code, $message, 1);
$accepted = stream_socket_accept($server, 1, $peer);
var_dump($code, $message, $peer === stream_socket_get_name($client, false), stream_socket_get_name($client, true) === $name);
fwrite($client, "hello\nworld");
var_dump(stream_socket_recvfrom($accepted, 3, STREAM_PEEK), fgets($accepted), fread($accepted, 100));
stream_socket_shutdown($client, STREAM_SHUT_WR);
var_dump(fread($accepted, 10), feof($accepted), fwrite($accepted, 'bye'), fread($client, 10));
$read = [$client, $server];
$write = $except = null;
var_dump(stream_select($read, $write, $except, 0), $read);
fclose($accepted);
fclose($client);
fclose($server);
var_dump(@stream_socket_client("tcp://{$name}", $code, $message, 1), $code, $message, @stream_socket_client('nope://x', $code, $message), $message);
var_dump(gethostbyname('127.0.0.1'), gethostbyaddr('300.1.1.1'));

// Names without a file, which PHP does not say. That of a client without one is what was in its memory, so it differs.
$s = stream_socket_server("unix://\0qq-" . getmypid()); var_dump(stream_socket_get_name($s, false)); $c = stream_socket_client("unix://\0qq-" . getmypid()); var_dump(stream_socket_get_name($c, true), stream_socket_get_name($c, false)); $a = stream_socket_accept($s, 1, $p); var_dump(is_string($p), stream_socket_get_name($a, true), stream_socket_get_name($a, false));
