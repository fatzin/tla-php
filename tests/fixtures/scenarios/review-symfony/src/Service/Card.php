<?php
namespace App\Service;
interface Card { public function charge(int $id, ?string $key = null): void; }
