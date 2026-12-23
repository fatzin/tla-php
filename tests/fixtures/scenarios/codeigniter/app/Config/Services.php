<?php

namespace Config;

use App\Libraries\TicketOffice;
use CodeIgniter\Config\BaseService;

class Services extends BaseService
{
    public static function ticketOffice(bool $getShared = true): TicketOffice
    {
        if ($getShared) {
            return static::getSharedInstance('ticketOffice');
        }

        return new TicketOffice(model('ShowModel'), model('TicketModel'), db_connect());
    }
}
