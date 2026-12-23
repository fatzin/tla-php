<?php

namespace App\Libraries;

use CodeIgniter\Database\Exceptions\DatabaseException;

class Registrar
{
    /** The rule is_unique makes insert() answer false when the code is taken: nobody reads it here, and the key is only looked at when two requests are late together. */
    public function register(string $code, string $email): string
    {
        try {
            model('VoucherModel')->insert(['code' => $code, 'email' => $email]);
        } catch (DatabaseException) {
            return 'taken';
        }

        return 'welcome';
    }

    public function registerChecked(string $code, string $email): string
    {
        try {
            if (model('VoucherModel')->insert(['code' => $code, 'email' => $email]) === false) {
                return 'taken';
            }
        } catch (DatabaseException) {
            return 'taken';
        }

        return 'welcome';
    }
}
