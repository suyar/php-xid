<?php

declare(strict_types=1);

use Xid\Id;

// Run the pinned Go implementation in the same container, cgroup and user
// context as PHP. The host running Docker can have a different identity.
function verifyGoIdentity(Id $id, string $oracle): void
{
    $process = proc_open([$oracle, 'identity'], [1 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start the Go identity oracle');
    }
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $mask = ($id->pid() ^ getmypid()) & 0xffff;
    if (proc_close($process) !== 0 || trim($output) !== sprintf('%s %04x', bin2hex($id->machine()), $mask)) {
        throw new RuntimeException('Machine ID or effective PID mask differs from rs/xid');
    }
}

// Preserve exact source bytes including newlines, as in rs/xid.
function xidMachineSource(): string|false
{
    if (PHP_OS_FAMILY === 'Windows') {
        $registry = shell_exec('reg.exe query "HKLM\SOFTWARE\Microsoft\Cryptography" /v MachineGuid /reg:64');
        preg_match('/MachineGuid\s+REG_SZ\s+([a-fA-F0-9-]{36})/', (string) $registry, $matches);
        $host = $matches[1] ?? false;
    } elseif (PHP_OS_FAMILY === 'Darwin') {
        $ioreg = shell_exec('/usr/sbin/ioreg -rd1 -c IOPlatformExpertDevice');
        preg_match('/"IOPlatformUUID" = "([^"]+)"/', (string) $ioreg, $matches);
        $host = isset($matches[1]) ? strtolower($matches[1]) : false;
    } else {
        $host = @file_get_contents('/etc/machine-id');
        if ($host === false || $host === '') {
            $host = @file_get_contents('/sys/class/dmi/id/product_uuid');
        }
    }
    if ($host === false || $host === '') {
        $host = gethostname();
    }
    return $host;
}

function xidExpectedMachine(bool $container): string
{
    $source = xidMachineSource();
    if ($source === false || $source === '') {
        throw new RuntimeException('Missing automatic machine source');
    }
    $digest = hash('sha256', $source, true);
    if ($container) {
        $hostname = gethostname();
        if ($hostname === false || $hostname === '') {
            throw new RuntimeException('Missing container hostname');
        }
        $digest = hash('sha256', "xid:container:v1\0" . $digest . $hostname, true);
    }
    return substr($digest, 0, 3);
}
