<?php

declare(strict_types=1);

namespace DawsonyWeb\ExportContracts\Reader;

/** A JSON number that must not be rounded by conversion to a PHP float. */
final readonly class JsonNumber
{
    public function __construct(public string $value) {}
}
