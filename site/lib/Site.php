<?php

declare(strict_types=1);

namespace TlaPhp\Site;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\CommonMark\Node\Inline\Code;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\Table\TableExtension;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Inline\Newline;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;
use League\CommonMark\Node\StringContainerInterface;
use League\CommonMark\Parser\MarkdownParser;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\HtmlRenderer;
use League\CommonMark\Renderer\NodeRendererInterface;

final class Site
{
    private const string REPOSITORY = 'https://github.com/fatzin/tla-php';
    private const string URL = 'https://fatzin.github.io/tla-php/';
    private const string BUGS = 'bug-hunt/bugs.json';

    /** @var array<string, Page> by their file in the repository */
    private array $pages = [];
    /** @var list<string> */
    private array $problems = [];
    /** @var list<array{Page, string, string}> the page, where it leads, and the anchor */
    private array $anchors = [];

    public function __construct(private readonly string $root, private readonly string $out)
    {
    }

    /** @return list<string> what is wrong */
    public function build(): array
    {
        foreach ($this->find('docs') as $file) {
            $this->pages[$file] = new Page($file, (string) preg_replace(['~README\.md$~', '~\.md$~'], ['index.html', '.html'], $file));
        }
        foreach ($this->find('bug-hunt') as $file) {
            $this->pages[$file] = new Page($file, 'bugs/' . preg_replace(['~^bug-hunt/~', '~README\.md$~', '~\.md$~'], ['', 'index.html', '.html'], $file));
        }
        if (!isset($this->pages['docs/README.md'], $this->pages['bug-hunt/README.md'])) {
            return ['The pages were not found. They are listed by git, so this needs a clone of the repository.'];
        }
        $playground = new Playground($this->root, dirname(__DIR__));
        if ($playground->getProblems() !== []) {
            return $playground->getProblems();
        }
        // The table of bugs is the first page, so the text about Laravel and Symfony has a name of its own.
        $this->pages['bug-hunt/README.md'] = new Page('bug-hunt/README.md', 'bugs/laravel-symfony.html');
        foreach ($this->pages as $page) {
            $this->read($page);
        }
        $this->pages[self::BUGS] = $this->getBugsPage();
        foreach ($this->anchors as [$page, $source, $anchor]) {
            if (!in_array($anchor, array_column($this->pages[$source]->headings, 1), true)) {
                $this->problems[] = "{$page->source}: there is no #{$anchor} in {$source}";
            }
        }
        $menus = ['docs' => $this->getDocsMenu(), 'bugs' => $this->getBugsMenu()];
        foreach ($menus as $name => $menu) {
            $listed = array_merge(...array_values($menu));
            foreach ($this->pages as $source => $page) {
                if (str_starts_with($page->target, "{$name}/") && !isset($listed[$source]) && basename($source) !== 'README.md') {
                    $this->problems[] = "{$source} is not in the menu";
                }
            }
            $this->writePages($name, $menu, $listed);
        }
        $this->write('index.html', $this->render('home', ['root' => '', 'title' => 'TLA-PHP', 'description' => 'Finds the order of calls, requests and jobs that breaks a rule of your PHP code, by trying every one.', 'path' => ''] + $this->countBugs()));
        $this->writePlayground($playground);
        $this->checkFrontPage();
        $this->write('404.html', $this->render('missing', ['root' => '/tla-php/', 'title' => 'Not found', 'description' => '', 'path' => '404.html']));
        $this->write('search.json', json_encode($this->getSearchIndex(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $this->write('llms.txt', (string) file_get_contents("{$this->root}/llms.txt"));
        $this->write('.nojekyll', '');
        $paths = ['', 'playground.html', ...array_map(static fn (Page $page) => (string) preg_replace('~index\.html$~', '', $page->target), array_values($this->pages))];
        $this->write('sitemap.xml', "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n" . implode('', array_map(static fn (string $path) => '<url><loc>' . self::URL . "{$path}</loc></url>\n", $paths)) . "</urlset>\n");
        foreach (glob(dirname(__DIR__) . '/assets/*') ?: [] as $file) {
            $this->write('assets/' . basename($file), (string) file_get_contents($file));
        }
        echo count($this->pages) + 2, " pages in {$this->out}\n";
        return $this->problems;
    }

    /** @return list<string> the Markdown files that are in the repository */
    private function find(string $directory): array
    {
        exec('git -C ' . escapeshellarg($this->root) . ' ls-files --cached --others --exclude-standard -- ' . escapeshellarg("{$directory}/*.md"), $files);
        sort($files);
        return $files;
    }

    private function read(Page $page): void
    {
        $environment = new Environment(['html_input' => 'strip', 'allow_unsafe_links' => false]);
        $environment->addExtension(new CommonMarkCoreExtension());
        $environment->addExtension(new TableExtension());
        $environment->addRenderer(FencedCode::class, new class () implements NodeRendererInterface {
            public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
            {
                assert($node instanceof FencedCode);
                $language = $node->getInfoWords()[0] ?? '';
                return "<div class=\"code\" data-language=\"{$language}\"><pre tabindex=\"0\"><code>" . Highlighter::highlight(rtrim($node->getLiteral(), "\n"), $language) . '</code></pre></div>';
            }
        }, 10);
        $document = (new MarkdownParser($environment))->parse((string) file_get_contents("{$this->root}/{$page->source}"));
        $seen = [];
        $section = ['', '', ''];
        foreach ($document->children() as $block) {
            if ($block instanceof Heading) {
                $text = self::getText($block);
                if ($block->getLevel() === 1) {
                    $page->title = $text;
                    $section = ['', $text, ''];
                    continue;
                }
                // As GitHub names them, so that the links work in both places.
                $id = str_replace(' ', '-', (string) preg_replace('/[^\p{L}\p{N}_ -]/u', '', mb_strtolower($text)));
                $count = $seen[$id] = ($seen[$id] ?? -1) + 1;
                $id .= $count === 0 ? '' : "-{$count}";
                $block->data->set('attributes/id', $id);
                $page->headings[] = [$block->getLevel(), $id, $text];
                $page->sections[] = $section;
                $section = [$id, $text, ''];
                continue;
            }
            $text = self::getText($block);
            if ($page->description === '' && $block instanceof Paragraph) {
                $page->description = $text;
            }
            $section[2] = trim("{$section[2]} {$text}");
        }
        $page->sections[] = $section;
        foreach ($document->iterator() as $node) {
            if ($node instanceof Link) {
                $node->setUrl($this->resolve($page, $node->getUrl()));
            }
        }
        $html = (new HtmlRenderer($environment))->renderDocument($document)->getContent();
        $html = (string) preg_replace('~<h1>.*?</h1>\s*~s', '', $html, 1);
        $html = (string) preg_replace('~<(h[2-4]) id="([^"]+)">(.*?)</\1>~s', '<$1 id="$2"><a href="#$2">$3</a></$1>', $html);
        $page->html = str_replace(['<table>', '</table>'], ['<div class="table" tabindex="0"><table>', '</table></div>'], $html);
    }

    /** Where a link of the repository leads on the site. What is not a page of it is on GitHub. */
    private function resolve(Page $page, string $url): string
    {
        if (preg_match('~^(https?:|mailto:)~', $url) === 1) {
            return $url;
        }
        [$path, $anchor] = explode('#', $url, 2) + [1 => ''];
        $parts = [];
        foreach ($path === '' ? explode('/', $page->source) : explode('/', dirname($page->source) . "/{$path}") as $part) {
            if ($part === '..') {
                array_pop($parts);
            } elseif ($part !== '.' && $part !== '') {
                $parts[] = $part;
            }
        }
        $file = implode('/', $parts);
        if ($file === 'llms.txt') {
            return $page->toRoot() . 'llms.txt';
        }
        $target = $this->pages[$file] ?? $this->pages["{$file}/README.md"] ?? null;
        if ($target !== null) {
            if ($anchor !== '') {
                $this->anchors[] = [$page, $target->source, $anchor];
            }
            return ($path === '' ? '' : $page->toRoot() . $target->target) . ($anchor === '' ? '' : "#{$anchor}");
        }
        if (!file_exists("{$this->root}/{$file}")) {
            $this->problems[] = "{$page->source}: {$url} leads nowhere";
        }
        return self::REPOSITORY . (is_dir("{$this->root}/{$file}") ? '/tree/' : '/blob/') . "main/{$file}" . ($anchor === '' ? '' : "#{$anchor}");
    }

    private static function getText(Node $node): string
    {
        $text = '';
        foreach ($node->iterator() as $part) {
            if ($part instanceof Text || $part instanceof Code || $part instanceof FencedCode) {
                assert($part instanceof StringContainerInterface);
                $text .= $part->getLiteral();
            } elseif ($part instanceof Newline || ($part !== $node && $part instanceof \League\CommonMark\Node\Block\AbstractBlock)) {
                $text .= ' ';
            }
        }
        return trim((string) preg_replace('/\s+/', ' ', $text));
    }

    /** @return array<string, array<string, string>> the lists of docs/README.md: files and what they are called there */
    private function getDocsMenu(): array
    {
        $menu = [];
        $group = '';
        foreach (explode("\n", (string) file_get_contents("{$this->root}/docs/README.md")) as $line) {
            if (preg_match('/^\*\*(.+)\*\*$/', $line, $match) === 1) {
                $group = $match[1];
            } elseif (preg_match('/^- \[(.+?)\]\((.+?\.md)\)/', $line, $match) === 1 && isset($this->pages["docs/{$match[2]}"])) {
                $menu[$group]["docs/{$match[2]}"] = $match[1];
            }
        }
        return $menu;
    }

    /** @return array<string, int> what the front page says about them */
    private function countBugs(): array
    {
        $packages = json_decode((string) file_get_contents("{$this->root}/" . self::BUGS), true, flags: JSON_THROW_ON_ERROR)['packages'];
        $bugs = array_merge(...array_column($packages, 'bugs'));
        return ['bugCount' => count($bugs), 'packageCount' => count($packages), 'changeCount' => count(array_column($bugs, 'patch'))];
    }

    private function getBugsPage(): Page
    {
        $page = new Page(self::BUGS, 'bugs/index.html');
        $page->title = 'Bugs found';
        $packages = json_decode((string) file_get_contents("{$this->root}/" . self::BUGS), true, flags: JSON_THROW_ON_ERROR);
        $titles = [];
        foreach ($packages['packages'] as &$package) {
            foreach ($package['bugs'] as &$bug) {
                $bug['link'] = $this->resolve($page, $bug['page']);
                $bug['kind'] = isset($bug['pull']) ? 'sent' : (isset($bug['patch']) ? 'ready' : (isset($bug['upstream']) ? 'upstream' : 'open'));
                $bug['size'] = isset($bug['patch']) ? $this->getSize("{$this->root}/bug-hunt/pull-requests/{$bug['patch']}.patch") : null;
                $titles[] = "{$package['name']}: {$bug['title']}.";
            }
            unset($bug);
        }
        unset($package);
        $page->description = count($titles) . ' bugs in ' . count($packages['packages']) . ' PHP packages, found with TLA-PHP.';
        $page->sections[] = ['', '', implode(' ', $titles)];
        $page->html = $this->include('bugs', ['packages' => $packages['packages'], 'date' => $packages['date'], 'root' => $page->toRoot()]);
        return $page;
    }

    /** @return array{int, int} the lines that a patch adds and removes, without tests and change logs */
    private function getSize(string $file): array
    {
        $size = [0, 0];
        $isCode = false;
        foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (preg_match('~^(?:\+\+\+|---) (\S+)~', $line, $match) === 1) {
                $isCode = $match[1] === '/dev/null' ? $isCode : preg_match('~tests?/|\.md$~i', $match[1]) !== 1;
            } elseif ($isCode && $line !== '' && str_contains('+-', $line[0])) {
                $size[$line[0] === '+' ? 0 : 1]++;
            }
        }
        return $size;
    }

    /** @return array<string, array<string, string>> */
    private function getBugsMenu(): array
    {
        $menu = ['Bugs found' => [self::BUGS => 'All bugs', 'bug-hunt/README.md' => 'Laravel and Symfony', 'bug-hunt/more-frameworks/README.md' => 'Other frameworks', 'bug-hunt/reproductions/README.md' => 'Reproductions'], 'Changes' => ['bug-hunt/pull-requests/README.md' => 'Overview'], 'Reports' => []];
        foreach ($this->pages as $source => $page) {
            if ($source !== self::BUGS && str_starts_with($source, 'bug-hunt/') && basename($source) !== 'README.md') {
                $menu[str_starts_with($source, 'bug-hunt/pull-requests/') ? 'Changes' : 'Reports'][$source] = $page->title;
            }
        }
        return $menu;
    }

    /**
     * @param array<string, array<string, string>> $menu
     * @param array<string, string> $listed
     */
    private function writePages(string $area, array $menu, array $listed): void
    {
        $order = array_keys($listed);
        foreach ($this->pages as $source => $page) {
            if (!str_starts_with($page->target, "{$area}/")) {
                continue;
            }
            $at = array_search($source, $order, true);
            $near = static fn (int $by): ?array => $at !== false && isset($order[$at + $by]) ? [$order[$at + $by], $listed[$order[$at + $by]]] : null;
            $link = fn (?array $one): ?array => $one === null ? null : [$page->toRoot() . $this->pages[$one[0]]->target, $one[1]];
            $this->write($page->target, $this->render('page', [
                'root' => $page->toRoot(), 'title' => $page->title, 'description' => mb_strimwidth($page->description, 0, 200, '…'), 'path' => (string) preg_replace('~index\.html$~', '', $page->target),
                'page' => $page, 'pages' => $this->pages, 'menu' => $menu, 'area' => $area, 'previous' => $link($near(-1)), 'next' => $link($near(1)),
                'edit' => self::REPOSITORY . "/edit/main/{$source}",
            ]));
            $this->write($source === self::BUGS ? 'bugs/bugs.json' : (string) preg_replace('~\.html$~', '.md', $page->target), (string) file_get_contents("{$this->root}/{$source}"));
        }
    }

    /** @return list<array{string, string, string, string}> the page, the heading, the address and the text */
    private function getSearchIndex(): array
    {
        $index = [['Playground', '', 'playground.html', 'Change a piece of PHP and run TLA-PHP on it in the browser, without installing anything.']];
        foreach ($this->pages as $page) {
            foreach ($page->sections as [$id, $heading, $text]) {
                $index[] = [$page->title, $id === '' ? '' : $heading, $page->target . ($id === '' ? '' : "#{$id}"), mb_strimwidth($text, 0, 700)];
            }
        }
        return $index;
    }

    /** @param array<string, mixed> $with */
    private function render(string $template, array $with): string
    {
        $with += ['repository' => self::REPOSITORY, 'url' => self::URL, 'area' => ''];
        return $this->include('layout', $with + ['content' => $this->include($template, $with)]);
    }

    /** @param array<string, mixed> $with */
    private function include(string $template, array $with): string
    {
        return (static function (string $file, array $with): string {
            $e = Highlighter::escape(...);
            extract($with);
            ob_start();
            require $file;
            return (string) ob_get_clean();
        })(dirname(__DIR__) . "/templates/{$template}.php", $with);
    }

    private function writePlayground(Playground $playground): void
    {
        // The page unpacks the two large files itself: a server may send files of this size as they are, three times as much.
        $archive = (string) gzencode($playground->getArchive(), 9);
        $files = $playground->getPhp();
        $files['php.wasm.gz'] = (string) gzencode($files['php.wasm'], 9);
        unset($files['php.wasm']);
        foreach ($files as $name => $text) {
            $this->write("assets/php/{$name}", $text);
        }
        $this->write('assets/tla-php.json.gz', $archive);
        $bytes = strlen($files['php.wasm.gz']) + strlen($archive);
        preg_match("/const string VERSION = '([^']+)'/", (string) file_get_contents("{$this->root}/src/Cli/Application.php"), $match);
        $versions = $playground->getVersions();
        $this->write('playground.html', $this->render('playground', [
            'root' => '', 'title' => 'Playground', 'description' => 'Change a piece of PHP and let TLA-PHP find the steps that break its rule, in your browser.', 'path' => 'playground.html', 'area' => 'playground',
            'examples' => $playground->getExamples(), 'options' => Playground::OPTIONS, 'megabytes' => (int) ceil(($bytes + strlen((string) gzencode($files['php.js']))) / 1e6), 'bytes' => $bytes,
            'version' => $match[1] ?? '', 'php' => $versions['php'], 'package' => $versions['package'],
        ]));
    }

    /** The links of the front page are written by hand. */
    private function checkFrontPage(): void
    {
        preg_match_all('~href="((?:docs|bugs)/[^"#]*)(?:#([^"]*))?"~', (string) file_get_contents("{$this->out}/index.html"), $links, PREG_SET_ORDER);
        foreach ($links as $link) {
            $file = "{$this->out}/{$link[1]}";
            if (!is_file($file) || (isset($link[2]) && !str_contains((string) file_get_contents($file), "id=\"{$link[2]}\""))) {
                $this->problems[] = "The front page leads to {$link[1]}" . (isset($link[2]) ? "#{$link[2]}" : '') . ', which does not exist';
            }
        }
    }

    private function write(string $path, string $text): void
    {
        $file = "{$this->out}/{$path}";
        is_dir(dirname($file)) || mkdir(dirname($file), 0o777, true);
        file_put_contents($file, $text);
    }
}
