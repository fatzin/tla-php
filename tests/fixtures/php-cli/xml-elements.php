<?php

// Everything that is read from a document of XML, as text, numbers, truth values, arrays and by namespace.
$x = simplexml_load_string(<<<'XML'
    <?xml version="1.0"?>
    <mapping xmlns="urn:d" xmlns:g="urn:g" version="2">
      <entity name="Post" table="posts">
        <field name="title" length="255" nullable="false"/>
        <field name="price" length="12.5" g:kind="money"><g:stamp on="update"/><option>1</option><option>0</option></field>
        <empty/><zero>0</zero><blank> </blank>
        <text>one <b>two</b> three</text><data><![CDATA[a < b]]></data><n>42</n><f>1.5e3</f>
        <g:tree type="nested"/>
      </entity>
      <!-- nothing -->
    </mapping>
    XML);
$entity = $x->entity;
$fields = $entity->field;
var_dump((int) $fields[0]['length'], (float) $fields[1]['length'], (string) $fields[0]['name'], (int) $entity->n, (float) $entity->f, (int) $entity->text, intval($entity->n), (string) $entity->missing, (int) $entity->missing);
var_dump($entity->n + 1, $entity->n * 2, $entity->f + 1, -$entity->n, $entity->n == 42, $entity->n == '42', $entity->n > 41, $entity->n < 41.5, "{$entity->data}", $entity->n . '!');
foreach (['empty', 'zero', 'blank', 'text', 'n', 'missing'] as $name) {
    var_dump($name, (bool) $entity->$name, isset($entity->$name), empty($entity->$name), !$entity->$name, $entity->$name ? 'yes' : 'no', $entity->$name == null, $entity->$name == true, $entity->$name ?? 'none' ? 1 : 0);
}
var_dump(isset($fields[0]['name']), isset($fields[0]['other']), isset($fields[5]), empty($fields[0]['name']), empty($fields[0]['other']), $fields[5], $fields[0]['other']);
var_dump(count($x), count($entity), count($fields), count($fields[1]), count($entity->missing), $fields->count(), $x->getName(), $entity->missing->getName());
foreach ($entity->children() as $name => $child) {
    echo $name, ' ', $child->getName(), ' ', trim((string) $child), "\n";
}
foreach ($fields as $name => $field) {
    foreach ($field->attributes() as $key => $value) {
        echo $name, ' ', $key, '=', $value, ' ', get_class($value), "\n";
    }
}
var_dump(isset($fields[0]->attributes()['name']), (string) $fields[0]->attributes()->name, (string) $fields[0]->attributes()['length'], isset($fields[0]->attributes()->other), count($fields[0]->attributes()));
var_dump(count($fields[1]->children('urn:g')), count($fields[1]->children('g', true)), count($fields[1]->children('urn:d')), count($fields[1]->children('urn:none')), isset($fields[1]->children('urn:g')->stamp), isset($fields[0]->children('urn:g')->stamp));
var_dump((string) $fields[1]->children('urn:g')->stamp['on'], (string) $fields[1]->children('urn:g')->stamp->attributes()->on, (string) $fields[1]->attributes('urn:g')->kind, (string) $fields[1]->attributes('g', true)['kind'], (string) $entity->children('urn:g')->tree->attributes()['type']);
var_dump($x->getNamespaces(), $x->getNamespaces(true), $x->getDocNamespaces());
$x->registerXPathNamespace('d', 'urn:d');
foreach ($x->xpath('//d:field[@length]') as $found) {
    echo $found['name'], ' ', $found->getName(), "\n";
}
var_dump($x->xpath('//d:nothing'), count($x->xpath('//d:option')), (string) $x->xpath('//d:field/@name')[1]);
echo $fields[1]->asXML(), "\n", $entity->n->asXML(), "\n";

$plain = simplexml_load_string('<a id="7"><b>1</b><b k="v">2</b><c><d>x</d></c><e/><f>text</f></a>');
var_dump(array_keys((array) $plain), ((array) $plain)['@attributes'], ((array) $plain)['f'], (string) ((array) $plain)['b'][1], (string) ((array) $plain)['c']->d, (array) $plain->f, (array) $plain->b[1]);
echo json_encode($plain), "\n", json_encode($plain->c), "\n", json_encode(['f' => $plain->f]), "\n";
var_dump(json_decode((string) json_encode($plain), true));
var_dump($plain instanceof Traversable, $plain instanceof Iterator, $plain instanceof Countable, $plain instanceof Stringable, iterator_count($plain->b), array_keys(iterator_to_array($plain)));
foreach (new RecursiveIteratorIterator($plain, RecursiveIteratorIterator::SELF_FIRST) as $name => $one) {
    echo $name, '=', $one, "\n";
}
$cdata = simplexml_load_string('<a><b><![CDATA[x]]></b></a>', 'SimpleXMLElement', LIBXML_NOCDATA);
echo json_encode($cdata), "\n";
class Entry extends SimpleXMLElement
{
    public function title(): string { return strtoupper((string) $this->title); }
}
$entry = simplexml_load_string('<r><i><title>one</title></i><i><title>two</title></i></r>', Entry::class);
foreach ($entry->i as $i) {
    echo get_class($i), ' ', $i->title(), "\n";
}
echo (new Entry('<r><title>made</title></r>'))->title(), "\n";
libxml_use_internal_errors(true);
try {
    new SimpleXMLElement('');
} catch (Exception $error) {
    echo get_class($error), ' ', $error->getMessage(), "\n";
}
var_dump(simplexml_load_string('<a>'));
