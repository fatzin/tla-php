<?php

use TlaPhp\Site\Highlighter;

$link = 'text-ink underline decoration-ink/35 underline-offset-3 hover:decoration-ink';
$button = 'inline-flex min-h-10.5 items-center gap-2 rounded-lg border px-4 text-[15px] font-medium';
$plain = "{$button} border-line bg-raised text-ink hover:border-quiet";
$section = 'mt-17 space-y-4.5 sm:mt-22';
$title = 'text-2xl tracking-tight';
$cell = 'block py-2.5 text-left align-top sm:table-cell sm:border-b sm:border-line';
$copy = '<button class="absolute top-2 right-2 grid size-8.5 place-items-center rounded-lg bg-raised text-quiet hover:bg-sunk hover:text-ink data-copied:text-good" data-copy-code type="button" aria-label="Copy"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 9h11v11H9zM5 15H4V4h11v1"/></svg></button>';
$prompt = "Install tla-php/tla with Composer, then run vendor/bin/tla skill and follow the skill that it writes ({$url}llms.txt has the commands on one page). Run vendor/bin/tla doctor, take up to three of the places it lists, write a scenario for each and run them. Tell me each problem as a short story: who did what, in which order, and what it cost. Fix nothing yet.";
// The method that the example is about, and the steps that `tla php` prints for it: tests/fixtures/scenarios/laravel.
$code = <<<'PHP'
public function place(int $productId, int $quantity): Order
{
    return DB::transaction(function () use ($productId, $quantity) {
        $product = Product::findOrFail($productId);
        if ($product->stock < $quantity) {
            throw new OutOfStock("Only {$product->stock} left");
        }
        $product->decrement('stock', $quantity);
        return $product->orders()->create(['quantity' => $quantity]);
    });
}
PHP;
// The example is drawn from what TLA-PHP says about examples/Cart.php: all states and calls (Cart.dot), and the steps that break the rule (Cart.json)
$examples = dirname(__DIR__) . '/examples';
$dot = (string) file_get_contents("{$examples}/Cart.dot");
preg_match_all('~^(-?\d+) \[label="\S+ lamps = (\d+)\S+ discount = (\d+)"~m', $dot, $found, PREG_SET_ORDER);
preg_match_all('~^(-?\d+) -> (-?\d+) \[label="(\w+)"~m', $dot, $moves, PREG_SET_ORDER);
$said = json_decode((string) file_get_contents("{$examples}/Cart.json"), true, flags: JSON_THROW_ON_ERROR);
$breaking = array_map(static fn (array $step) => [$step['properties']['lamps'], $step['properties']['discount']], $said['trace']);
if (count($found) < 2 || count($breaking) < 2) {
    throw new RuntimeException('The states of the example could not be read');
}
$dollars = static fn (array $cart): string => str_replace('$-', '−$', '$' . ($cart[0] * 20 - $cart[1]));
$states = $calls = $steps = [];
foreach ($found as [, $id, $lamps, $discount]) {
    $cart = [(int) $lamps, (int) $discount];
    $step = array_search($cart, $breaking, true);
    $steps[$id] = $step === false ? null : $step;
    $states[] = ['id' => $id, 'lamps' => $cart[0], 'coupon' => $cart[1] > 0, 'total' => $dollars($cart), 'isBroken' => $cart[0] * 20 < $cart[1], 'step' => $steps[$id]];
}
foreach ($moves as [, $from, $to, $name]) {
    if ($from !== $to) {
        $calls[] = ['from' => $from, 'to' => $to, 'name' => $name, 'step' => $steps[$from] !== null && $steps[$to] === $steps[$from] + 1 ? $steps[$to] : null];
    }
}
$rule = (string) preg_replace('~^.*::|\(\)$~', '', $said['violated']['name']);
$methods = [$rule => 'rule'];
foreach (array_slice($said['trace'], 1) as $at => $step) {
    $methods[$step['call']['method']] = $at + 1;
}
// Each line of the code, with the method that it belongs to: what the steps and the rule light up
$mark = static function (string $file, string $language, string $start, string $end) use ($examples, $methods): string {
    $code = rtrim((string) file_get_contents("{$examples}/{$file}"));
    $html = '';
    $now = null;
    foreach (array_map(null, explode("\n", $code), explode("\n", Highlighter::highlight($code, $language))) as [$plain, $line]) {
        $isFirst = preg_match($start, $plain, $match) === 1 && isset($methods[$match[1]]);
        $now = $isFirst ? $methods[$match[1]] : ($plain === '' ? null : $now);
        $html .= '<span class="block px-5' . ($now === null ? '' : ($now === 'rule' ? ' rule" data-rule="violated' : '" data-code-step="' . $now)) . '"' . ($isFirst && $now === 'rule' ? ' data-first' : '') . '>' . ($line === '' ? ' ' : $line) . "</span>";
        $now = preg_match($end, $plain) === 1 ? null : $now;
    }
    return $html;
};
$docs = $root . 'docs/';
$bugs = $root . 'bugs/';
?>
<main id="content" class="mx-auto max-w-172 px-4 pt-13 pb-20 sm:px-6 sm:pt-22 sm:pb-30">
    <h1 class="text-[34px]/9 tracking-tight sm:text-5xl/13">Find the order that breaks your&nbsp;PHP</h1>
    <p class="mt-5 text-lg/8">You write down what must always be true. TLA-PHP tries every order of calls, requests and jobs, and shows the steps that break it. It checks with <a class="<?= $link ?>" href="https://lamport.azurewebsites.net/tla/tla.html">TLA+</a>, and needs no database and no server.</p>
    <p class="mt-7 flex flex-wrap gap-2.5">
        <button class="<?= $button ?> border-ink bg-ink text-ground hover:bg-ink/88" type="button" data-copy="<?= $e($prompt) ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 9h11v11H9zM5 15H4V4h11v1"/></svg><span>Copy agent prompt</span></button>
        <a class="<?= $plain ?>" href="playground.html">Try it in the browser</a>
        <a class="<?= $plain ?>" href="<?= $docs ?>getting-started.html">Read the docs</a>
        <a class="<?= $plain ?>" href="<?= $repository ?>">GitHub</a>
    </p>

    <section class="<?= $section ?>">
        <h2 class="<?= $title ?>">How it works</h2>
        <ol class="list-decimal space-y-2 pl-6 marker:text-quiet *:pl-1">
            <li>Write a rule in your class: a method with <code>#[Invariant]</code> that must always return true.</li>
            <li>Run <code>tla php Cart.php</code>. TLA-PHP turns the class into TLA+ and checks every state it can reach.</li>
            <li>Read the steps that break the rule, with the lines of your code.</li>
        </ol>
        <p>Here is a cart in PHP. A lamp costs $20 and the coupon takes $10 off. Each of its three methods is right by itself, and its rule is that the total is never negative:</p>
        <div class="group/example relative overflow-hidden rounded-2xl border border-line bg-raised max-sm:-mx-2 sm:-mx-5 lg:-mx-24" data-example data-violated>
            <script type="application/json" data-states><?= json_encode(['states' => $states, 'calls' => $calls, 'rule' => $rule], JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?></script>
            <div class="flex flex-wrap items-center gap-x-4 gap-y-2.5 border-b border-line p-3">
                <div class="flex gap-0.5 rounded-lg bg-sunk p-0.75 max-sm:w-full" role="group" aria-label="The example">
                    <button class="rounded-md px-3 py-1 text-sm whitespace-nowrap aria-pressed:bg-raised aria-pressed:font-medium aria-pressed:text-ink max-sm:flex-1" type="button" data-view="php" aria-pressed="false">PHP</button>
                    <button class="rounded-md px-3 py-1 text-sm whitespace-nowrap aria-pressed:bg-raised aria-pressed:font-medium aria-pressed:text-ink max-sm:flex-1" type="button" data-view="tla" aria-pressed="false">TLA+</button>
                    <button class="rounded-md px-3 py-1 text-sm whitespace-nowrap aria-pressed:bg-raised aria-pressed:font-medium aria-pressed:text-ink max-sm:flex-1" type="button" data-view="chart" aria-pressed="true">State chart</button>
                </div>
                <p class="mr-auto text-[14.5px]/5 font-medium text-good group-data-violated/example:text-bad max-sm:pl-1" data-said>Rule broken: <?= $rule ?>()</p>
                <button type="button" class="grid size-9 place-items-center rounded-lg text-quiet hover:bg-sunk hover:text-ink" data-replay aria-label="Play the steps again"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 5v5h-5M19.4 10A8 8 0 1 0 20 13.5"/></svg></button>
            </div>
            <div class="flex flex-col sm:h-152 sm:flex-row">
                <pre class="relative h-112 min-w-0 overflow-auto sm:flex-1 py-4 text-[13px]/5.5 text-ink sm:h-full" tabindex="0" data-panel="php" hidden><code class="block w-max min-w-full"><?= $mark('Cart.php', 'php', '~function (\w+)~', '~^    }$~') ?></code></pre>
                <pre class="relative h-112 min-w-0 overflow-auto sm:flex-1 py-4 text-[13px]/5.5 text-ink sm:h-full" tabindex="0" data-panel="tla" hidden><code class="block w-max min-w-full"><?= $mark('Cart.tla', 'tla', '~^(\w+) ==~', '~^$~') ?></code></pre>
                <div class="relative h-116 min-w-0 sm:h-full sm:flex-1" data-panel="chart">
                    <canvas class="absolute inset-0 size-full" data-chart role="img" aria-label="The <?= count($states) ?> states of the cart, and the calls that lead from one to the next. Adding a lamp, using the coupon and removing the lamp ends at a total of minus 10 dollars."></canvas>
                    <div class="absolute bottom-3 left-3 flex overflow-hidden rounded-xl border border-line bg-raised text-quiet">
                        <button type="button" class="grid size-9 place-items-center hover:bg-sunk hover:text-ink" data-zoom="in" aria-label="Zoom in"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg></button>
                        <button type="button" class="grid size-9 place-items-center hover:bg-sunk hover:text-ink" data-zoom="out" aria-label="Zoom out"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14"/></svg></button>
                        <button type="button" class="grid size-9 place-items-center hover:bg-sunk hover:text-ink" data-zoom="fit" aria-label="Put everything back"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 9V4h5M20 9V4h-5M4 15v5h5M20 15v5h-5"/></svg></button>
                    </div>
                </div>
                <div class="border-line p-4 text-[15px]/6 max-sm:border-t sm:w-64 sm:border-l">
                    <canvas class="block h-38 w-full rounded-xl" data-preview aria-hidden="true"></canvas>
                    <ol class="mt-3 -space-y-px">
<?php foreach ($said['trace'] as $at => $step): $cart = [$step['properties']['lamps'], $step['properties']['discount']]; $isLast = $at === count($said['trace']) - 1; ?>
                        <li><button type="button" class="group/step flex w-full gap-2.5 rounded-lg px-2 py-2 text-left hover:bg-sunk aria-[current=step]:bg-sunk" data-step="<?= $at ?>" data-on><span class="grid size-6 shrink-0 place-items-center rounded-full bg-sunk text-[13px] font-semibold text-quiet group-data-on/step:bg-bad group-data-on/step:text-ground"><?= $at ?></span><span class="min-w-0"><span class="block font-mono text-[13.5px] text-ink"><?= $at === 0 ? 'new Cart()' : $step['call']['method'] . '()' ?></span><span class="block text-sm/5 <?= $isLast ? 'text-bad' : 'text-quiet' ?>"><?= $isLast ? 'The coupon stays: ' . $dollars($cart) : 'The total is ' . $dollars($cart) ?></span></span></button></li>
<?php endforeach ?>
                    </ol>
                    <p class="mt-3 px-2 text-sm/5.5 text-quiet">These are all <?= count($states) ?> states there are. Drag them around.</p>
                </div>
            </div>
        </div>
        <script type="module" src="assets/chart.js"></script>
        <p>There is one user here, and no database. TLA-PHP called the methods in every order until nothing new came up. When <code>removeLamp()</code> also takes the coupon back, 5 states are left and none breaks the rule.</p>
        <p>A rule is not always needed. Without one, TLA-PHP still finds the order in which your code throws an error, such as a division by zero, or leaves a property outside its PHPDoc type, such as <code>int&lt;0, max&gt;</code>. For two requests at once, it finds an end that they could not have one after the other.</p>
    </section>

    <section class="<?= $section ?>">
        <h2 class="<?= $title ?>">More than one thing at a time</h2>
        <p>The same search runs whole applications. <code>tla new 'POST /orders'</code> writes a scenario that sends a request twice, and <code>tla php</code> runs its queries in every order, on models of the database, the queue and the cache. It can also run a job twice, or stop the server half-way.</p>
        <p>Try it by hand. One lamp is left and two customers buy it. You choose who takes the next step: can you sell it twice?</p>
        <div class="group/demo -mx-2 overflow-hidden rounded-2xl border border-line bg-raised sm:-mx-5" data-demo>
            <div class="flex flex-wrap items-center justify-between gap-2.5 border-b border-line p-3 max-sm:*:flex-auto">
                <div class="flex gap-0.5 rounded-lg bg-sunk p-0.75" role="group" aria-label="The code">
                    <button class="rounded-md px-3 py-1 text-sm whitespace-nowrap aria-pressed:bg-raised aria-pressed:font-medium aria-pressed:text-ink max-sm:flex-1" type="button" data-variant="written" aria-pressed="true">As written</button>
                    <button class="rounded-md px-3 py-1 text-sm whitespace-nowrap aria-pressed:bg-raised aria-pressed:font-medium aria-pressed:text-ink max-sm:flex-1" type="button" data-variant="locked" aria-pressed="false">With the row locked</button>
                </div>
                <button type="button" class="min-h-9.5 rounded-lg bg-ink px-3.5 text-[14.5px] font-semibold whitespace-nowrap text-ground hover:bg-ink/88 disabled:opacity-50" data-check>Let TLA-PHP check it</button>
            </div>
            <pre class="overflow-x-auto py-3 text-[13px]/5.25 text-ink" tabindex="0"><code class="block w-max min-w-full"><?php foreach (explode("\n", Highlighter::highlight($code, 'php')) as $number => $line): ?>
<span class="block px-5 data-[at=0]:bg-one/15 data-[at=0]:shadow-[inset_3px_0_var(--color-one)] data-[at=1]:bg-two/15 data-[at=1]:shadow-[inset_3px_0_var(--color-two)] data-[at=both]:bg-linear-to-r data-[at=both]:from-one/15 data-[at=both]:to-two/15 data-[at=both]:shadow-[inset_3px_0_var(--color-one),inset_6px_0_var(--color-two)]" data-line="<?= $number ?>"><?= $line === '' ? ' ' : $line ?></span><?php endforeach ?></code></pre>
            <div class="border-t border-line p-3.5">
                <div class="grid grid-cols-[1fr_auto_1fr] items-center gap-2 sm:gap-3.5">
                    <button type="button" class="min-h-13.5 rounded-lg border px-1.5 py-1.5 text-[14.5px]/5 font-semibold enabled:border-current disabled:border-line disabled:text-quiet text-one enabled:bg-one/9 enabled:hover:bg-one/18" data-step="0"><span>Step buy #1</span><small class="block text-[12.5px] font-normal text-body"></small></button>
                    <p class="text-center text-[13px]/4 text-quiet">Stock <output class="block min-w-[2ch] text-3xl font-semibold text-ink tabular-nums group-data-[state=lost]/demo:text-bad" data-stock>1</output></p>
                    <button type="button" class="min-h-13.5 rounded-lg border px-1.5 py-1.5 text-[14.5px]/5 font-semibold enabled:border-current disabled:border-line disabled:text-quiet text-two enabled:bg-two/9 enabled:hover:bg-two/18" data-step="1"><span>Step buy #2</span><small class="block text-[12.5px] font-normal text-body"></small></button>
                </div>
            </div>
            <p class="flex min-h-13.5 items-center justify-between gap-3.5 border-t border-line px-5 py-2 text-[15px]/5.5 text-ink group-data-[state=lost]/demo:bg-bad/11" role="status"><span class="group-data-[state=held]/demo:font-medium group-data-[state=held]/demo:text-good group-data-[state=lost]/demo:font-medium group-data-[state=lost]/demo:text-bad" data-verdict>Both have the lamp in their cart.</span> <button class="shrink-0 text-[14.5px] underline underline-offset-3" type="button" data-reset hidden>Start again</button></p>
            <ol class="border-t border-line px-3.5 py-2 font-mono text-[11.5px]/4.5 empty:hidden sm:text-[12.5px]/4.5" data-log aria-label="What happened"></ol>
        </div>
        <noscript><p>The example needs JavaScript. <a class="<?= $link ?>" href="<?= $docs ?>reading-a-counterexample.html">Reading a counterexample</a> shows the same steps as text.</p></noscript>
        <p>It works with <a class="<?= $link ?>" href="<?= $docs ?>frameworks/laravel.html">Laravel</a>, <a class="<?= $link ?>" href="<?= $docs ?>frameworks/symfony.html">Symfony</a>, <a class="<?= $link ?>" href="<?= $docs ?>frameworks/codeigniter.html">CodeIgniter</a>, <a class="<?= $link ?>" href="<?= $docs ?>frameworks/cakephp.html">CakePHP</a>, <a class="<?= $link ?>" href="<?= $docs ?>frameworks/yii.html">Yii</a>, <a class="<?= $link ?>" href="<?= $docs ?>frameworks/laminas-slim.html">Laminas and Slim</a>, and <a class="<?= $link ?>" href="<?= $docs ?>frameworks/plain-php.html">plain PHP</a>, with models of MySQL and PostgreSQL.</p>
    </section>

    <section class="<?= $section ?>">
        <h2 class="<?= $title ?>">Install</h2>
        <p>Paste this prompt into your coding agent:</p>
        <div class="code"><pre class="pr-14! font-sans! text-[15px]! whitespace-pre-wrap"><code class="font-sans"><?= $e($prompt) ?></code></pre><?= $copy ?></div>
        <p>Or install it yourself, with PHP 8.3 or later:</p>
        <div class="code"><pre><code><?= Highlighter::highlight('composer require --dev tla-php/tla', 'bash') ?></code></pre><?= $copy ?></div>
        <p>With Claude Code, add the skill to the project. It says when code needs a scenario, and how to write one. <a class="<?= $link ?>" href="<?= $docs ?>agents.html">Other agents</a> can read it too:</p>
        <div class="code"><pre><code><?= Highlighter::highlight('vendor/bin/tla skill', 'bash') ?></code></pre><?= $copy ?></div>
    </section>

    <section class="<?= $section ?>">
        <h2 class="<?= $title ?>">Bugs found</h2>
        <p>The hunt found <?= $bugCount ?> bugs in <?= $packageCount ?> packages, and <?= $changeCount ?> have a change ready. <a class="<?= $link ?>" href="https://github.com/symfony/symfony/pull/70047">Symfony has merged the one we sent</a>. These five were repeated on the real classes.</p>
        <ul class="divide-y divide-line border-y border-line leading-6 *:py-3 [&_a]:hover:text-ink [&_a]:hover:underline [&_b]:mr-1 [&_small]:block [&_small]:text-sm [&_small]:text-quiet">
            <li><a href="<?= $bugs ?>pull-requests/laravel.html"><b>Laravel</b> Two processes hold the same file lock</a><small>Found by a model of the lock file</small></li>
            <li><a href="<?= $bugs ?>pull-requests/symfony.html"><b>Symfony</b> A lock says that it still holds after it ended</a><small>Found by a model of the lock on Redis</small></li>
            <li><a href="<?= $bugs ?>laravel-symfony.html#reproduced"><b>Laravel</b> <code>touch()</code> loses other items of the array cache</a><small>Found by running the class</small></li>
            <li><a href="<?= $bugs ?>pull-requests/slim-httpcache.html"><b>Slim</b> The browser keeps a page that has changed</a><small>Found by reading, shown in 4 steps</small></li>
            <li><a href="<?= $bugs ?>pull-requests/yii-cache.html"><b>Yii 3</b> The cache stores an old value as a new one</a><small>Found by reading, shown in 3 steps</small></li>
        </ul>
        <p><a class="<?= $plain ?>" href="<?= $bugs ?>index.html">View all bugs</a></p>
    </section>

    <section class="<?= $section ?>">
        <h2 class="<?= $title ?>">Command line</h2>
        <div class="code"><pre><code><?= Highlighter::highlight(<<<'SH'
# say which methods to look at first
vendor/bin/tla doctor

# write a scenario for a route, or for a method
vendor/bin/tla new 'POST /orders'
vendor/bin/tla new 'OrderService::place'

# run it in every order
vendor/bin/tla php scenarios/OrderServicePlaceScenario.php

# check a TLA+ specification, and its proofs
vendor/bin/tla check Counter.tla
vendor/bin/tla prove Counter.tla
SH, 'bash') ?></code></pre><?= $copy ?></div>
        <p>For a specification, TLA-PHP reads <code>Counter.cfg</code> from the same directory and takes the options of TLC. The <a class="<?= $link ?>" href="<?= $docs ?>cli.html">command line page</a> has every option and exit code.</p>
    </section>

    <section class="<?= $section ?>">
        <h2 class="<?= $title ?>">Docs</h2>
        <table class="w-full text-[15px]/6 max-sm:block">
            <tbody class="max-sm:block">
                <tr class="max-sm:block max-sm:border-b max-sm:border-line max-sm:py-2.5"><th scope="row" class="<?= $cell ?> font-medium max-sm:py-0 sm:w-[42%] sm:pr-5"><a class="<?= $link ?>" href="<?= $docs ?>getting-started.html">Getting started</a></th><td class="<?= $cell ?> max-sm:py-0">From the installation to the first bug that is fixed</td></tr>
                <tr class="max-sm:block max-sm:border-b max-sm:border-line max-sm:py-2.5"><th scope="row" class="<?= $cell ?> font-medium max-sm:py-0 sm:w-[42%] sm:pr-5"><a class="<?= $link ?>" href="<?= $docs ?>routes.html">Checking a route</a></th><td class="<?= $cell ?> max-sm:py-0">Two requests to one route, through the whole application</td></tr>
                <tr class="max-sm:block max-sm:border-b max-sm:border-line max-sm:py-2.5"><th scope="row" class="<?= $cell ?> font-medium max-sm:py-0 sm:w-[42%] sm:pr-5"><a class="<?= $link ?>" href="<?= $docs ?>common-bugs.html">Common bugs</a></th><td class="<?= $cell ?> max-sm:py-0">Fourteen patterns, each with a scenario and a fix</td></tr>
                <tr class="max-sm:block max-sm:border-b max-sm:border-line max-sm:py-2.5"><th scope="row" class="<?= $cell ?> font-medium max-sm:py-0 sm:w-[42%] sm:pr-5"><a class="<?= $link ?>" href="<?= $docs ?>reading-a-counterexample.html">Reading a counterexample</a></th><td class="<?= $cell ?> max-sm:py-0">From the report to the line to change</td></tr>
                <tr class="max-sm:block max-sm:border-b max-sm:border-line max-sm:py-2.5"><th scope="row" class="<?= $cell ?> font-medium max-sm:py-0 sm:w-[42%] sm:pr-5"><a class="<?= $link ?>" href="<?= $docs ?>scenarios.html">Scenarios</a></th><td class="<?= $cell ?> max-sm:py-0">Processes, rules, rows, fakes, crashes and time</td></tr>
                <tr class="max-sm:block max-sm:border-b max-sm:border-line max-sm:py-2.5"><th scope="row" class="<?= $cell ?> font-medium max-sm:py-0 sm:w-[42%] sm:pr-5"><a class="<?= $link ?>" href="<?= $docs ?>agents.html">Guide for agents</a></th><td class="<?= $cell ?> max-sm:py-0">How a coding agent works with it</td></tr>
                <tr class="max-sm:block max-sm:border-b max-sm:border-line max-sm:py-2.5"><th scope="row" class="<?= $cell ?> font-medium max-sm:py-0 sm:w-[42%] sm:pr-5"><a class="<?= $link ?>" href="<?= $docs ?>tla-plus.html">Specifications</a></th><td class="<?= $cell ?> max-sm:py-0">TLA+ itself, for those who write it</td></tr>
            </tbody>
        </table>
        <p><a class="<?= $plain ?>" href="<?= $docs ?>index.html">All pages</a></p>
    </section>

    <section class="<?= $section ?>">
        <h2 class="<?= $title ?>">About</h2>
        <p>TLA-PHP has an interpreter of PHP, a model checker that follows TLC, and a prover for TLAPS proofs, all written in PHP. A result is as good as those, so each is measured:</p>
        <dl class="space-y-5.5">
            <div><dt class="font-medium text-ink">Tests of PHP itself</dt><dd class="mt-1.5 text-[15px] tabular-nums [&_b]:mr-1"><i class="mb-1.5 block h-2 overflow-hidden rounded-full bg-one/20"><i class="block h-full w-(--part) bg-one" style="--part: 96.2%"></i></i><span><b>96.2 %</b> 12,516 of the 13,006 that PHP 8.5.13 passes</span></dd></div>
            <div><dt class="font-medium text-ink">Specifications checked by TLC</dt><dd class="mt-1.5 text-[15px] tabular-nums [&_b]:mr-1"><i class="mb-1.5 block h-2 overflow-hidden rounded-full bg-one/20"><i class="block h-full w-(--part) bg-one" style="--part: 93.2%"></i></i><span><b>151 of 162</b> with the result of TLC, and none with another</span></dd></div>
            <div><dt class="font-medium text-ink">Steps of TLAPS proofs</dt><dd class="mt-1.5 text-[15px] tabular-nums [&_b]:mr-1"><i class="mb-1.5 block h-2 overflow-hidden rounded-full bg-one/20"><i class="block h-full w-(--part) bg-one" style="--part: 99.0%"></i></i><span><b>99 %</b> 6,806 of 6,877, with 3 seconds for each</span></dd></div>
        </dl>
        <p>It is young. Read <a class="<?= $link ?>" href="<?= $docs ?>accuracy.html">how far to trust it</a> before you rely on a result.</p>
        <p>The idea comes from <a class="<?= $link ?>" href="https://www.tla-ts.com/">TLA-ts</a>, for TypeScript, and <a class="<?= $link ?>" href="https://github.com/theexperiencecompany/tla-py">tla-py</a>, for Python. TLA-PHP is free, under the MIT license.</p>
    </section>
</main>
