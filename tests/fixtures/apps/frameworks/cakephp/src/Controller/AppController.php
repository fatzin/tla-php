<?php

declare(strict_types=1);

namespace App\Controller;

use Cake\Controller\Controller;
use Cake\Http\Response;

class AppController extends Controller
{
    public function initialize(): void
    {
        parent::initialize();
        $this->loadComponent('Flash');
    }

    protected function say(mixed $data, int $status = 200): Response
    {
        return $this->response->withType('application/json')->withStatus($status)->withStringBody(json_encode($data, JSON_THROW_ON_ERROR));
    }
}
