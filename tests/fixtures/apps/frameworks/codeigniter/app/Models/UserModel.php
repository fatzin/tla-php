<?php

namespace App\Models;

use App\Entities\User;
use CodeIgniter\Model;

class UserModel extends Model
{
    protected $table = 'users';
    protected $returnType = User::class;
    protected $allowedFields = ['name', 'email', 'password'];
    protected $useTimestamps = true;
    protected $updatedField = '';
    protected $beforeInsert = ['hashPassword'];

    /** Rows that do not come from an entity have the password as it was typed. */
    protected function hashPassword(array $data): array
    {
        if (password_get_info($data['data']['password'])['algo'] === null) {
            $data['data']['password'] = password_hash($data['data']['password'], PASSWORD_BCRYPT, ['cost' => 4]);
        }
        return $data;
    }
}
