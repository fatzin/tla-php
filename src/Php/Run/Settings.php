<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/** The settings of php.ini for a program on the command line: what they are without a file, what it was started with, and what it changes. */
final class Settings
{
    /** Who may change a setting: ini_set(), or only what starts PHP. */
    private const int BY_PROGRAM = 1;
    /** What each extension has: its name, who may change it, and its value, `-` for an empty text and nothing for none. */
    private const array TABLE = [
        'core' => <<<'INI'
            allow_url_fopen 4 1
            allow_url_include 4 0
            arg_separator.input 6 &
            arg_separator.output 7 &
            auto_append_file 6
            auto_globals_jit 6 1
            auto_prepend_file 6
            browscap 4
            default_charset 7 UTF-8
            default_mimetype 7 text/html
            disable_functions 4 -
            display_errors 7 1
            display_startup_errors 7 1
            doc_root 4
            docref_ext 7 -
            docref_root 7 -
            enable_dl 4 1
            enable_post_data_reading 6 1
            error_append_string 7
            error_log 7
            error_log_mode 7 0644
            error_prepend_string 7
            error_reporting 7
            expose_php 4 1
            extension_dir 4 /usr/lib/php/modules
            fatal_error_backtraces 7 1
            fiber.stack_size 7
            file_uploads 4 1
            hard_timeout 4 2
            highlight.comment 7 #FF8000
            highlight.default 7 #0000BB
            highlight.html 7 #000000
            highlight.keyword 7 #007700
            highlight.string 7 #DD0000
            html_errors 7 0
            ignore_repeated_errors 7 0
            ignore_repeated_source 7 0
            ignore_user_abort 7 0
            implicit_flush 7 1
            include_path 7 .:/usr/share/php
            input_encoding 7
            internal_encoding 7
            log_errors 7 0
            mail.add_x_header 6 0
            mail.cr_lf_mode 6 crlf
            mail.force_extra_parameters 6
            mail.log 6
            mail.mixed_lf_and_crlf 6 0
            max_execution_time 7 0
            max_file_uploads 6 20
            max_input_nesting_level 6 64
            max_input_time 6 -1
            max_input_vars 6 1000
            max_memory_limit 4 -1
            max_multipart_body_parts 6 -1
            memory_hard_limit_percent 7
            memory_limit 7 128M
            open_basedir 7
            output_buffering 6 0
            output_encoding 7
            output_handler 6
            post_max_size 6 8M
            precision 7 14
            realpath_cache_size 4 4096K
            realpath_cache_ttl 4 120
            register_argc_argv 6 0
            report_memleaks 7 1
            report_zend_debug 7 0
            request_order 6
            sendmail_from 7
            sendmail_path 4 /usr/sbin/sendmail -t -i
            serialize_precision 7 -1
            short_open_tag 6 1
            SMTP 7 localhost
            smtp_port 7 25
            sys_temp_dir 4
            syslog.facility 4 LOG_USER
            syslog.filter 7 no-ctrl
            syslog.ident 4 php
            unserialize_callback_func 7
            upload_max_filesize 6 2M
            upload_tmp_dir 4
            user_dir 4
            user_ini.cache_ttl 4 300
            user_ini.filename 4 .user.ini
            variables_order 6 EGPCS
            xmlrpc_error_number 7 0
            xmlrpc_errors 4 0
            zend.assertions 7 1
            zend.detect_unicode 7 1
            zend.enable_gc 7 1
            zend.exception_ignore_args 7 0
            zend.exception_string_param_max_len 7 15
            zend.max_allowed_stack_size 4 0
            zend.multibyte 2 0
            zend.reserved_stack_size 4 0
            zend.script_encoding 7
            zend.signal_check 4 0
            INI,
        'date' => <<<'INI'
            date.default_latitude 7 31.7667
            date.default_longitude 7 35.2333
            date.sunrise_zenith 7 90.833333
            date.sunset_zenith 7 90.833333
            date.timezone 7 UTC
            INI,
        'pcre' => <<<'INI'
            pcre.backtrack_limit 7 1000000
            pcre.jit 7 1
            pcre.recursion_limit 7 100000
            INI,
        'filter' => <<<'INI'
            filter.default 6 unsafe_raw
            filter.default_flags 6
            INI,
        'mbstring' => <<<'INI'
            mbstring.detect_order 7
            mbstring.encoding_translation 6 0
            mbstring.http_input 7
            mbstring.http_output 7
            mbstring.http_output_conv_mimetypes 7 ^(text/|application/xhtml\+xml)
            mbstring.internal_encoding 7
            mbstring.language 7 neutral
            mbstring.regex_retry_limit 7 1000000
            mbstring.regex_stack_limit 7 100000
            mbstring.strict_detection 7 0
            mbstring.substitute_character 7
            INI,
        'bcmath' => <<<'INI'
            bcmath.scale 7 0
            INI,
        'session' => <<<'INI'
            session.auto_start 2 0
            session.cache_expire 7 180
            session.cache_limiter 7 nocache
            session.cookie_domain 7 -
            session.cookie_httponly 7 0
            session.cookie_lifetime 7 0
            session.cookie_partitioned 7 0
            session.cookie_path 7 /
            session.cookie_samesite 7 -
            session.cookie_secure 7 0
            session.gc_divisor 7 100
            session.gc_maxlifetime 7 1440
            session.gc_probability 7 1
            session.lazy_write 7 1
            session.name 7 PHPSESSID
            session.referer_check 7 -
            session.save_handler 7 files
            session.save_path 7 -
            session.serialize_handler 7 php
            session.sid_bits_per_character 7 4
            session.sid_length 7 32
            session.upload_progress.cleanup 2 1
            session.upload_progress.enabled 2 0
            session.upload_progress.freq 2 1%
            session.upload_progress.min_freq 2 1
            session.upload_progress.name 2 PHP_SESSION_UPLOAD_PROGRESS
            session.upload_progress.prefix 2 upload_progress_
            session.use_cookies 7 1
            session.use_only_cookies 7 1
            session.use_strict_mode 7 0
            session.use_trans_sid 7 0
            INI,
        'standard' => <<<'INI'
            assert.active 7 1
            assert.bail 7 0
            assert.warning 7 1
            assert.callback 7
            assert.exception 7 1
            auto_detect_line_endings 7 0
            default_socket_timeout 7 60
            from 7
            session.trans_sid_hosts 7 -
            session.trans_sid_tags 7 a=href,area=href,frame=src,form=
            unserialize_max_depth 7 4096
            url_rewriter.hosts 7 -
            url_rewriter.tags 7 form=
            user_agent 7
            INI,
        'zend opcache' => <<<'INI'
            opcache.blacklist_filename 4 -
            opcache.dups_fix 7 0
            opcache.enable 7 1
            opcache.enable_cli 4 0
            opcache.enable_file_override 4 0
            opcache.error_log 4 -
            opcache.file_cache 4
            opcache.file_cache_consistency_checks 4 1
            opcache.file_cache_only 4 0
            opcache.file_cache_read_only 4 0
            opcache.file_update_protection 7 2
            opcache.force_restart_timeout 4 180
            opcache.huge_code_pages 4 0
            opcache.interned_strings_buffer 4 8
            opcache.jit 7 disable
            opcache.jit_bisect_limit 7 0
            opcache.jit_blacklist_root_trace 7 16
            opcache.jit_blacklist_side_trace 7 8
            opcache.jit_buffer_size 4 64M
            opcache.jit_debug 7 0
            opcache.jit_hot_func 4 127
            opcache.jit_hot_loop 4 61
            opcache.jit_hot_return 4 8
            opcache.jit_hot_side_exit 7 8
            opcache.jit_max_exit_counters 4 8192
            opcache.jit_max_loop_unrolls 7 8
            opcache.jit_max_polymorphic_calls 7 2
            opcache.jit_max_recursive_calls 7 2
            opcache.jit_max_recursive_returns 7 2
            opcache.jit_max_root_traces 4 1024
            opcache.jit_max_side_traces 4 128
            opcache.jit_max_trace_length 7 1024
            opcache.jit_prof_threshold 7 0.005
            opcache.lockfile_path 4 /tmp
            opcache.log_verbosity_level 4 1
            opcache.max_accelerated_files 4 10000
            opcache.max_file_size 4 0
            opcache.max_wasted_percentage 4 5
            opcache.memory_consumption 4 128
            opcache.opt_debug_level 4 0
            opcache.optimization_level 4 0x7FFEBFFF
            opcache.preferred_memory_model 4 -
            opcache.preload 4 -
            opcache.preload_user 4 -
            opcache.protect_memory 4 0
            opcache.record_warnings 4 0
            opcache.restrict_api 4 -
            opcache.revalidate_freq 7 2
            opcache.revalidate_path 7 0
            opcache.save_comments 4 1
            opcache.use_cwd 4 1
            opcache.validate_permission 4 0
            opcache.validate_root 4 0
            opcache.validate_timestamps 7 1
            INI,
    ];
    /** Those that change what functions of the host answer, and nothing outside of them: the host has them too while the program runs, and checks their values. */
    private const string OF_HOST = '/^(precision|serialize_precision|bcmath\.scale|mbstring\.(?!encoding_translation).+|(internal|input|output)_encoding|default_charset|arg_separator\.output|highlight\..+|unserialize_max_depth|auto_detect_line_endings|date\.(default|sun).+)$/';
    /** The same, for those that are only read when PHP starts: whoever starts the host has to give them. */
    private const string OF_START = '/^(short_open_tag|zend\.detect_unicode|browscap|arg_separator\.input|mbstring\.encoding_translation|max_input_vars|max_input_nesting_level|filter\.default(_flags)?)$/';
    /** Those that change nothing that a program can see. */
    private const string WITHOUT_EFFECT = '/^(opcache\..+|session\.(use_cookies|serialize_handler|save_handler|save_path|name|cookie_.+|gc_.+|cache_.+)|zend\.(signal_check|max_allowed_stack_size|reserved_stack_size)|report_zend_debug|realpath_cache_.+|enable_dl|expose_php|implicit_flush|fiber\.stack_size|hard_timeout|memory_hard_limit_percent)$/';

    /** @var array<string, array{string, int, ?string}>|null extension, who may change it, and the value of each */
    private static ?array $known = null;
    /** @var array<string, ?string> what each setting began with, where that is not what PHP has */
    private array $first = [];
    /** @var array<string, ?string> what the program changed */
    private array $changed = [];
    /** @var array<string, string> what the host had */
    private array $ofHost = [];
    /** @var list<string> the encodings that the host looked for, when that was changed */
    private array $order = [];
    /** @var array<int|string, mixed> what get_cfg_var() says */
    private array $given = [];

    /** @param array<string, string> $texts what PHP is started with, as `-d name=value` */
    public function __construct(private readonly Interpreter $interpreter, private readonly array $texts = [])
    {
        self::$known ??= self::readTable();
    }

    /** @return array<string, array{string, int, ?string}> */
    private static function readTable(): array
    {
        $known = [];
        foreach (self::TABLE as $extension => $lines) {
            foreach (explode("\n", $lines) as $line) {
                [$name, $access, $value] = explode(' ', $line, 3) + [2 => null];
                $known[$name] = [$extension, (int) $access, $value === '-' ? '' : $value];
            }
        }
        return $known;
    }

    /**
     * What the values of `-d name=value` mean: constants, and words such as On.
     *
     * @param array<string, string> $texts
     * @return array<int|string, mixed>
     */
    public static function read(array $texts): array
    {
        $values = [];
        foreach ($texts as $name => $text) {
            $text = $text === '' || preg_match('/^[a-zA-Z0-9"\']/', $text) === 1 ? $text : "\"{$text}\"";
            $values = array_replace_recursive($values, @parse_ini_string("{$name}={$text}\n") ?: []);
        }
        return $values;
    }

    /**
     * Those that the PHP that runs the interpreter has to be started with, for it cannot set them later.
     *
     * @param array<string, string> $texts
     * @return array<string, string>
     */
    public static function selectForHost(array $texts): array
    {
        return array_filter($texts, static fn (string $name) => preg_match(self::OF_START, $name) === 1, ARRAY_FILTER_USE_KEY);
    }

    /**
     * Those that change what PHP says when it compiles a file.
     *
     * @param array<string, string> $texts
     * @return array<string, string>
     */
    public static function selectForCompiler(array $texts): array
    {
        return self::selectForHost($texts) + array_intersect_key($texts, ['disable_functions' => 0, 'internal_encoding' => 0, 'zend.multibyte' => 0, 'zend.script_encoding' => 0]);
    }

    /** Whether the interpreter does what the setting says, or it does nothing. */
    public static function isFollowed(string $name, string $value): bool
    {
        self::$known ??= self::readTable();
        $first = self::$known[$name][2] ?? null;
        return !isset(self::$known[$name]) || (string) $first === $value || preg_match(self::OF_HOST, $name) === 1 || preg_match(self::OF_START, $name) === 1 || preg_match(self::WITHOUT_EFFECT, $name) === 1
            || preg_match('/^(error_reporting|output_buffering|open_basedir|display_(startup_)?errors|log_errors|error_log|html_errors|error_(prepend|append)_string|docref_(root|ext)|ignore_repeated_(errors|source)|date\.timezone|assert\..+|zend\.(assertions|enable_gc|exception_.+)|(max_)?memory_limit|max_execution_time|max_input_time|include_path|disable_functions|auto_(prepend|append)_file|unserialize_.+|pcre\..+|zend\.(multibyte|script_encoding)|allow_url_(fopen|include)|ignore_user_abort|default_socket_timeout|user_agent|from|variables_order|request_order|file_uploads|upload_max_filesize|max_file_uploads|max_multipart_body_parts|post_max_size|enable_post_data_reading|upload_tmp_dir|register_argc_argv|auto_globals_jit|sys_temp_dir|SMTP|smtp_port|sendmail_(from|path)|default_mimetype|mail\..+|fatal_error_backtraces)$/', $name) === 1;
    }

    /** Those that PHP had once, and does not start with. */
    private const array GONE = ['allow_call_time_pass_reference', 'asp_tags', 'define_syslog_variables', 'highlight.bg', 'magic_quotes_gpc', 'magic_quotes_runtime', 'magic_quotes_sybase', 'register_globals', 'register_long_arrays', 'safe_mode', 'safe_mode_gid', 'safe_mode_include_dir', 'safe_mode_exec_dir', 'safe_mode_allowed_env_vars', 'safe_mode_protected_env_vars', 'zend.ze1_compatibility_mode', 'track_errors'];

    /** Takes over what PHP is started with, and says what PHP says of that. */
    public function start(): void
    {
        $this->given = self::read($this->texts);
        foreach (self::$known ?? [] as $name => [, , $value]) {
            $given = $this->given[$name] ?? null;
            if (is_string($given) && $this->change($name, $given, true)) {
                $this->first[$name] = $given;
            } elseif (preg_match(self::OF_HOST, $name) === 1 && ini_get($name) !== false && ini_get($name) !== (string) $value) {
                $this->setOnHost($name, (string) $value);
            }
        }
        $this->refuseGone();
        if (extension_loaded('mbstring') && array_intersect_key($this->first, ['mbstring.language' => 0, 'mbstring.detect_order' => 0]) !== []) {
            // These only count for what starts after them.
            $this->order = mb_detect_order();
            try {
                @mb_detect_order(ini_get('mbstring.detect_order') ?: 'auto');
            } catch (\ValueError) {
            }
        }
    }

    private function refuseGone(): void
    {
        foreach (self::GONE as $name) {
            if (self::isTrue((string) (is_array($this->given[$name] ?? '') ? '' : $this->given[$name] ?? ''))) {
                $this->interpreter->show(E_CORE_ERROR, "Directive '{$name}' is no longer available in PHP", 'Unknown', 0);
                throw new Exited(1);
            }
        }
    }

    /** Gives the host back what it had. */
    public function stop(): void
    {
        foreach ($this->ofHost as $name => $value) {
            @ini_set($name, $value);
        }
        $this->ofHost = [];
        if ($this->order !== []) {
            mb_detect_order($this->order);
        }
    }

    public function has(string $name): bool
    {
        return isset(self::$known[$name]);
    }

    /** The value as text, or false for a setting that PHP does not have. */
    public function get(string $name): string|false
    {
        if (!$this->has($name)) {
            return false;
        }
        // A function such as bcscale() changes it too.
        $value = preg_match(self::OF_HOST, $name) === 1 ? ini_get($name) : false;
        return $value === false ? (string) $this->find($name) : $value;
    }

    /** How many bytes a setting stands for, or null when it has no value. */
    public function getQuantity(string $name): ?int
    {
        $value = $this->find($name);
        return $value === null ? null : $this->readQuantity($name, $value, static fn () => null);
    }

    public function isOn(string $name): bool
    {
        $value = strtolower((string) $this->find($name));
        return in_array($value, ['true', 'yes', 'on'], true) || (int) $value !== 0;
    }

    private function find(string $name): ?string
    {
        return array_key_exists($name, $this->changed) ? $this->changed[$name] : $this->findFirst($name);
    }

    public function findFirst(string $name): ?string
    {
        return array_key_exists($name, $this->first) ? $this->first[$name] : self::$known[$name][2] ?? null;
    }

    /** What ini_set() does: the value there was, or false. */
    public function set(string $name, string $value): string|false
    {
        $before = $this->get($name);
        if ($before === false || (self::$known[$name][1] & self::BY_PROGRAM) === 0 || !$this->change($name, $value)) {
            return false;
        }
        if ($name === 'open_basedir') {
            $this->directories = $value === '' ? '' : implode(':', array_map(fn (string $path) => $path === '' ? '' : $this->interpreter->natives->disk()->clean($path), explode(':', $value)));
        }
        $this->changed[$name] = $value;
        return $before;
    }

    /** The same where the function that changes it has its own rules. */
    public function put(string $name, ?string $value): void
    {
        $this->changed[$name] = $value;
    }

    public function restore(string $name): void
    {
        $first = (string) $this->findFirst($name);
        if (array_key_exists($name, $this->changed) && $this->change($name, $first)) {
            unset($this->changed[$name]);
            $this->directories = $name === 'open_basedir' ? null : $this->directories;
        }
    }

    /** The setting open_basedir with whole paths, when the program set it. */
    private ?string $directories = null;

    public function getAllowed(): string
    {
        return $this->directories ?? (string) $this->get('open_basedir');
    }

    /** @return array<string, mixed>|null what ini_get_all() gives, or null when there is no such extension */
    public function list(?string $extension, bool $withDetails): ?array
    {
        if ($extension !== null && !isset(self::TABLE[strtolower($extension)]) && !in_array(strtolower($extension), ['ctype', 'hash', 'json', 'random', 'reflection', 'spl'], true)) {
            return null;
        }
        $all = [];
        $known = self::$known ?? [];
        uksort($known, strcasecmp(...));
        foreach ($known as $name => [$owner, $access]) {
            if ($extension === null || $owner === strtolower($extension)) {
                $all[$name] = $withDetails ? ['global_value' => $this->findFirst($name), 'local_value' => $this->find($name), 'access' => $access] : $this->find($name);
            }
        }
        return $all;
    }

    /** What get_cfg_var() says. */
    public function findGiven(string $name): mixed
    {
        return $this->given[$name] ?? false;
    }

    private function setOnHost(string $name, string $value): bool
    {
        $before = ini_get($name);
        if ($before === false) {
            return true; // this PHP has no such setting
        }
        if (ini_set($name, $value) === false) {
            return false;
        }
        $this->ofHost[$name] ??= $before;
        return true;
    }

    /** Does what a new value changes, and says whether it is one. */
    private function change(string $name, string &$value, bool $isStart = false): bool
    {
        $interpreter = $this->interpreter;
        $function = $isStart ? 'PHP Startup: ' : ($interpreter->running === [] ? '' : $interpreter->running[array_key_last($interpreter->running)][1] . '(): ');
        $warn = static fn (string $message, int $level = E_WARNING): null => $isStart ? $interpreter->show($level, $message, 'Unknown', 0) : $interpreter->warn($message, $level);
        if ($name === 'auto_detect_line_endings' && self::isTrue($value)) {
            // Its text says neither when nor where it is said.
            $warn('auto_detect_line_endings is deprecated', E_DEPRECATED);
            return @$this->setOnHost($name, $value);
        }
        if (preg_match(self::OF_HOST, $name) === 1) {
            if (!$isStart) {
                return $this->setOnHost($name, $value);
            }
            set_error_handler(static function (int $level, string $message) use ($warn, $function): bool {
                $warn($function . preg_replace('/^ini_set\(\): /', '', $message), $level);
                return true;
            });
            try {
                return $this->setOnHost($name, $value);
            } finally {
                restore_error_handler();
            }
        }
        switch ($name) {
            case 'error_reporting':
                $interpreter->reporting = (int) $value;
                return true;
            case 'date.timezone':
                if (@timezone_open($value) === false || preg_match('/^[+-]|^\d/', $value) === 1) {
                    $warn("{$function}Invalid date.timezone value '{$value}', using '" . ($this->get($name) ?: 'UTC') . "' instead");
                    return false;
                }
                if (!$interpreter->hasTimezone) {
                    $interpreter->timezone = $value;
                    $interpreter->hosts === null || date_default_timezone_set($value);
                }
                return true;
            case 'allow_url_include':
                if (self::isTrue($value)) {
                    $warn("Directive 'allow_url_include' is deprecated", E_DEPRECATED);
                }
                return true;
            case 'report_memleaks':
                if (PHP_VERSION_ID >= 80500 && !self::isTrue($value)) {
                    $warn("{$function}Directive 'report_memleaks' is deprecated", E_DEPRECATED);
                }
                return true;
            case 'zend.enable_gc':
                $interpreter->collectsCycles = self::isTrue($value);
                return true;
            case 'zend.exception_string_param_max_len':
                return (int) $value >= 0 && (int) $value <= 1_000_000;
            case 'include_path':
                if ($value === '') {
                    return false;
                }
                $interpreter->includePath = $value;
                return true;
            case 'assert.active':
            case 'assert.exception':
            case 'assert.warning':
            case 'assert.bail':
                if (self::isTrue($value) === ($name === 'assert.bail')) {
                    $warn("{$function}{$name} INI setting is deprecated", E_DEPRECATED);
                }
                return true;
            case 'assert.callback':
                if ($value !== '') {
                    $warn("{$function}{$name} INI setting is deprecated", E_DEPRECATED);
                }
                $interpreter->natives->assertion = $value === '' ? null : $value;
                return true;
            case 'zend.assertions':
                if (!$isStart && (int) $value !== (int) $this->get($name) && ((int) $value < 0 || (int) $this->get($name) < 0)) {
                    $warn('zend.assertions may be completely enabled or disabled only in php.ini');
                    return false;
                }
                return true;
            case 'fiber.stack_size':
                if ($this->readQuantity($name, $value, $warn) < 0) {
                    $warn('fiber.stack_size must be a positive number');
                    return false;
                }
                return true;
            case 'memory_limit':
            case 'max_memory_limit':
                return $this->changeMemory($name, $value, $warn, $isStart);
            case 'disable_functions':
                foreach (preg_split('/[\s,]+/', strtolower($value), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $function) {
                    if (in_array($function, ['exit', 'die', 'clone'], true)) {
                        $warn("Cannot disable function {$function}()");
                    } else {
                        $interpreter->natives->disabled[$function] = true;
                    }
                }
                return true;
            case 'error_log':
                return $isStart || $value === '' || $value === 'syslog' || (string) $this->get('open_basedir') === '' || $interpreter->natives->disk()->isAllowed($value) || $warn("{$function}open_basedir restriction in effect. File({$value}) is not within the allowed path(s): ({$this->getAllowed()})") !== null;
            case 'open_basedir':
                $before = $isStart ? '' : (string) $this->get($name);
                if ($before !== '') {
                    foreach (explode(':', $value) as $path) {
                        if ($path === '' || !$interpreter->natives->isAllowed($path)) {
                            return false;
                        }
                    }
                }
                return true;
        }
        return true;
    }

    private static function isTrue(string $value): bool
    {
        return in_array(strtolower($value), ['true', 'yes', 'on'], true) || (int) $value !== 0;
    }

    /** @param \Closure(string): void $warn */
    private function changeMemory(string $name, string &$value, \Closure $warn, bool $isStart): bool
    {
        $bytes = $this->readQuantity($name, $value, $warn);
        if ($name !== 'memory_limit') {
            return true;
        }
        $limit = $isStart ? (string) ($this->given['max_memory_limit'] ?? '-1') : (string) $this->get('max_memory_limit');
        $most = $this->readQuantity('max_memory_limit', $limit, static fn () => null);
        if ($most !== -1 && ($bytes === -1 || $bytes > $most)) {
            $bytes === -1 || $warn("Failed to set memory_limit to {$bytes} bytes. Setting to max_memory_limit instead (currently: {$most} bytes)");
            $value = $limit;
            return true;
        }
        // As much as PHP itself takes to start.
        if (!$isStart && $bytes !== -1 && $bytes < 2_097_152) {
            $warn("Failed to set memory limit to {$bytes} bytes (Current memory usage is 2097152 bytes)");
            return false;
        }
        return true;
    }

    /** @param \Closure(string): void $warn */
    private function readQuantity(string $name, string $value, \Closure $warn): int
    {
        set_error_handler(static function (int $level, string $message) use ($name, $warn): bool {
            $warn("Invalid \"{$name}\" setting. " . $message);
            return true;
        });
        try {
            return ini_parse_quantity($value);
        } finally {
            restore_error_handler();
        }
    }
}
