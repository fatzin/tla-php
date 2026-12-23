<?php foreach ($messages as $message): ?>
<p><?= e($message) ?></p>
<?php endforeach ?>
<ul>
<?php foreach ($products as ['name' => $name, 'price' => $price]): ?>
  <li><?= e($name) ?>: <?= money($price) ?></li>
<?php endforeach ?>
</ul>
<p><?= $total ?> in all, from <?= $least === null ? 'nothing' : money($least) ?></p>
<?php for ($i = 1; $i <= $pages; $i++): ?>
<?= $i === $page ? "<b>{$i}</b>" : '<a href="?' . e(http_build_query(['page' => $i] + $_GET)) . "\">{$i}</a>" ?>

<?php endfor ?>
