<?php

$bugs = array_merge(...array_column($packages, 'bugs'));
$kinds = array_count_values(array_column($bugs, 'kind'));
$filters = ['sent' => 'Sent', 'ready' => 'Change ready', 'upstream' => 'Known to the project', 'open' => 'Not reported'];
$short = static fn (int $number): string => match (true) {
    $number >= 1_000_000 => round($number / 1_000_000, 1) . 'M',
    $number >= 1_000 => round($number / 1_000, 1) . 'K',
    default => (string) $number,
};
$row = 'grid grid-cols-[minmax(0,1fr)_auto] items-baseline gap-x-4 px-4 py-2.5 sm:grid-cols-[minmax(0,1fr)_72px_152px]';
$showBug = static function (array $bug) use ($e, $filters, $row): void { ?>
            <li class="<?= $row ?> border-t border-line" data-kind="<?= $bug['kind'] ?>">
                <a class="max-sm:col-span-2 text-ink hover:underline" href="<?= $e($bug['link']) ?>"><?= $e($bug['title']) ?><?php if (isset($bug['note'])): ?> <span class="text-quiet">(<?= $e($bug['note']) ?>)</span><?php endif ?></a>
                <span class="font-mono text-[13px] sm:text-right"><?php if ($bug['size'] !== null): ?><span class="text-good">+<?= $bug['size'][0] ?></span> <span class="text-bad">−<?= $bug['size'][1] ?></span><?php endif ?></span>
<?php if (isset($bug['pull']) || isset($bug['upstream'])): $pull = $bug['pull'] ?? $bug['upstream']; ?>
                <a class="flex items-center gap-1.5 hover:text-ink hover:underline max-sm:justify-end" href="<?= $e($pull['url']) ?>" title="<?= isset($bug['pull']) ? 'Our pull request' : 'A pull request of somebody else' ?>"><svg class="size-4 <?= ['open' => 'text-good', 'merged' => 'text-three', 'closed' => 'text-bad'][$pull['state']] ?>" viewBox="0 0 24 24" aria-hidden="true"><circle cx="6" cy="5.5" r="2.5"/><circle cx="6" cy="18.5" r="2.5"/><circle cx="18" cy="18.5" r="2.5"/><path d="M6 8v8M18 16V9a3.5 3.5 0 0 0-3.5-3.5H11M13.5 3 11 5.5 13.5 8"/></svg>#<?= basename($pull['url']) ?> <?= $e($pull['state']) ?></a>
<?php else: ?>
                <span class="max-sm:text-right <?= $bug['kind'] === 'ready' ? 'text-ink' : 'text-quiet' ?>"><?= $filters[$bug['kind']] ?></span>
<?php endif ?>
            </li>
<?php }; ?>
<p>TLA-PHP and coding agents that use it found these in the PHP frameworks. Most were repeated on the real classes, with real databases and files. A bug opens the page that explains it, and each change comes with a test that fails without it. <a href="<?= $root ?>bugs/laravel-symfony.html">How the hunt was done</a> says what was modelled, what was run, and what was only read.</p>
<div data-bugs>
    <div class="mb-3 flex flex-wrap gap-1" role="group" aria-label="Show">
        <button class="rounded-lg px-3 py-1.5 text-[15px] hover:text-ink aria-pressed:bg-sunk aria-pressed:font-medium aria-pressed:text-ink" type="button" data-filter="" aria-pressed="true">All <span class="text-quiet tabular-nums"><?= count($bugs) ?></span></button>
<?php foreach ($filters as $kind => $name): if (isset($kinds[$kind])): ?>
        <button class="rounded-lg px-3 py-1.5 text-[15px] hover:text-ink aria-pressed:bg-sunk aria-pressed:font-medium aria-pressed:text-ink" type="button" data-filter="<?= $kind ?>" aria-pressed="false"><?= $name ?> <span class="text-quiet tabular-nums"><?= $kinds[$kind] ?></span></button>
<?php endif; endforeach ?>
    </div>
    <input class="mb-4 h-11 w-full rounded-lg border border-line bg-raised px-3.5 text-ink placeholder:text-quiet" type="search" placeholder="Search a package or a bug" aria-label="Search a package or a bug">
    <div class="overflow-hidden rounded-xl border border-line bg-raised text-[15px]/6">
<?php foreach ($packages as $package): ?>
        <details class="group border-line not-first:border-t" data-package="<?= $e($package['name']) ?>" open>
            <summary class="flex list-none flex-wrap items-baseline gap-x-4 bg-sunk px-4 py-2.5 [&::-webkit-details-marker]:hidden">
                <span class="flex items-center gap-2 font-semibold text-ink"><svg class="size-4 text-quiet transition-[rotate] group-open:rotate-90" viewBox="0 0 24 24" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg><?= $e($package['name']) ?></span>
                <span class="text-quiet" data-count><?= count($package['bugs']) === 1 ? '1 bug' : count($package['bugs']) . ' bugs' ?></span>
                <span class="ml-auto text-sm text-quiet tabular-nums"><?= $short($package['stars']) ?> stars, <?= $short($package['downloads']) ?> installs a month</span>
            </summary>
            <ul>
<?php array_map($showBug, $package['bugs']) ?>
            </ul>
        </details>
<?php endforeach ?>
        <p class="px-4 py-6" data-nothing hidden>No bug matches.</p>
    </div>
    <p class="mt-4 text-sm text-quiet">Stars, installs and pull requests as of <?= date('j F Y', (int) strtotime($date)) ?>. The packages of Symfony share the stars of symfony/symfony. The size of a change leaves out its tests. "Known to the project" means that somebody else had sent a pull request.</p>
</div>
