#!/usr/bin/env bash
# Run once on the publisher's own computer. CI only needs the encrypted PFX.
set -euo pipefail
umask 077
[[ ( $# == 1 || $# == 2 ) && "$1" == /* ]] || { echo "请指定仓库外尚不存在的绝对目录。" >&2; exit 1; }
case "${2-main}" in
    main) publisher='SSCPay Wallet' ;;
    dev) publisher='SSCPay Wallet Dev' ;;
    *) echo "签名环境必须为 dev 或 main。" >&2; exit 1 ;;
esac
root=$(cd "$(dirname "$0")/../.." && pwd -P)
parent=$(cd "$(dirname "$1")" && pwd -P)
dir="$parent/$(basename "$1")"
case "$dir/" in
    "$root/"*) echo "请在代码仓库以外保存私钥。" >&2; exit 1 ;;
esac
if [[ -t 0 ]]; then
    read -r -s -p '设置 PFX 密码（至少 16 个字符） ' password
    echo >&2
    read -r -s -p '再次输入密码 ' repeat
    echo >&2
    [[ "$password" == "$repeat" ]] || { echo "两次输入不一致。" >&2; exit 1; }
else
    read -r -s password
fi
exec </dev/null
[[ ${#password} -ge 16 && ${#password} -le 128 && "$password" != *$'\r'* ]] ||
    { echo "密码需为 16 到 128 个字符。" >&2; exit 1; }

mkdir -m 700 "$dir"
cd "$dir"
trap 'rm -f intermediate.pem' EXIT
keypass=$(openssl rand -hex 32)
openssl req -new -x509 -sha256 -newkey rsa:3072 -days 730 \
    -subj "/CN=$publisher" -addext 'basicConstraints=critical,CA:FALSE' \
    -addext 'keyUsage=critical,digitalSignature' -addext 'extendedKeyUsage=codeSigning' \
    -passout fd:3 -keyout intermediate.pem -out windows.pem 3<<<"$keypass"
openssl pkcs12 -export -inkey intermediate.pem -in windows.pem -name "$publisher" \
    -passin fd:3 -passout fd:4 -out windows.pfx 3<<<"$keypass" 4<<<"$password"
unset password repeat keypass
openssl x509 -in windows.pem -outform DER | openssl dgst -sha256 -r | cut -d ' ' -f1 > windows.sha256
echo "Windows 签名证书已保存到 ${dir}。请离线备份加密的 windows.pfx 并单独保管密码。"
echo "证书 SHA-256（公开） $(cat windows.sha256)"
