#requires -Version 7.4
param(
    [Parameter(Mandatory)][ValidateSet('8.2', '8.3', '8.4', '8.5', '8.6')][string] $Version,
    [Parameter(Mandatory)][ValidateSet('nts', 'ts')][string] $Mode
)

$ErrorActionPreference = 'Stop'
$PSNativeCommandUseErrorActionPreference = $true
Set-Location "$PSScriptRoot/../.."
$reports = (New-Item -ItemType Directory -Force reports).FullName

# php/php-windows-builder creates one subdirectory with the matching PHP and SDK.
$builds = @(Get-ChildItem "$env:RUNNER_TEMP/xid-build" -Directory |
    Where-Object { Test-Path "$($_.FullName)/php-bin/php.exe" })
if ($builds.Count -ne 1) { throw 'Expected exactly one PHP build directory' }
$build = $builds[0].FullName
$release = if ($Mode -eq 'ts') { 'Release_TS' } else { 'Release' }
$php = "$build/php-bin/php.exe"
$dll = (Get-Item "$build/x64/$release/php_xid.dll").FullName
$options = @('-n', '-d', "extension_dir=$build/php-bin/ext", '-d', "extension=$dll")
$actual = & $php @options -r 'printf("%d.%d %s %d", PHP_MAJOR_VERSION, PHP_MINOR_VERSION, PHP_ZTS ? "ts" : "nts", PHP_INT_SIZE);'
if ($actual -ne "$Version $Mode 8") { throw "Unexpected PHP build $actual" }
& $php @options --ri xid

# Give run-tests.php the same module paths, including the stock PDO SQLite DLL.
$env:TEST_PHP_EXECUTABLE = $php
$env:REPORT_EXIT_STATUS = '1'
$count = @(Get-ChildItem tests/cli -Filter '*.phpt' -File).Count
& $php -n "$build/run-tests.php" @options -q --offline --no-color --show-diff tests/cli |
    Tee-Object -FilePath "$reports/phpt.log"
if (!$count -or !(Select-String -Path "$reports/phpt.log" -Pattern "^Tests passed\s*:\s*$count\b" -Quiet)) {
    throw "Expected all $count PHPTs to pass without skips or warnings"
}

$oracle = "$build/oracle.exe"
go -C tests/reference build -mod=readonly -o $oracle .
& $oracle > "$build/vectors"
& $oracle mutations > "$build/mutations"
& $php @options tests/cli/interop.php $build $Version $oracle
Get-Content "$build/php-ids" | & $oracle verify
Copy-Item $dll -Destination $reports

& $php @options bench/cli.php | Tee-Object -FilePath "$reports/cli.json"

# Build each comparison DLL in its own sibling directory, sharing the SDK and ..\deps.
function New-XidComparisonDll {
    param([string] $Label, [string] $SourceDir, [string] $ExpectedVersion)

    $old = (New-Item -ItemType Directory -Path "$build-$Label").FullName
    foreach ($file in 'config.w32', 'xid.c', 'php_xid.h', 'xid_core.h') {
        Copy-Item "$SourceDir/$file" -Destination $old
    }
    foreach ($header in 'xid_machine.h', 'xid_windows.h') {
        if (Test-Path "$SourceDir/$header") {
            Copy-Item "$SourceDir/$header" -Destination $old
        }
    }
    Copy-Item "$build/task.bat" -Destination $old
    $vs = Get-VsVersion -PhpVersion $Version
    $toolset = if ($vs.vs -ne 'vs18') { '-s', $vs.toolset }
    $originalPath = $env:PATH
    Push-Location $old
    try {
        $env:PATH = "$build\..\deps\bin;$build\php-dev;$build\php-bin;$build\php-sdk\msys2;$build\php-sdk\bin;$originalPath"
        & "$build/php-sdk/phpsdk-starter.bat" -c $vs.vs -a x64 @toolset -t task.bat |
            Tee-Object -FilePath "$reports/$Label-build.log" | Out-Host
    } finally {
        $env:PATH = $originalPath
        Pop-Location
    }
    $builtDll = (Get-Item "$old/x64/$release/php_xid.dll").FullName
    $previous = & $php -n -d "extension=$builtDll" -r 'echo phpversion("xid");'
    if ($previous -ne $ExpectedVersion) { throw "Expected $Label $ExpectedVersion, got $previous" }
    return $builtDll
}

$compare = @()
if ($env:XID_BASELINE_DIR) {
    $compare += @('--baseline', (New-XidComparisonDll 'baseline' $env:XID_BASELINE_DIR '0.4.1'))
}
if ($env:XID_REFERENCE_DIR) {
    $compare += @('--reference', (New-XidComparisonDll 'reference' $env:XID_REFERENCE_DIR '0.4.0'))
}
python bench/compare/run.py $Version --extension $dll --php $php @compare > "$reports/compare.json"
python bench/compare/summary.py "$reports/compare.json" >> $env:GITHUB_STEP_SUMMARY
