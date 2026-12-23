<ul>
<?php foreach ($products as $product): ?>
  <li><?= e($product['name']) ?>: <?= money($product['price']) ?></li>
<?php endforeach ?>
</ul>
<?= $total ?> in all
