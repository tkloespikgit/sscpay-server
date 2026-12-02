@php
    $cryptoColor = function (?string $color, string $text): string {
        $safe = e($text);
        if (! in_array($color, ['#047857', '#b91c1c', 'oklch(0.828 0.189 84.429)'], true)) {
            return $safe;
        }

        return '<span style="color:'.$color.';font-weight:600">'.$safe.'</span>';
    };
@endphp
<div style="overflow-x:auto">
    <table style="width:100%;border-collapse:collapse;min-width:80rem">
        <thead>
            <tr>
                @foreach ([
                    __('crypto.order.receive_address'),
                    __('crypto.order.quoted_amount'),
                    __('crypto.review.expires_at'),
                    __('crypto.order.quote_status'),
                ] as $heading)
                    <th style="padding:.75rem;border:1px solid #e5e7eb;background:#f9fafb;text-align:left;font-size:.75rem;font-weight:600;color:#6b7280;white-space:nowrap">{{ $heading }}</th>
                @endforeach
                @if ($showReviewReason)
                    <th style="padding:.75rem;border:1px solid #e5e7eb;background:#f9fafb;text-align:left;font-size:.75rem;font-weight:600;color:#6b7280;white-space:nowrap">{{ __('crypto.finance.fields.review_reason') }}</th>
                @endif
                @foreach ([
                    __('crypto.finance.fields.transaction_hash'),
                    __('crypto.order.trade_amount'),
                    __('crypto.finance.fields.chain_status'),
                    __('crypto.order.chain_verified_at'),
                    __('crypto.order.chain_confirmed_at'),
                ] as $heading)
                    <th style="padding:.75rem;border:1px solid #e5e7eb;background:#f9fafb;text-align:left;font-size:.75rem;font-weight:600;color:#6b7280;white-space:nowrap">{{ $heading }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @foreach ($groups as $group)
                @php($rows = max(count($group['events']), 1))
                @for ($index = 0; $index < $rows; $index++)
                    <tr>
                        @if ($index === 0)
                            <td rowspan="{{ $rows }}" style="padding:.75rem;border:1px solid #e5e7eb;vertical-align:middle;overflow-wrap:anywhere">{{ $group['address'] ?: '—' }}</td>
                            <td rowspan="{{ $rows }}" style="padding:.75rem;border:1px solid #e5e7eb;vertical-align:middle;white-space:nowrap">{{ $group['quoted'] }}</td>
                            <td rowspan="{{ $rows }}" style="padding:.75rem;border:1px solid #e5e7eb;vertical-align:middle;white-space:nowrap">{{ $group['expires'] }}</td>
                            <td rowspan="{{ $rows }}" style="padding:.75rem;border:1px solid #e5e7eb;vertical-align:middle;white-space:nowrap">{!! $cryptoColor($group['status_color'] ?? null, $group['status']) !!}</td>
                            @if ($showReviewReason)
                                <td rowspan="{{ $rows }}" style="padding:.75rem;border:1px solid #e5e7eb;vertical-align:middle;white-space:nowrap">{{ $group['reason'] ?: '—' }}</td>
                            @endif
                        @endif
                        <td style="padding:.75rem;border:1px solid #e5e7eb;vertical-align:middle;overflow-wrap:anywhere">{{ $group['events'][$index]['hash'] ?? '—' }}</td>
                        <td style="padding:.75rem;border:1px solid #e5e7eb;vertical-align:middle;white-space:nowrap">{{ $group['events'][$index]['amount'] ?? '—' }}</td>
                        <td style="padding:.75rem;border:1px solid #e5e7eb;vertical-align:middle;white-space:nowrap">{!! $cryptoColor($group['events'][$index]['status_color'] ?? null, $group['events'][$index]['status'] ?? '—') !!}</td>
                        <td style="padding:.75rem;border:1px solid #e5e7eb;vertical-align:middle;white-space:nowrap">{{ $group['events'][$index]['verified'] ?? '—' }}</td>
                        <td style="padding:.75rem;border:1px solid #e5e7eb;vertical-align:middle;white-space:nowrap">{{ $group['events'][$index]['confirmed'] ?? '—' }}</td>
                    </tr>
                @endfor
            @endforeach
        </tbody>
    </table>
</div>
