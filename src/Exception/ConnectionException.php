<?php

declare(strict_types=1);

namespace SimpleSigning\Exception;

/**
 * No answer came back: no connection, a dropped one, or a call that took too long. The call may have worked all the
 * same. Sending a request again with the same body and the same idempotency key never sends it twice.
 */
final class ConnectionException extends SimpleSigningException {}
