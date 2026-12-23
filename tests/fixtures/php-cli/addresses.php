<?php
use Uri\Rfc3986\Uri; use Uri\WhatWg\{Url, InvalidUrlException, UrlValidationError, UrlValidationErrorType}; use Uri\UriComparisonMode;
$u = new Uri('HTTPS://user:pass@Example.com:8443/a/%7Eb/../c?x=1#top');
var_dump($u); print_r($u); var_export($u); echo "\n"; var_dump((array) $u, get_object_vars($u), json_encode($u));
foreach (['getScheme', 'getRawScheme', 'getUserInfo', 'getHost', 'getRawHost', 'getPort', 'getPath', 'getRawPath', 'getQuery', 'getFragment', 'toString', 'toRawString'] as $m) { echo $m, ' '; var_dump($u->$m()); }
$v = $u->withPath('/new')->withQuery(null)->withPort(null); echo $v->toRawString(), "\n"; var_dump($v == $u, $u == clone $u, $u->equals(new Uri($u->toRawString() . '2')), $u->equals(new Uri($u->toRawString() . '2'), UriComparisonMode::IncludeFragment));
echo serialize($v), "\n"; var_dump(unserialize(serialize($v)) == $v, $u->resolve('../z?q')->toString());
foreach ([fn () => new Uri('http://a b'), fn () => $u->withHost('a/b'), fn () => $u->withPort(-1), fn () => $u->x = 1, fn () => $u->__construct('http://b'), fn () => new Uri(), fn () => new Uri([]), fn () => $u->withPort('x'), fn () => unserialize('O:15:"Uri\Rfc3986\Uri":0:{}'), fn () => (new ReflectionClass(Url::class))->newInstanceWithoutConstructor()] as $f) { try { var_dump($f()); } catch (Throwable $e) { echo $e::class, ': ', $e->getMessage(), "\n"; } }
var_dump(Uri::parse('http://a b'), Uri::parse('b', new Uri('http://h/a'))?->toString());
$w = new Url(" http://ex\tample.com/a b?q#f", null, $soft); var_dump($w, $soft); echo $w->toAsciiString(), "\n";
try { new Url('http://1.2.3.4.5/'); } catch (InvalidUrlException $e) { echo get_class($e), ' ', $e->getMessage(), ' ', $e->getCode(), ' ', $e->errors[0]->type->name, "\n"; var_dump($e->errors); }
var_dump(Url::parse('no', errors: $errors), count($errors), $errors[0]->type === UrlValidationErrorType::MissingSchemeNonRelativeUrl); Url::parse('http://ok.com', errors: $errors); var_dump($errors);
echo $w->withUsername('me')->withPassword('p@')->toUnicodeString(), ' ', $w->resolve('/x', $soft)->toAsciiString(), ' ', count($soft), "\n";
class Holds { public string $text = ''; } $h = new Holds; try { Url::parse(' http://a.b', errors: $h->text); } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
try { new InvalidUrlException('m', ['x']); } catch (ValueError $e) { echo $e->getMessage(), "\n"; } $e = new InvalidUrlException('m', [new UrlValidationError('c', UrlValidationErrorType::HostMissing, true)], 3); var_dump($e->getCode(), $e->errors);
echo new ReflectionClass(Url::class)->isFinal() ? "final\n" : "open\n"; try { clone $w; $w->withHost('a b'); } catch (Uri\UriException $e) { echo $e->getTraceAsString(), "\n"; } function shows(#[SensitiveParameter] $x) { throw new Exception; } new Uri('http://[bad');
