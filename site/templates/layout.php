<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $e($title === 'TLA-PHP' ? 'TLA-PHP: finds the order that breaks your PHP' : "{$title} - TLA-PHP") ?></title>
<meta name="description" content="<?= $e($description) ?>">
<link rel="canonical" href="<?= $url . $path ?>">
<meta property="og:title" content="<?= $e($title) ?>">
<meta property="og:description" content="<?= $e($description) ?>">
<meta property="og:type" content="website">
<meta property="og:url" content="<?= $url . $path ?>">
<meta name="theme-color" content="#f8f9fb" media="(prefers-color-scheme: light)">
<meta name="theme-color" content="#0f1218" media="(prefers-color-scheme: dark)">
<link rel="icon" href="<?= $root ?>assets/logo.svg" type="image/svg+xml">
<script>try { const theme = localStorage.getItem('theme'); if (theme) document.documentElement.dataset.theme = theme; } catch {}</script>
<link rel="stylesheet" href="<?= $root ?>assets/site.css">
<script src="<?= $root ?>assets/site.js" defer></script>
</head>
<body data-root="<?= $root ?>">
<a class="absolute -left-full z-30 rounded-lg bg-raised px-3 py-2 text-ink focus:top-3 focus:left-3" href="#content">Skip to the content</a>
<header class="sticky top-0 z-20 flex h-15 items-center gap-1 border-b border-line bg-ground pr-2.5 pl-4 lg:px-7">
    <a class="mr-3.5 flex items-center gap-2 font-semibold whitespace-nowrap text-ink sm:mr-5" href="<?= $root ?>index.html"><svg class="size-5 stroke-3" viewBox="0 0 24 24" aria-hidden="true"><path class="stroke-one" d="M5 2v5c0 5 14 5 14 10v5"/><path class="stroke-ground stroke-6" d="M19 2v5c0 5-14 5-14 10v5"/><path class="stroke-two" d="M19 2v5c0 5-14 5-14 10v5"/></svg><span class="max-[365px]:sr-only">TLA-PHP</span></a>
    <nav class="mr-auto flex gap-4 text-[15px] whitespace-nowrap sm:gap-5.5" aria-label="Site">
        <a href="<?= $root ?>docs/getting-started.html" class="hover:text-ink <?= $area === 'docs' ? 'font-semibold text-ink' : '' ?>">Docs</a>
        <a href="<?= $root ?>playground.html" class="hover:text-ink <?= $area === 'playground' ? 'font-semibold text-ink' : '' ?>">Playground</a>
        <a href="<?= $root ?>bugs/index.html" class="hover:text-ink <?= $area === 'bugs' ? 'font-semibold text-ink' : '' ?>">Bugs<span class="max-sm:hidden"> found</span></a>
        <a href="<?= $repository ?>" class="hover:text-ink max-[480px]:hidden">GitHub</a>
    </nav>
    <button class="grid size-10 place-items-center rounded-lg hover:bg-sunk hover:text-ink" type="button" data-search aria-label="Search the documentation"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="6.5"/><path d="m16 16 5 5"/></svg></button>
    <button class="grid size-10 place-items-center rounded-lg hover:bg-sunk hover:text-ink" type="button" data-theme-switch aria-label="Change the colors"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="8.5"/><path class="fill-current stroke-none" d="M12 3.5a8.5 8.5 0 0 1 0 17z"/></svg></button>
</header>
<?= $content ?>
<dialog class="mx-auto mt-[10vh] max-h-[min(600px,78vh)] w-[min(620px,calc(100vw-32px))] flex-col overflow-hidden rounded-2xl border border-line bg-raised text-body shadow-2xl backdrop:bg-black/50 open:flex" aria-label="Search">
    <input class="h-14 shrink-0 border-b border-line px-5 text-[17px] text-ink outline-none placeholder:text-quiet" type="search" placeholder="Search the documentation" autocomplete="off" spellcheck="false" aria-label="Search the documentation">
    <ol class="overflow-y-auto p-2 empty:hidden"></ol>
    <p class="p-5" data-none hidden>Nothing found. Try one word, such as a function or an option.</p>
</dialog>
</body>
</html>
