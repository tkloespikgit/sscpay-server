"""Offline public-key example for the LTC setup guide (embit 0.8.0)."""

from getpass import getpass

from embit import base58, bip32, script
from embit.base import EmbitError


def main() -> None:
    encoded = getpass("输入钱包的扩展公钥（仅 xpub、Ltub 或 tpub，输入隐藏） ").strip()
    if len(encoded) != 111 or not encoded.startswith(("xpub", "Ltub", "tpub")):
        raise SystemExit("只接受 Legacy 扩展公钥。不要输入助记词或私钥。")

    raw = base58.decode_check(encoded)
    if len(raw) != 78 or raw[45] not in (2, 3):
        raise ValueError
    version = raw[:4].hex()
    if version not in ("0488b21e", "019da462", "043587cf"):
        raise ValueError

    testnet = version == "043587cf"
    standard = bytes.fromhex("043587cf" if testnet else "0488b21e")
    account = bip32.HDKey.parse(standard + raw[4:])
    is_account = account.depth == 3 and account.child_number >= 2**31
    if account.is_private or (account.depth != 0 and not is_account):
        raise SystemExit("请使用 Electrum 原生主公钥或 BIP44 账户公钥，勿重复派生接收分支。")

    receive = account.child(0)
    network = {"p2pkh": bytes([111 if testnet else 48])}
    print("网络 =", "litecoin-testnet" if testnet else "litecoin-mainnet")
    addresses = []
    for index in range(3):
        address = script.p2pkh(receive.child(index).key).address(network)
        if input(f"输入钱包接收路径 /0/{index} 的完整地址 ").strip() != address:
            raise SystemExit(f"索引 {index} 不匹配。请核对钱包、网络、脚本类型和地址顺序。")
        addresses.append(address)

    print("三个接收地址核对通过，后台填写以下三项。")
    print("extended_public_key =", receive.to_base58())
    print("recovery_address_0 =", addresses[0])
    print("recovery_address_1 =", addresses[1])
    print("仅供全新分支首单核对的索引 2 =", addresses[2])


if __name__ == "__main__":
    try:
        main()
    except (EmbitError, ValueError):
        raise SystemExit("公钥格式或校验和无效，请从钱包信息中重新复制完整的扩展公钥。") from None
