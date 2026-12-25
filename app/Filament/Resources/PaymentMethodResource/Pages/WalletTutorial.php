<?php

namespace App\Filament\Resources\PaymentMethodResource\Pages;

use App\Filament\Resources\PaymentMethodResource;
use App\Filament\Support\WalletAccessAction;
use Filament\Actions\Action;
use Filament\Resources\Pages\Page;

class WalletTutorial extends Page
{
    protected static string $resource = PaymentMethodResource::class;

    protected string $view = 'filament.resources.payment-method-resource.pages.wallet-tutorial';

    public static function canAccess(array $parameters = []): bool
    {
        return WalletAccessAction::canViewGuide();
    }

    public function getTitle(): string
    {
        return __('wallet_tutorial.title');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('backToPaymentMethods')
                ->label(__('wallet_tutorial.back'))
                ->icon('heroicon-o-arrow-left')
                ->color('gray')
                ->url(fn (): string => $this->getResourceUrl('index', ['tab' => 'crypto'])),
            WalletAccessAction::guide()
                ->label(__('wallet_tutorial.download'))
                ->icon('heroicon-o-arrow-down-tray')
                ->color('primary'),
        ];
    }

    private const ASSETS = [
        'trc20' => [
            'label' => 'USDT-TRC20', 'network' => 'Shasta',
            'manual' => ['trx', 'trx-query', 'trx-status', 'trx-stake', 'manual', 'top-up', 'history', 'transfer', 'trx-recover', 'trx-reclaim'],
            'policy' => 'policy',
        ],
        'erc20' => [
            'label' => 'USDT-ERC20', 'network' => 'Sepolia',
            'manual' => ['erc20-fee', 'erc20-setup', 'erc20-sponsor', 'erc20-revoke', 'erc20-cleared', 'erc20-legacy', 'erc20-fund', 'erc20-history', 'erc20-transfer', 'erc20-recover', 'erc20-refund'],
            'policy' => 'erc20-policy',
        ],
        'eth' => [
            'label' => 'ETH', 'network' => 'Sepolia',
            'manual' => ['eth-setup', 'eth-preview'],
            'policy' => 'eth-policy',
        ],
        'btc' => [
            'label' => 'BTC', 'network' => 'Bitcoin Testnet3',
            'manual' => ['utxo-select', 'utxo-setup', 'btc-preview', 'utxo-history'],
            'policy' => 'utxo-policy',
        ],
        'ltc' => [
            'label' => 'LTC', 'network' => 'Litecoin Testnet',
            'manual' => ['utxo-select', 'utxo-setup', 'ltc-preview', 'utxo-history'],
            'policy' => 'utxo-policy',
        ],
    ];

    /**
     * Each screen uses its original viewport and callout rectangles in CSS pixels.
     * The optional fifth value moves the number away from an adjacent control.
     *
     * @var array<string, array<string, array{string, int, int, list<array{int, int, int, int, 4?: string}>}>>
     */
    private const CHAPTERS = [
        'setup' => [
            'download' => ['web', 768, 540, [[28, 68, 162, 24, 'right'], [31, 274, 236, 40], [341, 275, 80, 38]]],
            'home' => ['desktop', 1100, 788, [[559, 245, 430, 88], [559, 341, 430, 87], [559, 436, 430, 88], [559, 532, 430, 87]]],
            'create' => ['desktop', 1100, 768, [[271, 355, 558, 51], [271, 417, 558, 52], [271, 532, 558, 54]]],
            'backup' => ['desktop', 1100, 768, [[271, 379, 558, 50], [271, 470, 558, 51], [271, 573, 558, 54]]],
            'overview' => ['desktop', 1100, 903, [[79, 472, 195, 61], [925, 335, 60, 27, 'right'], [888, 133, 148, 48, 'right'], [642, 133, 110, 48]]],
            'connections' => ['desktop', 1100, 849, [[251, 299, 598, 48], [265, 380, 370, 87], [706, 380, 124, 48, 'right']]],
        ],
        'local' => [
            'local-scan' => ['desktop', 1100, 779, [[175, 295, 750, 43], [175, 383, 750, 46], [175, 480, 750, 71], [175, 608, 750, 49]]],
            'local-results' => ['desktop', 1100, 1044, [[175, 229, 750, 110], [188, 599, 375, 119], [188, 765, 375, 83], [175, 398, 92, 44]]],
        ],
        'import' => [
            'export' => ['desktop', 1100, 768, [[271, 336, 558, 51], [271, 428, 558, 50], [271, 530, 558, 55]]],
            'list' => ['web', 1376, 816, [[682, 133, 98, 41], [1117, 56, 145, 44], [415, 648, 258, 69], [709, 648, 143, 69], [894, 648, 224, 69]]],
            'upload' => ['web', 768, 232, [[18, 99, 197, 54, 'right'], [19, 168, 118, 44, 'right']]],
            'confirm' => ['web', 768, 520, [[18, 9, 643, 149, 'right'], [20, 178, 729, 73, 'right'], [392, 335, 292, 77], [21, 456, 116, 44, 'right']]],
            'enable-on' => ['web', 1064, 558, [[559, 112, 486, 170], [19, 20, 69, 65, 'right'], [2, 492, 58, 42, 'top']]],
        ],
        'pairing' => [
            'menu' => ['web', 664, 387, [[492, 24, 96, 32], [362, 101, 141, 32], [362, 248, 143, 33], [362, 139, 143, 104, 'right']]],
            'web-pair' => ['web', 896, 508, [[19, 226, 494, 38, 'right'], [19, 272, 726, 38, 'right'], [19, 346, 290, 55, 'right'], [19, 443, 146, 45, 'right']]],
            'agent-pair' => ['web', 896, 508, [[19, 49, 851, 47, 'right'], [19, 226, 553, 38, 'right'], [19, 272, 726, 38, 'right'], [19, 443, 146, 45, 'right']]],
            'pair' => ['desktop', 1100, 871, [[173, 455, 754, 51], [173, 547, 754, 91], [173, 652, 124, 49]]],
            'device' => ['web', 896, 272, [[19, 111, 225, 33, 'right'], [19, 146, 701, 21, 'right'], [236, 168, 340, 24, 'right']]],
            'paid' => ['checkout', 1008, 826, [[90, 147, 425, 72], [90, 284, 248, 91], [91, 409, 825, 94]]],
            'check' => ['desktop', 1100, 977, [[173, 227, 754, 142], [173, 423, 754, 87], [192, 644, 716, 86], [192, 590, 716, 49, 'right']]],
            'main-access' => ['desktop', 1100, 1149, [[175, 355, 750, 234], [188, 778, 530, 139], [190, 928, 590, 29], [190, 961, 130, 34, 'right']]],
        ],
        'manual' => [
            'trx' => ['desktop', 1100, 768, [[860, 189, 67, 34], [173, 271, 244, 49], [192, 347, 716, 27]]],
            'trx-query' => ['desktop', 1100, 1081, [[173, 517, 754, 27], [173, 655, 754, 75], [173, 776, 124, 49]]],
            'trx-status' => ['desktop', 1100, 814, [[187, 294, 205, 70], [442, 294, 191, 70], [691, 323, 217, 41, 'right'], [271, 461, 60, 26, 'right'], [173, 654, 754, 27]]],
            'trx-stake' => ['desktop', 1100, 1362, [[173, 690, 754, 259], [173, 995, 245, 47], [427, 995, 246, 47], [682, 995, 245, 50], [173, 1189, 754, 54]]],
            'manual' => ['desktop', 1100, 1022, [[173, 234, 754, 249], [173, 524, 754, 50], [173, 587, 754, 76], [173, 704, 754, 51], [173, 849, 754, 54]]],
            'top-up' => ['desktop', 1100, 1094, [[192, 332, 716, 27], [192, 386, 716, 26, 'right'], [192, 521, 716, 83], [173, 729, 754, 171], [173, 921, 754, 54]]],
            'history' => ['desktop', 1100, 849, [[192, 416, 716, 53], [173, 314, 754, 75], [192, 649, 96, 49], [298, 649, 96, 49, 'right'], [404, 649, 166, 49, 'right']]],
            'transfer' => ['desktop', 1100, 1094, [[192, 332, 716, 27], [192, 386, 716, 26, 'right'], [192, 521, 716, 83], [173, 729, 754, 171], [173, 921, 754, 54]]],
            'trx-recover' => ['desktop', 1100, 1174, [[192, 416, 716, 53], [192, 649, 96, 49], [298, 649, 180, 49, 'right']]],
            'trx-reclaim' => ['desktop', 1100, 1070, [[192, 332, 716, 27], [192, 386, 716, 26, 'right'], [192, 521, 716, 83], [173, 897, 754, 54]]],
            'utxo-select' => ['desktop', 1100, 1221, [[173, 227, 754, 114], [192, 642, 716, 27], [192, 856, 716, 27], [192, 572, 179, 25], [812, 549, 96, 48, 'right']]],
            'utxo-setup' => ['desktop', 1100, 905, [[173, 405, 754, 50], [173, 468, 754, 76], [173, 585, 372, 51], [555, 585, 372, 51, 'right'], [173, 732, 754, 54]]],
            'btc-preview' => ['desktop', 1100, 987, [[192, 332, 716, 27], [192, 360, 716, 83, 'right'], [192, 444, 716, 25, 'right'], [173, 570, 754, 171], [173, 762, 754, 54]]],
            'ltc-preview' => ['desktop', 1100, 987, [[192, 332, 716, 27], [192, 360, 716, 83, 'right'], [192, 444, 716, 25, 'right'], [173, 570, 754, 171], [173, 762, 754, 54]]],
            'utxo-history' => ['desktop', 1100, 1023, [[173, 264, 754, 76], [192, 823, 716, 49], [192, 367, 716, 84], [211, 573, 678, 115]]],
            'eth-setup' => ['desktop', 1100, 915, [[173, 234, 754, 142], [173, 417, 754, 50], [173, 480, 754, 76], [173, 597, 372, 50], [173, 742, 754, 54]]],
            'eth-preview' => ['desktop', 1100, 1013, [[192, 332, 716, 27], [192, 386, 716, 26, 'right'], [192, 413, 716, 84], [173, 840, 754, 54]]],
            'erc20-fee' => ['desktop', 1100, 768, [[857, 189, 70, 34], [173, 271, 202, 49], [192, 347, 716, 27]]],
            'erc20-setup' => ['desktop', 1100, 1227, [[173, 234, 754, 249], [173, 524, 754, 50], [173, 587, 754, 76], [173, 675, 754, 27, 'right'], [173, 743, 754, 50], [173, 951, 372, 51], [173, 1054, 754, 54]]],
            'erc20-sponsor' => ['desktop', 1100, 1323, [[192, 306, 716, 70], [192, 403, 716, 81], [192, 537, 716, 25], [192, 589, 716, 80], [192, 724, 716, 83], [173, 1150, 754, 54]]],
            'erc20-revoke' => ['desktop', 1100, 920, [[192, 460, 716, 27], [192, 587, 716, 23], [192, 615, 716, 21, 'right'], [173, 384, 124, 49], [192, 721, 96, 48]]],
            'erc20-cleared' => ['desktop', 1100, 956, [[192, 460, 716, 27], [192, 587, 716, 23], [192, 619, 716, 22, 'right'], [192, 650, 716, 21], [173, 384, 124, 49]]],
            'erc20-legacy' => ['desktop', 1100, 1143, [[173, 675, 754, 27], [173, 524, 754, 50], [173, 587, 754, 76, 'right'], [173, 743, 754, 50], [173, 827, 754, 27], [173, 970, 754, 54]]],
            'erc20-fund' => ['desktop', 1100, 1200, [[192, 332, 716, 27], [192, 386, 716, 26, 'right'], [192, 521, 716, 83], [173, 1027, 754, 54]]],
            'erc20-history' => ['desktop', 1100, 823, [[192, 416, 716, 53], [173, 314, 754, 75], [192, 623, 96, 49], [298, 623, 124, 49, 'right']]],
            'erc20-transfer' => ['desktop', 1100, 1120, [[192, 332, 716, 27], [192, 386, 716, 26, 'right'], [192, 467, 716, 84], [173, 947, 754, 54]]],
            'erc20-recover' => ['desktop', 1100, 1122, [[192, 416, 716, 53], [192, 623, 96, 49], [298, 623, 138, 49, 'right']]],
            'erc20-refund' => ['desktop', 1100, 1174, [[192, 332, 716, 27], [192, 386, 716, 26, 'right'], [192, 521, 716, 83], [173, 1001, 754, 54]]],
        ],
        'auto' => [
            'auto' => ['desktop', 1100, 768, [[173, 233, 109, 23], [192, 427, 716, 54], [812, 518, 96, 41], [192, 566, 716, 49]]],
            'policy' => ['desktop', 1100, 1496, [[173, 405, 754, 139], [173, 671, 754, 87], [173, 797, 754, 86], [173, 922, 754, 86], [173, 1020, 754, 231], [173, 1323, 754, 54]]],
            'trial' => ['desktop', 1100, 1516, [[192, 393, 716, 27], [192, 435, 716, 395], [192, 872, 716, 86], [173, 1057, 754, 171], [173, 1339, 754, 58]]],
            'merchant-settings' => ['desktop', 840, 1057, [[43, 110, 754, 118], [43, 448, 754, 211], [551, 705, 246, 52], [43, 968, 754, 53]]],
            'merchant-review' => ['desktop', 840, 1185, [[62, 270, 716, 295], [541, 624, 221, 53], [43, 765, 754, 170], [43, 1028, 490, 26, 'right'], [43, 1092, 754, 57]]],
            'merchant-enabled' => ['desktop', 840, 753, [[62, 471, 212, 26], [62, 661, 164, 24], [682, 464, 96, 40], [701, 68, 96, 48]]],
            'stop' => ['desktop', 1100, 768, [[173, 233, 261, 23], [173, 306, 96, 49], [812, 518, 96, 41], [853, 377, 74, 27], [831, 177, 96, 49]]],
            'utxo-policy' => ['desktop', 1100, 1126, [[173, 347, 754, 139], [173, 525, 754, 87], [173, 650, 754, 87], [173, 776, 754, 86], [173, 953, 754, 54]]],
            'eth-policy' => ['desktop', 1100, 1126, [[173, 347, 754, 139], [173, 525, 754, 87], [173, 650, 754, 87], [173, 776, 754, 86], [173, 953, 754, 54]]],
            'erc20-policy' => ['desktop', 1100, 1499, [[173, 405, 754, 139], [173, 583, 754, 86], [173, 708, 754, 86], [173, 850, 754, 27], [173, 918, 754, 50], [173, 1325, 754, 55]]],
            'erc20-trial' => ['desktop', 1100, 1608, [[192, 393, 716, 27], [192, 435, 716, 487], [192, 965, 716, 86], [173, 1149, 754, 171], [173, 1431, 754, 58]]],
            'erc20-stop' => ['desktop', 1100, 916, [[173, 231, 261, 23], [173, 304, 96, 49], [812, 516, 96, 41], [831, 175, 96, 49], [192, 740, 716, 25]]],
        ],
    ];

    protected function getViewData(): array
    {
        $paths = [];
        foreach (self::ASSETS as $asset => $settings) {
            $paths[$asset] = [
                'setup' => array_keys(self::CHAPTERS['setup']),
                'local' => array_keys(self::CHAPTERS['local']),
                'import' => array_keys(self::CHAPTERS['import']),
                'pairing' => array_keys(self::CHAPTERS['pairing']),
                'manual' => $settings['manual'],
                'auto' => [
                    'auto', $settings['policy'], $asset === 'erc20' ? 'erc20-trial' : 'trial',
                    'merchant-settings', 'merchant-review', 'merchant-enabled', $asset === 'erc20' ? 'erc20-stop' : 'stop',
                ],
            ];
        }

        return [
            'custody' => WalletAccessAction::custodyNotice(auth()->user()),
            'assets' => self::ASSETS,
            'labels' => array_map(fn (array $asset): string => $asset['label'], self::ASSETS),
            'paths' => $paths,
            'shortcuts' => [
                'local-scan' => 'export', 'web-pair' => 'pair', 'trx-status' => 'manual', 'manual' => 'transfer',
                'trx-recover' => 'auto', 'erc20-fee' => 'erc20-legacy', 'erc20-setup' => 'erc20-legacy',
                'erc20-cleared' => 'auto', 'erc20-legacy' => 'erc20-transfer', 'erc20-recover' => 'auto',
                'trial' => 'stop', 'erc20-trial' => 'erc20-stop',
            ],
            'titles' => array_map(fn (array $step): string => $step['title'], __('wallet_tutorial.steps')),
            'screens' => array_merge(...array_values(self::CHAPTERS)),
        ];
    }
}
