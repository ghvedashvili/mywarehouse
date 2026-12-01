<?php

namespace App\Services;

use App\Models\Product_Order;
use App\Models\StatusChangeLog;
use Illuminate\Support\Collection;

class ReturnOverdueService
{
    public const OVERDUE_DAYS = 7;

    /**
     * დაბრუნება/გაცვლის purchase-მწკრივებიდან (order_type='purchase',
     * original_sale_id-ით, status_id=2 "გზაში") ამოირჩევს "აგვიანებულებს":
     * ზედ დაკიდებული sale/change ჯაჭვის ბოლო (არა-"გაცვლილი") ორდერი
     * კურიერთან (4) ან დაბრუნებული (5) სტატუსშია 7+ დღეზე მეტია.
     *
     * @param  Collection<int, Product_Order>  $rows
     * @return array<int, int> row.id => აგვიანების დღეები
     */
    public static function computeOverdueDaysMap(Collection $rows): array
    {
        $overdueDaysMap = [];

        $saleIds = $rows->pluck('original_sale_id')->filter()->unique()->values()->all();
        if (empty($saleIds)) {
            return $overdueDaysMap;
        }

        $sales = Product_Order::withoutGlobalScope('active')
            ->whereIn('id', $saleIds)
            ->get(['id', 'status_id'])
            ->keyBy('id');

        // ჯაჭვის ყველა დონის ამოხსნა: 'change' ორდერები, რომელთა
        // original_sale_id მიუთითებს sale-ზე ან წინა დონის 'change'-ზე.
        $changeBySourceId = []; // source_id (sale.id ან change.id) => change-ის Product_Order
        $frontier         = $saleIds;
        while (!empty($frontier)) {
            $found = Product_Order::withoutGlobalScope('active')
                ->where('order_type', 'change')
                ->whereIn('original_sale_id', $frontier)
                ->get(['id', 'original_sale_id', 'status_id']);

            if ($found->isEmpty()) {
                break;
            }

            $frontier = [];
            foreach ($found as $change) {
                $changeBySourceId[$change->original_sale_id] = $change;
                if ($change->status_id == 6) {
                    $frontier[] = $change->id; // "გაცვლილი" — შემოწმდეს შემდეგი დონეც
                }
            }
        }

        $resolveTerminal = function ($saleId) use ($sales, $changeBySourceId) {
            $currentId  = $saleId;
            $lastChange = null;

            while (isset($changeBySourceId[$currentId])) {
                $change     = $changeBySourceId[$currentId];
                $lastChange = $change;
                if ($change->status_id != 6) {
                    return $change;
                }
                $currentId = $change->id;
            }

            return $lastChange ?? $sales->get($saleId);
        };

        $terminalByRowId = [];
        $terminalIds     = [];
        foreach ($rows as $row) {
            // მიღებული (status_id=3) — ფიზიკურად საწყობშია, ამ მწკრივს
            // "აგვიანდება" მაჩვენებელი აღარ სჭირდება, ჯაჭვის სტატუსი
            // რაც არ უნდა იქნებ.
            if ((int) $row->status_id !== 2 || !$row->original_sale_id) {
                continue;
            }

            $terminal = $resolveTerminal($row->original_sale_id);
            if ($terminal) {
                $terminalByRowId[$row->id] = $terminal;
                $terminalIds[] = $terminal->id;
            }
        }

        $latestChangeAt = []; // "{order_id}_{status_id_to}" => Carbon
        StatusChangeLog::whereIn('order_id', array_unique($terminalIds))
            ->whereIn('status_id_to', [4, 5])
            ->orderByDesc('changed_at')
            ->get(['order_id', 'status_id_to', 'changed_at'])
            ->each(function ($log) use (&$latestChangeAt) {
                $key = $log->order_id . '_' . $log->status_id_to;
                if (!isset($latestChangeAt[$key])) {
                    $latestChangeAt[$key] = $log->changed_at; // პირველი = უახლესი (orderByDesc)
                }
            });

        foreach ($rows as $row) {
            $terminal = $terminalByRowId[$row->id] ?? null;
            if (!$terminal || !in_array($terminal->status_id, [4, 5])) {
                continue;
            }

            $changedAt = $latestChangeAt[$terminal->id . '_' . $terminal->status_id] ?? null;
            if (!$changedAt) {
                continue;
            }

            $days = (int) $changedAt->diffInDays(now());
            if ($days >= self::OVERDUE_DAYS) {
                $overdueDaysMap[$row->id] = $days;
            }
        }

        return $overdueDaysMap;
    }
}
