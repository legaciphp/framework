<?php

namespace Legaci\Queue;

/**
 * Where a queue keeps the jobs that wait to run: the database or Redis.
 * Failed jobs go to the failed jobs table whichever keeps the rest.
 *
 * @phpstan-type Job array{id: int, queue: string, payload: string, attempts: int, reserved?: string}
 */
interface Driver
{
    /**
     * Add a serialized job that becomes due at $availableAt, and return its ID.
     */
    public function push(string $queue, string $payload, int $availableAt): int;

    /**
     * Claim the next due job on $queue, or one whose worker stopped more
     * than $retryAfter seconds ago, counting the claim as an attempt. Only
     * one worker gets each claim.
     *
     * @return Job|null
     */
    public function reserve(string $queue, int $retryAfter): ?array;

    /**
     * @param  Job  $job  A job reserve() returned
     */
    public function delete(array $job): void;

    /**
     * Put a claimed job back, to run again at $availableAt.
     *
     * @param  Job  $job  A job reserve() returned
     */
    public function release(array $job, int $availableAt): void;
}
