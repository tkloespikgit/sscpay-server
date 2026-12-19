<?php

namespace App\Support;

/**
 * 权限名称统一定义在这里，Resource 的 canX() 方法和 PermissionSeeder
 * 都从这个类取值，避免两边各写一遍字符串、改名的时候漏改一处。
 *
 * 注意：这些是"权限"（permissions），不是"角色"（roles）。角色是
 * 商户自己建的（roles.merchant_id 有值），但权限本身是全平台统一定义、
 * 不区分商户的——商户在建角色时，从这份固定的权限列表里勾选组合即可。
 */
final class Permissions
{
    // 平台级（超级管理员专属，不出现在任何商户角色的可选范围里）
    public const MERCHANTS_MANAGE = 'merchants.manage';

    public const SYSTEM_CONFIGS_MANAGE = 'system_configs.manage';

    // 商户级
    public const APPLICATIONS_MANAGE = 'applications.manage';

    public const PAYMENT_METHODS_MANAGE = 'payment_methods.manage';

    public const CRYPTO_WALLET_IMPORT = 'crypto_wallet.import';

    public const CRYPTO_WALLET_PAIR = 'crypto_wallet.pair';

    public const CRYPTO_WALLET_EXPORT = 'crypto_wallet.export';

    public const CRYPTO_WALLET_SWEEP_CHECK = 'crypto_wallet.sweep_check';

    public const CRYPTO_WALLET_EVM_SWEEP_CHECK = 'crypto_wallet.evm_sweep_check';

    public const CRYPTO_WALLET_TRON_SWEEP_CHECK = 'crypto_wallet.tron_sweep_check';

    public const PAYMENT_GROUPS_MANAGE = 'payment_groups.manage';

    public const REPLACE_KEYWORDS_VIEW = 'replace_keywords.view';

    public const REPLACE_KEYWORDS_MANAGE = 'replace_keywords.manage';

    // 收款链接（商户自助创建可反复使用的收银链接）及其绑定的自有域名
    public const CHECKOUT_LINKS_VIEW = 'checkout_links.view';

    public const CHECKOUT_LINKS_MANAGE = 'checkout_links.manage';

    public const MERCHANT_DOMAINS_VIEW = 'merchant_domains.view';

    public const MERCHANT_DOMAINS_MANAGE = 'merchant_domains.manage';

    public const COMBINED_ORDERS_VIEW = 'combined_orders.view';

    public const COMBINED_ORDERS_CONFIRM = 'combined_orders.confirm';

    public const ORDERS_VIEW = 'orders.view';

    public const ORDERS_CREATE_MANUAL = 'orders.create_manual';

    public const ORDERS_SHIP = 'orders.ship';

    public const LOGISTICS_IMPORTS_MANAGE = 'logistics_imports.manage';

    public const ORDER_EVENTS_VIEW = 'order_events.view';

    public const TELEGRAM_MANAGE = 'telegram.manage';

    public const LOGISTICS_TRACKING_MANAGE = 'logistics_tracking.manage';

    public const USERS_MANAGE = 'users.manage';

    // 通用人工资金冻结（商户级，可分配给角色；超级管理员通过 Gate::before 自动拥有）
    public const FUND_FREEZES_VIEW = 'fund_freezes.view';

    public const FUND_FREEZES_CREATE = 'fund_freezes.create';

    public const FUND_FREEZES_RELEASE = 'fund_freezes.release';

    // 资金管理（商户级，可分配给角色；超级管理员通过 Gate::before 自动拥有）
    public const FINANCE_VIEW = 'finance.view';               // 查看余额与流水台账

    public const CRYPTO_PAYMENTS_CONFIRM = 'crypto_payments.confirm';

    public const CRYPTO_PAYMENTS_RECONCILE = 'crypto_payments.reconcile';

    public const CRYPTO_FINANCE_VIEW = 'crypto_finance.view';

    public const CRYPTO_WITHDRAWALS_REQUEST = 'crypto_withdrawals.request';

    public const CRYPTO_WITHDRAWALS_REVIEW = 'crypto_withdrawals.review';

    public const CRYPTO_WITHDRAWALS_CONFIRM = 'crypto_withdrawals.confirm';

    public const WITHDRAWALS_REQUEST = 'withdrawals.request'; // 发起提现申请

    public const WITHDRAWALS_REVIEW = 'withdrawals.review';   // 审核放款 / 驳回提现

    public const BALANCE_ADJUST = 'balance.adjust';          // 人工调整余额

    public const ORDERS_REFUND = 'orders.refund';            // 订单退款（含部分退款）

    public const ORDERS_CHARGEBACK = 'orders.chargeback';    // 订单拒付

    // 争议审核事件（商户级，可分配给角色；超级管理员通过 Gate::before 自动拥有）
    public const ORDER_DISPUTES_VIEW = 'order_disputes.view';     // 查看争议审核事件列表/详情

    public const ORDER_DISPUTES_OPEN = 'order_disputes.open';     // 开立争议审核事件（冻结资金）

    public const ORDER_DISPUTES_REPLY = 'order_disputes.reply';   // 回复争议审核事件

    public const ORDER_DISPUTES_CLOSE = 'order_disputes.close';   // 手动结束争议审核事件（释放资金）

    public const CHARGEBACK_ALERTS_VIEW = 'chargeback_alerts.view';

    public const CHARGEBACK_ALERTS_PROCESS = 'chargeback_alerts.process';

    /**
     * 客服订单查询模块的访问权限。
     *
     * 与 orders.view 分开是刻意的：orders.view 能进完整订单列表（含商户名、
     * 结算金额、物流、余额相关列）和订单详情页；本权限只放行"客服订单查询"
     * 这个精简列表，按系统订单号/商户订单号/原始金额/三方交易号/客户邮箱
     * 至少一项查询。客服角色只配这一个权限，拿到的是只读查询入口，
     * 不会顺带获得完整订单列表、详情页和发货/退款等写操作。
     */
    public const CUSTOMER_SERVICE_ORDERS_VIEW = 'customer_service_orders.view';

    /** @return list<string> */
    public static function wallet(): array
    {
        return [
            self::CRYPTO_WALLET_IMPORT,
            self::CRYPTO_WALLET_PAIR,
            self::CRYPTO_WALLET_EXPORT,
            self::CRYPTO_WALLET_SWEEP_CHECK,
            self::CRYPTO_WALLET_EVM_SWEEP_CHECK,
            self::CRYPTO_WALLET_TRON_SWEEP_CHECK,
        ];
    }

    public static function platformOnly(): array
    {
        return [
            self::MERCHANTS_MANAGE,
            self::SYSTEM_CONFIGS_MANAGE,
        ];
    }

    public static function merchantScoped(): array
    {
        return [
            self::APPLICATIONS_MANAGE,
            self::PAYMENT_METHODS_MANAGE,
            ...self::wallet(),
            self::PAYMENT_GROUPS_MANAGE,
            self::REPLACE_KEYWORDS_VIEW,
            self::REPLACE_KEYWORDS_MANAGE,
            self::CHECKOUT_LINKS_VIEW,
            self::CHECKOUT_LINKS_MANAGE,
            self::MERCHANT_DOMAINS_VIEW,
            self::MERCHANT_DOMAINS_MANAGE,
            self::COMBINED_ORDERS_VIEW,
            self::COMBINED_ORDERS_CONFIRM,
            self::ORDERS_VIEW,
            self::ORDERS_CREATE_MANUAL,
            self::ORDERS_SHIP,
            self::LOGISTICS_IMPORTS_MANAGE,
            self::ORDER_EVENTS_VIEW,
            self::TELEGRAM_MANAGE,
            self::LOGISTICS_TRACKING_MANAGE,
            self::USERS_MANAGE,
            self::FUND_FREEZES_VIEW,
            self::FUND_FREEZES_CREATE,
            self::FUND_FREEZES_RELEASE,
            self::FINANCE_VIEW,
            self::CRYPTO_FINANCE_VIEW,
            self::CRYPTO_PAYMENTS_CONFIRM,
            self::CRYPTO_PAYMENTS_RECONCILE,
            self::CRYPTO_WITHDRAWALS_REQUEST,
            self::CRYPTO_WITHDRAWALS_REVIEW,
            self::CRYPTO_WITHDRAWALS_CONFIRM,
            self::WITHDRAWALS_REQUEST,
            self::WITHDRAWALS_REVIEW,
            self::BALANCE_ADJUST,
            self::ORDERS_REFUND,
            self::ORDERS_CHARGEBACK,
            self::ORDER_DISPUTES_VIEW,
            self::ORDER_DISPUTES_OPEN,
            self::ORDER_DISPUTES_REPLY,
            self::ORDER_DISPUTES_CLOSE,
            self::CHARGEBACK_ALERTS_VIEW,
            self::CHARGEBACK_ALERTS_PROCESS,
            self::CUSTOMER_SERVICE_ORDERS_VIEW,
        ];
    }

    public static function all(): array
    {
        return array_merge(self::platformOnly(), self::merchantScoped());
    }

    /**
     * 平台级"商户级管理员"可管理名下商户。共享角色不自动获得钱包权限或组合订单尾款确认权限。
     * 不含 SYSTEM_CONFIGS_MANAGE —— 系统配置是纯平台基础设施，只有真正的超级管理员能碰。
     */
    public static function platformMerchantManager(): array
    {
        return array_merge(array_diff(self::merchantScoped(), [
            self::COMBINED_ORDERS_CONFIRM,
            ...self::wallet(),
        ]), [self::MERCHANTS_MANAGE]);
    }
}
