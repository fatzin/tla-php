<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

use PhpParser\Node;

/**
 * The functions of PHP a program may call. Those whose result depends on their
 * arguments alone are run by the host. The others are either answered by the
 * model (the clock, random tokens) or refused.
 */
final class Natives
{
    /** Functions of strings and numbers. Objects are only accepted where PHP turns them into strings. */
    private const string SCALAR = 'imagetypes gd_info zend_version password_algos mhash mhash_count mhash_get_block_size mhash_get_hash_name mhash_keygen_s2k image_type_to_mime_type image_type_to_extension iptcparse escapeshellcmd getservbyname getservbyport getprotobyname getprotobynumber openssl_encrypt openssl_decrypt openssl_error_string openssl_digest openssl_cipher_key_length preg_filter mb_substitute_character localeconv iconv_substr iconv_strrpos ini_parse_quantity getimagesizefromstring convert_uuencode convert_uudecode token_get_all token_name fnmatch gmmktime date_parse_from_format gzencode gzdecode gzdeflate gzinflate gzcompress gzuncompress zlib_encode zlib_decode zlib_get_coding_type hash_algos hash_hkdf hash_pbkdf2 hash_hmac_algos preg_grep count_chars quoted_printable_encode quoted_printable_decode parse_ini_string escapeshellarg password_needs_rehash mb_strripos mb_strcut mb_ltrim mb_rtrim mb_encode_mimeheader mb_encode_numericentity mb_decode_numericentity grapheme_extract grapheme_strpos grapheme_stripos grapheme_strrpos grapheme_strripos grapheme_str_split idn_to_ascii idn_to_utf8 str_increment str_decrement sodium_bin2base64 sodium_base642bin sodium_crypto_generichash sodium_crypto_sign_verify_detached sodium_crypto_shorthash openssl_cipher_iv_length locale_parse locale_compose timezone_identifiers_list date_parse checkdate strlen strspn strcspn strtolower strtoupper ucfirst lcfirst ucwords trim ltrim rtrim chop str_contains str_starts_with str_ends_with strpos stripos strrpos strripos substr substr_count substr_replace str_replace str_ireplace str_repeat str_pad str_split explode implode join strrev strcmp strcasecmp strncmp strncasecmp strnatcmp strnatcasecmp strstr stristr strrchr strtr sprintf vsprintf number_format nl2br htmlspecialchars htmlspecialchars_decode html_entity_decode htmlentities strip_tags addslashes stripslashes wordwrap chunk_split similar_text levenshtein soundex metaphone nl_langinfo quotemeta addcslashes sscanf str_word_count strpbrk substr_compare ctype_digit ctype_alpha ctype_alnum ctype_upper ctype_lower ctype_space ctype_punct ctype_xdigit mb_strlen mb_substr mb_strtolower mb_strtoupper mb_strpos mb_strrpos mb_str_split mb_convert_case mb_strwidth mb_strimwidth mb_substr_count mb_internal_encoding mb_convert_encoding mb_check_encoding mb_str_pad mb_trim mb_ucfirst mb_lcfirst iconv iconv_strlen utf8_encode utf8_decode ord chr bin2hex hex2bin dechex hexdec decbin bindec base_convert octdec decoct md5 sha1 crc32 hash hash_hmac hash_equals base64_encode base64_decode urlencode rawurlencode urldecode rawurldecode http_build_query parse_str parse_url preg_match preg_match_all preg_replace preg_split preg_quote preg_last_error preg_last_error_msg json_decode json_last_error json_last_error_msg json_validate intval floatval doubleval boolval is_numeric abs ceil floor round sqrt pow intdiv fmod fdiv exp log log10 log2 log1p sin cos tan asin acos atan atan2 pi hypot deg2rad rad2deg is_nan is_finite is_infinite array_sum array_product range bcadd bcsub bcmul bcdiv bcmod bccomp bcpow bcsqrt bcscale bcround bcfloor bcceil filter_var filter_var_array ip2long long2ip inet_pton inet_ntop version_compare basename dirname pathinfo str_getcsv ctype_graph ctype_print ctype_cntrl array_diff array_intersect array_fill_keys array_flip array_count_values natsort natcasesort array_multisort array_change_key_case pack unpack crypt password_get_info phpversion mb_detect_encoding strcoll stripcslashes convert_uuencode mb_strstr mb_stripos mb_strrchr mb_ord mb_chr mb_scrub grapheme_strlen grapheme_substr normalizer_normalize normalizer_is_normalized str_rot13 strchr hebrev sinh cosh tanh asinh acosh atanh expm1 fpow convert_uudecode get_html_translation_table mb_stristr mb_strrichr mb_list_encodings mb_encoding_aliases mb_preferred_mime_name mb_decode_mimeheader mb_convert_kana bcdivmod bcpowmod mt_getrandmax getrandmax';
    /** Functions that move values around without looking inside objects. */
    private const string MOVING = 'count in_array array_search array_keys array_values array_merge array_merge_recursive array_replace array_replace_recursive array_slice array_splice array_push array_pop array_shift array_unshift array_reverse array_key_first array_key_last array_first array_last array_fill array_pad array_chunk array_diff_key array_intersect_key array_is_list end reset current pos key next prev ksort krsort is_array is_string is_int is_integer is_long is_float is_double is_bool is_null is_scalar is_resource';
    /** Functions that call one of the program's own. */
    private const string CALLING = 'array_map array_filter usort uasort uksort array_reduce array_walk preg_replace_callback mb_ereg_replace_callback array_udiff array_uintersect array_diff_ukey array_intersect_ukey array_diff_uassoc array_intersect_uassoc array_udiff_assoc array_uintersect_assoc array_udiff_uassoc array_uintersect_uassoc';
    /** Where those take the function they call, if not last. */
    private const array CALLBACKS = ['array_map' => [0], 'array_filter' => [1], 'usort' => [1], 'uasort' => [1], 'uksort' => [1], 'array_reduce' => [1], 'array_walk' => [1], 'preg_replace_callback' => [1], 'mb_ereg_replace_callback' => [1]];
    /** Functions written here. */
    private const string OWN = 'mb_split settype proc_open array_combine max min symlink link readlink shell_exec exec pcntl_signal_dispatch cli_set_process_title pcntl_signal_get_handler pcntl_alarm connection_aborted hash_copy hash_final hash_update hash_init filetype get_declared_traits gc_status php_strip_whitespace session_create_id putenv fileinode tlaphp\\shelf tlaphp\\symfony_fingerprint stream_set_chunk_size stream_context_set_option stream_context_set_options stream_context_set_params stream_context_set_default stream_context_get_options stream_context_get_params stream_context_get_default stream_context_create simplexml_load_string simplexml_load_file tlaphp\\xml libxml_get_errors libxml_get_last_error fopen fclose fread fwrite fputs fgets fgetc feof ftell fseek rewind ftruncate fflush fstat fgetcsv fputcsv fpassthru stream_get_contents stream_get_line stream_get_meta_data stream_copy_to_stream stream_set_blocking stream_set_timeout stream_set_write_buffer stream_set_read_buffer stream_is_local flock get_resource_type get_resource_id tmpfile vfprintf fprintf curl_version stream_get_wrappers stream_wrapper_register stream_wrapper_unregister stream_wrapper_restore sys_get_temp_dir getmypid php_uname gethostname getcwd umask clearstatcache gc_mem_caches memory_get_peak_usage memory_reset_peak_usage libxml_use_internal_errors libxml_clear_errors setlocale is_writable is_executable is_link opcache_is_script_cached opcache_invalidate stream_isatty pcntl_async_signals pcntl_signal extract tlaphp\\watch tlaphp\\class_files tlaphp\\track tlaphp\\tracked tlaphp\\watched get_error_handler get_exception_handler tlaphp\\is_whole tlaphp\\has_failures tlaphp\\forget_statics tlaphp\\symfony_container tlaphp\\stand_in file tlaphp\\kept tlaphp\\keep scandir realpath filemtime filesize get_declared_classes get_declared_interfaces tlaphp\\copy tlaphp\\reflect get_cfg_var array_intersect_assoc ini_get class_alias gettype call_user_func call_user_func_array extension_loaded getenv file_exists is_file is_dir is_readable file_get_contents func_get_args func_num_args func_get_arg function_exists is_callable is_object is_iterable is_countable is_a is_subclass_of get_class get_class_methods get_parent_class get_object_vars get_debug_type class_exists interface_exists enum_exists trait_exists method_exists property_exists iterator_to_array iterator_count json_encode compact strval count array_column array_find array_find_key array_any array_all sort rsort asort arsort array_diff_assoc array_unique in_array array_search time microtime hrtime date gmdate mktime strtotime sleep usleep random_bytes uniqid random_int rand mt_rand array_rand shuffle str_shuffle lcg_value spl_object_id spl_object_hash trigger_error user_error error_log define defined constant printf vprintf print_r var_dump var_export password_hash password_verify set_time_limit ignore_user_abort class_implements class_parents class_uses array_walk_recursive assert clone serialize unserialize tlaphp\\op tlaphp\\date tlaphp\\unsupported tlaphp\\invalid tlaphp\\native_json tlaphp\\param_types tlaphp\\halt tlaphp\\where tlaphp\\attributes tlaphp\\construct tlaphp\\uninitialized tlaphp\\write_property tlaphp\\read_property tlaphp\\properties tlaphp\\call tlaphp\\constant tlaphp\\freeze tlaphp\\thaw tlaphp\\attempt tlaphp\\migrations tlaphp\\returned tlaphp\\classes_in tlaphp\\classes_with tlaphp\\classes_of tlaphp\\methods_with tlaphp\\traits tlaphp\\declared_in tlaphp\\sql tlaphp\\note tlaphp\\method_info tlaphp\\is_stub tlaphp\\token tlaphp\\is_used tlaphp\\caller tlaphp\\oid tlaphp\\lazy tlaphp\\missing tlaphp\\blank tlaphp\\fill_defaults tlaphp\\wake tlaphp\\is_lazy tlaphp\\settle tlaphp\\is_settled tlaphp\\write_raw tlaphp\\yaml tlaphp\\is_xml tlaphp\\dotenv tlaphp\\render tlaphp\\destroy tlaphp\\run_each tlaphp\\values tlaphp\\file_has tlaphp\\version_of tlaphp\\column_size tlaphp\\placeholders tlaphp\\plural tlaphp\\singular tlaphp\\ascii gc_collect_cycles memory_get_usage error_reporting ini_set register_shutdown_function error_get_last error_clear_last ob_start ob_get_clean ob_get_contents ob_end_clean ob_end_flush ob_get_flush ob_flush ob_clean ob_get_level ob_get_length flush set_error_handler restore_error_handler set_exception_handler restore_exception_handler get_defined_vars get_called_class get_class_vars get_mangled_object_vars forward_static_call forward_static_call_array debug_backtrace debug_print_backtrace iterator_apply gc_enable gc_disable gc_enabled spl_autoload_register spl_autoload_unregister spl_autoload_functions spl_autoload_extensions spl_autoload_call spl_autoload spl_classes preg_replace_callback_array print tlaphp\\trace_text tlaphp\\exception_text tlaphp\\weak tlaphp\\deprecated tlaphp\\warn tlaphp\\plain_property tlaphp\\is_ddl tlaphp\\is_catalog tlaphp\\statements_of tlaphp\\pieces_of tlaphp\\only_migrated tlaphp\\project_file tlaphp\\root tlaphp\\draw tlaphp\\run_page fileowner filegroup tlaphp\\intl highlight_string highlight_file show_source connection_status posix_isatty posix_getpid posix_getuid posix_geteuid posix_getgid ob_implicit_flush php_sapi_name get_include_path set_include_path stream_resolve_include_path get_included_files get_required_files openlog syslog closelog ob_list_handlers tlaphp\\pages tlaphp\\set_input chdir readfile tlaphp\\dom_read tlaphp\\dom_write tlaphp\\dom_query tlaphp\\finfo strtok gettimeofday idate getdate localtime date_default_timezone_get date_default_timezone_set sizeof mb_convert_variables tlaphp\\lazies tlaphp\\is_command_line tlaphp\\instance tlaphp\\fiber tlaphp\\file time_nanosleep time_sleep_until get_browser get_current_user tlaphp\\table tlaphp\\as_properties mt_srand srand ini_restore ini_get_all ini_alter php_ini_loaded_file php_ini_scanned_files assert_options tlaphp\\incomplete tlaphp\\given tlaphp\\serialized tlaphp\\parts ob_get_status array_key_exists key_exists get_defined_constants exit die register_tick_function unregister_tick_function';

    /** Functions that open streams of their own, and how many. */
    private const array OPENING = ['file_get_contents' => 1, 'file_put_contents' => 1, 'file' => 1, 'readfile' => 1, 'scandir' => 1, 'copy' => 2];

    /** Settings that PHP has without a php.ini. */
    private const array SETTINGS = [
        'arg_separator.input' => '&', 'arg_separator.output' => '&', 'default_charset' => 'UTF-8', 'default_mimetype' => 'text/html', 'display_errors' => '0', 'error_log' => '',
        'file_uploads' => '1', 'html_errors' => '0', 'max_execution_time' => '30', 'max_file_uploads' => '20', 'max_input_vars' => '1000', 'memory_limit' => '128M', 'output_buffering' => '0',
        'session.auto_start' => '0', 'session.cache_expire' => '180', 'session.cache_limiter' => 'nocache', 'session.cookie_domain' => '', 'session.cookie_httponly' => '0', 'session.cookie_lifetime' => '0', 'session.cookie_path' => '/', 'session.cookie_samesite' => '',
        'session.cookie_secure' => '0', 'session.gc_divisor' => '100', 'session.gc_probability' => '1', 'session.lazy_write' => '1', 'session.save_handler' => 'files', 'session.save_path' => '', 'session.serialize_handler' => 'php', 'session.use_cookies' => '1',
        'session.use_only_cookies' => '1', 'session.use_strict_mode' => '0', 'session.use_trans_sid' => '0',
        'pcre.backtrack_limit' => '1000000', 'pcre.jit' => '1', 'pcre.recursion_limit' => '100000', 'post_max_size' => '8M', 'precision' => '14', 'serialize_precision' => '-1', 'upload_max_filesize' => '2M', 'variables_order' => 'EGPCS',
        'zend.assertions' => '-1', 'zend.exception_ignore_args' => '0', 'date.timezone' => '', 'open_basedir' => '', 'session.gc_maxlifetime' => '1440', 'session.name' => 'PHPSESSID',
    ];

    /** The body of the request, for php://input. */
    public string $input = '';
    /** @var array<int, bool> streams whose text is output of the program, and whether it goes past the buffers: php://output does not, php://stdout does */
    private array $shown = [];
    /** @var array<string, string> the kind of each function */
    private static array $kinds = [];
    /** @var array<string, array<int, string>> the names of the parameters taken by reference, by position; the last may be variadic */
    private array $references = [];
    /** @var array<string, array{int, int, list<array{string, Node, string, bool}|null>}> what each function takes */
    private array $parameters = [];
    /** @var \WeakMap<Obj, mixed>|null what each WeakMap holds, and what each WeakReference refers to */
    private ?\WeakMap $weakMaps = null;
    /** @var \WeakMap<Obj, \WeakReference<Obj>>|null the WeakReference made for each object */
    private ?\WeakMap $weakReferences = null;
    /** @var array<int, \stdClass> the objects that json_encode() is in */
    private array $written = [];
    public int $tokens = 0;
    /** @var array<string, list<string>> the classes found in each directory */
    private array $usable = [];
    /** @var array<string, list<string>> */
    private array $ofType = [];
    /** @var array<int, array{int, Obj}> the numbers of the objects that were made into data so far */
    private array $frozen = [];
    /** @var array<int, true> those that came up again */
    private array $again = [];
    /** @var array<int, Obj> */
    private array $thawed = [];
    /** @var array<string, string>|null */
    private ?array $environment = null;
    /** What makes the random tokens of a process differ from those of others. */
    public string $seed = 'main';

    private ?Reflector $reflector = null;

    public function __construct(private readonly Interpreter $interpreter)
    {
        if (self::$kinds === []) {
            foreach (['scalar' => self::SCALAR, 'moving' => self::MOVING, 'calling' => self::CALLING, 'own' => self::OWN . ' ' . Files::FUNCTIONS] as $kind => $names) {
                self::$kinds = array_merge(self::$kinds, array_fill_keys(explode(' ', $names), $kind));
            }
            self::$kinds += array_fill_keys([...Disk::getFunctions(), ...Network::getFunctions(), ...Processes::getFunctions(), ...array_keys(Headers::FUNCTIONS + Installation::FUNCTIONS), 'getopt', 'get_defined_functions', 'register_tick_function', 'unregister_tick_function', 'strptime'], 'disk') + array_fill_keys([...Pictures::getFunctions(), ...Keys::FUNCTIONS], 'picture');
        }
    }

    private ?Files $files = null;
    private ?Disk $disk = null;
    /** The name before what syslog() writes, when that is to be shown too. */
    private ?string $log = null;

    /** The files of a program on the command line. */
    public function disk(): Disk
    {
        return $this->disk ??= new Disk($this->interpreter);
    }

    /** What the program calls the paths in a message of the host. */
    public function show(string $message): string
    {
        if ($this->printer !== null && preg_match('/^v?sprintf(?=\(\): )/', $message, $match) === 1) {
            $message = $this->printer . substr($message, strlen($match[0]));
        }
        return $this->disk === null ? $message : $this->disk->show($message);
    }

    /** Whether the setting open_basedir lets the program reach a path. */
    public function isAllowed(string $path): bool
    {
        return ($this->disk ??= new Disk($this->interpreter))->isAllowed($path);
    }

    public function endDisk(bool $isClosed): void
    {
        $isClosed ? $this->disk?->close() : $this->disk?->end();
    }

    /** The text of a file that the application wrote and now includes, such as a template that was compiled. */
    public function findWritten(string $path): ?string
    {
        return $this->files()?->getCode($path);
    }

    /** A name that no other process makes. */
    public function makeName(int $length): string
    {
        return substr(md5("{$this->seed}/" . ++$this->tokens), 0, $length);
    }

    /** Null where what a scenario tells does not include files. */
    private function files(): ?Files
    {
        return $this->interpreter->program->isWhole ? $this->files ??= new Files($this->interpreter) : null;
    }

    public function reset(): void
    {
        $this->tokens = 0;
        $this->files?->reset();
        $this->environment = null;
    }

    /** @return array<string, mixed> */
    public function leaveProcess(): array
    {
        $process = ['tokens' => $this->tokens, 'seed' => $this->seed, 'environment' => $this->environment, 'frozen' => $this->frozen, 'again' => $this->again, 'thawed' => $this->thawed, 'files' => $this->files];
        $this->files = null;
        return $process;
    }

    /** @param array<string, mixed> $process */
    public function enterProcess(array $process): void
    {
        foreach ($process as $name => $value) {
            $this->$name = $value;
        }
    }

    /**
     * @param array<string, mixed> $process
     * @return array<string, mixed>
     */
    public function copyProcess(array $process): array
    {
        if ($process['frozen'] !== [] || $process['thawed'] !== []) {
            throw new World\NotCopied('data that is being made');
        }
        $process['files'] = $process['files']?->copy();
        return $process;
    }

    public function getTokens(): int
    {
        return $this->tokens;
    }

    public function setTokens(int $tokens): void
    {
        $this->tokens = $tokens;
    }

    public function has(string $name): bool
    {
        $name = strtolower(ltrim($name, '\\'));
        if ($this->interpreter->isCommandLine && !isset($this->disabled[$name]) && HostObjects::hasFunction($name)) {
            return true;
        }
        $kind = isset($this->disabled[$name]) ? null : self::$kinds[$name] ?? null;
        if ($kind === null || !$this->interpreter->isCommandLine) {
            return $this->isOfKind($name, $kind);
        }
        return $this->isThere[$name] ??= $this->isOfKind($name, $kind);
    }

    /** Writes bytes to a file or a stream of the program, or shows them. */
    private function put(mixed $target, string $bytes): bool
    {
        if ($target === null || $target === 'php://output') {
            $this->interpreter->output .= $bytes;
            return true;
        }
        return $this->own(is_string($target) ? 'file_put_contents' : 'fwrite', [$target, $bytes], false) !== false;
    }

    /** @var array<string, bool> */
    private array $isThere = [];

    private function isOfKind(string $name, ?string $kind): bool
    {
        if ($kind === 'picture') {
            return $this->interpreter->program->isWhole && self::reflect($name) !== null;
        }
        // A command of an application asks for its options too.
        if ($name === 'getopt' && $this->interpreter->isPage) {
            return true;
        }
        return ($kind === 'own' && $name !== 'print' && (PHP_VERSION_ID >= 80400 || ($name !== 'exit' && $name !== 'die'))) || ($kind !== null && ($kind !== 'disk' || $this->interpreter->isCommandLine || (in_array($name, ['phpinfo', 'stream_socket_client', 'fsockopen'], true) && $this->interpreter->program->isWhole)) && ($name === 'getopt' || isset(Headers::FUNCTIONS[$name]) || self::reflect($name) !== null));
    }

    /** Whether a stub of a web application has it too, which is not for the command line. */
    public function isOfStub(string $name): bool
    {
        $name = strtolower(ltrim($name, '\\'));
        return isset(Headers::FUNCTIONS[$name]) || in_array($name, ['opendir', 'readdir', 'rewinddir', 'closedir'], true);
    }

    /** @var array<string, true> functions that the setting disable_functions takes away */
    public array $disabled = [];

    /** Whether it is a function of PHP that this can run, though perhaps not in this PHP. */
    public function isKnown(string $name): bool
    {
        $name = strtolower(ltrim($name, '\\'));
        return isset(self::$kinds[$name]) || HostObjects::hasFunction($name);
    }

    /** The same with what `${name}` stands for: a setting that PHP was started with, or else a variable of the environment. */
    private function fillVariables(string $text, bool $isQuoted = false, bool $isSection = false): string
    {
        $variable = '(?<!\\\\)\$\{((?:[^=\n\r\t;&|^$~(){}!"\[\]\x00:]|:(?!-))+)(:-((?:[^{}]|\$\{(?:[^{}]|(?-1))*\})*))?\}';
        $other = $isQuoted ? '' : '"(?:[^"\\\\]|\\\\.)*"|\'[^\'\n]*\'|;[^\n]*|';
        return (string) preg_replace_callback("/{$other}(?P<variable>(?P<text>{$variable}))/s", function (array $found) use ($text, $isQuoted, $isSection): string {
            $at = $found[0][1];
            $found = array_map(static fn (array $part) => $part[0], array_filter($found, static fn (array $part) => $part[1] >= 0));
            if (!isset($found['variable'])) {
                return $found[0][0] === '"' ? '"' . $this->fillVariables(substr($found[0], 1, -1), true) . '"' : $found[0];
            }
            $value = $this->interpreter->settings()->findGiven($found[3]);
            $value = is_string($value) ? $value : $this->readEnvironment()[$found[3]] ?? null;
            if ($value === null) {
                return '${tlaphp-unknown' . (isset($found[4]) ? ':-' . $this->fillVariables($found[5], $isQuoted) : '') . '}';
            }
            $isPlain = preg_match('~^[a-z][\w./ -]*$~iD', $value) === 1 && preg_match('/\b(?:true|false|null|yes|no|none|on|off)\b/i', $value) !== 1 && !HostNames::hasConstant($value) && !isset($this->interpreter->defined[$value]);
            if (!$isQuoted && ($isPlain || ($isSection && preg_match('~^[\w./ -]+$~D', $value) === 1))) {
                return $value;
            }
            if (!$isQuoted && (preg_match('/[^\s|&^~!()="\'][ \t]+$/D', substr($text, 0, $at)) === 1 || preg_match('/\G[ \t]+[^\s|&^~!();"\']/', $text, offset: $at + strlen($found[0])) === 1)) {
                throw $this->interpreter->unsupported("Spaces around \${{$found[3]}} in a text of settings are not modelled");
            }
            $value = addcslashes($value, '"\\$');
            return $isQuoted ? $value : "\"{$value}\"";
        }, $text, flags: PREG_OFFSET_CAPTURE);
    }

    /** A text of settings with the values of the constants that the program made, which the host does not know. */
    public function fillConstants(string $text): string
    {
        if ($this->interpreter->isCommandLine && str_contains($text, '${')) {
            // The name of a section has no constants, so what stands there needs no quotes, after which PHP drops spaces.
            $text = (string) preg_replace_callback('/^[ \t]*\[.*$/m', fn (array $line) => $this->fillVariables($line[0], false, true), $text);
            $text = $this->fillVariables($text);
        }
        $names = array_filter(array_keys($this->interpreter->defined), static fn (string $name) => preg_match('/^(?!(?:true|false|null|yes|no|none|on|off)$)[a-z_]\w*$/iD', $name) === 1 && !HostNames::hasConstant($name));
        if ($names === [] || strpbrk($text, '=') === false) {
            return $text;
        }
        $token = '/"(?:[^"\\\\]|\\\\.)*"|\'[^\']*\'|;.*|(?:(?<![^\s|&^~!()="])(?:' . implode('|', $names) . ')(?![^\s|&^~!();"])|(?<=:-)(?:' . implode('|', $names) . ')(?=\}))/';
        return (string) preg_replace_callback('/^([^=\n;]*=)(.*)$/m', fn (array $line) => $line[1] . preg_replace_callback($token, function (array $found) use ($line): string {
            if (in_array($found[0][0], ['"', "'", ';'], true)) {
                return $found[0];
            }
            $value = $this->interpreter->defined[$found[0]];
            $value = is_scalar($value) || $value === null ? (string) $value : null;
            if ($value !== null && preg_match('/^(?!.*\b(?:true|false|null|yes|no|none|on|off)\b)[a-z][a-z ]*[a-z]$/iD', $value) === 1 && !isset($this->interpreter->defined[$value])) {
                return $value; // so that the spaces around it stay
            }
            return $value === null || preg_match('/[^\s|&^~!()="\'][ \t]+' . $found[0] . '\b|\b' . $found[0] . '[ \t]+[^\s|&^~!();"\']/', $line[2]) === 1 || strpbrk($value, "\"\\\\$\n") !== false ? throw $this->interpreter->unsupported("The constant {$found[0]} in a text of settings is not modelled") : "\"{$value}\"";
        }, $line[2]), $text);
    }

    /** Whether PHP has a function that is turned off here, so that function_exists() does not tell. */
    public static function isOff(string $name): bool
    {
        static $off = null;
        $off ??= array_flip(array_map(trim(...), explode(',', strtolower((string) ini_get('disable_functions')))));
        return isset($off[strtolower(ltrim($name, '\\'))]) && $name !== '';
    }

    /** What PHP says of a function of its own, also of one that the host is never asked for. */
    public static function reflect(string $name): ?\ReflectionFunctionAbstract
    {
        if (Processes::has($name)) {
            return Processes::reflect($name);
        }
        return Network::has($name) ? new \ReflectionMethod(Network::class, $name) : (HostNames::hasFunction($name) ? new \ReflectionFunction($name) : null);
    }

    /** @return array<int, string> */
    private function getReferences(string $name): array
    {
        $name = strtolower(ltrim($name, '\\'));
        if (!isset($this->references[$name])) {
            $this->references[$name] = [];
            if (($function = self::reflect($name)) !== null) {
                foreach ($function->getParameters() as $index => $parameter) {
                    if ($parameter->isPassedByReference()) {
                        $this->references[$name][$index] = $parameter->getName();
                    }
                }
            }
        }
        return $this->references[$name];
    }

    public function takesReferences(string $name): bool
    {
        return $this->getReferences($name) !== [];
    }

    /** The number of the parameter that takes an argument by reference, or null when it takes a copy. */
    public function findReference(string $name, int|string $key): ?int
    {
        $references = $this->getReferences($name);
        if (is_string($key)) {
            $index = array_search($key, $references, true);
            return $index === false ? null : $index;
        }
        $last = array_key_last($references);
        return isset($references[$key]) ? $key : ($last !== null && $key > $last && in_array(strtolower(ltrim($name, '\\')), ['array_multisort', 'sscanf', 'fscanf'], true) ? $last : null);
    }

    public function getParameterName(string $name, int $index): string
    {
        return $this->getReferences($name)[$index] ?? '';
    }

    public function getReflector(): Reflector
    {
        return $this->reflector ??= new Reflector($this->interpreter);
    }

    /** Whether it takes a value too where it can take a reference. */
    public function prefersReference(string $name): bool
    {
        return in_array(strtolower(ltrim($name, '\\')), ['array_multisort', 'extract'], true);
    }

    /** Whether the next call is one by a name in a value, which functions that look at the variables of their caller refuse. */
    public bool $isDynamic = false;

    /** @param array<int|string, mixed> $args */
    private function refuseNames(string $name, array $args): void
    {
        $function = array_is_list($args) ? null : self::reflect($name);
        if ($function === null) {
            return;
        }
        $names = array_map(static fn (\ReflectionParameter $parameter) => $parameter->getName(), $function->getParameters());
        foreach ($function->isVariadic() ? [] : array_keys($args) as $key) {
            if (is_string($key) && !in_array($key, $names, true)) {
                throw $this->interpreter->error('Error', "Unknown named parameter \${$key}");
            }
        }
    }

    /** Whether PHP only lets a function be called by its name, for it uses the variables of its caller. */
    public static function isBound(string $name): bool
    {
        return in_array(strtolower(ltrim($name, '\\')), ['extract', 'compact', 'get_defined_vars', 'func_get_args', 'func_get_arg', 'func_num_args'], true);
    }

    /**
     * Refuses a call of such a function through a variable or a closure.
     *
     * @param array<int|string, mixed> $args
     */
    public function forbid(string $name, array $args, bool $isStrict): never
    {
        $name = strtolower(ltrim($name, '\\'));
        $this->interpreter->running[] = [$this->interpreter->current, $name, $args];
        try {
            $this->check($name, array_is_list($args) ? $args : $this->position($name, $args), $isStrict, null, true);
            throw $this->interpreter->error('Error', "Cannot call {$name}() dynamically");
        } finally {
            array_pop($this->interpreter->running);
        }
    }

    /** @param array<int|string, mixed> $args */
    public function call(string $name, array $args, bool $isStrict): mixed
    {
        $name = strtolower(ltrim($name, '\\'));
        $this->interpreter->destroyDue();
        $kind = self::$kinds[$name] ?? null;
        [$isDynamic, $this->isDynamic] = [$this->isDynamic, false];
        // A function that gets a number of BcMath is called as in a whole program: PHP refuses it where a float is wanted, and its text must not pass for one.
        $isShown = ($this->interpreter->isCommandLine || ($this->interpreter->hosts !== null && Arrays::hasNumbers($args))) && !str_starts_with($name, 'tlaphp\\');
        if ($isShown && $this->interpreter->current?->isStub !== true && ($said = Deprecations::describe($name, true)) !== '') {
            $this->interpreter->deprecate($said);
        }
        if ($isShown) {
            $this->refuseNames($name, $args);
            $this->interpreter->running[] = [$this->interpreter->current, $name, $args];
        }
        try {
            if ($name === 'strtr' && $isShown && count($args) === 2 && array_is_list($args) && !is_array($args[1])) {
                throw $this->interpreter->error('TypeError', 'strtr(): Argument #2 ($from) must be of type array, ' . Types::nameOf($args[1]) . ' given');
            }
            if ($isShown && $this->interpreter->current?->isStub !== true && array_is_list($args)) {
                $args = $this->check($name, $args, $isStrict);
            }
            if ($isDynamic && in_array($name, ['compact', 'extract', 'func_get_args', 'func_get_arg', 'func_num_args', 'get_defined_vars'], true) && $this->interpreter->isCommandLine) {
                throw $this->interpreter->error('Error', "Cannot call {$name}() dynamically");
            }
            if ($this->interpreter->hosts !== null && $this->interpreter->isCommandLine && HostObjects::hasFunction($name)) {
                return $this->interpreter->hosts->callFunction($name, $args, $isStrict);
            }
            if ($name === 'pow' && ($this->interpreter->hosts?->operate(...array_values($args)) !== null || in_array(true, array_map(static fn (mixed $arg) => $arg instanceof Obj, $args), true))) {
                return $this->interpreter->operate('**', ...array_values($args));
            }
            if ($isShown && $this->interpreter->bufferer->isBusy() && ($name === 'php_strip_whitespace' || (in_array($name, ['highlight_string', 'highlight_file', 'show_source'], true) && ($args[1] ?? false) === true))) {
                $this->interpreter->bufferer->refuseUse($name === 'show_source' ? 'highlight_file' : $name);
            }
            if ($name === 'array_merge_recursive' && array_is_list($args) && Arrays::hasObjects($args)) {
                return $this->arrays()->mergeRecursive($args);
            }
            if ($isShown && isset(self::POINTING[$name]) && $args[0] instanceof Obj) {
                return $this->arrays()->point($name, $args[0]);
            }
            if (isset(Installation::FUNCTIONS[$name])) {
                return Installation::call($this->interpreter, $name, array_is_list($args) ? $args : $this->position($name, $args));
            }
            if ($isShown && isset(Headers::FUNCTIONS[$name])) {
                return $this->interpreter->headers()->call($name, $args);
            }
            if ($isShown && $name === 'get_resource_id') {
                return $this->interpreter->resourceNumber($args[0]);
            }
            if ($this->interpreter->isCommandLine && Disk::has($name)) {
                $result = $this->disk()->call($name, array_is_list($args) ? $args : $this->position($name, $args), $isStrict);
                if (is_resource($result)) {
                    $this->interpreter->resourceNumber($result);
                    is_string($args[0] ?? null) && preg_match('~^(data:|php://temp)~i', $args[0]) === 1 && $this->interpreter->skipResources(1);
                } elseif (isset(self::OPENING[$name]) && $result !== false) {
                    $this->interpreter->skipResources(self::OPENING[$name]);
                }
                return $result;
            }
            if ($kind === 'picture' && $this->files() !== null) {
                $args = array_is_list($args) ? $args : $this->position($name, $args);
                $read = fn (string $path): string|false => $this->own('file_get_contents', [$path], false);
                return in_array($name, Keys::FUNCTIONS, true) ? Keys::call($this->interpreter, $name, $args, $read) : Pictures::call($name, $args, $read, fn (mixed $target, string $bytes): bool => $this->put($target, $bytes));
            }
            if ($kind === 'own' || $kind === 'disk') {
                return $this->own($name, $args, $isStrict);
            }
            if (($isShown || $name === 'array_change_key_case') && (isset(Arrays::LOOKING[$name]) || in_array($name, ['intval', 'floatval', 'doubleval', 'boolval'], true)) && array_is_list($args)) {
                if (!isset(Arrays::LOOKING[$name])) {
                    if ($args[0] instanceof Obj || Interpreter::isResource($args[0])) {
                        return $this->interpreter->castTo(['intval' => 'int', 'boolval' => 'bool'][$name] ?? 'float', $args[0]);
                    }
                } elseif (Arrays::hasObjects($args) || Arrays::hasResources($args)) {
                    return $this->arrays()->look($name, $args);
                }
            }
            if ($kind === 'calling') {
                if (!array_is_list($args)) {
                    $args = $this->position($name, $args);
                }
                if (preg_match('/^array_u?(diff|intersect)/', $name) === 1) {
                    $last = count($args) - (preg_match('/^array_u(diff|intersect)_u/', $name) === 1 ? 2 : 1);
                    $keys = range(max(0, $last), max(0, count($args) - 1));
                }
                foreach ($keys ?? self::CALLBACKS[$name] ?? [array_key_last($args)] as $key) {
                    $lambda = $this->interpreter->toLambda($args[$key] ?? null, $why);
                    if ($lambda !== null) {
                        $args[$key] = $name === 'array_walk' ? $lambda : fn (mixed ...$values) => $this->callback($name, $lambda, $values);
                    } elseif (is_callable($args[$key] ?? null)) {
                        // The host would really call it, with all it can do to this machine.
                        throw $this->interpreter->unsupported("{$name}() with a function that is not modelled, " . (is_string($args[$key]) ? "{$args[$key]}()" : 'a method of PHP') . ', is not supported');
                    } elseif (($args[$key] ?? null) !== null) {
                        $this->needCallable($name, $args[$key], (int) $key + 1, preg_match('/diff|intersect/', $name) === 1 ? '' : 'callback', in_array($name, ['array_map', 'array_filter'], true));
                    }
                }
                foreach (isset($last) ? $args : [] as $key => $arg) {
                    if ($key < $last && !is_array($arg)) {
                        throw $this->interpreter->error('TypeError', "{$name}(): Argument #" . ($key + 1) . ($key === 0 ? ' ($array)' : '') . ' must be of type array, ' . Types::nameOf($arg) . ' given');
                    }
                }
                if ($name === 'array_walk') {
                    $this->arrays()->walk($args[0], $args[1] ?? throw new \LogicException('array_walk'), array_slice($args, 2), false);
                    return true;
                }
                if (str_starts_with($name, 'preg_')) {
                    foreach ($this->interpreter->isCommandLine ? [0 => 'pattern', 2 => 'subject'] : [2 => 'subject'] as $key => $parameter) {
                        $args[$key] = $this->plainText($name, $args[$key] ?? null, $key + 1, $parameter);
                    }
                }
            } elseif ($kind === 'scalar') {
                if ($isShown && array_is_list($args) && isset($args[0]) && is_string($args[0])) {
                    if ($name === 'sprintf') {
                        [$format, $values] = Formats::fit($this->interpreter, $args[0], array_slice($args, 1));
                        $args = [$format, ...$values];
                    } elseif ($name === 'vsprintf' && is_array($args[1] ?? null)) {
                        [$args[0], $args[1]] = Formats::fit($this->interpreter, $args[0], array_values($args[1]));
                    }
                }
                foreach ($args as $key => $arg) {
                    if ($this->findReference($name, $key) !== null) {
                        if (in_array($name, ['natsort', 'natcasesort', 'array_multisort'], true) && is_array($arg) && Arrays::hasObjects($arg)) {
                            return $name === 'array_multisort' ? $this->arrays()->multisort($args) : $this->arrays()->sort($name, $args[$key], 0);
                        }
                    } elseif ($name === 'array_diff' || $name === 'array_intersect') {
                        if (Arrays::hasObjects($arg)) {
                            return $this->arrays()->compareTexts($name, $args);
                        }
                    } elseif (is_array($arg) && in_array($name, ['mb_check_encoding', 'mb_convert_encoding'], true)) {
                        $args[$key] = !$this->holdsObjects($arg) ? $arg : ($name === 'mb_convert_encoding' && $key === 2 ? array_map(fn (mixed $one) => $this->plain($one, $name, true), $arg) : self::replaceObjects($arg)); // the host sees which arrays hold themselves
                    } elseif (is_array($arg) && str_starts_with($name, 'preg_') && !$this->holdsObjects($arg)) {
                        continue; // its references stay
                    } elseif ($arg instanceof Obj && str_starts_with($name, 'ctype_') && $isShown) {
                        $this->interpreter->deprecate("{$name}(): Argument of type {$this->interpreter->showClass($arg->class)} will be interpreted as string in the future");
                        return false;
                    } elseif ($arg instanceof Obj || is_array($arg)) {
                        $args[$key] = $this->plain($arg, $name);
                    }
                }
            }
            if (($name === 'filter_var' && ($args[1] ?? $args['filter'] ?? 0) === FILTER_CALLBACK) || ($name === 'filter_var_array' && self::mentions($args, FILTER_CALLBACK))) {
                throw $this->interpreter->unsupported('The filter FILTER_CALLBACK is not modelled');
            }
            if ($name === 'array_splice' && ($args[3] ?? null) instanceof Obj) {
                $args[3] = $this->interpreter->castTo('array', $args[3]);
            }
            if (($name === 'array_udiff_assoc' || $name === 'array_uintersect_assoc') && $isShown && array_is_list($args) && ($args[count($args) - 1] ?? null) instanceof \Closure && array_filter(array_slice($args, 0, -1), is_array(...)) === array_slice($args, 0, -1)) {
                return $this->arrays()->compareAssoc($name === 'array_udiff_assoc', $args);
            }
            if ($name === 'array_splice' && $this->isPartUnused) {
                $this->isPartUnused = false;
                if (array_is_list($args) && Arrays::hasObjects([array_slice($args[0], $args[1], $args[2] ?? null)])) {
                    return $this->splice($args);
                }
            }
            $isPattern = str_starts_with($name, 'preg_') && $this->interpreter->isCommandLine;
            if ($isPattern && str_starts_with($name, 'preg_last_error')) {
                return $this->patternError[$name === 'preg_last_error' ? 0 : 1];
            }
            $limits = $isPattern ? $this->limitPatterns() : [];
            try {
                if ($name === 'parse_ini_string' && ($args[2] ?? INI_SCANNER_NORMAL) !== INI_SCANNER_RAW) {
                    $args[0] = $this->fillConstants($args[0]);
                }
                $result = $this->interpreter->limitMemory($args, static fn () => $isStrict ? $name(...$args) : Weak::call($name, $args));
            } finally {
                if ($isPattern) {
                    $this->patternError = [preg_last_error(), preg_last_error_msg()];
                }
                array_map(ini_set(...), array_keys($limits), $limits);
            }
            return $name === 'json_decode' ? self::fromJson($result) : $result;
        } catch (\Throwable $error) {
            throw $this->interpreter->translate($error);
        } finally {
            if ($isShown) {
                array_pop($this->interpreter->running);
            }
        }
    }

    /**
     * A stream in memory is one of the host: it touches nothing outside. Files are read from the project, and never written.
     *
     * @param array<int|string, mixed> $args
     */
    private function useStream(string $name, array $args): mixed
    {
        $result = $this->doWithStream($name, $args);
        foreach ($args as $stream) {
            if (is_resource($stream) && isset($this->shown[get_resource_id($stream)])) {
                rewind($stream);
                $text = (string) stream_get_contents($stream);
                if ($this->shown[get_resource_id($stream)] && $this->interpreter->buffers !== []) {
                    $this->interpreter->buffers[0][0] .= $text;
                } else {
                    $this->interpreter->output .= $text;
                }
                ftruncate($stream, 0);
                rewind($stream);
            }
        }
        return $result;
    }

    /**
     * @param resource $stream
     * @return resource one with the same text, at the same place
     */
    public function copyStream(mixed $stream): mixed
    {
        $about = stream_get_meta_data($stream);
        if (($about['uri'] ?? '') !== 'php://memory' || !str_contains($about['mode'], '+')) {
            throw new World\NotCopied('an open stream');
        }
        [$at, $isOver] = [(int) ftell($stream), feof($stream)];
        $copy = fopen('php://memory', 'w+');
        fwrite($copy, (string) stream_get_contents($stream, null, 0));
        foreach ([$stream, $copy] as $one) {
            fseek($one, $at);
            if ($isOver) {
                fread($one, 1);
            }
        }
        if (isset($this->shown[get_resource_id($stream)])) {
            $this->shown[get_resource_id($copy)] = $this->shown[get_resource_id($stream)];
        }
        return $copy;
    }

    /** What a command writes to STDOUT is its output, whichever way it does that. */
    public function openStandard(string $name): mixed
    {
        $stream = fopen('php://memory', 'w+');
        if ($name === 'stdout' && $this->interpreter->isPage && !$this->interpreter->isRequest) {
            $this->shown[get_resource_id($stream)] = true;
        }
        return $stream;
    }

    /** @param array<int|string, mixed> $args */
    private function doWithStream(string $name, array $args): mixed
    {
        if ($name === 'tmpfile') {
            return fopen('php://memory', 'w+');
        }
        if ($name === 'fopen') {
            [$path, $mode] = [(string) $args[0], (string) $args[1]];
            if (preg_match('~^php://(memory|temp)(/|$)~', $path) === 1) {
                return fopen('php://memory', $mode);
            }
            if ($path === 'php://input') {
                $stream = fopen('php://memory', 'w+');
                fwrite($stream, $this->input);
                rewind($stream);
                return $stream;
            }
            if ($path === 'php://output') {
                $stream = fopen('php://memory', 'w+');
                $this->shown[get_resource_id($stream)] = false;
                return $stream;
            }
            if (preg_match('~^php://(stdin|stdout|stderr)$~', $path) === 1) {
                return $this->openStandard(substr($path, 6));
            }
            if (str_contains($path, '://')) {
                throw $this->interpreter->unsupported("fopen('{$path}') is not modelled");
            }
            if (preg_match('~\.log$|/var/log/~', $path) === 1) {
                $this->interpreter->notes['What is written to log files is not kept'] = true;
                return fopen('php://memory', 'w+');
            }
            return $this->files() !== null ? $this->files()->open($path, $mode) : throw $this->interpreter->unsupported("fopen('{$path}') is modelled for a scenario with a whole application only");
        }
        foreach ($args as $key => $arg) {
            if ($arg instanceof Obj || (is_array($arg) && $name !== 'fputcsv')) {
                $args[$key] = $this->plain($arg, $name);
            }
        }
        if ($name === 'flock' && $this->files() !== null && ($isLocked = $this->files()->lock($args[0], $args[1])) !== null) {
            return $isLocked;
        }
        if ($name === 'fclose') {
            $this->files()?->save($args[0], true);
        }
        $result = $name(...$args);
        if (in_array($name, ['fwrite', 'fputs', 'fputcsv', 'ftruncate', 'fprintf', 'vfprintf', 'stream_copy_to_stream'], true)) {
            $this->files()?->save($args[$name === 'stream_copy_to_stream' ? 1 : 0]);
        }
        return $result;
    }

    /** The value of a key of a WeakMap, by reference: PHP lets it be changed in place. */
    public function &weakPlace(Obj $map, Obj $key): mixed
    {
        return $this->weakMaps[$map][$key][0];
    }

    public function bindWeakPlace(Obj $map, Obj $key, mixed &$source): void
    {
        $entry = [];
        $entry[0] = &$source;
        $this->weakMaps[$map][$key] = $entry;
    }

    public function copyWeak(Obj $from, Obj $to): void
    {
        $this->weakMaps[$to] = clone $this->weakMaps[$from];
    }

    /** Gives the copy of a WeakMap or of a WeakReference copies of what the first one knows. */
    public function copyWeakly(Obj $from, Obj $to, World\Copier $copier): void
    {
        $known = $this->weakMaps[$from] ?? throw new World\NotCopied('a WeakMap of another process');
        if ($known instanceof \WeakReference) {
            $target = $known->get();
            $target = $target === null ? new Obj('stdClass') : $copier->copyObject($target);
            $this->weakMaps[$to] = \WeakReference::create($target);
            $this->weakReferences[$target] = \WeakReference::create($to);
            return;
        }
        $this->weakMaps[$to] = new \WeakMap();
        foreach ($known as $key => $entry) {
            $this->weakMaps[$to][$copier->copyObject($key)] = $copier->copyArray($entry);
        }
    }

    /** What a foreach over a WeakMap meets, by reference. */
    public function &walkWeak(Obj $map): \Generator
    {
        foreach ($this->weakMaps[$map] as $key => &$entry) {
            yield $key => $entry[0];
        }
    }

    /** What a WeakMap or a WeakReference does. The host says when an object is gone, so only a program that runs as on the command line has them. */
    private function weak(string $what, Obj $object, ?Obj $key = null, mixed $value = null): mixed
    {
        if (!$this->interpreter->isCommandLine && !$this->interpreter->program->isWhole) {
            return $what === 'map' ? false : throw $this->interpreter->unsupported('The class WeakReference of PHP is not modelled');
        }
        $this->weakMaps ??= new \WeakMap();
        switch ($what) {
            case 'map':
                $this->weakMaps[$object] = new \WeakMap();
                return true;
            case 'create':
                $this->weakReferences ??= new \WeakMap();
                $made = isset($this->weakReferences[$object]) ? $this->weakReferences[$object]->get() : null;
                if ($made === null) {
                    $made = new Obj('WeakReference');
                    $this->weakReferences[$object] = \WeakReference::create($made);
                    $this->weakMaps[$made] = \WeakReference::create($object);
                }
                return $made;
            case 'target':
                return $this->weakMaps[$object]->get();
            case 'all':
                $all = [];
                foreach ($this->weakMaps[$object] as $one => $kept) {
                    $all[] = [$one, $kept[0]];
                }
                return $all;
            case 'has':
                return isset($this->weakMaps[$object][$key]);
            case 'get':
                return $this->weakMaps[$object][$key][0];
            case 'set':
                $this->weakMaps[$object][$key] = [$value]; // in an array, for the host says that a null is not there
                return null;
            default:
                unset($this->weakMaps[$object][$key]);
                return null;
        }
    }

    /**
     * Checks and converts the arguments as PHP does for its own functions.
     *
     * @param list<mixed> $args
     * @return list<mixed>
     */
    public function check(string $name, array $args, bool $isStrict, ?\ReflectionMethod $method = null, bool $isSure = false): array
    {
        if ($args !== [] && in_array($name, ['get_called_class', 'func_num_args', 'func_get_args'], true)) {
            throw $this->interpreter->error('ArgumentCountError', "{$name}() expects exactly 0 arguments, " . count($args) . ' given');
        }
        if (($method === null && self::reflect($name) === null) || (!$isSure && in_array($name, ['get_class', 'get_parent_class'], true)) || (!$this->interpreter->isCommandLine && in_array($name, ['compact', 'func_get_arg', 'func_get_args', 'func_num_args', 'get_called_class'], true))) {
            return $args;
        }
        $isStrict = $isStrict || $name === 'hash_equals'; // it converts nothing
        [$least, $most, $params] = $this->parameters[$name] ??= self::readParameters($method ?? self::reflect($name));
        $given = count($args);
        if ($given < $least || $given > $most) {
            $wanted = $given < $least ? $least : $most;
            throw $this->interpreter->error('ArgumentCountError', "{$name}() expects " . ($least === $most ? 'exactly' : ($given < $least ? 'at least' : 'at most')) . " {$wanted} argument" . ($wanted === 1 ? '' : 's') . ", {$given} given");
        }
        foreach (array_keys($args) as $index) {
            $param = $params[min($index, count($params) - 1)];
            if ($param === null) {
                if ($index === 0 && in_array($name, ['method_exists', 'property_exists', 'class_parents', 'class_implements', 'class_uses'], true) && !is_string($args[0]) && !$args[0] instanceof Obj) {
                    throw $this->interpreter->error('TypeError', "{$name}(): Argument #1 (\$object_or_class) must be of type object|string, " . Types::nameOf($args[0]) . ' given');
                }
                continue;
            }
            [$title, $type, $text, $isReference] = $param;
            $value = $args[$index];
            if (($text === 'string' && is_string($value)) || ($text === 'int' && is_int($value)) || ($text === 'array' && is_array($value)) || $text === 'mixed') {
                continue;
            }
            if ($name === 'get_class_methods' && !is_string($value) && !$value instanceof Obj) {
                throw $this->interpreter->error('TypeError', 'get_class_methods(): Argument #1 ($object_or_class) must be an object or a valid class name, ' . self::describeName($value) . ' given');
            }
            if ($value === null && !$isReference && !$isStrict && ($scalar = $this->findScalar($type)) !== null && !$this->interpreter->types->allows($type, null, null, null)) {
                $this->interpreter->deprecate("{$name}(): Passing null to parameter #" . ($index + 1) . " (\${$title}) of type {$text} is deprecated");
                $args[$index] = $scalar;
                continue;
            }
            if (is_float($value) && !$isStrict && $value !== floor($value) && is_finite($value) && in_array($text, ['string|int', 'string|int|null', 'int|string', 'int|string|null'], true)) {
                $this->interpreter->deprecate('Implicit conversion from float ' . Dumper::writeFloat($value) . ' to int loses precision');
                $args[$index] = (int) $value;
                continue;
            }
            [$fits, $converted] = $name === 'number_format' && $index === 0 && is_int($value) ? [true, $value] : $this->interpreter->types->convert($type, $value, $isStrict, null, null);
            if (!$fits) {
                if (in_array($name, ['count', 'sizeof'], true) && $index === 0 && is_scalar($args[1] ?? null)) {
                    $isStrict ? count([], $args[1]) : Weak::call('count', [[], $args[1]]); // it looks at the mode first, and says what is wrong
                }
                if (in_array($name, ['strlen', 'count', 'sizeof', 'array_key_exists', 'key_exists', 'get_class'], true)) {
                    array_pop($this->interpreter->running); // PHP makes no call for these
                    $this->interpreter->running[] = [null, $name, []];
                }
                if ($name === 'array_map' && $index > 0 && $args[0] !== null) {
                    $this->needCallable($name, $args[0], 1, orNull: true);
                }
                $ending = ', ' . Types::nameOf($value) . ' given';
                if ($name === 'strtr' && $index > 0) {
                    $text = $given === 3 ? 'string' : 'array';
                } elseif ($name === 'number_format' && $index === 0) {
                    $text = 'int|float'; // although it is declared as a float
                } elseif ($name === 'ini_set') {
                    $ending = $index === 1 ? '' : $ending;
                }
                throw $this->interpreter->error('TypeError', "{$name}(): Argument #" . ($index + 1) . ($title === '' ? '' : " (\${$title})") . " must be of type {$text}{$ending}");
            }
            if (!$isReference) {
                $args[$index] = $converted;
            }
        }
        return $args;
    }

    /** What null becomes for a parameter of a scalar type. */
    private function findScalar(Node $type): string|int|float|bool|null
    {
        $names = array_map(static fn (Node $part) => $part instanceof Node\Identifier ? $part->toLowerString() : '', $type instanceof Node\UnionType ? $type->types : [$type]);
        return match (true) {
            in_array('int', $names, true) => 0,
            in_array('string', $names, true) => '',
            in_array('float', $names, true) => 0.0,
            in_array('bool', $names, true) => false,
            default => null,
        };
    }

    /** @return array{int, int, list<array{string, Node, string, bool}|null>} how many arguments it takes, and the name and type of each */
    private static function readParameters(\ReflectionFunctionAbstract $function): array
    {
        $params = [];
        foreach ($function->getParameters() as $parameter) {
            $type = $parameter->getType();
            if ($type === null || str_contains((string) $type, 'callable')) {
                $params[] = null;
                continue;
            }
            $text = $parameter->isPassedByReference() && in_array((string) $type, ['array|object', 'object|array'], true) ? 'array' : (string) $type;
            $parts = array_map(static fn (string $part) => ctype_lower($part[0]) ? new Node\Identifier($part) : new Node\Name\FullyQualified($part), explode('|', ltrim((string) $type, '?')));
            $node = count($parts) > 1 ? new Node\UnionType($parts) : $parts[0];
            $params[] = [$parameter->isVariadic() ? '' : $parameter->getName(), str_starts_with($text, '?') ? new Node\NullableType($node) : $node, $text, $parameter->isPassedByReference()];
        }
        return [$function->getNumberOfRequiredParameters(), $function->isVariadic() ? PHP_INT_MAX : $function->getNumberOfParameters(), $params === [] ? [null] : $params];
    }

    /** @var array{int, string} what the last pattern of the program ended with: the interpreter has patterns too */
    private array $patternError = [0, 'No error'];

    /**
     * Gives the host the limits that the program set for patterns. It gets its own back, for the interpreter has patterns too.
     *
     * @return array<string, string> its own
     */
    private function limitPatterns(): array
    {
        $own = [];
        foreach (['pcre.jit', 'pcre.backtrack_limit', 'pcre.recursion_limit'] as $name) {
            $value = $this->interpreter->isCommandLine ? (string) $this->interpreter->settings()->get($name) : $this->interpreter->settings[$name] ?? null;
            if ($value !== null && $value !== ini_get($name)) {
                $own[$name] = (string) ini_set($name, $value);
            }
        }
        return $own;
    }

    private static function mentions(mixed $value, int $number): bool
    {
        return is_array($value) ? array_filter($value, static fn (mixed $item) => self::mentions($item, $number)) !== [] : $value === $number;
    }

    /** @param array<int|string, mixed> $values */
    private function callback(string $name, Lambda $lambda, array $values): mixed
    {
        // PHP itself makes these calls, and does so without strict types.
        $result = $this->interpreter->withoutLimit(fn () => $this->interpreter->callWeakly(fn () => $this->interpreter->callLambda($lambda, $values, true)));
        if (in_array($name, ['usort', 'uasort', 'uksort'], true) && !is_int($result)) {
            return is_bool($result) && $this->interpreter->isCommandLine ? $result : (int) $result; // the host has something to say about true and false
        }
        return $name === 'array_filter' ? (bool) $result : $result;
    }

    private const array POINTING = ['current' => true, 'pos' => true, 'key' => true, 'next' => true, 'prev' => true, 'reset' => true, 'end' => true];
    /** The function that prints what sprintf() makes, while that runs. */
    private ?string $printer = null;
    private ?Arrays $arrays = null;
    /** What a method of Serializable was called by. */
    public ?Serializer $writer = null;
    public ?Unserializer $reader = null;
    /** @var list<array{Unserializer, bool}> what methods of PHP read with, and whether an unserialize() around them does so too */
    private array $partReaders = [];

    private function arrays(): Arrays
    {
        return $this->arrays ??= new Arrays($this->interpreter);
    }

    private static function fromJson(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::fromJson(...), $value);
        }
        if (!$value instanceof \stdClass) {
            return $value;
        }
        $object = null;
        foreach (get_object_vars($value) as $name => $item) {
            // PHP makes the object after it read the first value.
            $item = self::fromJson($item);
            $object ??= new Obj('stdClass');
            $object->props[$name] = $item;
        }
        return $object ?? new Obj('stdClass');
    }

    /**
     * The arrays that http_build_query() would find in a value: of an object, the properties that can be seen.
     * @param list<Obj> $outer the objects it is in
     */
    private function toQuery(mixed $value, array $outer, bool $isWhole = true): mixed
    {
        if ($value instanceof Lambda) {
            return [];
        }
        if ($value instanceof Obj) {
            if (PHP_VERSION_ID >= 80400 && $this->interpreter->classOf($value)->isEnum()) {
                if ($isWhole) {
                    throw $this->interpreter->error('TypeError', "http_build_query(): Argument #1 (\$data) must not be an enum, {$value->class} given");
                }
                return $value->props['value'] ?? throw $this->interpreter->error('ValueError', "Unbacked enum {$value->class} cannot be converted to a string");
            }
            if (in_array($value, $outer, true)) {
                return [];
            }
            $outer[] = $value;
            $value = iterator_to_array($this->visible($value));
        }
        return is_array($value) ? array_map(fn (mixed $item) => $this->toQuery($item, $outer, false), $value) : $value;
    }

    /** A text or an array of them for a function of patterns, or PHP's error about an object that is neither. */
    private function plainText(string $name, mixed $value, int $position, string $parameter): mixed
    {
        if ($value instanceof Obj && $this->interpreter->isCommandLine && $this->interpreter->classOf($value)->getMethod('__toString') === null) {
            throw $this->interpreter->error('TypeError', "{$name}(): Argument #{$position} (\${$parameter}) must be of type array|string, {$this->interpreter->showClass($value->class)} given");
        }
        return $value === null ? null : $this->plain($value, $name);
    }

    /** For functions that take no object, and say so. */
    private static function replaceObjects(mixed $value): mixed
    {
        return is_array($value) ? array_map(self::replaceObjects(...), $value) : ($value instanceof Obj ? new \stdClass() : $value);
    }

    /** A value for a function that only knows scalars: objects as the strings PHP makes of them. */
    public function plain(mixed $value, string $name, bool $isInside = false): mixed
    {
        if ($name === 'http_build_query') {
            return $this->toQuery($value, []);
        }
        if ($name === 'is_numeric' && !is_scalar($value)) {
            return null; // takes anything, and only looks at it
        }
        if ($value instanceof Obj) {
            if ($value->class === 'RoundingMode' && in_array($name, ['round', 'bcround'], true) && enum_exists('RoundingMode')) {
                return constant("RoundingMode::{$value->props['name']}");
            }
            if ($this->interpreter->classOf($value)->getMethod('__toString') === null) {
                throw $isInside && $this->interpreter->isCommandLine ? $this->interpreter->error('Error', "Object of class {$value->class} could not be converted to string") : match ($name) {
                    'sprintf', 'vsprintf', 'implode', 'join' => $this->interpreter->error('Error', "Object of class {$value->class} could not be converted to string"),
                    'max', 'min' => $this->interpreter->error('TypeError', "{$name}(): Argument #1 (\$value) must be of type array, {$value->class} given"),
                    default => $this->interpreter->error('TypeError', "{$name}(): Argument must be of type string, {$value->class} given"),
                };
            }
            return $this->interpreter->toString($value);
        }
        if (is_array($value)) {
            $plain = [];
            foreach ($value as $key => $item) {
                $plain[$key] = $item instanceof Obj || is_array($item) ? $this->plain($item, $name, true) : (in_array($name, ['implode', 'join'], true) && Interpreter::isResource($item) ? $this->interpreter->toString($item) : $item);
            }
            return $plain;
        }
        return $value;
    }

    /** An error of a function that another one called for itself, with the name of that one in its trace. */
    private function renameCall(Thrown $thrown, string $name): Thrown
    {
        if (isset($thrown->object->props['trace'][0]['function'])) {
            $thrown->object->props['trace'][0]['function'] = $name;
        }
        return $thrown;
    }

    /**
     * The only locale that every machine has is C.
     *
     * @param list<mixed> $args
     */
    private function setLocale(array $args, bool $isStrict): string|false
    {
        $interpreter = $this->interpreter;
        $names = [];
        foreach (array_slice($args, 1) as $index => $given) {
            if ($given !== null && !is_array($given) && !is_string($given) && ($isStrict || !is_scalar($given)) && !($given instanceof Obj && !$isStrict && $interpreter->classOf($given)->getMethod('__toString') !== null)) {
                throw $interpreter->error('TypeError', 'setlocale(): Argument #' . ($index + 2) . ($index === 0 ? ' ($locales)' : '') . ' must be of type array|string|null, ' . Types::nameOf($given) . ' given');
            }
            array_push($names, ...(is_array($given) ? array_values($given) : [$given]));
        }
        if ($args[0] < LC_CTYPE || $args[0] > LC_ALL) {
            return false;
        }
        foreach ($names as $name) {
            $name = $interpreter->toString($name);
            if (strlen($name) >= 255) {
                $interpreter->warn('setlocale(): Specified locale name is too long');
            } elseif (!$interpreter->isCommandLine) {
                if (in_array($name, ['0', '', 'C', 'POSIX'], true)) {
                    return 'C';
                }
            } else {
                $this->locale ??= (string) setlocale(LC_ALL, '0');
                $variable = [LC_CTYPE => 'LC_CTYPE', LC_NUMERIC => 'LC_NUMERIC', LC_TIME => 'LC_TIME', LC_COLLATE => 'LC_COLLATE', LC_MONETARY => 'LC_MONETARY', LC_MESSAGES => 'LC_MESSAGES'][$args[0]] ?? 'LANG';
                $environment = $this->getEnvironment();
                $set = setlocale($args[0], $name !== '' ? $name : (($environment['LC_ALL'] ?? '') ?: ($environment[$variable] ?? '') ?: ($environment['LANG'] ?? '') ?: 'C'));
                if ($set !== false) {
                    return $set;
                }
            }
        }
        return false;
    }

    /**
     * An array without references, as a constant keeps it, or null for one that holds itself.
     *
     * @param array<mixed> $array
     * @param array<string, true> $outer the references that it is in
     * @return array<mixed>|null
     */
    private static function copyConstant(array $array, array $outer): ?array
    {
        $copy = [];
        foreach ($array as $key => $item) {
            if (is_array($item)) {
                $reference = \ReflectionReference::fromArrayElement($array, $key)?->getId();
                $item = $reference !== null && isset($outer[$reference]) ? null : self::copyConstant($item, $reference === null ? $outer : $outer + [$reference => true]);
                if ($item === null) {
                    return null;
                }
            }
            $copy[$key] = $item;
        }
        return $copy;
    }

    /** Whether nobody takes what the next array_splice() removes. */
    public bool $isPartUnused = false;

    /**
     * An array_splice() whose result nobody takes: the destructors of what it removes run before it is done.
     *
     * @param array{0: array<mixed>, 1: int, 2?: int|null, 3?: mixed} $args
     */
    private function splice(array $args): null
    {
        $array = &$args[0];
        $new = $array;
        array_splice($new, $args[1], $args[2] ?? null, $args[3] ?? []);
        foreach (array_slice(array_keys($array), $args[1], $args[2] ?? null) as $key) {
            unset($array[$key]);
        }
        if ($this->interpreter->hasDying()) {
            $before = $array;
            $this->interpreter->destroy();
            if ($array !== $before) {
                throw $this->interpreter->error('Error', 'Array was modified during array_splice operation');
            }
        }
        $array = $new;
        return null;
    }

    /** The locale that the host had before the program chose one. */
    private ?string $locale = null;

    public function restoreLocale(): void
    {
        $this->locale === null || setlocale(LC_ALL, $this->locale);
        $this->locale = null;
    }

    /** @return array<string, string> what the file .env of the project says */
    private function getEnvironment(): array
    {
        if ($this->environment === null && $this->interpreter->isCommandLine && $this->interpreter->request->environment !== []) {
            $this->environment = $this->interpreter->request->environment;
        }
        if ($this->environment === null) {
            $file = $this->interpreter->program->getRoot() . '/.env';
            preg_match_all('/^(?:export\s+)?(\w+)=(.*)$/m', is_file($file) ? (string) file_get_contents($file) : '', $lines, PREG_SET_ORDER);
            $this->environment = [];
            foreach ($lines as [, $name, $value]) {
                $this->environment[$name] = trim($value, " \"'\r");
            }
            $this->environment = array_replace($this->environment, $this->interpreter->program->environment);
        }
        return $this->environment;
    }

    /** @return array<string, string> */
    public function readEnvironment(): array
    {
        $this->interpreter->notes['The environment of the process is what .env says, and nothing else'] = true;
        return $this->getEnvironment();
    }

    /** The path of a file that comes with the project. No scenario writes files, so those are always the same. */
    private function findFile(string $function, string $path): string
    {
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '..') {
                array_pop($parts);
            } elseif ($part !== '.' && $part !== '') {
                $parts[] = $part;
            }
        }
        $file = '/' . implode('/', $parts);
        $root = (string) realpath($this->interpreter->program->getRoot());
        if (!str_starts_with($path, '/') || !str_starts_with("{$file}/", "{$root}/") || (str_starts_with(basename($file), '.env') && !$this->interpreter->isArranging)) {
            if ($this->interpreter->program->isWhole) {
                // The same answer on every machine: what the application finds outside of itself is no part of it.
                $this->interpreter->notes['A file outside of the project is not there for the application'] = true;
                return '/dev/null/' . ltrim($file, '/');
            }
            throw $this->interpreter->unsupported("{$function}() is modelled for the files of the project only");
        }
        return $file;
    }

    /**
     * @param list<array<string, int|string>> $errors
     * @param list<string> $warnings
     */
    private function tellXmlErrors(string $function, array $errors, array $warnings): void
    {
        $this->interpreter->lastXmlError = $errors[count($errors) - 1] ?? $this->interpreter->lastXmlError;
        if ($this->interpreter->keepsXmlErrors) {
            array_push($this->interpreter->xmlErrors, ...$errors);
            return;
        }
        foreach ($warnings as $warning) {
            $this->interpreter->warn("{$function}(): {$warning}");
        }
    }

    /** Says which line of the application drew something, through a helper of a framework such as Arr::random() too. */
    private function noteDraw(string $what): void
    {
        for ($scope = $this->interpreter->current; $scope !== null; $scope = $scope->caller) {
            $file = $scope->function->file;
            if (!$scope->isStub && ($this->interpreter->program->isOwnFile($file) || $file === $this->interpreter->program->mainFile)) {
                $this->interpreter->notes["{$what} of " . basename($file) . ":{$scope->line} gave one result, and not each of them: list the interesting ones with Model::choose()"] = true;
                return;
            }
        }
    }

    /** @param array<string, int|string> $error */
    private function makeXmlError(array $error): Obj
    {
        $object = $this->own('tlaphp\\construct', ['LibXMLError', []], true);
        foreach ($error as $name => $value) {
            $object->props[$name] = $value;
        }
        return $object;
    }

    /** @param array<int|string, mixed> $args */
    private function own(string $name, array $args, bool $isStrict): mixed
    {
        $interpreter = $this->interpreter;
        if (!array_is_list($args)) {
            $args = $this->position($name, $args);
        }
        $scope = $interpreter->current;
        switch ($name) {
            case 'call_user_func':
                return $interpreter->callLambda($this->needCallable($name, $args[0], 1), array_slice($args, 1), true);
            case 'call_user_func_array':
                return $interpreter->callLambda($this->needCallable($name, $args[0], 1), is_array($args[1]) ? $this->order($args[1]) : throw $interpreter->error('TypeError', 'call_user_func_array(): Argument #2 ($args) must be of type array, ' . Types::nameOf($args[1]) . ' given'), true);
            case 'func_get_args':
            case 'func_num_args':
            case 'func_get_arg':
                if ($scope === null || $scope->function->name === '') {
                    throw $interpreter->error('Error', $name === 'func_num_args' ? 'func_num_args() must be called from a function context' : "{$name}() cannot be called from the global scope");
                }
                $given = $this->arguments($scope);
                if ($name === 'func_get_arg' && ($args[0] < 0 || $args[0] >= count($given))) {
                    throw $interpreter->error('ValueError', 'func_get_arg(): Argument #1 ($position) must be ' . ($args[0] < 0 ? 'greater than or equal to 0' : 'less than the number of the arguments passed to the currently executed function'));
                }
                return $name === 'func_get_args' ? $given : ($name === 'func_num_args' ? count($given) : $given[$args[0]]);
            case 'get_defined_functions':
                if ($args !== [] && PHP_VERSION_ID >= 80500) {
                    $interpreter->deprecate('get_defined_functions(): The $exclude_disabled parameter has no effect since PHP 8.0');
                }
                return ['internal' => array_values(array_filter(array_keys(self::$kinds), fn (string $one) => !str_starts_with($one, 'tlaphp\\') && $this->has($one))), 'user' => $interpreter->functions];
            case 'strptime':
                return function_exists('strptime') ? @strptime($args[0], $args[1]) : false;
            case 'getopt':
                $given = $interpreter->request->words ?? $interpreter->globals?->vars['argv'] ?? null;
                if (array_key_exists(2, $args)) {
                    $args[2] = 1;
                }
                if (!is_array($given)) {
                    return false;
                }
                [$options, $next] = Options::find(array_map($interpreter->toString(...), array_values($given)), $args[0], array_map($interpreter->toString(...), $args[1] ?? []));
                if (array_key_exists(2, $args)) {
                    $args[2] = $next;
                }
                return $options;
            case 'getenv':
                return ($args[0] ?? null) === null ? $this->readEnvironment() : $this->readEnvironment()[$args[0]] ?? false;
            case 'file_exists':
            case 'is_file':
            case 'is_dir':
            case 'is_readable':
                $files = $this->files();
                if ((string) $args[0] === '') {
                    return false;
                }
                if ($files !== null) {
                    return ($name !== 'is_dir' && $files->has((string) $args[0])) || ($name !== 'is_file' && $files->hasDirectory((string) $args[0]));
                }
                return $name($this->findFile($name, $args[0]));
            case 'realpath':
                $file = $this->findFile($name, str_starts_with($args[0], '/') ? $args[0] : $interpreter->program->getRoot() . "/{$args[0]}");
                return file_exists($file) ? $file : ($this->files()?->findReal((string) $args[0]) ?? false);
            case 'scandir':
                if ($this->files() !== null) {
                    return $this->files()->list($args[0], $args[1] ?? SCANDIR_SORT_ASCENDING);
                }
                return scandir($this->findFile($name, $args[0]));
            case 'filemtime':
                return $this->files() !== null ? $this->files()->getTime((string) $args[0]) : Files::GIVEN_AT;
            case 'filesize':
                if ($this->files() !== null) {
                    $text = $this->files()->get($args[0]);
                    return $text === null ? false : strlen($text);
                }
                return filesize($this->findFile($name, $args[0]));
            case 'get_declared_classes':
            case 'get_declared_interfaces':
                return $interpreter->program->listLoaded($name === 'get_declared_interfaces');
            case 'file':
                if ($this->files() !== null) {
                    $text = $this->files()->get($args[0]);
                    $lines = $text === null || $text === '' ? [] : preg_split('/(?<=\n)/', $text, -1, PREG_SPLIT_NO_EMPTY);
                    $lines = (($args[1] ?? 0) & FILE_IGNORE_NEW_LINES) !== 0 ? array_map(static fn (string $line) => rtrim($line, "\r\n"), $lines) : $lines;
                    return $text === null ? false : ((($args[1] ?? 0) & FILE_SKIP_EMPTY_LINES) !== 0 ? array_values(array_filter($lines, static fn (string $line) => $line !== '')) : $lines);
                }
                return file($this->findFile($name, $args[0]), $args[1] ?? 0);
            case 'file_get_contents':
                if ($this->files() !== null) {
                    $text = str_starts_with($args[0], 'php://') ? ($args[0] === 'php://input' ? $this->input : '') : $this->files()->get($args[0]);
                    if ($text === null) {
                        $interpreter->warn("file_get_contents({$args[0]}): Failed to open stream: No such file or directory");
                        return false;
                    }
                    return substr($text, $args[3] ?? 0, $args[4] ?? null);
                }
                $file = $this->findFile($name, $args[0]);
                if (count($args) > 1 || !is_file($file)) {
                    throw $interpreter->unsupported('file_get_contents() is modelled for the files that the project has, with a path only');
                }
                return (string) file_get_contents($file);
            case 'extension_loaded':
                // Those whose functions a scenario can call; libraries that prefer another one, as gmp to bcmath, then take what is modelled.
                return in_array(strtolower($args[0]), ['bcmath', 'core', 'ctype', 'date', 'filter', 'hash', 'json', 'mbstring', 'pcre', 'pdo', 'pdo_mysql', 'pdo_pgsql', 'random', 'spl', 'standard'], true)
                    || ($interpreter->isCommandLine && in_array(strtolower($args[0]), ['dom', 'iconv', 'libxml', 'posix', 'reflection', 'session', 'simplexml', 'tokenizer', 'uri', 'xml', 'xmlwriter', 'zend opcache', 'zlib'], true) && extension_loaded($args[0]))
                    || ($interpreter->program->isWhole && in_array(strtolower($args[0]), ['simplexml', 'libxml', 'dom', 'openssl', 'sodium', 'iconv', 'tokenizer', 'session', 'reflection', 'fileinfo', 'xml', 'mysqli', 'curl', 'gd'], true) && (strtolower($args[0]) !== 'gd' || extension_loaded('gd')))
                    // Composer installs nothing on a server that does not have it.
                    || ($interpreter->program->isWhole && $interpreter->program->needsExtension($args[0]))
                    || (strtolower($args[0]) === 'intl' && extension_loaded('intl') && $interpreter->program->isWhole);
            case 'function_exists':
                if ($interpreter->isCommandLine && PHP_VERSION_ID < 80500 && strcasecmp(ltrim($args[0], '\\'), 'clone') === 0) {
                    return false;
                }
                return $this->has($args[0]) || (HostNames::hasFunction($args[0]) && !isset($this->disabled[strtolower(ltrim($args[0], '\\'))])) || ($interpreter->program->findFunction($args[0]) !== null && !$interpreter->isYetToDeclare($args[0]));
            case 'is_callable':
                if (array_key_exists(2, $args) || array_key_exists('callable_name', $args)) {
                    $args[array_key_exists(2, $args) ? 2 : 'callable_name'] = $this->nameCallable($args[0]);
                }
                if (($args[1] ?? $args['syntax_only'] ?? false) && !$args[0] instanceof Obj) {
                    // Only whether it looks like one.
                    return is_string($args[0]) || (is_array($args[0]) && count($args[0]) === 2 && (is_string($args[0][0] ?? null) || ($args[0][0] ?? null) instanceof Obj) && is_string($args[0][1] ?? null));
                }
                return $interpreter->toLambda($args[0]) !== null || (is_string($args[0]) && function_exists($args[0]) && !isset($this->disabled[strtolower($args[0])]) && (new \ReflectionFunction($args[0]))->isInternal());
            case 'is_object':
                return $args[0] instanceof Obj;
            case 'is_iterable':
                return is_array($args[0]) || $interpreter->isInstance($args[0], 'Traversable');
            case 'is_countable':
                return is_array($args[0]) || $interpreter->isInstance($args[0], 'Countable');
            case 'is_a':
            case 'is_subclass_of':
                $class = $args[0] instanceof Obj ? $interpreter->classOf($args[0]) : (is_string($args[0]) && ($args[2] ?? $name === 'is_subclass_of') ? $interpreter->findClass($args[0]) : null);
                $of = $interpreter->isCommandLine ? $interpreter->program->find($args[1])->name ?? $args[1] : $args[1];
                return $class !== null && $class->isA($of) && ($name === 'is_a' || strcasecmp($class->name, ltrim($of, '\\')) !== 0);
            case 'get_class':
                if (($args[0] ?? null) === null && $interpreter->isCommandLine) {
                    if ($args !== []) {
                        throw $interpreter->error('TypeError', 'get_class(): Argument #1 ($object) must be of type object, null given');
                    }
                    if ($scope?->class === null) {
                        throw $interpreter->error('Error', 'get_class() without arguments must be called from within a class');
                    }
                    $interpreter->deprecate('Calling get_class() without arguments is deprecated');
                    return $scope->class->name;
                }
                if ($interpreter->isCommandLine && !$args[0] instanceof Obj) {
                    throw $interpreter->error('TypeError', 'get_class(): Argument #1 ($object) must be of type object, ' . Types::nameOf($args[0]) . ' given');
                }
                return ($args[0] ?? $scope?->object)->class;
            case 'get_parent_class':
                if ($interpreter->isCommandLine && $args !== [] && $args[0] === null) {
                    throw $interpreter->error('TypeError', 'get_parent_class(): Argument #1 ($object_or_class) must be an object or a valid class name, null given');
                }
                if ($args === [] && $scope?->class !== null) {
                    $interpreter->deprecate('Calling get_parent_class() without arguments is deprecated');
                } elseif ($interpreter->isCommandLine && isset($args[0]) && !$args[0] instanceof Obj && !(is_string($args[0]) && $interpreter->findClass($args[0]) !== null)) {
                    throw $interpreter->error('TypeError', 'get_parent_class(): Argument #1 ($object_or_class) must be an object or a valid class name, ' . self::describeName($args[0]) . ' given');
                }
                $class = isset($args[0]) ? ($args[0] instanceof Obj ? $interpreter->classOf($args[0]) : $interpreter->need($args[0])) : $scope?->class;
                return $class?->parent === null ? false : $class->parent->name;
            case 'get_object_vars':
                $args[0] instanceof Obj || throw $interpreter->error('TypeError', 'get_object_vars(): Argument #1 ($object) must be of type object, ' . Types::nameOf($args[0]) . ' given');
                if (PHP_VERSION_ID >= 80500 && $args[0]->host instanceof \DatePeriod) {
                    // PHP takes all for properties without a declaration.
                    return array_map(static fn (array $member) => $member[0], array_filter($interpreter->listMembers($args[0]), static fn (array $member) => count($member) === 1));
                }
                $members = [];
                foreach ($this->visible($args[0]) as $member => &$value) {
                    $members[$member] = &$value;
                    unset($value);
                }
                return $members;
            case 'gettype':
                return $args[0] instanceof Obj || $args[0] instanceof Lambda ? 'object' : gettype($args[0]);
            case 'get_debug_type':
                return $args[0] instanceof Obj ? $interpreter->showClass($args[0]->class) : get_debug_type($args[0]);
            case 'class_exists':
            case 'interface_exists':
            case 'enum_exists':
            case 'trait_exists':
                $class = $args[1] ?? true ? $interpreter->findClass((string) $args[0]) : $interpreter->program->find((string) $args[0]);
                $kind = $class === null ? '' : match (true) {
                    $class->node instanceof \PhpParser\Node\Stmt\Interface_ => 'interface_exists',
                    $class->node instanceof \PhpParser\Node\Stmt\Trait_ => 'trait_exists',
                    default => 'class_exists',
                };
                return $kind === $name || ($name === 'enum_exists' && $class?->isEnum());
            case 'get_class_methods':
                $class = $args[0] instanceof Obj ? $interpreter->classOf($args[0]) : (is_string($args[0]) ? $interpreter->findClass($args[0]) : null);
                if ($class === null) {
                    throw $interpreter->error('TypeError', 'get_class_methods(): Argument #1 ($object_or_class) must be an object or a valid class name, ' . self::describeName($args[0]) . ' given');
                }
                return array_values(array_map(static fn (FunctionDef $method) => $method->name, array_filter($class->methods, static fn (FunctionDef $method) => $interpreter->isVisible($method, $scope?->class) && ($method->class?->isStub !== true || (!$interpreter->isInternal($method) && !$interpreter->isUnknownToPhp($method->class, "::{$method->name}()"))))));
            case 'method_exists':
                $class = $args[0] instanceof Obj ? $interpreter->classOf($args[0]) : $interpreter->findClass((string) $args[0]);
                $method = $class?->getMethod((string) $args[1]);
                if ($method === null && $class !== null && $args[0] instanceof Obj && $interpreter->isCommandLine && ($inner = $interpreter->findInner($class, $args[0], $args[1])) !== null) {
                    return $interpreter->classOf($inner)->getMethod($args[1]) !== null;
                }
                if ($interpreter->isCommandLine && $method?->class !== null && str_ends_with($method->name, '_') && Reflector::isInternal($method->class)) {
                    return false; // only the stand-in has it
                }
                return ($method !== null && ($method->visibility !== 'private' || $method->class === null || $method->class === $class || $args[0] instanceof Obj))
                    || ($class?->name === 'Closure' && (Closures::hasMethod($args[1], true) || Closures::hasMethod($args[1], false)))
                    || ($class?->isEnum() === true && in_array(strtolower($args[1]), $class->isA('BackedEnum') ? ['cases', 'from', 'tryfrom'] : ['cases'], true));
            case 'property_exists':
                if ($args[0] instanceof Obj && $interpreter->hosts?->owns(...$args) === true) {
                    return true;
                }
                $class = $args[0] instanceof Obj ? $interpreter->classOf($args[0]) : $interpreter->findClass((string) $args[0]);
                $def = $class->properties[$args[1]] ?? null;
                if ($def === null && $args[0] instanceof Obj && ($class->isA('ArrayObject') || $class->isA('ArrayIterator')) && ($interpreter->callMethod($args[0], 'getFlags') & 2) !== 0) {
                    return $interpreter->isTruthy($interpreter->callMethod($args[0], 'offsetExists', [$args[1]]));
                }
                if ($def !== null && $interpreter->isCommandLine && $def->visibility === 'private' && $def->class !== $class) {
                    // One of a parent, which only that sees, and only in an object.
                    return $args[0] instanceof Obj && (array_key_exists("\0free\0{$args[1]}", $args[0]->props) || ($scope?->class === $def->class && array_key_exists($args[1], $args[0]->props)));
                }
                return ($def !== null && ($def->visibility !== 'private' || $def->class === $class)) || ($args[0] instanceof Obj && array_key_exists($args[1], $args[0]->props));
            case 'settype':
                $type = strtolower((string) $args[1]);
                if ($args[0] instanceof Obj || $type === 'object' || $type === 'resource' || Interpreter::isResource($args[0])) {
                    try {
                        $given = $args[0];
                        $made = $interpreter->castTo($type, $given);
                        // The handler of the program may have changed it meanwhile.
                        $args[0] = is_float($given) && is_nan($given) && !is_float($args[0]) && !$args[0] instanceof Obj ? $interpreter->castTo($type, $args[0]) : $made;
                    } catch (Thrown $thrown) {
                        $type === 'string' && $args[0] = '';
                        throw $thrown;
                    }
                    return true;
                }
                return settype($args[0], $type);
            case 'array_combine':
                if (count($args[0]) !== count($args[1])) {
                    throw $interpreter->error('ValueError', 'array_combine(): Argument #1 ($keys) and argument #2 ($values) must have the same number of elements');
                }
                return array_combine(array_map(fn (mixed $key) => $key instanceof Obj || is_float($key) ? $interpreter->toString($key) : $key, $args[0]), $args[1]);
            case 'class_parents':
                $class = $args[0] instanceof Obj ? $interpreter->classOf($args[0]) : $this->needNamed($name, $args[0], $args[1] ?? true);
                if ($class === null) {
                    return false;
                }
                $parents = [];
                for ($at = $class->parent; $at !== null; $at = $at->parent) {
                    $parents[$at->name] = $at->name;
                }
                return $parents;
            case 'class_implements':
                $class = $args[0] instanceof Obj ? $interpreter->classOf($args[0]) : $this->needNamed($name, $args[0], $args[1] ?? true);
                if ($class === null) {
                    return false;
                }
                $names = [];
                foreach (array_keys($class->ancestors) as $ancestor) {
                    $found = $interpreter->program->find($ancestor);
                    if ($found?->node instanceof \PhpParser\Node\Stmt\Interface_ && $found !== $class) {
                        $names[$found->name] = $found->name;
                    }
                }
                return $names;
            case 'class_uses':
                $class = $args[0] instanceof Obj ? $interpreter->classOf($args[0]) : $this->needNamed($name, $args[0], $args[1] ?? true);
                if ($class === null) {
                    return false;
                }
                $names = [];
                foreach ($class->node?->getTraitUses() ?? [] as $use) {
                    foreach ($use->traits as $trait) {
                        $trait = $interpreter->need($trait->toString());
                        // PHP has none of ours.
                        $names += $trait->isStub && str_starts_with($trait->name, 'TlaPhp\\') ? [] : [$trait->name => $trait->name];
                    }
                }
                return $names;
            case 'iterator_to_array':
                $result = [];
                foreach ($interpreter->iterate($args[0], $scope) as $key => $item) {
                    if ($args[1] ?? true) {
                        $result[$key] = $item;
                    } else {
                        $result[] = $item;
                    }
                }
                return $result;
            case 'iterator_count':
                $count = 0;
                foreach ($interpreter->iterate($args[0], $scope) as $_) {
                    $count++;
                }
                return $count;
            case 'count':
            case 'sizeof':
                if ($args[0] instanceof Obj) {
                    if ($interpreter->isInstance($args[0], 'Countable')) {
                        $count = $interpreter->callMethod($args[0], 'count');
                        if ($count instanceof Obj) {
                            $interpreter->warn("Object of class {$count->class} could not be converted to int");
                        }
                        return $count instanceof Obj ? 1 : (int) $count;
                    }
                    throw $interpreter->error('TypeError', "{$name}(): Argument #1 (\$value) must be of type Countable|array, {$args[0]->class} given");
                }
                return $isStrict ? count(...$args) : Weak::call('count', $args);
            case 'strval':
                return $interpreter->toString($args[0]);
            case 'json_encode':
                return $interpreter->isCommandLine ? $this->writeJson($args) : json_encode($this->toJson($args[0]), $args[1] ?? 0, $args[2] ?? 512);
            case 'array_key_exists':
            case 'key_exists':
                if ((is_array($args[0]) || $args[0] instanceof Obj) && is_array($args[1])) {
                    throw $interpreter->error('TypeError', 'Cannot access offset of type ' . Types::nameOf($args[0]) . ' on array');
                }
                return array_key_exists($interpreter->toKey($args[0]), $args[1]);
            case 'get_defined_constants':
                $own = $interpreter->defined;
                if (($args[0] ?? false) === false) {
                    return array_diff_key(get_defined_constants(), get_defined_constants(true)['user'] ?? []) + $own;
                }
                return array_diff_key(get_defined_constants(true), ['user' => 0]) + ($own === [] ? [] : ['user' => $own]);
            case 'compact':
                $result = [];
                $number = 0;
                $add = static function (mixed $variable) use (&$result, $scope, $interpreter, &$number): void {
                    if (!is_string($variable)) {
                        $interpreter->warn("compact(): Argument #{$number} must be string or array of strings, " . Types::nameOf($variable) . ' given');
                        return;
                    }
                    if ($variable === 'this') {
                        $scope?->object === null || $result['this'] = $scope->object;
                        return;
                    }
                    if (!array_key_exists($variable, $scope->vars ?? [])) {
                        $interpreter->warn("compact(): Undefined variable \${$variable}");
                        return;
                    }
                    $result[$variable] = $scope->vars[$variable];
                };
                foreach ($args as $arg) {
                    $number++;
                    $list = [$arg];
                    array_walk_recursive($list, $add);
                }
                return $result;
            case 'extract':
                return $this->arrays()->extract($args, $scope ?? throw $interpreter->unsupported('extract() needs variables'));
            case 'array_column':
                $result = [];
                foreach ($args[0] as $row) {
                    if (!is_array($row) && !$row instanceof Obj) {
                        continue;
                    }
                    $read = static fn (string|int|null $column) => $column === null ? [true, $row] : ($row instanceof Obj
                        ? $interpreter->readColumn($row, (string) $column, $scope)
                        : [array_key_exists($column, $row), $row[$column] ?? null]);
                    [$has, $value] = $read($args[1]);
                    if (!$has) {
                        continue;
                    }
                    [$hasKey, $key] = isset($args[2]) ? $read($args[2]) : [false, null];
                    if ($hasKey) {
                        $result[$interpreter->toKey($key)] = $value;
                    } else {
                        $result[] = $value;
                    }
                }
                return $result;
            case 'array_find':
            case 'array_find_key':
            case 'array_any':
            case 'array_all':
                foreach ($args[0] as $key => $item) {
                    $holds = (bool) $interpreter->callValue($args[1], [$item, $key]);
                    if ($holds !== ($name === 'array_all')) {
                        return match ($name) {
                            'array_find' => $item,
                            'array_find_key' => $key,
                            default => $holds,
                        };
                    }
                }
                return $name === 'array_all' ? true : ($name === 'array_any' ? false : null);
            case 'in_array':
            case 'array_search':
                foreach ($args[1] as $key => $item) {
                    if (($args[2] ?? false) ? $item === $args[0] : $interpreter->compare('==', $item, $args[0])) {
                        return $name === 'in_array' ? true : $key;
                    }
                }
                return false;
            case 'sort':
            case 'rsort':
            case 'asort':
            case 'arsort':
            case 'array_unique':
            case 'array_diff_assoc':
            case 'array_intersect_assoc':
                if (array_filter($args, fn (mixed $arg) => is_array($arg) && $this->hasObjects($arg)) === []) {
                    return Weak::call($name, $args);
                }
                if (str_ends_with($name, '_assoc')) {
                    return $this->arrays()->compareTexts($name, $args);
                }
                if (!is_array($args[0])) {
                    return Weak::call($name, $args);
                }
                return $this->arrays()->sort($name, $args[0], $args[1] ?? ($name === 'array_unique' ? SORT_STRING : SORT_REGULAR));
            case 'max':
            case 'min':
                $values = count($args) === 1 && is_array($args[0]) ? $args[0] : $args;
                if (count($args) === 1 && $args[0] instanceof Obj) {
                    throw $interpreter->error('TypeError', "{$name}(): Argument #1 (\$value) must be of type array, {$args[0]->class} given");
                }
                if (!$this->hasObjects($values)) {
                    return Weak::call($name, $args);
                }
                $best = $values[array_key_first($values)];
                $isArray = count($args) === 1;
                foreach ($values as $value) {
                    // An array is compared the other way round, which matters for values without an order.
                    $order = $isArray ? -$interpreter->order($best, $value) : $interpreter->order($value, $best);
                    $best = ($name === 'max' ? $order > 0 : $order < 0) ? $value : $best;
                }
                return $best;
            case 'time':
                return $this->now();
            case 'microtime':
                if ($interpreter->isCommandLine) {
                    return microtime($args[0] ?? false);
                }
                return ($args[0] ?? false) ? (float) $this->now() : '0.00000000 ' . $this->now();
            case 'hrtime':
                if ($interpreter->isCommandLine) {
                    return hrtime($args[0] ?? false);
                }
                return ($args[0] ?? false) ? $this->now() * 1_000_000_000 : [$this->now(), 0];
            case 'gmdate':
                return gmdate($args[0], $args[1] ?? $this->now());
            case 'date':
            case 'idate':
            case 'getdate':
            case 'localtime':
            case 'mktime':
                foreach ($isStrict ? [] : $args as $index => $value) {
                    if (($index === 1 || !in_array($name, ['date', 'idate'], true)) && (is_float($value) || is_string($value) && is_numeric($value))) {
                        $args[$index] = (int) $value;
                    }
                }
                $isOfNow = $name === 'mktime' ? [] : [$name === 'getdate' || $name === 'localtime' ? 0 : 1 => $this->now()];
                return $this->inTimezone(function () use ($name, $args, $isOfNow): mixed {
                    foreach ($name === 'mktime' ? ['H', 'i', 's', 'n', 'j', 'Y'] : [] as $index => $part) {
                        $args[$index] ??= (int) date($part, $this->now());
                    }
                    $args += $isOfNow;
                    ksort($args);
                    return $name(...$args);
                });
            case 'date_default_timezone_get':
                return $interpreter->timezone;
            case 'date_default_timezone_set':
                if (!in_array($args[0], \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true) && @timezone_open($args[0]) === false) {
                    $interpreter->warn("date_default_timezone_set(): Timezone ID '{$args[0]}' is invalid", E_NOTICE);
                    return false;
                }
                $interpreter->timezone = $args[0];
                $interpreter->hasTimezone = true;
                return true;
            case 'strtotime':
                $date = $this->date('parse', '', [$args[0]], $args[1] ?? $this->now());
                return $date === false ? false : self::readDate($date)->getTimestamp();
            case 'sleep':
                $interpreter->isCommandLine ? sleep($args[0]) : $interpreter->ask('sleep', [$args[0]]);
                return 0;
            case 'usleep':
                $interpreter->isCommandLine ? usleep($args[0]) : $interpreter->ask('sleep', [0]);
                return null;
            case 'time_nanosleep':
            case 'time_sleep_until':
                if (!$interpreter->isCommandLine) {
                    throw $interpreter->unsupported("{$name}() is not modelled");
                }
                return $name === 'time_nanosleep' ? time_nanosleep(...$args) : time_sleep_until(...$args);
            case 'get_browser':
                if (!$interpreter->isCommandLine) {
                    throw $interpreter->unsupported('get_browser() is not modelled');
                }
                $agent = $args[0] ?? ($interpreter->globals?->vars['_SERVER']['HTTP_USER_AGENT'] ?? null);
                if ((string) ini_get('browscap') === '') {
                    $interpreter->warn('get_browser(): browscap ini directive not set');
                    return false;
                }
                if ($agent === null) {
                    $interpreter->warn('get_browser(): HTTP_USER_AGENT variable is not set, cannot determine user agent name');
                    return false;
                }
                $found = get_browser($agent, true);
                return !is_array($found) || ($args[1] ?? false) ? $found : $interpreter->make($interpreter->need('stdClass'), $found);
            case 'random_bytes':
                if ($interpreter->isCommandLine) {
                    return random_bytes($args[0]);
                }
                if ($args[0] < 1) {
                    throw $interpreter->error('ValueError', 'random_bytes(): Argument #1 ($length) must be greater than 0');
                }
                $bytes = '';
                while (strlen($bytes) < $args[0]) {
                    $bytes .= md5("{$this->seed}/" . ++$this->tokens, true);
                }
                return substr($bytes, 0, $args[0]);
            case 'mt_srand':
            case 'srand':
                if ($interpreter->isCommandLine) {
                    $name(...$args);
                }
                return null;
            case 'mb_split':
                // PHP is often built without the regular expressions of mbstring, and what these say is nearly always the same as elsewhere.
                return function_exists('mb_split') ? mb_split(...$args) : preg_split('/' . str_replace('/', '\/', (string) $args[0]) . '/u', (string) $args[1], (int) ($args[2] ?? -1));
            case 'uniqid':
                if ($interpreter->isCommandLine) {
                    return uniqid(...$args);
                }
                return ($args[0] ?? '') . $this->makeName(13);
            case 'random_int':
            case 'rand':
            case 'mt_rand':
            case 'array_rand':
            case 'shuffle':
            case 'str_shuffle':
            case 'lcg_value':
                if ($interpreter->isCommandLine) {
                    // Those of a seed are the same in each PHP, and any others are as good.
                    return $isStrict ? $name(...$args) : Weak::call($name, $args);
                }
                if ($name === 'random_int' && $args[0] > $args[1]) {
                    throw $interpreter->error('ValueError', 'random_int(): Argument #1 ($min) must be less than or equal to argument #2 ($max)');
                }
                if (count($args) === 2 && $args[0] === $args[1] && in_array($name, ['random_int', 'mt_rand', 'rand'], true)) {
                    return $args[0];
                }
                if ($interpreter->isArranging) {
                    // What a test makes up has to be different each time, and which it is matters to nobody.
                    return in_array($name, ['shuffle', 'str_shuffle', 'array_rand', 'lcg_value'], true) ? $this->drawSome($name, $args) : $this->draw($args[0] ?? 0, $args[1] ?? mt_getrandmax());
                }
                if ($name === 'random_int' && $args[1] - $args[0] < 10) {
                    return $interpreter->ask('choose', [range($args[0], $args[1])]);
                }
                if ($interpreter->program->isWhole) {
                    $isOwn = $scope !== null && $interpreter->program->isOwnFile($scope->function->file);
                    if (in_array($name, ['shuffle', 'str_shuffle', 'array_rand', 'lcg_value'], true)) {
                        $this->noteDraw("{$name}()");
                        return $this->drawSome($name, $args);
                    }
                    $args += [0, mt_getrandmax()];
                    if ($isOwn) {
                        $interpreter->notes["{$name}({$args[0]}, {$args[1]}) of " . basename($scope->function->file) . ':' . $scope->line . ' gave one number, and not each of them: list the interesting ones with Model::choose()'] = true;
                        return $this->draw($args[0], $args[1]);
                    }
                    // A framework that cleans up in one of so many requests does not do it in this one.
                    return $args[0] === 1 || $args[0] === 0 ? $args[1] : $this->draw($args[0], $args[1]);
                }
                throw $interpreter->unsupported("{$name}() has too many results to try them all; list the interesting ones with Model::choose()");
            case 'spl_object_id':
            case 'spl_object_hash':
                if ($interpreter->isCommandLine && $args[0] instanceof Obj) {
                    return $name === 'spl_object_id' ? $interpreter->numberOf($args[0]) : sprintf('%016x%016x', $interpreter->numberOf($args[0]), 0);
                }
                if ($interpreter->program->hasScenario && $args[0] instanceof Obj) {
                    return $name === 'spl_object_id' ? $interpreter->countObject($args[0]) : sprintf('%032x', $interpreter->countObject($args[0]));
                }
                throw $interpreter->unsupported("{$name}() differs from run to run");
            case 'trigger_error':
            case 'user_error':
                $level = $args[1] ?? E_USER_NOTICE;
                if ($level === E_USER_ERROR && PHP_VERSION_ID >= 80400) {
                    $interpreter->deprecate('Passing E_USER_ERROR to trigger_error() is deprecated since 8.4, throw an exception or call exit with a string message instead');
                }
                if (!in_array($level, [E_USER_ERROR, E_USER_WARNING, E_USER_NOTICE, E_USER_DEPRECATED], true)) {
                    throw $interpreter->error('ValueError', "{$name}(): Argument #2 (\$error_level) must be one of E_USER_ERROR, E_USER_WARNING, E_USER_NOTICE, or E_USER_DEPRECATED");
                }
                $level === E_USER_DEPRECATED ? $interpreter->deprecate($interpreter->toString($args[0]), $level) : $interpreter->warn($interpreter->toString($args[0]), $level, 'trigger_error(): ');
                return true;
            case 'error_get_last':
                return $interpreter->lastError; // on a scenario a warning ends the search, so there was none
            case 'error_clear_last':
                $interpreter->lastError = null;
                return null;
            case 'register_shutdown_function':
                if ($interpreter->isCommandLine || $interpreter->isPage) {
                    $interpreter->shutdowns[] = [$this->needCallable($name, $args[0], 1), array_slice($args, 1)];
                    return null;
                }
                if (!$interpreter->program->hasScenario) {
                    throw $interpreter->unsupported('The function register_shutdown_function() is modelled in scenarios only');
                }
                $runtime = $interpreter->need('TlaPhp\\Php\\Runtime');
                return $interpreter->call($runtime->getMethod('atShutdown') ?? throw new \LogicException('atShutdown'), $args, null, $runtime);
            case 'print_r':
            case 'var_export':
                if ($name === 'var_export' && $args[0] instanceof Obj) {
                    $interpreter->wake($args[0]);
                }
                $text = $name === 'print_r' ? $interpreter->dumper->print($args[0]) : $interpreter->dumper->export($args[0]);
                if ($args[1] ?? false) {
                    return $text;
                }
                $interpreter->output .= $text;
                $interpreter->bufferer->hasSizes && $interpreter->bufferer->overflow();
                return $name === 'print_r' ? true : null;
            case 'var_dump':
                foreach ($args as $arg) {
                    $interpreter->output .= $interpreter->dumper->dump($arg);
                    $interpreter->bufferer->hasSizes && $interpreter->bufferer->overflow($arg === null || is_int($arg) || is_float($arg) || is_bool($arg));
                }
                return null;
            case 'printf':
            case 'vprintf':
                $last = array_pop($interpreter->running);
                try {
                    $this->printer = $name;
                    $text = $this->call($name === 'printf' ? 'sprintf' : 'vsprintf', $args, $isStrict);
                } catch (Thrown $thrown) {
                    throw $interpreter->isCommandLine ? $this->renameCall($thrown, $name) : $thrown;
                } finally {
                    $this->printer = null;
                    $last === null || $interpreter->running[] = $last;
                }
                $interpreter->output .= $text;
                $interpreter->bufferer->hasSizes && $interpreter->bufferer->overflow();
                return strlen($text);
            case 'define':
                $interpreter->program->isWhole || $this->needCommandLine($name);
                if (str_contains($args[0], '::')) {
                    throw $interpreter->error('ValueError', 'define(): Argument #1 ($constant_name) cannot be a class constant');
                }
                if ($args[0] === '__COMPILER_HALT_OFFSET__' || $interpreter->findDefined($args[0]) !== null || HostNames::hasConstant($args[0])) {
                    $interpreter->warn('Constant ' . Interpreter::showConstant($args[0]) . ' already defined' . $interpreter->failsLater());
                    return false;
                }
                $value = is_array($args[1]) ? self::copyConstant($args[1], []) : $args[1];
                if ($value === null && $args[1] !== null) {
                    throw $interpreter->error('ValueError', 'define(): Argument #2 ($value) cannot be a recursive array');
                }
                $interpreter->defined[$args[0]] = $value;
                $interpreter->definedIn[$args[0]] = $interpreter->where()[0];
                return true;
            case 'defined':
                if (str_contains($args[0], '::')) {
                    [$class, $constant] = explode('::', $args[0], 2);
                    $class = match (strtolower($class)) {
                        'self' => $scope?->class,
                        'static' => $scope?->static,
                        'parent' => $scope?->class?->parent,
                        default => $interpreter->findClass($class),
                    };
                    return $class !== null && (!$class->node instanceof \PhpParser\Node\Stmt\Trait_ || $scope?->class === $class) && (array_key_exists($constant, $class->cases) || (isset($class->constants[$constant]) && $interpreter->canReadConstant($class, $constant, $scope)));
                }
                return HostNames::hasConstant($args[0]) || $interpreter->findDefined(ltrim($args[0], '\\')) !== null || (!$interpreter->isCommandLine && $interpreter->program->findConstant(ltrim($args[0], '\\')) !== null);
            case 'ob_start':
                if ($interpreter->isCommandLine) {
                    $callback = ($args[0] ?? null) === null ? null : $interpreter->toLambda($args[0], $why);
                    if ($callback === null && ($args[0] ?? null) !== null) {
                        $interpreter->bufferer->isBusy() && $interpreter->bufferer->refuseUse('ob_start');
                        $interpreter->warn("ob_start(): {$why}");
                        $interpreter->warn('ob_start(): Failed to create buffer', E_NOTICE);
                        return false;
                    }
                    return $interpreter->bufferer->start($callback, $callback === null ? 'default output handler' : (PHP_VERSION_ID < 80500 && $args[0] instanceof Lambda ? 'Closure::__invoke' : $this->nameCallable($args[0])), $args[1] ?? 0, $args[2] ?? PHP_OUTPUT_HANDLER_STDFLAGS);
                }
                if (($args[1] ?? 0) !== 0 || ($args[2] ?? PHP_OUTPUT_HANDLER_STDFLAGS) !== PHP_OUTPUT_HANDLER_STDFLAGS) {
                    throw $interpreter->unsupported('ob_start() with a size or flags is not modelled');
                }
                $interpreter->buffers[] = [$interpreter->output, $args[0] ?? null];
                $interpreter->output = '';
                return true;
            case 'ob_get_level':
                return count($interpreter->buffers);
            case 'ob_get_contents':
                return $interpreter->isCommandLine ? $interpreter->bufferer->read() : ($interpreter->buffers === [] ? false : $interpreter->output);
            case 'ob_get_length':
                return $interpreter->isCommandLine ? (($text = $interpreter->bufferer->read()) === false ? false : strlen($text)) : ($interpreter->buffers === [] ? false : strlen($interpreter->output));
            case 'ob_get_status':
                $this->needCommandLine($name);
                return $interpreter->bufferer->describe($args[0] ?? false);
            case 'ob_clean':
            case 'ob_flush':
            case 'ob_end_clean':
            case 'ob_end_flush':
            case 'ob_get_clean':
            case 'ob_get_flush':
                return $interpreter->isCommandLine ? $interpreter->bufferer->call($name) : $this->endBuffer($name);
            case 'flush':
                return null;
            case 'get_cfg_var':
                return $interpreter->isCommandLine ? $interpreter->settings()->findGiven($args[0]) : false;
            case 'php_ini_loaded_file':
            case 'php_ini_scanned_files':
                return false;
            case 'ini_get':
                if ($interpreter->isCommandLine) {
                    return $interpreter->settings()->get($args[0]);
                }
                return str_starts_with($args[0], 'opcache.') ? '0' : $interpreter->settings[$args[0]] ?? self::SETTINGS[$args[0]] ?? false;
            case 'set_error_handler':
            case 'set_exception_handler':
                if (!$interpreter->program->isWhole) {
                    $this->needCommandLine($name);
                }
                if ($args[0] !== null) {
                    $this->needCallable($name, $args[0], 1, 'callback', true);
                }
                if ($name === 'set_exception_handler') {
                    $last = $interpreter->exceptionHandlers[array_key_last($interpreter->exceptionHandlers) ?? -1] ?? null;
                    $interpreter->exceptionHandlers[] = $args[0];
                    return $last;
                }
                $last = $interpreter->errorHandlers[array_key_last($interpreter->errorHandlers) ?? -1] ?? [null];
                $interpreter->errorHandlers[] = [$args[0], $args[1] ?? E_ALL];
                return $last[0];
            case 'get_error_handler':
                return ($interpreter->errorHandlers[array_key_last($interpreter->errorHandlers) ?? -1] ?? [null])[0];
            case 'get_exception_handler':
                return $interpreter->exceptionHandlers[array_key_last($interpreter->exceptionHandlers) ?? -1] ?? null;
            case 'restore_error_handler':
                array_pop($interpreter->errorHandlers);
                return true;
            case 'restore_exception_handler':
                array_pop($interpreter->exceptionHandlers);
                return true;
            case 'get_defined_vars':
                return $scope->vars ?? [];
            case 'get_called_class':
                return $scope?->static?->name ?? throw $interpreter->error('Error', 'get_called_class() must be called from within a class');
            case 'get_class_vars':
                $class = $interpreter->findClass($args[0]) ?? throw $interpreter->error('TypeError', 'get_class_vars(): Argument #1 ($class) must be a valid class name, ' . (PHP_VERSION_ID < 80600 ? $args[0] : "\"{$args[0]}\"") . ' given');
                $values = [];
                $properties = $class->properties;
                if ($interpreter->isCommandLine) {
                    // Those that the class declares itself come first.
                    $own = array_filter($properties, static fn (PropertyDef $def) => $def->class === $class);
                    uasort($own, static fn (PropertyDef $one, PropertyDef $other) => $one->line <=> $other->line);
                    $properties = $own + ($class->parent === null ? [] : array_replace(array_intersect_key($class->parent->properties, $properties), array_diff_key($properties, $own))) + $properties;
                }
                foreach ([false, true] as $isStatic) {
                    foreach ($properties as $property => $def) {
                        if ($def->isStatic === $isStatic && $interpreter->isVisible($def, $scope?->class)) {
                            if ($isStatic) {
                                $values[$property] = $interpreter->hasStatic($class, $property) ? $interpreter->getStatic($class, $property) : null;
                            } elseif (($interpreter->isCommandLine && $def->isBacked) || array_key_exists($property, $interpreter->getDefaults($class))) {
                                $values[$property] = $interpreter->getDefaults($class)[$property] ?? null;
                            }
                        }
                    }
                }
                return $values;
            case 'get_mangled_object_vars':
                $args[0] instanceof Obj || throw $interpreter->error('TypeError', 'get_mangled_object_vars(): Argument #1 ($object) must be of type object, ' . Types::nameOf($args[0]) . ' given');
                return HostObjects::isNumber($args[0]) ? [] : $this->mangled($args[0]); // PHP does not work out what a number shows for this function
            case 'forward_static_call':
            case 'forward_static_call_array':
                if ($interpreter->isCommandLine && $scope?->class === null) {
                    $keys = $name === 'forward_static_call_array' ? array_keys($args[1]) : [];
                    if (is_string($keys[0] ?? null) && array_filter($keys, is_int(...)) !== []) {
                        throw $interpreter->error('Error', 'Cannot use positional argument after named argument');
                    }
                    throw $interpreter->error('Error', "Cannot call {$name}() when no class scope is active");
                }
                $callee = $this->needCallable($name, $args[0], 1);
                if ($callee->static !== null && $scope?->static !== null && $scope->static->isA($callee->static)) {
                    $callee = clone $callee;
                    $callee->renumber();
                    $callee->static = $scope->static->name;
                }
                return $interpreter->callLambda($callee, $name === 'forward_static_call' ? array_slice($args, 1) : $this->order($args[1]), true);
            case 'debug_backtrace':
            case 'debug_print_backtrace':
                if ($name === 'debug_backtrace' && $interpreter->program->isWhole && !$interpreter->isCommandLine) {
                    $options = $args[0] ?? DEBUG_BACKTRACE_PROVIDE_OBJECT;
                    return $interpreter->trace($args[1] ?? 0, ($options & DEBUG_BACKTRACE_IGNORE_ARGS) === 0, ($options & DEBUG_BACKTRACE_PROVIDE_OBJECT) !== 0);
                }
                $this->needCommandLine($name);
                $options = $args[0] ?? ($name === 'debug_backtrace' ? DEBUG_BACKTRACE_PROVIDE_OBJECT : 0);
                $trace = array_slice($interpreter->trace(withObjects: $name === 'debug_backtrace' && ($options & DEBUG_BACKTRACE_PROVIDE_OBJECT) !== 0), 1);
                if ($name === 'debug_backtrace') {
                    if (($options & DEBUG_BACKTRACE_PROVIDE_OBJECT) !== 0 && self::hasMethods($trace)) {
                        throw $interpreter->unsupported('debug_backtrace() with the objects is not modelled');
                    }
                    $trace = ($options & DEBUG_BACKTRACE_IGNORE_ARGS) === 0 ? $trace : array_map(static fn (array $call) => array_diff_key($call, ['args' => 0]), $trace);
                    return ($args[1] ?? 0) > 0 ? array_slice($trace, 0, $args[1]) : $trace;
                }
                $trace = ($options & DEBUG_BACKTRACE_IGNORE_ARGS) === 0 ? $trace : array_map(static fn (array $call) => array_diff_key($call, ['args' => 0]), $trace);
                $interpreter->output .= substr($this->describeTrace(($args[1] ?? 0) > 0 ? array_slice($trace, 0, $args[1]) : $trace), 0, -strlen('#0 {main}') - (strlen((string) count($trace)) - 1));
                return null;
            case 'tlaphp\\incomplete':
                $class = $args[0]->props['__PHP_Incomplete_Class_Name'] ?? null;
                $said = "The script tried to {$args[1]} on an incomplete object. Please ensure that the class definition \"" . (is_string($class) ? $class : 'unknown') . '" of the object you are trying to operate on was loaded _before_ unserialize() gets called or provide an autoloader to load the class definition';
                if ($args[1] !== 'access a property') {
                    throw $interpreter->error('Error', $said);
                }
                for ($user = $scope; $user?->isStub === true; $user = $user->caller) {
                }
                $function = $user?->function->name ?? '';
                $interpreter->warn(($user?->class === null ? '' : "{$user->class->name}::") . ($function === '' ? 'main' : $function) . "(): {$said}");
                return null;
            case 'tlaphp\\file':
                return $this->disk()->serve(...$args);
            case 'tlaphp\\deprecated':
                $interpreter->deprecate($args[0]);
                return null;
            case 'tlaphp\\warn':
                $interpreter->warn($args[0], $args[1] ?? E_WARNING);
                return null;
            case 'tlaphp\\plain_property':
                [$what, $object, $property] = $args;
                if ($what === 'get') {
                    $interpreter->warn("Undefined property: {$object->class}::\${$property}");
                    return null;
                }
                $interpreter->deprecate("Creation of dynamic property {$object->class}::\${$property} is deprecated");
                return $object->props[$property] = $args[3];
            case 'tlaphp\\fiber':
                // Libraries ask everywhere whether they run in one.
                if (!$interpreter->isCommandLine && $args[0] === 'construct') {
                    throw $interpreter->unsupported('Fibers are not modelled in scenarios');
                }
                return match ($args[0]) {
                    'suspend' => $interpreter->fibers->suspend($args[1]),
                    'current' => $interpreter->fibers->active,
                    default => $interpreter->fibers->call(...$args),
                };
            case 'tlaphp\\weak':
                return $this->weak(...$args);
            case 'tlaphp\trace_text':
                return $this->describeTrace($args[0]);
            case 'tlaphp\exception_text':
                $text = '';
                for ($at = $args[0]; $at instanceof Obj; $at = $at->props['previous'] ?? null) {
                    ['message' => $message, 'file' => $file, 'line' => $line] = $at->props;
                    $message = $interpreter->isCommandLine && !is_string($message) ? (is_array($message) ? '' : $interpreter->toString($message)) : $message;
                    $file = $file instanceof Obj ? $interpreter->toString($file) : $file;
                    if (in_array($at->class, ['TypeError', 'ArgumentCountError'], true) && str_contains($message, ', called in ')) {
                        $message .= ' and defined';
                    }
                    $text = $interpreter->showClass($at->class) . ($message === '' ? '' : ": {$message}") . " in {$file}:{$line}\nStack trace:\n" . $this->describeTrace($at->props['trace']) . ($text === '' ? '' : "\n\nNext {$text}");
                }
                if ($interpreter->isCommandLine && array_key_exists('string', $args[0]->props)) {
                    $args[0]->props['string'] = $text; // PHP keeps it there
                }
                return $text;
            case 'iterator_apply':
                $args[1] = $this->needCallable($name, $args[1], 2);
                $count = 0;
                foreach ($interpreter->iterate($args[0], $scope, true) as $_) {
                    $count++;
                    if ($interpreter->callValue($args[1], $args[2] ?? []) !== true) {
                        break;
                    }
                }
                return $count;
            case 'preg_replace_callback_array':
                if ($interpreter->isCommandLine) {
                    foreach ($args[0] as $pattern => $callback) {
                        $lambda = $interpreter->toLambda($callback);
                        if ($lambda === null && is_callable($callback)) {
                            throw $interpreter->unsupported('preg_replace_callback_array() with a function that is not modelled is not supported');
                        }
                        // The host says what is wrong with a callback, or with a key.
                        $args[0][$pattern] = $lambda === null ? null : fn (mixed ...$values) => $this->callback($name, $lambda, $values);
                    }
                    $args[1] = $this->plainText($name, $args[1], 2, 'subject');
                    return $interpreter->limitMemory([$args[1]], static fn () => $isStrict ? preg_replace_callback_array(...$args) : Weak::call($name, $args));
                }
                $subject = $args[1];
                $total = 0;
                foreach ($args[0] as $pattern => $callback) {
                    $subject = $this->call('preg_replace_callback', [$pattern, $callback, $subject, $args[2] ?? -1, &$count, $args[4] ?? 0], $isStrict);
                    $total += $count;
                }
                if (array_key_exists(3, $args)) {
                    $args[3] = $total;
                }
                return $subject;
            case 'register_tick_function':
                $interpreter->tickers[] = new Ticker($this->needCallable($name, $args[0], 1), array_slice($args, 1));
                return true;
            case 'unregister_tick_function':
                $lambda = $this->needCallable($name, $args[0], 1);
                foreach ($interpreter->tickers as $key => $ticker) {
                    if (self::isSameCallable($ticker->callback, $lambda)) {
                        if ($ticker->isRunning) {
                            throw $interpreter->error('Error', 'Registered tick function cannot be unregistered while it is being executed');
                        }
                        array_splice($interpreter->tickers, $key, 1);
                        break;
                    }
                }
                return null;
            case 'spl_autoload_register':
            case 'spl_autoload_call':
            case 'spl_autoload':
                $this->needCommandLine($name);
            case 'spl_autoload_unregister':
            case 'spl_autoload_functions':
            case 'spl_autoload_extensions':
            case 'spl_classes':
                return ($interpreter->autoload ??= new Autoload($interpreter))->call($name, $args);
            case 'gc_enable':
            case 'gc_disable':
                $interpreter->collectsCycles = $name === 'gc_enable';
                $interpreter->isCommandLine && $interpreter->settings()->put('zend.enable_gc', $name === 'gc_enable' ? '1' : '0');
                return null;
            case 'gc_enabled':
                return $interpreter->collectsCycles;
            case 'exit':
            case 'die':
                $status = $args[0] ?? 0;
                if (is_string($status)) {
                    $interpreter->output .= $status;
                    $interpreter->bufferer->hasSizes && $interpreter->bufferer->overflow();
                }
                throw new Exited(is_int($status) ? $status : 0);
            case 'print':
                $interpreter->output .= $interpreter->toString($args[0]);
                $interpreter->bufferer->hasSizes && $interpreter->bufferer->overflow();
                return 1;
            case 'clone':
                return $interpreter->cloneWith($args[0], $args[1] ?? []);
            case 'constant':
                if (str_contains($args[0], '::')) {
                    [$class, $constant] = explode('::', $interpreter->isCommandLine ? ltrim($args[0], '\\') : $args[0]);
                    $class = match (strtolower($class)) {
                        'self' => $scope?->class,
                        'static' => $scope?->static,
                        'parent' => $scope?->class?->parent,
                        default => null,
                    } ?? $interpreter->need($class);
                    if ($class->node instanceof \PhpParser\Node\Stmt\Trait_ && isset($class->constants[$constant]) && !in_array(strtolower(strstr($args[0], '::', true)), ['self', 'static'], true)) {
                        throw $interpreter->error('Error', "Cannot access trait constant {$class->name}::{$constant} directly");
                    }
                    return $interpreter->classConstant($class, $constant, $scope, null, true);
                }
                return $interpreter->readConstant(ltrim($args[0], '\\'));
            case 'password_hash':
                if ($interpreter->isCommandLine) {
                    return password_hash($args[0], $args[1], $args[2] ?? []);
                }
                return Passwords::hash($args[0], $args[1], $args[2] ?? []);
            case 'password_verify':
                return $interpreter->isCommandLine ? password_verify($args[0], $args[1]) : Passwords::verify($args[0], $args[1]);
            case 'error_log':
                if ($interpreter->isCommandLine) {
                    if (($args[1] ?? 0) === 2) {
                        throw $interpreter->error('ValueError', 'TCP/IP option is not available for error logging');
                    }
                    if (($args[1] ?? 0) === 1) {
                        throw $interpreter->unsupported('error_log() that sends a mail is not modelled');
                    }
                    if (($args[1] ?? 0) === 3) {
                        return $this->disk()->append($args[2] ?? '', $args[0]);
                    }
                    $interpreter->log($interpreter->toString($args[0]), ($args[1] ?? 0) === 4);
                }
                return true;
            case 'set_time_limit':
                $interpreter->isCommandLine && $interpreter->settings()->put('max_execution_time', (string) $args[0]);
                return true;
            case 'ignore_user_abort':
                if (!$interpreter->isCommandLine) {
                    return 0;
                }
                $before = (int) $interpreter->settings()->isOn($name);
                isset($args[0]) && $interpreter->settings()->put($name, $args[0] ? '1' : '0');
                return $before;
            case 'ini_restore':
                $interpreter->settings()->restore($args[0]);
                return null;
            case 'ini_get_all':
                $all = $interpreter->settings()->list($args[0] ?? null, $args[1] ?? true);
                if ($all === null) {
                    $interpreter->warn("ini_get_all(): Extension \"{$args[0]}\" cannot be found");
                }
                return $all ?? false;
            case 'assert_options':
                return $this->setAssertion($args);
            case 'ini_alter':
            case 'ini_set':
                if (is_array($args[1] ?? null) || ($args[1] ?? null) instanceof Obj || is_resource($args[1] ?? null)) {
                    throw $interpreter->error('TypeError', "{$name}(): Argument #2 (\$value) must be of type string|int|float|bool|null");
                }
                if ($interpreter->isCommandLine) {
                    return $interpreter->settings()->set($args[0], (string) $args[1]);
                }
                if ($interpreter->program->isWhole && str_starts_with(strtolower($args[0]), 'session.')) {
                    $page = $interpreter->need('TlaPhp\\Php\\App\\Page');
                    $interpreter->call($page->getMethod('set'), [substr(strtolower($args[0]), 8), $args[1]], null, $page);
                }
                if ($args[0] === 'include_path' && $interpreter->isCommandLine) {
                    return $this->own('set_include_path', [(string) $args[1]], $isStrict);
                }
                $before = $interpreter->settings[$args[0]] ?? self::SETTINGS[$args[0]] ?? false;
                $value = $args[1] ?? '';
                $interpreter->settings[$args[0]] = is_bool($value) ? ($value ? '1' : '') : (string) $value;
                return $before;
            case 'gc_collect_cycles':
                if (!$interpreter->isCommandLine) {
                    return true;
                }
                return $interpreter->collector->collect();
            case 'serialize':
                return $this->writer !== null || $this->hasObjects($args[0]) ? Serializer::serialize($args[0], $interpreter) : serialize($args[0]);
            case 'unserialize':
                $options = $args[1] ?? [];
                if ($this->reader !== null) {
                    return $this->reader->read($args[0], $options, true);
                }
                if ($options === [] && !Unserializer::needs($args[0])) {
                    return unserialize($args[0], ['allowed_classes' => false]);
                }
                return (new Unserializer($interpreter))->read($args[0], $options);
            case 'memory_get_usage':
            case 'memory_get_peak_usage':
            case 'memory_reset_peak_usage':
            case 'gc_mem_caches':
                return 0;
            case 'curl_version':
                return ['version_number' => 0x080E00, 'age' => 11, 'features' => CURL_VERSION_SSL | CURL_VERSION_LIBZ | CURL_VERSION_IPV6 | CURL_VERSION_HTTP2, 'ssl_version_number' => 0, 'version' => '8.14.0', 'host' => 'x86_64-pc-linux-gnu', 'ssl_version' => 'OpenSSL/3.5.0', 'libz_version' => '1.3.1', 'protocols' => ['file', 'ftp', 'http', 'https']];
            case 'fopen':
            case 'fclose':
            case 'fread':
            case 'fwrite':
            case 'fputs':
            case 'fgets':
            case 'fgetc':
            case 'feof':
            case 'ftell':
            case 'fseek':
            case 'rewind':
            case 'ftruncate':
            case 'fflush':
            case 'fstat':
            case 'fgetcsv':
            case 'fputcsv':
            case 'fpassthru':
            case 'stream_get_contents':
            case 'stream_get_line':
            case 'stream_get_meta_data':
            case 'stream_copy_to_stream':
            case 'stream_set_blocking':
            case 'stream_set_timeout':
            case 'stream_set_write_buffer':
            case 'stream_set_read_buffer':
            case 'stream_is_local':
            case 'flock':
            case 'get_resource_type':
            case 'get_resource_id':
            case 'tmpfile':
            case 'vfprintf':
            case 'fprintf':
                return $this->useStream($name, $args);
            case 'simplexml_load_file':
            case 'simplexml_load_string':
                $text = $name === 'simplexml_load_file' ? (string) @file_get_contents($this->findFile($name, $args[0])) : $args[0];
                $interpreter->xml ??= new XmlDocuments();
                $document = [$text, $args[2] ?? 0, $args[3] ?? '', $args[4] ?? false];
                $this->tellXmlErrors($name, ...$interpreter->xml->errorsOf($document));
                return $interpreter->xml->isWellFormed($document)
                    ? $this->own('tlaphp\\construct', [ltrim($args[1] ?? 'SimpleXMLElement', '\\'), [$text, $args[2] ?? 0, false, $args[3] ?? '', $args[4] ?? false]], $isStrict)
                    : false;
            case 'tlaphp\\is_xml':
                $interpreter->xml ??= new XmlDocuments();
                $this->tellXmlErrors('SimpleXMLElement::__construct', ...$interpreter->xml->errorsOf($args[0]));
                return $interpreter->xml->isWellFormed($args[0]);
            case 'tlaphp\\xml':
                return ($interpreter->xml ??= new XmlDocuments())->ask(...$args);
            case 'libxml_get_errors':
                return array_map($this->makeXmlError(...), $interpreter->xmlErrors);
            case 'libxml_get_last_error':
                return $interpreter->lastXmlError === null ? false : $this->makeXmlError($interpreter->lastXmlError);
            case 'stream_context_get_default':
            case 'stream_context_create':
                return fopen('php://memory', 'r');
            case 'stream_context_get_options':
            case 'stream_context_get_params':
                return [];
            case 'stream_context_set_option':
            case 'stream_context_set_options':
            case 'stream_context_set_params':
            case 'stream_context_set_default':
                return true;
            case 'stream_set_chunk_size':
                return 8192;
            case 'tlaphp\\symfony_fingerprint':
                return SymfonyContainer::getFingerprint($interpreter);
            case 'tlaphp\\shelf':
                return count($args) > 1 ? Shelf::write($args[0], $args[1]) : Shelf::read($args[0]);
            case 'fileinode':
                return is_file($args[0]) ? 1 : false;
            case 'putenv':
                if ($interpreter->isCommandLine && ($args[0] === '' || $args[0][0] === '=')) {
                    throw $interpreter->error('ValueError', 'putenv(): Argument #1 ($assignment) must have a valid syntax');
                }
                [$key, $value] = explode("=", $args[0], 2) + [1 => null];
                $this->readEnvironment();
                if ($value === null) {
                    unset($this->environment[$key]);
                } else {
                    $this->environment[$key] = $value;
                }
                return true;
            case 'session_create_id':
                return ($args[0] ?? "") . substr(md5("{$this->seed} session " . ++$this->tokens), 0, 32);
            case 'php_strip_whitespace':
                return $this->files()?->get($args[0]) ?? "";
            case 'highlight_file':
            case 'show_source':
                $text = $this->own('file_get_contents', [$args[0]], $isStrict);
                return $text === false ? false : $this->own('highlight_string', [$text, $args[1] ?? false], $isStrict);
            case 'gc_status':
                return ["running" => false, "protected" => false, "full" => false, "runs" => 0, "collected" => 0, "threshold" => 10001, "buffer_size" => 16384, "roots" => 0, "application_time" => 0.0, "collector_time" => 0.0, "destructor_time" => 0.0, "free_time" => 0.0];
            case 'get_declared_traits':
                return $interpreter->program->listTraits();
            case 'filetype':
                return $this->files()?->hasDirectory($args[0]) ? "dir" : ($this->files()?->has($args[0]) ? "file" : false);
            case 'hash_init':
                if ((($args[1] ?? 0) & HASH_HMAC) !== 0) {
                    throw $interpreter->unsupported("hash_init() with HASH_HMAC is not modelled");
                }
                hash($args[0], "");
                return new Obj("HashContext", ["algo" => $args[0], "data" => "", "isOver" => false]);
            case 'hash_update':
                $args[0]->props["data"] .= $args[1];
                return true;
            case 'hash_final':
                if ($args[0]->props["isOver"]) {
                    throw $interpreter->error("TypeError", "hash_final(): Argument #1 (\$context) must be a valid, non-finalized HashContext");
                }
                $args[0]->props["isOver"] = true;
                return hash($args[0]->props["algo"], $args[0]->props["data"], $args[1] ?? false);
            case 'hash_copy':
                return clone $args[0];
            case 'array_walk_recursive':
                $this->arrays()->walk($args[0], $this->needCallable($name, $args[1], 2), array_slice($args, 2), true);
                return true;
            case 'pcntl_signal_get_handler':
            case 'pcntl_alarm':
            case 'connection_aborted':
                return 0;
            case 'pcntl_signal_dispatch':
            case 'cli_set_process_title':
                return true;
            case 'shell_exec':
            case 'exec':
                if ($interpreter->isCommandLine) {
                    (new Processes($interpreter, $this->disk()))->checkCommand($name, (string) $args[0]);
                }
                if (trim((string) ($args[0] ?? '')) === 'whoami') {
                    return $name === 'exec' ? 'www-data' : "www-data\n";
                }
                if (preg_match('/^\s*(?:which|where|command\s+-v)\s+[\w.+-]+\s*(?:2>\s*(?:\/dev\/null|&1|NUL)\s*)?$/', (string) $args[0]) === 1) {
                    $interpreter->notes['The server has no other programs: what `which` looks for is not there'] = true;
                    if ($name === 'exec') {
                        $args[1] = $args[1] ?? [];
                        $args[2] = 1;
                        return '';
                    }
                    return null;
                }
                throw $interpreter->unsupported("{$name}() runs a program outside of PHP, which is not modelled");
            case 'proc_open':
                if (!$interpreter->isCommandLine && preg_match('/^(\S*\/)?stty\b/', is_array($args[0]) ? (string) ($args[0][0] ?? '') : $args[0]) === 1) {
                    return false; // a command of a scenario has no terminal, whose size this asks for
                }
                if ($interpreter->program->isWhole && !$interpreter->isCommandLine) {
                    $interpreter->notes['The server has no other programs: what proc_open() starts fails'] = true;
                    $interpreter->warn('proc_open(): Exec failed: No such file or directory');
                    return false;
                }
                throw $interpreter->unsupported('proc_open() is not modelled');
            case 'symlink':
            case 'link':
            case 'readlink':
                throw $interpreter->unsupported("{$name}() is not modelled");
            case 'stream_get_wrappers':
                return ['https', 'php', 'file', 'glob', 'data', 'http', 'compress.zlib', 'phar'];
            case 'stream_wrapper_register':
            case 'stream_wrapper_unregister':
            case 'stream_wrapper_restore':
                $interpreter->notes["{$name}() does nothing: a file of such a kind is not modelled"] = true;
                return true;
            case 'sys_get_temp_dir':
                if ($interpreter->isCommandLine && $interpreter->settings()->get('sys_temp_dir') !== '') {
                    return rtrim((string) $interpreter->settings()->get('sys_temp_dir'), '/');
                }
                return '/tmp';
            case 'getmypid':
                return 1;
            case 'get_current_user':
                return $interpreter->isCommandLine ? get_current_user() : throw $interpreter->unsupported('get_current_user() is not modelled');
            case 'php_uname':
                if ($interpreter->isCommandLine) {
                    return php_uname(...$args);
                }
                return match ($args[0] ?? 'a') {
                    's' => 'Linux', 'n' => 'localhost', 'r' => '6.0', 'v' => '#1', 'm' => 'x86_64', default => 'Linux localhost 6.0 #1 x86_64',
                };
            case 'stream_socket_client':
            case 'fsockopen':
                $this->needCommandLine($name);
                $interpreter->notes["{$name}() connects to nobody: another server is modelled for requests of HTTP, mail, the database and Redis"] = true;
                [$number, $text] = $name === 'fsockopen' ? [2, 3] : [1, 2];
                $args += array_fill(0, 4, null);
                [$args[$number], $args[$text]] = [111, 'Connection refused'];
                $interpreter->warn("{$name}(): Unable to connect to {$args[0]}" . ($name === 'fsockopen' ? ':' . ($args[1] ?? -1) : '') . ' (Connection refused)');
                return false;
            case 'gethostname':
                return 'localhost';
            case 'getcwd':
                return $interpreter->directory ?? $interpreter->program->getRoot();
            case 'umask':
                return 0o022;
            case 'clearstatcache':
                return null;
            case 'libxml_clear_errors':
                $interpreter->xmlErrors = [];
                $interpreter->lastXmlError = null;
                return null;
            case 'libxml_use_internal_errors':
                $before = $interpreter->keepsXmlErrors;
                if (($args[0] ?? null) !== null) {
                    $interpreter->keepsXmlErrors = (bool) $args[0];
                    $interpreter->keepsXmlErrors || $interpreter->xmlErrors = [];
                }
                return $before;
            case 'is_executable':
            case 'is_link':
            case 'opcache_is_script_cached':
            case 'opcache_invalidate':
            case 'stream_isatty':
            case 'pcntl_async_signals':
                return false;
            case 'setlocale':
                if ($interpreter->isCommandLine) {
                    return $this->setLocale(array_values($args), $isStrict);
                }
                return in_array($args[1] ?? null, [null, '0', 0, '', 'C'], true) ? 'C' : false;
            case 'is_writable':
                return $this->files() !== null ? $this->files()->hasDirectory($args[0]) || $this->files()->has($args[0]) : @is_dir($args[0]) || @is_file($args[0]);
            case 'glob':
            case 'file_put_contents':
            case 'unlink':
            case 'rename':
            case 'copy':
            case 'mkdir':
            case 'rmdir':
            case 'tempnam':
            case 'touch':
            case 'chmod':
            case 'chown':
            case 'chgrp':
            case 'symlink':
            case 'fileperms':
            case 'fileatime':
            case 'filectime':
            case 'stat':
            case 'is_uploaded_file':
            case 'move_uploaded_file':
            case 'md5_file':
            case 'sha1_file':
            case 'hash_file':
            case 'parse_ini_file':
                if ($name === 'file_put_contents' && preg_match('~^php://(stdout|stderr|output)$~i', (string) $args[0]) === 1) {
                    return $this->useStream('fwrite', [$this->useStream('fopen', [strtolower((string) $args[0]), 'w']), is_array($args[1]) ? implode('', array_map($interpreter->toString(...), $args[1])) : $interpreter->toString($args[1])]);
                }
                return $this->files() !== null ? $this->files()->call($name, $args) : throw $interpreter->unsupported("{$name}() is modelled for a scenario with a whole application only");
            case 'pcntl_signal':
                return true;
            case 'error_reporting':
                if (!$interpreter->isCommandLine) {
                    return 0;
                }
                $old = $interpreter->getReporting();
                if (isset($args[0])) {
                    $interpreter->reporting = $args[0];
                    $interpreter->settings()->put('error_reporting', (string) $args[0]);
                }
                return $old;
            case 'assert':
                if ($interpreter->isCommandLine) {
                    return $this->assert($args);
                }
                return $args[0] ? true : throw (($args[1] ?? null) instanceof Obj ? new Thrown($args[1]) : $interpreter->error('AssertionError', $args[1] ?? 'assert(false)'));
            case 'tlaphp\op':
                return $interpreter->ask($args[0], array_map($this->toPlain(...), array_slice($args, 1)));
            case 'tlaphp\date':
                return $this->date($args[0], $args[1], array_slice($args, 2));
            case 'tlaphp\unsupported':
                throw $interpreter->unsupported($args[0]);
            case 'tlaphp\invalid':
                // What the framework itself refuses: the code is wrong, and nothing is missing here.
                throw new \TlaPhp\Php\PhpSourceError($args[0], ...[...$interpreter->where(), 14]);
            case 'tlaphp\halt':
                throw $interpreter->halt($args[0]);
            case 'tlaphp\kept':
                return $interpreter->findKept($args[0]);
            case 'tlaphp\keep':
                $interpreter->keep($args[0], $args[1]);
                return null;
            case 'tlaphp\copy':
                return World\Copier::copyValue($args[0], $interpreter);
            case 'tlaphp\reflect':
                return $this->getReflector()->answer($args[0], array_slice($args, 1));
            case 'tlaphp\where':
                return $interpreter->where();
            case 'tlaphp\native_json':
                return $this->toJson($args[0], true);
            case 'tlaphp\param_types':
                return $this->parameterTypes($args[0], $args[1]);
            case 'tlaphp\attributes':
                return $this->attributes($args[0], $args[1] ?? null, $args[2] ?? false);
            case 'tlaphp\properties':
                return $this->properties($interpreter->need($args[0]));
            case 'tlaphp\construct':
                if ($args[1] === null) {
                    return $interpreter->allocate($interpreter->need($args[0]));
                }
                $constructor = $interpreter->need($args[0])->getMethod('__construct');
                if ($constructor !== null) {
                    $interpreter->checkGiven($args[1], $constructor, null);
                }
                return $interpreter->callWeakly(static fn () => $interpreter->instantiate($interpreter->need($args[0]), $args[1]));
            case 'tlaphp\read_property':
                return $args[0]->props[$args[1]] ?? null;
            case 'tlaphp\values':
                return $args[0]->props;
            case 'tlaphp\uninitialized':
                return !array_key_exists($args[1], $args[0]->props);
            case 'tlaphp\write_property':
                $args[0]->props[$args[1]] = $args[2];
                return null;
            case 'tlaphp\call':
                $method = $interpreter->classOf($args[0])->getMethod($args[1]) ?? throw $interpreter->unsupported("{$args[0]->class}::{$args[1]}() was not found");
                return $interpreter->callWeakly(static fn () => $interpreter->call($method, $args[2] ?? [], $method->isStatic ? null : $args[0], $interpreter->classOf($args[0]), null, true));
            case 'tlaphp\freeze':
                return $this->toData($args[0], $args[1] ?? null);
            case 'tlaphp\thaw':
                $saved = $this->thawed;
                $this->thawed = [];
                try {
                    return $this->thaw($args[0], $args[1] ?? null);
                } finally {
                    $this->thawed = $saved;
                }
            case 'tlaphp\attempt':
                try {
                    $interpreter->callValue($args[0], []);
                    return null;
                } catch (\TlaPhp\Php\PhpSourceError|Halt $error) {
                    return $error->getMessage();
                } catch (Thrown $thrown) {
                    if (!($args[1] ?? false)) {
                        throw $thrown;
                    }
                    return (string) $interpreter->callMethod($thrown->object, 'getMessage', []);
                }
                // no break
            case 'tlaphp\migrations':
                return $this->migrations($args[0]);
            case 'tlaphp\returned':
                return $interpreter->program->returnsSomething($args[0]) ? $interpreter->includeFile($interpreter->program->getRoot() . "/{$args[0]}") : null;
            case 'tlaphp\classes_in':
                return $this->getUsableClasses($args[0]);
            case 'tlaphp\classes_of':
                return $this->getClassesOf($args[0]);
            case 'tlaphp\classes_with':
                return $this->getClassesWith(...$args);
            case 'tlaphp\methods_with':
                $names = [];
                foreach ($interpreter->need($args[0])->methods as $method) {
                    if ($method->node instanceof \PhpParser\Node\Stmt\ClassMethod && self::hasAttribute($method->node->attrGroups, $args[1])) {
                        $names[] = $method->name;
                    }
                }
                return $names;
            case 'tlaphp\traits':
                return $interpreter->need($args[0])->traits;
            case 'tlaphp\declared_in':
                $class = $interpreter->need($args[0]);
                $member = isset($args[2]) ? $class->properties[$args[1]] ?? null : $class->getMethod($args[1]);
                return $member?->class?->isStub === false;
            case 'tlaphp\serialized':
                $this->needCommandLine('serialize');
                return Serializer::serializeAll($args[0], $interpreter);
            case 'tlaphp\parts':
                if ($args[0] === 'open') {
                    $this->needCommandLine('unserialize');
                    $this->partReaders[] = [$this->reader ?? new Unserializer($interpreter), $this->reader !== null];
                }
                [$reader, $isShared] = $this->partReaders[array_key_last($this->partReaders)];
                $result = $reader->readPart($args[0], $args[1] ?? '', "{$scope?->class?->name}::{$scope?->function->name}");
                if ($args[0] === 'close') {
                    array_pop($this->partReaders);
                    if (!$isShared) {
                        $reader->end();
                    }
                }
                return $result;
            case 'tlaphp\is_stub':
                return $interpreter->program->find($args[0])?->isStub ?? false;
            case 'tlaphp\method_info':
                $method = $interpreter->need($args[0])->getMethod($args[1]);
                return $method === null ? null : ['returns' => $method->returnType === null ? null : Types::show($method->returnType), 'visibility' => $method->visibility, 'params' => count($method->params), 'static' => $method->isStatic];
            case 'tlaphp\caller':
                return $scope?->caller?->function->name;
            case 'tlaphp\oid':
                return spl_object_id($args[0]);
            case 'tlaphp\blank':
                // Without the values its properties start with, for one that is read later.
                return $interpreter->make($interpreter->need($args[0]), []);
            case 'tlaphp\fill_defaults':
                $args[0]->props += $interpreter->getDefaults($interpreter->classOf($args[0]));
                return null;
            case 'tlaphp\missing':
                $object = new Obj($interpreter->need($args[0])->name);
                $object->missing = $args[1];
                $interpreter->notes[$object->class . AttributeRules::MISSING] = true;
                return $object;
            case 'tlaphp\lazy':
                $args[0]->lazy = $args[1];
                $args[0]->laziness = $args[2] ?? null;
                $args[0]->staysLazy = $args[3] ?? false;
                if ($args[1] !== null && $args[0]->laziness !== null) {
                    $interpreter->settle($args[0]);
                }
                return $args[0];
            case 'tlaphp\lazies':
                return $interpreter->lazies->call($args[0], $interpreter->need($args[1]), array_slice($args, 2));
            case 'tlaphp\given': // func_num_args(), for a method that takes no more than it declares
                return count($interpreter->current->args ?? []);
            case 'tlaphp\table':
                return $interpreter->table->call($args[0], $args[1], array_slice($args, 2));
            case 'tlaphp\as_properties':
                $args[0]->isBag = $args[1];
                return null;
            case 'tlaphp\instance':
                return $interpreter->peek($args[0]);
            case 'tlaphp\is_command_line':
                return $interpreter->isCommandLine;
            case 'tlaphp\settle':
                // A property that got its value without asking is not lazy any more, and an object without one that is, neither.
                if (!$args[2] && !isset($args[0]->settled[$args[1]])) {
                    $args[0]->props += array_intersect_key($interpreter->getDefaults($interpreter->classOf($args[0])), [$args[1] => true]);
                }
                $args[0]->settled[$args[1]] = true;
                $interpreter->settle($args[0]);
                return null;
            case 'tlaphp\write_raw':
                $interpreter->writeRaw($args[0], $args[1], $args[2], $interpreter->need($args[3]));
                return null;
            case 'tlaphp\wake':
                $interpreter->wake($args[0]);
                return null;
            case 'tlaphp\is_settled':
                return isset($args[0]->settled[$args[1]]);
            case 'tlaphp\is_lazy':
                return $args[0]->lazy !== null;
            case 'tlaphp\render':
                return World\Describe::statement($args[0], true);
            case 'tlaphp\dotenv':
                return $this->getEnvironment()[$args[0]] ?? null;
            case 'tlaphp\yaml':
                $file = $interpreter->program->getRoot() . "/{$args[0]}";
                return is_file($file) ? Yaml::parse($file) : null;
            case 'tlaphp\is_used':
                return $interpreter->program->usesStubs($args[0]);
            case 'tlaphp\run_each':
                return $interpreter->runEach($args[0], $args[1] ?? '', $args[2] ?? [], $args[3] ?? null);
            case 'tlaphp\has_failures':
                return $interpreter->hasFailures;
            case 'tlaphp\is_whole':
                return $interpreter->program->isWhole;
            case 'tlaphp\watch':
                $interpreter->watched = $interpreter->need($args[0])->getMethod($args[1]);
                $interpreter->watchedArguments = null;
                return null;
            case 'tlaphp\track':
                $interpreter->tracked = array_fill_keys($args[0], []);
                return null;
            case 'tlaphp\tracked':
                return $interpreter->tracked[$args[0]] ?? [];
            case 'tlaphp\watched':
                return $interpreter->watchedArguments === null ? null : array_values($interpreter->watchedArguments)[$args[0]] ?? null;
            case 'tlaphp\forget_statics':
                $interpreter->forgetStatics($args[0] ?? null);
                return null;
            case 'tlaphp\symfony_container':
                return SymfonyContainer::find($interpreter);
            case 'tlaphp\stand_in':
                return SymfonyContainer::replace($interpreter, ...$args);
            case 'tlaphp\version_of':
                return $interpreter->program->findVersion($args[0]);
            case 'tlaphp\file_has':
                $file = $interpreter->program->getRoot() . "/{$args[0]}";
                return is_file($file) && preg_match($args[1], (string) file_get_contents($file)) === 1;
            case 'tlaphp\destroy':
                $interpreter->destroy($args[0] ?? false);
                return null;
            case 'tlaphp\sql':
                return $this->parseSql($args[0], $args[1], $this->toPlain($args[2] ?? []));
            case 'tlaphp\is_catalog':
                return World\Catalog::isAbout($args[0]) || World\Show::isOne($args[0]);
            case 'tlaphp\is_ddl':
                return World\Ddl::isOne($args[0]);
            case 'tlaphp\pieces_of':
                return World\Ddl::pieces($args[0]);
            case 'tlaphp\only_migrated':
                return World\MigratedOnly::find($interpreter->program->getRoot(), $args[0]);
            case 'tlaphp\statements_of':
                return World\Ddl::split($args[0]);
            case 'tlaphp\dom_read':
                [$tree, $encoding, $texts, $errors] = Documents::read(...$args);
                $this->tellXmlErrors('', $errors, []);
                return [$tree, $encoding, $texts];
            case 'tlaphp\dom_write':
                return Documents::write(...$args);
            case 'tlaphp\dom_query':
                return Documents::query(...$args);
            case 'tlaphp\run_page':
                return $interpreter->runPage(...$args);
            case 'class_alias':
                $class = $args[2] ?? true ? $interpreter->findClass($args[0]) : $interpreter->program->find($args[0]);
                if ($interpreter->isCommandLine && $class !== null && $interpreter->program->find($args[1]) !== null) {
                    $kind = $class->node instanceof Node\Stmt\Interface_ ? 'interface' : ($class->node instanceof Node\Stmt\Trait_ ? 'trait' : ($class->isEnum() ? 'enum' : 'class'));
                    $interpreter->warn(PHP_VERSION_ID < 80400 ? "Cannot declare {$kind} {$args[1]}, because the name is already in use" : "Cannot redeclare {$kind} {$args[1]}" . ($class->isStub ? '' : " (previously declared in {$class->file}:{$class->node->getStartLine()})"));
                    return false;
                }
                if ($class !== null && !$interpreter->isCommandLine && $interpreter->program->isAliased($args[1]) && $interpreter->program->find($args[1]) === $class) {
                    return true; // loading the class did it already
                }
                if ($class === null || (!$interpreter->isCommandLine && $interpreter->findClass($args[1]) !== null)) {
                    $interpreter->warn($class === null ? "Class \"{$args[0]}\" not found" : "Cannot redeclare class {$args[1]} (previously declared in " . Interpreter::showFile($interpreter->findClass($args[1])->file) . "}:{$interpreter->findClass($args[1])->node->getStartLine()})");
                    return false;
                }
                if ($interpreter->isCommandLine && preg_match('/(^|\\\\)(bool|false|float|int|null|parent|self|static|string|true|void|never|iterable|object|mixed|array|callable)$/iD', $args[1]) === 1) {
                    $interpreter->fail(PHP_VERSION_ID < 80400 ? "Cannot use '{$args[1]}' as class name as it is reserved" : "Cannot use \"{$args[1]}\" as a class alias as it is reserved");
                }
                if ($args[1] === '_' && $interpreter->isCommandLine && PHP_VERSION_ID >= 80400) {
                    $interpreter->deprecate('Using "_" as a class alias is deprecated since 8.4');
                }
                $interpreter->program->alias($args[1], $class);
                return true;
            case 'highlight_string':
                $text = highlight_string($args[0], true);
                if ($args[1] ?? false) {
                    return $text;
                }
                $interpreter->output .= $text;
                return true;
            case 'tlaphp\intl':
                return Intl::call($interpreter, $args[0], $args[1], $args[2] ?? null, $args[3] ?? []);
            case 'fileowner':
            case 'filegroup':
                return 1000;
            case 'connection_status':
                return 0;
            case 'posix_isatty':
                return false;
            case 'posix_getpid':
                return 1000;
            case 'posix_getuid':
            case 'posix_geteuid':
            case 'posix_getgid':
                return $interpreter->isCommandLine && function_exists($name) ? $name() : 1000;
            case 'ob_implicit_flush':
                return null;
            case 'ob_list_handlers':
                return array_map(static fn (array $buffer) => $buffer[2]['name'] ?? ($buffer[1] === null ? 'default output handler' : 'Closure::__invoke'), $interpreter->buffers);
            case 'openlog':
            case 'syslog':
            case 'closelog':
                $interpreter->notes['What is written to the log of the system is not kept'] = true;
                if ($interpreter->isCommandLine) {
                    $this->log = match ($name) {
                        'openlog' => ($args[1] & LOG_PERROR) !== 0 ? $args[0] . (($args[1] & LOG_PID) !== 0 ? '[' . getmypid() . ']' : '') : null,
                        'closelog' => null,
                        default => $this->log,
                    };
                    foreach ($name === 'syslog' && $this->log !== null ? explode("\n", $args[1]) : [] as $line) {
                        $this->disk()->write('stderr', "{$this->log}: " . preg_replace_callback('/[\x00-\x1f\x7f]/', static fn (array $found) => sprintf('\x%02x', ord($found[0])), $line) . "\n");
                    }
                }
                return true;
            case 'php_sapi_name':
                return $interpreter->isRequest ? ($interpreter->isCommandLine ? 'cgi-fcgi' : 'fpm-fcgi') : 'cli';
            case 'get_include_path':
                return $interpreter->includePath;
            case 'mb_convert_variables':
                return $this->convertVariables($args, $isStrict);
            case 'set_include_path':
                if ($interpreter->isCommandLine) {
                    return $interpreter->settings()->set('include_path', $args[0]);
                }
                [$before, $interpreter->includePath] = [$interpreter->includePath, $args[0]];
                return $before;
            case 'stream_resolve_include_path':
                return $interpreter->findIncluded($args[0]) ?? false;
            case 'get_included_files':
            case 'get_required_files':
                return $interpreter->listIncluded();
            case 'tlaphp\class_files':
                $files = [];
                foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($args[0], \FilesystemIterator::SKIP_DOTS)) as $file) {
                    $file->getExtension() === 'php' && $files[] = substr($file->getPathname(), strlen(rtrim($args[0], '/')) + 1);
                }
                sort($files);
                return $files;
            case 'tlaphp\pages':
                return $interpreter->program->listPages($args[0]);
            case 'tlaphp\set_input':
                $this->input = $args[0];
                return null;
            case 'chdir':
                $interpreter->directory = $this->files()?->hasDirectory($args[0]) === true ? $this->files()->clean($args[0]) : $interpreter->directory;
                return true;
            case 'readfile':
                $text = $this->own('file_get_contents', [$args[0]], $isStrict);
                $interpreter->output .= $text === false ? '' : $text;
                return $text === false ? false : strlen($text);
            case 'tlaphp\draw':
                $interpreter->isCommandLine || !$interpreter->program->isWhole || $this->noteDraw('A random choice');
                return $this->draw($args[0], $args[1]);
            case 'tlaphp\finfo':
                return (new \finfo($args[1]))->buffer($args[0]);
            case 'gettimeofday':
                if ($interpreter->isCommandLine) {
                    return gettimeofday($args[0] ?? false);
                }
                return ($args[0] ?? false) ? (float) $this->now() : ['sec' => $this->now(), 'usec' => 0, 'minuteswest' => 0, 'dsttime' => 0];
            case 'strtok':
                if (($args[1] ?? null) === null && $this->cut === null) {
                    PHP_VERSION_ID >= 80300 && $interpreter->isCommandLine && $interpreter->warn('strtok(): Both arguments must be provided when starting tokenization');
                    return false;
                }
                [$this->cut, $characters] = ($args[1] ?? null) === null ? [$this->cut, $args[0]] : [$args[0], $args[1]];
                if ($this->cut === '') {
                    return false; // it can be asked again
                }
                $this->cut = substr($this->cut, strspn($this->cut, $characters));
                if ($this->cut === '') {
                    $this->cut = null;
                    return false;
                }
                $length = strcspn($this->cut, $characters);
                [$part, $this->cut] = [substr($this->cut, 0, $length), substr($this->cut, $length + 1)];
                return $part;
            case 'tlaphp\root':
                return $interpreter->program->getRoot();
            case 'tlaphp\project_file':
                $file = str_starts_with($args[0], '/') ? $args[0] : $interpreter->program->getRoot() . "/{$args[0]}";
                return is_file($file) ? (string) file_get_contents($file) : null;
            case 'tlaphp\placeholders':
                try {
                    return World\Sql::findPlaceholders($args[0]);
                } catch (World\NotModelled $error) {
                    throw $interpreter->unsupported($error->getMessage());
                }
            case 'tlaphp\plural':
                return English::pluralize($args[0]);
            case 'tlaphp\singular':
                return English::singularize($args[0]);
            case 'tlaphp\ascii':
                return English::toAscii($args[0]) ?? throw $interpreter->unsupported("Writing '{$args[0]}' in ASCII is modelled for Latin letters only");
            case 'tlaphp\column_size':
                return World\ColumnType::measure($args[0], $args[1] ?? null, $args[2] ?? null);
            case 'tlaphp\note':
                $interpreter->notes[$args[0]] = true;
                return null;
            case 'tlaphp\token':
                return md5("{$this->seed}/" . ++$this->tokens);
            case 'tlaphp\constant':
                $class = $interpreter->need($args[0]);
                return isset($class->constants[$args[1]]) || array_key_exists($args[1], $class->cases) ? $interpreter->classConstant($class, $args[1]) : null;
        }
        throw $interpreter->unsupported("The function {$name}() is not modelled");
    }

    /** What assert() calls, by the setting assert.callback or assert_options(). */
    public mixed $assertion = null;

    /** @param array<int, mixed> $args */
    private function assert(array $args): bool
    {
        $interpreter = $this->interpreter;
        $settings = $interpreter->settings();
        if (!$settings->isOn('assert.active') || (int) $settings->get('zend.assertions') <= 0 || ($args[0] instanceof Obj || (bool) $args[0])) {
            return true;
        }
        $message = $args[1] ?? null;
        if ($message instanceof Obj) {
            throw new Thrown($message);
        }
        $thrown = null;
        if ($this->assertion !== null) {
            $lambda = $interpreter->toLambda($this->assertion, $why);
            try {
                $lambda === null ? throw $interpreter->error('Error', 'Invalid callback ' . (is_string($this->assertion) ? $this->assertion : $this->nameCallable($this->assertion)) . ", {$why}") : $interpreter->callLambda($lambda, [...$interpreter->where(), null, ...($message === null ? [] : [$message])], true);
            } catch (Thrown $thrown) {
            }
        }
        if ($thrown === null && $settings->isOn('assert.exception')) {
            $thrown = $interpreter->error('AssertionError', $message ?? '');
            $thrown->object->props['code'] = 1;
        } elseif (!$settings->isOn('assert.exception') && $settings->isOn('assert.warning')) {
            $interpreter->warn('assert(): ' . ($message ?? 'Assertion') . ' failed');
        }
        if ($settings->isOn('assert.bail')) {
            if ($thrown !== null) {
                ['file' => $file, 'line' => $line] = $thrown->object->props;
                $interpreter->show($settings->isOn('assert.exception') ? E_ERROR : E_WARNING, 'Uncaught ' . $interpreter->callMethod($thrown->object, '__toString') . "\n  thrown", $file, $line);
            }
            throw new Exited(255);
        }
        return $thrown === null ? false : throw $thrown;
    }

    /** @param array<int, mixed> $args of assert_options() */
    private function setAssertion(array $args): mixed
    {
        $settings = $this->interpreter->settings();
        // The constants ASSERT_* themselves are deprecated.
        $name = match ($args[0]) {
            1 => 'assert.active',
            3 => 'assert.bail',
            4 => 'assert.warning',
            5 => 'assert.exception',
            2 => null,
            default => throw $this->interpreter->error('ValueError', 'assert_options(): Argument #1 ($option) must be an ASSERT_* constant'),
        };
        if ($name === null) {
            $before = $this->assertion;
            $this->assertion = array_key_exists(1, $args) ? $args[1] : $before;
            return $before;
        }
        $before = (int) $settings->isOn($name);
        array_key_exists(1, $args) && $settings->put($name, $this->interpreter->toString($args[1]));
        return $before;
    }

    /**
     * The host gets copies of the variables in the same shape, so that it says itself what it does not take.
     *
     * @param array<int, mixed> $args
     */
    private function convertVariables(array &$args, bool $isStrict): string|false
    {
        $given = [$args[0], $args[1]];
        $made = [];
        for ($index = 2; $index < count($args); $index++) {
            $isRound = false;
            $given[$index] = self::copyShape($args[$index], [], $isRound, $made);
            if ($isRound) {
                $this->interpreter->warn('mb_convert_variables(): Cannot handle recursive references');
                return false;
            }
        }
        $texts = [];
        foreach ($given as $index => $_) {
            $texts[$index] = &$given[$index];
        }
        try {
            return $this->interpreter->limitMemory($args, static fn () => $isStrict ? mb_convert_variables(...$texts) : Weak::call('mb_convert_variables', $texts));
        } finally {
            for ($index = 2; $index < count($args); $index++) {
                $args[$index] = self::takeTexts($args[$index], $given[$index]);
            }
        }
    }

    /**
     * @param array<int|string, true> $outer the objects and the arrays by reference that it is in
     * @param array<int, object> $made the copy of each object, for one that comes twice is converted twice
     */
    private static function copyShape(mixed $value, array $outer, bool &$isRound, array &$made): mixed
    {
        if (!$value instanceof Obj && !is_array($value)) {
            return $value;
        }
        if ($value instanceof Obj) {
            $isRound = $isRound || isset($outer[spl_object_id($value)]);
            $outer[spl_object_id($value)] = true;
        }
        $items = $value instanceof Obj ? $value->props : $value;
        $copies = [];
        foreach ($isRound ? [] : $items as $key => $item) {
            $id = is_array($item) ? \ReflectionReference::fromArrayElement($items, $key)?->getId() : null;
            $isRound = $isRound || ($id !== null && isset($outer[$id]));
            $copies[$key] = $isRound ? null : self::copyShape($item, $id === null ? $outer : $outer + [$id => true], $isRound, $made);
        }
        return $value instanceof Obj ? $made[spl_object_id($value)] ??= (object) $copies : $copies;
    }

    /** The value with the texts of its copy. As in PHP, a text in it that was a reference is one no more. */
    private static function takeTexts(mixed $value, mixed $copy): mixed
    {
        if ($value instanceof Obj) {
            $value->props = self::takeTexts($value->props, (array) $copy);
            return $value;
        }
        if (!is_array($value)) {
            return is_string($value) ? $copy : $value;
        }
        $items = [];
        foreach ($value as $key => $item) {
            if (is_array($item) && \ReflectionReference::fromArrayElement($value, $key) !== null) {
                $items[$key] = &$value[$key];
            }
            $items[$key] = self::takeTexts($item, $copy[$key]);
        }
        return $items;
    }

    /** The class that class_implements() and its like are asked about. */
    private function needNamed(string $function, string $name, bool $loads): ?ClassDef
    {
        if (!$this->interpreter->isCommandLine) {
            return $this->interpreter->need($name);
        }
        $class = $loads ? null : $this->interpreter->program->find($name);
        try {
            $class ??= $loads ? $this->interpreter->findClass($name) : null;
        } catch (Thrown $thrown) {
            $this->interpreter->warn("{$function}(): Class {$name} does not exist and could not be loaded");
            throw $thrown;
        }
        if ($class === null) {
            $this->interpreter->warn("{$function}(): Class {$name} does not exist" . ($loads ? ' and could not be loaded' : ''));
        }
        return $class;
    }

    private static function isSameCallable(Lambda $one, Lambda $other): bool
    {
        if ($one->magic !== null) {
            return $one->magic === $other->magic && $one->object === $other->object && $one->function->name === $other->function->name;
        }
        return $one === $other || (!$one->function->node instanceof \PhpParser\Node\Expr && $one->function === $other->function && $one->object === $other->object);
    }

    private function needCommandLine(string $name): void
    {
        if (!$this->interpreter->isCommandLine && !$this->interpreter->program->isWhole) {
            throw $this->interpreter->unsupported("{$name}() is not supported");
        }
    }

    private function endBuffer(string $name): mixed
    {
        $interpreter = $this->interpreter;
        if ($interpreter->buffers === []) {
            if ($name !== 'ob_get_clean') {
                $what = in_array($name, ['ob_flush', 'ob_end_flush', 'ob_get_flush'], true) ? ($name === 'ob_flush' ? 'flush' : 'delete and flush') : 'delete';
                $interpreter->warn("{$name}(): Failed to {$what} buffer. No buffer to " . ($what === 'delete' ? 'delete' : ($what === 'flush' ? 'flush' : 'delete or flush')), E_NOTICE);
            }
            return false;
        }
        [$before, $callback] = array_pop($interpreter->buffers);
        $text = $interpreter->output;
        $isKept = str_ends_with($name, 'flush');
        if ($callback !== null) {
            if ($name === 'ob_clean' || $name === 'ob_flush') {
                throw $interpreter->unsupported("{$name}() of a buffer with a callback is not modelled");
            }
            $result = $interpreter->callValue($callback, [$text, PHP_OUTPUT_HANDLER_START | PHP_OUTPUT_HANDLER_FINAL | ($isKept ? 0 : PHP_OUTPUT_HANDLER_CLEAN)]);
            $shown = $result === false ? $text : $interpreter->toString($result);
        }
        $interpreter->output = $before . ($isKept ? $shown ?? $text : '');
        if ($name === 'ob_clean' || $name === 'ob_flush') {
            $interpreter->buffers[] = [$interpreter->output, $callback];
            $interpreter->output = '';
        }
        return str_starts_with($name, 'ob_get_') ? $text : true;
    }

    /** The callable that a function of PHP was given, or PHP's error about it. */
    private function needCallable(string $name, mixed $value, int $position, string $parameter = 'callback', bool $orNull = false): Lambda
    {
        return $this->interpreter->toLambda($value, $why) ?? $this->interpreter->refuseMissing($value) ?? throw $this->interpreter->error('TypeError', "{$name}(): Argument #{$position}" . ($parameter === '' ? '' : " (\${$parameter})") . ' must be a valid callback' . ($orNull ? ' or null' : '') . ", {$why}");
    }

    /** @param list<array<string, mixed>> $trace */
    private static function hasMethods(array $trace): bool
    {
        return array_filter($trace, static fn (array $call) => ($call['type'] ?? '') === '->' && !isset($call['object'])) !== [];
    }

    /** What is_callable() says that a value calls, whether that can be called or not. */
    private function nameCallable(mixed $value): string
    {
        if (is_array($value)) {
            [$target, $method] = count($value) === 2 ? [$value[0] ?? null, $value[1] ?? null] : [null, null];
            return is_string($method) && (is_string($target) || $target instanceof Obj) ? ($target instanceof Obj ? $target->class : $target) . "::{$method}" : 'Array';
        }
        if ($value instanceof Lambda) {
            if (PHP_VERSION_ID < 80500 && $this->interpreter->isCommandLine) {
                return 'Closure::__invoke';
            }
            $function = $value->function;
            return $value->native ?? ($value->invokes !== null ? 'Closure::__invoke' : ($value->isMade() && ($function->class ?? $value->magic) !== null ? "{$this->interpreter->showClass(($value->magic ?? $function->class)->name)}::{$function->name}" : $function->name));
        }
        return $value instanceof Obj ? $this->interpreter->showClass($value->class) . '::__invoke' : (string) $value;
    }

    private function escape(string $text): string
    {
        return preg_replace_callback('/[\x00-\x1f\\\\\x7f-\xff]/', static fn (array $match) => match ($match[0]) {
            "\n" => '\n', "\r" => '\r', "\t" => '\t', "\f" => '\f', "\v" => '\v', "\\" => '\\\\', "\e" => '\e',
            default => sprintf('\x%02X', ord($match[0])),
        }, $text) ?? $text;
    }

    /**
     * Arguments kept in an array, in their order: the numbers of the keys do not matter.
     *
     * @param array<int|string, mixed> $given
     * @return array<int|string, mixed>
     */
    public function order(array $given): array
    {
        if (array_is_list($given)) {
            return $given;
        }
        $args = [];
        foreach (array_keys($given) as $key) {
            if (is_int($key) && is_string(array_key_last($args))) {
                throw $this->interpreter->error('Error', 'Cannot use positional argument after named argument');
            }
            $to = is_string($key) ? $key : count($args);
            if (\ReflectionReference::fromArrayElement($given, $key) !== null) {
                $args[$to] = &$given[$key];
            } else {
                $args[$to] = $given[$key];
            }
        }
        return $args;
    }

    /** What an error says of a value that is not the name of a class. */
    private static function describeName(mixed $value): string
    {
        return is_string($value) && PHP_VERSION_ID >= 80600 ? "\"{$value}\"" : Types::nameOf($value);
    }

    /** @param array<mixed> $trace as Exception::getTraceAsString() writes it */
    public function describeTrace(array $trace): string
    {
        $text = '';
        $number = 0;
        $most = $this->interpreter->isCommandLine ? (int) $this->interpreter->settings()->get('zend.exception_string_param_max_len') : 15;
        foreach ($trace as $index => $call) {
            if (!is_array($call)) {
                $this->interpreter->warn("Expected array for frame {$index}");
                continue;
            }
            $file = array_key_exists('file', $call) ? '[unknown file]: ' : '[internal function]: ';
            if (is_string($call['file'] ?? null)) {
                is_int($call['line'] ?? null) || $this->interpreter->warn('Line is not an int');
                $file = "{$call['file']}(" . (is_int($call['line'] ?? null) ? $call['line'] : 0) . '): ';
            } elseif (array_key_exists('file', $call)) {
                $this->interpreter->warn('File name is not a string');
            }
            $parts = [];
            foreach (['class', 'type', 'function'] as $part) {
                if (array_key_exists($part, $call) && !is_string($call[$part])) {
                    $this->interpreter->warn("Value for {$part} is not a string");
                }
                $parts[$part] = !array_key_exists($part, $call) ? '' : (is_string($call[$part]) ? ($part === 'class' ? $this->interpreter->showClass($call[$part]) : $call[$part]) : '[unknown]');
            }
            if (array_key_exists('args', $call) && !is_array($call['args'])) {
                $this->interpreter->warn('args element is not an array');
                $call['args'] = [];
            }
            $args = array_map(fn (mixed $value) => match (true) {
                $value === null => 'NULL',
                is_bool($value) => $value ? 'true' : 'false',
                is_string($value) => "'" . $this->escape(substr($value, 0, $most)) . (strlen($value) > $most ? "...'" : "'"),
                is_array($value) => 'Array',
                $value instanceof Obj && $this->interpreter->classOf($value)->isEnum() => "{$value->class}::{$value->props['name']}",
                $value instanceof Obj => 'Object(' . $this->interpreter->showClass($value->class) . ')',
                is_float($value) => ($text = Dumper::writeFloat($value)) . (preg_match('/^-?\d+$/', $text) === 1 ? '.0' : ''),
                default => $this->interpreter->toString($value),
            }, $call['args'] ?? []);
            foreach ($args as $name => $arg) {
                $args[$name] = is_string($name) ? "{$name}: {$arg}" : $arg;
            }
            $text .= "#{$number} {$file}{$parts['class']}{$parts['type']}{$parts['function']}(" . implode(', ', $args) . ")\n";
            $number++;
        }
        return "{$text}#{$number} {main}";
    }

    /** @return array<int|string, mixed> the properties by the names that (array) gives */
    private function mangled(Obj $object): array
    {
        $values = [];
        $isFixed = $this->interpreter->isInstance($object, 'SplFixedArray');
        foreach ($this->interpreter->listMembers($this->interpreter->peek($object)) as $key => $member) {
            if (count($member) === 1 && !($isFixed && is_int($key))) {
                $values[$key] = $member[0];
            }
        }
        return $values;
    }

    /** @return list<mixed> what func_get_args() gives: the current values of the parameters, then the other arguments */
    public function arguments(?Scope $scope, bool $withNames = false): array
    {
        $given = $scope->args ?? [];
        $values = [];
        foreach ($scope->function->params ?? [] as $index => $param) {
            $name = $param->var instanceof \PhpParser\Node\Expr\Variable && is_string($param->var->name) ? $param->var->name : '';
            if ($param->variadic) {
                break;
            }
            $isLast = !array_key_exists($index, $given) && array_diff_key($given, $values, [$name => 0]) === [] && !array_key_exists($name, $given);
            if ($isLast) {
                return $values;
            }
            $values[] = $scope->vars[$name] ?? $given[$name] ?? null;
            unset($given[$name]);
        }
        foreach ($given as $key => $value) {
            if (is_int($key) && $key >= count($values)) {
                $values[] = $value;
            } elseif ($withNames && is_string($key)) {
                $values[$key] = $value;
            }
        }
        return $values;
    }

    /**
     * What a trace shows of the arguments of a function of PHP.
     *
     * @param array<int|string, mixed> $args
     * @return array<int|string, mixed>
     */
    public function showArguments(string $name, array $args): array
    {
        $args = array_map(static fn (mixed $value) => $value, $args); // values, and no references
        $function = self::reflect($name);
        if ($function === null) {
            return array_values($args);
        }
        $parameters = $function->getParameters();
        if (!array_is_list($args)) {
            $placed = str_starts_with($name, 'call_user_func') ? $args : $this->position($name, $args);
            $names = array_map(static fn (\ReflectionParameter $parameter) => $parameter->getName(), $parameters);
            $args = $placed + array_filter($args, static fn (int|string $key) => is_string($key) && !in_array($key, $names, true), ARRAY_FILTER_USE_KEY);
        }
        foreach ($parameters as $index => $parameter) {
            if (array_key_exists($index, $args) && $parameter->getAttributes(\SensitiveParameter::class) !== []) {
                $args[$index] = $this->interpreter->make($this->interpreter->need('SensitiveParameterValue'), ['value' => $args[$index]]);
            }
        }
        return $args;
    }

    /**
     * Named arguments of a function by position.
     *
     * @param array<int|string, mixed> $args
     * @return array<int, mixed>
     */
    private function position(string $name, array $args): array
    {
        if (($function = self::reflect($name)) === null) {
            return $args;
        }
        if (str_starts_with($name, 'call_user_func')) {
            $first = ['callback', 'args'];
            foreach ($name === 'call_user_func' ? ['callback'] : $first as $index => $parameter) {
                if (array_key_exists($parameter, $args)) {
                    $args = [$index => $args[$parameter]] + $args;
                    unset($args[$parameter]);
                }
            }
            return $args;
        }
        $result = [];
        foreach ($function->getParameters() as $index => $parameter) {
            if (array_key_exists($index, $args)) {
                $result[$index] = &$args[$index];
            } elseif (array_key_exists($parameter->getName(), $args)) {
                $result[$index] = &$args[$parameter->getName()];
            } elseif ($parameter->isDefaultValueAvailable()) {
                $result[$index] = $parameter->getDefaultValue();
            }
        }
        return $result;
    }

    private function now(): int
    {
        return $this->interpreter->isCommandLine ? time() : $this->interpreter->ask('now', []);
    }

    private function hasObjects(mixed $value, int $depth = 0): bool
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                // One that is in itself goes on for ever: what works for objects does for it too.
                if ($item instanceof Obj || (is_array($item) && ($depth > 200 || $this->hasObjects($item, $depth + 1)))) {
                    return true;
                }
            }
        }
        return $value instanceof Obj;
    }

    /** @return \Generator<string, mixed> each by reference, for what is one stays one */
    private function &visible(Obj $object): \Generator
    {
        $scope = $this->interpreter->current?->class;
        $object = $this->interpreter->realize($object);
        if (HostObjects::isShownFirst($object)) {
            foreach ($this->visibleInHost($object) as $name => &$shown) {
                yield $name => $shown;
            }
            unset($shown);
        }
        foreach ($this->interpreter->listSlots($object) as $key => $def) {
            if ($def !== null && !$this->interpreter->isVisible($def, $scope)) {
                continue;
            }
            if (isset($def->hooks['get'])) {
                $value = $this->interpreter->getProperty($object, $def->name, $this->interpreter->current);
                yield $def->name => $value;
                unset($value);
            } elseif (array_key_exists($key, $object->props)) {
                $name = $def->name ?? Interpreter::plainKey($key);
                if ($def === null && $scope !== null && $this->interpreter->isCommandLine && ($this->interpreter->locate($this->interpreter->classOf($object), (string) $name, $scope)[0]?->isStatic ?? true) === false) {
                    continue; // here the name is that of a private property
                }
                if ($this->interpreter->madeReferences && \ReflectionReference::fromArrayElement($object->props, $key) !== null) {
                    $value = &$object->props[$key];
                } else {
                    $value = $object->props[$key];
                }
                yield $name => $value;
                unset($value);
            }
        }
        if (!HostObjects::isShownFirst($object)) {
            foreach ($this->visibleInHost($object) as $name => &$shown) {
                yield $name => $shown;
            }
            unset($shown);
        }
    }

    /** @return \Generator<int|string, mixed> */
    private function &visibleInHost(Obj $object): \Generator
    {
        foreach ($this->interpreter->hosts?->show($object, false) ?? [] as $name => $shown) {
            $value = $shown;
            yield $name => $value;
            unset($value); // each one is a reference of its own
        }
    }

    /** A value for json_encode(), or with $asArray the arrays it would decode to. */
    public function toJson(mixed $value, bool $asArray = false): mixed
    {
        if (is_array($value)) {
            return array_map(fn (mixed $item) => $this->toJson($item, $asArray), $value);
        }
        if (!$value instanceof Obj) {
            return $value;
        }
        $class = $this->interpreter->classOf($value);
        if ($class->isA('JsonSerializable')) {
            return $this->toJson($this->interpreter->callMethod($value, 'jsonSerialize'), $asArray);
        }
        if ($class->isEnum()) {
            return $value->props['value'] ?? ($this->interpreter->isCommandLine ? \Random\IntervalBoundary::ClosedOpen : throw $this->interpreter->error('JsonException', 'Non-backed enums have no default serialization'));
        }
        if ($class->isA('ArrayObject') || $class->isA('ArrayIterator')) {
            return (object) $this->toJson(array_filter($this->interpreter->callMethod($value, 'cast_'), static fn (int|string $key) => $key === '' || "{$key}"[0] !== "\0", ARRAY_FILTER_USE_KEY), $asArray);
        }
        if ($this->interpreter->isCommandLine && isset($this->written[spl_object_id($value)])) {
            return $this->written[spl_object_id($value)]; // the host sees that it holds itself
        }
        if ($this->interpreter->isXml($value)) {
            $public = $this->toJson($this->interpreter->callMethod($value, 'dump_'), $asArray);
            return $asArray ? $public : (object) $public;
        }
        $value = $this->interpreter->realize($value);
        $public = [];
        $made = $this->written[spl_object_id($value)] = new \stdClass();
        foreach ($this->interpreter->listSlots($value) as $key => $def) {
            if (($def->visibility ?? 'public') === 'public' && (isset($def->hooks['get']) || array_key_exists($key, $value->props))) {
                $public[$def->name ?? Interpreter::plainKey($key)] = $this->toJson(isset($def->hooks['get']) ? $this->interpreter->getProperty($value, $def->name, null) : $value->props[$key], $asArray);
            }
        }
        if (($shown = $class->getMethod('dump_')) !== null && basename($shown->file) === 'dates.php') {
            // What PHP shows of its dates is not in properties.
            $public += array_map(fn (mixed $item) => $this->toJson($item, $asArray), $this->interpreter->callMethod($value, 'dump_'));
        }
        if ($this->interpreter->hosts !== null) {
            $public += array_map(fn (mixed $item) => $this->toJson($item, $asArray), $this->interpreter->hosts->show($value));
        }
        unset($this->written[spl_object_id($value)]);
        if ($asArray) {
            return $public;
        }
        foreach ($public as $name => $item) {
            $made->{$name} = $item;
        }
        return $made;
    }

    /** @var \WeakMap<Obj, \WeakReference<HostJson>>|null what stands for an object while json_encode() writes it, by which the host sees that it holds itself */
    private ?\WeakMap $shownAsJson = null;

    /** @param array<int, mixed> $args */
    private function writeJson(array $args): string|false
    {
        $args[0] = $this->forJson($args[0]);
        return $this->interpreter->limitMemory([], static fn () => json_encode($args[0], $args[1] ?? 0, $args[2] ?? 512));
    }

    private function forJson(mixed $value): mixed
    {
        if (!$value instanceof Obj) {
            return is_array($value) && $this->holdsObjects($value) ? array_map($this->forJson(...), $value) : $value;
        }
        $this->shownAsJson ??= new \WeakMap();
        $shown = ($this->shownAsJson[$value] ?? null)?->get();
        if ($shown === null) {
            $shown = new HostJson($value, fn (Obj $object) => $this->interpreter->withoutLimit(fn () => $this->showAsJson($object)));
            $this->shownAsJson[$value] = \WeakReference::create($shown);
        }
        return $shown;
    }

    /** @param array<string, true> $outer the arrays by reference that it is in */
    private function holdsObjects(array $items, array $outer = []): bool
    {
        $holds = $isEndless = false;
        foreach ($items as $key => $item) {
            if ($item instanceof Obj) {
                $holds = true;
            } elseif (is_array($item)) {
                $id = \ReflectionReference::fromArrayElement($items, $key)?->getId();
                if ($id !== null && isset($outer[$id])) {
                    $isEndless = true;
                } elseif ($this->holdsObjects($item, $id === null ? $outer : $outer + [$id => true])) {
                    $holds = true;
                }
            }
        }
        if ($holds && $isEndless) {
            throw $this->interpreter->unsupported('An array that holds itself and objects is not modelled in json_encode()');
        }
        return $holds;
    }

    /** What json_encode() writes for an object: a value, or an object of the host with what can be seen in it. */
    private function showAsJson(Obj $object): mixed
    {
        $class = $this->interpreter->classOf($object);
        if ($class->isA('JsonSerializable')) {
            $value = $this->interpreter->callMethod($object, 'jsonSerialize');
            if ($value !== $object) {
                return $this->forJson($value);
            }
        }
        if ($class->isEnum()) {
            return $object->props['value'] ?? \Random\IntervalBoundary::ClosedOpen; // the host says that it has no value
        }
        if ($this->interpreter->isXml($object)) {
            return (object) array_map($this->forJson(...), $this->interpreter->callMethod($object, 'dump_'));
        }
        $shown = $class->isA('ArrayObject') || $class->isA('ArrayIterator') ? $this->interpreter->callMethod($object, 'all_') : null;
        if ($shown === null) {
            $object = $this->interpreter->realize($object);
            $shown = [];
            foreach ($this->interpreter->listSlots($object) as $key => $def) {
                if (($def->visibility ?? 'public') === 'public' && (isset($def->hooks['get']) || array_key_exists($key, $object->props))) {
                    $shown[$def->name ?? Interpreter::plainKey($key)] = isset($def->hooks['get']) ? $this->interpreter->getProperty($object, $def->name, null) : $object->props[$key];
                }
            }
            $shown = HostObjects::join($object, $shown, $this->interpreter->hosts?->show($object) ?? []);
        }
        return (object) array_map($this->forJson(...), $shown);
    }

    /** Arguments of an operation: what is shared holds no objects. */
    private function toPlain(mixed $value): mixed
    {
        if ($value instanceof Obj) {
            $class = $this->interpreter->classOf($value);
            if ($class->isEnum()) {
                return $value->props['value'] ?? $value->props['name'];
            }
            if ($class->isA('DateTimeInterface')) {
                return $this->toDate($value)->format('Y-m-d H:i:s');
            }
            if ($class->getMethod('__toString') !== null) {
                return $this->interpreter->toString($value);
            }
            throw $this->interpreter->unsupported("An object of class {$value->class} cannot be stored in the model");
        }
        return is_array($value) ? array_map($this->toPlain(...), $value) : $value;
    }

    /** @param array<int|string, mixed> $parameters */
    private function parseSql(string $part, string $sql, array $parameters): mixed
    {
        try {
            return match ($part) {
                'statement' => World\Sql::parse($sql, $parameters),
                'expression' => World\Sql::parseExpression($sql, $parameters),
                'columns' => World\Sql::parseColumns($sql, $parameters),
                'order' => World\Sql::parseOrder($sql, $parameters),
                default => throw new \LogicException($part),
            };
        } catch (World\NotModelled $error) {
            throw $this->interpreter->unsupported($error->getMessage());
        } catch (World\DatabaseFailure $failure) {
            return World\Replay::give(['fail', $failure->kind, $failure->getMessage(), $failure->sqlState], $this->interpreter);
        }
    }

    /**
     * An object as plain arrays, as a queue or cache keeps it.
     *
     * @param Lambda|null $replace gives another plain value for some objects, or null
     */
    private function toData(mixed $value, ?Lambda $replace): mixed
    {
        [$saved, $this->frozen, $this->again] = [[$this->frozen, $this->again], [], []];
        try {
            $data = $this->freeze($value, $replace);
            return $this->frozen === [] ? $data : self::number($data, $this->again);
        } finally {
            [$this->frozen, $this->again] = $saved;
        }
    }

    /**
     * Leaves a number only on the objects that are in the data more than once.
     *
     * @param array<int, true> $again
     */
    private static function number(mixed $data, array $again): mixed
    {
        if (!is_array($data)) {
            return $data;
        }
        if (isset($data['#n']) && !isset($again[$data['#n']])) {
            unset($data['#n']);
        }
        return array_map(static fn (mixed $item) => is_array($item) ? self::number($item, $again) : $item, $data);
    }

    private function freeze(mixed $value, ?Lambda $replace): mixed
    {
        if (is_array($value)) {
            return array_map(fn (mixed $item) => $this->freeze($item, $replace), $value);
        }
        if (!$value instanceof Obj) {
            return $value;
        }
        $class = $this->interpreter->classOf($value);
        if ($class->isEnum()) {
            return ['#case' => $value->props['name'], '#class' => $class->name];
        }
        $other = $replace === null ? null : $this->interpreter->callLambda($replace, [$value], true);
        if ($other !== null) {
            return ['#other' => $other];
        }
        if ($value instanceof Lambda && $this->isKeepable($value)) {
            return $this->freezeClosure($value, $replace);
        }
        if ($value instanceof Lambda || $value instanceof GeneratorObj || Program::isAnonymous($class->name)) {
            throw $this->interpreter->unsupported("A {$class->shortName} cannot be kept in a queue or cache here");
        }
        $number = $this->frozen[spl_object_id($value)][0] ?? null;
        if ($number !== null) {
            $this->again[$number] = true;
            return ['#same' => $number];
        }
        $number = count($this->frozen) + 1;
        $this->frozen[spl_object_id($value)] = [$number, $value];
        $props = $value->props;
        $method = $class->getMethod('__serialize') ?? $class->getMethod('__sleep');
        if ($method !== null) {
            $kept = $this->interpreter->call($method, [], $value, $class);
            if ($method->name === '__serialize') {
                return ['#class' => $class->name, '#n' => $number, '#data' => $this->freeze($kept, $replace)];
            }
            $props = array_intersect_key($props, array_flip($kept));
        }
        return ['#class' => $class->name, '#n' => $number, '#props' => array_map(fn (mixed $item) => $this->freeze($item, $replace), $props)];
    }

    /** Whether a closure is one that is written in a file, which can be found there again. */
    private function isKeepable(Lambda $lambda): bool
    {
        return $lambda->native === null && ($lambda->function->node instanceof \PhpParser\Node\Expr\Closure || $lambda->function->node instanceof \PhpParser\Node\Expr\ArrowFunction);
    }

    /** The names of the variables a closure takes from where it was made. */
    private function takenBy(Lambda $lambda): array
    {
        $node = $lambda->function->node;
        if ($node instanceof \PhpParser\Node\Expr\Closure) {
            foreach ($node->uses as $use) {
                if ($use->byRef) {
                    throw $this->interpreter->unsupported('A closure that uses a variable by reference (use (&$x)) cannot be kept in a queue or cache here');
                }
            }
            return array_map(static fn (\PhpParser\Node\ClosureUse $use) => is_string($use->var->name) ? $use->var->name : '', $node->uses);
        }
        $names = [];
        foreach ((new \PhpParser\NodeFinder())->findInstanceOf([$node->expr], \PhpParser\Node\Expr\Variable::class) as $variable) {
            $names[] = is_string($variable->name) ? $variable->name : '';
        }
        return $names;
    }

    /** A closure as data: where it is written, and what it holds. It is found in its file again by its place there. */
    private function freezeClosure(Lambda $lambda, ?Lambda $replace): array
    {
        $taken = $this->takenBy($lambda);
        $bound = [];
        foreach ($lambda->bound as $name => $value) {
            if (in_array($name, $taken, true)) {
                $bound[$name] = $this->freeze($value, $replace);
            }
        }
        return ['#closure' => [$lambda->function->file, $lambda->function->node->getStartFilePos(), $bound, $lambda->object === null ? null : $this->freeze($lambda->object, $replace), $lambda->scope?->name, $lambda->static]];
    }

    /** @var array<string, array<int, \PhpParser\Node\Expr\Closure|\PhpParser\Node\Expr\ArrowFunction>> the closures of a file, by their place in it */
    private array $closures = [];

    /** @param array{string, int, array<string, mixed>, mixed, ?string, ?string} $data */
    private function thawClosure(array $data, ?Lambda $replace): Lambda
    {
        [$file, $at, $bound, $object, $scope, $static] = $data;
        [$statements, $isStrict] = $this->interpreter->program->getIncluded($file);
        if (!isset($this->closures[$file])) {
            $this->closures[$file] = [];
            foreach ((new \PhpParser\NodeFinder())->find($statements, static fn (\PhpParser\Node $node) => $node instanceof \PhpParser\Node\Expr\Closure || $node instanceof \PhpParser\Node\Expr\ArrowFunction) as $node) {
                $this->closures[$file][$node->getStartFilePos()] = $node;
            }
        }
        $node = $this->closures[$file][$at] ?? throw $this->interpreter->unsupported('A closure that was kept is no longer in its file');
        $body = $node instanceof \PhpParser\Node\Expr\Closure ? $node->stmts : [];
        $generates = $node instanceof \PhpParser\Node\Expr\Closure && Program::generates($node);
        $class = $scope === null ? null : $this->interpreter->need($scope);
        $function = new FunctionDef('{closure}', $node, $node->params, $node->returnType, $body, $file, $isStrict, $generates, $node->byRef, $class);
        return new Lambda($function, array_map(fn (mixed $item) => $this->thaw($item, $replace), $bound), $object === null ? null : $this->thaw($object, $replace), $class, $static);
    }

    private function thaw(mixed $value, ?Lambda $replace): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (array_key_exists('#other', $value)) {
            return $replace === null ? $value['#other'] : $this->interpreter->callLambda($replace, [$value['#other']], true);
        }
        if (isset($value['#closure'])) {
            return $this->thawClosure($value['#closure'], $replace);
        }
        if (isset($value['#case'])) {
            return $this->interpreter->case($this->interpreter->need($value['#class']), $value['#case']);
        }
        if (isset($value['#class'])) {
            $class = $this->interpreter->need($value['#class']);
            // __unserialize() finds the values that the properties start with.
            $object = $this->interpreter->make($class, isset($value['#data']) ? $this->interpreter->getDefaults($class) : []);
            if (isset($value['#n'])) {
                $this->thawed[$value['#n']] = $object;
            }
            if (isset($value['#data'])) {
                $data = $this->thaw($value['#data'], $replace);
                $method = $class->getMethod('__unserialize');
                if ($method !== null) {
                    $this->interpreter->call($method, [$data], $object, $class);
                } else {
                    $object->props = $data;
                }
                return $object;
            }
            foreach ($value['#props'] as $name => $item) {
                $object->props[$name] = $this->thaw($item, $replace);
            }
            $method = $class->getMethod('__wakeup');
            if ($method !== null) {
                $this->interpreter->call($method, [], $object, $class);
            }
            return $object;
        }
        if (isset($value['#same'])) {
            return $this->thawed[$value['#same']];
        }
        return array_map(fn (mixed $item) => $this->thaw($item, $replace), $value);
    }

    /** @return list<Obj> the migrations of a directory, in the order they run */
    private function migrations(string $directory): array
    {
        $program = $this->interpreter->program;
        $files = glob($program->getRoot() . "/{$directory}/*.php");
        $migrations = [];
        foreach ($files === false ? [] : $files as $file) {
            if ($program->returnsSomething(substr($file, strlen($program->getRoot()) + 1))) {
                $migration = $this->interpreter->includeFile($file);
                if ($migration instanceof Obj) {
                    $migrations[] = $migration;
                }
                continue;
            }
            foreach ($program->getClassNames($file) as $name) {
                $migrations[] = $this->interpreter->instantiate($program->findIn($file, $name), []);
            }
        }
        return $migrations;
    }

    public function toDate(Obj $date): \DateTimeImmutable
    {
        return $date->host instanceof \DateTimeInterface ? \DateTimeImmutable::createFromInterface($date->host) : self::readDate($date->props['iso_']);
    }

    /**
     * Works on dates kept as text: `2026-01-31T10:00:00.000000+00:00`.
     *
     * @param list<mixed> $args
     */
    /** A date as text, with the name of its time zone when that is not UTC: an offset does not say when the clock changes. */
    private function writeDate(\DateTimeInterface $at): string
    {
        $text = $at->format('Y-m-d\TH:i:s.uP');
        if (strlen($at->format('Y')) > 4 && $at->format('Y')[0] !== '-') {
            throw $this->interpreter->unsupported('A date after the year 9999 is not supported');
        }
        $zone = $at->getTimezone()->getName();
        if ($at->getOffset() % 60 !== 0) {
            // Such as that of a city before there were time zones: P has no seconds.
            $text = \DateTimeImmutable::createFromInterface($at)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.uP');
        }
        return $zone === 'UTC' || ($zone !== '+00:00' && str_ends_with($text, $zone)) ? $text : "{$text}|{$zone}";
    }

    /** What strtok() has not given yet. */
    private ?string $cut = null;

    /** A number that is another one each time and in each process, and the same one in each run. */
    /** @param array<int|string, mixed> $args */
    private function drawSome(string $name, array &$args): mixed
    {
        if ($name === 'lcg_value') {
            return 0.99;
        }
        if ($name === 'array_rand') {
            $keys = array_keys($args[0]);
            $chosen = [];
            for ($count = $args[1] ?? 1; count($chosen) < $count;) {
                $chosen[$this->draw(0, count($keys) - 1)] = true;
            }
            ksort($chosen);
            $chosen = array_map(static fn (int $index) => $keys[$index], array_keys($chosen));
            return $count === 1 ? $chosen[0] : $chosen;
        }
        $list = $name === 'shuffle' ? array_values($args[0]) : str_split($args[0]);
        for ($index = count($list) - 1; $index > 0; $index--) {
            $other = $this->draw(0, $index);
            [$list[$index], $list[$other]] = [$list[$other], $list[$index]];
        }
        if ($name === 'str_shuffle') {
            return implode('', $list);
        }
        $args[0] = $list;
        return true;
    }

    private function draw(int $least, int $most): int
    {
        $number = unpack('J', substr(md5("{$this->seed}/" . ++$this->tokens, true), 0, 8))[1] & PHP_INT_MAX;
        return $most - $least + 1 <= 0 || is_float($most - $least + 1) ? $number : $least + $number % ($most - $least + 1);
    }

    /** What DateTime::getLastErrors() gives. */
    private array|false $dateErrors = false;

    /** Runs what the host does in its own time zone in that of the program. */
    private function inTimezone(\Closure $do): mixed
    {
        $host = date_default_timezone_get();
        date_default_timezone_set($this->interpreter->timezone);
        try {
            return $do();
        } finally {
            date_default_timezone_set($host);
        }
    }

    /** @return array<string, int|float|bool> */
    private function intervalParts(\DateInterval $interval): array
    {
        return ['y' => $interval->y, 'm' => $interval->m, 'd' => $interval->d, 'h' => $interval->h, 'i' => $interval->i, 's' => $interval->s, 'f' => $interval->f, 'invert' => $interval->invert, 'days' => $interval->days];
    }

    private static function readDate(string $text): \DateTimeImmutable
    {
        [$moment, $zone] = explode('|', $text) + [1 => str_ends_with($text, '+00:00') ? 'UTC' : null];
        $at = new \DateTimeImmutable($moment);
        return $zone === null ? $at : $at->setTimezone(new \DateTimeZone($zone));
    }

    private function date(string $operation, string $iso, array $args, ?int $base = null): mixed
    {
        $now = fn () => (new \DateTimeImmutable('@' . ($base ?? $this->now())))->setTimezone(new \DateTimeZone($this->interpreter->timezone));
        try {
            if ($operation === 'last_errors') {
                return $this->dateErrors;
            }
            if (str_starts_with($operation, 'zone')) {
                return match ($operation) {
                    'zone' => (new \DateTimeZone($args[0]))->getName(),
                    'zone_type' => ((array) new \DateTimeZone($args[0]))['timezone_type'],
                    'zone_offset' => (new \DateTimeZone($args[0]))->getOffset(self::readDate($iso)),
                    'zone_transitions' => (new \DateTimeZone($args[0]))->getTransitions($args[1], $args[2]),
                    'zone_location' => (new \DateTimeZone($args[0]))->getLocation(),
                    'zone_abbreviations' => \DateTimeZone::listAbbreviations(),
                    'zone_names' => \DateTimeZone::listIdentifiers($args[0], $args[1]),
                };
            }
            if ($operation === 'interval_from_string') {
                $interval = \DateInterval::createFromDateString($args[0]);
                return $interval === false ? false : $this->intervalParts($interval);
            }
            if ($operation === 'parse') {
                $text = trim((string) $args[0]);
                $this->dateErrors = false;
                $zone = new \DateTimeZone($args[1] ?? $this->interpreter->timezone);
                if (in_array(strtolower($text), ['', 'now'], true)) {
                    return $this->writeDate($now()->setTimezone($zone));
                }
                $parsed = date_parse($text);
                $this->dateErrors = $parsed['warning_count'] + $parsed['error_count'] === 0 ? false : array_intersect_key($parsed, ['warning_count' => 0, 'warnings' => 0, 'error_count' => 0, 'errors' => 0]);
                if ($parsed['error_count'] > 0) {
                    return $base === null ? $this->writeDate(new \DateTimeImmutable($text)) : false;
                }
                if (preg_match('/^@-?\d+$/', $text) === 1) {
                    return $this->writeDate(new \DateTimeImmutable($text));
                }
                // What the text leaves out comes from the model's clock.
                $isAbsolute = $parsed['year'] !== false && $parsed['month'] !== false && $parsed['day'] !== false;
                if (!$isAbsolute) {
                    // "UTC" and "10:00 +02:00" have a zone, and "26 November" is that day at midnight.
                    $clock = $now()->setTimezone($zone);
                    if ($parsed['is_localtime'] ?? false) {
                        $clock = new \DateTimeImmutable($clock->format('Y-m-d H:i:s'), (new \DateTimeImmutable($text))->getTimezone());
                    }
                    $hasDate = $parsed['year'] !== false || $parsed['month'] !== false || $parsed['day'] !== false;
                    $clock = $hasDate && $parsed['hour'] === false ? $clock->setTime(0, 0) : $clock;
                }
                $at = $isAbsolute ? new \DateTimeImmutable($text, $zone) : $clock->modify($text);
                return $at instanceof \DateTimeImmutable ? $this->writeDate($at) : false;
            }
            if ($operation === 'from_timestamp') {
                // PHP 8.4 has it; before that, this does the same for a number that has a date.
                if (is_float($args[0]) && (!is_finite($args[0]) || abs($args[0]) > 253_402_300_799)) {
                    throw $this->interpreter->unsupported('A date after the year 9999 is not supported');
                }
                $seconds = (int) $args[0];
                $micros = (int) round(($args[0] - $seconds) * 1_000_000);
                if ($micros < 0 || $micros === 1_000_000) {
                    $seconds += $micros < 0 ? -1 : 1;
                    $micros += $micros < 0 ? 1_000_000 : -1_000_000;
                }
                return $this->writeDate((new \DateTimeImmutable("@{$seconds}"))->modify("+{$micros} microseconds"));
            }
            if ($operation === 'from_format') {
                $at = \DateTimeImmutable::createFromFormat($args[0], (string) $args[1], new \DateTimeZone($args[2] ?? $this->interpreter->timezone));
                $this->dateErrors = \DateTimeImmutable::getLastErrors();
                if ($at === false) {
                    return false;
                }
                if (preg_match('/(?<!\\\\)[!|U]/', $args[0]) !== 1) {
                    // What the format leaves out comes from the model's clock.
                    $clock = $now()->setTimezone($at->getTimezone());
                    $parsed = date_parse_from_format($args[0], (string) $args[1]);
                    if (in_array(false, [$parsed['year'], $parsed['month'], $parsed['day']], true)) {
                        $day = preg_match('/(?<!\\\\)z/', $args[0]) === 1 ? [(int) $at->format('Y'), (int) $at->format('n'), (int) $at->format('j')] : [
                            $parsed['year'] === false ? (int) $clock->format('Y') : $parsed['year'],
                            $parsed['month'] === false ? (int) $clock->format('n') : $parsed['month'],
                            $parsed['day'] === false ? (int) $clock->format('j') : $parsed['day'],
                        ];
                        $at = $at->setDate(...$day);
                        if (isset($parsed['relative']['weekday'])) {
                            $time = [(int) $at->format('G'), (int) $at->format('i'), (int) $at->format('s'), (int) $at->format('u')];
                            $at = $at->modify(['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'][$parsed['relative']['weekday']])->setTime(...$time);
                        }
                    }
                    if ($parsed['hour'] === false && $parsed['minute'] === false && $parsed['second'] === false) {
                        $at = $at->setTime((int) $clock->format('G'), (int) $clock->format('i'), (int) $clock->format('s'));
                    }
                }
                return $this->writeDate($at);
            }
            $at = self::readDate($iso);
            return match ($operation) {
                'format' => $at->format($args[0]),
                'modify' => ($changed = @$at->modify($args[0])) === false ? false : $this->writeDate($changed),
                'timestamp' => $at->getTimestamp(),
                'set_timestamp' => $this->writeDate($at->setTimestamp($args[0])),
                'set_iso_date' => $this->writeDate($at->setISODate(...$args)),
                'set_microsecond' => $this->writeDate($at->setTime((int) $at->format('G'), (int) $at->format('i'), (int) $at->format('s'), $args[0])),
                'set_date' => $this->writeDate($at->setDate(...$args)),
                'set_time' => $this->writeDate($at->setTime(...$args)),
                'set_timezone' => $this->writeDate($at->setTimezone(new \DateTimeZone($args[0]))),
                'add_interval' => $this->writeDate($at->add($this->interval($args[0]))),
                'sub_interval' => $this->writeDate($at->sub($this->interval($args[0]))),
                'diff' => $this->intervalParts($at->diff(self::readDate($args[0]))),
                'parse_interval' => $this->intervalParts(new \DateInterval($args[0])),
                'format_interval' => $this->interval($args[1])->format(preg_replace('/(?<!%)((?:%%)*)%a/', '${1}' . ($args[1]['days'] === false ? '(unknown)' : $args[1]['days']), $args[0]) ?? ''),
                default => throw new \LogicException($operation),
            };
        } catch (\DateMalformedStringException|\DateMalformedIntervalStringException|\DateInvalidTimeZoneException $error) {
            if ($operation === 'parse' && $base !== null) {
                return false;
            }
            throw $this->interpreter->error((new \ReflectionClass($error))->getShortName(), $error->getMessage());
        }
    }

    /** @param array<string, mixed> $parts */
    private function interval(array $parts): \DateInterval
    {
        if (isset($parts['text'])) {
            // One made of words keeps what no number of days says, such as the next weekday.
            return \DateInterval::createFromDateString($parts['text']) ?: throw new \LogicException($parts['text']);
        }
        $interval = new \DateInterval('PT0S');
        foreach (['y', 'm', 'd', 'h', 'i', 's', 'f', 'invert'] as $part) {
            $interval->{$part} = $parts[$part] ?? 0;
        }
        return $interval;
    }

    /**
     * The parameters of a method or closure for a container to fill.
     *
     * @return list<array{name: string, class: ?string, type: ?string, hasDefault: bool, isNullable: bool, attributes: list<array{string, array<int|string, mixed>}>}>
     */
    /**
     * The classes of a directory, for a search of handlers, listeners or implementations.
     * One that needs a class without a stand-in, such as a form, is left out unless
     * it is one of those searched.
     *
     * @return list<string>
     */
    private function getUsableClasses(string $directory): array
    {
        if (isset($this->usable[$directory])) {
            return $this->usable[$directory];
        }
        $usable = [];
        $left = [];
        foreach ($this->interpreter->program->getClassesIn($directory) as $name) {
            try {
                if ($this->interpreter->program->find($name) !== null) {
                    $usable[] = $name;
                }
            } catch (\TlaPhp\Php\PhpSourceError $error) {
                if ($this->interpreter->program->isHandler($name)) {
                    throw $error;
                }
                $left[] = $error->getMessage();
            }
        }
        if ($left !== []) {
            $others = count($left) === 1 ? '' : ', and ' . (count($left) - 1) . ' more';
            $this->interpreter->notes["Not looked at when searching for handlers and listeners: {$left[0]}{$others}"] = true;
        }
        return $this->usable[$directory] = $usable;
    }

    private const string READ = '~^(TlaPhp|Doctrine|Gedmo|Illuminate|DI|Symfony\\\\Contracts|Symfony\\\\Component\\\\(Messenger|EventDispatcher|DependencyInjection|Console\\\\Attribute))\\\\~i';

    /** @return list<string> the classes of src/ and of the scenario that objects can be made of and that are of this type */
    private function getClassesOf(string $type): array
    {
        return $this->ofType[$type] ??= array_values(array_filter(array_unique([...$this->getUsableClasses('src'), ...$this->getUsableClasses('')]), function (string $name) use ($type): bool {
            $class = $this->interpreter->program->find($name);
            return $class !== null && !$class->isAbstract() && $class->isA($type);
        }));
    }

    /** @return list<string> the classes of src/ and of the scenario that have one of these attributes, on themselves or on a method */
    private function getClassesWith(string ...$attributes): array
    {
        $found = [];
        foreach ([...$this->getUsableClasses('src'), ...$this->getUsableClasses('')] as $name) {
            $class = $this->interpreter->program->find($name);
            if ($class !== null && self::hasAttribute([...$class->node->attrGroups, ...array_merge([], ...array_map(static fn (\PhpParser\Node\Stmt\ClassMethod $method): array => $method->attrGroups, $class->node->getMethods()))], ...$attributes)) {
                $found[$name] = $name;
            }
        }
        return array_values($found);
    }

    /** @param array<\PhpParser\Node\AttributeGroup> $groups */
    private static function hasAttribute(array $groups, string ...$names): bool
    {
        foreach ($groups as $group) {
            foreach ($group->attrs as $attribute) {
                if (in_array($attribute->name->toString(), $names, true)) {
                    return true;
                }
            }
        }
        return false;
    }

    private function parameterTypes(mixed $target, ?string $method): array
    {
        $function = $target instanceof Lambda ? $target->function : $this->interpreter->need($target instanceof Obj ? $target->class : $target)->getMethod((string) $method);
        $result = [];
        foreach ($function->params ?? [] as $param) {
            $type = $param->type;
            $isNullable = $type instanceof \PhpParser\Node\NullableType;
            $type = $type instanceof \PhpParser\Node\NullableType ? $type->type : $type;
            $class = $type instanceof \PhpParser\Node\Name ? $type->toString() : null;
            if ($class !== null && strtolower($class) === 'self') {
                $class = $function->class?->name;
            }
            $classes = $class === null ? [] : [$class];
            if ($type instanceof \PhpParser\Node\UnionType) {
                $classes = array_values(array_map(static fn ($one) => $one->toString(), array_filter($type->types, static fn ($one) => $one instanceof \PhpParser\Node\Name)));
            }
            $result[] = [
                'name' => $param->var instanceof \PhpParser\Node\Expr\Variable ? $param->var->name : '',
                'class' => $class,
                'classes' => $classes,
                'type' => $type === null ? null : Types::show($type),
                'hasDefault' => $param->default !== null || $param->variadic,
                'isNullable' => $isNullable,
                'attributes' => $this->readAttributes($param->attrGroups, $function?->class ?? $this->interpreter->current?->class),
            ];
        }
        return $result;
    }

    /** @return list<array{string, array<int|string, mixed>}> the attributes of a class, or of one of its methods; with the arguments of all of them, or only of those that an adapter reads */
    private function attributes(string $class, ?string $method, bool $isAll): array
    {
        $class = $this->interpreter->need($class);
        if ($method === null) {
            return $this->readAttributes($class->node->attrGroups, $class, $isAll);
        }
        $node = $class->getMethod($method)?->node;
        return $node instanceof \PhpParser\Node\Stmt\ClassMethod ? $this->readAttributes($node->attrGroups, $class, $isAll) : [];
    }

    /**
     * @param array<\PhpParser\Node\AttributeGroup> $groups
     * @return list<array{string, array<int|string, mixed>}> name and evaluated arguments; those of attributes that no adapter reads, such as rules of validation, are left out
     */
    public function readAttributes(array $groups, ?ClassDef $class, bool $isAll = false): array
    {
        $result = [];
        foreach ($groups as $group) {
            foreach ($group->attrs as $attribute) {
                $args = [];
                foreach ($isAll || preg_match(self::READ, $attribute->name->toString()) === 1 ? $attribute->args : [] as $index => $arg) {
                    $args[$arg->name?->toString() ?? $index] = $this->interpreter->evaluateConstant($arg->value, $class);
                }
                $result[] = [$attribute->name->toString(), $args];
            }
        }
        return $result;
    }

    /** @return array<string, array{type: ?string, isNullable: bool, doc: ?string, attributes: list<array{string, array<int|string, mixed>}>, hasDefault: bool}> */
    private function properties(ClassDef $class): array
    {
        $result = [];
        foreach ($class->properties as $name => $property) {
            if (!$property->isStatic) {
                $type = $property->type;
                $isNullable = $type instanceof \PhpParser\Node\NullableType;
                $type = $type instanceof \PhpParser\Node\NullableType ? $type->type : $type;
                $result[$name] = [
                    'type' => $type === null ? null : Types::show($type),
                    'isNullable' => $isNullable,
                    'doc' => $property->doc,
                    'attributes' => $this->readAttributes($property->attributes, $property->class),
                    'hasDefault' => $property->default !== null,
                    'visibility' => $property->visibility,
                ];
            }
        }
        return $result;
    }
}
