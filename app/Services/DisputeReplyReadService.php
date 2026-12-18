<?php

namespace App\Services;

use App\Models\OrderDisputeEvent;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class DisputeReplyReadService
{
    public const BASELINE_CONFIG_KEY = 'order_dispute.unread_reply_baseline_id';

    public static function viewer(): ?User
    {
        $user = auth()->user();

        return $user instanceof User && $user->can(Permissions::ORDER_DISPUTES_VIEW) ? $user : null;
    }

    public function baseline(): ?int
    {
        $value = DB::table('system_configs')->where('config_key', self::BASELINE_CONFIG_KEY)->value('config_value');

        return $value === null ? null : (int) $value;
    }

    public function unreadReplies(Builder $query, User $viewer, int $baseline): Builder
    {
        return $query->where('order_dispute_event_replies.id', '>', $baseline)
            ->where('order_dispute_event_replies.operator_id', '!=', $viewer->getKey())
            ->whereNotExists(fn (QueryBuilder $reads): QueryBuilder => $reads->selectRaw('1')
                ->from('dispute_reply_reads')
                ->whereColumn('dispute_reply_reads.reply_id', 'order_dispute_event_replies.id')
                ->where('dispute_reply_reads.user_id', $viewer->getKey()));
    }

    public function unreadEvents(Builder $query, User $viewer, int $baseline): Builder
    {
        return $query->whereHas('replies', fn (Builder $replies): Builder => $this->unreadEventReplies($replies, $viewer, $baseline));
    }

    private function unreadEventReplies(Builder $replies, User $viewer, int $baseline): Builder
    {
        return $this->unreadReplies($replies, $viewer, $baseline)
            ->whereColumn('order_dispute_event_replies.merchant_id', 'order_dispute_events.merchant_id');
    }

    public function eventCount(User $viewer): int
    {
        $baseline = $this->baseline();

        return $baseline === null ? 0 : $this->unreadEvents(OrderDisputeEvent::query(), $viewer, $baseline)->count();
    }

    /** @return array{count: int, recent: Collection<int, OrderDisputeEvent>} */
    public function unreadEventPreview(User $viewer): array
    {
        $baseline = $this->baseline();
        if ($baseline === null) {
            return ['count' => 0, 'recent' => new Collection];
        }

        $events = $this->unreadEvents(OrderDisputeEvent::query(), $viewer, $baseline);
        $count = $events->count();

        return [
            'count' => $count,
            'recent' => $count === 0 ? new Collection : $events->select(['id', 'event_no'])
                ->withMax(['replies as latest_unread_reply_id' => fn (Builder $replies): Builder => $this->unreadEventReplies($replies, $viewer, $baseline)], 'id')
                ->orderByDesc('latest_unread_reply_id')
                ->limit(3)
                ->get(),
        ];
    }

    /** @param list<int> $replyIds */
    public function receiptForPage(OrderDisputeEvent $event, array $replyIds): ?string
    {
        $viewer = self::viewer();

        if ($viewer === null || $replyIds === []) {
            return null;
        }

        return Crypt::encryptString(json_encode([
            'purpose' => 'dispute_reply_page',
            'viewer' => $viewer->getKey(),
            'event' => $event->getKey(),
            'replies' => $replyIds,
        ], JSON_THROW_ON_ERROR));
    }

    /** @param list<int> $replyIds */
    public function markRead(User $viewer, int $eventId, array $replyIds): int
    {
        $event = OrderDisputeEvent::query()->findOrFail($eventId);
        $baseline = $this->baseline();

        if ($baseline === null) {
            return 0;
        }

        $time = now();
        $reads = $this->unreadReplies($event->replies()->getQuery(), $viewer, $baseline)
            ->where('order_dispute_event_replies.merchant_id', $event->merchant_id)
            ->whereKey($replyIds)
            ->pluck('order_dispute_event_replies.id')
            ->map(fn (int $id): array => ['user_id' => $viewer->getKey(), 'reply_id' => $id, 'read_at' => $time]);

        return $reads->isEmpty() ? 0 : DB::table('dispute_reply_reads')->insertOrIgnore($reads->all());
    }
}
