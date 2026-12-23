<?php

namespace App\Models;

use CodeIgniter\Model;

/** The key is the code itself; is_unique is a query that runs before the insert. */
class VoucherModel extends Model
{
    protected $table = 'redeemed_vouchers';
    protected $primaryKey = 'code';
    protected $useAutoIncrement = false;
    protected $allowedFields = ['code', 'email'];
    protected $validationRules = ['code' => 'required|is_unique[redeemed_vouchers.code]', 'email' => 'required|valid_email'];
}
