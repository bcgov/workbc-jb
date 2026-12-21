<?php

declare(strict_types=1);

namespace WorkBC\TesterPortal;

/** Somebody else changed the IP set between our read and our write. Read again and retry. */
final class LockConflictException extends \RuntimeException
{
}
