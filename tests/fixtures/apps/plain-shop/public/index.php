<?php

require '../includes/bootstrap.php';

$products = mysqli_query($db, 'SELECT * FROM products ORDER BY name');
render('products', ['products' => mysqli_fetch_all($products, MYSQLI_ASSOC), 'total' => mysqli_num_rows($products)]);
