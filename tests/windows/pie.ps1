#requires -Version 7.4
param(
    [Parameter(Mandatory)][ValidateSet('8.2', '8.3', '8.4', '8.5', '8.6')][string] $Version,
    [Parameter(Mandatory)][ValidateSet('nts', 'ts')][string] $Mode,
    [string] $Assets,
    [string] $Php = 'php.exe',
    [string] $PiePhar
)

$ErrorActionPreference = 'Stop'
$PSNativeCommandUseErrorActionPreference = $true
$root = (Resolve-Path "$PSScriptRoot/../..").Path
$header = Get-Content "$root/php_xid.h" -Raw
if ($header -notmatch '(?m)^#define PHP_XID_VERSION "(\d+\.\d+\.\d+)"') { throw 'Expected a stable XID version' }
$expected = $Matches[1]
$source = Split-Path (& $Php -n -r 'echo PHP_BINARY;')
if ($Assets) { $Assets = (Resolve-Path $Assets).Path }
if ($PiePhar) { $PiePhar = (Resolve-Path $PiePhar).Path }

# Isolate both the target and PIE state. Windows PIE may also write extras next to php.exe.
function Test-XidPieInstall([string] $Name, [string] $Package) {
    $dir = (New-Item -ItemType Directory -Path $Name).FullName
    Copy-Item "$source/php.exe", "$source/*.dll" -Destination $dir
    New-Item -ItemType Directory -Path "$dir/ext", "$dir/conf.d" | Out-Null
    $env:PHPRC = "$dir\php.ini"
    $env:PHP_INI_SCAN_DIR = "$dir\conf.d"
    $env:PIE_WORKING_DIRECTORY = "$dir\pie"
    $env:COMPOSER_HOME = "$dir\composer"
    Set-Content $env:PHPRC "extension_dir=`"$dir\ext`""
    foreach ($extension in 'curl', 'openssl', 'mbstring', 'zip') {
        Copy-Item "$source/ext/php_$extension.dll" "$dir/ext"
        Add-Content $env:PHPRC "extension=$extension"
    }
    $target = "$dir\php.exe"
    $actual = & $target -r 'printf("%s %d.%d %s %d", PHP_OS_FAMILY, PHP_MAJOR_VERSION, PHP_MINOR_VERSION, PHP_ZTS ? "ts" : "nts", PHP_INT_SIZE);'
    if ($actual -ne "Windows $Version $Mode 8") { throw "Unexpected PHP build $actual" }
    & $target -r 'exit((int) extension_loaded("xid"));'
    if ($Assets) {
        & $target "$root/tests/pie/windows-check.php" $Assets $expected
    } else {
        Write-Host "PIE public install of $Package on $actual"
        & $target pie.phar install --no-interaction --no-cache "--with-php-path=$target" $Package
    }
    & $target --ri xid
    & $target "$root/tests/pie/check.php" $Version $expected
}

$work = [System.IO.Directory]::CreateTempSubdirectory('xid-pie-').FullName
$saved = @{}
foreach ($key in 'PHPRC', 'PHP_INI_SCAN_DIR', 'PIE_WORKING_DIRECTORY', 'COMPOSER_HOME') {
    $saved[$key] = [Environment]::GetEnvironmentVariable($key)
}
Push-Location $work
try {
    if ($PiePhar) {
        Copy-Item $PiePhar pie.phar
    } else {
        curl.exe -fsSL --retry 3 -o pie.phar https://github.com/php/pie/releases/download/1.6.4/pie.phar
    }
    if ((Get-FileHash pie.phar).Hash -ne '16e87b4e3870dc3045690afaf0b6833dab4af23b418cebd121aedb96ffe1946d') {
        throw 'Unexpected PIE 1.6.4 PHAR checksum'
    }

    if ($Assets) {
        Test-XidPieInstall 'local'
    } else {
        Test-XidPieInstall 'exact' "suyar/php-xid:$expected"
        Test-XidPieInstall 'stable' 'suyar/php-xid'
    }
} finally {
    Pop-Location
    foreach ($key in $saved.Keys) { [Environment]::SetEnvironmentVariable($key, $saved[$key]) }
    Remove-Item -LiteralPath $work -Recurse -Force
}
