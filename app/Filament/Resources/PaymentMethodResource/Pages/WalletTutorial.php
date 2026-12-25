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
        ],
        'erc20' => [
            'label' => 'USDT-ERC20', 'network' => 'Sepolia',
            'manual' => ['erc20-fee', 'erc20-setup', 'erc20-sponsor', 'erc20-revoke', 'erc20-cleared', 'erc20-legacy', 'erc20-fund', 'erc20-history', 'erc20-transfer', 'erc20-recover', 'erc20-refund'],
        ],
        'eth' => [
            'label' => 'ETH', 'network' => 'Sepolia',
            'manual' => ['eth-setup', 'eth-preview'],
        ],
        'btc' => [
            'label' => 'BTC', 'network' => 'Bitcoin Testnet3',
            'manual' => ['utxo-select', 'utxo-setup', 'btc-preview', 'utxo-history'],
        ],
        'ltc' => [
            'label' => 'LTC', 'network' => 'Litecoin Testnet',
            'manual' => ['utxo-select', 'utxo-setup', 'ltc-preview', 'utxo-history'],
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
            'download' => ['web', 1080, 264, [[525, 54, 144, 48, 'top'], [671, 54, 116, 48, 'top']]],
            'home' => ['desktop', 1160, 850, [[591, 286, 481, 88], [591, 382, 481, 87], [591, 477, 481, 87], [591, 573, 481, 87]]],
            'create' => ['desktop', 1160, 850, [[291, 288, 578, 51], [291, 350, 578, 53, 'right'], [291, 466, 578, 54]]],
            'backup' => ['desktop', 1160, 850, [[291, 353, 578, 51], [291, 444, 578, 51], [291, 547, 578, 54]]],
            'overview' => ['desktop', 1160, 850, [[94, 13, 215, 55], [1008, 140, 86, 42], [274, 371, 820, 296], [274, 722, 303, 48]]],
            'asset' => ['desktop', 1160, 850, [[274, 130, 171, 62], [274, 210, 820, 92], [274, 315, 820, 118, 'right'], [274, 483, 820, 86]]],
            'connections' => ['desktop', 1160, 850, [[274, 210, 268, 92], [278, 374, 812, 49], [278, 462, 812, 51], [935, 722, 159, 48]]],
            'target' => ['desktop', 1160, 850, [[278, 390, 401, 43], [278, 460, 812, 111, 'right'], [278, 597, 812, 43], [935, 722, 159, 48]]],
        ],
        'local' => [
            'local-scan' => ['desktop', 1160, 850, [[274, 284, 820, 48], [274, 373, 820, 51], [274, 470, 820, 27], [274, 518, 820, 54, 'right']]],
            'local-results' => ['desktop', 1160, 1060, [[274, 219, 820, 153], [274, 576, 820, 176, 'right'], [274, 762, 820, 148], [274, 387, 97, 49]]],
            'detail' => ['desktop', 1160, 850, [[274, 219, 820, 199], [274, 428, 820, 25, 'right'], [274, 493, 820, 48], [274, 551, 820, 168, 'right']]],
        ],
        'import' => [
            'actions' => ['desktop', 1160, 850, [[1024, 17, 98, 47], [900, 80, 214, 36], [900, 121, 214, 79, 'right'], [900, 216, 214, 78], [900, 310, 214, 37, 'right']]],
            'export' => ['desktop', 1160, 850, [[274, 315, 820, 51], [274, 407, 820, 50], [274, 509, 820, 55]]],
            'verify' => ['desktop', 1160, 1048, [[274, 576, 820, 23, 'top'], [274, 602, 820, 103, 'right'], [274, 716, 311, 48], [364, 854, 730, 26]]],
            'list' => ['web', 1440, 816, [[710, 132, 104, 44], [1149, 56, 145, 44], [479, 648, 295, 69], [787, 648, 178, 69], [979, 648, 238, 69]]],
            'upload' => ['web', 768, 272, [[18, 139, 240, 54, 'right'], [19, 208, 118, 44, 'right']]],
            'confirm' => ['web', 768, 520, [[18, 7, 650, 149, 'right'], [20, 178, 729, 73, 'right'], [392, 335, 292, 77], [21, 456, 116, 44, 'right']]],
            'enable-on' => ['web', 1064, 558, [[559, 112, 486, 170], [19, 20, 69, 65, 'right'], [2, 492, 58, 42, 'top']]],
        ],
        'pairing' => [
            'menu' => ['web', 656, 384, [[450, 24, 96, 32], [324, 101, 141, 32], [324, 248, 143, 33], [324, 139, 143, 104, 'right']]],
            'web-pair' => ['web', 896, 508, [[19, 228, 494, 36, 'right'], [19, 272, 624, 36, 'right'], [19, 346, 290, 55, 'right'], [19, 443, 146, 45, 'right']]],
            'agent-pair' => ['web', 896, 508, [[19, 50, 851, 50, 'right'], [19, 228, 548, 36, 'right'], [19, 272, 624, 36, 'right'], [19, 443, 146, 45, 'right']]],
            'settings' => ['desktop', 1160, 859, [[48, 732, 186, 50, 'right'], [293, 254, 782, 70], [293, 329, 782, 70, 'right'], [293, 404, 782, 70], [293, 541, 782, 70, 'right']]],
            'pair' => ['desktop', 1160, 850, [[274, 447, 820, 51], [274, 538, 820, 91], [274, 644, 125, 49]]],
            'pair-review' => ['desktop', 1160, 850, [[293, 253, 782, 54], [293, 308, 782, 53, 'right'], [293, 362, 782, 81], [274, 481, 820, 54]]],
            'sync' => ['desktop', 1160, 1077, [[293, 360, 782, 81], [293, 532, 782, 26, 'right'], [293, 456, 97, 49], [399, 467, 89, 27, 'right']]],
            'device' => ['web', 896, 272, [[19, 114, 264, 30, 'right'], [19, 146, 701, 21, 'right'], [224, 168, 340, 24, 'right']]],
            'paid' => ['checkout', 1008, 826, [[90, 147, 425, 72], [90, 284, 248, 91], [91, 409, 825, 94]]],
            'check' => ['desktop', 1160, 941, [[274, 219, 820, 142], [274, 415, 820, 87], [293, 636, 782, 86], [293, 582, 782, 49, 'right']]],
        ],
        'manual' => [
            'source' => ['desktop', 1160, 850, [[293, 354, 782, 49], [293, 528, 782, 49, 'right'], [274, 604, 125, 49]]],
            'main-access' => ['desktop', 1160, 850, [[274, 219, 820, 29], [293, 398, 782, 110], [293, 549, 782, 27, 'right'], [293, 577, 111, 48]]],
            'trx' => ['desktop', 1160, 850, [[274, 167, 163, 25], [550, 210, 268, 92], [278, 512, 812, 48], [935, 722, 159, 48]]],
            'trx-query' => ['desktop', 1160, 850, [[278, 370, 812, 100], [1023, 337, 67, 25], [278, 629, 113, 27]]],
            'trx-status' => ['desktop', 1160, 850, [[275, 306, 405, 70], [684, 306, 409, 70, 'right'], [274, 429, 89, 27], [372, 429, 61, 27, 'right'], [274, 623, 820, 26]]],
            'trx-stake' => ['desktop', 1160, 1302, [[274, 658, 820, 237], [274, 951, 405, 48], [689, 951, 405, 48, 'right'], [274, 1054, 405, 50], [689, 1054, 405, 50, 'right'], [274, 1157, 820, 54]]],
            'manual' => ['desktop', 1160, 898, [[274, 226, 820, 249], [274, 516, 820, 50], [274, 607, 820, 51], [274, 752, 820, 54]]],
            'top-up' => ['desktop', 1160, 1058, [[293, 324, 782, 27], [293, 378, 782, 26, 'right'], [293, 513, 782, 83], [274, 721, 820, 170], [274, 913, 820, 54]]],
            'history' => ['desktop', 1160, 850, [[293, 279, 782, 53], [293, 337, 782, 26, 'right'], [293, 512, 97, 48], [399, 512, 97, 48, 'top'], [505, 512, 167, 48, 'right']]],
            'transfer' => ['desktop', 1160, 1058, [[293, 324, 782, 27], [293, 378, 782, 26, 'right'], [293, 513, 782, 83], [274, 721, 820, 170], [274, 913, 820, 54]]],
            'trx-recover' => ['desktop', 1160, 1009, [[293, 279, 782, 53], [293, 337, 782, 26, 'right'], [293, 512, 97, 48], [399, 512, 181, 48, 'right']]],
            'trx-reclaim' => ['desktop', 1160, 1034, [[293, 324, 782, 27], [293, 378, 782, 26, 'right'], [293, 513, 782, 83], [274, 697, 820, 171], [274, 889, 820, 54]]],
            'utxo-select' => ['desktop', 1160, 1185, [[274, 219, 820, 114], [293, 634, 782, 27], [293, 848, 782, 27], [293, 564, 181, 25, 'right'], [978, 541, 97, 48]]],
            'utxo-setup' => ['desktop', 1160, 850, [[274, 226, 820, 88], [274, 397, 820, 50], [274, 488, 405, 51], [689, 488, 405, 51, 'right'], [274, 613, 820, 54]]],
            'btc-preview' => ['desktop', 1160, 951, [[293, 326, 782, 23], [293, 438, 782, 21], [293, 354, 782, 79, 'right'], [274, 564, 820, 167], [274, 756, 820, 50]]],
            'ltc-preview' => ['desktop', 1160, 951, [[293, 326, 782, 23], [293, 438, 782, 21], [293, 354, 782, 79, 'right'], [274, 564, 820, 167], [274, 756, 820, 50]]],
            'utxo-history' => ['desktop', 1160, 901, [[293, 729, 782, 49], [293, 273, 782, 84], [312, 480, 744, 114]]],
            'eth-setup' => ['desktop', 1160, 850, [[274, 226, 820, 142], [274, 408, 820, 51], [274, 500, 405, 51], [274, 645, 820, 54]]],
            'eth-preview' => ['desktop', 1160, 953, [[293, 326, 782, 23], [293, 380, 782, 22, 'right'], [293, 407, 782, 80], [274, 618, 820, 167], [274, 810, 820, 50]]],
            'erc20-fee' => ['desktop', 1160, 850, [[274, 167, 164, 25], [550, 210, 268, 92], [278, 546, 812, 48], [935, 722, 159, 48]]],
            'erc20-setup' => ['desktop', 1160, 1103, [[274, 226, 820, 249], [274, 516, 820, 50], [274, 578, 820, 27, 'right'], [274, 646, 820, 50], [274, 854, 405, 51], [274, 957, 820, 54]]],
            'erc20-sponsor' => ['desktop', 1160, 1264, [[293, 298, 782, 70], [293, 395, 782, 80], [293, 529, 782, 25], [293, 581, 782, 80], [293, 716, 782, 83], [274, 926, 820, 171], [274, 1118, 820, 54]]],
            'erc20-revoke' => ['desktop', 1160, 850, [[293, 340, 782, 22], [293, 464, 782, 23], [293, 492, 782, 21, 'right'], [274, 264, 125, 45, 'right'], [293, 600, 97, 45]]],
            'erc20-cleared' => ['desktop', 1160, 850, [[293, 340, 232, 22], [293, 464, 320, 23, 'right'], [293, 496, 610, 22, 'right'], [293, 527, 205, 22, 'right'], [293, 635, 97, 45]]],
            'erc20-legacy' => ['desktop', 1160, 997, [[274, 226, 820, 249], [274, 516, 820, 50], [274, 578, 820, 27, 'right'], [274, 646, 820, 50], [274, 730, 820, 27, 'right'], [274, 851, 820, 54]]],
            'erc20-fund' => ['desktop', 1160, 1141, [[293, 324, 782, 27], [293, 378, 782, 26, 'right'], [293, 513, 782, 83], [274, 803, 820, 171], [274, 995, 820, 54]]],
            'erc20-history' => ['desktop', 1160, 850, [[293, 279, 782, 53], [293, 337, 782, 26, 'right'], [293, 485, 97, 49], [399, 485, 125, 49, 'right']]],
            'erc20-transfer' => ['desktop', 1160, 1061, [[293, 324, 782, 27], [293, 378, 782, 26, 'right'], [293, 459, 782, 83], [274, 723, 820, 171], [274, 915, 820, 54]]],
            'erc20-recover' => ['desktop', 1160, 957, [[293, 279, 782, 53], [293, 337, 782, 26, 'right'], [293, 485, 97, 49], [399, 485, 139, 49, 'right']]],
            'erc20-refund' => ['desktop', 1160, 1114, [[293, 324, 782, 27], [293, 378, 782, 26, 'right'], [293, 513, 782, 83], [274, 777, 820, 171], [274, 969, 820, 54]]],
        ],
        'safety' => [
            'report' => ['desktop', 1160, 1064, [[48, 890, 186, 50], [274, 250, 820, 48], [274, 344, 820, 115], [293, 859, 782, 27]]],
            'security' => ['desktop', 1160, 850, [[274, 250, 320, 48], [274, 306, 820, 61, 'right'], [274, 375, 820, 27], [274, 590, 820, 54]]],
            'locked' => ['desktop', 1160, 850, [[383, 442, 394, 51], [383, 514, 394, 54, 'right'], [536, 571, 88, 27]]],
        ],
    ];

    protected function getViewData(): array
    {
        $chapters = array_map('array_keys', self::CHAPTERS);
        $paths = [];
        foreach (self::ASSETS as $asset => $settings) {
            $paths[$asset] = $chapters;
            $paths[$asset]['manual'] = ['source', 'main-access', ...$settings['manual']];
        }

        return [
            'custody' => WalletAccessAction::custodyNotice(auth()->user()),
            'assets' => self::ASSETS,
            'labels' => array_map(fn (array $asset): string => $asset['label'], self::ASSETS),
            'paths' => $paths,
            'sweepSteps' => array_merge(...array_column(self::ASSETS, 'manual')),
            'shortcuts' => [
                'local-scan' => 'actions', 'web-pair' => 'settings', 'trx-status' => 'manual', 'manual' => 'transfer',
                'trx-recover' => 'report', 'erc20-fee' => 'erc20-legacy', 'erc20-setup' => 'erc20-legacy',
                'erc20-cleared' => 'report', 'erc20-legacy' => 'erc20-transfer', 'erc20-recover' => 'report',
            ],
            'titles' => array_map(fn (array $step): string => $step['title'], __('wallet_tutorial.steps')),
            'screens' => array_merge(...array_values(self::CHAPTERS)),
        ];
    }
}
