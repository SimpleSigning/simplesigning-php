<?php

declare(strict_types=1);

namespace SimpleSigning\Exception;

/** A webhook that isn't from Simple Signing, was changed on its way, or is too old. Answer it with a 400. */
final class WebhookVerificationException extends SimpleSigningException {}
