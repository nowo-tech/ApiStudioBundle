<?php

declare(strict_types=1);

namespace Nowo\ApiStudioBundle\Assertion;

/**
 * Why a body could not be parsed for an assertion (1.27.0): `too_large`, `not_json`, `not_xml`, `dtd_refused`.
 */
final readonly class ParseFailure
{
    public function __construct(
        public string $code,
    ) {
    }
}
