<?php

namespace App\Models;

use CodeIgniter\Model;

class ShowModel extends Model
{
    protected $table = 'shows';
    protected $allowedFields = ['title', 'seats_left'];
    protected $useTimestamps = true;
    protected $useSoftDeletes = true;

    public function withSeats(int $quantity): static
    {
        return $this->where('seats_left >=', $quantity);
    }
}
