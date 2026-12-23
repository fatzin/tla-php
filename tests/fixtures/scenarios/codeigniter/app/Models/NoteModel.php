<?php

namespace App\Models;

use CodeIgniter\Model;

/** Validation rules, callbacks that log their data, soft deletes and timestamps. */
class NoteModel extends Model
{
    public static array $log = [];

    protected $table = 'notes';
    protected $allowedFields = ['body', 'score', 'price', 'flag', 'meta'];
    protected $useTimestamps = true;
    protected $useSoftDeletes = true;
    protected $validationRules = ['body' => 'required|min_length[3]', 'score' => 'permit_empty|is_natural'];
    protected $validationMessages = ['body' => ['required' => 'Body missing']];
    protected $beforeInsert = ['logBeforeInsert'];
    protected $afterInsert = ['logAfterInsert'];
    protected $beforeUpdate = ['logBeforeUpdate'];
    protected $afterUpdate = ['logAfterUpdate'];
    protected $beforeFind = ['logBeforeFind'];
    protected $afterFind = ['logAfterFind'];
    protected $beforeDelete = ['logBeforeDelete'];
    protected $afterDelete = ['logAfterDelete'];

    private static function shape(string $event, array $data): string
    {
        $parts = [];
        ksort($data);
        foreach ($data as $key => $value) {
            $parts[] = $key . '=' . match (true) {
                is_bool($value) => $value ? 'true' : 'false',
                $value === null => 'null',
                is_scalar($value) => (string) $value,
                is_array($value) => 'array(' . implode(',', array_keys($value)) . ')',
                default => 'object',
            };
        }

        return $event . ' ' . implode(' ', $parts);
    }

    protected function logBeforeInsert(array $data)
    {
        self::$log[] = self::shape('beforeInsert', $data);

        return $data;
    }

    protected function logAfterInsert(array $data)
    {
        self::$log[] = self::shape('afterInsert', $data);

        return $data;
    }

    protected function logBeforeUpdate(array $data)
    {
        self::$log[] = self::shape('beforeUpdate', $data);

        return $data;
    }

    protected function logAfterUpdate(array $data)
    {
        self::$log[] = self::shape('afterUpdate', $data);

        return $data;
    }

    protected function logBeforeFind(array $data)
    {
        self::$log[] = self::shape('beforeFind', $data);

        return $data;
    }

    protected function logAfterFind(array $data)
    {
        self::$log[] = self::shape('afterFind', array_diff_key($data, ['data' => 1]));

        return $data;
    }

    protected function logBeforeDelete(array $data)
    {
        self::$log[] = self::shape('beforeDelete', $data);

        return $data;
    }

    protected function logAfterDelete(array $data)
    {
        self::$log[] = self::shape('afterDelete', $data);

        return $data;
    }
}
