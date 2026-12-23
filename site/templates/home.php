<?php

use TlaPhp\Site\Highlighter;

$link = 'text-ink underline decoration-ink/35 underline-offset-3 hover:decoration-ink';
$button = 'inline-flex min-h-10.5 items-center gap-2 rounded-lg border px-4 text-[15px] font-medium';
$plain = "{$button} border-line bg-raised text-ink hover:border-quiet";
$section = 'mt-17 space-y-4.5 sm:mt-22';
$title = 'text-2xl tracking-tight';
$cell = 'block py-2.5 text-left align-top sm:table-cell sm:border-b sm:border-line';
$copy = '<button class="absolute top-2 right-2 grid size-8.5 place-items-center rounded-lg bg-raised text-quiet hover:bg-sunk hover:text-ink data-copied:text-good" data-copy-code type="button" aria-label="Copy"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 9h11v11H9zM5 15H4V4h11v1"/></svg></button>';
$prompt = "Read {$url}llms.txt, then use TLA-PHP to look for race conditions in this project. Show me each violation with the steps that cause it, and ask before you change any code.";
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
$docs = $root . 'docs/';
$bugs = $root . 'bugs/';
?>
<main id="content" class="mx-auto max-w-172 px-4 pt-13 pb-20 sm:px-6 sm:pt-22 sm:pb-30">
    <h1 class="text-[34px]/9 tracking-tight sm:text-5xl/13">Find the bugs that need two&nbsp;requests</h1>
    <p class="mt-5 text-lg/8">TLA-PHP runs your PHP code in every order of its queries, and shows the order that breaks it. It checks with <a class="<?= $link ?>" href="https://lamport.azurewebsites.net/tla/tla.html">TLA+</a>, and needs no database and no server.</p>
    <p class="mt-7 flex flex-wrap gap-2.5">
        <button class="<?= $button ?> border-ink bg-ink text-ground hover:bg-ink/88" type="button" data-copy="<?= $e($prompt) ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 9h11v11H9zM5 15H4V4h11v1"/></svg><span>Copy agent prompt</span></button>
        <a class="<?= $plain ?>" href="<?= $docs ?>getting-started.html">Read the docs</a>
        <a class="<?= $plain ?>" href="<?= $repository ?>">GitHub</a>
    </p>

    <section class="<?= $section ?>">
        <h2 class="<?= $title ?>">How it works</h2>
        <ol class="list-decimal space-y-2 pl-6 marker:text-quiet *:pl-1">
            <li>Run <code>tla new 'POST /orders'</code>. It writes a scenario that sends the request twice, at the same time.</li>
            <li>Run <code>tla php</code> on it. Your code is interpreted in every order, on a model of the database, the queue and the cache.</li>
            <li>Read the order that breaks, step by step, with the lines of your code.</li>
        </ol>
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
            <p class="flex min-h-13.5 items-center justify-between gap-3.5 border-y border-line px-5 py-2 text-[15px]/5.5 text-ink group-data-[state=lost]/demo:bg-bad/11" role="status"><span class="group-data-[state=held]/demo:font-medium group-data-[state=held]/demo:text-good group-data-[state=lost]/demo:font-medium group-data-[state=lost]/demo:text-bad" data-verdict>Both have the lamp in their cart.</span> <button class="shrink-0 text-[14.5px] underline underline-offset-3" type="button" data-reset hidden>Start again</button></p>
            <ol class="min-h-84 px-3.5 py-2.5 font-mono text-[11.5px]/4.5 sm:min-h-75 sm:text-[12.5px]/4.5" data-log aria-label="What happened"></ol>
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
        <p class="text-[15px]">The package is not on Packagist yet. Until then, <a class="<?= $link ?>" href="<?= $docs ?>getting-started.html#1-install">add it from the repository</a>.</p>
    </section>

    <section class="<?= $section ?>">
        <h2 class="<?= $title ?>">Bugs found</h2>
        <p>The hunt found <?= $bugCount ?> bugs in <?= $packageCount ?> packages, and <?= $changeCount ?> have a change ready. These five were repeated on the real classes.</p>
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
            <div><dt class="font-medium text-ink">Specifications checked by TLC</dt><dd class="mt-1.5 text-[15px] tabular-nums [&_b]:mr-1"><i class="mb-1.5 block h-2 overflow-hidden rounded-full bg-one/20"><i class="block h-full w-(--part) bg-one" style="--part: 90.7%"></i></i><span><b>147 of 162</b> with the result of TLC, and none with another</span></dd></div>
            <div><dt class="font-medium text-ink">Steps of TLAPS proofs</dt><dd class="mt-1.5 text-[15px] tabular-nums [&_b]:mr-1"><i class="mb-1.5 block h-2 overflow-hidden rounded-full bg-one/20"><i class="block h-full w-(--part) bg-one" style="--part: 99.0%"></i></i><span><b>99 %</b> 6,806 of 6,877, with 3 seconds for each</span></dd></div>
        </dl>
        <p>It is young. Read <a class="<?= $link ?>" href="<?= $docs ?>accuracy.html">how far to trust it</a> before you rely on a result.</p>
        <p>The idea comes from <a class="<?= $link ?>" href="https://www.tla-ts.com/">TLA-ts</a>, for TypeScript, and <a class="<?= $link ?>" href="https://github.com/theexperiencecompany/tla-py">tla-py</a>, for Python. TLA-PHP is free, under the MIT license.</p>
    </section>
</main>
