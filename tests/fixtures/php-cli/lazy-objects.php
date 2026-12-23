<?php
class Row { public ?int $id = null; public string $name; public function __construct(?int $id = null, string $name = '') { [$this->id, $this->name] = [$id, $name]; } }
$class = new ReflectionClass(Row::class);
$ghost = fn () => $class->newLazyGhost(function (Row $row): void { echo "filled\n"; $row->__construct(7, 'seven'); });
$row = $ghost();
$class->getProperty('id')->setRawValueWithoutLazyInitialization($row, 7);
var_dump($row, $row->id, $class->isUninitializedLazyObject($row));
echo $row->name, "\n";
var_dump($row, $class->isUninitializedLazyObject($row));
echo json_encode($ghost()), "\n";
print_r(get_object_vars($ghost()));
foreach ($ghost() as $name => $value) echo "$name $value\n";
var_dump($ghost() == new Row(7, 'seven'), isset($ghost()->name));
echo serialize($ghost()), "\n";
$copy = clone $ghost();
echo $copy->name, "\n";
$fails = true;
$row = $class->newLazyGhost(function (Row $row) use (&$fails): void { $row->name = 'half'; if ($fails) throw new Exception('not now'); });
try { $row->name; } catch (Exception $e) { echo $e->getMessage(), "\n"; }
var_dump($class->isUninitializedLazyObject($row));
$fails = false;
echo $row->name, "\n";
$proxy = $class->newLazyProxy(function (): Row { echo "made\n"; return new Row(8, 'eight'); });
var_dump($proxy instanceof Row, $class->isUninitializedLazyObject($proxy));
echo $proxy->name, $proxy->id, "\n";
class Hidden { private array $data = ['a' => 1]; public function __get(string $name): mixed { echo "get $name\n"; return $this->data[$name] ?? null; } public function __destruct() { echo "gone\n"; } }
$hidden = (new ReflectionClass(Hidden::class))->newLazyGhost(function (Hidden $hidden): void { echo "filled\n"; });
echo $hidden->a, "\n";
$never = (new ReflectionClass(Hidden::class))->newLazyGhost(function (Hidden $hidden): void { echo "filled\n"; });
unset($never);
try { (new ReflectionClass(ArrayObject::class))->newLazyGhost(fn () => null); } catch (Error $e) { echo $e->getMessage(), "\n"; }
$row = (new ReflectionClass(Row::class))->newLazyGhost(function (Row $row) { echo "reads\n"; $row->id = 1; $row->name = "one"; }, ReflectionClass::SKIP_INITIALIZATION_ON_SERIALIZE);
echo $row->name, "\n", serialize($row), "\n";
