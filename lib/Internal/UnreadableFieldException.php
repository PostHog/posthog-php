<?php

namespace PostHog\Internal;

/**
 * A known field of a flag record has the wrong JSON type. The message is the field's wire path.
 *
 * @internal
 */
final class UnreadableFieldException extends \UnexpectedValueException
{
}
