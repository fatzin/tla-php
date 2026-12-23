<?php
$d = new DOMDocument(); $d->loadHTML('<?xml encoding="UTF-8"><!DOCTYPE html><html><body><div class="a b">Hi <b>é &amp; you</b><!-- c --></div><p id="x">1</p>tail</body></html>', LIBXML_NOERROR | LIBXML_COMPACT | LIBXML_HTML_NODEFDTD | LIBXML_NOBLANKS | LIBXML_NOXMLDECL);
function show(DOMNode $n, int $depth = 0): void { echo str_repeat(' ', $depth), $n::class, ' ', $n->nodeType, ' ', $n->nodeName, ' ', json_encode($n->nodeValue), ' ', $n->getNodePath(), "\n"; foreach ($n->childNodes ?? [] as $c) show($c, $depth + 1); }
show($d); $body = $d->getElementsByTagName('body')->item(0);
echo $body->firstChild->getAttribute('class'), $body->firstChild->nextSibling->previousSibling === $body->firstChild ? ' same' : ' other', ' ', $body->childNodes->length, "\n", $d->saveHTML($body), "\n", $d->saveXML($body->firstChild), "\n", $d->saveHTML(), "\n";
$x = new DOMDocument('1.0', 'UTF-8'); $x->formatOutput = true; $root = $x->appendChild($x->createElement('root')); $a = $root->appendChild($x->createElement('a', 'one')); $a->setAttribute('n', '1 & 2'); $root->appendChild($x->createElement('b'))->appendChild($x->createTextNode('<2>')); $root->insertBefore($x->createComment('first'), $a); echo $x->saveXML();
$p = new DOMXPath($x); echo $p->query('//a[@n]')->item(0)->textContent, ' ', $p->evaluate('count(/root/*)'), ' ', $p->query('//@n')->item(0)->value, ' ', $p->query('//nothing')->length, "\n";
$root->removeChild($a); echo $x->saveXML($root), "\n"; $root->textContent = 'x<y'; echo $x->saveXML($root), "\n";
$n = new DOMDocument(); $n->loadXML('<r xmlns="urn:a" xmlns:s="urn:s"><s:i k="v">t</s:i><![CDATA[<raw>]]></r>'); $q = new DOMXPath($n); $q->registerNamespace('z', 'urn:s'); echo $q->query('//z:i')->item(0)->getAttribute('k'), ' ', $n->documentElement->firstChild->localName, ' ', $n->saveXML();
$c = new DOMDocument(); $i = $c->appendChild($c->importNode($n->documentElement, true)); echo $c->saveXML(), $i->ownerDocument === $c ? 'own' : 'not', "\n";
try { $c->appendChild($x->createElement('q')); } catch (DOMException $e) { echo $e->getMessage(), $e->getCode(), "\n"; }
