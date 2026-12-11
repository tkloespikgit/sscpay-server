"""Offline public-key example for the Sparrow BTC setup guide (embit 0.8.0)."""

from getpass import getpass

from embit import bip32, networks, script
from embit.base import EmbitError


def main() -> None:
    encoded = getpass("粘贴 Sparrow 的账户扩展公钥（输入隐藏），然后按回车：").strip()
    if len(encoded) != 111 or not encoded.startswith(("xpub", "zpub", "tpub", "vpub")):
        raise ValueError("请在 Sparrow 的 Settings 中复制账户公钥 xpub/zpub 或 tpub/vpub。")
    network = networks.NETWORKS["main" if encoded.startswith(("xpub", "zpub")) else "test"]
    account = bip32.HDKey.from_base58(encoded)
    if account.is_private or account.version not in (network["xpub"], network["zpub"]):
        raise ValueError("需要所选网络的扩展公钥。")
    if account.depth != 3 or account.child_number != 0x80000000:
        raise ValueError("本教程使用账户 0。请核对 Sparrow 中显示的 BIP84 账户路径。")

    receive = account.child(0)
    addresses = [script.p2wpkh(receive.child(i).key).address(network) for i in range(3)]
    for index in (0, 1):
        expected = input(f"粘贴 Sparrow 的 Receive Addresses 中 /0/{index} 的完整地址：").strip()
        if expected != addresses[index]:
            raise ValueError(f"索引 {index} 的地址不一致。请核对钱包、网络、脚本类型和路径。")

    print("两个接收地址均与 Sparrow 一致。后台填写以下三个字段：")
    print("extended_public_key =", receive.to_base58(version=network["xpub"]))
    print("recovery_address_0 =", addresses[0])
    print("recovery_address_1 =", addresses[1])
    print("全新分支首个预期订单地址（索引 2） =", addresses[2])


if __name__ == "__main__":
    try:
        main()
    except (EmbitError, ValueError) as error:
        raise SystemExit(str(error)) from None
