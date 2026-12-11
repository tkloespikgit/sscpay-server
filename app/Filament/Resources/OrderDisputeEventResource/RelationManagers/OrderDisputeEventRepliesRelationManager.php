<?php

namespace App\Filament\Resources\OrderDisputeEventResource\RelationManagers;

use App\Services\DisputeReplyReadService;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Table;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Livewire\Attributes\Renderless;

/**
 * 回复线程，只读——回复只能通过详情页头部的"回复"动作提交（需要
 * XSS 过滤 + 图片转存 OSS，通用 RelationManager 建表单做不到），
 * 这里只负责展示历史记录。
 */
class OrderDisputeEventRepliesRelationManager extends RelationManager
{
    protected static string $relationship = 'replies';

    protected string $view = 'filament.resources.order-dispute-event.reply-timeline';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('admin.order_dispute_event_reply.title');
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->with('operator')
                ->reorder('created_at', 'desc')
                ->orderByDesc('id'));
    }

    public function canCreate(): bool
    {
        return false;
    }

    /** @return array{marked: int, unreadEvents: int} */
    #[Renderless]
    public function markReplyPageRead(string $receipt, DisputeReplyReadService $reads): array
    {
        $viewer = DisputeReplyReadService::viewer();
        abort_unless($viewer !== null, 403);

        try {
            $page = json_decode(Crypt::decryptString($receipt), true);
        } catch (DecryptException) {
            abort(422);
        }

        $eventId = $this->getOwnerRecord()->getKey();
        abort_unless(($page['purpose'] ?? null) === 'dispute_reply_page'
            && ($page['viewer'] ?? null) === $viewer->getKey()
            && ($page['event'] ?? null) === $eventId, 403);

        $marked = $reads->markRead($viewer, $eventId, $page['replies']);

        return ['marked' => $marked, 'unreadEvents' => $reads->eventCount($viewer)];
    }
}
