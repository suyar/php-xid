<?php

declare(strict_types=1);

function check(bool $condition, string $label): void
{
    if (!$condition) {
        throw new RuntimeException("Failed: $label");
    }
}

function rejects(string $exception, callable $call): void
{
    try {
        $call();
    } catch (Throwable $e) {
        if ($e instanceof $exception) {
            return;
        }
        throw $e;
    }
    throw new RuntimeException("Expected $exception");
}
