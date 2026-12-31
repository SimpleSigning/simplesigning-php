<?php

declare(strict_types=1);

namespace SimpleSigning\Exception;

use RuntimeException;

/** What every exception of this package is. Its message is safe to log: it never holds the key or a value you sent. */
abstract class SimpleSigningException extends RuntimeException {}
