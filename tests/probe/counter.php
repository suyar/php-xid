<?php

declare(strict_types=1);

require_once __DIR__ . '/encode.php';

// A benchmark fixture for 64-bit PHP. The high bits are never encoded in an ID.
final class CounterProbe
{
    private const MARKER = 1 << 40;
    private readonly int $pid;

    public function __construct(
        private readonly string $prefix,
        private int $counter,
        private readonly ?string $key = null,
    ) {
        $this->pid = getmypid();
        if ($key !== null) {
            $value = apcu_entry($key, static fn (): int => self::MARKER + $counter);
            if (!is_int($value) || $value < self::MARKER) {
                throw new RuntimeException('Invalid APCu state');
            }
        }
    }

    public function next(): string
    {
        if (getmypid() !== $this->pid) {
            throw new RuntimeException('Reinitialize the probe after fork');
        }
        if ($this->key === null) {
            $n = $this->counter = ($this->counter + 1) & 0xffffff;
        } else {
            $value = apcu_inc($this->key);
            // On a missing key apcu_inc can create an integer starting at 1.
            if ($value === false || $value < self::MARKER) {
                throw new RuntimeException('APCu counter lost');
            }
            $n = $value & 0xffffff;
        }
        return encodePhp(pack('Na5Cn', time(), $this->prefix, $n >> 16, $n));
    }
}
