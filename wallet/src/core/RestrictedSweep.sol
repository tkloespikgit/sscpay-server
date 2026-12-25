// SPDX-License-Identifier: UNLICENSED
pragma solidity ^0.8.20;

interface SweepToken {
    function balanceOf(address account) external view returns (uint256);
    function transfer(address target, uint256 amount) external returns (bool);
}

/// Sepolia only. EIP-7702 executes this code in the order account's context.
contract RestrictedSweep {
    bytes32 private constant DOMAIN_TYPE = keccak256(
        "EIP712Domain(string name,string version,uint256 chainId,address verifyingContract)"
    );
    bytes32 private constant SWEEP_TYPE = keccak256(
        "Sweep(address executor,address token,address target,uint256 amount,uint256 nonce,uint256 deadline)"
    );
    uint256 private constant HALF_ORDER = 0x7fffffffffffffffffffffffffffffff5d576e7357a4501ddfe92f46681b20a0;

    mapping(uint256 => bool) private used;

    function sweep(address token, address target, uint256 amount, uint256 nonce, uint256 deadline,
        uint8 v, bytes32 r, bytes32 s) external {
        require(block.chainid == 11155111 && block.timestamp <= deadline && !used[nonce]);
        require(msg.data.length == 260 && amount != 0 && token.code.length != 0);
        require(token != address(this) && msg.sender != address(this) && msg.sender != token);
        require(target != address(0) && target != address(this) && target != msg.sender && target != token);
        require((v == 27 || v == 28) && uint256(s) <= HALF_ORDER);
        bytes32 domain = keccak256(abi.encode(
            DOMAIN_TYPE, keccak256("RestrictedSweep"), keccak256("1"), block.chainid, address(this)
        ));
        bytes32 order = keccak256(abi.encode(SWEEP_TYPE, msg.sender, token, target, amount, nonce, deadline));
        bytes32 digest = keccak256(abi.encodePacked(hex"1901", domain, order));
        require(ecrecover(digest, v, r, s) == address(this));
        used[nonce] = true;
        transferAll(SweepToken(token), target, amount);
    }

    function transferAll(SweepToken token, address target, uint256 amount) private {
        require(token.balanceOf(address(this)) == amount);
        uint256 beforeTransfer = token.balanceOf(target);
        // Some USDT contracts return no data. Only the fixed ERC-20 transfer selector is permitted.
        (bool ok, bytes memory result) = address(token).call(abi.encodeCall(SweepToken.transfer, (target, amount)));
        require(ok && (result.length == 0 || (result.length == 32 && abi.decode(result, (bool)))));
        require(token.balanceOf(address(this)) == 0 && token.balanceOf(target) == beforeTransfer + amount);
    }
}
