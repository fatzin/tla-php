<?php

namespace App\Models;

use App\Entities\Ticket;
use CodeIgniter\Model;

class TicketModel extends Model
{
    protected $table = 'tickets';
    protected $returnType = Ticket::class;
    protected $allowedFields = ['show_id', 'email', 'quantity', 'extras'];
}
