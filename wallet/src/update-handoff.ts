// Fixed helpers only. The release, paths and process ID are never interpolated into commands.
// The wallet has approved the package, but only a separate commit after the final safety check
// allows the helper to proceed. A parent crash before commit leaves the existing app untouched.
export const unixHandoff = String.raw`
set -eu
umask 077
PATH=/usr/bin:/bin
export PATH
work=$1
current=$2
parent=$3
platform=$4
next="$work/payload/$5"
previous="$work/previous"
restart() {
    if [ "$platform" = darwin ]; then
        /usr/bin/open "$current"
    else
        /usr/bin/systemctl --user start sscpay-wallet.service
    fi
}
cleanup() {
    # Unrelated files can live alongside the binaries. Remove only matching program
    # paths and now-empty directories. Never walk an alias or a nested filesystem.
    [ ! -L "$previous" ] || return
    (
        cd "$previous"
        find -P . -xdev -depth -exec /bin/sh -c '
            new=$1
            shift
            for old do
                [ "$old" != . ] || continue
                installed="$new/$old"
                if [ -L "$old" ]; then
                    if [ -L "$installed" ]; then rm -f "$old"; fi
                elif [ -f "$old" ] && [ -f "$installed" ] && [ ! -L "$installed" ]; then
                    rm -f "$old"
                elif [ -d "$old" ] && [ -d "$installed" ]; then
                    rmdir "$old" 2>/dev/null || :
                fi
            done
        ' cleanup "$current" {} +
    )
    rm -f "$work/checksums" "$work/install.sh"
    rmdir "$work/payload" "$previous" "$work" 2>/dev/null || :
}
ready="$work/ready"
: > "$ready"
n=0
while [ ! -f "$work/commit" ] || kill -0 "$parent" 2>/dev/null; do
    [ -f "$ready" ] && [ "$n" -lt 1200 ] || exit 1
    n=$((n+1))
    sleep 0.1
done
rm -f "$ready" "$work/commit"
# Revalidate the staged bundle after the old process exits.
if [ "$platform" = darwin ]; then
    /usr/bin/codesign --verify --deep --strict "$next" || { restart; exit 1; }
else
    (cd "$next" && /usr/bin/sha256sum --status -c "$work/checksums") || { restart; exit 1; }
fi
if [ ! -d "$current" ] || [ -L "$current" ] || [ -L "$next" ] || [ -e "$previous" ]; then exit 1; fi
# Both renames are on the program filesystem. No data or keychain directories are touched.
mv "$current" "$previous" || { restart; exit 1; }
if mv "$next" "$current"; then
    if restart; then
        cleanup
        exit 0
    fi
    mv "$current" "$next"
fi
mv "$previous" "$current"
restart
exit 1
`;

// Windows PowerShell 5.1. The trusted release manifest covers every byte, including
// the self-signed certificate. Verify its embedded SignedCms as in scripts/test-windows.ps1.
// No root certificate import, execution policy change or PowerShell profile is needed.
export const windowsHandoff = String.raw`
$ErrorActionPreference = 'Stop'
Set-StrictMode -Version Latest
Add-Type -AssemblyName System.Security
$work = $env:WALLET_STAGE
$current = [IO.Path]::Combine([Environment]::GetFolderPath('LocalApplicationData'), 'Programs', 'SSCPay Wallet')
$installer = [IO.Path]::Combine($work, 'setup.exe')
$previous = [IO.Path]::Combine($work, 'previous')
$ready = [IO.Path]::Combine($work, 'ready')
$commit = [IO.Path]::Combine($work, 'commit')
$binary = [IO.Path]::Combine($current, 'SSCPay Wallet.exe')
if ($current -ine $env:WALLET_PROGRAM) { throw 'Path mismatch' }
function Digest([byte[]]$bytes) { [BitConverter]::ToString($bytes).Replace('-', '') }
function Check-Signature([IO.FileStream]$stream) {
    $reader = [IO.BinaryReader]::new($stream)
    $stream.Position = 60
    $stream.Position = $reader.ReadUInt32()
    if ($reader.ReadUInt32() -ne 0x4550) { throw 'Missing PE signature' }
    $stream.Position += 20
    $optional = $stream.Position
    $magic = $reader.ReadUInt16()
    if ($magic -eq 0x10b) { $stream.Position = $optional + 96 + 32 }
    elseif ($magic -eq 0x20b) { $stream.Position = $optional + 112 + 32 }
    else { throw 'Unknown PE' }
    $offset = $reader.ReadUInt32()
    $size = $reader.ReadUInt32()
    if ($size -le 8 -or $size -gt 1MB -or $offset + $size -ne $stream.Length) { throw 'Invalid certificate table' }
    $stream.Position = $offset
    if ($reader.ReadUInt32() -ne $size -or $reader.ReadUInt16() -ne 0x0200 -or $reader.ReadUInt16() -ne 2) { throw 'Invalid certificate' }
    $cms = [Security.Cryptography.Pkcs.SignedCms]::new()
    $cms.Decode($reader.ReadBytes($size - 8))
    if ($cms.ContentInfo.ContentType.Value -ne '1.3.6.1.4.1.311.2.1.4' -or $cms.SignerInfos.Count -ne 1 -or
        $cms.SignerInfos[0].DigestAlgorithm.Value -ne '2.16.840.1.101.3.4.2.1') { throw 'Unexpected signature' }
    $cert = $cms.SignerInfos[0].Certificate
    if (!$cert -or $cert.NotAfter -lt [DateTime]::Now -or $cert.NotBefore -gt [DateTime]::Now -or
        (Digest ([Security.Cryptography.SHA256]::Create().ComputeHash($cert.RawData))) -ine $env:WALLET_CERT) { throw 'Wrong signer' }
    $cms.CheckSignature($true)
}
function Start-Wallet {
    Start-Process -FilePath $binary -WorkingDirectory $current
}
function Remove-Previous([string]$old, [string]$new) {
    if ([IO.File]::GetAttributes($old).HasFlag([IO.FileAttributes]::ReparsePoint) -or
        [IO.File]::GetAttributes($new).HasFlag([IO.FileAttributes]::ReparsePoint)) { return }
    foreach ($path in [IO.Directory]::GetFileSystemEntries($old)) {
        $installed = [IO.Path]::Combine($new, [IO.Path]::GetFileName($path))
        if ([IO.File]::GetAttributes($path).HasFlag([IO.FileAttributes]::ReparsePoint)) { continue }
        if ([IO.Directory]::Exists($path) -and [IO.Directory]::Exists($installed)) {
            Remove-Previous $path $installed
        } elseif ([IO.File]::Exists($path) -and [IO.File]::Exists($installed) -and
            ![IO.File]::GetAttributes($installed).HasFlag([IO.FileAttributes]::ReparsePoint)) {
            [IO.File]::Delete($path)
        }
    }
    if (![IO.Directory]::GetFileSystemEntries($old).Length) { [IO.Directory]::Delete($old) }
}
# Hold a read-only handle denying writes and renames through the NSIS invocation.
$stream = [IO.File]::OpenRead($installer)
try {
    if ((Digest ([Security.Cryptography.SHA256]::Create().ComputeHash($stream))) -ine $env:WALLET_DIGEST) { throw 'Digest mismatch' }
    Check-Signature $stream
    $original = [IO.File]::OpenRead($binary)
    try { Check-Signature $original } finally { $original.Dispose() }
    $parent = [Diagnostics.Process]::GetProcessById([int]$env:WALLET_PARENT)
    [IO.File]::WriteAllText($ready, '')
    for ($n=0; ![IO.File]::Exists($commit); $n++) {
        if ($n -gt 1200 -or ![IO.File]::Exists($ready)) { return }
        Start-Sleep -Milliseconds 100
    }
    if (!$parent.WaitForExit(30000)) { return }
    $moved = $false
    try {
        [IO.Directory]::Move($current, $previous)
        $moved = $true
        $result = Start-Process -FilePath $installer -ArgumentList '/S' -WorkingDirectory $work -Wait -PassThru
        if ($result.ExitCode -ne 0) { throw 'Setup failed' }
        $manifest = [IO.File]::ReadAllText([IO.Path]::Combine($current, 'resources\app\package.json')) | ConvertFrom-Json
        if ($manifest.name -cne 'sscpay-wallet' -or $manifest.version -cne $env:WALLET_VERSION -or
            $manifest.releaseChannel -cne 'main' -or $manifest.mainnetEligible -isnot [bool] -or !$manifest.mainnetEligible -or
            $manifest.updatePublicKey -cne $env:WALLET_PUBLIC -or $manifest.windowsCertSha256 -ine $env:WALLET_CERT) {
            throw 'Wrong application'
        }
        $appStream = [IO.File]::OpenRead($binary)
        try { Check-Signature $appStream; Start-Wallet } finally { $appStream.Dispose() }
    } catch {
        if ($moved) {
            if ([IO.Directory]::Exists($current)) { [IO.Directory]::Move($current, [IO.Path]::Combine($work, 'failed')) }
            [IO.Directory]::Move($previous, $current)
            $key = [Microsoft.Win32.RegistryKey]::OpenBaseKey('CurrentUser','Registry32').OpenSubKey(
                'Software\Microsoft\Windows\CurrentVersion\Uninstall\SSCPay Wallet', $true)
            if ($key) { $key.SetValue('DisplayVersion', $env:WALLET_OLD); $key.Close() }
        }
        Start-Wallet
        return
    }
    # Cleanup failures after launch must never roll back the running application.
    Remove-Previous $previous $current
} finally {
    $stream.Dispose()
    [IO.File]::Delete($installer)
    [IO.File]::Delete($commit)
    [IO.File]::Delete($ready)
    if (![IO.Directory]::GetFileSystemEntries($work).Length) { [IO.Directory]::Delete($work) }
}
`;
