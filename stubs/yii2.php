<?php

declare(strict_types=1);

// Yii 2, as the interpreter of `tla php` runs it. It answers as the framework does,
// and parts follow its code: see THIRD-PARTY.md. What is not here is an error, never ignored. This file is read, never executed.

namespace {
class Yii
{
    const NOT_MODELLED = ['autoload', 'getObjectVars', 'setLogger', 'getLogger'];
    public static $app = null;
    public static $container = null;
    public static function createObject($type, array $params = [])
    {
        if (is_callable($type, true) && !is_string($type) && !isset($type['class']) && !isset($type['__class'])) {
            return $type(...$params);
        }
        if (is_string($type)) {
            return \Yii::$container->get($type, $params);
        }
        $class = $type['__class'] ?? $type['class'] ?? throw new \yii\base\InvalidConfigException('Object configuration must be an array containing a "class" or "__class" element.');
        unset($type['__class'], $type['class']);
        return \Yii::$container->get($class, $params, $type);
    }
    public static function configure($object, $properties) { foreach ($properties as $name => $value) { $object->{$name} = $value; } return $object; }
    public static function t($category, $message, $params = [], $language = null) { $pairs = []; foreach ((array) $params as $name => $value) { $pairs['{' . $name . '}'] = $value; } return strtr($message, $pairs); }
    public static function getAlias($alias, $throwException = true) { return $alias; }
    public static function setAlias($alias, $path) {}
    public static function info($message, $category = 'application') {}
    public static function debug($message, $category = 'application') {}
    public static function trace($message, $category = 'application') {}
    public static function warning($message, $category = 'application') {}
    public static function error($message, $category = 'application') {}
    public static function beginProfile($token, $category = 'application') {}
    public static function endProfile($token, $category = 'application') {}
    public static function getVersion() { return '2.0.51'; }
}
}

namespace yii\base {

class Exception extends \Exception { public function getName() { return 'Exception'; } }
class UserException extends Exception {}
class InvalidRouteException extends UserException {}
class ErrorException extends \ErrorException {}
class InvalidConfigException extends Exception {}
class InvalidCallException extends \BadMethodCallException {}
class InvalidArgumentException extends \InvalidArgumentException {}
class InvalidParamException extends InvalidArgumentException {}
class InvalidValueException extends \UnexpectedValueException {}
class NotSupportedException extends Exception {}
class UnknownPropertyException extends Exception {}
class UnknownMethodException extends \BadMethodCallException {}

class BaseObject
{
    public static function className() { return static::class; }
    public function __construct($config = []) { if (!empty($config)) { \Yii::configure($this, $config); } $this->init(); }
    public function init() {}
    public function __get($name)
    {
        if (method_exists($this, "get{$name}")) {
            return $this->{"get{$name}"}();
        }
        throw new UnknownPropertyException('Getting unknown property: ' . $this::class . "::{$name}");
    }
    public function __set($name, $value)
    {
        if (method_exists($this, "set{$name}")) {
            $this->{"set{$name}"}($value);
            return;
        }
        throw new UnknownPropertyException('Setting unknown property: ' . $this::class . "::{$name}");
    }
    public function __isset($name) { return method_exists($this, "get{$name}") && $this->{"get{$name}"}() !== null; }
    public function hasMethod($name) { return method_exists($this, $name); }
    public function hasProperty($name, $checkVars = true) { return method_exists($this, "get{$name}") || method_exists($this, "set{$name}") || property_exists($this, $name); }
    public function canGetProperty($name, $checkVars = true) { return method_exists($this, "get{$name}") || property_exists($this, $name); }
    public function canSetProperty($name, $checkVars = true) { return method_exists($this, "set{$name}") || property_exists($this, $name); }
}
class Event extends BaseObject
{
    public $name;
    public $sender;
    public $handled = false;
    public $data;
    private static array $handlers_ = [];
    public static function on($class, $name, $handler, $data = null, $append = true) { $class = ltrim($class, '\\'); self::$handlers_[$class][$name] = self::add_(self::$handlers_[$class][$name] ?? [], $name, $handler, $data, $append); }
    public static function off($class, $name, $handler = null) { $class = ltrim($class, '\\'); $before = self::$handlers_[$class][$name] ?? []; self::$handlers_[$class][$name] = self::without_($before, $handler); return count(self::$handlers_[$class][$name]) < count($before); }
    public static function add_(array $handlers, $name, $handler, $data, $append): array
    {
        if (str_contains($name, '*')) {
            \TlaPhp\unsupported('Handlers of several events (*) are not modelled');
        }
        return $append ? [...$handlers, [$handler, $data]] : [[$handler, $data], ...$handlers];
    }
    public static function without_(array $handlers, $handler): array { return $handler === null ? [] : array_values(array_filter($handlers, fn ($one) => $one[0] !== $handler)); }
    public static function trigger($class, $name, $event = null)
    {
        $event ??= new Event();
        $object = is_object($class) ? $class : null;
        $event->sender ??= $object;
        $event->name = $name;
        $class = is_object($class) ? $class::class : ltrim($class, '\\');
        foreach ([$class, ...array_values(class_parents($class)), ...array_values(class_implements($class))] as $one) {
            foreach (self::$handlers_[$one][$name] ?? [] as [$handler, $data]) {
                $event->data = $data;
                $handler($event);
                if ($event->handled) {
                    return;
                }
            }
        }
    }
}
class ModelEvent extends Event { public $isValid = true; }
class ActionEvent extends Event { public $action; public $result; public $isValid = true; }

class Behavior extends BaseObject
{
    public $owner;
    public function events() { return []; }
    public function attach($owner) { $this->owner = $owner; foreach ($this->events() as $event => $handler) { $owner->on($event, is_string($handler) ? [$this, $handler] : $handler); } }
    public function detach() { $this->owner = null; }
}
class Component extends BaseObject
{
    /** Methods of the real class that are not here. `__call` would say that there is no such method. */
    const LACKS = [
        'attachBehaviors', 'detachBehavior', 'detachBehaviors',
    ];
    private array $handlers_ = [];
    private ?array $behaviors_ = null;
    public function behaviors() { return []; }
    private function ensure(): void
    {
        if ($this->behaviors_ === null) {
            $this->behaviors_ = [];
            foreach ($this->behaviors() as $name => $behavior) {
                $this->attachBehavior($name, $behavior);
            }
        }
    }
    public function ensureBehaviors() { $this->ensure(); }
    public function attachBehavior($name, $behavior)
    {
        $this->behaviors_ ??= [];
        $behavior = $behavior instanceof Behavior ? $behavior : \Yii::createObject($behavior);
        $this->behaviors_[$name] = $behavior;
        $behavior->attach($this);
        return $behavior;
    }
    public function getBehavior($name) { $this->ensure(); return $this->behaviors_[$name] ?? null; }
    public function getBehaviors() { $this->ensure(); return $this->behaviors_; }
    public function on($name, $handler, $data = null, $append = true) { $this->handlers_[$name] = Event::add_($this->handlers_[$name] ?? [], $name, $handler, $data, $append); }
    public function off($name, $handler = null) { $before = $this->handlers_[$name] ?? []; $this->handlers_[$name] = Event::without_($before, $handler); return count($this->handlers_[$name]) < count($before); }
    public function hasEventHandlers($name) { $this->ensure(); return ($this->handlers_[$name] ?? []) !== []; }
    public function trigger($name, $event = null)
    {
        $this->ensure();
        $event ??= new Event();
        $event->sender ??= $this;
        $event->handled = false;
        $event->name = $name;
        foreach ($this->handlers_[$name] ?? [] as [$handler, $data]) {
            $event->data = $data;
            $handler($event);
            if ($event->handled) {
                return;
            }
        }
        Event::trigger($this, $name, $event);
    }
    public function __clone() { $this->handlers_ = []; $this->behaviors_ = null; }
    public function __call($name, $params)
    {
        $this->ensure();
        foreach ($this->behaviors_ as $behavior) {
            if (method_exists($behavior, $name)) {
                return $behavior->{$name}(...$params);
            }
        }
        if (\TlaPhp\is_stub($this::class)) {
            \TlaPhp\unsupported($this::class . "::{$name}() is not modelled");
        }
        throw new UnknownMethodException('Calling unknown method: ' . $this::class . "::{$name}()");
    }
    public function __set($name, $value)
    {
        if (str_starts_with($name, 'on ')) {
            $this->on(trim(substr($name, 3)), $value);
        } elseif (str_starts_with($name, 'as ')) {
            $this->attachBehavior(trim(substr($name, 3)), $value);
        } else {
            parent::__set($name, $value);
        }
    }
}

/** Data with rules. The rules are those of yii\validators; a rule or an option that is not there is an error. */
class Model extends Component implements \ArrayAccess, \IteratorAggregate
{
    /** Methods of the real class that are not here. `__call` would say that there is no such method. */
    const LACKS = [
        'getAttributeHint', 'onUnsafeAttribute', 'loadMultiple', 'validateMultiple', 'instance',
    ];
    const SCENARIO_DEFAULT = 'default';
    const EVENT_BEFORE_VALIDATE = 'beforeValidate';
    const EVENT_AFTER_VALIDATE = 'afterValidate';
    private array $errors_ = [];
    private string $scenario_ = 'default';

    public function rules() { return []; }
    public function attributeLabels() { return []; }
    public function attributeHints() { return []; }
    public function formName() { $class = $this::class; return substr($class, (strrpos($class, '\\') ?: -1) + 1); }
    public function attributes() { return array_keys(array_filter(\TlaPhp\properties($this::class), fn ($property) => ($property['visibility'] ?? 'public') === 'public')); }
    public function getScenario() { return $this->scenario_; }
    public function setScenario($value) { $this->scenario_ = $value; }
    private ?array $validators_ = null;
    public function createValidators()
    {
        $validators = [];
        foreach ($this->rules() as $rule) {
            if ($rule instanceof \yii\validators\Validator) {
                $validators[] = $rule;
            } elseif (is_array($rule) && isset($rule[0], $rule[1])) {
                $validators[] = \yii\validators\Validator::createValidator($rule[1], $this, (array) $rule[0], array_slice($rule, 2));
            } else {
                throw new InvalidConfigException('Invalid validation rule: a rule must specify both attribute names and validator type.');
            }
        }
        return $validators;
    }
    public function getValidators() { return $this->validators_ ??= $this->createValidators(); }
    public function getActiveValidators($attribute = null)
    {
        $active = $this->activeAttributes();
        if ($attribute !== null && !in_array($attribute, $active, true)) {
            return [];
        }
        $validators = [];
        foreach ($this->getValidators() as $validator) {
            $isValid = $attribute === null ? $validator->getValidationAttributes($active) !== [] : in_array($attribute, $validator->getValidationAttributes($attribute), true);
            if ($isValid && $validator->isActive($this->scenario_)) {
                $validators[] = $validator;
            }
        }
        return $validators;
    }
    public function scenarios()
    {
        $scenarios = [self::SCENARIO_DEFAULT => []];
        foreach ($this->getValidators() as $validator) {
            foreach ([...$validator->on, ...$validator->except] as $scenario) {
                $scenarios[$scenario] = [];
            }
        }
        $names = array_keys($scenarios);
        foreach ($this->getValidators() as $validator) {
            if ($validator->on === [] && $validator->except === []) {
                $in = $names;
            } elseif ($validator->on === []) {
                $in = array_diff($names, $validator->except);
            } else {
                $in = $validator->on;
            }
            foreach ($in as $name) {
                foreach ($validator->attributes as $attribute) {
                    $scenarios[$name][$attribute] = true;
                }
            }
        }
        foreach ($scenarios as $scenario => $attributes) {
            if (!empty($attributes)) {
                $scenarios[$scenario] = array_keys($attributes);
            }
        }
        return $scenarios;
    }
    public function activeAttributes()
    {
        $scenarios = $this->scenarios();
        return isset($scenarios[$this->scenario_]) ? array_map(fn ($name) => $name !== '' && $name[0] === '!' ? substr($name, 1) : $name, array_keys(array_flip($scenarios[$this->scenario_]))) : [];
    }
    public function safeAttributes()
    {
        $scenarios = $this->scenarios();
        return array_values(array_filter($scenarios[$this->scenario_] ?? [], fn ($name) => $name !== '' && $name[0] !== '!' && !in_array('!' . $name, $scenarios[$this->scenario_])));
    }
    public function isAttributeSafe($attribute) { return in_array($attribute, $this->safeAttributes(), true); }
    public function isAttributeActive($attribute) { return in_array($attribute, $this->activeAttributes(), true); }
    public function isAttributeRequired($attribute) { foreach ($this->getActiveValidators($attribute) as $validator) { if ($validator instanceof \yii\validators\RequiredValidator && $validator->when === null) { return true; } } return false; }
    public function beforeValidate() { $event = new ModelEvent(); $this->trigger(self::EVENT_BEFORE_VALIDATE, $event); return $event->isValid; }
    public function afterValidate() { $this->trigger(self::EVENT_AFTER_VALIDATE); }
    public function validate($attributeNames = null, $clearErrors = true)
    {
        if ($clearErrors) {
            $this->clearErrors();
        }
        if (!$this->beforeValidate()) {
            return false;
        }
        if (!isset($this->scenarios()[$this->scenario_])) {
            throw new InvalidArgumentException("Unknown scenario: {$this->scenario_}");
        }
        $attributeNames = (array) ($attributeNames ?? $this->activeAttributes());
        foreach ($this->getActiveValidators() as $validator) {
            $validator->validateAttributes($this, $attributeNames);
        }
        $this->afterValidate();
        return !$this->hasErrors();
    }
    public function hasErrors($attribute = null) { return $attribute === null ? $this->errors_ !== [] : isset($this->errors_[$attribute]); }
    public function getErrors($attribute = null) { return $attribute === null ? $this->errors_ : ($this->errors_[$attribute] ?? []); }
    public function getFirstErrors() { return array_map(fn ($errors) => reset($errors), $this->errors_); }
    public function getFirstError($attribute) { return $this->errors_[$attribute][0] ?? null; }
    public function getErrorSummary($showAllErrors) { return $showAllErrors ? array_merge([], ...array_values($this->errors_)) : array_values($this->getFirstErrors()); }
    public function addError($attribute, $error = '') { $this->errors_[$attribute][] = $error; }
    public function addErrors(array $items) { foreach ($items as $attribute => $errors) { foreach ((array) $errors as $error) { $this->addError($attribute, $error); } } }
    public function clearErrors($attribute = null) { if ($attribute === null) { $this->errors_ = []; } else { unset($this->errors_[$attribute]); } }
    public function getAttributeLabel($attribute) { return $this->attributeLabels()[$attribute] ?? $this->generateAttributeLabel($attribute); }
    public function generateAttributeLabel($name) { return \yii\helpers\Inflector::camel2words($name, true); }
    public function getAttributes($names = null, $except = []) { $values = []; foreach ($names ?? $this->attributes() as $name) { if (!in_array($name, $except, true)) { $values[$name] = $this->{$name}; } } return $values; }
    public function setAttributes($values, $safeOnly = true)
    {
        $names = $safeOnly ? $this->safeAttributes() : $this->attributes();
        foreach ($values as $name => $value) {
            if (in_array($name, $names, true)) {
                $this->{$name} = $value;
            }
        }
    }
    public function load($data, $formName = null)
    {
        $scope = $formName ?? $this->formName();
        if ($scope === '' && !empty($data)) {
            $this->setAttributes($data);
            return true;
        }
        if (isset($data[$scope])) {
            $this->setAttributes($data[$scope]);
            return true;
        }
        return false;
    }
    public function fields() { return array_combine($this->attributes(), $this->attributes()); }
    public function extraFields() { return []; }
    public function toArray(array $fields = [], array $expand = [], $recursive = true)
    {
        $made = [];
        foreach ($this->fields() + array_intersect_key($this->extraFields() === [] || !array_is_list($this->extraFields()) ? $this->extraFields() : array_combine($this->extraFields(), $this->extraFields()), array_flip($expand)) as $name => $field) {
            $name = is_int($name) ? $field : $name;
            if ($fields === [] || in_array($name, $fields, true) || in_array($name, $expand, true)) {
                $value = is_string($field) ? $this->{$field} : $field($this, $name);
                $made[$name] = $value instanceof Model ? $value->toArray() : (is_array($value) ? array_map(fn ($one) => $one instanceof Model ? $one->toArray() : $one, $value) : $value);
            }
        }
        return $made;
    }
    public function getIterator(): \Traversable { return new \ArrayIterator($this->getAttributes()); }
    public function offsetExists($offset): bool { return isset($this->{$offset}); }
    public function offsetGet($offset): mixed { return $this->{$offset}; }
    public function offsetSet($offset, $value): void { $this->{$offset} = $value; }
    public function offsetUnset($offset): void { $this->{$offset} = null; }
}

/** Components by name. What the application's configuration says of them is given by the scenario. */
class Module extends Component
{
    /** Methods of the real class that are not here. `__call` would say that there is no such method. */
    const LACKS = [
        'getInstance', 'setInstance', 'getUniqueId', 'getBasePath', 'setBasePath', 'getControllerPath', 'setControllerPath', 'getViewPath', 'setViewPath',
        'getLayoutPath', 'setLayoutPath', 'getVersion', 'setVersion', 'setAliases', 'hasModule', 'getModule', 'setModule', 'getModules', 'setModules', 'runAction',
        'createController', 'createControllerByID', 'beforeAction', 'afterAction', 'clear', 'getComponents',
    ];
    public $params = [];
    public $id = 'app';
    private array $components_ = [];
    private array $made_ = [];
    protected function defaults_(): array { return []; }
    public function setComponents($components) { foreach ($components as $name => $component) { $this->set($name, $component); } }
    public function set($id, $definition) { unset($this->made_[$id]); $this->components_[$id] = $definition; }
    public function has($id, $checkInstance = false) { return isset($this->components_[$id]) || isset($this->defaults_()[$id]); }
    public function get($id, $throwException = true)
    {
        if (!isset($this->made_[$id])) {
            $given = $this->components_[$id] ?? null;
            $default = $this->defaults_()[$id] ?? null;
            if ($given === null && $default === null) {
                if ($throwException) {
                    \TlaPhp\unsupported("Nothing says what the component '{$id}' is: use Yii::\$app->set('{$id}', ...) in the scenario's boot()");
                }
                return null;
            }
            if (is_array($given) && $default !== null && !isset($given['class']) && !isset($given['__class'])) {
                $given['class'] = $default;
            }
            $this->made_[$id] = is_object($given) && !$given instanceof \Closure ? $given : \Yii::createObject($given ?? $default);
        }
        return $this->made_[$id];
    }
    /** The name of a component. */
    public function nameOf_(object $component): ?string { $name = array_search($component, $this->made_, true); return $name === false ? null : $name; }
    public function isMade_(string $id): bool { return isset($this->made_[$id]); }
    public function __get($name) { return $this->has($name) ? $this->get($name) : (method_exists($this, "get{$name}") ? parent::__get($name) : $this->get($name)); }
    public function __isset($name) { return $this->has($name); }
}
class Application extends Module
{
    public $name = 'My Application';
    public $charset = 'UTF-8';
    public $language = 'en-US';
    public $timeZone = 'UTC';
    /** Only the components and the parameters of a configuration are used. */
    public function __construct($config = [])
    {
        \Yii::$app = $this;
        \Yii::$container ??= new \yii\di\Container();
        foreach ($config['container']['definitions'] ?? [] as $class => $definition) { \Yii::$container->set($class, $definition); }
        foreach ($config['container']['singletons'] ?? [] as $class => $definition) { \Yii::$container->setSingleton($class, $definition); }
        $this->params = $config['params'] ?? [];
        $this->setComponents(array_diff_key($config['components'] ?? [], array_flip(['log', 'urlManager', 'errorHandler', 'mailer', 'session', 'assetManager', 'view', 'i18n'])));
    }
    protected function defaults_(): array
    {
        return [
            'db' => \yii\db\Connection::class, 'cache' => \yii\caching\FileCache::class, 'mutex' => \yii\mutex\FileMutex::class, 'queue' => \yii\queue\redis\Queue::class,
            'request' => \yii\web\Request::class, 'response' => \yii\web\Response::class, 'user' => \yii\web\User::class, 'security' => Security::class, 'formatter' => \yii\i18n\Formatter::class, 'mailer' => \yii\mail\ModelledMailer::class,
        ];
    }
    public function getDb() { return $this->get('db'); }
    public function getCache() { return $this->get('cache', false); }
    public function run() { \TlaPhp\unsupported('run() reads the request of the web server: scenarios call the action'); }
}
class Security extends Component
{
    public function generateRandomString($length = 32) { return substr(str_repeat(\TlaPhp\token(), intdiv($length, 32) + 1), 0, $length); }
    public function generatePasswordHash($password, $cost = null) { return password_hash($password, PASSWORD_DEFAULT); }
    public function validatePassword($password, $hash) { return password_verify($password, $hash); }
    public function compareString($expected, $actual) { return hash_equals($expected, $actual); }
}
class Action extends Component {
    /** Methods of the real class that are not here. `__call` would say that there is no such method. */
    const LACKS = [
        'getUniqueId', 'runWithParams',
    ];
    public $id; public $controller; public function __construct($id, $controller, $config = []) { [$this->id, $this->controller] = [$id, $controller]; parent::__construct($config); } }
class Controller extends Component
{
    /** Methods of the real class that are not here. `__call` would say that there is no such method. */
    const LACKS = [
        'bindActionParams', 'createAction', 'getModules', 'getUniqueId', 'getRoute', 'renderContent', 'renderFile', 'getView', 'setView', 'getViewPath', 'setViewPath',
        'findLayoutFile',
    ];
    public $id;
    public $module;
    public $action;
    public $layout;
    public function __construct($id = '', $module = null, $config = []) { [$this->id, $this->module] = [$id, $module]; parent::__construct($config); }
    public function actions() { return []; }
    public function beforeAction($action) { return true; }
    public function afterAction($action, $result) { return $result; }
    public function runAction($id, $params = [])
    {
        $method = 'action' . \yii\helpers\Inflector::id2camel($id === '' ? 'index' : $id);
        if (!method_exists($this, $method)) {
            throw new \yii\base\InvalidRouteException("Unable to resolve the request: {$this->id}/{$id}");
        }
        if ($this->behaviors() !== []) {
            \TlaPhp\note('The filters of controllers are taken as passed.');
        }
        $this->action = new Action($id, $this);
        if (!$this->beforeAction($this->action)) {
            return null;
        }
        return $this->afterAction($this->action, $this->{$method}(...\TlaPhp\Php\Container::get()->arguments($this::class, $method, $params)));
    }
    public function run($route, $params = []) { return $this->runAction($route, $params); }
    public function render($view, $params = []) { \TlaPhp\note('Views are not rendered.'); return $view; }
    public function renderPartial($view, $params = []) { return $this->render($view, $params); }
    public function renderAjax($view, $params = []) { return $this->render($view, $params); }
}
}

namespace yii\di {
class NotInstantiableException extends \yii\base\InvalidConfigException {}
class Container
{
    private array $definitions = [];
    private array $made = [];
    public function set($class, $definition = [], array $params = []) { $this->definitions[ltrim($class, '\\')] = [$definition, $params, false]; unset($this->made[ltrim($class, '\\')]); return $this; }
    public function setSingleton($class, $definition = [], array $params = []) { $this->set($class, $definition, $params); $this->definitions[ltrim($class, '\\')][2] = true; return $this; }
    public function setDefinitions(array $definitions) { foreach ($definitions as $class => $one) { $this->set($class, $one); } }
    public function setSingletons(array $singletons) { foreach ($singletons as $class => $one) { $this->setSingleton($class, $one); } }
    public function has($class) { return isset($this->definitions[ltrim($class, '\\')]); }
    public function get($class, $params = [], $config = [])
    {
        $class = ltrim($class instanceof Instance ? $class->id : $class, '\\');
        if (isset($this->made[$class])) {
            return $this->made[$class];
        }
        [$definition, $own, $isSingle] = $this->definitions[$class] ?? [[], [], false];
        if ($definition instanceof \Closure) {
            $object = $definition($this, $params, $config);
        } elseif (is_object($definition)) {
            $object = $definition;
        } else {
            $definition = is_string($definition) ? ['class' => $definition] : $definition;
            $target = ltrim($definition['class'] ?? $definition['__class'] ?? $class, '\\');
            unset($definition['class'], $definition['__class']);
            $config = [...$definition, ...$config];
            $object = $target === $class ? $this->build($class, [...$own, ...$params], $config) : $this->get($target, $params, $config);
        }
        if ($isSingle) {
            $this->made[$class] = $object;
        }
        return $object;
    }
    private function build(string $class, array $params, array $config): object
    {
        if (interface_exists($class) && !(\TlaPhp\is_stub($class) && \TlaPhp\constant($class, 'MODELLED_BY') !== null) && !\TlaPhp\Php\Container::get()->isGiven($class)) {
            throw new NotInstantiableException("Failed to instantiate component or class \"{$class}\".");
        }
        if (\TlaPhp\Php\Container::get()->isGiven($class) && $params === [] && $config === []) {
            return \TlaPhp\Php\Container::get()->make($class);
        }
        // Services in constructors are found by their types; the last parameter of Yii's objects is their configuration.
        $arguments = [];
        foreach (method_exists($class, '__construct') ? \TlaPhp\param_types($class, '__construct') : [] as $position => $parameter) {
            if (array_key_exists($position, $params) || array_key_exists($parameter['name'], $params)) {
                $arguments[$position] = $params[$position] ?? $params[$parameter['name']];
            } elseif ($parameter['name'] === 'config' && is_subclass_of($class, \yii\base\BaseObject::class)) {
                $arguments[$position] = $config;
                $config = [];
            } elseif ($parameter['class'] !== null && !$parameter['hasDefault']) {
                $arguments[$position] = $this->get($parameter['class']);
            } elseif ($parameter['hasDefault'] || $parameter['isNullable']) {
                $arguments[$parameter['name']] = null;
                unset($arguments[$parameter['name']]);
                if ($parameter['isNullable'] && !$parameter['hasDefault']) {
                    $arguments[$position] = null;
                }
            } else {
                throw new NotInstantiableException("Missing required parameter \"{$parameter['name']}\" when instantiating \"{$class}\".");
            }
        }
        $names = array_column(method_exists($class, '__construct') ? \TlaPhp\param_types($class, '__construct') : [], 'name');
        $named = [];
        foreach ($arguments as $position => $value) {
            $named[$names[$position]] = $value;
        }
        $object = new $class(...$named);
        return \Yii::configure($object, $config);
    }
}
class Instance
{
    public $id;
    public static function of($id, $optional = false) { $made = new self(); $made->id = $id; return $made; }
    public static function ensure($reference, $type = null, $container = null) { return match (true) { is_array($reference) => \Yii::createObject($reference + ['class' => $type]), $reference instanceof self => \Yii::$app->has($reference->id) ? \Yii::$app->get($reference->id) : \Yii::$container->get($reference->id), is_string($reference) => \Yii::$app->has($reference) ? \Yii::$app->get($reference) : \Yii::$container->get($reference), default => $reference }; }
}
}

namespace yii\validators {
/**
 * What yii\validators\Validator and the validators that Yii names itself are, as far as they are here. A rule that is not here
 * (captcha, date, datetime, each, file, image, ip, time, url) and an option of a rule that is not here are refused by name.
 */
class Validator extends \yii\base\Component
{
    /** Methods of the real class that are not here. `__call` would say that there is no such method. */
    const LACKS = [
        'clientValidateAttribute', 'getClientOptions',
    ];
    public static $builtInValidators = [
        'boolean' => BooleanValidator::class, 'compare' => CompareValidator::class, 'default' => DefaultValueValidator::class, 'double' => NumberValidator::class,
        'email' => EmailValidator::class, 'exist' => ExistValidator::class, 'filter' => FilterValidator::class, 'in' => RangeValidator::class,
        'integer' => ['class' => NumberValidator::class, 'integerOnly' => true], 'match' => RegularExpressionValidator::class, 'number' => NumberValidator::class,
        'required' => RequiredValidator::class, 'safe' => SafeValidator::class, 'string' => StringValidator::class,
        'trim' => ['class' => TrimValidator::class, 'skipOnArray' => true], 'unique' => UniqueValidator::class,
    ];
    public $attributes = [];
    public $message;
    public $on = [];
    public $except = [];
    public $skipOnError = true;
    public $skipOnEmpty = true;
    public $enableClientValidation = true;
    public $isEmpty;
    public $when;
    public $whenClient;
    public static function createValidator($type, $model, $attributes, $params = [])
    {
        $params['attributes'] = $attributes;
        if ($type instanceof \Closure) {
            $class = InlineValidator::class;
            $params['method'] = $type;
        } elseif (!isset(self::$builtInValidators[$type]) && $model->hasMethod($type)) {
            $class = InlineValidator::class;
            $params['method'] = [$model, $type];
        } else {
            unset($params['current']);
            if (!isset(self::$builtInValidators[$type])) {
                \TlaPhp\unsupported("The rule '" . (is_string($type) ? $type : 'of an object') . "' is not modelled" . (in_array($type, ['captcha', 'date', 'datetime', 'each', 'file', 'image', 'ip', 'time', 'url'], true) ? '' : ': a method of the model or a closure works'));
            }
            $type = self::$builtInValidators[$type];
            if (is_array($type)) {
                $params = array_merge($type, $params);
                $class = $params['class'];
                unset($params['class']);
            } else {
                $class = $type;
            }
        }
        return new $class($params);
    }
    public function init()
    {
        parent::init();
        $this->attributes = (array) $this->attributes;
        $this->on = (array) $this->on;
        $this->except = (array) $this->except;
    }
    public function validateAttributes($model, $attributes = null)
    {
        foreach ($this->getValidationAttributes($attributes) as $attribute) {
            $skip = $this->skipOnError && $model->hasErrors($attribute) || $this->skipOnEmpty && $this->isEmpty($model->$attribute);
            if (!$skip && ($this->when === null || call_user_func($this->when, $model, $attribute))) {
                $this->validateAttribute($model, $attribute);
            }
        }
    }
    public function getValidationAttributes($attributes = null)
    {
        if ($attributes === null) {
            return $this->getAttributeNames();
        }
        $found = [];
        foreach (is_scalar($attributes) ? [$attributes] : $attributes as $attribute) {
            if (in_array($attribute, $this->getAttributeNames(), false)) {
                $found[] = $attribute;
            }
        }
        return $found;
    }
    public function validateAttribute($model, $attribute)
    {
        $result = $this->validateValue($model->$attribute);
        if (!empty($result)) {
            $this->addError($model, $attribute, $result[0], $result[1]);
        }
    }
    public function validate($value, $error = null) { \TlaPhp\unsupported('validate() of a value, without a model, is not modelled'); }
    protected function validateValue($value) { throw new \yii\base\NotSupportedException(static::class . ' does not support validateValue().'); }
    public function isActive($scenario) { return !in_array($scenario, $this->except, true) && ($this->on === [] || in_array($scenario, $this->on, true)); }
    public function addError($model, $attribute, $message, $params = [])
    {
        $params['attribute'] = $model->getAttributeLabel($attribute);
        if (!isset($params['value'])) {
            $value = $model->$attribute;
            $params['value'] = is_array($value) ? 'array()' : (is_object($value) && !method_exists($value, '__toString') ? '(object)' : $value);
        }
        $model->addError($attribute, $this->formatMessage($message, $params));
    }
    public function isEmpty($value) { return $this->isEmpty !== null ? call_user_func($this->isEmpty, $value) : ($value === null || $value === [] || $value === ''); }
    /** As yii\i18n\I18N does: `{name}` is replaced; `{n, number}` and `{n, plural, one{..} other{..}}` are ICU, of which only these two are here. */
    protected function formatMessage($message, $params)
    {
        if ($params === []) {
            return $message;
        }
        if (preg_match('~{\s*[\w.]+\s*,~u', $message) === 1) {
            $message = preg_replace_callback('~\{\s*([\w.]+)\s*,\s*plural\s*,\s*one\{([^}]*)\}\s*other\{([^}]*)\}\s*\}~u', fn ($match) => (float) $params[$match[1]] === 1.0 ? $match[2] : $match[3], $message);
            $message = preg_replace_callback('~\{\s*([\w.]+)\s*,\s*number\s*\}~u', function ($match) use ($params) {
                $number = $params[$match[1]];
                return abs((float) $number) >= 1000 ? \TlaPhp\unsupported('{' . $match[1] . ', number} of 1000 or more: whether it has a separator depends on the intl extension') : (is_float($number) ? rtrim(rtrim(number_format($number, 3, '.', ''), '0'), '.') : (string) $number);
            }, $message);
            if (preg_match('~{\s*[\w.]+\s*,~u', $message) === 1) {
                \TlaPhp\unsupported('This ICU message is not modelled: ' . $message);
            }
        }
        $pairs = [];
        foreach ($params as $name => $value) {
            $pairs['{' . $name . '}'] = is_bool($value) ? ($value ? '1' : '') : (is_array($value) ? 'Array' : (string) $value);
        }
        return strtr($message, $pairs);
    }
    public function getAttributeNames() { return array_map(fn ($attribute) => ltrim($attribute, '!'), $this->attributes); }
}

class RequiredValidator extends Validator
{
    public $skipOnEmpty = false;
    public $requiredValue;
    public $strict = false;
    public function init()
    {
        parent::init();
        $this->message ??= $this->requiredValue === null ? '{attribute} cannot be blank.' : '{attribute} must be "{requiredValue}".';
    }
    protected function validateValue($value)
    {
        if ($this->requiredValue === null) {
            if ($this->strict && $value !== null || !$this->strict && !$this->isEmpty(is_string($value) ? trim($value) : $value)) {
                return null;
            }
        } elseif (!$this->strict && $value == $this->requiredValue || $this->strict && $value === $this->requiredValue) {
            return null;
        }
        return $this->requiredValue === null ? [$this->message, []] : [$this->message, ['requiredValue' => $this->requiredValue]];
    }
}

class BooleanValidator extends Validator
{
    public $trueValue = '1';
    public $falseValue = '0';
    public $strict = false;
    public function init() { parent::init(); $this->message ??= '{attribute} must be either "{true}" or "{false}".'; }
    protected function validateValue($value)
    {
        $valid = $this->strict ? $value === $this->trueValue || $value === $this->falseValue : $value == $this->trueValue || $value == $this->falseValue;
        return $valid ? null : [$this->message, ['true' => $this->trueValue === true ? 'true' : $this->trueValue, 'false' => $this->falseValue === false ? 'false' : $this->falseValue]];
    }
}

class StringValidator extends Validator
{
    public $length;
    public $max;
    public $min;
    public $tooShort;
    public $tooLong;
    public $notEqual;
    public $encoding;
    public $strict = true;
    public function init()
    {
        parent::init();
        if (is_array($this->length)) {
            [$this->min, $this->max, $this->length] = [$this->length[0] ?? $this->min, $this->length[1] ?? $this->max, null];
        }
        if ($this->encoding !== null && strtolower($this->encoding) !== 'utf-8') {
            \TlaPhp\unsupported("The option 'encoding' of the rule 'string' is not modelled: only UTF-8");
        }
        $this->message ??= '{attribute} must be a string.';
        if ($this->min !== null) { $this->tooShort ??= '{attribute} should contain at least {min, number} {min, plural, one{character} other{characters}}.'; }
        if ($this->max !== null) { $this->tooLong ??= '{attribute} should contain at most {max, number} {max, plural, one{character} other{characters}}.'; }
        if ($this->length !== null) { $this->notEqual ??= '{attribute} should contain {length, number} {length, plural, one{character} other{characters}}.'; }
    }
    public function isEmpty($value) { return $this->isEmpty !== null ? call_user_func($this->isEmpty, $value) : $value === null || $value === ''; }
    public function validateAttribute($model, $attribute)
    {
        $value = $model->$attribute;
        if (!$this->strict && is_scalar($value) && !is_string($value)) {
            $value = (string) $value;
        }
        if (!is_string($value)) {
            $this->addError($model, $attribute, $this->message);
            return;
        }
        $length = mb_strlen($value, 'UTF-8');
        if ($this->min !== null && $length < $this->min) { $this->addError($model, $attribute, $this->tooShort, ['min' => $this->min]); }
        if ($this->max !== null && $length > $this->max) { $this->addError($model, $attribute, $this->tooLong, ['max' => $this->max]); }
        if ($this->length !== null && $length !== $this->length) { $this->addError($model, $attribute, $this->notEqual, ['length' => $this->length]); }
    }
}

class NumberValidator extends Validator
{
    public $allowArray = false;
    public $integerOnly = false;
    public $max;
    public $min;
    public $tooBig;
    public $tooSmall;
    public $integerPattern = '/^[+-]?\d+$/D';
    public $numberPattern = '/^[-+]?[0-9]*\.?[0-9]+([eE][-+]?[0-9]+)?$/D';
    public function init()
    {
        parent::init();
        $this->message ??= $this->integerOnly ? '{attribute} must be an integer.' : '{attribute} must be a number.';
        if ($this->min !== null) { $this->tooSmall ??= '{attribute} must be no less than {min}.'; }
        if ($this->max !== null) { $this->tooBig ??= '{attribute} must be no greater than {max}.'; }
    }
    public function validateAttribute($model, $attribute)
    {
        $value = $model->$attribute;
        if (is_array($value) && !$this->allowArray) {
            $this->addError($model, $attribute, $this->message);
            return;
        }
        foreach (!is_array($value) ? [$value] : $value as $sample) {
            if (is_array($sample) || is_bool($sample) || (is_object($sample) && !method_exists($sample, '__toString')) || (!is_object($sample) && !is_scalar($sample) && $sample !== null)) {
                $this->addError($model, $attribute, $this->message);
                return;
            }
            if (!preg_match($this->integerOnly ? $this->integerPattern : $this->numberPattern, (string) $sample)) {
                $this->addError($model, $attribute, $this->message);
            }
            if ($this->min !== null && $sample < $this->min) { $this->addError($model, $attribute, $this->tooSmall, ['min' => $this->min]); }
            if ($this->max !== null && $sample > $this->max) { $this->addError($model, $attribute, $this->tooBig, ['max' => $this->max]); }
        }
    }
}

class EmailValidator extends Validator
{
    public $pattern = '/^[a-zA-Z0-9!#$%&\'*+\\/=?^_`{|}~-]+(?:\.[a-zA-Z0-9!#$%&\'*+\\/=?^_`{|}~-]+)*@(?:[a-zA-Z0-9](?:[a-zA-Z0-9-]*[a-zA-Z0-9])?\.)+[a-zA-Z0-9](?:[a-zA-Z0-9-]*[a-zA-Z0-9])?$/D';
    public $fullPattern = '/^[^@]*<[a-zA-Z0-9!#$%&\'*+\\/=?^_`{|}~-]+(?:\.[a-zA-Z0-9!#$%&\'*+\\/=?^_`{|}~-]+)*@(?:[a-zA-Z0-9](?:[a-zA-Z0-9-]*[a-zA-Z0-9])?\.)+[a-zA-Z0-9](?:[a-zA-Z0-9-]*[a-zA-Z0-9])?>$/D';
    public $allowName = false;
    public $checkDNS = false;
    public $enableIDN = false;
    public $enableLocalIDN = true;
    public $patternASCII;
    public $fullPatternASCII;
    public function init()
    {
        parent::init();
        foreach (['checkDNS', 'enableIDN'] as $option) {
            if ($this->$option) {
                \TlaPhp\unsupported("The option '{$option}' of the rule 'email' is not modelled");
            }
        }
        $this->message ??= '{attribute} is not a valid email address.';
    }
    protected function validateValue($value)
    {
        if (!is_string($value) || !preg_match('/^(?P<name>(?:"?([^"]*)"?\s)?)(?:\s+)?(?:(?P<open><?)((?P<local>.+)@(?P<domain>[^>]+))(?P<close>>?))$/iD', $value, $matches)) {
            $valid = false;
        } elseif (strlen($matches['local']) > 64 || strlen($matches['local'] . '@' . $matches['domain']) > 254) {
            $valid = false;
        } else {
            $valid = preg_match($this->pattern, $value) || ($this->allowName && preg_match($this->fullPattern, $value));
        }
        return $valid ? null : [$this->message, []];
    }
}

class RangeValidator extends Validator
{
    public $range;
    public $strict = false;
    public $not = false;
    public $allowArray = false;
    public function init()
    {
        parent::init();
        if (!is_array($this->range) && !($this->range instanceof \Closure) && !($this->range instanceof \Traversable)) {
            throw new \yii\base\InvalidConfigException('The "range" property must be set.');
        }
        $this->message ??= '{attribute} is invalid.';
    }
    private function isIn($needle): bool { return in_array($needle, is_array($this->range) ? $this->range : iterator_to_array($this->range, false), $this->strict); }
    protected function validateValue($value)
    {
        $in = false;
        if ($this->allowArray && (is_array($value) || $value instanceof \Traversable)) {
            $in = true;
            foreach ($value as $needle) {
                $in = $in && $this->isIn($needle);
            }
        }
        return $this->not !== ($in || $this->isIn($value)) ? null : [$this->message, []];
    }
    public function validateAttribute($model, $attribute)
    {
        if ($this->range instanceof \Closure) {
            $this->range = call_user_func($this->range, $model, $attribute);
        }
        parent::validateAttribute($model, $attribute);
    }
}

class RegularExpressionValidator extends Validator
{
    public $pattern;
    public $not = false;
    public function init()
    {
        parent::init();
        if ($this->pattern === null) {
            throw new \yii\base\InvalidConfigException('The "pattern" property must be set.');
        }
        $this->message ??= '{attribute} is invalid.';
    }
    protected function validateValue($value)
    {
        $valid = !is_array($value) && (!$this->not && preg_match($this->pattern, (string) $value) || $this->not && !preg_match($this->pattern, (string) $value));
        return $valid ? null : [$this->message, []];
    }
}

class CompareValidator extends Validator
{
    public $compareAttribute;
    public $compareValue;
    public $type = 'string';
    public $operator = '==';
    public function init()
    {
        parent::init();
        $this->message ??= '{attribute} must ' . match ($this->operator) {
            '==', '===' => 'be equal to', '!=', '!==' => 'not be equal to', '>' => 'be greater than', '>=' => 'be greater than or equal to', '<' => 'be less than', '<=' => 'be less than or equal to',
            default => throw new \yii\base\InvalidConfigException("Unknown operator: {$this->operator}"),
        } . ' "{compareValueOrAttribute}".';
    }
    public function validateAttribute($model, $attribute)
    {
        $value = $model->$attribute;
        if (is_array($value)) {
            $this->addError($model, $attribute, '{attribute} is invalid.');
            return;
        }
        if ($this->compareValue !== null) {
            if ($this->compareValue instanceof \Closure) {
                $this->compareValue = call_user_func($this->compareValue, $model, $attribute);
            }
            $compareLabel = $compareValue = $compareValueOrAttribute = $this->compareValue;
        } else {
            $compareAttribute = $this->compareAttribute === null ? $attribute . '_repeat' : $this->compareAttribute;
            $compareValue = $model->$compareAttribute;
            $compareLabel = $compareValueOrAttribute = $model->getAttributeLabel($compareAttribute);
            if (!$this->skipOnError && $model->hasErrors($compareAttribute)) {
                $this->addError($model, $attribute, '{compareAttribute} is invalid.', ['compareAttribute' => $compareLabel]);
                return;
            }
        }
        if (!$this->compareValues($value, $compareValue)) {
            $this->addError($model, $attribute, $this->message, ['compareAttribute' => $compareLabel, 'compareValue' => $compareValue, 'compareValueOrAttribute' => $compareValueOrAttribute]);
        }
    }
    protected function compareValues($value, $compareValue)
    {
        [$value, $compareValue] = $this->type === 'number' ? [(float) $value, (float) $compareValue] : [(string) $value, (string) $compareValue];
        return match ($this->operator) { '==' => $value == $compareValue, '===' => $value === $compareValue, '!=' => $value != $compareValue, '!==' => $value !== $compareValue, '>' => $value > $compareValue, '>=' => $value >= $compareValue, '<' => $value < $compareValue, '<=' => $value <= $compareValue, default => false };
    }
}

class DefaultValueValidator extends Validator
{
    public $value;
    public $skipOnEmpty = false;
    public function validateAttribute($model, $attribute)
    {
        if ($this->isEmpty($model->$attribute)) {
            $model->$attribute = $this->value instanceof \Closure ? call_user_func($this->value, $model, $attribute) : $this->value;
        }
    }
}

class FilterValidator extends Validator
{
    public $filter;
    public $skipOnArray = false;
    public $skipOnEmpty = false;
    public function init()
    {
        parent::init();
        if ($this->filter === null) {
            throw new \yii\base\InvalidConfigException('The "filter" property must be set.');
        }
    }
    public function validateAttribute($model, $attribute)
    {
        $value = $model->$attribute;
        if (!$this->skipOnArray || !is_array($value)) {
            $model->$attribute = call_user_func($this->filter, $value);
        }
    }
}

class TrimValidator extends Validator
{
    public $chars;
    public $skipOnArray = false;
    public $skipOnEmpty = false;
    public function validateAttribute($model, $attribute)
    {
        $value = $model->$attribute;
        if (!$this->skipOnArray || !is_array($value)) {
            $model->$attribute = is_array($value) ? array_map(fn ($one) => $this->trimValue($one), $value) : $this->trimValue($value);
        }
    }
    protected function trimValue($value) { return $this->isEmpty($value) ? '' : trim((string) $value, $this->chars ?: " \n\r\t\v\x00"); }
}

class SafeValidator extends Validator
{
    public function validateAttributes($model, $attributes = null) {}
    public function validateAttribute($model, $attribute) {}
}

class InlineValidator extends Validator
{
    public $method;
    public $params;
    public $clientValidate;
    public $current;
    public function validateAttribute($model, $attribute)
    {
        $method = $this->method;
        if (is_string($method)) {
            $method = [$model, $method];
        } elseif ($method instanceof \Closure) {
            $method = $method->bindTo($model);
        }
        $method($attribute, $this->params, $this, $this->current ?? $model->$attribute);
    }
}

/** What unique and exist have in common: the columns to look at, and what the model says of them. */
abstract class TargetValidator extends Validator
{
    public $targetClass;
    public $targetAttribute;
    public $filter;
    public $targetAttributeJunction = 'and';
    public $forceMasterDb = true;
    public function init()
    {
        parent::init();
        if ($this->targetAttributeJunction !== 'and') {
            \TlaPhp\unsupported("The option 'targetAttributeJunction' of the rule '" . ($this instanceof UniqueValidator ? 'unique' : 'exist') . "' is not modelled: only 'and'");
        }
    }
    protected function target($model): string { return $this->targetClass ?? $model::class; }
    /** The column => the value of the attribute of the model, or null when an attribute with errors makes the rule skip. */
    protected function conditions($model, string $attribute): ?array
    {
        $target = $this->targetAttribute ?? $attribute;
        if ($this->skipOnError) {
            foreach ((array) $target as $key => $name) {
                if ($model->hasErrors(is_int($key) ? $name : $key)) {
                    return null;
                }
            }
        }
        $conditions = [];
        foreach (is_array($target) ? $target : [$target => $model->$attribute] as $key => $name) {
            $conditions[is_array($target) ? $name : $key] = is_array($target) ? (is_int($key) ? $model->$name : $model->$key) : $name;
        }
        return $conditions;
    }
    protected function query(string $class, array $conditions)
    {
        $query = $class::find()->andWhere(['and', ...array_map(fn ($column, $value) => [$column => $value], array_keys($conditions), $conditions)]);
        if ($this->filter instanceof \Closure) {
            call_user_func($this->filter, $query);
        } elseif ($this->filter !== null) {
            $query->andWhere($this->filter);
        }
        return $query;
    }
}

class UniqueValidator extends TargetValidator
{
    public $comboNotUnique;
    public function init()
    {
        parent::init();
        $this->message ??= is_array($this->targetAttribute) && count($this->targetAttribute) > 1 ? ($this->comboNotUnique ?? 'The combination {values} of {attributes} has already been taken.') : '{attribute} "{value}" has already been taken.';
    }
    public function validateAttribute($model, $attribute)
    {
        $conditions = $this->conditions($model, $attribute);
        if ($conditions === null) {
            return;
        }
        foreach ($conditions as $value) {
            if (is_array($value)) {
                $this->addError($model, $attribute, '{attribute} is invalid.');
                return;
            }
        }
        $class = $this->target($model);
        $query = $this->query($class, $conditions);
        if (!$model instanceof \yii\db\ActiveRecord || $model->getIsNewRecord() || $model::class !== $class) {
            $exists = $query->exists();
        } else {
            $found = $query->select($class::primaryKey())->limit(2)->asArray()->all();
            $exists = count($found) === 1 ? array_intersect_key($found[0], array_flip($class::primaryKey())) != $model->getOldPrimaryKey(true) : count($found) > 1;
        }
        if (!$exists) {
            return;
        }
        if (is_array($this->targetAttribute) && count($this->targetAttribute) > 1) {
            $labels = [];
            $values = [];
            foreach ($this->targetAttribute as $key => $name) {
                $own = is_int($key) ? $name : $key;
                $labels[] = $model->getAttributeLabel($own);
                $values[] = '"' . $model->$own . '"';
            }
            $this->addError($model, $attribute, $this->message, ['attributes' => \yii\helpers\Inflector::sentence($labels), 'values' => implode('-', $values)]);
        } else {
            $this->addError($model, $attribute, $this->message);
        }
    }
}

class ExistValidator extends TargetValidator
{
    public $targetRelation;
    public $allowArray = false;
    public function init()
    {
        parent::init();
        foreach (['targetRelation', 'allowArray'] as $option) {
            if (!empty($this->$option)) {
                \TlaPhp\unsupported("The option '{$option}' of the rule 'exist' is not modelled");
            }
        }
        $this->message ??= '{attribute} is invalid.';
    }
    public function validateAttribute($model, $attribute)
    {
        $conditions = $this->conditions($model, $attribute);
        if ($conditions === null) {
            return;
        }
        foreach ($conditions as $value) {
            if (is_array($value)) {
                $this->addError($model, $attribute, '{attribute} is invalid.');
                return;
            }
        }
        if (!$this->query($this->target($model), $conditions)->exists()) {
            $this->addError($model, $attribute, $this->message);
        }
    }
}
}

namespace yii\helpers {
class Inflector
{
    public static function sentence(array $words, $twoWordsConnector = null, $lastWordConnector = null, $connector = ', ') { $twoWordsConnector ??= ' and '; $lastWordConnector ??= $twoWordsConnector; return match (count($words)) { 0 => '', 1 => reset($words), 2 => implode($twoWordsConnector, $words), default => implode($connector, array_slice($words, 0, -1)) . $lastWordConnector . end($words) }; }
    public static function camel2words($name, $ucwords = true) { $label = strtolower(trim(str_replace(['-', '_', '.'], ' ', preg_replace('/(?<!\p{Lu})(\p{Lu})|(\p{Lu})(?=\p{Ll})/u', ' \0', $name)))); return $ucwords ? ucwords($label) : $label; }
    public static function camel2id($name, $separator = '-', $strict = false) { return strtolower(trim(preg_replace('/(?<!\p{Lu})\p{Lu}/u', addslashes($separator) . '\0', $name), $separator)); }
    public static function id2camel($id, $separator = '-') { return str_replace(' ', '', ucwords(str_replace($separator, ' ', $id))); }
    public static function camelize($word) { return str_replace(' ', '', ucwords(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $word))); }
    public static function variablize($word) { return lcfirst(self::camelize($word)); }
}
class StringHelper { public static function basename($path, $suffix = '') { $path = rtrim(str_replace('\\', '/', $path), '/'); return substr($path, (strrpos($path, '/') === false ? -1 : strrpos($path, '/')) + 1); } public static function startsWith($string, $with, $caseSensitive = true) { return str_starts_with($string, $with); } public static function endsWith($string, $with, $caseSensitive = true) { return str_ends_with($string, $with); } }
class Json { public static function encode($value, $options = 320) { return json_encode($value instanceof \yii\base\Model ? $value->toArray() : $value, $options); } public static function decode($json, $asArray = true) { return json_decode($json, $asArray, 512, JSON_THROW_ON_ERROR); } public static function htmlEncode($value) { return self::encode($value); } }
class Html { public static function encode($content, $doubleEncode = true) { return htmlspecialchars((string) $content, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', $doubleEncode); } }
class Url { public static function to($url = '', $scheme = false) { return is_array($url) ? $url[0] : $url; } public static function toRoute($route, $scheme = false) { return self::to($route); } }
class VarDumper { public static function dumpAsString($var, $depth = 10, $highlight = false) { return var_export($var, true); } }
class ArrayHelper
{
    public static function getValue($array, $key, $default = null)
    {
        if ($key instanceof \Closure) {
            return $key($array, $default);
        }
        if (is_array($key)) {
            $last = array_pop($key);
            foreach ($key as $part) {
                $array = self::getValue($array, $part);
            }
            $key = $last;
        }
        if (is_array($array) && array_key_exists($key, $array)) {
            return $array[$key];
        }
        // A key with a point in it comes before a path.
        $point = is_string($key) && !(is_object($array) && property_exists($array, $key)) ? strrpos($key, '.') : false;
        if ($point !== false) {
            $array = self::getValue($array, substr($key, 0, $point), $default);
            $key = substr($key, $point + 1);
        }
        if (is_array($array) && array_key_exists($key, $array)) {
            return $array[$key];
        }
        return is_object($array) ? $array->{$key} : $default;
    }
    public static function map($array, $from, $to, $group = null) { $made = []; foreach ($array as $one) { $key = self::getValue($one, $from); $value = self::getValue($one, $to); if ($group === null) { $made[$key] = $value; } else { $made[self::getValue($one, $group)][$key] = $value; } } return $made; }
    public static function getColumn($array, $name, $keepKeys = true) { $made = []; foreach ($array as $key => $one) { if ($keepKeys) { $made[$key] = self::getValue($one, $name); } else { $made[] = self::getValue($one, $name); } } return $made; }
    public static function index($array, $key, $groups = []) { if ($groups !== []) { \TlaPhp\unsupported('ArrayHelper::index() with groups is not modelled'); } $made = []; foreach ($array as $one) { $made[self::getValue($one, $key)] = $one; } return $made; }
    public static function remove(&$array, $key, $default = null) { if (array_key_exists($key, $array)) { $value = $array[$key]; unset($array[$key]); return $value; } return $default; }
    public static function keyExists($key, $array, $caseSensitive = true) { if ($caseSensitive) { return array_key_exists($key, $array); } foreach (array_keys($array) as $one) { if (strcasecmp((string) $key, (string) $one) === 0) { return true; } } return false; }
    public static function isIn($needle, $haystack, $strict = false) { return in_array($needle, is_array($haystack) ? $haystack : iterator_to_array($haystack), $strict); }
    public static function toArray($object, $properties = [], $recursive = true) { return is_array($object) ? array_map(fn ($one) => is_object($one) ? self::toArray($one) : $one, $object) : ($object instanceof \yii\base\Model ? $object->toArray() : get_object_vars($object)); }
    public static function merge($a, $b) { foreach ($b as $key => $value) { if (is_int($key)) { $a[] = $value; } else { $a[$key] = is_array($value) && isset($a[$key]) && is_array($a[$key]) ? self::merge($a[$key], $value) : $value; } } return $a; }
}
}

namespace yii\db {

use TlaPhp\Yii\Condition;

class Exception extends \yii\base\Exception { public $errorInfo = []; public function __construct($message, $errorInfo = [], $code = '', $previous = null) { $this->errorInfo = $errorInfo; parent::__construct($message, 0, $previous); $this->code = $code; } public function getName() { return 'Database Exception'; } }
class IntegrityException extends Exception { public function getName() { return 'Integrity constraint violation'; } }
class StaleObjectException extends Exception {}

class Expression extends \yii\base\BaseObject implements \TlaPhp\Yii\Node
{
    public $expression;
    public $params = [];
    public function __construct($expression, $params = [], $config = []) { [$this->expression, $this->params] = [$expression, $params]; }
    public function node_(array $parameters = []): array { return Condition::parse($this->expression, [...$parameters, ...$this->params]); }
    public function text_(): string { return $this->expression; }
    public function __toString() { return $this->expression; }
}

class AfterSaveEvent extends \yii\base\Event { public $changedAttributes; }

class Connection extends \yii\base\Component
{
    const NOT_MODELLED = ['getSchema', 'getTableSchema', 'getQueryBuilder', 'getMaster', 'getSlave', 'useMaster', 'noCache', 'getSlavePdo'];
    const EVENT_BEGIN_TRANSACTION = 'beginTransaction';
    const EVENT_COMMIT_TRANSACTION = 'commitTransaction';
    const EVENT_ROLLBACK_TRANSACTION = 'rollbackTransaction';
    private ?Transaction $transaction_ = null;
    private $lastId_ = '';
    public bool $isStarted_ = false;
    private bool $countsFound_ = false;
    /** Of the settings of the connection only MYSQL_ATTR_FOUND_ROWS matters: there is one database. */
    public function __set($name, $value) { if ($name === 'attributes') { $this->countsFound_ = (bool) ($value[\PDO::MYSQL_ATTR_FOUND_ROWS] ?? false); } if (!in_array($name, ['dsn', 'username', 'password', 'charset', 'attributes', 'tablePrefix', 'enableSchemaCache', 'schemaCacheDuration', 'schemaCache', 'enableSavepoint', 'enableLogging', 'enableProfiling', 'queryCache', 'emulatePrepare'], true) || ($name === 'tablePrefix' && $value !== '') || ($name === 'enableSavepoint' && $value !== true)) { \TlaPhp\unsupported("The setting {$name} of the connection is not modelled"); } }
    public function perform_(string $operation, mixed ...$arguments): mixed
    {
        return \TlaPhp\Php\Db::perform(function ($error) use ($operation, $arguments) {
            $info = [$error->sqlState, $error->errno, $error->text];
            $previous = new \PDOException($error->getMessage());
            \TlaPhp\write_property($previous, 'code', $error->sqlState);
            $previous->errorInfo = $info;
            $sql = match ($operation) { 'statement' => \TlaPhp\render($arguments[0]), 'sql' => ($arguments[1] ?? []) === [] ? $arguments[0] : \TlaPhp\render(\TlaPhp\sql('statement', $arguments[0], $arguments[1])), default => null };
            $class = str_starts_with($error->sqlState, '23') ? IntegrityException::class : Exception::class;
            return new $class($sql === null ? $error->getMessage() : $error->getMessage() . "\nThe SQL being executed was: " . $sql, $info, $error->sqlState, $previous);
        }, $operation, ...($this->countsFound_ ? \TlaPhp\Php\Db::countingFound($operation, $arguments) : $arguments));
    }
    public function result_(mixed $result): mixed { if (is_array($result) && isset($result['ids'])) { $this->lastId_ = \TlaPhp\Php\Db::lastId($result['ids'], $this->lastId_); return $result['rows'] ?? $result['count']; } return $result; }
    public function run_(array $statement): mixed { return $this->result_($this->perform_('statement', $statement)); }
    public function open() {}
    public function close() { \TlaPhp\unsupported('close() is not modelled'); }
    public function getIsActive() { return true; }
    public function getDriverName() { return \TlaPhp\Php\Db::isPostgres() ? 'pgsql' : 'mysql'; }
    public function createCommand($sql = null, $params = []) { return new Command($this, $sql, $params); }
    public function getLastInsertID($sequenceName = '') { return (string) $this->lastId_; }
    public function quoteTableName($name) { return $name; }
    public function quoteColumnName($name) { return $name; }
    public function quoteValue($value) { return is_string($value) ? "'" . str_replace("'", "''", $value) . "'" : $value; }
    public function getTransaction() { return $this->transaction_ !== null && $this->transaction_->getIsActive() ? $this->transaction_ : null; }
    public function beginTransaction($isolationLevel = null)
    {
        $transaction = $this->getTransaction() ?? ($this->transaction_ = new Transaction($this));
        $transaction->begin($isolationLevel);
        return $transaction;
    }
    public function transaction(callable $callback, $isolationLevel = null)
    {
        $transaction = $this->beginTransaction($isolationLevel);
        $level = $transaction->getLevel();
        try {
            $result = $callback($this);
            if ($transaction->getIsActive() && $transaction->getLevel() === $level) {
                $transaction->commit();
            }
        } catch (\Throwable $error) {
            if ($transaction->getIsActive() && $transaction->getLevel() === $level) {
                try {
                    $transaction->rollBack();
                } catch (\Exception) {
                    // Yii only logs it.
                }
            }
            throw $error;
        }
        return $result;
    }
}
/** A transaction inside another is a savepoint. */
class Transaction extends \yii\base\BaseObject
{
    const READ_UNCOMMITTED = 'READ UNCOMMITTED';
    const READ_COMMITTED = 'READ COMMITTED';
    const REPEATABLE_READ = 'REPEATABLE READ';
    const SERIALIZABLE = 'SERIALIZABLE';
    public $db;
    private int $level_ = 0;
    public function __construct($db) { $this->db = $db; }
    public function getIsActive() { return $this->level_ > 0; }
    public function getLevel() { return $this->level_; }
    public function begin($isolationLevel = null)
    {
        if ($this->level_ === 0) {
            if ($isolationLevel === self::READ_UNCOMMITTED) {
                \TlaPhp\unsupported('READ UNCOMMITTED is not modelled');
            }
            $this->db->perform_('begin', $isolationLevel === null ? null : strtolower($isolationLevel));
            $this->level_ = 1;
            $this->db->trigger(Connection::EVENT_BEGIN_TRANSACTION);
            return;
        }
        // Yii asks PDO first here and below: the database may have ended the transaction.
        \TlaPhp\Php\Db::inTransaction() ? $this->db->perform_('savepoint', "LEVEL{$this->level_}") : null;
        $this->level_++;
    }
    public function commit()
    {
        if ($this->level_ === 0) {
            throw new Exception('Failed to commit transaction: transaction was inactive.');
        }
        $this->level_--;
        if ($this->level_ > 0) {
            \TlaPhp\Php\Db::inTransaction() ? $this->db->perform_('release', "LEVEL{$this->level_}") : null;
            return;
        }
        \TlaPhp\Php\Db::inTransaction() ? $this->db->perform_('commit') : null;
        $this->db->trigger(Connection::EVENT_COMMIT_TRANSACTION);
    }
    public function rollBack()
    {
        if ($this->level_ === 0) {
            return;
        }
        $this->level_--;
        if ($this->level_ > 0) {
            \TlaPhp\Php\Db::inTransaction() ? $this->db->perform_('rollback_to', "LEVEL{$this->level_}") : null;
            return;
        }
        \TlaPhp\Php\Db::inTransaction() ? $this->db->perform_('rollback') : null;
        $this->db->trigger(Connection::EVENT_ROLLBACK_TRANSACTION);
    }
}

class Command extends \yii\base\Component
{
    const NOT_MODELLED = ['setRetryHandler', 'cache', 'noCache', 'pdoStatement', 'dropTable', 'truncateTable', 'renameTable', 'bindParam', 'checkIntegrity'];
    public $db;
    private ?string $sql_ = null;
    private array $params_ = [];
    private ?array $statement_ = null;
    public function __construct($db, $sql = null, array $params = [], ?array $statement = null) { [$this->db, $this->sql_, $this->statement_] = [$db, $sql, $statement]; $this->bindValues($params); }
    public function setSql($sql) { [$this->sql_, $this->statement_, $this->params_] = [$sql, null, []]; return $this; }
    public function getSql() { return $this->statement_ === null ? Condition::clean($this->sql_) : \TlaPhp\render($this->statement_); }
    /** The text that createCommand() or findBySql() take, with a FOR UPDATE at its end or not. */
    public function getRawSql()
    {
        if ($this->statement_ !== null || $this->params_ === []) {
            if ($this->statement_ !== null) {
                \TlaPhp\note('getRawSql() gives a statement with the same meaning, but not the very text of Yii.');
            }
            return $this->getSql();
        }
        if (!\TlaPhp\Php\Db::isRead($this->sql_)) {
            \TlaPhp\unsupported('getRawSql() of a statement with parameters is not modelled');
        }
        return \TlaPhp\render(\TlaPhp\sql('statement', Condition::clean($this->sql_), $this->params_));
    }
    public function bindValue($name, $value, $dataType = null) { $this->params_[$name] = Condition::plain($value); return $this; }
    public function bindValues($values) { foreach ($values as $name => $value) { $this->bindValue($name, $value); } return $this; }
    private function perform(): mixed { return $this->statement_ !== null ? $this->db->run_($this->statement_) : $this->db->result_($this->db->perform_('sql', Condition::clean($this->sql_), $this->params_)); }
    public function execute() { $result = $this->perform(); return is_array($result) ? count($result) : (int) $result; }
    public function queryAll($fetchMode = null) { return $this->perform(); }
    public function queryOne($fetchMode = null) { return $this->perform()[0] ?? false; }
    public function queryColumn() { return array_map(fn ($row) => reset($row), $this->perform()); }
    public function queryScalar() { $rows = $this->perform(); return $rows === [] ? false : reset($rows[0]); }
    private function make(array $statement): static { [$this->statement_, $this->sql_, $this->params_] = [$statement, null, []]; return $this; }
    private static function values(array $columns, array $params = []): array { return array_map(fn ($value) => Condition::value($value, $params), $columns); }
    /** A value for a JSON column is written as JSON, whatever it is: a string becomes a JSON string. */
    private static function json_(string $table, array $columns): array
    {
        $known = \TlaPhp\op('columns', Condition::clean($table))['columns'] ?? [];
        foreach ($columns as $name => $value) {
            if (($known[$name]['php'] ?? '') === 'json' && $value !== null && !$value instanceof \TlaPhp\Yii\Node && !$value instanceof \TlaPhp\Yii\BaseQuery) {
                $columns[$name] = \TlaPhp\Yii\Fixed::of(['val', json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]);
            }
        }
        return $columns;
    }
    public function insert($table, $columns) { return $this->make(\TlaPhp\Php\Db::insert(Condition::clean($table), [\TlaPhp\Yii\Tables::typed($table, self::values(self::json_($table, $columns)))])); }
    public function batchInsert($table, $columns, $rows) { return $this->make(\TlaPhp\Php\Db::insert(Condition::clean($table), array_map(fn ($row) => \TlaPhp\Yii\Tables::typed($table, self::values(self::json_($table, array_combine($columns, array_values($row))))), is_array($rows) ? $rows : iterator_to_array($rows)))); }
    public function upsert($table, $insertColumns, $updateColumns = true, $params = [])
    {
        $statement = \TlaPhp\Php\Db::insert(Condition::clean($table), [\TlaPhp\Yii\Tables::typed($table, self::values(self::json_($table, $insertColumns), $params))]);
        $statement['conflict'] = $updateColumns === false ? 'ignore' : 'update';
        $statement['set'] = $updateColumns === false ? [] : \TlaPhp\Yii\Tables::typed($table, self::values(self::json_($table, $updateColumns === true ? $insertColumns : $updateColumns), $params));
        return $this->make($statement);
    }
    public function update($table, $columns, $condition = '', $params = []) { return $this->make(\TlaPhp\Php\Db::update(Condition::clean($table), \TlaPhp\Yii\Tables::typed($table, self::values(self::json_($table, $columns), $params)), Condition::build($condition, $params))); }
    public function delete($table, $condition = '', $params = []) { return $this->make(\TlaPhp\Php\Db::delete(Condition::clean($table), Condition::build($condition, $params))); }
}

class Query extends \TlaPhp\Yii\BaseQuery
{
    const NOT_MODELLED = ['union', 'batch', 'each', 'withQuery', 'cache', 'noCache', 'fullJoin', 'emulateExecution'];
    public function __construct($config = []) { foreach ($config as $name => $value) { $this->{$name}($value); } }
    protected function connection_(?Connection $db): Connection { return $db ?? \Yii::$app->getDb(); }
    public function where($condition, $params = []): static { return $this->setWhere_($condition, $params); }
    public function createCommand($db = null) { return new Command($this->connection_($db), null, [], $this->statement_()); }
    public function all($db = null) { return $this->index_($this->rows_($this->connection_($db))); }
    public function one($db = null) { return $this->rows_($this->connection_($db))[0] ?? false; }
    public function scalar($db = null) { return $this->first_($this->connection_($db)); }
    public function column($db = null) { return array_map(fn ($row) => reset($row), $this->rows_($this->connection_($db))); }
    public function exists($db = null) { return $this->exists_($this->connection_($db)); }
    public function count($q = '*', $db = null) { return $this->aggregate_($this->connection_($db), 'count', $q); }
    public function sum($q, $db = null) { return \TlaPhp\Php\Db::explainSum($this->aggregate_($this->connection_($db), 'sum', $q)); }
    public function average($q, $db = null) { return $this->aggregate_($this->connection_($db), 'avg', $q); }
    public function min($q, $db = null) { return $this->aggregate_($this->connection_($db), 'min', $q); }
    public function max($q, $db = null) { return $this->aggregate_($this->connection_($db), 'max', $q); }
}

class ActiveQuery extends \TlaPhp\Yii\BaseActiveQuery
{
    const NOT_MODELLED = ['union', 'batch', 'each', 'withQuery', 'cache', 'noCache', 'fullJoin', 'emulateExecution', 'findFor'];
    public $modelClass;
    private ?array $sql_ = null;
    public function __construct($modelClass, $config = []) { $this->modelClass = $modelClass; $this->init(); }
    public function init() {}
    public function setSql_(string $sql, array $params): static { $this->sql_ = [$sql, $params]; return $this; }
    protected function make_(array $row): object { return $this->modelClass::fromRow_($row); }
    protected function sample_(): object { return \TlaPhp\construct($this->modelClass, null); }
    protected function tableName_(): string { return Condition::clean($this->modelClass::tableName()); }
    protected function key_(): ?string { return $this->modelClass::primaryKey()[0] ?? null; }
    protected function db_(): object { return $this->modelClass::getDb(); }
    protected function relationOf_(object $record, string $name): \TlaPhp\Yii\BaseActiveQuery { return $record->getRelation($name); }
    protected function newQuery_(): \TlaPhp\Yii\BaseActiveQuery { return new ActiveQuery($this->modelClass); }
    protected static function read_(object $record, string $column): mixed { return $record->{$column}; }
    protected static function relate_(object $record, string $name, mixed $related): void { $record->populateRelation($name, $related); }
    protected static function related_(object $record, string $name): mixed { return $record->isRelationPopulated($name) ? $record->getRelatedRecords()[$name] : null; }
    public function where($condition, $params = []): static { return $this->setWhere_($condition, $params); }
    private function bySql(): array { $rows = (new Command($this->db_(), ...$this->sql_))->queryAll(); return $this->isArray_ ? $rows : array_map($this->make_(...), $rows); }
    public function all($db = null) { return $this->sql_ === null ? $this->all_() : $this->index_($this->bySql()); }
    public function one($db = null) { return $this->sql_ === null ? $this->one_() : ($this->bySql()[0] ?? null); }
    public function createCommand($db = null) { return new Command($this->db_(), null, [], $this->prepared_()->statement_()); }
    public function scalar($db = null) { return $this->prepared_()->first_($this->db_()); }
    public function column($db = null) { return array_map(fn ($row) => reset($row), $this->prepared_()->rows_($this->db_())); }
    public function exists($db = null) { return $this->prepared_()->exists_($this->db_()); }
    public function count($q = '*', $db = null) { return $this->prepared_()->aggregate_($this->db_(), 'count', $q); }
    public function sum($q, $db = null) { return \TlaPhp\Php\Db::explainSum($this->prepared_()->aggregate_($this->db_(), 'sum', $q)); }
    public function average($q, $db = null) { return $this->prepared_()->aggregate_($this->db_(), 'avg', $q); }
    public function min($q, $db = null) { return $this->prepared_()->aggregate_($this->db_(), 'min', $q); }
    public function max($q, $db = null) { return $this->prepared_()->aggregate_($this->db_(), 'max', $q); }
}

class ActiveRecord extends \yii\base\Model
{
    /** Methods of the real class that are not here. `__call` would say that there is no such method. */
    const LACKS = [
        'canSetOldAttribute', 'unlinkAll', 'isPrimaryKey', 'getAttributeHint', 'loadRelationsFor', 'loadRelations', 'onUnsafeAttribute', 'loadMultiple',
        'validateMultiple', 'instance',
    ];
    const OP_INSERT = 0x01;
    const OP_UPDATE = 0x02;
    const OP_DELETE = 0x04;
    const OP_ALL = 0x07;
    const EVENT_INIT = 'init';
    const EVENT_AFTER_FIND = 'afterFind';
    const EVENT_BEFORE_INSERT = 'beforeInsert';
    const EVENT_AFTER_INSERT = 'afterInsert';
    const EVENT_BEFORE_UPDATE = 'beforeUpdate';
    const EVENT_AFTER_UPDATE = 'afterUpdate';
    const EVENT_BEFORE_DELETE = 'beforeDelete';
    const EVENT_AFTER_DELETE = 'afterDelete';
    const EVENT_AFTER_REFRESH = 'afterRefresh';
    private array $values_ = [];
    private ?array $old_ = null;
    private array $related_ = [];

    public function init() { parent::init(); $this->trigger(self::EVENT_INIT); }
    public static function getDb() { return \Yii::$app->getDb(); }
    public static function tableName() { return '{{%' . \yii\helpers\Inflector::camel2id(\yii\helpers\StringHelper::basename(static::class), '_') . '}}'; }
    private static function schema(): array { $table = Condition::clean(static::tableName()); return \TlaPhp\op('columns', $table) ?? throw new \yii\base\InvalidConfigException("The table does not exist: {$table}"); }
    public static function getTableSchema() { \TlaPhp\unsupported('getTableSchema() is not modelled'); }
    public static function primaryKey() { $id = self::schema()['id']; return $id === null ? [] : [$id]; }
    public function attributes() { return static::schema()['names']; }
    public function optimisticLock() { return null; }
    public function transactions() { return []; }
    public function isTransactional($operation) { return (($this->transactions()[$this->getScenario()] ?? 0) & $operation) !== 0; }

    // Attributes

    public function hasAttribute($name) { return array_key_exists($name, $this->values_) || in_array($name, $this->attributes(), true); }
    public function __get($name)
    {
        if (array_key_exists($name, $this->values_)) {
            return $this->values_[$name];
        }
        if ($this->hasAttribute($name)) {
            return null;
        }
        if (array_key_exists($name, $this->related_)) {
            return $this->related_[$name];
        }
        $value = parent::__get($name);
        if ($value instanceof ActiveQuery) {
            return $this->related_[$name] = $value->isMultiple_() ? $value->all() : $value->one();
        }
        return $value;
    }
    public function __set($name, $value) { if ($this->hasAttribute($name)) { $this->values_[$name] = $value; } else { parent::__set($name, $value); } }
    public function __isset($name) { return isset($this->values_[$name]) || (!$this->hasAttribute($name) && method_exists($this, "get{$name}") && $this->__get($name) !== null); }
    public function __unset($name) { unset($this->values_[$name], $this->related_[$name]); }
    public function canSetProperty($name, $checkVars = true, $checkBehaviors = true) { return $this->hasAttribute($name) || parent::canSetProperty($name, $checkVars); }
    public function getAttribute($name) { return $this->values_[$name] ?? null; }
    public function setAttribute($name, $value) { if (!$this->hasAttribute($name)) { throw new \yii\base\InvalidArgumentException($this::class . " has no attribute named \"{$name}\"."); } $this->values_[$name] = $value; }
    public function getOldAttributes() { return $this->old_ ?? []; }
    public function setOldAttributes($values) { $this->old_ = $values; }
    public function getOldAttribute($name) { return $this->old_[$name] ?? null; }
    public function setOldAttribute($name, $value) { $this->old_[$name] = $value; }
    public function markAttributeDirty($name) { unset($this->old_[$name]); }
    public function isAttributeChanged($name, $identical = true) { return array_key_exists($name, $this->values_) !== array_key_exists($name, $this->old_ ?? []) || (array_key_exists($name, $this->values_) && ($identical ? $this->values_[$name] !== $this->old_[$name] : $this->values_[$name] != $this->old_[$name])); }
    public function getDirtyAttributes($names = null)
    {
        $dirty = [];
        foreach ($this->values_ as $name => $value) {
            if (($names === null || in_array($name, $names, true)) && in_array($name, $this->attributes(), true) && ($this->old_ === null || !array_key_exists($name, $this->old_) || $value !== $this->old_[$name])) {
                $dirty[$name] = $value;
            }
        }
        return $dirty;
    }
    public function getIsNewRecord() { return $this->old_ === null; }
    public function setIsNewRecord($value) { $this->old_ = $value ? null : $this->values_; }
    public function getPrimaryKey($asArray = false) { $key = static::primaryKey()[0] ?? null; return $asArray ? [$key => $this->values_[$key] ?? null] : ($this->values_[$key] ?? null); }
    public function getOldPrimaryKey($asArray = false) { $key = static::primaryKey()[0] ?? throw new Exception($this::class . ' does not have a primary key.'); return $asArray ? [$key => $this->old_[$key] ?? null] : ($this->old_[$key] ?? null); }
    public function loadDefaultValues($skipIfSet = true) { foreach (static::schema()['columns'] ?? [] as $name => $column) { if ($column['default'] !== null && !is_array($column['default']) && (!$skipIfSet || !isset($this->values_[$name]))) { $this->values_[$name] = $column['default']; } } return $this; }
    public function equals($record) { return $record::class === $this::class && $this->getPrimaryKey() !== null && $this->getPrimaryKey() === $record->getPrimaryKey(); }

    // Reading

    public static function instantiate($row) { return new static(); }
    /** What a JSON column holds is decoded when a record is made of it. */
    public static function populateRecord($record, $row)
    {
        $known = \TlaPhp\op('columns', Condition::clean(static::tableName()))['columns'] ?? [];
        foreach ($row as $name => $value) {
            $record->values_[$name] = ($known[$name]['php'] ?? '') === 'json' && is_string($value) ? json_decode($value, true) : $value;
        }
        $record->old_ = $record->values_;
    }
    public static function fromRow_(array $row): static { $record = static::instantiate($row); $record::populateRecord($record, $row); $record->afterFind(); return $record; }
    public static function find() { return new ActiveQuery(static::class); }
    private static function byCondition(mixed $condition): ActiveQuery
    {
        $query = static::find();
        if ($condition instanceof Expression) {
            return $query->andWhere($condition);
        }
        if (!is_array($condition) || array_is_list($condition)) {
            $key = static::primaryKey()[0] ?? throw new \yii\base\InvalidConfigException('"' . static::class . '" must have a primary key.');
            $condition = [$key => is_array($condition) ? array_values($condition) : $condition];
        } else {
            foreach (array_keys($condition) as $name) {
                if (!in_array($name, static::schema()['names'], true) && !str_contains($name, '.')) {
                    throw new \yii\base\InvalidArgumentException("Key \"{$name}\" is not a column name and can not be used as a filter");
                }
            }
        }
        return $query->andWhere($condition);
    }
    public static function findOne($condition) { return static::byCondition($condition)->one(); }
    public static function findAll($condition) { return static::byCondition($condition)->all(); }
    public static function findBySql($sql, $params = []) { return static::find()->setSql_($sql, $params); }
    public function refresh()
    {
        $record = static::findOne($this->getPrimaryKey(true));
        if ($record === null) {
            return false;
        }
        [$this->values_, $this->old_, $this->related_] = [$record->values_, $record->old_, []];
        $this->afterRefresh();
        return true;
    }
    public function afterFind() { $this->trigger(self::EVENT_AFTER_FIND); }
    public function afterRefresh() { $this->trigger(self::EVENT_AFTER_REFRESH); }

    // Writing

    public static function updateAll($attributes, $condition = '', $params = []) { return static::getDb()->createCommand()->update(static::tableName(), $attributes, $condition, $params)->execute(); }
    public static function updateAllCounters($counters, $condition = '', $params = []) { $set = []; foreach ($counters as $name => $by) { $set[$name] = \TlaPhp\Yii\Fixed::of(['op', '+', ['col', $name], ['val', $by]]); } return static::updateAll($set, $condition, $params); }
    public static function deleteAll($condition = null, $params = []) { return static::getDb()->createCommand()->delete(static::tableName(), $condition, $params)->execute(); }
    private function inTransaction(int $operation, \Closure $do): mixed
    {
        if (!$this->isTransactional($operation)) {
            return $do();
        }
        $transaction = static::getDb()->beginTransaction();
        try {
            $result = $do();
            if ($result === false) {
                $transaction->rollBack();
            } else {
                $transaction->commit();
            }
            return $result;
        } catch (\Throwable $error) {
            $transaction->rollBack();
            throw $error;
        }
    }
    public function save($runValidation = true, $attributeNames = null) { return $this->getIsNewRecord() ? $this->insert($runValidation, $attributeNames) : $this->update($runValidation, $attributeNames) !== false; }
    public function insert($runValidation = true, $attributes = null)
    {
        if ($runValidation && !$this->validate($attributes)) {
            return false;
        }
        return $this->inTransaction(self::OP_INSERT, function () use ($attributes) {
            if (!$this->beforeSave(true)) {
                return false;
            }
            $values = $this->getDirtyAttributes($attributes);
            static::getDb()->createCommand()->insert(static::tableName(), $values)->execute();
            $key = static::primaryKey()[0] ?? null;
            if ($key !== null && !isset($this->values_[$key])) {
                $this->values_[$key] = $values[$key] = (int) static::getDb()->getLastInsertID();
            }
            $changed = array_fill_keys(array_keys($values), null);
            $this->old_ = $values;
            $this->afterSave(true, $changed);
            return true;
        });
    }
    public function update($runValidation = true, $attributeNames = null)
    {
        if ($runValidation && !$this->validate($attributeNames)) {
            return false;
        }
        return $this->inTransaction(self::OP_UPDATE, function () use ($attributeNames) {
            if (!$this->beforeSave(false)) {
                return false;
            }
            $values = $this->getDirtyAttributes($attributeNames);
            if ($values === []) {
                $this->afterSave(false, $values);
                return 0;
            }
            $condition = $this->getOldPrimaryKey(true);
            $lock = $this->optimisticLock();
            if ($lock !== null) {
                $condition[$lock] = $this->{$lock};
                $values[$lock] = $this->{$lock} + 1;
            }
            $rows = static::updateAll($values, $condition);
            if ($lock !== null && $rows === 0) {
                throw new StaleObjectException('The object being updated is outdated.');
            }
            if ($lock !== null) {
                $this->values_[$lock] = $values[$lock];
            }
            $changed = [];
            foreach ($values as $name => $value) {
                $changed[$name] = $this->old_[$name] ?? null;
                $this->old_[$name] = $value;
            }
            $this->afterSave(false, $changed);
            return $rows;
        });
    }
    /** Writes at once, without rules or events. */
    public function updateAttributes($attributes)
    {
        $names = [];
        foreach ($attributes as $name => $value) {
            if (is_int($name)) { $names[] = $value; } else { $this->{$name} = $value; $names[] = $name; }
        }
        $values = $this->getDirtyAttributes($names);
        if ($values === [] || $this->getIsNewRecord()) {
            return 0;
        }
        $rows = static::updateAll($values, $this->getOldPrimaryKey(true));
        foreach ($values as $name => $value) {
            $this->old_[$name] = $this->values_[$name];
        }
        return $rows;
    }
    public function updateCounters($counters)
    {
        if (static::updateAllCounters($counters, $this->getOldPrimaryKey(true)) === 0) {
            return false;
        }
        foreach ($counters as $name => $by) {
            $this->values_[$name] = ($this->values_[$name] ?? 0) + $by;
            $this->old_[$name] = $this->values_[$name];
        }
        return true;
    }
    public function delete()
    {
        return $this->inTransaction(self::OP_DELETE, function () {
            if (!$this->beforeDelete()) {
                return false;
            }
            $condition = $this->getOldPrimaryKey(true);
            $lock = $this->optimisticLock();
            if ($lock !== null) {
                $condition[$lock] = $this->{$lock};
            }
            $rows = static::deleteAll($condition);
            if ($lock !== null && $rows === 0) {
                throw new StaleObjectException('The object being deleted is outdated.');
            }
            $this->old_ = null;
            $this->afterDelete();
            return $rows;
        });
    }
    public function beforeSave($insert) { $event = new \yii\base\ModelEvent(); $this->trigger($insert ? self::EVENT_BEFORE_INSERT : self::EVENT_BEFORE_UPDATE, $event); return $event->isValid; }
    public function afterSave($insert, $changedAttributes) { $this->trigger($insert ? self::EVENT_AFTER_INSERT : self::EVENT_AFTER_UPDATE, new AfterSaveEvent(['changedAttributes' => $changedAttributes])); }
    public function beforeDelete() { $event = new \yii\base\ModelEvent(); $this->trigger(self::EVENT_BEFORE_DELETE, $event); return $event->isValid; }
    public function afterDelete() { $this->trigger(self::EVENT_AFTER_DELETE); }

    // Relations

    public function hasOne($class, $link) { return $class::find()->relation_($link, false, $this); }
    public function hasMany($class, $link) { return $class::find()->relation_($link, true, $this); }
    public function getRelation($name, $throwException = true)
    {
        $query = method_exists($this, "get{$name}") ? $this->{"get{$name}"}() : null;
        if (!$query instanceof ActiveQuery) {
            throw new \yii\base\InvalidArgumentException($this::class . " has no relation named \"{$name}\".");
        }
        return $query;
    }
    public function populateRelation($name, $records) { $this->related_[$name] = $records; }
    public function isRelationPopulated($name) { return array_key_exists($name, $this->related_); }
    public function getRelatedRecords() { return $this->related_; }
    public function link($name, $model, $extraColumns = [])
    {
        $relation = $this->getRelation($name);
        $via = $relation->getVia_();
        $link = $relation->getLink_();
        if ($via !== null) {
            if ($this->getIsNewRecord() || $model->getIsNewRecord()) {
                throw new \yii\base\InvalidCallException('Unable to link models: the models being linked cannot be newly created.');
            }
            $columns = $extraColumns;
            foreach ((is_array($via) ? $via[1] : $via)->getLink_() as $own => $column) { $columns[$own] = $this->{$column}; }
            foreach ($link as $column => $own) { $columns[$own] = $model->{$column}; }
            if (is_array($via)) {
                $class = $via[1]->modelClass;
                (new $class($columns))->insert(false);
            } else {
                static::getDb()->createCommand()->insert($via->statement_()['from'][0], $columns)->execute();
            }
        } else {
            $isMine = array_keys($link) === $model::primaryKey();
            $isNew = [$this->getIsNewRecord(), $model->getIsNewRecord()];
            if ($isMine && !$isNew[1]) {
                foreach ($link as $theirs => $own) { $this->{$own} = $model->{$theirs}; }
                $this->save(false);
            } elseif (!$isNew[0]) {
                foreach ($link as $theirs => $own) { $model->{$theirs} = $this->{$own}; }
                $model->save(false);
            } else {
                throw new \yii\base\InvalidCallException('Unable to link models: at most one model can be newly created.');
            }
        }
        if (!$relation->isMultiple_()) { $this->related_[$name] = $model; } elseif (isset($this->related_[$name])) { $this->related_[$name][] = $model; }
    }
    public function unlink($name, $model, $delete = false)
    {
        $relation = $this->getRelation($name);
        $via = $relation->getVia_();
        if ($via === null || is_array($via)) {
            \TlaPhp\unsupported('unlink() is modelled for viaTable() only');
        }
        $columns = [];
        foreach ($via->getLink_() as $own => $column) { $columns[$own] = $this->{$column}; }
        foreach ($relation->getLink_() as $column => $own) { $columns[$own] = $model->{$column}; }
        if (!$delete) {
            \TlaPhp\unsupported('unlink() that keeps the row of the table between is not modelled');
        }
        static::getDb()->createCommand()->delete($via->statement_()['from'][0], $columns)->execute();
        unset($this->related_[$name]);
    }
}

class ColumnSchemaBuilder extends \TlaPhp\Yii\Column {}
class Schema { const TYPE_PK = 'pk'; const TYPE_UPK = 'upk'; const TYPE_BIGPK = 'bigpk'; const TYPE_UBIGPK = 'ubigpk'; const TYPE_CHAR = 'char'; const TYPE_STRING = 'string'; const TYPE_TEXT = 'text'; const TYPE_TINYINT = 'tinyint'; const TYPE_SMALLINT = 'smallint'; const TYPE_INTEGER = 'integer'; const TYPE_BIGINT = 'bigint'; const TYPE_FLOAT = 'float'; const TYPE_DOUBLE = 'double'; const TYPE_DECIMAL = 'decimal'; const TYPE_DATETIME = 'datetime'; const TYPE_TIMESTAMP = 'timestamp'; const TYPE_DATE = 'date'; const TYPE_BOOLEAN = 'boolean'; const TYPE_MONEY = 'money'; const TYPE_JSON = 'json'; }
interface MigrationInterface {}
class Migration extends \yii\base\Component implements MigrationInterface
{
    public $db;
    public $compact = false;
    public function __construct($config = []) { $this->db = \Yii::$app->getDb(); parent::__construct($config); }
    public function up() { return $this->safeUp(); }
    public function safeUp() {}
    public function primaryKey($length = null) { return new ColumnSchemaBuilder('pk'); }
    public function bigPrimaryKey($length = null) { return new ColumnSchemaBuilder('bigpk'); }
    public function char($length = null) { return new ColumnSchemaBuilder('char', 0, $length); }
    public function string($length = null) { return new ColumnSchemaBuilder('string', 0, $length); }
    public function text() { return new ColumnSchemaBuilder('text'); }
    public function tinyInteger($length = null) { return new ColumnSchemaBuilder('tinyint'); }
    public function smallInteger($length = null) { return new ColumnSchemaBuilder('smallint'); }
    public function integer($length = null) { return new ColumnSchemaBuilder('integer'); }
    public function bigInteger($length = null) { return new ColumnSchemaBuilder('bigint'); }
    public function float($precision = null) { return new ColumnSchemaBuilder('float'); }
    public function double($precision = null) { return new ColumnSchemaBuilder('double'); }
    public function decimal($precision = null, $scale = null) { return new ColumnSchemaBuilder('decimal', $scale ?? 0, $precision); }
    public function money($precision = null, $scale = null) { return new ColumnSchemaBuilder('money', $scale ?? 4, $precision ?? 19); }
    public function dateTime($precision = null) { return new ColumnSchemaBuilder('datetime'); }
    public function timestamp($precision = null) { return new ColumnSchemaBuilder('timestamp'); }
    public function date() { return new ColumnSchemaBuilder('date'); }
    public function boolean() { return new ColumnSchemaBuilder('boolean'); }
    public function json() { return new ColumnSchemaBuilder('json'); }
    public function createTable($table, $columns, $options = null) { \TlaPhp\Yii\Tables::create($table, $columns); }
    public function addColumn($table, $column, $type) { \TlaPhp\Yii\Tables::change($table, [$column => $type]); }
    public function alterColumn($table, $column, $type) { \TlaPhp\Yii\Tables::change($table, [$column => $type]); }
    public function addPrimaryKey($name, $table, $columns) { \TlaPhp\Yii\Tables::key($table, \TlaPhp\Yii\Tables::list($columns)); }
    public function createIndex($name, $table, $columns, $unique = false) { if ($unique) { \TlaPhp\Yii\Tables::change($table, [], [\TlaPhp\Yii\Tables::list($columns)]); } }
    public function addForeignKey($name, $table, $columns, $refTable, $refColumns, $delete = null, $update = null) { \TlaPhp\Yii\Tables::change($table, [], [], [\TlaPhp\Yii\Tables::foreign($columns, $refTable, $refColumns, $delete)]); }
    public function addCommentOnColumn($table, $column, $comment) {}
    public function addCommentOnTable($table, $comment) {}
    public function insert($table, $columns) { $this->db->createCommand()->insert($table, $columns)->execute(); }
    public function batchInsert($table, $columns, $rows) { $this->db->createCommand()->batchInsert($table, $columns, $rows)->execute(); }
    public function update($table, $columns, $condition = '', $params = []) { $this->db->createCommand()->update($table, $columns, $condition, $params)->execute(); }
}
}

namespace yii\behaviors {
class AttributeBehavior extends \yii\base\Behavior
{
    public $attributes = [];
    public $value;
    public $skipUpdateOnClean = true;
    public $preserveNonEmptyValues = false;
    public function events() { return array_fill_keys(array_keys($this->attributes), 'evaluateAttributes'); }
    public function evaluateAttributes($event)
    {
        if ($this->skipUpdateOnClean && $event->name === \yii\db\ActiveRecord::EVENT_BEFORE_UPDATE && $this->owner->getDirtyAttributes() === []) {
            return;
        }
        $value = $this->getValue($event);
        foreach ((array) ($this->attributes[$event->name] ?? []) as $attribute) {
            if (is_string($attribute) && !($this->preserveNonEmptyValues && !empty($this->owner->{$attribute}))) {
                $this->owner->{$attribute} = $value;
            }
        }
    }
    protected function getValue($event) { return $this->value instanceof \Closure ? ($this->value)($event) : $this->value; }
}
class TimestampBehavior extends AttributeBehavior
{
    public $createdAtAttribute = 'created_at';
    public $updatedAtAttribute = 'updated_at';
    public function init()
    {
        if ($this->attributes === []) {
            $this->attributes = ['beforeInsert' => [$this->createdAtAttribute, $this->updatedAtAttribute], 'beforeUpdate' => $this->updatedAtAttribute];
        }
    }
    protected function getValue($event) { return $this->value === null ? time() : parent::getValue($event); }
    public function touch($attribute) { $this->owner->updateAttributes([$attribute => $this->getValue(null)]); }
}
class BlameableBehavior extends AttributeBehavior
{
    public $createdByAttribute = 'created_by';
    public $updatedByAttribute = 'updated_by';
    public function init() { if ($this->attributes === []) { $this->attributes = ['beforeInsert' => [$this->createdByAttribute, $this->updatedByAttribute], 'beforeUpdate' => $this->updatedByAttribute]; } }
    protected function getValue($event) { return $this->value === null ? \Yii::$app->get('user')->getId() : parent::getValue($event); }
}
}

namespace yii\caching {
interface CacheInterface { const MODELLED_BY = FileCache::class; }
abstract class Cache extends \yii\base\Component implements CacheInterface
{
    public $keyPrefix = '';
    public $defaultDuration = 0;
    public function __set($name, $value) { if (!in_array($name, ['redis', 'servers', 'cachePath', 'useMemcached', 'db', 'serializer'], true)) { parent::__set($name, $value); } }
    public function buildKey($key) { return $this->keyPrefix . (is_string($key) ? $key : json_encode($key) . ' (' . gettype($key) . ')'); }
    /** Null is a value too: get() of what is not there gives false. */
    private const NULL_ = ['kept' => null];
    private static function kept($value) { return $value === null ? self::NULL_ : \TlaPhp\freeze($value); }
    private function seconds($duration, $dependency): ?int { if ($dependency !== null) { \TlaPhp\unsupported('Dependencies of the cache are not modelled'); } $duration ??= $this->defaultDuration; return $duration > 0 ? $duration : null; }
    public function get($key) { $kept = \TlaPhp\op('cache_get', $this->buildKey($key)); return $kept === null ? false : ($kept === self::NULL_ ? null : \TlaPhp\thaw($kept)); }
    public function exists($key) { return \TlaPhp\op('cache_get', $this->buildKey($key)) !== null; }
    public function set($key, $value, $duration = null, $dependency = null) { return \TlaPhp\op('cache_put', $this->buildKey($key), self::kept($value), $this->seconds($duration, $dependency)); }
    public function add($key, $value, $duration = 0, $dependency = null) { return \TlaPhp\op('cache_add', $this->buildKey($key), self::kept($value), $this->seconds($duration, $dependency)); }
    public function delete($key) { return \TlaPhp\op('cache_forget', $this->buildKey($key)); }
    public function multiGet($keys) { $results = []; foreach ($keys as $key) { $results[$key] = $this->get($key); } return $results; }
    public function mget($keys) { return $this->multiGet($keys); }
    /** @return array the keys that were not written */
    public function multiSet($items, $duration = 0, $dependency = null) { $failed = []; foreach ($items as $key => $value) { if (!$this->set($key, $value, $duration, $dependency)) { $failed[] = $key; } } return $failed; }
    public function multiAdd($items, $duration = 0, $dependency = null) { $failed = []; foreach ($items as $key => $value) { if (!$this->add($key, $value, $duration, $dependency)) { $failed[] = $key; } } return $failed; }
    public function flush() { \TlaPhp\unsupported('flush() is not modelled'); }
    /** Reads, computes and writes in separate steps, as Yii does. */
    public function getOrSet($key, $callable, $duration = null, $dependency = null) { $value = $this->get($key); if ($value !== false) { return $value; } $value = $callable($this); $this->set($key, $value, $duration, $dependency); return $value; }
}
class FileCache extends Cache {}
class MemCache extends Cache {}
class ApcCache extends Cache {}
class DbCache extends Cache {}
class ArrayCache extends Cache { public function init() { \TlaPhp\unsupported('ArrayCache is of one request: not modelled'); } }
class DummyCache extends Cache { public function get($key) { return false; } public function set($key, $value, $duration = null, $dependency = null) { return true; } public function add($key, $value, $duration = 0, $dependency = null) { return true; } }
}
namespace yii\redis { class Cache extends \yii\caching\Cache {} class Mutex extends \yii\mutex\Mutex { public $redis; public $expire = 30; protected function seconds_(): int { return (int) $this->expire; } } class Connection { public function __construct() { \TlaPhp\unsupported('Commands of Redis are not modelled: use the cache or the mutex'); } } }

namespace yii\mutex {
/** Released by release(), at the end of the request, or when its process dies: only one in Redis runs out. */
abstract class Mutex extends \yii\base\Component
{
    public $autoRelease = true;
    public $keyPrefix;
    public $mutexPath;
    public $db;
    private array $mine_ = [];
    protected function seconds_(): int { return 0; }
    public function acquire($name, $timeout = 0)
    {
        if (isset($this->mine_[$name])) {
            return false;
        }
        $token = \TlaPhp\token();
        // One that waits either gets it in time or gives up.
        $isTaken = \TlaPhp\op('lock_get', "mutex {$name}", $token, $this->seconds_(), $this->seconds_() === 0);
        if (!$isTaken && $timeout > 0) {
            $isTaken = \TlaPhp\op('lock_block', "mutex {$name}", $token, $this->seconds_(), null, null, $this->seconds_() === 0);
            if (!$isTaken) {
                \TlaPhp\note('A wait for a mutex may time out: whoever has the mutex may be slow.');
            }
        }
        if ($isTaken) {
            $this->mine_[$name] = $token;
        }
        return $isTaken;
    }
    public function release($name)
    {
        if (!isset($this->mine_[$name])) {
            return false;
        }
        \TlaPhp\op('lock_release', "mutex {$name}", $this->mine_[$name]);
        unset($this->mine_[$name]);
        return true;
    }
    public function isAcquired($name) { return isset($this->mine_[$name]); }
    public function releaseAll_(): void { foreach ($this->autoRelease ? array_keys($this->mine_) : [] as $name) { $this->release($name); } }
}
class FileMutex extends Mutex {}
class MysqlMutex extends Mutex {}
class PgsqlMutex extends Mutex {}
}

namespace yii\queue {
interface JobInterface {}
interface RetryableJobInterface extends JobInterface {}
abstract class JobEvent extends \yii\base\Event { public $id; public $job; public $ttr; }
class PushEvent extends JobEvent { public $delay; public $priority; }
class ExecEvent extends JobEvent { public $attempt; public $result; public $error; public $retry; }
class LogBehavior extends \yii\base\Behavior { public $autoFlush = true; }
abstract class Queue extends \yii\base\Component
{
    const NOT_MODELLED = ['isWaiting', 'isReserved', 'isDone', 'status', 'run', 'listen', 'clear', 'remove', 'handleError', 'getWorkerPid'];
    const EVENT_BEFORE_PUSH = 'beforePush';
    const EVENT_AFTER_PUSH = 'afterPush';
    const EVENT_BEFORE_EXEC = 'beforeExec';
    const EVENT_AFTER_EXEC = 'afterExec';
    const EVENT_AFTER_ERROR = 'afterError';
    public $ttr = 300;
    public $attempts = 1;
    public $strictJobType = true;
    private $ttr_ = null;
    private $delay_ = null;
    private $priority_ = null;
    protected const IN_DATABASE = false;
    /** Whether a job that takes longer than its ttr goes to another worker, and one that failed waits for its end. */
    protected const HAS_LEASE = true;
    public function __set($name, $value) { if (!in_array($name, ['db', 'redis', 'channel', 'tableName', 'mutex', 'mutexTimeout', 'deleteReleased', 'commandClass', 'host', 'port', 'dsn', 'queueName', 'driver', 'serializer', 'path'], true)) { parent::__set($name, $value); } }
    public function init()
    {
        if ($this->ttr <= 0) {
            throw new \yii\base\InvalidConfigException('Default TTR must be greater that zero.');
        }
        if ($this->attempts <= 0) {
            throw new \yii\base\InvalidConfigException('Default attempts count must be greater that zero.');
        }
    }
    public function ttr($value) { $this->ttr_ = $value; return $this; }
    public function delay($value) { $this->delay_ = $value; return $this; }
    public function priority($value) { $this->priority_ = $value; return $this; }
    public function push($job)
    {
        \TlaPhp\note(static::IN_DATABASE ? 'The queue is a table of the database: a job pushed in a transaction appears with its commit.' : 'The queue is outside of the database: a job pushed in a transaction can run before its commit.');
        $event = new PushEvent(['job' => $job, 'ttr' => $this->ttr_ ?: ($job instanceof RetryableJobInterface ? $job->getTtr() : $this->ttr), 'delay' => $this->delay_ ?: 0, 'priority' => $this->priority_]);
        [$this->ttr_, $this->delay_, $this->priority_] = [null, null, null];
        $this->trigger(self::EVENT_BEFORE_PUSH, $event);
        if ($event->handled) {
            return null;
        }
        if ($this->strictJobType && !$event->job instanceof JobInterface) {
            throw new \yii\base\InvalidArgumentException('Job must be instance of JobInterface.');
        }
        if ($event->ttr <= 0) {
            throw new \yii\base\InvalidArgumentException('Job TTR must be greater that zero.');
        }
        if ($event->delay < 0) {
            throw new \yii\base\InvalidArgumentException('Job delay must be positive.');
        }
        if ($event->priority !== null) {
            if ($this instanceof \yii\queue\redis\Queue || $this instanceof \yii\queue\file\Queue) {
                throw new \yii\base\NotSupportedException('Job priority is not supported in the driver.');
            }
            \TlaPhp\note('The priority of jobs is not modelled: they are taken in the order they were pushed.');
        }
        $id = \TlaPhp\op('push', \yii\helpers\StringHelper::basename($event->job::class), ['runner' => self::class, 'class' => $event->job::class, 'body' => ['job' => \TlaPhp\freeze($event->job), 'id' => \Yii::$app->nameOf_($this) ?? 'queue', 'ttr' => (int) $event->ttr]], (int) $event->delay, static::IN_DATABASE, static::HAS_LEASE ? ['seconds' => (int) $event->ttr, 'name' => 'ttr', 'keeps' => true] : []);
        $event->id = $this instanceof \yii\queue\file\Queue ? $id : (string) $id;
        $this->trigger(self::EVENT_AFTER_PUSH, $event);
        return $event->id;
    }
    /** Whether a job that was not confirmed is dropped when it had all its attempts. Version 2.3.9 took that back until 3.0. */
    private static function dropsAborted(): bool
    {
        $version = \TlaPhp\version_of('yiisoft/yii2-queue');
        return $version === null || (int) $version >= 3 || $version === '2.3.8';
    }
    public static function work(array $body, int $attempts, array $entry): void
    {
        $queue = \Yii::$app->get($body['id']);
        $job = \TlaPhp\thaw($body['job']);
        if ($attempts > 1 && self::dropsAborted() && !($job instanceof RetryableJobInterface ? $job->canRetry($attempts - 1, null) : $attempts <= $queue->attempts)) {
            return;
        }
        $event = new ExecEvent(['id' => $queue instanceof \yii\queue\file\Queue ? $entry['id'] : (string) $entry['id'], 'job' => $job, 'ttr' => $body['ttr'], 'attempt' => $attempts, 'error' => null]);
        $queue->trigger(self::EVENT_BEFORE_EXEC, $event);
        if ($event->handled) {
            return;
        }
        if ($event->error === null) {
            try {
                $event->result = $event->job->execute($queue);
            } catch (\Throwable $error) {
                $event->error = $error;
            }
        }
        if ($event->error === null) {
            $queue->trigger(self::EVENT_AFTER_EXEC, $event);
            return;
        }
        $event->retry = $event->job instanceof RetryableJobInterface ? $event->job->canRetry($event->attempt, $event->error) : $event->attempt < $queue->attempts;
        $queue->trigger(self::EVENT_AFTER_ERROR, $event);
        \TlaPhp\op($event->retry ? 'job_release' : 'job_fail', $entry, 0);
        throw $event->error;
    }
}
}
namespace yii\queue\redis { class Queue extends \yii\queue\Queue {} }
namespace yii\queue\db { class Queue extends \yii\queue\Queue { protected const IN_DATABASE = true; } }
namespace yii\queue\file { class Queue extends \yii\queue\Queue {} }
namespace yii\queue\beanstalk { class Queue extends \yii\queue\Queue {} }
namespace yii\queue\amqp_interop { class Queue extends \yii\queue\Queue { protected const HAS_LEASE = false; } }
namespace yii\queue\sync { class Queue extends \yii\queue\Queue { public $handle; public function push($job) { \TlaPhp\unsupported('The sync queue is not modelled'); } } }

namespace yii\i18n { class Formatter extends \yii\base\Component { const NOT_MODELLED = ['asDate', 'asDatetime', 'asCurrency']; public function asDecimal($value, $decimals = null, $options = [], $textOptions = []) { return number_format((float) $value, $decimals ?? 2); } } }
namespace yii\mail { interface MailerInterface { const MODELLED_BY = ModelledMailer::class; } class ModelledMailer extends \yii\base\Component implements MailerInterface { public function compose($view = null, array $params = []) { return new ModelledMessage(); } }
/** A sent message is recorded: Model::recorded('mail') has who it was for and its subject. */
class ModelledMessage { private $to; private $subject; public function setTo($to) { $this->to = $to; return $this; } public function setFrom($from) { return $this; } public function setSubject($subject) { $this->subject = $subject; return $this; } public function setTextBody($text) { return $this; } public function setHtmlBody($html) { return $this; } public function send($mailer = null) { \TlaPhp\Php\Model::record('mail', [$this->to, $this->subject]); return true; } } }

namespace yii\web {
class HttpException extends \yii\base\UserException { public $statusCode; public function __construct($status, $message = null, $code = 0, $previous = null) { $this->statusCode = $status; parent::__construct((string) $message, $code, $previous); } }
class BadRequestHttpException extends HttpException { public function __construct($message = null, $code = 0, $previous = null) { parent::__construct(400, $message, $code, $previous); } }
class UnauthorizedHttpException extends HttpException { public function __construct($message = null, $code = 0, $previous = null) { parent::__construct(401, $message, $code, $previous); } }
class ForbiddenHttpException extends HttpException { public function __construct($message = null, $code = 0, $previous = null) { parent::__construct(403, $message, $code, $previous); } }
class NotFoundHttpException extends HttpException { public function __construct($message = null, $code = 0, $previous = null) { parent::__construct(404, $message, $code, $previous); } }
class ConflictHttpException extends HttpException { public function __construct($message = null, $code = 0, $previous = null) { parent::__construct(409, $message, $code, $previous); } }
class UnprocessableEntityHttpException extends HttpException { public function __construct($message = null, $code = 0, $previous = null) { parent::__construct(422, $message, $code, $previous); } }
class ServerErrorHttpException extends HttpException { public function __construct($message = null, $code = 0, $previous = null) { parent::__construct(500, $message, $code, $previous); } }
class Application extends \yii\base\Application {}
/** Scenarios fill it: `Yii::$app->request->setBodyParams([...])`. */
class Request extends \yii\base\Component
{
    private array $query_ = [];
    private array $body_ = [];
    private string $method_ = 'GET';
    public function __set($name, $value) { if (!in_array($name, ['cookieValidationKey', 'csrfParam', 'parsers', 'enableCsrfValidation', 'baseUrl'], true)) { parent::__set($name, $value); } }
    public function setQueryParams($values) { $this->query_ = $values; }
    public function setBodyParams($values) { $this->body_ = $values; $this->method_ = 'POST'; }
    public function getQueryParams() { return $this->query_; }
    public function getBodyParams() { return $this->body_; }
    public function getBodyParam($name, $defaultValue = null) { return $this->body_[$name] ?? $defaultValue; }
    public function getQueryParam($name, $defaultValue = null) { return $this->query_[$name] ?? $defaultValue; }
    public function get($name = null, $defaultValue = null) { return $name === null ? $this->query_ : $this->getQueryParam($name, $defaultValue); }
    public function post($name = null, $defaultValue = null) { return $name === null ? $this->body_ : $this->getBodyParam($name, $defaultValue); }
    public function getMethod() { return $this->method_; }
    public function getIsPost() { return $this->method_ === 'POST'; }
    public function getIsGet() { return $this->method_ === 'GET'; }
    public function getIsAjax() { return false; }
}
class Response extends \yii\base\Component
{
    const FORMAT_JSON = 'json';
    const FORMAT_HTML = 'html';
    const FORMAT_RAW = 'raw';
    public $format = 'html';
    public $data;
    public $content;
    public $statusText = 'OK';
    private int $status_ = 200;
    public function setStatusCode($value, $text = null) { $this->status_ = $value; return $this; }
    public function getStatusCode() { return $this->status_; }
    public function redirect($url, $statusCode = 302, $checkAjax = true) { return $this->setStatusCode($statusCode); }
}
interface IdentityInterface {}
class User extends \yii\base\Component
{
    /** Methods of the real class that are not here. `__call` would say that there is no such method. */
    const LACKS = [
        'loginByAccessToken', 'getReturnUrl', 'setReturnUrl', 'loginRequired', 'switchIdentity', 'checkRedirectAcceptable',
    ];
    private $identity_ = null;
    public function __set($name, $value) { if (!in_array($name, ['identityClass', 'enableAutoLogin', 'loginUrl', 'enableSession', 'identityCookie'], true)) { parent::__set($name, $value); } }
    public function getIdentity($autoRenew = true) { return $this->identity_; }
    public function setIdentity($identity) { $this->identity_ = $identity; }
    public function login($identity, $duration = 0) { $this->identity_ = $identity; return true; }
    public function logout($destroySession = true) { $this->identity_ = null; return true; }
    public function getIsGuest() { return $this->identity_ === null; }
    public function getId() { return $this->identity_?->getId(); }
    public function can($permissionName, $params = [], $allowCaching = true) { \TlaPhp\unsupported('Permissions are not modelled: bind the component user to your own'); }
}
class Controller extends \yii\base\Controller
{
    /** Methods of the real class that are not here. `__call` would say that there is no such method. */
    const LACKS = [
        'asXml', 'bindActionParams', 'createAction', 'getModules', 'getUniqueId', 'getRoute', 'renderContent', 'renderFile', 'getView', 'setView', 'getViewPath',
        'setViewPath', 'findLayoutFile',
    ];
    public $enableCsrfValidation = true;
    public $request = 'request';
    public $response = 'response';
    public function init() { parent::init(); [$this->request, $this->response] = [\Yii::$app->get('request'), \Yii::$app->get('response')]; }
    public function asJson($data) { $this->response->format = 'json'; $this->response->data = $data; return $this->response; }
    public function redirect($url, $statusCode = 302) { return $this->response->redirect($url, $statusCode); }
    public function refresh($anchor = '') { return $this->response->redirect(''); }
    public function goHome() { return $this->response->redirect('/'); }
    public function goBack($defaultUrl = null) { return $this->response->redirect('/'); }
}
}
namespace yii\rest { class Controller extends \yii\web\Controller { public $enableCsrfValidation = false; } }
namespace yii\console {
class Application extends \yii\base\Application {}
class ExitCode { const OK = 0; const UNSPECIFIED_ERROR = 1; const DATAERR = 65; const TEMPFAIL = 75; }
class Controller extends \yii\base\Controller {
    /** Methods of the real class that are not here. `__call` would say that there is no such method. */
    const LACKS = [
        'isColorEnabled', 'bindActionParams', 'ansiFormat', 'prompt', 'confirm', 'select', 'options', 'optionAliases', 'getOptionValues', 'getPassedOptions',
        'getPassedOptionValues', 'getHelpSummary', 'getHelp', 'getActionHelpSummary', 'getActionHelp', 'getActionArgsHelp', 'getActionOptionsHelp', 'createAction',
        'getModules', 'getUniqueId', 'getRoute', 'renderContent', 'renderFile', 'getView', 'setView', 'getViewPath', 'setViewPath', 'findLayoutFile',
    ];
    const EXIT_CODE_NORMAL = 0; const EXIT_CODE_ERROR = 1; public function stdout($string, ...$style) { return strlen($string); } public function stderr($string, ...$style) { return strlen($string); } }
}

namespace yii\base {
class ModelledApplication
{
    public static function start(): void { \Yii::$container = new \yii\di\Container(); new \yii\web\Application(); }
    public static function end(): void { if (\Yii::$app->isMade_('mutex')) { \Yii::$app->get('mutex')->releaseAll_(); } }
    public static function migrate(): void
    {
        foreach (['migrations', 'console/migrations'] as $directory) {
            foreach (\TlaPhp\migrations($directory) as $migration) {
                $problem = \TlaPhp\attempt(fn () => $migration->up(), true);
                if ($problem !== null) {
                    \TlaPhp\note("WARNING: a migration was not run to the end, so a table, a column or a unique key may be missing: {$problem}");
                }
            }
        }
    }
}
}
