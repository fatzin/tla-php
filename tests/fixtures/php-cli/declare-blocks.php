<?php
declare(ticks=1) { echo "in\n"; }
function f(&$x) { throw new Exception; }
$a = [1, '']; try { f($a[1]); } catch (Exception $e) {} var_dump($a);
$a = [1, '']; try { mb_ereg('', 'a', $a[1]); } catch (ValueError $e) {} var_dump($a);
$a = [1, '']; try { preg_match([], 'a', $a[1]); } catch (TypeError $e) {} var_dump($a);
