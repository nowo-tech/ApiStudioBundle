<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Assertion;

/**
 * A decoded JSON document (any JSON value, `null` included) (1.27.0).
 */
final readonly class JsonValue
{
    public function __construct(
        public mixed $value,
    ) {
    }
}
