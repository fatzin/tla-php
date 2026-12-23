<?php
declare(strict_types=1);

namespace App\Model\Entity;

use Cake\ORM\Entity;

class Article extends Entity
{
    protected array $_accessible = ['*' => true, 'id' => false, 'views' => true];

    protected function _getTitleUpper(): string
    {
        return strtoupper((string) $this->title);
    }

    protected function _setTitle(?string $title): ?string
    {
        return $title === null ? null : trim($title);
    }
}
