<?php

$link = 'text-ink underline decoration-ink/35 underline-offset-3 hover:decoration-ink';
$button = 'inline-flex min-h-10 items-center rounded-lg px-4 text-[15px] font-medium';
$tab = 'rounded-md px-3 py-1 text-sm whitespace-nowrap aria-pressed:bg-raised aria-pressed:font-medium aria-pressed:text-ink max-sm:flex-1';
// 16 pixels on a phone: Safari zooms into a field with less
$text = 'text-base/6 sm:text-[13px]/5.5 font-mono whitespace-pre';
$first = $examples[0];
?>
<main id="content" class="mx-auto max-w-330 px-4 pt-9 pb-20 sm:px-6 sm:pt-12 lg:px-7">
    <h1 class="text-[30px]/9 tracking-tight sm:text-4xl/11">Playground</h1>
    <p class="mt-3 max-w-172">Choose an example, change the PHP, and run it. TLA-PHP itself runs here, in your browser: your code is not sent anywhere. The first run loads PHP, about <?= $megabytes ?>&nbsp;MB.</p>

    <div class="group/play mt-7" data-playground data-state="" data-php="<?= $root ?>assets/php/php.wasm.gz" data-archive="<?= $root ?>assets/tla-php.json.gz" data-worker="<?= $root ?>assets/php-worker.js" data-bytes="<?= $bytes ?>" data-limit="60" data-options="<?= $e(json_encode($options, JSON_THROW_ON_ERROR)) ?>">
        <script type="application/json" data-examples><?= json_encode($examples, JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?></script>
        <div class="grid grid-cols-2 gap-2 lg:grid-cols-4" role="group" aria-label="Examples">
<?php foreach ($examples as $example): ?>
            <button type="button" class="rounded-xl border border-line bg-raised px-3.5 py-2.5 text-left text-[15px]/5.5 text-ink hover:border-quiet aria-pressed:border-ink aria-pressed:font-medium" data-example="<?= $example['name'] ?>" aria-pressed="<?= $example === $first ? 'true' : 'false' ?>"><?= $e($example['title']) ?></button>
<?php endforeach ?>
        </div>
        <p class="mt-4 max-w-172 text-[15px]/6 sm:min-h-6" data-text><?= $e($first['versions'][0]['text']) ?></p>

        <div class="mt-4 grid gap-4 lg:grid-cols-2">
            <section class="flex min-w-0 flex-col overflow-hidden rounded-2xl border border-line bg-raised lg:h-160" aria-label="The code">
                <div class="flex flex-wrap items-center gap-2.5 border-b border-line p-3">
                    <div class="flex gap-0.5 rounded-lg bg-sunk p-0.75 max-sm:w-full" role="group" aria-label="The version">
                        <button class="<?= $tab ?>" type="button" data-version="0" aria-pressed="true">With the bug</button>
                        <button class="<?= $tab ?>" type="button" data-version="1" aria-pressed="false">Fixed</button>
                    </div>
                    <p class="mr-auto pl-1 font-mono text-[13px] text-quiet" data-file><?= $e($first['versions'][0]['file']) ?></p>
                    <button type="button" class="<?= $button ?> border border-line text-ink hover:border-quiet" data-undo hidden>Undo changes</button>
                    <button type="button" class="<?= $button ?> border border-ink bg-ink text-ground hover:bg-ink/88" data-run aria-keyshortcuts="Control+Enter Meta+Enter">Run</button>
                    <button type="button" class="<?= $button ?> border border-ink text-ink hover:bg-sunk" data-stop hidden>Stop</button>
                </div>
                <div class="flex min-h-0 grow overflow-auto max-lg:h-112" data-scroll>
                    <pre class="<?= $text ?> sticky left-0 z-10 h-max min-h-full shrink-0 border-r border-line bg-raised py-3.5 pr-2.5 pl-3 text-right text-quiet! select-none" data-numbers aria-hidden="true"></pre>
                    <div class="grid h-max min-h-full min-w-max grow *:col-start-1 *:row-start-1">
                        <pre class="<?= $text ?> px-3.5 py-3.5 text-ink" data-colors aria-hidden="true"><?= $e($first['versions'][0]['code']) ?></pre>
                        <textarea class="<?= $text ?> block size-full resize-none overflow-hidden bg-transparent px-3.5 py-3.5 text-transparent caret-ink outline-none" data-editor aria-label="PHP code" wrap="off" spellcheck="false" autocapitalize="off" autocomplete="off" autocorrect="off"></textarea>
                    </div>
                </div>
            </section>

            <section class="flex min-w-0 flex-col overflow-hidden rounded-2xl border border-line bg-raised lg:h-160" aria-label="The answer">
                <div class="flex min-h-16 flex-col justify-center border-b border-line px-4.5 py-3">
                    <p class="font-medium text-ink group-data-[state=bad]/play:text-bad group-data-[state=good]/play:text-good" data-status role="status">Loading the examples</p>
                    <progress class="mt-2 h-1.5 w-full appearance-none overflow-hidden rounded-full bg-sunk [&::-moz-progress-bar]:bg-one [&::-webkit-progress-bar]:bg-sunk [&::-webkit-progress-value]:bg-one" data-bar max="1" value="0" aria-label="Loading PHP" hidden></progress>
                </div>
                <p class="px-4.5 pt-3.5 text-sm/5.5 text-quiet empty:hidden" data-label></p>
                <pre class="min-h-0 grow overflow-auto px-4.5 py-3.5 text-[13px]/5.5 wrap-anywhere whitespace-pre-wrap text-ink" tabindex="0" aria-label="What tla php prints"><code data-output></code></pre>
            </section>
        </div>
        <noscript><p class="mt-5">The playground needs JavaScript. <a class="<?= $link ?>" href="<?= $root ?>docs/common-bugs.html">Common bugs</a> has the same kind of examples as text.</p></noscript>
    </div>
    <script type="module" src="<?= $root ?>assets/playground.js"></script>

    <div class="mt-10 max-w-172 space-y-4 text-[15px]/6.5">
        <h2 class="text-xl tracking-tight">What is different here</h2>
        <ul class="list-disc space-y-2 pl-5.5 marker:text-quiet">
            <li>One file, and no Composer packages. TLA-PHP brings its own models of the database, the queue and the classes of Laravel, Symfony and others. <a class="<?= $link ?>" href="<?= $root ?>docs/scenarios.html">Scenarios</a> says what a file can hold.</li>
            <li>It is slower than on your computer, and a run ends after 60 seconds at most.</li>
            <li>Code that uses generators (<code>yield</code>), such as the tagged services of Laravel, is refused here: TLA-PHP needs fibers for them, which the PHP for browsers does not have yet.</li>
        </ul>
        <p>To check your own application, <a class="<?= $link ?>" href="<?= $root ?>docs/getting-started.html">install TLA-PHP</a> in it.</p>
        <p class="text-sm/6 text-quiet">This is TLA-PHP <?= $version ?> on PHP <?= $php ?>. PHP for the browser comes from <a class="<?= $link ?>" href="https://github.com/WordPress/wordpress-playground/tree/v<?= $package ?>/packages/php-wasm">WordPress Playground</a> (@php-wasm/web-8-4 <?= $package ?>) under the <a class="<?= $link ?>" href="<?= $root ?>assets/php/LICENSE.txt">GPL, version 2 or later</a>: <a class="<?= $link ?>" href="<?= $root ?>assets/php/NOTICE.txt">notices and source</a>.</p>
    </div>
</main>
