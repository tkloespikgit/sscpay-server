@php
    $replies = $this->getTableRecords();
    $replyIds = $replies->pluck('id')->values()->all();
    $timezone = \Filament\Support\Facades\FilamentTimezone::get();
@endphp

<div class="fi-resource-relation-manager">
    <x-filament::section :heading="__('admin.order_dispute_event_reply.title')">
        @if ($replies->isEmpty())
            <p style="font-size: 0.875rem; color: light-dark(var(--gray-600), var(--gray-300));">
                {{ __('admin.order_dispute_event_reply.empty') }}
            </p>
        @else
            @if ($receipt = app(\App\Services\DisputeReplyReadService::class)->receiptForPage($this->getOwnerRecord(), $replyIds))
                <div
                    wire:key="dispute-reply-page-{{ hash('sha256', implode(',', $replyIds)) }}"
                    x-data="{ marked: 0 }"
                    x-intersect.once="$wire.markReplyPageRead(@js($receipt)).then(result => {
                        marked = result.marked;
                        window.dispatchEvent(new CustomEvent('dispute-unread-count', { detail: result.unreadEvents }));
                    })"
                    style="min-height: 1px;"
                    role="status"
                >
                    <p x-show="marked > 0" x-cloak x-text="@js(__('admin.order_dispute_event.unread.marked', ['count' => ':count'])).replace(':count', marked)" style="margin-block-end: 0.75rem; font-size: 0.875rem; color: light-dark(var(--info-700), var(--info-300));"></p>
                </div>
            @endif
            <ol role="list" style="margin: 0; padding: 0; list-style: none;">
                @foreach ($replies as $reply)
                    @php($repliedAt = $reply->created_at?->copy()->setTimezone($timezone))

                    <li wire:key="dispute-reply-{{ $reply->getKey() }}" style="position: relative; padding-inline-start: 1.625rem; {{ $loop->last ? '' : 'padding-block-end: 1rem;' }}">
                        @unless ($loop->last)
                            <span aria-hidden="true" style="position: absolute; inset-inline-start: 0.3125rem; inset-block: 0.65rem -0.65rem; border-inline-start: 1px solid light-dark(var(--gray-300), var(--gray-600));"></span>
                        @endunless
                        <span aria-hidden="true" style="position: absolute; inset-inline-start: 0; inset-block-start: 0.65rem; width: 0.6875rem; height: 0.6875rem; border-radius: 50%; background: light-dark(var(--primary-600), var(--primary-400));"></span>

                        <article style="display: grid; gap: 0.75rem; min-width: 0; padding: 0.875rem 1rem; border: 1px solid light-dark(var(--gray-200), var(--gray-700)); border-radius: 0.625rem;">
                            <header style="display: flex; flex-wrap: wrap; align-items: baseline; justify-content: space-between; gap: 0.25rem 1rem;">
                                <strong style="font-size: 0.875rem; overflow-wrap: anywhere;">{{ $reply->operator?->name ?? __('admin.order_dispute_event.placeholders.none') }}</strong>
                                @if ($repliedAt)
                                    <time datetime="{{ $repliedAt->toIso8601String() }}" style="font-size: 0.8125rem; font-variant-numeric: tabular-nums; color: light-dark(var(--gray-600), var(--gray-300));">{{ $repliedAt->format('Y/m/d H:i:s') }}</time>
                                @endif
                            </header>

                            <div class="fi-prose" style="min-width: 0; overflow-wrap: anywhere;">{!! \Illuminate\Support\Str::sanitizeHtml($reply->content) !!}</div>

                            @if (filled($reply->images))
                                @include('filament.components.dispute-images', ['getRecord' => fn () => $reply])
                            @endif
                        </article>
                    </li>
                @endforeach
            </ol>

            @if ($replies instanceof \Illuminate\Contracts\Pagination\Paginator && ($replies->hasPages() || ! $replies->onFirstPage()))
                <div style="margin-block-start: 1rem;">
                    <x-filament::pagination :paginator="$replies" :page-options="$this->getTable()->getPaginationPageOptions()" />
                </div>
            @endif
        @endif
    </x-filament::section>
</div>
