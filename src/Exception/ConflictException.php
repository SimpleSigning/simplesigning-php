<?php

declare(strict_types=1);

namespace SimpleSigning\Exception;

/** 409: refused in the state it's in. `errorCode` says why: `not_ready`, `completed`, `not_open` and so on. */
final class ConflictException extends ApiException {}
