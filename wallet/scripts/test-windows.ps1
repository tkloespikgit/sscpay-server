#Requires -Version 7.4
# Run on a clean, non-administrator Windows account. Transfer the check file independently from the ZIP.
param(
    [Parameter(Mandatory)][string] $Installer,
    [Parameter(Mandatory)][string] $Checks
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
if (!$IsWindows -or [Runtime.InteropServices.RuntimeInformation]::OSArchitecture -ne 'X64' -or
    [Runtime.InteropServices.RuntimeInformation]::ProcessArchitecture -ne 'X64' -or
    ([Security.Principal.WindowsPrincipal]::new([Security.Principal.WindowsIdentity]::GetCurrent())).IsInRole(
        [Security.Principal.WindowsBuiltInRole]::Administrator)) {
    throw 'Use an isolated, non-administrator Windows x64 session.'
}
$installer = (Get-Item -LiteralPath $Installer).FullName
$expected = Get-Content -LiteralPath $Checks -Raw | ConvertFrom-Json
$channel = $expected.channel
$Version = $expected.version
$CertificateSha256 = $expected.certificateSha256
$InstallerSha256 = $expected.installerSha256
$AppSha256 = $expected.appSha256
$UninstallerSha256 = $expected.uninstallerSha256
foreach ($hash in @($CertificateSha256, $InstallerSha256, $AppSha256, $UninstallerSha256)) {
    if ($hash -isnot [string] -or $hash -notmatch '\A[0-9a-fA-F]{64}\z') { throw 'Invalid release digest.' }
}
if ($channel -cnotin @('main', 'dev') -or $Version -isnot [string] -or
    $Version -notmatch '\A(0|[1-9][0-9]{0,4})(\.(0|[1-9][0-9]{0,4})){2}\z' -or
    ($channel -ceq 'main' -and $expected.release -cne $Version) -or
    ($channel -ceq 'dev' -and $expected.release -cnotmatch ('\A' + [regex]::Escape($Version) + '-dev\.[a-f0-9]{40}\z')) -or
    [IO.Path]::GetFileName($installer) -cne "SSCPay-Wallet-$($expected.release)-win32-x64.exe") {
    throw 'Unexpected version, installer or release channel.'
}
$dev = $channel -ceq 'dev'
$product = if ($dev) { 'SSCPay Wallet Dev' } else { 'SSCPay Wallet' }
$packageName = if ($dev) { 'sscpay-wallet-dev' } else { 'sscpay-wallet' }
$label = if ($dev) { '测试发布版 · 仅限测试网' } else { '正式发布版 · 主网默认只读' }
$wallet = Split-Path -Parent $PSScriptRoot

function Assert-WalletSignature([string] $Path, [string] $ExpectedSha256) {
    $file = Get-Item -LiteralPath $Path
    if ($file.PSIsContainer -or $file.Attributes.HasFlag([IO.FileAttributes]::ReparsePoint)) {
        throw "Expected a regular file for $Path."
    }
    $stream = [IO.File]::OpenRead($Path)
    $reader = [Reflection.PortableExecutable.PEReader]::new($stream)
    try {
        # Only accept the exact bytes verified by osslsigncode on the signing runner.
        $stream.Position = 0
        if ([Convert]::ToHexString([Security.Cryptography.SHA256]::HashData($stream)) -ne $ExpectedSha256) {
            throw "Signed file digest mismatch for $Path."
        }
        # For the PE certificate table the address is a file offset. Expect one WIN_CERTIFICATE.
        $entry = $reader.PEHeaders.PEHeader.CertificateTableDirectory
        if ($entry.Size -le 8 -or $entry.Size -gt 1MB -or
            $entry.RelativeVirtualAddress + $entry.Size -ne $stream.Length) {
            throw "Missing or malformed certificate table on $Path."
        }
        $stream.Position = $entry.RelativeVirtualAddress
        $binary = [IO.BinaryReader]::new($stream)
        if ($binary.ReadUInt32() -ne $entry.Size -or $binary.ReadUInt16() -ne 0x0200 -or $binary.ReadUInt16() -ne 2) {
            throw "Expected a single embedded PKCS#7 signature on $Path."
        }
        $cms = [Security.Cryptography.Pkcs.SignedCms]::new()
        $cms.Decode($binary.ReadBytes($entry.Size - 8))
        if ($cms.ContentInfo.ContentType.Value -ne '1.3.6.1.4.1.311.2.1.4' -or $cms.SignerInfos.Count -ne 1 -or
            $cms.SignerInfos[0].DigestAlgorithm.Value -ne '2.16.840.1.101.3.4.2.1') {
            throw "Expected an Authenticode signature with SHA-256 on $Path."
        }
        # Trust only the pinned DER fingerprint for this check. Never import a root certificate.
        $signer = $cms.SignerInfos[0].Certificate
        if (!$signer -or $signer.GetCertHashString([Security.Cryptography.HashAlgorithmName]::SHA256) -ne $CertificateSha256) {
            throw "Unexpected signing certificate on $Path."
        }
        $cms.CheckSignature($true)
    } finally {
        $reader.Dispose()
    }
}

function Assert-WalletPayload([string] $Directory, [string] $Uninstaller) {
    $exe = Join-Path $Directory 'SSCPay Wallet.exe'
    Assert-WalletSignature $exe $AppSha256
    Assert-WalletSignature $Uninstaller $UninstallerSha256
    $reader = [Reflection.PortableExecutable.PEReader]::new([IO.File]::OpenRead($exe))
    try {
        if ($reader.PEHeaders.CoffHeader.Machine -ne [Reflection.PortableExecutable.Machine]::Amd64) {
            throw 'Expected a Windows x64 wallet executable.'
        }
    } finally {
        $reader.Dispose()
    }
    $resources = Join-Path $Directory 'resources'
    $package = Get-Content -LiteralPath (Join-Path $resources 'app\package.json') -Raw | ConvertFrom-Json
    if ($package.name -cne $packageName -or $package.version -cne $Version -or
        $package.releaseChannel -cne $channel -or $package.mainnetEligible -isnot [bool] -or $package.mainnetEligible -ne (!$dev) -or
        $package.productName -cne $product -or $package.main -cne 'dist/src/main.js' -or
        (Test-Path -LiteralPath (Join-Path $resources 'default_app.asar'))) {
        throw 'Unexpected packaged application or version.'
    }
    $page = Get-Content -LiteralPath (Join-Path $resources 'app\ui\index.html') -Raw
    if (!$page.Contains("v$Version</span>") -or !$page.Contains($label) -or
        !$page.Contains(('data-channel="' + $channel + '"')) -or
        ($dev -and $page.Contains('主网')) -or (!$dev -and $page.Contains('测试网'))) {
        throw 'The wallet UI has an incorrect version or distribution channel.'
    }
    if (!$page.Contains('src="/qr.js"') -or
        !(Test-Path -LiteralPath (Join-Path $resources 'app\ui\qr.js') -PathType Leaf) -or
        !(Test-Path -LiteralPath (Join-Path $resources 'app\dist\src\workspace.js') -PathType Leaf)) {
        throw 'Missing wallet workspace or QR code resources.'
    }
}

function Get-WalletProbeStage([string] $Root) {
    $profiles = @(Get-ChildItem -LiteralPath $Root -Directory -Filter 'sscpay-self-test-*' -Force)
    if (!$profiles.Count) { return 'before-profile' }
    if ($profiles.Count -ne 1) { return 'multiple-profiles' }
    $file = Join-Path $profiles[0].FullName 'self-test.stage'
    if (!(Test-Path -LiteralPath $file -PathType Leaf)) { return 'missing-stage' }
    $stage = [IO.File]::ReadAllText($file)
    if ($stage -cin @('profile', 'ready', 'page', 'storage', 'passed')) { return $stage }
    return 'invalid-stage'
}

function Invoke-WalletProcess(
    [string] $Path, [string] $ExpectedSha256, [string[]] $Arguments, [int[]] $ExpectedExitCodes = @(0),
    [ValidateSet('startup', 'reject-user-data-dir')][string] $Probe
) {
    Assert-WalletSignature $Path $ExpectedSha256
    $start = [Diagnostics.ProcessStartInfo]::new($Path)
    $start.WorkingDirectory = $PSScriptRoot
    $start.UseShellExecute = $false
    foreach ($argument in $Arguments) { $start.ArgumentList.Add($argument) }
    $root = $null
    $process = $null
    try {
        if ($Probe) {
            Write-Host "Windows wallet self-test: $Probe"
            $root = [IO.Directory]::CreateTempSubdirectory('sscpay-probe-').FullName
            $start.Environment['TEMP'] = $root
            $start.Environment['TMP'] = $root
            $start.Environment['SSCPAY_WALLET_SELF_TEST_PARENT'] = '1'
        }
        $process = [Diagnostics.Process]::Start($start)
        $timedOut = !$process.WaitForExit(120000)
        if ($timedOut) {
            $process.Kill($true)
            if (!$process.WaitForExit(5000)) { throw "Failed to stop $Path ($Probe)." }
        }
        $stage = if ($Probe) { Get-WalletProbeStage $root } else { 'installer' }
        if ($timedOut) { throw "Timed out running $Path ($Probe, stage: $stage)." }
        if ($process.ExitCode -notin $ExpectedExitCodes) {
            throw "Unexpected exit code $($process.ExitCode) from $Path ($Probe, stage: $stage)."
        }
        if (($Probe -eq 'startup' -and $stage -cne 'passed') -or
            ($Probe -eq 'reject-user-data-dir' -and $stage -cne 'before-profile')) {
            throw "Unexpected Windows self-test result ($Probe, stage: $stage)."
        }
        if ($Probe -and (Get-ChildItem -LiteralPath $root -Recurse -Force -Filter 'addresses.sqlite*')) {
            throw 'Self-test created a wallet database in its temporary profile.'
        }
    } finally {
        if ($process) { $process.Dispose() }
        if ($root) {
            # Only the parent can clean this private directory after Chromium releases its handles.
            for ($attempt = 0; ; $attempt++) {
                try { [IO.Directory]::Delete($root, $true); break }
                catch [IO.IOException], [UnauthorizedAccessException] {
                    if ($attempt -ge 20) { throw }
                    Start-Sleep -Milliseconds 250
                }
            }
        }
    }
}

if ([version]$Version -le [version]'0.8.0' -or ($Version.Split('.') | Where-Object { [int]$_ -gt 65535 })) {
    throw 'A release version compatible with Windows is required.'
}
Assert-WalletSignature $installer $InstallerSha256
$metadata = [Diagnostics.FileVersionInfo]::GetVersionInfo($installer)
if ($metadata.ProductName -cne $product -or $metadata.ProductVersion -cnotin @($Version, "$Version.0")) {
    throw 'Installer metadata does not match the expected wallet version.'
}

$directory = Join-Path $env:LOCALAPPDATA "Programs\$product"
$data = Join-Path $env:LOCALAPPDATA "$product\User Data"
$shortcut = Join-Path ([Environment]::GetFolderPath('Programs')) "$product.lnk"
$entry = "Software\Microsoft\Windows\CurrentVersion\Uninstall\$product"
$registry = [Microsoft.Win32.RegistryKey]::OpenBaseKey('CurrentUser', 'Registry32')
if ((Test-Path -LiteralPath $directory) -or (Test-Path -LiteralPath $data) -or
    (Test-Path -LiteralPath $shortcut) -or $registry.OpenSubKey($entry)) {
    throw 'Test requires a clean user profile.'
}

# Exercise the real per-user installer without opening or creating a wallet.
$marker = Join-Path $data 'preserve-during-wallet-test.txt'
[IO.Directory]::CreateDirectory($data) | Out-Null
[IO.File]::WriteAllText($marker, $InstallerSha256)
Invoke-WalletProcess $installer $InstallerSha256 @('/S')
$exe = Join-Path $directory 'SSCPay Wallet.exe'
$uninstaller = Join-Path $directory 'Uninstall.exe'
Assert-WalletPayload $directory $uninstaller
$key = $registry.OpenSubKey($entry, $true)
if (!$key -or $key.GetValue('DisplayVersion') -cne $Version -or $key.GetValue('DisplayName') -cne $product -or
    $key.GetValue('InstallLocation') -ne $directory -or $key.GetValue('UninstallString') -ne ('"' + $uninstaller + '"') -or
    $key.GetValue('QuietUninstallString') -ne ('"' + $uninstaller + '" /S')) {
    throw 'The per-user uninstall registration is incorrect.'
}
try {
    # Emulate a newer installed version on this disposable runner. A refusal must leave it intact.
    $higher = '65535.65535.65535'
    if ([version]$Version -lt [version]$higher) {
        $key.SetValue('DisplayVersion', $higher)
        Invoke-WalletProcess $installer $InstallerSha256 @('/S') -ExpectedExitCodes @(1, 2)
        if ($key.GetValue('DisplayVersion') -cne $higher) { throw 'Installer allowed a downgrade.' }
    }
} finally {
    $key.SetValue('DisplayVersion', $Version)
    $key.Dispose()
}
Invoke-WalletProcess $installer $InstallerSha256 @('/S')
Assert-WalletPayload $directory $uninstaller
if (!$dev) {
    # Run the packaged helper against the signed installer, then cancel before any file replacement.
    node (Join-Path $wallet 'test\windows-update.e2e.mjs') $directory $installer $InstallerSha256 $CertificateSha256 $channel
    if ($LASTEXITCODE -ne 0) { throw 'Windows in-app update preflight failed.' }
    Assert-WalletPayload $directory $uninstaller
}
$link = (New-Object -ComObject WScript.Shell).CreateShortcut($shortcut)
if ($link.TargetPath -ne $exe -or $link.Arguments) { throw 'Unexpected Start menu shortcut.' }

Invoke-WalletProcess $exe $AppSha256 @('--self-test') -Probe startup
Invoke-WalletProcess $exe $AppSha256 @('--self-test', "--user-data-dir=$data") -ExpectedExitCodes @(1) -Probe reject-user-data-dir
if (Get-ChildItem -LiteralPath $data -Recurse -Force -Filter 'addresses.sqlite*') { throw 'Self-test touched real wallet storage.' }
Invoke-WalletProcess $uninstaller $UninstallerSha256 @('/S')
# NSIS can spawn a temporary copy to remove its own file.
$timer = [Diagnostics.Stopwatch]::StartNew()
while ((Test-Path -LiteralPath $directory) -or (Test-Path -LiteralPath $shortcut) -or $registry.OpenSubKey($entry)) {
    if ($timer.Elapsed.TotalSeconds -gt 60) { throw 'Uninstall left registration or program files behind.' }
    Start-Sleep -Milliseconds 300
}
$registry.Dispose()
if ([IO.File]::ReadAllText($marker) -cne $InstallerSha256 -or (Get-FileHash -LiteralPath $installer -Algorithm SHA256).Hash -ne $InstallerSha256) {
    throw 'User data or installer changed during the test.'
}
Write-Output "$product $Version Windows x64 installation, isolated startup and uninstall passed."
