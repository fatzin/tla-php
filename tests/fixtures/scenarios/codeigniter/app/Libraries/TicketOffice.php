<?php

namespace App\Libraries;

use App\Entities\Ticket;
use App\Models\ShowModel;
use App\Models\TicketModel;
use CodeIgniter\Database\BaseConnection;

class TicketOffice
{
    public function __construct(private ShowModel $shows, private TicketModel $tickets, private BaseConnection $db)
    {
    }

    /** A transaction alone does not keep others from reading the same number of seats. */
    public function sell(int $showId, string $email, int $quantity): bool
    {
        $this->db->transStart();
        $show = $this->shows->find($showId);
        if ($show['seats_left'] < $quantity) {
            $this->db->transRollback();

            return false;
        }
        $this->shows->update($showId, ['seats_left' => $show['seats_left'] - $quantity]);
        $this->tickets->insert(new Ticket(['show_id' => $showId, 'email' => $email, 'quantity' => $quantity]));

        return $this->db->transComplete();
    }

    /** The database checks and subtracts in one statement. */
    public function sellAtomically(int $showId, string $email, int $quantity): bool
    {
        $this->db->transStart();
        $this->shows->where('id', $showId)->where('seats_left >=', $quantity)->set('seats_left', "seats_left - {$quantity}", false)->update();
        if ($this->db->affectedRows() === 0) {
            $this->db->transRollback();

            return false;
        }
        $this->tickets->insert(new Ticket(['show_id' => $showId, 'email' => $email, 'quantity' => $quantity]));

        return $this->db->transComplete();
    }

    /** Inside a transaction a failed query does not throw, and nobody asks whether it went well. */
    public function redeem(string $code, string $email): bool
    {
        $this->db->transStart();
        $this->db->table('redeemed_vouchers')->insert(['code' => $code, 'email' => $email]);
        $this->db->transComplete();

        return true;
    }

    public function redeemChecked(string $code, string $email): bool
    {
        $this->db->transStart();
        $this->db->table('redeemed_vouchers')->insert(['code' => $code, 'email' => $email]);
        $this->db->transComplete();

        return $this->db->transStatus();
    }
}
