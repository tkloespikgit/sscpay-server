<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $switches = [
            'mainnet_checkout_enabled' => '主网收款总开关，还需启用对应资产的主网收款开关',
            'mainnet_sweep_enabled' => '主网归集总开关，需通过上线验收、独立部署放行及本地钱包授权，开关本身不能签名',
            'sweep_paused' => '紧急暂停全部网络的归集，含测试网，已广播的交易无法撤回',
        ];
        foreach (['btc' => 'BTC', 'ltc' => 'LTC', 'eth' => 'ETH', 'usdt_erc20' => 'USDT-ERC20', 'usdt_trc20' => 'USDT-TRC20'] as $code => $asset) {
            $switches['mainnet_checkout.'.$code] = $asset.' 主网收款，还需启用主网收款总开关';
            $switches['mainnet_sweep.'.$code] = $asset.' 主网归集，需总开关、上线验收、独立部署放行及本地钱包授权';
        }
        $rows = [];
        foreach ($switches as $name => $description) {
            $rows[] = [
                'config_key' => 'crypto.'.$name, 'config_value' => 'false', 'value_type' => 'boolean',
                'group' => 'crypto', 'description' => $description, 'created_at' => now(), 'updated_at' => now(),
            ];
        }
        DB::table('system_configs')->insertOrIgnore($rows);
        foreach ($rows as $row) {
            Cache::forget('system_config:'.$row['config_key']);
        }
    }

    /** 保留管理员的选择，尤其不能在回滚时解除急停。 */
    public function down(): void {}
};
