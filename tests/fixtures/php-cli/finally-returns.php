<?php
// Returns in finally blocks, which PHP 8.6 calls deprecated.
echo "start\n";
function a() { try { return 1; } finally { return 2; } }
function b() { try { } finally { if (true) { return; } } }
function c() { try { } finally { $f = function () { return 1; }; } }
function d() { try { } finally { foreach ([1] as $x) { try { return 5; } finally { } } } }
function g() { try { } finally { try { } finally { return 6; } } }
function h() { try { } catch (Exception) { return 1; } finally { fn() => 1; } }
class K { function m() { try { } finally { return (int) 1; } } }
function i() { try { } finally { try { } catch (Exception) { return 7; } } }
function j() { if (false) { try { } finally { return 8; } } }
switch (1) { case 1; }

function o($a = 1, $b) { try { } finally { return 1; } }
function p() { try { } finally { $f = function ($a = 1, $b) { try { } finally { return 2; } }; return 3; } return 4; }
if (1) { try { } finally { if (0) { return 9; } } }
function q() { yield 1; try { } finally { return 3; } }
function r() { try { } finally { return; } }
function u() { try { } finally { while (true) { exit; } } }
function v() { try { } finally { false && (fn() => 1)(); switch (1) { case 1: return 1; default: return 2; } } }
function w() { try { } finally { $x = `ls`; return 1; } }