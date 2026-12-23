<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/** What the host puts on a stream for a filter that the program registered. It hands each call to the object of the program. */
final class UserFilter extends \php_user_filter
{
    private ?Obj $object = null;
    private ?Disk $disk = null;

    public function onCreate(): bool
    {
        [$this->disk, $name, $filter] = Disk::readFilter($this->filtername);
        $interpreter = $this->disk->getInterpreter();
        $class = $interpreter->findClass($name);
        if ($class === null) {
            $this->disk->complain("User-filter \"{$filter}\" requires class \"{$name}\", but that class is not defined");
            return false;
        }
        try {
            $this->object = $interpreter->allocate($class);
        } catch (\Throwable $error) {
            $this->disk->thrown = $error;
            return false;
        }
        $interpreter->setProperty($this->object, 'filtername', $filter, null);
        $interpreter->setProperty($this->object, 'params', $this->params, null);
        return $class->getMethod('oncreate') === null || $interpreter->withoutLimit(fn () => $interpreter->callMethod($this->object, 'onCreate')) !== false;
    }

    /**
     * @param resource $in
     * @param resource $out
     * @param int $consumed
     */
    public function filter($in, $out, &$consumed, bool $closing): int
    {
        if ($this->object === null || $this->disk === null || $this->disk->isOver) {
            return PSFS_ERR_FATAL;
        }
        $interpreter = $this->disk->getInterpreter();
        $hasStream = array_key_exists('stream', $this->object->props) || isset($interpreter->classOf($this->object)->properties['stream']);
        if ($hasStream) {
            $this->giveStream($in, is_resource($this->stream) && !$this->disk->isEnding ? $this->stream : null);
        }
        $args = [$in, $out];
        $args[] = &$consumed;
        $args[] = $closing;
        if ($interpreter->classOf($this->object)->getMethod('filter') === null) {
            $this->disk->complain('Failed to call filter function');
            return PSFS_ERR_FATAL;
        }
        try {
            $result = $interpreter->withoutLimit(fn () => $interpreter->callMethod($this->object, 'filter', $args));
        } catch (\Throwable $error) {
            $this->warnOfRest($in);
            throw $error;
        }
        if ($hasStream) {
            $this->giveStream($in, null);
        }
        return is_scalar($result) ? (int) $result : 0;
    }

    /** @param resource $in */
    private function giveStream($in, mixed $stream): void
    {
        $interpreter = $this->disk?->getInterpreter();
        if ($interpreter === null || $this->object === null) {
            return;
        }
        try {
            $class = $interpreter->classOf($this->object);
            $function = new FunctionDef('', new \PhpParser\Node\Expr\Variable('this'), [], null, [], $class->file, true, false, false, $class);
            $interpreter->setProperty($this->object, 'stream', $stream, new Scope($function, $interpreter->current, $this->object, $class, $class));
        } catch (\Throwable $error) {
            $this->warnOfRest($in);
            throw $error;
        }
    }

    /** The host says nothing while there is an exception. @param resource $in */
    private function warnOfRest($in): void
    {
        if (stream_bucket_make_writeable($in) !== null) {
            $this->disk?->complain('Unprocessed filter buckets remaining on input brigade');
        }
    }

    public function onClose(): void
    {
        if ($this->object !== null && $this->disk?->isOver === false && $this->disk->getInterpreter()->classOf($this->object)->getMethod('onclose') !== null) {
            $this->disk->getInterpreter()->callMethod($this->object, 'onClose');
        }
    }
}
