<?php

return [
    'device_name_invalid' => '设备名称最多 64 个字符，请勿使用换行或控制字符。',
    'resume_invalid' => '无法恢复原设备。请刷新并核对暂停状态和设备指纹。设备失效或无法核实时，请撤销授权后重新配对。',
    'invalid' => '该商户没有可授权的渠道或历史地址，请刷新后重试。',
    'origin' => '请将 WALLET_BASE_URL 设为钱包的 HTTPS 站点根地址，留空时使用 APP_URL。请确认 PHP 已启用 Sodium。',
    'historical' => '历史订单商户 #:id',
    'large' => '离线清单超过 5,000 个地址或 8 MiB，请使用只读设备分页同步。',
    'unverified' => '部分历史地址的原始绑定或配置快照无法核实，已停止同步。请先人工核查。',
];
