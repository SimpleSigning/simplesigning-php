<?php

declare(strict_types=1);

namespace SimpleSigning\Exception;

/** 422: the body was refused, and nothing was done. `errors` names every problem by its path. */
final class ValidationException extends ApiException {}
