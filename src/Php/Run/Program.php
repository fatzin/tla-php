<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

use PhpParser\Error;
use PhpParser\Modifiers;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use TlaPhp\Php\PhpSourceError;

/**
 * The classes and functions of a project, read from its files when they are
 * first named. Nothing is executed or autoloaded: files are found with the
 * PSR-4 and classmap rules of composer.json and of vendor/composer/installed.json.
 *
 * Classes of PHP itself and of frameworks come from TLA-PHP's own `stubs/`,
 * which say in PHP what those classes do to the model. They win over the real
 * ones in vendor/, whose code talks to real databases. When a framework's own
 * code is what is being checked, the real classes that talk to nothing win.
 */
final class Program
{
    /** The stub files, by the prefix of the classes in them, or by the name of a class without a namespace. */
    private const array STUBS = [
        'Illuminate\\' => 'laravel.php',
        'Faker\\' => 'laravel.php',
        'Carbon\\' => 'carbon.php',
        'Doctrine\\' => 'doctrine.php',
        'Gedmo\\' => 'gedmo.php',
        'Symfony\\' => 'symfony.php',
        'Symfony\\Component\\Clock\\' => 'symfony-borders.php',
        'Symfony\\Component\\VarExporter\\' => 'symfony-borders.php',
        'Symfony\\Component\\Cache\\Adapter\\' => 'symfony-borders.php',
        'ApiPlatform\\Validator\\' => 'symfony.php',
        'Psr\\' => 'psr.php',
        'CodeIgniter\\' => 'codeigniter.php',
        'Cake\\' => 'cakephp.php',
        'Migrations\\' => 'cakephp.php',
        'Phinx\\' => 'cakephp.php',
        'Laminas\\' => 'laminas.php',
        'Slim\\' => 'slim.php',
        'DI\\' => 'slim.php',
        'yii\\' => 'yii2.php',
        'Yii' => 'yii2.php',
        'Yiisoft\\' => 'yii3.php',
        'TlaPhp\\Yii\\' => 'yii.php',
        'TlaPhp\\Php\\App' => 'app.php',
        'TlaPhp\\Php\\App\\' => 'app.php',
        'TlaPhp\\Php\\Answer' => 'app.php',
        'GuzzleHttp\\' => 'psr.php',
        'Nyholm\\' => 'psr.php',
        'Predis\\' => 'psr.php',
    ];
    /** The classes of PHP in spl.php, which is read only for them. */
    private const string SPL = ' splfileobject spltempfileobject splheap splminheap splmaxheap splpriorityqueue splfixedarray emptyiterator iteratoriterator filteriterator callbackfilteriterator recursivefilteriterator recursivecallbackfilteriterator parentiterator regexiterator recursiveregexiterator limititerator infiniteiterator norewinditerator appenditerator cachingiterator recursivecachingiterator recursiveiteratoriterator recursivetreeiterator multipleiterator pdo\\mysql pdo\\pgsql pdo\\sqlite fiber fibererror sessionhandler sessionhandlerinterface sessionidinterface sessionupdatetimestamphandlerinterface simplexmlelement simplexmlattributes_ splfileinfo directoryiterator filesystemiterator recursivedirectoryiterator ';
    /** Those in files.php, for a program that has a disk of its own. */
    private const array FILES = ['directory', 'php_user_filter', 'streambucket', 'splfileinfo', 'directoryiterator', 'filesystemiterator', 'recursivedirectoryiterator', 'globiterator', 'splfileobject', 'spltempfileobject'];
    /** The stub files, by the packages a project requires. */
    private const array PACKAGES = [
        'laravel/framework|illuminate/.*' => 'laravel.php',
        'symfony/(framework-bundle|messenger|lock|dependency-injection)' => 'symfony.php',
        'doctrine/(orm|dbal|doctrine-bundle)' => 'doctrine.php',
        'codeigniter4/.*' => 'codeigniter.php',
        'cakephp/.*' => 'cakephp.php',
        'laminas/.*' => 'laminas.php',
        'slim/slim' => 'slim.php',
        'yiisoft/yii2' => 'yii2.php',
        'yiisoft/(db|active-record|yii-.*|queue)' => 'yii3.php',
    ];
    /** What stays modelled when the whole application runs: where it ends, and the world begins. */
    private const string BORDERS = '/^(TlaPhp\\\\|PHPUnit\\\\Framework\\\\TestCase$|DebugKit\\\\(DebugKit)?Plugin$|Symfony\\\\(Component|Contracts)\\\\Clock\\\\|Symfony\\\\Component\\\\(Lock\\\\Store\\\\(Flock|Semaphore|Mysql|PostgreSql|DoctrineDbalMysql|DoctrineDbalPostgreSql|Zookeeper|Redis|Memcached|Pdo|DoctrineDbal|MongoDb)Store|Lock\\\\Store\\\\\w+_|Messenger\\\\Transport\\\\TransportFactory|Mailer\\\\Transport|HttpFoundation\\\\Session\\\\Storage\\\\NativeSessionStorage|HttpClient\\\\HttpClient|Cache\\\\Adapter\\\\(PhpArray|PhpFiles|Filesystem|Apcu|Redis|Memcached|Pdo|DoctrineDbal|FilesystemTagAware|RedisTagAware|PdoTagAware)Adapter|Cache\\\\Adapter\\\\(SharedTags|SharedStore|Connection_)|VarExporter\\\\DeepCloner|Mailer\\\\Transport\\\\(Smtp\\\\Esmtp|Sendmail)Transport)$|Illuminate\\\\(Cache\\\\(((File|Redis|Memcached|Apc)Store)|MemcachedConnector|Shared\\w+_)|Mail\\\\Transport\\\\LogTransport|Foundation\\\\Testing\\\\TestCase|Session\\\\FileSessionHandler|Redis\\\\Connectors\\\\(PhpRedis|Predis)Connector|Queue\\\\Connectors\\\\(Database|Redis|Beanstalkd|Sqs|Shared)Connector_?)$|GuzzleHttp\\\\Handler\\\\(Curl|CurlMulti|Stream)Handler$)/';
    /** What a stub may use of the model and still do no more than its real class does. */
    private const array NEUTRAL = ['unsupported', 'note', 'write_property', 'read_property', 'properties', 'construct', 'declared_in', 'attributes', 'method_info', 'param_types', 'uninitialized'];
    /** Classes that may be written without their namespace. */
    private const array ALIASES = [
        'DB' => 'Illuminate\\Support\\Facades\\DB', 'Cache' => 'Illuminate\\Support\\Facades\\Cache', 'Queue' => 'Illuminate\\Support\\Facades\\Queue',
        'Bus' => 'Illuminate\\Support\\Facades\\Bus', 'Event' => 'Illuminate\\Support\\Facades\\Event', 'Log' => 'Illuminate\\Support\\Facades\\Log',
        'Auth' => 'Illuminate\\Support\\Facades\\Auth', 'Str' => 'Illuminate\\Support\\Str', 'Arr' => 'Illuminate\\Support\\Arr',
        'Mail' => 'Illuminate\\Support\\Facades\\Mail', 'Http' => 'Illuminate\\Support\\Facades\\Http',
        'Storage' => 'Illuminate\\Support\\Facades\\Storage', 'Hash' => 'Illuminate\\Support\\Facades\\Hash', 'Gate' => 'Illuminate\\Support\\Facades\\Gate',
        'Session' => 'Illuminate\\Support\\Facades\\Session', 'Redirect' => 'Illuminate\\Support\\Facades\\Redirect', 'Response' => 'Illuminate\\Support\\Facades\\Response',
        'View' => 'Illuminate\\Support\\Facades\\View', 'URL' => 'Illuminate\\Support\\Facades\\URL', 'Crypt' => 'Illuminate\\Support\\Facades\\Crypt',
        'Cookie' => 'Illuminate\\Support\\Facades\\Cookie', 'Config' => 'Illuminate\\Support\\Facades\\Config', 'Validator' => 'Illuminate\\Support\\Facades\\Validator',
        'Redis' => 'Illuminate\\Support\\Facades\\Redis', 'RateLimiter' => 'Illuminate\\Support\\Facades\\RateLimiter', 'Notification' => 'Illuminate\\Support\\Facades\\Notification',
    ];

    /** @var array<string, array{statements: array<Stmt>, classes: array<string, array{string, Stmt\ClassLike}>, functions: array<string, FunctionDef>, constants: array<string, Expr>, returned: bool, isStrict: bool}> */
    private array $files = [];
    /** @var array<string, array{?FunctionDef, int}> what was found by lowercase name, and among how many files */
    private array $functions = [];
    /** @var array<string, ClassDef|false> by lowercase name */
    private array $classes = [];
    private bool $namesFully = false;
    /** @var \WeakMap<Stmt\ClassLike, int>|null the numbers in the names of classes without one */
    private ?\WeakMap $numbers = null;
    private int $nextNumber = 0;
    /** @var array<string, true> names in lowercase that class_alias() gave to a class */
    private array $aliased = [];
    /** @var array<string, list<Stmt\Expression>> by class */
    private array $starters = [];
    /** @var array<string, true> classes being read, to refuse cycles */
    private array $loading = [];
    /** @var list<array{string, string}>|null prefix and directory, the longest prefix first */
    private ?array $prefixes = null;
    /** @var list<array{string, string}> the same for PSR-0, where the directory holds the whole namespace */
    private array $oldPrefixes = [];
    /** @var list<string> files and directories of classmap rules */
    private array $classmap = [];
    /** @var list<string> files that declare functions */
    private array $functionFiles = [];
    /** @var list<string> files with functions that Composer always loads, of packages */
    private array $packageFiles = [];
    /** @var array<string, true> files whose includes were looked at for a class */
    private array $searched = [];
    /** @var array<string, true> the stub files in use */
    private array $stubsInUse = ['php.php' => true];
    /** @var array<string, true> those the project or the scenario names, whatever is loaded later */
    private array $stubsWanted = [];
    /** @var array<string, string> the real file of a class that has a stub, by lowercase name; '' without one */
    private array $realFiles = [];
    /** @var array<string, true> classes whose real code is used although they have a stub */
    private array $replaced = [];
    /** @var array<string, string>|null classes of classmap directories */
    private ?array $mapped = null;
    /** Whether a class or a function exists only once its declaration ran, as on the command line. */
    public bool $declares = false;
    /** @var array<string, ClassDef> classes that PHP takes although not all of them is checked yet, by lowercase name */
    public array $nearly = [];
    /** @var array<string, ClassDef> the classes that the program declared, in that order, by lowercase name or alias */
    private array $declared = [];
    /** @var array<string, FunctionDef> the functions that it declared, by lowercase name */
    private array $declaredFunctions = [];
    /** Whether to look for what PHP calls deprecated in the files. */
    public bool $findsDeprecated = false;
    /** Whether the host does the work of all classes that HostObjects lists, and not only of numbers. */
    public bool $usesHost = false;
    /** @var array{?string, string}|null the encoding of the files, and the one that they are read in, with zend.multibyte */
    public ?array $encodings = null;
    private readonly string $root;

    public readonly string $mainFile;

    /** Whether the scenario sends requests, so that the application runs as it is, with the framework of vendor/. */
    public readonly bool $isWhole;

    /** @var array<string, string> what the environment has besides the file .env, or instead of it */
    public array $environment = [];

    /**
     * @param bool $hasScenario whether it is run by a scenario, which may say what to use for a class
     * @param string|null $project the directory of the application, when the file is not inside of it
     * @param string|null $source what is in the file, when it is not on disk
     */
    public function __construct(string $mainFile, private readonly bool $prefersRealCode = false, public readonly bool $hasScenario = false, ?string $project = null, private readonly ?string $source = null)
    {
        $written = $source ?? (string) @file_get_contents($mainFile);
        $this->isWhole = $hasScenario && preg_match('/\bTlaPhp\\\\Php\\\\(App\b|\{[^}]*\bApp\b)/', $written) === 1;
        // As __DIR__ and __FILE__ show it.
        $path = realpath($mainFile);
        $this->mainFile = $path === false ? $mainFile : $path;
        $directory = dirname($this->mainFile);
        // Classes are told from each other by the path of their file, so there is one way to write it.
        $root = realpath($project ?? $directory) ?: ($project ?? $directory);
        for ($at = $root; ; $at = dirname($at)) {
            // One without Composer is where its pages are, or its repository.
            if (@is_file("{$at}/composer.json") || @file_exists("{$at}/.git") || preg_grep('~/(public|web|www|htdocs|html|public_html|webroot|httpdocs)/[^/]+$|/index\.php$~', Glob::any("{$at}/index.php", "{$at}/*/*.php")) !== []) {
                $root = $at;
                break;
            }
            if (dirname($at) === $at) {
                break;
            }
        }
        $this->root = $root;
        $needs = (self::readJson("{$root}/composer.json")['require'] ?? []);
        foreach (self::STUBS as $prefix => $stub) {
            if (preg_match('~(?<![\w\\\\])\\\\?' . preg_quote($prefix, '~') . (str_ends_with($prefix, '\\') ? '~' : '\b(?!\\\\)~'), $written) === 1) {
                $this->useStubs($stub);
            }
        }
        foreach (self::PACKAGES as $pattern => $stub) {
            // The scenario need not name what the rest of the project uses.
            if (is_array($needs) && preg_grep("~^{$pattern}$~", array_keys($needs)) !== []) {
                $this->useStubs($stub);
            }
        }
        $this->stubsWanted = $this->stubsInUse;
    }

    /** Of a whole application the packages are real, and what stands for the world is in borders.php and app.php. */
    private const array PACKAGE_FREE = ['app.php', 'borders.php', 'php.php', 'spl.php', 'reflection.php', 'dates.php', 'dom.php', 'web.php', 'mysqli.php', 'intl.php', 'uri.php', 'symfony-borders.php'];

    /** Whether a class has this prefix, which is a namespace or a whole name. */
    private static function isNamed(string $class, string $prefix): bool
    {
        return str_ends_with($prefix, '\\') ? stripos($class, $prefix) === 0 : strcasecmp($class, $prefix) === 0;
    }

    /** @return array<string, ?Expr> the static variables that a function declares itself, with their first values */
    public static function listStatics(FunctionDef $function): array
    {
        $visitor = new class extends \PhpParser\NodeVisitorAbstract {
            /** @var array<string, ?Expr> */
            public array $found = [];

            public function enterNode(Node $node): ?int
            {
                if ($node instanceof Node\FunctionLike || $node instanceof Stmt\ClassLike) {
                    return \PhpParser\NodeVisitor::DONT_TRAVERSE_CHILDREN;
                }
                foreach ($node instanceof Stmt\Static_ ? $node->vars : [] as $var) {
                    if (is_string($var->var->name)) {
                        $this->found[$var->var->name] ??= $var->default;
                    }
                }
                return null;
            }
        };
        (new \PhpParser\NodeTraverser($visitor))->traverse($function->body ?? []);
        return $visitor->found;
    }

    public static function getStubDirectory(): string
    {
        return dirname(__DIR__, 3) . '/stubs';
    }

    /** Whether the project says that PHP has to have an extension. */
    public function needsExtension(string $name): bool
    {
        return array_key_exists('ext-' . strtolower($name), array_change_key_case(self::readJson("{$this->root}/composer.json")['require'] ?? []));
    }

    /** The version of a package that is installed, or else the first one that composer.json allows, or null when that says nothing. */
    public function findVersion(string $package): ?string
    {
        $installed = self::readJson("{$this->root}/vendor/composer/installed.json");
        foreach ([...($installed['packages'] ?? $installed), ...(self::readJson("{$this->root}/composer.lock")['packages'] ?? [])] as $one) {
            if (($one['name'] ?? null) === $package) {
                return ltrim($one['version'] ?? '', 'v');
            }
        }
        $allowed = self::readJson("{$this->root}/composer.json")['require'][$package] ?? '';
        return preg_match('/\d+(\.\d+)*/', $allowed, $match) === 1 ? $match[0] : null;
    }

    /** @return list<string> the classes, the interfaces or the traits of the files that were read so far, without the stand-ins */
    public function listLoaded(bool $isInterface, bool $isTrait = false): array
    {
        $names = [];
        foreach ($this->declared as $name => $class) {
            if ($class->node instanceof Stmt\Interface_ === $isInterface && !$class->node instanceof Stmt\Trait_) {
                $names[] = $name === strtolower($class->name) ? $class->name : $name;
            }
        }
        foreach ($this->declares ? [] : $this->files as $file => $content) {
            foreach (str_starts_with($file, self::getStubDirectory()) ? [] : $content['classes'] as [$name, $node]) {
                if ($node instanceof Stmt\Interface_ === $isInterface && $node instanceof Stmt\Trait_ === $isTrait) {
                    $names[] = $name;
                }
            }
        }
        return $names;
    }

    /** @return list<string> the full names of the classes a file declares */
    public function getClassNames(string $file): array
    {
        return array_values(array_map(static fn (array $entry) => $entry[0], $this->load($file)['classes']));
    }

    /** @return list<string> the traits that the program declared */
    public function listTraits(): array
    {
        $traits = array_filter($this->declared, static fn (ClassDef $class) => $class->node instanceof Stmt\Trait_);
        return array_map(static fn (ClassDef $class, string $name) => $name === strtolower($class->name) ? $class->name : $name, $traits, array_keys($traits));
    }

    /** Makes a class known that the program declared. */
    public function declare(string $name, ClassDef $class): void
    {
        $this->found = [];
        $this->classes[strtolower($name)] = $this->declared[strtolower($name)] = $class;
    }

    /** @return FunctionDef|null the function that has this name already */
    public function declareFunction(Stmt\Function_ $node, string $file): ?FunctionDef
    {
        $name = $node->namespacedName?->toString() ?? $node->name->toString();
        $key = strtolower($name);
        if (isset($this->declaredFunctions[$key])) {
            return $this->declaredFunctions[$key];
        }
        $this->declaredFunctions[$key] = new FunctionDef($name, $node, $node->params, $node->returnType, $node->stmts, $file, $this->load($file)['isStrict'], self::isGenerator($node->stmts), $node->byRef);
        unset($this->functions[$key]);
        return null;
    }

    /** What class_alias() does. */
    public function alias(string $alias, ClassDef $class): void
    {
        $key = strtolower(ltrim($alias, '\\'));
        $this->found = [];
        $this->classes[$key] = $class;
        $this->aliased[$key] = true;
        if ($this->declares) {
            $this->declared[$key] = $class;
        }
    }

    public function isAliased(string $name): bool
    {
        return isset($this->aliased[strtolower(ltrim($name, '\\'))]);
    }

    /** @var array<string, ClassDef> those that were found, by the name as it was written: nearly every step of a program asks for one */
    private array $found = [];

    public function find(string $name): ?ClassDef
    {
        if (isset($this->found[$name])) {
            return $this->found[$name];
        }
        $written = $name;
        $name = ltrim($name, '\\');
        $key = strtolower($name);
        if (isset($this->classes[$key])) {
            return $this->classes[$key] === false ? null : $this->found[$written] = $this->classes[$key];
        }
        $found = $this->locate($name);
        if ($found === null && isset(self::ALIASES[$name]) && !$this->declares) {
            $alias = $this->find(self::ALIASES[$name]);
            $this->classes[$key] = $alias ?? false;
            return $alias;
        }
        if ($found === null) {
            $this->classes[$key] = false;
            return null;
        }
        [$file, $full, $node] = $found;
        if (isset($this->loading[$key])) {
            throw new PhpSourceError("{$full} extends itself", $file, $node->getStartLine());
        }
        $this->loading[$key] = true;
        try {
            $class = $this->build($full, $node, $file);
        } finally {
            unset($this->loading[$key]);
        }
        $this->classes[$key] = $class;
        if ($this->isWhole && !$class->isStub && $file !== $this->mainFile) {
            $this->aliasAsIn($file, $class);
        }
        return $class;
    }

    /** Gives a class the other names that its own file gives it with class_alias(), alone or where no class has that name yet: loading it runs that. */
    private function aliasAsIn(string $file, ClassDef $class): void
    {
        foreach ($this->load($file)['statements'] as $statement) {
            foreach ($statement instanceof Stmt\Namespace_ ? $statement->stmts : [$statement] as $one) {
                if ($one instanceof Stmt\If_ && $one->elseifs === [] && $one->else === null && $one->cond instanceof Expr\BooleanNot && $one->cond->expr instanceof Expr\FuncCall
                    && $one->cond->expr->name instanceof Node\Name && in_array(strtolower($one->cond->expr->name->getLast()), ['class_exists', 'interface_exists'], true)) {
                    $inner = $one->stmts;
                }
                foreach ($inner ?? [$one] as $call) {
                    $call = $call instanceof Stmt\Expression ? $call->expr : null;
                    if ($call instanceof Expr\FuncCall && $call->name instanceof Node\Name && strtolower($call->name->getLast()) === 'class_alias' && count($call->args) >= 2) {
                        [$of, $alias] = array_map(self::toClassName(...), array_slice($call->args, 0, 2));
                        if ($alias !== null && $of !== null && strcasecmp($of, $class->name) === 0 && ($this->classes[strtolower($alias)] ?? false) === false) {
                            $this->alias($alias, $class);
                        }
                    }
                }
                unset($inner);
            }
        }
    }

    /** The class that `A::class` or a text names. */
    private static function toClassName(Node $argument): ?string
    {
        $value = $argument instanceof Node\Arg ? $argument->value : null;
        return match (true) {
            $value instanceof Node\Scalar\String_ => ltrim($value->value, '\\'),
            $value instanceof Expr\ClassConstFetch && $value->class instanceof Node\Name && $value->name instanceof Node\Identifier && $value->name->toLowerString() === 'class' => ltrim($value->class->toString(), '\\'),
            default => null,
        };
    }

    /** Whether the classes for files are those of a program that has a disk of its own. */
    public bool $hasDisk = false;

    public function getMainFile(): string
    {
        return $this->mainFile;
    }

    public function getMainFileName(): string
    {
        return basename($this->mainFile);
    }

    public function getRoot(): string
    {
        return $this->root;
    }

    /** Whether a file of the project, such as a configuration file, returns something when it is included. */
    public function returnsSomething(string $file): bool
    {
        $path = "{$this->root}/{$file}";
        return is_file($path) && $this->load($path)['returned'];
    }

    /** @return array{array<Stmt>, bool} the statements a file runs when it is included, and whether it has strict types */
    public function getIncluded(string $file): array
    {
        $content = $this->load($file);
        return [$content['statements'], $content['isStrict']];
    }

    /**
     * What the file of a class calls on it when it is loaded, as with `CLI::init();` after the class.
     *
     * @return list<Stmt\Expression>
     */
    public function getStarters(ClassDef $class): array
    {
        if (!$this->isWhole || $class->isStub) {
            return [];
        }
        return $this->starters[$class->name] ??= array_values(array_filter(
            array_merge(...array_map(static fn (Stmt $one) => $one instanceof Stmt\Namespace_ ? $one->stmts : [$one], $this->load($class->file)['statements'])),
            static fn (Stmt $one) => $one instanceof Stmt\Expression && $one->expr instanceof Expr\StaticCall && $one->expr->class instanceof Node\Name && strcasecmp($one->expr->class->toString(), $class->name) === 0,
        ));
    }

    /** @var array<string, list<Stmt\Expression>> by file */
    private array $includes = [];

    /**
     * What the file of a class includes before it, such as one that defines constants. A file that does more than that is a script, and is run as one.
     *
     * @return list<Stmt\Expression>
     */
    public function getIncludes(ClassDef $class): array
    {
        if (!$this->isWhole || $class->isStub || $class->file === $this->mainFile) {
            return [];
        }
        if (!isset($this->includes[$class->file])) {
            $includes = [];
            foreach ($this->load($class->file)['statements'] as $statement) {
                foreach ($statement instanceof Stmt\Namespace_ ? $statement->stmts : [$statement] as $one) {
                    if ($one instanceof Stmt\Expression && $one->expr instanceof Expr\Include_) {
                        $includes[] = $one;
                    } elseif ($one instanceof Stmt\Expression || $one instanceof Stmt\Echo_ || $one instanceof Stmt\Return_ || $one instanceof Stmt\InlineHTML) {
                        return $this->includes[$class->file] = [];
                    }
                }
            }
            $this->includes[$class->file] = $includes;
        }
        return $this->includes[$class->file];
    }

    /** @var array<string, int|null> where the code of a file ends for __halt_compiler() */
    private array $halts = [];

    /** Where the text after __halt_compiler() begins in a file, or null when it has none. */
    public function findHalt(string $file): ?int
    {
        if (!array_key_exists($file, $this->halts)) {
            $this->halts[$file] = null;
            foreach (is_file($file) || $file === $this->mainFile ? $this->load($file)['statements'] : [] as $statement) {
                if ($statement instanceof Stmt\HaltCompiler) {
                    $this->halts[$file] = strlen((string) $this->getText($file)) - strlen($statement->remaining);
                }
            }
        }
        return $this->halts[$file];
    }

    /** The text of a file that is about to run. */
    public function getText(string $file): ?string
    {
        $text = $file === $this->mainFile && $this->source !== null ? $this->source : $this->texts[$file] ?? @file_get_contents($file);
        return $text === false ? null : $text;
    }

    /** @var array<string, string> what addText() read */
    private array $texts = [];

    /** Reads code that the application itself wrote. Its name tells apart what one file had at different times. */
    public function addText(string $file, string $text): string
    {
        $name = $file . '#' . substr(md5($text), 0, 8);
        if (!isset($this->files[$name])) {
            $this->texts[$name] = $text;
            $this->load($name, $text);
        }
        return $name;
    }

    /** @return array<string, array<Stmt>> the files of the application that were read so far */
    public function getOwnFiles(): array
    {
        $files = [];
        foreach ($this->files as $file => $content) {
            if (!str_contains($file, '/vendor/') && !str_starts_with($file, dirname(__DIR__, 3) . '/stubs/')) {
                $files[$file] = $content['statements'];
            }
        }
        return $files;
    }

    /** Whether a file is the application's own: no package's, nothing that was generated, and not the scenario. */
    public function isOwnFile(string $file): bool
    {
        return $file !== $this->mainFile && str_starts_with($file, "{$this->root}/") && !str_starts_with($file, "{$this->root}/vendor/") && !str_starts_with($file, "{$this->root}/var/");
    }

    /** @return list<array{string, int}> what PHP calls deprecated when it reads a file, with the lines */
    public function getDeprecated(string $file): array
    {
        return $this->load($file)['deprecated'] ?? [];
    }

    /** @param array<Stmt> $statements */
    private static function hasReturn(array $statements): bool
    {
        foreach ($statements as $statement) {
            if ($statement instanceof Stmt\Return_ || ($statement instanceof Stmt\Namespace_ && self::hasReturn($statement->stmts))) {
                return true;
            }
        }
        return false;
    }

    /** @return list<string> the classes of a directory of the project, by name */
    public function getClassesIn(string $directory): array
    {
        if ($directory === '') {
            return $this->getClassNames($this->mainFile);
        }
        $names = [];
        if (is_dir("{$this->root}/{$directory}")) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("{$this->root}/{$directory}", \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                    array_push($names, ...$this->getClassNames($file->getPathname()));
                }
            }
        }
        sort($names);
        return $names;
    }

    /** A class of a file that need not follow PSR-4. */
    public function findIn(string $file, string $name): ClassDef
    {
        [$full, $node] = $this->load($file)['classes'][strtolower($name)];
        $this->found = [];
        return $this->classes[strtolower($name)] = $this->build($full, $node, $file);
    }

    /** Uses a class of the project wherever a class without a stand-in is named. Says whether it did. */
    public function replace(string $name, string $with): bool
    {
        $name = ltrim($name, '\\');
        if ($this->locate($name) !== null) {
            return false;
        }
        $class = $this->find($with) ?? throw new PhpSourceError("The class {$with}, which stands for {$name}, was not found", $this->mainFile, 1);
        $class->ancestors[strtolower($name)] = true;
        $this->found = [];
        $this->classes[strtolower($name)] = $class;
        return true;
    }

    /** Whether a class says itself that a framework calls it, even if it cannot be read any further. */
    public function isHandler(string $name): bool
    {
        [, , $node] = $this->locate($name) ?? [null, null, null];
        $groups = $node === null ? [] : $node->attrGroups;
        foreach ($node === null ? [] : $node->getMethods() as $method) {
            array_push($groups, ...$method->attrGroups);
        }
        foreach ($groups as $group) {
            foreach ($group->attrs as $attribute) {
                if (preg_match('~\\\\As(Message|MessageHandler|EventListener|DoctrineListener|EntityListener)$~', $attribute->name->toString()) === 1) {
                    return true;
                }
            }
        }
        return $node instanceof Stmt\Class_ && preg_grep('~(EventSubscriber|MessageHandler)Interface$~', array_map(static fn (Node\Name $interface) => $interface->toString(), $node->implements)) !== [];
    }

    /** Whether a class is written in the project, not in a package. */
    public function isOwn(string $name): bool
    {
        $found = $this->locate(ltrim($name, '\\'));
        return $found !== null && !str_contains($found[0], '/vendor/');
    }

    /** The full name of a class that a comment in a file names, by the `use` statements there. */
    public function resolveName(string $name, string $file): string
    {
        if ($name[0] === '\\') {
            return substr($name, 1);
        }
        [$first, $rest] = [...explode('\\', $name, 2), null];
        $namespace = '';
        $finder = new NodeFinder();
        $statements = $this->load($file)['statements'];
        foreach ($finder->find($statements, static fn (Node $node) => $node instanceof Stmt\Use_ || $node instanceof Stmt\GroupUse || $node instanceof Stmt\Namespace_) as $node) {
            if ($node instanceof Stmt\Namespace_) {
                $namespace = $node->name === null ? '' : "{$node->name}\\";
                continue;
            }
            foreach ($node instanceof Stmt\Use_ || $node instanceof Stmt\GroupUse ? $node->uses : [] as $use) {
                $kind = $node->type === Stmt\Use_::TYPE_UNKNOWN ? $use->type : $node->type;
                if ($kind === Stmt\Use_::TYPE_NORMAL && strcasecmp($use->getAlias()->toString(), $first) === 0) {
                    return ($node instanceof Stmt\GroupUse ? "{$node->prefix}\\" : '') . $use->name . ($rest === null ? '' : "\\{$rest}");
                }
            }
        }
        return $namespace . $name;
    }

    /** What a scenario can do about a class that is not there. */
    public function adviseBind(string $name): string
    {
        return $this->hasScenario ? ". The scenario can give a class to use instead: #[Bind({$name}::class, YourClass::class)]" : '';
    }

    /** Whether PHP itself or one of its extensions declares a class. */
    public static function isOfPhp(string $name): bool
    {
        return (class_exists($name, false) || interface_exists($name, false)) && (new \ReflectionClass($name))->isInternal();
    }

    /** @var array<string, bool> */
    private array $ofFramework = [];

    /** Whether the model has a stand-in for the framework a class belongs to. */
    public function isFrameworkName(string $name): bool
    {
        if (isset($this->ofFramework[$name])) {
            return $this->ofFramework[$name];
        }
        $short = ltrim($name, '\\');
        foreach (self::STUBS as $prefix => $_) {
            if (self::isNamed($short, $prefix)) {
                return $this->ofFramework[$name] = true;
            }
        }
        return $this->ofFramework[$name] = false;
    }

    public function findFunction(string $name): ?FunctionDef
    {
        $key = strtolower(ltrim($name, '\\'));
        $known = $this->functions[$key] ?? null;
        // One that was not found may be in a file that was loaded since.
        if ($known === null || ($known[0] === null && $known[1] !== count($this->files))) {
            $found = $known === null ? $this->searchFunction($key) : $this->searchLater($key, $known[1]);
            $known = $this->functions[$key] = [$found, count($this->files)];
        }
        return $known[0];
    }

    /** One that was not found can only be in a file that was loaded since then. */
    private function searchLater(string $key, int $count): ?FunctionDef
    {
        if (isset($this->declaredFunctions[$key])) {
            return $this->declaredFunctions[$key];
        }
        foreach (array_slice($this->files, $count, null, true) as $file => $content) {
            if (isset($content['functions'][$key]) && (!$this->declares || str_starts_with($file, self::getStubDirectory() . '/'))) {
                return $content['functions'][$key];
            }
        }
        return null;
    }

    private function searchFunction(string $key): ?FunctionDef
    {
        $this->readComposer();
        $this->useStubsOf($key);
        // Of a whole application they are those of its packages, and not what stands for them.
        if (isset($this->declaredFunctions[$key])) {
            return $this->declaredFunctions[$key];
        }
        if ($this->declares) {
            foreach ($this->files as $file => $content) {
                if (isset($content['functions'][$key]) && str_starts_with($file, self::getStubDirectory() . '/')) {
                    return $content['functions'][$key];
                }
            }
            return null;
        }
        foreach ([$this->mainFile, ...$this->functionFiles, ...($this->isWhole ? $this->packageFiles : [])] as $file) {
            if (isset($this->load($file)['functions'][$key])) {
                return $this->load($file)['functions'][$key];
            }
        }
        foreach (array_keys($this->files) as $file) {
            if (isset($this->files[$file]['functions'][$key])) {
                return $this->files[$file]['functions'][$key];
            }
        }
        foreach ($this->packageFiles as $file) {
            if (isset($this->load($file)['functions'][$key])) {
                return $this->load($file)['functions'][$key];
            }
        }
        return null;
    }

    /** Functions and constants of an extension come with its classes. */
    private function useStubsOf(string $name): void
    {
        if (stripos($name, 'mysqli_') === 0) {
            $this->useStubs('mysqli.php');
        } elseif (preg_match('/^(header|session_|filter_(input|has_var)|http_response|setcookie|setrawcookie|fastcgi_|curl_(?!version)|mail$|opendir$|readdir$|rewinddir$|closedir$)/i', $name) === 1 || ($this->isWhole && preg_match('/^(gethostbyname|dns_get_record$|dns_check_record$|checkdnsrr$)/i', $name) === 1)) {
            $this->useStubs('web.php');
        } elseif (preg_match('/^(locale_(get|set)|numfmt_|datefmt_|msgfmt_|transliterator_|intl_)/i', $name) === 1) {
            $this->useStubs('intl.php');
        } elseif (preg_match('/^(date_(?!default_|parse)|timezone_)/i', $name) === 1) {
            // It is always in use, but not read before something of it is asked for.
            $this->load(self::getStubDirectory() . '/php.php');
        }
    }

    /** @var array<string, string> the file whose own code defines a constant */
    private array $defining = [];

    /** The file of a library that defines a constant beside its class, as it does when PHP loads the class. */
    public function findDefining(string $name): ?string
    {
        return $this->defining[$name] ?? null;
    }

    /**
     * @param array<Node> $statements
     * @return list<string> what define() is called with, outside of functions
     */
    private static function findDefines(array $statements): array
    {
        $names = [];
        foreach ($statements as $statement) {
            if ($statement instanceof Stmt\Namespace_ || $statement instanceof Stmt\If_ || $statement instanceof Stmt\ElseIf_ || $statement instanceof Stmt\Else_) {
                array_push($names, ...self::findDefines([...$statement->stmts, ...($statement instanceof Stmt\If_ ? array_filter([...$statement->elseifs, $statement->else]) : [])]));
                continue;
            }
            $call = $statement instanceof Stmt\Expression ? $statement->expr : null;
            while ($call instanceof Expr\BinaryOp) {
                $call = $call->right; // defined('A') or define('A', 1)
            }
            $name = $call instanceof Expr\FuncCall && $call->name instanceof Node\Name && $call->name->toLowerString() === 'define' ? $call->args[0] ?? null : null;
            if ($name instanceof Node\Arg && $name->value instanceof Node\Scalar\String_) {
                $names[] = $name->value->value;
            }
        }
        return $names;
    }

    /** @var array<string, Expr> */
    private array $constants = [];
    /** @var array<string, int> those that were not found, and how many files there were */
    private array $lacking = [];

    public function findConstant(string $name): ?Expr
    {
        if (isset($this->constants[$name])) {
            return $this->constants[$name];
        }
        $count = count($this->files);
        if (($this->lacking[$name] ?? null) === $count) {
            return null;
        }
        $this->useStubsOf($name);
        foreach ($this->files as $file) {
            if (isset($file['constants'][$name])) {
                return $this->constants[$name] = $file['constants'][$name];
            }
        }
        $this->lacking[$name] = count($this->files);
        return null;
    }

    /**
     * The files of PHP that a web server would run in a directory: those that do something, and do not only declare.
     *
     * @return list<string> from that directory
     */
    public function listPages(string $directory): array
    {
        $pages = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), static fn (\SplFileInfo $file) => !$file->isDir() || preg_match('/^(vendor|node_modules|\..*|tests?|var|storage)$/', $file->getFilename()) !== 1));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            foreach ($this->getIncluded($file->getPathname())[0] as $statement) {
                if (!$statement instanceof Stmt\ClassLike && !$statement instanceof Stmt\Function_ && !$statement instanceof Stmt\Use_ && !$statement instanceof Stmt\Declare_ && !$statement instanceof Stmt\Nop && !$statement instanceof Stmt\Namespace_ && !$statement instanceof Stmt\Return_) {
                    $pages[] = substr($file->getPathname(), strlen($directory) + 1);
                    break;
                }
            }
        }
        sort($pages);
        return $pages;
    }

    public function usesStubs(string $file): bool
    {
        return isset($this->stubsWanted[$file]);
    }

    /** Loads the stubs of a framework, whose helper functions may be called without naming any class. */
    public function useStubs(string $file): void
    {
        $path = self::getStubDirectory() . "/{$file}";
        if (!isset($this->stubsInUse[$file]) && is_file($path) && (!$this->isWhole || in_array($file, self::PACKAGE_FREE, true))) {
            $this->stubsInUse[$file] = true;
            $this->load($path);
        }
    }

    /** @return array{string, string, Stmt\ClassLike}|null file, full name, declaration */
    private function locate(string $name): ?array
    {
        $key = strtolower($name);
        if (($class = HostObjects::findClass($name)) !== null && ($this->usesHost || $class === HostObjects::NUMBER)) {
            $file = HostObjects::getFile($class);
            return [$file, ...$this->load($file, isset($this->files[$file]) ? null : HostObjects::declareClass($class))['classes'][$key]];
        }
        if ($this->isWhole && preg_match(self::BORDERS, $name) !== 1) {
            foreach ($this->getCandidates($name) as $file) {
                // A polyfill is for a PHP that does not have the class.
                if (!str_contains($file, '/polyfill-') && is_file($file) && isset($this->load($file)['classes'][$key])) {
                    return [$file, ...$this->load($file)['classes'][$key]];
                }
            }
        }
        if ($this->isWhole && preg_match(self::BORDERS, $name) === 1 && preg_match('/^(?:symfony|illuminate|guzzlehttp|debugkit)\\\\(?!.*(?:_|\\\\shared(?:tags|store)|\\\\systempool)$)/', $key) === 1) {
            // Code asks whether a package is there by one of its classes.
            $isInstalled = false;
            foreach ($this->getCandidates($name) as $file) {
                $isInstalled = $isInstalled || ($file !== $this->mainFile && is_file($file));
            }
            if (!$isInstalled) {
                return null;
            }
        }
        if ($this->isWhole) {
            $file = self::getStubDirectory() . '/borders.php';
            if (isset($this->load($file)['classes'][$key])) {
                return [$file, ...$this->load($file)['classes'][$key]];
            }
        }
        if ($this->hasDisk && in_array($key, self::FILES, true)) {
            $file = self::getStubDirectory() . '/files.php';
            return [$file, ...$this->load($file)['classes'][$key]];
        }
        foreach (['php.php' => '', 'spl.php' => '', 'reflection.php' => '', 'dates.php' => '', 'dom.php' => '', 'web.php' => '', 'mysqli.php' => '', 'intl.php' => '', 'uri.php' => ''] + array_flip(array_unique(array_values(self::STUBS))) as $file => $_) {
            $prefix = $file === 'php.php' || ($file === 'spl.php' && str_contains(self::SPL, " {$key} ")) || ($file === 'dates.php' && (str_starts_with($key, 'date') || str_starts_with($key, 'tlaphp\\php\\'))) || ($file === 'dom.php' && str_starts_with($key, 'dom')) || ($file === 'mysqli.php' && str_starts_with($key, 'mysqli')) || ($file === 'uri.php' && PHP_VERSION_ID >= 80500 && str_starts_with($key, 'uri\\')) || ($file === 'web.php' && in_array($key, ['tlaphp\\php\\app\\page', 'curlhandle', 'gdimage', 'opensslasymmetrickey'], true)) || ($file === 'intl.php' && in_array($key, ['locale', 'numberformatter', 'intldateformatter', 'messageformatter', 'collator', 'transliterator', 'intlexception', 'tlaphp\\php\\intlobject'], true)) || ($file === 'reflection.php' && (str_starts_with($key, 'reflect') || $key === 'propertyhooktype'));
            foreach (self::STUBS as $candidate => $stub) {
                $prefix = $prefix || ($stub === $file && self::isNamed($name, $candidate));
            }
            if ($prefix && is_file(self::getStubDirectory() . "/{$file}") && (!$this->isWhole || in_array($file, self::PACKAGE_FREE, true))) {
                $this->useStubs((string) $file);
                $entry = $this->load(self::getStubDirectory() . "/{$file}")['classes'][$key] ?? null;
                if ($entry !== null) {
                    $real = $this->prefersRealCode ? $this->getRealFile($name) : null;
                    if ($real !== null) {
                        $this->replaced[$entry[0]] = true;
                        return [$real, ...$this->load($real)['classes'][$key]];
                    }
                    return [self::getStubDirectory() . "/{$file}", ...$entry];
                }
            }
        }
        foreach ($this->files as $file => $content) {
            if (isset($content['classes'][$key]) && (!$this->declares || str_starts_with($file, self::getStubDirectory() . '/'))) {
                return [$file, ...$content['classes'][$key]];
            }
        }
        foreach ($this->declares ? [] : $this->getCandidates($name) as $file) {
            if ((is_file($file) || $file === $this->mainFile) && isset($this->load($file)['classes'][$key])) {
                return [$file, ...$this->load($file)['classes'][$key]];
            }
        }
        return $this->isWhole || !$this->declares ? $this->locateIncluded($key) : null;
    }

    /**
     * A class that is in no file of its own: one of another file includes it, before its class that needs this one.
     *
     * @return array{string, string, Stmt\ClassLike}|null
     */
    private function locateIncluded(string $key): ?array
    {
        // What is included may include more.
        while (($files = array_diff_key($this->files, $this->searched)) !== []) {
            foreach ($files as $file => $content) {
                $this->searched[$file] = true;
                foreach ($content['statements'] as $statement) {
                    foreach ($statement instanceof Stmt\Namespace_ ? $statement->stmts : [$statement] as $one) {
                        $path = $one instanceof Stmt\Expression && $one->expr instanceof Expr\Include_ ? $one->expr->expr : null;
                        // Either of two files, as Carbon has them for two versions of an interface.
                        foreach ($path instanceof Expr\Ternary ? [$path->if, $path->else] : [$path] as $path) {
                            $included = $path === null ? null : self::toIncludedPath($path, $file);
                            if ($included !== null && str_ends_with($included, '.php') && !str_ends_with($included, '/vendor/autoload.php') && is_file($included)) {
                                $this->load($included);
                            }
                        }
                    }
                }
            }
        }
        foreach ($this->files as $file => $content) {
            if (isset($content['classes'][$key])) {
                return [is_file($file) ? (string) realpath($file) : $file, ...$content['classes'][$key]];
            }
        }
        return null;
    }

    /** The file that `__DIR__ . '/A.php'`, `dirname(__DIR__) . '/A.php'` or `'A.php'` names, or null for something else. */
    private static function toIncludedPath(Expr $path, string $file): ?string
    {
        return match (true) {
            $path instanceof Expr\BinaryOp\Concat && ($left = self::toIncludedPath($path->left, $file)) !== null && $path->right instanceof Node\Scalar\String_ => $left . $path->right->value,
            $path instanceof Node\Scalar\MagicConst\Dir => dirname($file),
            $path instanceof Node\Scalar\MagicConst\File => $file,
            $path instanceof Node\Scalar\String_ => str_starts_with($path->value, '/') ? $path->value : dirname($file) . "/{$path->value}",
            $path instanceof Expr\FuncCall && $path->name instanceof Node\Name && strtolower($path->name->toString()) === 'dirname' && isset($path->args[0]) && $path->args[0] instanceof Node\Arg
                && ($inner = self::toIncludedPath($path->args[0]->value, $file)) !== null => dirname($inner, isset($path->args[1]) && $path->args[1] instanceof Node\Arg && $path->args[1]->value instanceof Node\Scalar\Int_ ? max(1, $path->args[1]->value->value) : 1),
            default => null,
        };
    }

    /**
     * The file of a framework's class that could run instead of its stub: it is
     * in the project, and the stub talks to nothing that only a scenario has,
     * such as a database.
     */
    public function getRealFile(string $name): ?string
    {
        $key = strtolower(ltrim($name, '\\'));
        if (!isset($this->realFiles[$key])) {
            $this->realFiles[$key] = '';
            if (!$this->isWorldly($key)) {
                foreach ($this->getCandidates(ltrim($name, '\\')) as $file) {
                    if (is_file($file) && isset($this->load($file)['classes'][$key])) {
                        $this->realFiles[$key] = $file;
                        break;
                    }
                }
            }
        }
        return $this->realFiles[$key] === '' ? null : $this->realFiles[$key];
    }

    /**
     * The files that vendor/autoload.php includes, in its order, without those for a PHP older than this one.
     *
     * @return list<string>
     */
    public function getAutoloadedFiles(): array
    {
        $files = array_merge($this->packageFiles, $this->functionFiles);
        $real = array_flip($files);
        $listed = [];
        if (preg_match_all("~=> \\$(vendorDir|baseDir) \\. '([^']+)'~", (string) @file_get_contents("{$this->root}/vendor/composer/autoload_files.php"), $found, PREG_SET_ORDER) > 0) {
            foreach ($found as [, $from, $path]) {
                $path = $this->root . ($from === 'vendorDir' ? '/vendor' : '') . $path;
                if (isset($real[$path])) {
                    $listed[] = $path;
                }
            }
        }
        return array_values(array_filter($listed === [] ? $files : $listed, static fn (string $file) => !str_contains($file, '/polyfill-')));
    }

    /** @return list<string> the classes that have a stub, but whose real code is used */
    public function getReplaced(): array
    {
        return array_keys($this->replaced);
    }

    /** Whether a class has no stub that could be left out. */
    private function isWorldly(string $key): bool
    {
        $entry = null;
        foreach (self::STUBS as $prefix => $stub) {
            if ($stub !== 'carbon.php' && self::isNamed($key, $prefix) && is_file(self::getStubDirectory() . "/{$stub}")) {
                $entry ??= $this->load(self::getStubDirectory() . "/{$stub}")['classes'][$key] ?? null;
            }
        }
        if ($entry === null) {
            return true;
        }
        $finder = new NodeFinder();
        // Without an application only a facade misses the container: other objects were made by hand.
        $neutral = str_contains($key, '\\facades\\') ? self::NEUTRAL : [...self::NEUTRAL, 'Php\\Container', 'classes_in', 'is_stub'];
        $isUsed = static fn (Node $node) => $node instanceof Node\Name && str_starts_with($node->toString(), 'TlaPhp\\') && !in_array(substr($node->toString(), 7), $neutral, true);
        if ($finder->findFirst([$entry[1]], $isUsed) !== null) {
            return true;
        }
        $parents = $entry[1] instanceof Stmt\Class_ && $entry[1]->extends !== null ? [$entry[1]->extends] : [];
        foreach ($entry[1]->getTraitUses() as $use) {
            array_push($parents, ...$use->traits);
        }
        foreach ($parents as $parent) {
            if ($this->isFrameworkName($parent->toString()) && $this->isWorldly($parent->toLowerString())) {
                return true;
            }
        }
        return false;
    }

    /** @return iterable<string> */
    private function getCandidates(string $name): iterable
    {
        $this->readComposer();
        yield $this->mainFile;
        foreach ($this->prefixes ?? [] as [$prefix, $directory]) {
            if ($prefix === '' || str_starts_with($name, $prefix)) {
                yield $directory . '/' . str_replace('\\', '/', substr($name, strlen($prefix))) . '.php';
            }
        }
        $position = strrpos($name, '\\');
        foreach ($this->oldPrefixes as [$prefix, $directory]) {
            if ($prefix === '' || str_starts_with($name, $prefix)) {
                yield $directory . '/' . ($position === false ? '' : str_replace('\\', '/', substr($name, 0, $position + 1))) . str_replace('_', '/', $position === false ? $name : substr($name, $position + 1)) . '.php';
            }
        }
        yield dirname($this->mainFile) . '/' . ($position === false ? $name : substr($name, $position + 1)) . '.php';
        $this->mapped ??= $this->readClassmap();
        if (isset($this->mapped[strtolower($name)])) {
            yield $this->mapped[strtolower($name)];
        }
    }

    private function readComposer(): void
    {
        if ($this->prefixes !== null) {
            return;
        }
        $this->prefixes = [];
        $this->addPackage($this->root, self::readJson("{$this->root}/composer.json"), ['autoload', 'autoload-dev']);
        $installed = self::readJson("{$this->root}/vendor/composer/installed.json");
        foreach ($installed['packages'] ?? $installed as $package) {
            if (is_array($package) && isset($package['name'])) {
                $this->addPackage("{$this->root}/vendor/{$package['name']}", $package, ['autoload']);
            }
        }
        if (is_file("{$this->root}/vendor/composer/InstalledVersions.php")) {
            // Composer writes it beside its autoloader. It belongs to no package.
            $this->prefixes[] = ['Composer\\', "{$this->root}/vendor/composer"];
        }
        // A package inside a larger repository may use the others there.
        for ($at = dirname($this->root); dirname($at) !== $at; $at = dirname($at)) {
            $this->addPackage($at, self::readJson("{$at}/composer.json"), ['autoload']);
        }
        usort($this->prefixes, static fn (array $a, array $b) => strlen($b[0]) <=> strlen($a[0]));
    }

    /** @return array<array-key, mixed> */
    private static function readJson(string $file): array
    {
        $data = @is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        return is_array($data) ? $data : [];
    }

    /**
     * @param array<array-key, mixed> $package
     * @param list<string> $sections
     */
    private function addPackage(string $directory, array $package, array $sections): void
    {
        foreach ($sections as $section) {
            foreach ((array) ($package[$section]['psr-4'] ?? []) as $prefix => $roots) {
                foreach ((array) $roots as $root) {
                    $this->prefixes[] = [(string) $prefix, rtrim("{$directory}/{$root}", '/')];
                }
            }
            foreach ((array) ($package[$section]['psr-0'] ?? []) as $prefix => $roots) {
                foreach ((array) $roots as $root) {
                    $this->oldPrefixes[] = [(string) $prefix, rtrim("{$directory}/{$root}", '/')];
                }
            }
            foreach ((array) ($package[$section]['classmap'] ?? []) as $path) {
                if ($directory === $this->root || $this->isWhole) {
                    $this->classmap[] = "{$directory}/{$path}";
                }
            }
            foreach ((array) ($package[$section]['files'] ?? []) as $path) {
                if ($directory === $this->root && is_file("{$directory}/{$path}")) {
                    $this->functionFiles[] = "{$directory}/{$path}";
                } elseif ($this->isWhole && is_file("{$directory}/{$path}")) {
                    $this->packageFiles[] = "{$directory}/{$path}";
                    // A polyfill has its functions in other files, for one version of PHP or another.
                    preg_match_all('~\b(?:require|include)(?:_once)?[\s(]+__DIR__\s*\.\s*[\'"]([^\'"]+)[\'"]~', (string) file_get_contents("{$directory}/{$path}"), $others);
                    foreach ($others[1] as $other) {
                        if (is_file(dirname("{$directory}/{$path}") . $other)) {
                            $this->packageFiles[] = dirname("{$directory}/{$path}") . $other;
                        }
                    }
                }
            }
        }
    }

    /** @return array<string, string> */
    private function readClassmap(): array
    {
        $map = [];
        foreach ($this->classmap as $path) {
            $files = is_file($path) ? [$path] : [];
            if (is_dir($path)) {
                foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS)) as $file) {
                    if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                        $files[] = $file->getPathname();
                    }
                }
            }
            foreach ($files as $file) {
                foreach (array_keys($this->load($file)['classes']) as $class) {
                    $map[$class] ??= $file;
                }
            }
        }
        return $map;
    }

    /** @return array{classes: array<string, array{string, Stmt\ClassLike}>, functions: array<string, FunctionDef>, constants: array<string, Expr>, returned: bool, isStrict: bool} */
    private function load(string $file, ?string $text = null): array
    {
        $path = isset($this->files[$file]) ? false : realpath($file);
        $file = $path === false ? $file : $path;
        if (isset($this->files[$file])) {
            return $this->files[$file];
        }
        $source = $text ?? ($file === $this->mainFile && $this->source !== null ? $this->source : @file_get_contents($file));
        if ($source === false) {
            throw new PhpSourceError('Cannot read this file', $file, 1);
        }
        if ($this->encodings !== null && !str_starts_with($file, self::getStubDirectory())) {
            $from = preg_match('/^<\?php\s*(?:(?:\/\/|#).*\s*)*declare\s*\(\s*encoding\s*=\s*["\']([\w-]+)/', $source, $match) === 1 ? $match[1] : $this->encodings[0];
            $source = $from === null ? $source : mb_convert_encoding($source, $this->encodings[1], $from);
        }
        try {
            $parser = (new ParserFactory())->createForNewestSupportedVersion();
            $statements = $parser->parse($source) ?? [];
            $statements = (new NodeTraverser(new NameResolver(null, ['preserveOriginalNames' => $this->findsDeprecated && !str_starts_with($file, self::getStubDirectory() . '/')])))->traverse($statements);
        } catch (Error $error) {
            throw new PhpSourceError($error->getRawMessage(), $file, max(1, $error->getStartLine()), 150);
        }
        if (str_starts_with($file, self::getStubDirectory() . '/') && str_contains($source, '@since ')) {
            $statements = self::dropNewer($statements);
        }
        $finder = new NodeFinder();
        if (preg_match('/__(NAMESPACE|TRAIT|PROPERTY)__/i', $source) === 1) {
            self::placeConstants($statements);
        }
        if ($this->findsDeprecated && preg_match('/declare\s*\([^)]*\bticks\b/i', $source) === 1 && !str_starts_with($file, self::getStubDirectory() . '/')) {
            $statements = Ticks::add($statements);
        }
        if (PHP_VERSION_ID >= 80400 && preg_match('/\b(min|max)\s*\(/i', $source) === 1 && preg_match('/^\s*(<\?php\s+)?namespace\b/mi', $source) === 1) {
            ShortCalls::mark($statements);
        }
        $isStrict = false;
        foreach ($finder->findInstanceOf($statements, Stmt\Declare_::class) as $declare) {
            foreach ($declare->declares as $item) {
                $isStrict = $isStrict || ($item->key->toLowerString() === 'strict_types' && $item->value instanceof Node\Scalar\Int_ && $item->value->value === 1);
            }
        }
        $content = ['statements' => $statements, 'classes' => [], 'functions' => [], 'constants' => [], 'returned' => false, 'isStrict' => $isStrict];
        $content['returned'] = $finder->findFirst($statements, static fn (Node $node) => $node instanceof Stmt\Return_) !== null && self::hasReturn($statements);
        foreach ($finder->findInstanceOf($statements, Stmt\ClassLike::class) as $class) {
            if ($class->namespacedName !== null) {
                $content['classes'][strtolower($class->namespacedName->toString())] = [$class->namespacedName->toString(), $class];
            }
            if ($class instanceof Stmt\Trait_) {
                foreach ([...$class->getMethods(), ...array_merge(...array_map(static fn (Stmt\Property $property) => $property->hooks, $class->getProperties()))] as $method) {
                    $method->setAttribute('trait', $class->namespacedName?->toString());
                }
            }
        }
        foreach ($finder->findInstanceOf($statements, Stmt\Function_::class) as $function) {
            $name = $function->namespacedName?->toString() ?? $function->name->toString();
            $content['functions'][strtolower($name)] = new FunctionDef($name, $function, $function->params, $function->returnType, $function->stmts, $file, $isStrict, self::isGenerator($function->stmts), $function->byRef);
        }
        foreach ($finder->findInstanceOf($statements, Stmt\Const_::class) as $constants) {
            foreach ($constants->consts as $constant) {
                $content['constants'][$constant->namespacedName?->toString() ?? $constant->name->toString()] = $constant->value;
            }
        }
        // It defines them only when PHP does not have them, and its functions are found without running the file.
        foreach (str_contains($file, '/polyfill-') ? $finder->findInstanceOf($statements, Expr\FuncCall::class) : [] as $call) {
            $arguments = $call->name instanceof Node\Name && $call->name->toLowerString() === 'define' ? $call->args : [];
            if (($arguments[0] ?? null) instanceof Node\Arg && $arguments[0]->value instanceof Node\Scalar\String_ && ($arguments[1] ?? null) instanceof Node\Arg) {
                $content['constants'][$arguments[0]->value->value] ??= $arguments[1]->value;
            }
        }
        if ($this->isWhole) {
            foreach (self::findDefines($statements) as $name) {
                $this->defining[$name] ??= $file;
            }
        }
        if ($this->findsDeprecated && !str_starts_with($file, self::getStubDirectory() . '/')) {
            $content['deprecated'] = Deprecations::find($statements, $parser->getTokens(), $file);
        }
        foreach (array_keys($content['classes']) as $key) {
            if (($this->classes[$key] ?? null) === false) {
                // It was asked for before this file was included.
                unset($this->classes[$key]);
            }
        }
        return $this->files[$file] = $content;
    }

    /**
     * Takes out of a stub what this PHP does not have yet: its comment says `@since 8.5`.
     *
     * @param array<Stmt> $statements
     * @return array<Stmt>
     */
    private static function dropNewer(array $statements): array
    {
        $kept = [];
        foreach ($statements as $statement) {
            if (preg_match('/@since (\d+)\.(\d+)/', (string) $statement->getDocComment()?->getText(), $match) === 1 && PHP_VERSION_ID < 10000 * (int) $match[1] + 100 * (int) $match[2]) {
                continue;
            }
            if ($statement instanceof Stmt\ClassLike || $statement instanceof Stmt\Namespace_) {
                $statement->stmts = self::dropNewer($statement->stmts);
            }
            $kept[] = $statement;
        }
        return $kept;
    }

    /**
     * Writes into `__NAMESPACE__`, `__TRAIT__` and `__PROPERTY__` where they are.
     *
     * @param array<Stmt> $statements
     */
    private static function placeConstants(array $statements): void
    {
        foreach ((new NodeFinder())->find($statements, static fn (Node $node) => $node instanceof Stmt\Namespace_ || $node instanceof Stmt\Trait_) as $node) {
            $name = $node instanceof Stmt\Namespace_ ? $node->name?->toString() ?? '' : $node->namespacedName?->toString() ?? '';
            foreach ((new NodeFinder())->findInstanceOf($node->stmts, $node instanceof Stmt\Namespace_ ? Node\Scalar\MagicConst\Namespace_::class : Node\Scalar\MagicConst\Trait_::class) as $constant) {
                $constant->setAttribute($node instanceof Stmt\Namespace_ ? 'namespace' : 'trait', $name);
            }
        }
        foreach ((new NodeFinder())->findInstanceOf($statements, Stmt\Property::class) as $property) {
            $parts = [[$property->attrGroups, $property->props[0]], ...array_map(static fn (Node\PropertyItem $one) => [$one->default === null ? [] : [$one->default], $one], $property->props)];
            foreach ($property->hooks as $hook) {
                $parts[] = [[...$hook->attrGroups, ...$hook->params], $property->props[0]];
            }
            foreach ($parts as [$nodes, $one]) {
                foreach ((new NodeFinder())->findInstanceOf($nodes, Node\Scalar\MagicConst\Property::class) as $constant) {
                    $constant->setAttribute('property', $one->name->toString());
                }
            }
        }
    }

    /** As isGenerator(), for a closure that is made again and again. */
    public static function generates(Expr\Closure|Expr\ArrowFunction $closure): bool
    {
        $known = $closure->getAttribute('generates');
        if ($known === null) {
            $known = self::isGenerator($closure instanceof Expr\Closure ? $closure->stmts : [$closure->expr]);
            $closure->setAttribute('generates', $known);
        }
        return $known;
    }

    /** @param array<Node>|null $body */
    public static function isGenerator(?array $body): bool
    {
        foreach ($body ?? [] as $node) {
            if ($node instanceof Expr\Yield_ || $node instanceof Expr\YieldFrom) {
                return true;
            }
            if ($node instanceof Node\FunctionLike || $node instanceof Stmt\ClassLike) {
                continue;
            }
            foreach ($node->getSubNodeNames() as $name) {
                $children = is_array($node->{$name}) ? $node->{$name} : [$node->{$name}];
                if (self::isGenerator(array_filter($children, static fn (mixed $child) => $child instanceof Node))) {
                    return true;
                }
            }
        }
        return false;
    }

    /** @return list<string> the variables an arrow function names */
    public static function findVariables(Expr\ArrowFunction $function): array
    {
        $known = $function->getAttribute('variables');
        if ($known === null) {
            $known = [];
            foreach ((new NodeFinder())->findInstanceOf([$function->expr], Expr\Variable::class) as $variable) {
                $known[] = is_string($variable->name) ? $variable->name : '';
            }
            $function->setAttribute('variables', $known);
        }
        return $known;
    }

    /** A class written as `new class { ... }`. */
    public function addAnonymous(Stmt\Class_ $node, string $file): ClassDef
    {
        [$name, $found] = $this->nameAnonymous($node, $file);
        return $found ?? $this->classes[strtolower($name)] = $this->build($name, $node, $file);
    }

    /** Has classes without a name be called as PHP calls them. */
    public function nameFully(): void
    {
        $this->namesFully = true;
        $this->numbers = new \WeakMap();
    }

    /**
     * Numbers the classes of a file as PHP does when it compiles it: those without a name, and those that it cannot declare yet.
     *
     * @param array<Node> $nodes
     * @param array<int, true> $done the declarations that need no number, by object id
     */
    public function numberClasses(array $nodes, array $done): void
    {
        foreach ($nodes as $node) {
            $isClass = $node instanceof Stmt\ClassLike;
            if ($isClass && $node->name === null && $this->numbers !== null) {
                $this->numbers[$node] = $this->nextNumber++;
            }
            foreach ($node->getSubNodeNames() as $name) {
                $part = $node->$name;
                if ($part instanceof Node || is_array($part)) {
                    $this->numberClasses(array_filter(is_array($part) ? $part : [$part], static fn (mixed $one) => $one instanceof Node), $done);
                }
            }
            if ($isClass && $node->name !== null && !isset($done[spl_object_id($node)])) {
                $this->nextNumber++;
            }
        }
    }

    public static function isAnonymous(string $class): bool
    {
        return str_contains($class, '@');
    }

    /** The name of a class as most messages show it: that of one without a name ends before the place where it is written. */
    public static function shorten(string $class): string
    {
        return str_starts_with($class, 'class@') ? 'class@anonymous' : explode("\0", $class, 2)[0];
    }

    /** @return array{string, ?ClassDef} the name of a class without one, which tells it from others on the same line, and the class once it is there */
    public function nameAnonymous(Stmt\Class_ $node, string $file): array
    {
        if ($this->namesFully) {
            $first = $node->extends ?? $node->implements[0] ?? null;
            $name = ($first?->toString() ?? 'class') . "@anonymous\0" . Interpreter::showFile($file) . ":{$node->getStartLine()}\$" . dechex($this->numbers[$node] ??= $this->nextNumber++);
            $found = $this->classes[strtolower($name)] ?? null;
            return [$name, $found instanceof ClassDef ? $found : null];
        }
        $name = $first = 'class@' . basename($file) . ':' . $node->getStartLine();
        for ($number = 1; ($found = $this->classes[strtolower($name)] ?? null) instanceof ClassDef && $found->node !== $node; $number++) {
            $name = "{$first}\${$number}";
        }
        return [$name, $found instanceof ClassDef ? $found : null];
    }

    /** @return list<FunctionDef> the functions that a file declares */
    public function getFunctionsOf(string $file): array
    {
        return array_values($this->load($file)['functions']);
    }

    /**
     * A class that stands for functions that belong to none.
     *
     * @param array<string, FunctionDef> $functions by lowercase name
     */
    public function addFunctions(array $functions, string $file): ClassDef
    {
        $name = 'the functions of ' . basename($file);
        $first = $functions[array_key_first($functions)] ?? throw new \LogicException('There are no functions');
        $class = new ClassDef($name, $name, $file, new Stmt\Class_(null, [], $first->node->getAttributes()), null, false, $first->isStrict);
        $class->methods = $functions;
        $this->found = [];
        return $this->classes[strtolower($name)] = $class;
    }

    public function build(string $name, Stmt\ClassLike $node, string $file): ClassDef
    {
        $need = function (Node\Name $other) use ($name, $file): ClassDef {
            return $this->nearly[$other->toLowerString()] ?? $this->find($other->toString()) ?? throw new PhpSourceError(
                self::isOfPhp($other->toString()) ? "{$name} needs {$other->toString()} of PHP, which is not modelled" :
                "{$name} needs {$other->toString()}, which was not found" . ($this->isFrameworkName($other->toString()) ? '; the framework adapters do not model it' : '') . $this->adviseBind($other->toString()),
                $file,
                $other->getStartLine(),
            );
        };
        $parent = $node instanceof Stmt\Class_ && $node->extends !== null ? $need($node->extends) : null;
        $position = strrpos($name, '\\');
        $class = new ClassDef(
            $name,
            $node->name === null ? ($this->namesFully ? $name : 'class@anonymous') : ($position === false ? $name : substr($name, $position + 1)),
            $file,
            $node,
            $parent,
            str_starts_with($file, self::getStubDirectory() . '/') && !HostObjects::isFile($file),
            $this->load($file)['isStrict'],
        );
        if ($parent !== null) {
            $class->methods = $parent->methods;
            $class->properties = $parent->properties;
            $class->slots = $parent->slots;
            $class->shadowed = $parent->shadowed;
            $class->constants = $parent->constants;
            $class->ancestors = $parent->ancestors;
            $class->traits = $parent->traits;
        }
        $interfaces = $node instanceof Stmt\Class_ || $node instanceof Stmt\Enum_ ? $node->implements : ($node instanceof Stmt\Interface_ ? $node->extends : []);
        if ($node instanceof Stmt\Enum_) {
            $interfaces[] = new Node\Name\FullyQualified($node->scalarType === null ? 'UnitEnum' : 'BackedEnum');
        }
        foreach ($interfaces as $interface) {
            if ($this->isWhole && $class->isStub && !isset($this->nearly[$interface->toLowerString()]) && $this->find($interface->toString()) === null) {
                continue; // it came with a later version of the framework than the one that is installed
            }
            $other = $need($interface);
            $class->ancestors += $other->ancestors;
            $class->constants += $other->constants;
            if ($node instanceof Stmt\Interface_) {
                $class->properties += $other->properties;
            }
            foreach ($other->methods as $key => $method) {
                $class->methods[$key] ??= $method;
            }
        }
        $class->ancestors[strtolower($name)] = true;
        foreach ($node->stmts as $statement) {
            if ($statement instanceof Stmt\TraitUse) {
                $this->useTraits($class, $statement, $need);
            }
        }
        $this->addMembers($class, $node, $class);
        if ($node->getTraitUses() !== [] && !$node instanceof Stmt\Trait_) {
            // The properties of traits come after those that the class itself declares.
            $written = [];
            foreach ($node->getProperties() as $statement) {
                foreach ($statement->props as $property) {
                    $written[$property->name->toString()] = true;
                }
            }
            foreach ($node->getMethod('__construct')->params ?? [] as $param) {
                if (($param->flags !== 0 || $param->hooks !== []) && $param->var instanceof Node\Expr\Variable && is_string($param->var->name)) {
                    $written[$param->var->name] = true;
                }
            }
            $isOld = static fn (PropertyDef $property, string $key) => $property->class !== $class || (isset($parent->slots[$key]) && $parent->slots[$key]->visibility !== 'private');
            $isWritten = static fn (PropertyDef $property) => isset($written[$property->name]);
            $class->slots = array_filter($class->slots, $isOld, ARRAY_FILTER_USE_BOTH) + array_filter($class->slots, $isWritten) + $class->slots;
        }
        // PHP lists the methods of a class before those it inherits.
        $own = array_intersect_key(array_flip(array_map(static fn (Stmt\ClassMethod $method) => $method->name->toLowerString(), $node->getMethods())), $class->methods);
        $own = array_replace($own, array_intersect_key($class->methods, $own));
        $own += array_filter($class->methods, static fn (FunctionDef $method) => $method->class === $class);
        $class->methods = $own + $class->methods;
        if ($class->getMethod('__toString') !== null && !$node instanceof Stmt\Trait_) {
            $class->ancestors['stringable'] = true;
        }
        return $class;
    }

    private function addMembers(ClassDef $class, Stmt\ClassLike $node, ClassDef $owner): void
    {
        $isReadonly = $node instanceof Stmt\Class_ && $node->isReadonly();
        foreach ($node->stmts as $statement) {
            if ($statement instanceof Stmt\EnumCase) {
                $class->cases[$statement->name->toString()] = $statement->expr;
            } elseif ($statement instanceof Stmt\ClassConst) {
                foreach ($statement->consts as $constant) {
                    $class->constants[$constant->name->toString()] = [$constant->value, $class, $statement];
                }
            } elseif ($statement instanceof Stmt\Property) {
                foreach ($statement->props as $property) {
                    $this->addProperty($class, $property->name->toString(), $statement->type, $property->default, $statement->flags, $isReadonly || $statement->isReadonly(), $statement->attrGroups, $property->getStartLine(), $statement->hooks, $owner, $statement->getDocComment()?->getText());
                }
            } elseif ($statement instanceof Stmt\ClassMethod) {
                $class->methods[$statement->name->toLowerString()] = $this->makeMethod($class, $statement, $owner);
                foreach ($statement->name->toLowerString() === '__construct' ? $statement->params : [] as $param) {
                    if ($param->flags !== 0 || $param->hooks !== []) {
                        $this->addProperty($class, $param->var instanceof Expr\Variable && is_string($param->var->name) ? $param->var->name : '', $param->type, null, $param->flags, $isReadonly || ($param->flags & Modifiers::READONLY) !== 0, $param->attrGroups, $param->getStartLine(), $param->hooks, $owner, $param->getDocComment()?->getText());
                    }
                }
            }
        }
    }

    private function makeMethod(ClassDef $class, Stmt\ClassMethod $node, ClassDef $owner, ?string $name = null, ?string $visibility = null): FunctionDef
    {
        return new FunctionDef(
            $name ?? $node->name->toString(),
            $node,
            $node->params,
            $node->returnType ?? ($node->name->toLowerString() === '__tostring' && !$class->isStub ? new Node\Identifier('string', $node->getAttributes()) : null),
            $node->stmts,
            $owner->file,
            $owner->isStrict,
            self::isGenerator($node->stmts),
            $node->byRef,
            $class,
            $node->isStatic(),
            $visibility ?? self::getVisibility($node->flags),
        );
    }

    /**
     * @param array<Node\AttributeGroup> $attributes
     * @param array<Node\PropertyHook> $hooks
     */
    private function addProperty(ClassDef $class, string $name, ?Node $type, ?Expr $default, int $flags, bool $isReadonly, array $attributes, int $line, array $hooks, ClassDef $owner, ?string $doc): void
    {
        $inherited = $class->properties[$name] ?? null;
        if ($inherited !== null && $inherited->class === $class && !$this->declares) {
            // PHP stops when it loads such a class, and nothing of it runs.
            $this->requireSameProperty($class, $inherited, $type, $default, $flags, $isReadonly, $owner->file, $line);
        }
        $functions = [];
        foreach ($hooks as $hook) {
            $body = $hook->body instanceof Expr ? [new Stmt\Return_($hook->body, $hook->getAttributes())] : $hook->body;
            $isSet = $hook->name->toLowerString() === 'set';
            if ($isSet && $hook->body instanceof Expr) {
                $body = [new Stmt\Expression(new Expr\Assign(new Expr\PropertyFetch(new Expr\Variable('this'), $name), $hook->body), $hook->getAttributes())];
            }
            $params = $isSet && $hook->params === [] ? [new Node\Param(new Expr\Variable('value'), null, $type)] : $hook->params;
            $functions[$hook->name->toLowerString()] = new FunctionDef("\${$name}::{$hook->name}", $hook, $params, $isSet ? null : $type, $body, $owner->file, $owner->isStrict, !$isSet && self::isGenerator($body), $hook->byRef, $class);
        }
        $isBacked = $functions === [] || $default !== null;
        foreach ($functions as $function) {
            $isBacked = $isBacked || $function->readsOwnProperty($name);
        }
        if ($inherited !== null && $inherited->class !== $class && $inherited->visibility !== 'private') {
            $isBacked = $functions === [] || $isBacked || ($inherited->isBacked && !$inherited->class->node instanceof Stmt\Interface_);
            $functions += array_filter($inherited->hooks, static fn (FunctionDef $hook) => $hook->body !== null);
        }
        $visibility = self::getVisibility($flags);
        $class->properties[$name] = new PropertyDef(
            $name,
            $type,
            $default,
            $visibility,
            ($flags & Modifiers::PRIVATE_SET) !== 0 ? 'private' : (($flags & Modifiers::PROTECTED_SET) !== 0 ? 'protected' : $visibility),
            $isReadonly,
            ($flags & Modifiers::STATIC) !== 0,
            $class,
            $attributes,
            $line,
            $functions,
            $doc,
            $isBacked,
            $flags,
        );
        $this->addSlot($class, $inherited);
    }

    /** Gives the property that was added last its place in the objects of a class. */
    private function addSlot(ClassDef $class, ?PropertyDef $inherited): void
    {
        $property = $class->properties[array_key_last($class->properties)];
        if ($inherited !== null) {
            $property = $class->properties[$inherited->name];
            if ($inherited->visibility === 'private' && $inherited->class !== $class && !$inherited->isStatic) {
                // Code of the parent still sees its own.
                $key = "\0{$inherited->class->name}\0{$inherited->name}";
                $class->shadowed[$key] = $inherited;
                $slots = [];
                foreach ($class->slots as $other => $slot) {
                    $slots[$other === $inherited->name ? $key : $other] = $slot;
                }
                $class->slots = $slots;
            }
        }
        if (!$property->isStatic) {
            $class->slots[$property->name] = $property;
        }
    }

    /** A class again, after code ran that may have loaded it. */
    public function findAgain(string $name): ?ClassDef
    {
        $key = strtolower(ltrim($name, '\\'));
        if (($this->classes[$key] ?? null) === false) {
            unset($this->classes[$key]);
        }
        return $this->find($name);
    }

    /** A class may repeat a property of a trait only as the trait writes it. */
    private function requireSameProperty(ClassDef $class, PropertyDef $other, ?Node $type, ?Expr $default, int $flags, bool $isReadonly, string $file, int $line): void
    {
        $write = static function (?Node $type, ?Expr $default): array {
            $printer = new \PhpParser\PrettyPrinter\Standard();
            $value = $default === null ? ($type === null ? 'null' : '') : strtolower($printer->prettyPrintExpr($default));
            return [$type === null ? '' : strtolower($printer->prettyPrint([$type])), $value, preg_match('/[a-z_]\w*(::|\()/', $value) === 1];
        };
        [$ownType, $ownValue, $isOwnUnknown] = $write($type, $default);
        [$otherType, $otherValue, $isOtherUnknown] = $write($other->type, $other->default);
        $isSame = $ownType === $otherType && self::getVisibility($flags) === $other->visibility && $isReadonly === $other->isReadonly && (($flags & Modifiers::STATIC) !== 0) === $other->isStatic
            && ($ownValue === $otherValue || $isOwnUnknown || $isOtherUnknown);
        if (!$isSame) {
            throw new PhpSourceError("{$class->name} and a trait it uses define the same property (\${$other->name}) in a different way: PHP stops with a fatal error when it loads the class", $file, $line, 14);
        }
    }

    private static function getVisibility(int $flags): string
    {
        return ($flags & Modifiers::PRIVATE) !== 0 ? 'private' : (($flags & Modifiers::PROTECTED) !== 0 ? 'protected' : 'public');
    }

    private function useTraits(ClassDef $class, Stmt\TraitUse $use, \Closure $need): void
    {
        $excluded = [];
        foreach ($use->adaptations as $adaptation) {
            if ($adaptation instanceof Stmt\TraitUseAdaptation\Precedence) {
                foreach ($adaptation->insteadof as $other) {
                    $excluded[strtolower($other->toString())][$adaptation->method->toLowerString()] = true;
                }
            }
        }
        foreach ($use->traits as $name) {
            $trait = $need($name);
            $class->traits = [...$class->traits, $trait->name, ...$trait->traits];
            foreach ($trait->methods as $key => $method) {
                $node = $method->node;
                if (!$node instanceof Stmt\ClassMethod || $method->class === null) {
                    continue;
                }
                $make = fn (?string $alias, ?string $visibility, bool $isFinal = false) => new FunctionDef($alias ?? $method->name, $node, $method->params, $method->returnType, $method->body, $method->file, $method->isStrict, $method->isGenerator, $method->byRef, $class, $method->isStatic, $visibility ?? $method->visibility, $isFinal || $method->isFinal);
                foreach ($use->adaptations as $adaptation) {
                    if ($adaptation instanceof Stmt\TraitUseAdaptation\Alias && $adaptation->method->toLowerString() === $key
                        && ($adaptation->trait === null || strcasecmp($adaptation->trait->toString(), $trait->name) === 0)) {
                        $isFinal = ((int) $adaptation->newModifier & Modifiers::FINAL) !== 0;
                        $visibility = ((int) $adaptation->newModifier & ~Modifiers::FINAL) === 0 ? null : self::getVisibility($adaptation->newModifier);
                        if ($adaptation->newName !== null) {
                            $class->methods[$adaptation->newName->toLowerString()] = $make($adaptation->newName->toString(), $visibility, $isFinal);
                        } else {
                            $excluded[strtolower($trait->name)][$key] = true;
                            $class->methods[$key] = $make(null, $visibility, $isFinal);
                        }
                    }
                }
                $existing = $class->methods[$key] ?? null;
                if (!isset($excluded[strtolower($trait->name)][$key]) && ($method->body !== null || $existing === null)) {
                    $class->methods[$key] = $make(null, null);
                }
            }
            foreach ($trait->properties as $property) {
                $inherited = $class->properties[$property->name] ?? null;
                $class->properties[$property->name] = new PropertyDef($property->name, $property->type, $property->default, $property->visibility, $property->writeVisibility, $property->isReadonly, $property->isStatic, $class, $property->attributes, $property->line, array_map(static fn (FunctionDef $hook) => new FunctionDef($hook->name, $hook->node, $hook->params, $hook->returnType, $hook->body, $hook->file, $hook->isStrict, $hook->isGenerator, $hook->byRef, $class), $property->hooks), $property->doc, $property->isBacked, $property->flags);
                $this->addSlot($class, $inherited);
            }
            foreach ($trait->constants as $constant => [$expr, , $node]) {
                $class->constants[$constant] = [$expr, $class, $node];
            }
        }
    }
}
