<?php

namespace App\Models;

use CodeIgniter\Model;

/** Callbacks that change the data (and one that forgets to return it). */
class StampModel extends Model
{
    public static bool $forget = false;

    protected $table = 'notes';
    protected $allowedFields = ['body', 'score'];
    protected $beforeInsert = ['stamp'];
    protected $afterFind = ['shout'];

    protected function stamp(array $data)
    {
        $data['data']['score'] = 42;
        if (self::$forget) {
            return null;
        }

        return $data;
    }

    protected function shout(array $data)
    {
        if (isset($data['data']['body'])) {
            $data['data']['body'] = strtoupper($data['data']['body']);
        } elseif (isset($data['data'][0]['body'])) {
            foreach ($data['data'] as $i => $row) {
                $data['data'][$i]['body'] = strtoupper($row['body']);
            }
        }

        return $data;
    }
}
