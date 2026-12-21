#!/usr/bin/env bash
# The independent Ed25519 release signature authenticates the final ZIP.
set -euo pipefail
umask 077
export PATH=/usr/bin:/bin:/usr/sbin:/sbin
[[ "$(uname -sm)" == 'Darwin arm64' && "$2" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]
bundle="$1"
info="$bundle/Contents/Info.plist"
case "${3:-candidate}" in
    main|candidate) identifier=com.sscpay.wallet ;;
    dev) identifier=com.sscpay.wallet.dev ;;
    *) exit 1 ;;
esac
[[ "$(plutil -extract CFBundleIdentifier raw -o - "$info")" == "$identifier" ]]
[[ "$(plutil -extract CFBundleShortVersionString raw -o - "$info")" == "$2" ]]

temp=$(mktemp -d)
trap 'rm -rf "$temp"' EXIT
cat > "$temp/runtime.plist" <<'PLIST'
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0"><dict>
    <key>com.apple.security.cs.allow-jit</key><true/>
    <key>com.apple.security.cs.disable-library-validation</key><true/>
</dict></plist>
PLIST
sign_code() {
    codesign --force --sign - --options runtime --timestamp=none "$@"
}
frameworks="$bundle/Contents/Frameworks"
while IFS= read -r -d '' file; do
    sign_code "$file"
done < <(find "$frameworks" -type f \( -name '*.dylib' -o -name 'ShipIt' -o -path '*/Helpers/*' \) -print0)
for framework in "$frameworks"/*.framework; do sign_code "$framework"; done
# Only the Electron app processes load the bundled Electron Framework without a Team ID.
# Keep the hardened runtime on every binary. No dynamic updates or third-party plugins.
for app in "$frameworks"/*.app "$bundle"; do sign_code --entitlements "$temp/runtime.plist" "$app"; done
codesign --verify --deep --strict "$bundle"
