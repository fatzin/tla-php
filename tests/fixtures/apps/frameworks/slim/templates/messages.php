<?php foreach ($messages as $kind => $texts): ?>
<p class="<?= $kind ?>"><?= implode('<br>', array_map(htmlspecialchars(...), $texts)) ?></p>
<?php endforeach ?>
