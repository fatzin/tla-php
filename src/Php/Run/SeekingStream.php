<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/** A UserStream whose class can seek: the host takes a stream for one that cannot when there is no such method. */
final class SeekingStream extends UserStream
{
    public function stream_seek(int $offset, int $whence): bool
    {
        return $this->isTrue($this->ask('stream_seek', [$offset, $whence], null));
    }
}
