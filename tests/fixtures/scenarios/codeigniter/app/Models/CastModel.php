<?php

namespace App\Models;

use CodeIgniter\Model;

/** The casts of the model (not of an entity) on the table of the notes. */
class CastModel extends Model
{
    protected $table = 'notes';
    protected $allowedFields = ['body', 'score', 'price', 'flag', 'meta'];
    protected array $casts = ['id' => 'int', 'score' => 'int', 'price' => '?float', 'flag' => 'bool', 'meta' => '?json-array'];
}
