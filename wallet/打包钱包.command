#!/bin/bash
set -euo pipefail

cd "$(dirname "$0")"
branch="$(git branch --show-current)"
case "$branch" in
    main|dev) ;;
    *) printf '钱包只能从 main 或 dev 分支打包。\n' >&2; exit 1 ;;
esac

printf '准备在本机打包并签名，当前分支为 %s。\n' "$branch"
exec npm run release -- "$branch"
