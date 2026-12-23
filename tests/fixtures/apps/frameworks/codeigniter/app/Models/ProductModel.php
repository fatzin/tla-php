<?php

namespace App\Models;

use CodeIgniter\Model;

class ProductModel extends Model
{
    protected $table = 'products';
    protected $allowedFields = ['name', 'price', 'stock'];
    protected $validationRules = [
        'name' => 'required|max_length[60]|is_unique[products.name]',
        'price' => 'permit_empty|decimal',
        'stock' => 'permit_empty|is_natural',
    ];
}
