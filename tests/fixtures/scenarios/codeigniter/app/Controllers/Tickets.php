<?php

namespace App\Controllers;

use CodeIgniter\RESTful\ResourceController;

class Tickets extends ResourceController
{
    protected $modelName = 'App\Models\TicketModel';

    public function create()
    {
        $quantity = (int) $this->request->getPost('quantity');
        if ($quantity < 1 || $quantity > config('Tickets')->maxPerOrder) {
            return $this->failValidationErrors('Bad quantity');
        }
        if (!service('ticketOffice')->sell((int) $this->request->getPost('show'), $this->request->getPost('email'), $quantity)) {
            return $this->failResourceExists('Sold out');
        }

        return $this->respondCreated(['total' => $this->model->countAllResults()]);
    }
}
