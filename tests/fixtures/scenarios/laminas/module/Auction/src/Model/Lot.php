<?php

namespace Auction\Model;

class Lot
{
    public $id;
    public $title;
    public $highest;
    public $winner;

    public function exchangeArray(array $data)
    {
        $this->id = !empty($data['id']) ? $data['id'] : null;
        $this->title = $data['title'] ?? null;
        $this->highest = $data['highest'] ?? 0;
        $this->winner = $data['winner'] ?? null;
    }

    public function getArrayCopy()
    {
        return ['id' => $this->id, 'title' => $this->title, 'highest' => $this->highest, 'winner' => $this->winner];
    }
}
