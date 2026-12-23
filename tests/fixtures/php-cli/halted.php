#!/usr/bin/env php
<?php
namespace { 
printf("%d %d\n", __COMPILER_HALT_OFFSET__, \__COMPILER_HALT_OFFSET__);
var_dump(defined('__COMPILER_HALT_OFFSET__'), constant('__COMPILER_HALT_OFFSET__'));
define('__COMPILER_HALT_OFFSET__', 1);
define('A\Bb\cc', 1); define('a\bB\cc', 2); var_dump(\a\bb\cc, defined('a\BB\cc'), defined('a\BB\CC'), constant('A\BB\cc'), __LINE__);
echo \a\bb\CC;
}
__halt_compiler(); rest <?php echo 1;
