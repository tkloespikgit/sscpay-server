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
            'manual' => ['trx', 'manual', 'top-up', 'history', 'transfer'],
            'policy' => 'policy',
        ],
        'erc20' => [
            'label' => 'USDT-ERC20', 'network' => 'Sepolia',
            'manual' => ['erc20-fee', 'erc20-setup', 'erc20-fund', 'erc20-history', 'erc20-transfer', 'erc20-recover', 'erc20-refund'],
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
            'home' => ['desktop', 1100, 768, [[562, 286, 424, 82], [562, 381, 424, 82], [562, 477, 424, 82]]],
            'create' => ['desktop', 1100, 768, [[273, 328, 554, 46], [273, 421, 271, 48], [273, 564, 554, 49]]],
            'backup' => ['desktop', 1100, 768, [[273, 381, 554, 46], [273, 473, 554, 46], [273, 575, 554, 49]]],
        ],
        'import' => [
            'overview' => ['desktop', 1100, 878, [[81, 474, 191, 56], [317, 366, 686, 141], [890, 135, 144, 44]]],
            'export' => ['desktop', 1100, 768, [[273, 339, 554, 46], [273, 430, 554, 46], [273, 533, 554, 49]]],
            'list' => ['web', 1376, 816, [[682, 133, 98, 41], [1117, 56, 145, 44], [415, 648, 258, 69], [709, 648, 143, 69], [894, 648, 224, 69]]],
            'upload' => ['web', 768, 232, [[18, 99, 197, 54, 'right'], [19, 168, 118, 44, 'right']]],
            'confirm' => ['web', 768, 520, [[18, 9, 643, 149, 'right'], [20, 178, 729, 73, 'right'], [392, 335, 292, 77], [21, 456, 116, 44, 'right']]],
            'enable-on' => ['web', 1064, 558, [[559, 112, 486, 170], [19, 20, 69, 65, 'right'], [2, 492, 58, 42, 'top']]],
        ],
        'pairing' => [
            'menu' => ['web', 664, 387, [[492, 24, 96, 32], [362, 101, 141, 32], [362, 248, 143, 33], [362, 139, 143, 104, 'right']]],
            'web-pair' => ['web', 896, 508, [[19, 226, 494, 38, 'right'], [19, 272, 726, 38, 'right'], [19, 346, 290, 55, 'right'], [19, 443, 146, 45, 'right']]],
            'agent-pair' => ['web', 896, 508, [[19, 49, 851, 47, 'right'], [19, 226, 553, 38, 'right'], [19, 272, 726, 38, 'right'], [19, 443, 146, 45, 'right']]],
            'pair' => ['desktop', 1100, 785, [[175, 371, 750, 46], [175, 463, 750, 86], [175, 568, 120, 44]]],
            'device' => ['web', 896, 272, [[19, 111, 225, 33, 'right'], [19, 146, 701, 21, 'right'], [236, 168, 340, 24, 'right']]],
            'paid' => ['checkout', 1008, 826, [[90, 147, 425, 72], [90, 284, 248, 91], [91, 409, 825, 94]]],
            'check' => ['desktop', 1100, 977, [[175, 229, 750, 137], [173, 421, 162, 90], [190, 645, 432, 93], [194, 593, 712, 44]]],
        ],
        'manual' => [
            'trx' => ['desktop', 1100, 768, [[175, 272, 239, 44], [188, 342, 548, 59]]],
            'manual' => ['desktop', 1100, 1071, [[175, 526, 750, 46], [175, 618, 750, 46], [171, 683, 757, 76], [175, 900, 750, 49]]],
            'top-up' => ['desktop', 1100, 1333, [[172, 183, 237, 43], [190, 520, 718, 85], [172, 878, 756, 262], [175, 1162, 750, 49]]],
            'history' => ['desktop', 1100, 853, [[194, 655, 92, 44], [191, 418, 447, 55], [300, 655, 92, 44, 'top']]],
            'transfer' => ['desktop', 1100, 1407, [[172, 182, 358, 45], [188, 306, 559, 106], [190, 520, 718, 85], [175, 1236, 750, 49]]],
            'utxo-select' => ['desktop', 1100, 1221, [[175, 230, 750, 109], [190, 642, 122, 29], [190, 855, 122, 30], [813, 551, 94, 45]]],
            'utxo-setup' => ['desktop', 1100, 907, [[175, 406, 750, 47], [175, 498, 750, 46], [175, 589, 368, 47], [557, 589, 368, 47, 'right'], [175, 736, 750, 50]]],
            'btc-preview' => ['desktop', 1100, 1093, self::UTXO_PREVIEW],
            'ltc-preview' => ['desktop', 1100, 1093, self::UTXO_PREVIEW],
            'utxo-history' => ['desktop', 1100, 1026, [[175, 295, 750, 46], [194, 829, 712, 44], [190, 369, 719, 85], [211, 550, 678, 143]]],
            'eth-setup' => ['desktop', 1100, 918, [[175, 236, 750, 137], [175, 419, 750, 46], [175, 510, 750, 46], [175, 602, 368, 46], [175, 747, 750, 49]]],
            'eth-preview' => ['desktop', 1100, 1077, [[190, 307, 715, 102], [194, 416, 712, 78], [171, 623, 758, 260], [175, 906, 750, 49]]],
            'erc20-fee' => ['desktop', 1100, 768, [[175, 272, 197, 44], [175, 331, 750, 82], [175, 193, 56, 22]]],
            'erc20-setup' => ['desktop', 1100, 1046, [[175, 236, 750, 244], [172, 499, 756, 168], [175, 709, 368, 46], [557, 709, 368, 46, 'right'], [175, 876, 750, 49]]],
            'erc20-fund' => ['desktop', 1100, 1236, [[171, 184, 302, 42], [190, 309, 716, 159], [194, 523, 712, 78], [171, 784, 758, 259], [175, 1065, 750, 49]]],
            'erc20-history' => ['desktop', 1100, 826, [[175, 345, 750, 46], [194, 629, 92, 44], [191, 420, 716, 84], [300, 629, 120, 44, 'right']]],
            'erc20-transfer' => ['desktop', 1100, 1156, [[171, 184, 331, 42], [190, 307, 716, 155], [194, 470, 712, 78], [175, 985, 750, 49]]],
            'erc20-recover' => ['desktop', 1100, 1126, [[194, 629, 92, 44], [190, 420, 718, 150], [300, 629, 134, 44, 'right']]],
            'erc20-refund' => ['desktop', 1100, 1210, [[191, 359, 714, 105], [194, 523, 712, 78], [175, 785, 750, 46], [175, 1039, 750, 49]]],
        ],
        'auto' => [
            'auto' => ['desktop', 1100, 768, [[171, 245, 128, 26], [189, 459, 442, 83], [807, 553, 105, 44]]],
            'policy' => ['desktop', 1100, 1466, [[170, 381, 760, 169], [170, 566, 760, 110], [170, 691, 760, 406], [170, 1136, 760, 110], [175, 1296, 750, 49]]],
            'trial' => ['desktop', 1100, 1607, [[188, 435, 640, 147], [188, 843, 728, 147], [170, 1061, 756, 263], [175, 1433, 750, 53]]],
            'merchant-settings' => ['desktop', 840, 1244, [[44, 111, 751, 114], [42, 451, 756, 311], [550, 849, 249, 54], [42, 1154, 756, 56]]],
            'merchant-review' => ['desktop', 840, 1185, [[61, 264, 718, 305], [530, 624, 143, 57], [43, 769, 754, 165], [41, 1025, 485, 34, 'right'], [42, 1091, 756, 60]]],
            'merchant-enabled' => ['desktop', 840, 790, [[56, 485, 236, 46], [56, 692, 167, 36], [677, 486, 105, 43], [699, 65, 101, 52]]],
            'stop' => ['desktop', 1100, 955, [[188, 591, 726, 217], [803, 537, 107, 49], [824, 171, 109, 58], [893, 20, 164, 37]]],
            'utxo-policy' => ['desktop', 1100, 1233, [[171, 319, 758, 172], [175, 530, 750, 81], [175, 656, 750, 81], [175, 783, 241, 46], [175, 1062, 750, 49]]],
            'eth-policy' => ['desktop', 1100, 1141, [[171, 319, 758, 172], [175, 530, 750, 81], [175, 656, 750, 81], [175, 832, 750, 81], [175, 970, 750, 49]]],
            'erc20-policy' => ['desktop', 1100, 1466, [[171, 379, 758, 169], [175, 588, 750, 81], [175, 713, 750, 173], [171, 984, 758, 81], [175, 1296, 750, 49]]],
        ],
    ];

    private const UTXO_PREVIEW = [
        [191, 307, 699, 48], [192, 362, 716, 79], [192, 446, 665, 65], [171, 590, 758, 258], [175, 870, 750, 50],
    ];

    protected function getViewData(): array
    {
        $paths = [];
        foreach (self::ASSETS as $asset => $settings) {
            $paths[$asset] = [
                'setup' => array_keys(self::CHAPTERS['setup']),
                'import' => array_keys(self::CHAPTERS['import']),
                'pairing' => array_keys(self::CHAPTERS['pairing']),
                'manual' => $settings['manual'],
                'auto' => ['auto', $settings['policy'], 'trial', 'merchant-settings', 'merchant-review', 'merchant-enabled', 'stop'],
            ];
        }

        return [
            'custody' => WalletAccessAction::custodyNotice(auth()->user()),
            'assets' => self::ASSETS,
            'labels' => array_map(fn (array $asset): string => $asset['label'], self::ASSETS),
            'paths' => $paths,
            'shortcuts' => ['web-pair' => 'pair', 'trial' => 'stop', 'manual' => 'transfer', 'erc20-setup' => 'erc20-transfer', 'erc20-recover' => 'auto'],
            'titles' => array_map(fn (array $step): string => $step['title'], __('wallet_tutorial.steps')),
            'screens' => array_merge(...array_values(self::CHAPTERS)),
        ];
    }
}
