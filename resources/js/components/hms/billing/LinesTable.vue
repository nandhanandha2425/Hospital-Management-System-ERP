<script setup lang="ts">
import { formatRupees } from '@/components/hms/money';
import { Button } from '@/components/ui/button';

export type Line = { id: number; kind: string; description: string; quantity: number; unit_price_paise: number; amount_paise: number };
export type Totals = {
    subtotal_paise: number;
    discount_paise: number;
    total_paise: number;
    paid_paise: number;
    refunded_paise: number;
    net_paid_paise: number;
    balance_paise: number;
};

defineProps<{ items: Line[]; totals: Totals; discountReason?: string | null; removable?: boolean; busy?: boolean; showPaid?: boolean }>();
const emit = defineEmits<{ (e: 'remove', item: Line): void }>();
</script>

<template>
    <div class="overflow-x-auto rounded-lg border bg-card">
        <table class="w-full text-sm">
            <caption class="sr-only">
                Invoice lines and totals
            </caption>
            <thead class="bg-muted text-left">
                <tr>
                    <th scope="col" class="px-3 py-2">Description</th>
                    <th scope="col" class="px-3 py-2 text-right">Qty</th>
                    <th scope="col" class="px-3 py-2 text-right">Unit price</th>
                    <th scope="col" class="px-3 py-2 text-right">Amount</th>
                    <th v-if="removable" scope="col" class="px-3 py-2"><span class="sr-only">Actions</span></th>
                </tr>
            </thead>
            <tbody>
                <tr v-if="!items.length">
                    <td :colspan="removable ? 5 : 4" class="px-3 py-6 text-center text-muted-foreground">No lines yet.</td>
                </tr>
                <tr v-for="item in items" :key="item.id" class="border-t">
                    <th scope="row" class="px-3 py-2 text-left font-normal">{{ item.description }}</th>
                    <td class="px-3 py-2 text-right tabular-nums">{{ item.quantity }}</td>
                    <td class="px-3 py-2 text-right tabular-nums">{{ formatRupees(item.unit_price_paise) }}</td>
                    <td class="px-3 py-2 text-right tabular-nums">{{ formatRupees(item.amount_paise) }}</td>
                    <td v-if="removable" class="px-3 py-2 text-right">
                        <Button
                            variant="outline"
                            size="sm"
                            :disabled="busy"
                            :aria-label="`Remove line: ${item.description}`"
                            @click="emit('remove', item)"
                        >
                            Remove
                        </Button>
                    </td>
                </tr>
            </tbody>
            <tfoot class="border-t-2">
                <tr>
                    <th scope="row" colspan="3" class="px-3 py-1 text-right font-normal">Subtotal</th>
                    <td class="px-3 py-1 text-right tabular-nums">{{ formatRupees(totals.subtotal_paise) }}</td>
                    <td v-if="removable" />
                </tr>
                <tr v-if="totals.discount_paise > 0">
                    <th scope="row" colspan="3" class="px-3 py-1 text-right font-normal">
                        Discount <span v-if="discountReason" class="text-muted-foreground">({{ discountReason }})</span>
                    </th>
                    <td class="px-3 py-1 text-right tabular-nums">-{{ formatRupees(totals.discount_paise) }}</td>
                    <td v-if="removable" />
                </tr>
                <tr>
                    <th scope="row" colspan="3" class="px-3 py-1 text-right">Total</th>
                    <td class="px-3 py-1 text-right font-semibold tabular-nums">{{ formatRupees(totals.total_paise) }}</td>
                    <td v-if="removable" />
                </tr>
                <template v-if="showPaid">
                    <tr>
                        <th scope="row" colspan="3" class="px-3 py-1 text-right font-normal">Paid</th>
                        <td class="px-3 py-1 text-right tabular-nums">{{ formatRupees(totals.paid_paise) }}</td>
                    </tr>
                    <tr v-if="totals.refunded_paise > 0">
                        <th scope="row" colspan="3" class="px-3 py-1 text-right font-normal">Refunded (approved)</th>
                        <td class="px-3 py-1 text-right tabular-nums">-{{ formatRupees(totals.refunded_paise) }}</td>
                    </tr>
                    <tr>
                        <th scope="row" colspan="3" class="px-3 py-1 text-right">Balance due</th>
                        <td class="px-3 py-1 text-right font-semibold tabular-nums">{{ formatRupees(totals.balance_paise) }}</td>
                    </tr>
                </template>
            </tfoot>
        </table>
    </div>
</template>
