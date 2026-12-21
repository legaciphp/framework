<?php

namespace Legaci\OpenApi;

/**
 * One difference between two OpenAPI documents, as Diff finds it.
 */
final class Change
{
    /** A client written for the old document can fail against the new one. */
    public const BREAKING = 'breaking';

    /** A deprecated route removed after its sunset date, as it said it would be. */
    public const SUNSET = 'sunset';

    /** Old clients keep working. */
    public const COMPATIBLE = 'compatible';

    /**
     * @param  self::BREAKING|self::SUNSET|self::COMPATIBLE  $kind
     * @param  string  $operation  Such as "GET /notes/{id}"
     * @param  string  $where  Such as "response 200: data[].title", or "" for the operation itself
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $operation,
        public readonly string $where,
        public readonly string $message,
    ) {
    }

    public function __toString(): string
    {
        return $this->operation.($this->where === '' ? '' : " · {$this->where}").": {$this->message}";
    }
}
