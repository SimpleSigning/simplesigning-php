<?php

declare(strict_types=1);

namespace SimpleSigning\Exception;

/** An answer that isn't what the API gives: not JSON, without an id, or a file that doesn't match its SHA-256. */
final class UnexpectedAnswerException extends SimpleSigningException {}
